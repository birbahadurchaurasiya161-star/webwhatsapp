<?php

use App\Enums\WebhookEventStatus;
use App\Jobs\SendInstagramMessage;
use App\Models\Contact;
use App\Models\InstagramAccount;
use App\Models\InstagramConversation;
use App\Models\InstagramMessage;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Role;
use App\Models\WebhookEvent;
use App\Notifications\InstagramReconnectRequired;
use App\Services\Meta\MetaGraphException;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

const IG_SECRET = 'ig-test-secret';

/** Instagram API fake: "METHOD path" या "path" (version के बिना) → response / callable / [status, body] */
function fakeInstagram(array $routes): void
{
    Http::swap(new HttpFactory(app('events')));   // पिछले fakes हटाओ
    Http::fake(function (HttpRequest $request) use ($routes) {
        $url = $request->url();
        $path = match (true) {
            str_starts_with($url, 'https://api.instagram.com/oauth/access_token') => 'oauth/access_token',
            default => preg_replace('#^https://graph\.instagram\.com/(v[\d.]+/)?#', '', strtok($url, '?')),
        };
        $key = strtoupper($request->method()).' '.$path;
        $route = $routes[$key] ?? $routes[$path] ?? null;
        if ($route === null) {
            return Http::response(['error' => ['message' => "Unfaked: {$key}", 'code' => 100]], 404);
        }
        $result = is_callable($route) ? $route($request) : $route;

        return isset($result[0]) && is_int($result[0]) ? Http::response($result[1], $result[0], $result[2] ?? []) : Http::response($result);
    });
}

/** Meta जैसा signed Instagram webhook */
function postInstagram($test, string $accountId, array $messaging)
{
    $body = json_encode(['object' => 'instagram', 'entry' => [['id' => $accountId, 'time' => 1, 'messaging' => $messaging]]]);

    return $test->call('POST', '/api/v1/webhooks/meta/instagram', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, IG_SECRET),
    ], $body);
}

function igText(string $from, string $mid, string $text, array $extra = []): array
{
    return ['sender' => ['id' => $from], 'recipient' => ['id' => 'IG1'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => $mid, 'text' => $text, ...$extra]];
}

function igAccount($tenant, array $attrs = []): InstagramAccount
{
    return InstagramAccount::withoutTenantScope()->create([
        'tenant_id' => $tenant->id, 'ig_user_id' => 'IG1', 'app_scoped_id' => 'APP1', 'username' => 'asha.decor', 'account_type' => 'BUSINESS',
        'access_token' => "IG-TOKEN-{$tenant->id}", 'token_expires_at' => now()->addDays(50), 'token_refreshed_at' => now()->subDays(10),
        'is_subscribed' => true, 'status' => 'active', ...$attrs,
    ]);
}

function igSigned(array $data): string
{
    $enc = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $payload = $enc(json_encode(['algorithm' => 'HMAC-SHA256', ...$data]));

    return $enc(hash_hmac('sha256', $payload, IG_SECRET, true)).'.'.$payload;
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config([
        'services.instagram.app_id' => '9876',
        'services.instagram.app_secret' => IG_SECRET,
        'services.instagram.graph_version' => 'v23.0',
        'services.meta.webhook_verify_token' => 'verify-me',
    ]);

    [$this->owner, $this->shop] = createTenantMember('owner@ig.test', 'Shop');
    [$this->agent] = createTenantMember('agent@ig.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@ig-other.test', 'Other');
});

/** OAuth flow helper — state लेकर callback */
function igConnect($test, array $me, array $permissions = ['instagram_business_basic', 'instagram_business_manage_messages'])
{
    fakeInstagram([
        'oauth/access_token' => ['access_token' => 'SHORT', 'user_id' => 'IG1', 'permissions' => $permissions],
        'access_token' => ['access_token' => 'LONG-IG-TOKEN', 'token_type' => 'bearer', 'expires_in' => 5184000],
        'me' => $me,
        'POST me/subscribed_apps' => ['success' => true],
    ]);
    $url = $test->actingAs(test()->owner, 'web')->postJson('/api/v1/integrations/instagram/connect')->assertOk()->json('url');
    parse_str(parse_url($url, PHP_URL_QUERY), $q);

    return [$q, $test->postJson('/api/v1/integrations/instagram/callback', ['code' => 'abc#_', 'state' => $q['state']])];
}

