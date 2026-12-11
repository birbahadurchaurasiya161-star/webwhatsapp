<?php

use App\Enums\WhatsappAccountStatus;
use App\Enums\WhatsappNumberStatus;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\WhatsappAccount;
use App\Models\WhatsappApiLog;
use App\Models\WhatsappNumber;
use App\Notifications\WhatsAppReconnectRequired;
use App\Services\WhatsApp\WhatsAppConnectionService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

const WAC_TOKEN = 'EAAG-system-user-token-0123456789';

/**
 * Meta Graph fake (connection flows). $state से बदलते जवाब: debug (array), numbers (array), fail (path => [status, error])
 */
function fakeWaConnection(array $state = []): void
{
    $debug = $state['debug'] ?? ['is_valid' => true, 'app_id' => '111', 'type' => 'SYSTEM_USER', 'expires_at' => 0,
        'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging', 'business_management'],
        'granular_scopes' => [['scope' => 'whatsapp_business_management', 'target_ids' => ['102030']], ['scope' => 'whatsapp_business_messaging', 'target_ids' => ['102030']]]];
    $numbers = $state['numbers'] ?? [
        ['id' => '5551001', 'display_phone_number' => '+1 555-016-1234', 'verified_name' => 'Test Number', 'quality_rating' => 'GREEN', 'status' => 'CONNECTED', 'name_status' => 'APPROVED', 'code_verification_status' => 'NOT_VERIFIED'],
    ];
    $fail = $state['fail'] ?? [];

    Http::swap(new HttpFactory(app('events')));
    Http::fake(function (HttpRequest $r) use ($debug, $numbers, $fail) {
        $path = ltrim(str_replace('https://graph.facebook.com/v23.0', '', strtok($r->url(), '?')), '/');
        if (isset($fail[$path])) {
            return Http::response(['error' => [...$fail[$path][1], 'fbtrace_id' => 'TRACE123']], $fail[$path][0]);
        }

        return match ($path) {
            'debug_token' => Http::response(['data' => $debug]),
            'oauth/access_token' => Http::response(['access_token' => 'EAAG-business-integration-token-0123', 'token_type' => 'bearer']),
            '102030' => Http::response(['id' => '102030', 'name' => 'Asha Interiors', 'currency' => 'INR', 'timezone_id' => '71', 'account_review_status' => 'APPROVED', 'business_verification_status' => 'not_verified', 'owner_business_info' => ['id' => '9988']]),
            '102030/phone_numbers' => Http::response(['data' => $numbers]),
            '102030/subscribed_apps' => Http::response(['success' => true]),
            '5551001/register', '5552002/register' => Http::response(['success' => true]),
            default => Http::response(['error' => ['code' => 100, 'message' => "Unfaked {$path}"]], 400),
        };
    });
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config(['services.meta.app_id' => '111', 'services.meta.app_secret' => 'app-secret', 'services.meta.graph_version' => 'v23.0', 'services.meta.graph_url' => 'https://graph.facebook.com']);

    [$this->owner, $this->shop] = createTenantMember('owner@wa.test', 'Shop');
    [$this->agent] = createTenantMember('agent@wa.test', 'Shop', Role::AGENT, $this->shop);
    [$this->manager] = createTenantMember('manager@wa.test', 'Shop', Role::MANAGER, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@wa-other.test', 'Other');
});

function waConnect($test, array $body = []): TestResponse
{
    return $test->postJson('/api/v1/whatsapp-accounts', ['waba_id' => '102030', 'access_token' => WAC_TOKEN, 'phone_number_id' => '5551001', ...$body]);
}