it('connects an eligible professional account with only the messaging scopes', function () {
    [$q, $res] = igConnect($this, ['id' => 'APP1', 'user_id' => 'IG1', 'username' => 'asha.decor', 'name' => 'Asha Decor', 'account_type' => 'BUSINESS']);

    expect($q['client_id'])->toBe('9876')
        ->and(explode(',', $q['scope']))->toBe(['instagram_business_basic', 'instagram_business_manage_messages'])
        ->and($q['redirect_uri'])->toEndWith('/integrations/instagram/callback');

    $res->assertOk()->assertJsonPath('data.accounts.0.username', 'asha.decor')->assertJsonPath('data.accounts.0.is_subscribed', true);
    expect($res->getContent())->not->toContain('LONG-IG-TOKEN')
        ->and(DB::table('instagram_accounts')->value('access_token'))->not->toContain('LONG-IG-TOKEN')
        ->and(InstagramAccount::withoutTenantScope()->first()->access_token)->toBe('LONG-IG-TOKEN');

    // "#_" हटाकर code भेजा; token header में; webhook fields
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.instagram.com') && $r->data()['code'] === 'abc');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'me/subscribed_apps')
        && $r->hasHeader('Authorization', 'Bearer LONG-IG-TOKEN')
        && str_contains($r->data()['subscribed_fields'], 'messages'));
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'LONG-IG-TOKEN') && ! str_contains($r->url(), 'access_token?'));
});

it('rejects personal accounts and missing permissions', function () {
    [, $res] = igConnect($this, ['id' => 'APP1', 'user_id' => 'IG1', 'username' => 'me', 'account_type' => 'PERSONAL']);
    $res->assertUnprocessable()->assertJsonValidationErrors('account');

    freshBrowser();
    [, $res] = igConnect($this, ['id' => 'APP1', 'user_id' => 'IG1', 'username' => 'me', 'account_type' => 'BUSINESS'], ['instagram_business_basic']);
    $res->assertUnprocessable()->assertJsonValidationErrors('scopes');

    expect(InstagramAccount::withoutTenantScope()->count())->toBe(0);
});

it('requires integrations.manage and a valid state', function () {
    $this->actingAs($this->agent, 'web')->postJson('/api/v1/integrations/instagram/connect')->assertForbidden();
    freshBrowser();
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/integrations/instagram/callback', ['code' => 'x', 'state' => 'forged'])
        ->assertUnprocessable()->assertJsonValidationErrors('state');
});

it('turns a first DM into a conversation and an Instagram lead', function () {
    $account = igAccount($this->shop, ['assigned_user_id' => $this->agent->id]);
    fakeInstagram(['CUST1' => ['name' => 'Ravi Kumar', 'username' => 'ravi.k']]);

    postInstagram($this, 'IG1', [igText('CUST1', 'm1', 'Hi, price for a 3BHK kitchen?', ['referral' => ['source' => 'ADS', 'ad_id' => 'AD9', 'ads_context_data' => ['ad_title' => 'Diwali Kitchens']]])])
        ->assertOk()->assertSee('EVENT_RECEIVED');

    $conversation = InstagramConversation::withoutTenantScope()->firstOrFail();
    $lead = Lead::withoutTenantScope()->firstOrFail();
    expect($conversation->tenant_id)->toBe($this->shop->id)
        ->and($conversation->name)->toBe('Ravi Kumar')
        ->and($conversation->unread_count)->toBe(1)
        ->and($conversation->assigned_user_id)->toBe($this->agent->id)
        ->and($conversation->lead_id)->toBe($lead->id)
        ->and($lead->name)->toBe('Ravi Kumar')
        ->and($lead->lead_source_id)->toBe(LeadSource::withoutTenantScope()->where('tenant_id', $this->shop->id)->where('slug', 'instagram')->value('id'))
        ->and([$lead->utm_source, $lead->utm_medium, $lead->utm_campaign])->toBe(['instagram', 'paid_social', 'diwali kitchens'])
        ->and($lead->requirement)->toContain('3BHK kitchen')
        ->and($lead->assigned_user_id)->toBe($this->agent->id)
        ->and($lead->phone)->toBeNull()
        ->and(WebhookEvent::query()->first()->status)->toBe(WebhookEventStatus::Processed)
        // processing के बाद message text webhook log में नहीं
        ->and(json_encode(WebhookEvent::query()->first()->payload))->not->toContain('3BHK');

    // दूसरा message + retry → एक ही lead, duplicate message नहीं
    postInstagram($this, 'IG1', [igText('CUST1', 'm2', 'Also wardrobes')]);
    postInstagram($this, 'IG1', [igText('CUST1', 'm1', 'Hi, price for a 3BHK kitchen?')]);
    expect(Lead::withoutTenantScope()->count())->toBe(1)
        ->and(InstagramMessage::withoutTenantScope()->count())->toBe(2)
        ->and($account->fresh()->last_webhook_at)->not->toBeNull();
});

it('captures phone and email shared in chat and links an existing contact', function () {
    igAccount($this->shop);
    $this->shop->forceFill(['country_code' => 'IN'])->save();
    $contact = Contact::factory()->create(['tenant_id' => $this->shop->id, 'phone' => '+919876543210']);
    fakeInstagram(['CUST2' => ['username' => 'meera']]);

    postInstagram($this, 'IG1', [igText('CUST2', 'a1', 'Call me on 98765 43210 or mail meera@Example.com')]);

    $lead = Lead::withoutTenantScope()->firstOrFail();
    expect($lead->name)->toBe('@meera')
        ->and($lead->phone)->toBe('+919876543210')
        ->and($lead->email)->toBe('meera@example.com')
        ->and(InstagramConversation::withoutTenantScope()->first()->contact_id)->toBe($contact->id);
});

it('does not create leads when auto-create is off and ignores unknown accounts', function () {
    igAccount($this->shop, ['auto_create_leads' => false]);
    fakeInstagram(['CUST3' => ['username' => 'x']]);

    postInstagram($this, 'IG1', [igText('CUST3', 'b1', 'hello')]);
    postInstagram($this, 'UNKNOWN', [igText('CUST3', 'b2', 'hello')]);

    expect(Lead::withoutTenantScope()->count())->toBe(0)
        ->and(InstagramConversation::withoutTenantScope()->count())->toBe(1)
        ->and(WebhookEvent::query()->where('status', 'ignored')->count())->toBe(1);
});

it('rejects unsigned webhooks and verifies the subscription challenge', function () {
    igAccount($this->shop);
    $body = json_encode(['object' => 'instagram', 'entry' => [['id' => 'IG1', 'messaging' => [igText('C', 'x', 'hi')]]]]);
    $this->call('POST', '/api/v1/webhooks/meta/instagram', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=forged'], $body)->assertForbidden();
    expect(WebhookEvent::query()->count())->toBe(0);

    $this->get('/api/v1/webhooks/meta/instagram?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=42')->assertOk()->assertSee('42');
    $this->get('/api/v1/webhooks/meta/instagram?hub.mode=subscribe&hub.verify_token=nope&hub.challenge=42')->assertForbidden();
});

it('keeps each workspace separate when two connect the same account', function () {
    igAccount($this->shop);
    igAccount($this->otherShop);
    fakeInstagram(['CUST4' => fn (HttpRequest $r) => ['username' => 'shared', 'name' => 'Shared '.substr($r->header('Authorization')[0], -1)]]);

    postInstagram($this, 'IG1', [igText('CUST4', 'c1', 'hello both')]);

    expect(InstagramConversation::withoutTenantScope()->pluck('tenant_id')->sort()->values()->all())->toBe([$this->shop->id, $this->otherShop->id]);

    // owner दूसरे workspace की conversation नहीं खोल सकता
    $theirs = InstagramConversation::withoutTenantScope()->where('tenant_id', $this->otherShop->id)->first();
    $this->actingAs($this->owner, 'web')->getJson("/api/v1/instagram/conversations/{$theirs->ulid}")->assertNotFound();
    expect($this->getJson('/api/v1/instagram/conversations')->assertOk()->json('meta.total'))->toBe(1);
});

it('lets agents see only conversations assigned to them', function () {
    $account = igAccount($this->shop);
    $mine = InstagramConversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'instagram_account_id' => $account->id, 'igsid' => 'A', 'assigned_user_id' => $this->agent->id, 'last_message_at' => now()]);
    $notMine = InstagramConversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'instagram_account_id' => $account->id, 'igsid' => 'B', 'last_message_at' => now()]);

    $this->actingAs($this->agent, 'web');
    expect(collect($this->getJson('/api/v1/instagram/conversations')->assertOk()->json('data'))->pluck('id')->all())->toBe([$mine->ulid]);
    $this->getJson("/api/v1/instagram/conversations/{$notMine->ulid}")->assertNotFound();
    $this->patchJson("/api/v1/instagram/conversations/{$mine->ulid}", ['assigned_user_id' => null])->assertForbidden();   // inbox.assign नहीं
});