it('connects a WABA from the Meta test setup and stores the token encrypted', function () {
    fakeWaConnection();

    $res = waConnect($this->actingAs($this->owner, 'web'))->assertCreated();

    $account = WhatsappAccount::withoutTenantScope()->sole();
    expect($res->json('data.0'))->toMatchArray(['waba_id' => '102030', 'name' => 'Asha Interiors', 'status' => 'active', 'token_type' => 'system_user', 'token_expires_at' => null, 'has_token' => true, 'connection_method' => 'manual', 'business_verification_status' => 'not_verified'])
        ->and($res->json('data.0.numbers.0'))->toMatchArray(['phone_number_id' => '5551001', 'is_test_number' => true, 'status' => 'connected', 'quality_rating' => 'green', 'is_default' => true, 'is_registered' => false])
        ->and($res->getContent())->not->toContain(WAC_TOKEN)
        ->and(DB::table('whatsapp_accounts')->value('access_token'))->not->toContain(WAC_TOKEN)
        ->and($account->access_token)->toBe(WAC_TOKEN)
        ->and($account->tenant_id)->toBe($this->shop->id)
        ->and($account->webhook_subscribed_at)->not->toBeNull();

    // API log: path + status, कोई token / secret नहीं
    $logs = WhatsappApiLog::withoutTenantScope()->get();
    expect($logs->pluck('operation')->unique()->values()->all())->toBe(['connect', 'subscribe_webhooks'])
        ->and($logs->every(fn ($l) => $l->tenant_id === $this->shop->id && $l->success))->toBeTrue()
        ->and($logs->pluck('endpoint')->implode(' '))->not->toContain(WAC_TOKEN)->not->toContain('appsecret_proof')->not->toContain('app-secret');
    expect(AuditLog::query()->where('event', 'integration.whatsapp.connected')->exists())->toBeTrue();
});

it('rejects tokens that are invalid, from another app or missing permissions', function (array $debug, string $message) {
    fakeWaConnection(['debug' => $debug]);

    waConnect($this->actingAs($this->owner, 'web'))->assertUnprocessable()->assertJsonValidationErrors('whatsapp')
        ->assertJsonFragment(['whatsapp' => [$message]]);
    expect(WhatsappAccount::withoutTenantScope()->count())->toBe(0);
})->with([
    'expired' => [['is_valid' => false, 'app_id' => '111'], 'This access token is not valid or has expired. Generate a new token in Meta and try again.'],
    'other app' => [['is_valid' => true, 'app_id' => '222', 'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging']], 'This token belongs to a different Meta app. Use a token generated for this platform’s Meta app.'],
    'no messaging' => [['is_valid' => true, 'app_id' => '111', 'scopes' => ['whatsapp_business_management']], 'The token is missing required permissions: whatsapp_business_messaging.'],
    'waba not shared' => [['is_valid' => true, 'app_id' => '111', 'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging'], 'granular_scopes' => [['scope' => 'whatsapp_business_management', 'target_ids' => ['999']]]], 'This WhatsApp Business Account was not shared with the app. Please try connecting again.'],
]);

it('keeps each WABA and number in exactly one workspace', function () {
    fakeWaConnection();
    waConnect($this->actingAs($this->owner, 'web'))->assertCreated();

    freshBrowser();
    waConnect($this->actingAs($this->other, 'web'))->assertUnprocessable()->assertJsonValidationErrors('waba_id');
    $this->getJson('/api/v1/whatsapp-accounts')->assertOk()->assertJsonCount(0, 'data');

    $id = WhatsappAccount::withoutTenantScope()->value('id');
    $number = WhatsappNumber::withoutTenantScope()->value('id');
    $this->getJson("/api/v1/whatsapp-accounts/{$id}")->assertNotFound();
    $this->deleteJson("/api/v1/whatsapp-accounts/{$id}")->assertNotFound();
    $this->postJson("/api/v1/whatsapp-accounts/{$id}/health-check")->assertNotFound();
    $this->getJson("/api/v1/whatsapp-accounts/{$id}/logs")->assertNotFound();
    $this->postJson("/api/v1/whatsapp-numbers/{$number}/default")->assertNotFound();
    expect(WhatsappAccount::withoutTenantScope()->sole()->tenant_id)->toBe($this->shop->id);
});

it('lets viewers see the connection but only managers change it', function () {
    fakeWaConnection();
    waConnect($this->actingAs($this->owner, 'web'))->assertCreated();
    $id = WhatsappAccount::withoutTenantScope()->value('id');

    freshBrowser();
    $this->actingAs($this->manager, 'web')->getJson('/api/v1/whatsapp-accounts')->assertOk()
        ->assertJsonPath('meta.abilities.manage', false)
        ->assertJsonPath('meta.setup.app_secret_set', true)
        ->assertJsonMissingPath('meta.setup.app_secret');
    waConnect($this)->assertForbidden();
    $this->postJson("/api/v1/whatsapp-accounts/{$id}/health-check")->assertForbidden();
    $this->deleteJson("/api/v1/whatsapp-accounts/{$id}")->assertForbidden();

    // Agent को WhatsApp settings दिखती भी नहीं
    freshBrowser();
    $this->actingAs($this->agent, 'web')->getJson('/api/v1/whatsapp-accounts')->assertForbidden();
});

it('health check refreshes numbers and flags a revoked token once', function () {
    Notification::fake();
    fakeWaConnection();
    waConnect($this->actingAs($this->owner, 'web'))->assertCreated();
    $account = WhatsappAccount::withoutTenantScope()->sole();

    // Quality गिरी + नया number जुड़ा
    fakeWaConnection(['numbers' => [
        ['id' => '5551001', 'display_phone_number' => '+1 555-016-1234', 'quality_rating' => 'YELLOW', 'status' => 'FLAGGED', 'messaging_limit_tier' => 'TIER_250'],
        ['id' => '5552002', 'display_phone_number' => '+91 98765 43210', 'quality_rating' => 'GREEN', 'status' => 'PENDING', 'name_status' => 'PENDING_REVIEW'],
    ]]);
    $this->postJson("/api/v1/whatsapp-accounts/{$account->id}/health-check")->assertOk()->assertJsonPath('tone', 'success')
        ->assertJsonPath('data.0.numbers.0.quality_rating', 'yellow')
        ->assertJsonPath('data.0.numbers.0.status', 'flagged')
        ->assertJsonPath('data.0.numbers.1.status', 'pending')          // कोई approval अपने-आप नहीं
        ->assertJsonPath('data.0.numbers.1.is_test_number', false);

    // Token रद्द → error + एक ही email
    fakeWaConnection(['debug' => ['is_valid' => false, 'app_id' => '111', 'error' => ['message' => 'Error validating access token: The session has been invalidated.']]]);
    $this->postJson("/api/v1/whatsapp-accounts/{$account->id}/health-check")->assertOk()->assertJsonPath('tone', 'error');
    $this->artisan('whatsapp:check-accounts')->assertSuccessful();

    expect($account->fresh()->status)->toBe(WhatsappAccountStatus::Error)
        ->and($account->fresh()->last_error)->toContain('session has been invalidated');
    Notification::assertSentToTimes($this->owner, WhatsAppReconnectRequired::class, 1);
});

it('warns about temporary tokens and keeps the account active on Meta outages', function () {
    fakeWaConnection(['debug' => ['is_valid' => true, 'app_id' => '111', 'type' => 'USER', 'expires_at' => now()->addHours(20)->timestamp, 'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging']]]);
    waConnect($this->actingAs($this->owner, 'web'))->assertCreated()->assertJsonPath('data.0.token_type', 'user');
    $account = WhatsappAccount::withoutTenantScope()->sole();

    $this->postJson("/api/v1/whatsapp-accounts/{$account->id}/health-check")->assertJsonPath('tone', 'error')
        ->assertJsonPath('data.0.status', 'active');
    expect($account->fresh()->last_error)->toContain('permanent system user token');

    fakeWaConnection(['fail' => ['102030' => [500, ['code' => 131000, 'message' => 'Something went wrong']]]]);
    $this->postJson("/api/v1/whatsapp-accounts/{$account->id}/health-check")->assertOk();
    expect($account->fresh()->status)->toBe(WhatsappAccountStatus::Active)
        ->and($account->fresh()->last_error)->toContain('could not finish');

    $failed = $this->getJson("/api/v1/whatsapp-accounts/{$account->id}/logs?failed=1")->assertOk()->json('data.0');
    expect($failed)->toMatchArray(['operation' => 'health_check', 'success' => false, 'http_status' => 500, 'error_kind' => 'transient', 'error_code' => '131000', 'fbtrace_id' => 'TRACE123']);
});