it('sends replies inside the 24-hour window only', function () {
    $account = igAccount($this->shop);
    $open = InstagramConversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'instagram_account_id' => $account->id, 'igsid' => 'CUST5', 'last_inbound_at' => now()->subHours(2)]);
    $closed = InstagramConversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'instagram_account_id' => $account->id, 'igsid' => 'CUST6', 'last_inbound_at' => now()->subHours(30)]);
    fakeInstagram(['POST me/messages' => ['recipient_id' => 'CUST5', 'message_id' => 'out-1']]);

    $this->actingAs($this->owner, 'web')->postJson("/api/v1/instagram/conversations/{$open->ulid}/messages", ['text' => 'Hello Ravi!'])->assertStatus(202);
    $msg = InstagramMessage::withoutTenantScope()->firstOrFail();
    expect([$msg->status, $msg->mid, $msg->sent_by_user_id])->toBe(['sent', 'out-1', $this->owner->id]);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'me/messages') && $r->data()['recipient']['id'] === 'CUST5' && $r->data()['message']['text'] === 'Hello Ravi!');

    $this->postJson("/api/v1/instagram/conversations/{$closed->ulid}/messages", ['text' => 'Late'])->assertUnprocessable()->assertJsonValidationErrors('text');

    // echo (Meta हमारा ही message लौटाता है) + seen → duplicate नहीं, status read
    postInstagram($this, 'IG1', [
        ['sender' => ['id' => 'IG1'], 'recipient' => ['id' => 'CUST5'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'out-1', 'text' => 'Hello Ravi!', 'is_echo' => true]],
        ['sender' => ['id' => 'CUST5'], 'recipient' => ['id' => 'IG1'], 'timestamp' => now()->getTimestampMs(), 'read' => ['mid' => 'out-1']],
    ]);
    expect(InstagramMessage::withoutTenantScope()->count())->toBe(1)->and($msg->fresh()->status)->toBe('read');
});