it('reconnects with a new token for the same WABA', function () {
    Notification::fake();
    fakeWaConnection();
    waConnect($this->actingAs($this->owner, 'web'))->assertCreated();
    $account = WhatsappAccount::withoutTenantScope()->sole();
    app(WhatsAppConnectionService::class)->markNeedsReconnect($account, 'Token revoked');

    $this->postJson("/api/v1/whatsapp-accounts/{$account->id}/reconnect", ['access_token' => 'EAAG-new-system-user-token-9876543'])->assertOk()
        ->assertJsonPath('data.0.status', 'active')->assertJsonPath('data.0.last_error', null);

    expect($account->fresh()->access_token)->toBe('EAAG-new-system-user-token-9876543')
        ->and($account->fresh()->reconnect_notified_at)->toBeNull()
        ->and(WhatsappAccount::withoutTenantScope()->count())->toBe(1);
});

it('disconnects: unsubscribes webhooks, deletes the token and can connect again', function () {
    fakeWaConnection();
    waConnect($this->actingAs($this->owner, 'web'))->assertCreated();
    $account = WhatsappAccount::withoutTenantScope()->sole();

    $this->deleteJson("/api/v1/whatsapp-accounts/{$account->id}")->assertOk()->assertJsonCount(0, 'data');

    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_contains($r->url(), '102030/subscribed_apps'));
    $raw = DB::table('whatsapp_accounts')->first();
    expect($raw->access_token)->toBeNull()->and($raw->deleted_at)->not->toBeNull()->and($raw->status)->toBe('disconnected')
        ->and(WhatsappNumber::withoutTenantScope()->withTrashed()->sole()->status)->toBe(WhatsappNumberStatus::Disconnected);

    // वही workspace फिर से connect कर सकता है (पुरानी row restore)
    waConnect($this)->assertCreated()->assertJsonPath('data.0.status', 'active')->assertJsonPath('data.0.numbers.0.status', 'connected');
    expect(WhatsappAccount::withoutTenantScope()->count())->toBe(1)->and(WhatsappNumber::withoutTenantScope()->count())->toBe(1);
});

it('registers production numbers with a PIN and switches the default number', function () {
    fakeWaConnection(['numbers' => [
        ['id' => '5551001', 'display_phone_number' => '+1 555-016-1234', 'status' => 'CONNECTED'],
        ['id' => '5552002', 'display_phone_number' => '+91 98765 43210', 'status' => 'PENDING'],
    ]]);
    waConnect($this->actingAs($this->owner, 'web'))->assertCreated();
    $prod = WhatsappNumber::withoutTenantScope()->where('phone_number_id', '5552002')->sole();

    $this->postJson("/api/v1/whatsapp-numbers/{$prod->id}/register", ['pin' => '12ab'])->assertUnprocessable();
    $this->postJson("/api/v1/whatsapp-numbers/{$prod->id}/register", ['pin' => '246810'])->assertOk()->assertJsonPath('data.0.numbers.1.is_registered', true);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '5552002/register') && $r->data() === ['messaging_product' => 'whatsapp', 'pin' => '246810']);
    expect($prod->fresh()->two_step_pin)->toBe('246810')->and(DB::table('whatsapp_numbers')->where('id', $prod->id)->value('two_step_pin'))->not->toContain('246810');

    $this->postJson("/api/v1/whatsapp-numbers/{$prod->id}/default")->assertOk();
    expect(WhatsappNumber::withoutTenantScope()->where('is_default', true)->sole()->id)->toBe($prod->id);

    // Meta ने PIN ठुकराया → साफ़ message, PIN save नहीं
    fakeWaConnection(['fail' => ['5552002/register' => [400, ['code' => 133005, 'message' => 'Two step verification PIN Mismatch']]]]);
    $prod = $prod->fresh();
    $prod->forceFill(['two_step_pin' => null, 'registered_at' => null])->save();
    $this->postJson("/api/v1/whatsapp-numbers/{$prod->id}/register", ['pin' => '111111'])->assertUnprocessable()
        ->assertJsonFragment(['whatsapp' => ['The two-step verification PIN does not match.']]);
    expect($prod->fresh()->two_step_pin)->toBeNull();
});

it('refuses to connect when the platform Meta app is not configured', function () {
    config(['services.meta.app_secret' => '']);

    waConnect($this->actingAs($this->owner, 'web'))->assertUnprocessable()->assertJsonValidationErrors('whatsapp');
    $this->getJson('/api/v1/whatsapp-accounts')->assertOk()->assertJsonPath('meta.setup.provider_configured', false)->assertJsonPath('meta.setup.webhooks_ready', false);
});

it('prunes API logs older than 30 days', function () {
    WhatsappApiLog::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'operation' => 'api', 'method' => 'GET', 'endpoint' => 'v23.0/x', 'success' => true, 'created_at' => now()->subDays(31)]);
    WhatsappApiLog::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'operation' => 'api', 'method' => 'GET', 'endpoint' => 'v23.0/y', 'success' => true, 'created_at' => now()->subDays(2)]);

    $this->artisan('whatsapp:check-accounts')->assertSuccessful();

    expect(WhatsappApiLog::withoutTenantScope()->pluck('endpoint')->all())->toBe(['v23.0/y']);
});

/*
| Embedded Signup — popup code → business integration token
*/
it('connects through Embedded Signup and checks the shared WABA against the token', function () {
    config(['whatsapp.meta.embedded_signup_config_id' => 'cfg-123']);
    fakeWaConnection();

    $res = $this->actingAs($this->owner, 'web')->postJson('/api/v1/whatsapp-accounts/signup', ['code' => 'one-time-code-abc', 'waba_id' => '102030', 'phone_number_id' => '5551001'])
        ->assertCreated();

    $account = WhatsappAccount::withoutTenantScope()->sole();
    expect($res->json('data.0'))->toMatchArray(['waba_id' => '102030', 'connection_method' => 'embedded_signup', 'token_type' => 'business_integration'])
        ->and($account->access_token)->toBe('EAAG-business-integration-token-0123')
        ->and($account->tenant_id)->toBe($this->shop->id)
        ->and($res->getContent())->not->toContain('EAAG-business-integration-token-0123');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'oauth/access_token') && str_contains($r->url(), 'code=one-time-code-abc'));
    expect(AuditLog::query()->where('event', 'integration.whatsapp.connected')->sole()->new_values)->toMatchArray(['method' => 'embedded_signup']);
});

it('rejects a WABA id from the popup that the token was not granted', function () {
    config(['whatsapp.meta.embedded_signup_config_id' => 'cfg-123']);
    fakeWaConnection();

    $this->actingAs($this->owner, 'web')->postJson('/api/v1/whatsapp-accounts/signup', ['code' => 'one-time-code-abc', 'waba_id' => '999999'])
        ->assertUnprocessable();
    expect(WhatsappAccount::withoutTenantScope()->count())->toBe(0);
});

it('refuses Embedded Signup when it is not configured, for agents, and for WABAs of other workspaces', function () {
    fakeWaConnection();
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/whatsapp-accounts/signup', ['code' => 'one-time-code-abc'])
        ->assertUnprocessable()->assertJsonPath('errors.whatsapp.0', 'WhatsApp self-service signup is not set up on this platform yet. Please contact support.');

    config(['whatsapp.meta.embedded_signup_config_id' => 'cfg-123']);
    freshBrowser();
    $this->actingAs($this->agent, 'web')->postJson('/api/v1/whatsapp-accounts/signup', ['code' => 'one-time-code-abc'])->assertForbidden();

    // दूसरे workspace ने यही WABA पहले से जोड़ा है
    freshBrowser();
    waConnect($this->actingAs($this->other, 'web'))->assertCreated();
    freshBrowser();
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/whatsapp-accounts/signup', ['code' => 'one-time-code-abc'])
        ->assertUnprocessable()->assertJsonPath('errors.whatsapp.0', 'This WhatsApp Business Account is already connected to another workspace.');
    expect(WhatsappAccount::withoutTenantScope()->sole()->tenant_id)->toBe($this->otherShop->id);
});