it('backs off when Meta reports the rate limit and retries later', function () {
    Queue::fake();
    $account = igAccount($this->shop);
    $conversation = InstagramConversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'instagram_account_id' => $account->id, 'igsid' => 'CUST7', 'last_inbound_at' => now()]);
    fakeInstagram(['POST me/messages' => [400, ['error' => ['message' => 'Application request limit reached', 'code' => 4]]]]);

    $this->actingAs($this->owner, 'web')->postJson("/api/v1/instagram/conversations/{$conversation->ulid}/messages", ['text' => 'Hi'])->assertStatus(202);
    $job = null;
    Queue::assertPushed(SendInstagramMessage::class, function ($j) use (&$job) {
        $job = $j;

        return true;
    });

    // पहली कोशिश: Meta rate limit → exception (queue retry करेगी), message queued, account कुछ मिनट रुका
    expect(fn () => app()->call([$job, 'handle']))->toThrow(MetaGraphException::class);
    expect(InstagramMessage::withoutTenantScope()->first()->status)->toBe('queued')
        ->and(Cache::has('ig_throttle:acct:IG1'))->toBeTrue();

    // रुकने के दौरान retry → Meta को call ही नहीं जाती
    fakeInstagram([]);
    expect(fn () => app()->call([$job, 'handle']))->toThrow(MetaGraphException::class, 'rate limit');
    Http::assertNothingSent();
});
it('refreshes tokens before expiry and flags revoked accounts once', function () {
    Notification::fake();
    $account = igAccount($this->shop, ['token_expires_at' => now()->addDays(5), 'connected_by' => $this->owner->id]);
    fakeInstagram([
        'refresh_access_token' => ['access_token' => 'NEW-TOKEN', 'expires_in' => 5184000],
        'me' => ['user_id' => 'IG1', 'username' => 'asha.decor', 'account_type' => 'BUSINESS'],
    ]);

    $this->artisan('instagram:check-accounts')->assertSuccessful();
    expect($account->fresh()->access_token)->toBe('NEW-TOKEN')
        ->and($account->fresh()->token_expires_at->gt(now()->addDays(55)))->toBeTrue();

    fakeInstagram(['me' => [400, ['error' => ['message' => 'Error validating access token', 'code' => 190]]]]);
    $this->artisan('instagram:check-accounts')->assertSuccessful();
    $this->artisan('instagram:check-accounts')->assertSuccessful();

    expect($account->fresh()->status)->toBe('error');
    Notification::assertSentToTimes($this->owner, InstagramReconnectRequired::class, 1);
});

it('handles deauthorize and data deletion callbacks', function () {
    $account = igAccount($this->shop);
    InstagramConversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'instagram_account_id' => $account->id, 'igsid' => 'Z']);

    $this->post('/api/v1/webhooks/meta/instagram/deauthorize', ['signed_request' => 'x.y'])->assertStatus(400);
    $this->post('/api/v1/webhooks/meta/instagram/deauthorize', ['signed_request' => igSigned(['user_id' => 'APP1'])])->assertOk();
    expect($account->fresh()->access_token)->toBeNull()->and($account->fresh()->status)->toBe('disconnected');

    $res = $this->post('/api/v1/webhooks/meta/instagram/data-deletion', ['signed_request' => igSigned(['user_id' => 'IG1'])])->assertOk();
    expect(InstagramAccount::withoutTenantScope()->count())->toBe(0)->and(InstagramConversation::withoutTenantScope()->count())->toBe(0);
    $this->getJson(parse_url($res->json('url'), PHP_URL_PATH))->assertOk()->assertJsonPath('status', 'completed')
        ->assertJsonPath('details', fn ($d) => str_contains($d, 'Instagram'));
});

it('disconnects but keeps leads and leaves shared accounts subscribed', function () {
    $mine = igAccount($this->shop);
    igAccount($this->otherShop);
    Lead::factory()->create(['tenant_id' => $this->shop->id, 'external_source' => 'instagram_dm', 'external_id' => 'IG1:X']);
    fakeInstagram([]);

    $this->actingAs($this->owner, 'web')->deleteJson("/api/v1/integrations/instagram/accounts/{$mine->id}")->assertOk()->assertJsonCount(0, 'data.accounts');

    expect(InstagramAccount::withoutTenantScope()->where('tenant_id', $this->otherShop->id)->value('is_subscribed'))->toBeTrue()
        ->and(Lead::withoutTenantScope()->where('external_id', 'IG1:X')->exists())->toBeTrue();
    Http::assertNothingSent();

    // दूसरे workspace का account delete नहीं कर सकता
    $theirs = InstagramAccount::withoutTenantScope()->where('tenant_id', $this->otherShop->id)->first();
    $this->deleteJson("/api/v1/integrations/instagram/accounts/{$theirs->id}")->assertNotFound();
});
