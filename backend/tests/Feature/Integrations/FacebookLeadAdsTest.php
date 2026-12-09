<?php

use App\Enums\LeadStatus;
use App\Enums\WebhookEventStatus;
use App\Models\FacebookLeadForm;
use App\Models\FacebookPage;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSource;
use App\Models\Role;
use App\Models\WebhookEvent;
use App\Notifications\FacebookReconnectRequired;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

const FB_SECRET = 'test-app-secret';
const FB_GRAPH = 'https://graph.facebook.com/v23.0/';

/**
 * Graph API fake: path (बिना version) → response array / callable(HttpRequest) / [status, body]।
 * जो path नहीं दिया वो 404 error (ताकि अनचाही call पकड़ में आए)।
 */
function fakeGraph(array $routes): void
{
    Http::fake(function (HttpRequest $request) use ($routes) {
        $path = strtok(str_replace(FB_GRAPH, '', $request->url()), '?');
        $key = strtoupper($request->method()).' '.$path;
        $route = $routes[$key] ?? $routes[$path] ?? null;
        if ($route === null) {
            return Http::response(['error' => ['message' => "Unfaked: {$key}", 'code' => 100]], 404);
        }
        $result = is_callable($route) ? $route($request) : $route;

        return isset($result[0]) && is_int($result[0]) ? Http::response($result[1], $result[0]) : Http::response($result);
    });
}

function fbLead(string $id, array $fields, array $extra = []): array
{
    return [
        'id' => $id,
        'created_time' => '2026-06-15T10:00:00+0000',
        'form_id' => 'F1',
        'campaign_name' => 'Diwali Sale',
        'ad_name' => 'Carousel A',
        'platform' => 'fb',
        'is_organic' => false,
        'field_data' => collect($fields)->map(fn ($v, $k) => ['name' => $k, 'values' => [$v]])->values()->all(),
        ...$extra,
    ];
}

/** Meta जैसा signed webhook POST */
function postLeadgen($test, string $pageId, string $leadgenId, string $formId = 'F1')
{
    $body = json_encode(['object' => 'page', 'entry' => [['id' => $pageId, 'time' => 1, 'changes' => [[
        'field' => 'leadgen',
        'value' => ['leadgen_id' => $leadgenId, 'page_id' => $pageId, 'form_id' => $formId, 'created_time' => 1],
    ]]]]]);

    return $test->call('POST', '/api/v1/webhooks/meta/leadgen', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, FB_SECRET),
    ], $body);
}

function signedRequest(array $data): string
{
    $enc = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $payload = $enc(json_encode(['algorithm' => 'HMAC-SHA256', ...$data]));

    return $enc(hash_hmac('sha256', $payload, FB_SECRET, true)).'.'.$payload;
}

/** सीधे DB में जुड़ा हुआ page (OAuth दोहराए बिना) */
function connectedPage($tenant, string $pageId = 'P1', bool $subscribed = true): FacebookPage
{
    $integration = Integration::withoutTenantScope()->create([
        'tenant_id' => $tenant->id, 'provider' => Integration::FACEBOOK_LEAD_ADS, 'name' => 'Facebook Lead Ads',
        'status' => 'active', 'credentials' => ['user_token' => 'USER-TOKEN'], 'settings' => ['fb_user_id' => 'FBU1', 'fb_user_name' => 'Asha'],
    ]);
    $page = FacebookPage::withoutTenantScope()->create([
        'tenant_id' => $tenant->id, 'integration_id' => $integration->id, 'page_id' => $pageId, 'name' => 'Asha Interiors',
        'access_token' => "PAGE-TOKEN-{$tenant->id}", 'is_subscribed' => $subscribed, 'status' => 'active',
    ]);
    FacebookLeadForm::withoutTenantScope()->create(['tenant_id' => $tenant->id, 'facebook_page_id' => $page->id, 'form_id' => 'F1', 'name' => 'Kitchen enquiry']);

    return $page;
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config([
        'services.meta.app_id' => '1234',
        'services.meta.app_secret' => FB_SECRET,
        'services.meta.webhook_verify_token' => 'verify-me',
        'services.meta.graph_version' => 'v23.0',
    ]);

    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');
});

it('builds the Facebook Login URL with the lead ads permissions and a bound state', function () {
    $url = $this->actingAs($this->owner, 'web')->postJson('/api/v1/integrations/facebook/connect')->assertOk()->json('url');

    parse_str(parse_url($url, PHP_URL_QUERY), $q);
    expect($url)->toStartWith('https://www.facebook.com/v23.0/dialog/oauth')
        ->and($q['client_id'])->toBe('1234')
        ->and($q['redirect_uri'])->toEndWith('/integrations/facebook/callback')
        ->and(explode(',', $q['scope']))->toContain('leads_retrieval', 'pages_manage_metadata', 'pages_show_list', 'pages_manage_ads')
        ->and(Cache::get("fb_oauth:{$q['state']}"))->toBe(['tenant_id' => $this->shop->id, 'user_id' => $this->owner->id]);

    // Agent (integrations.manage नहीं)
    freshBrowser();
    $this->actingAs($this->agent, 'web')->postJson('/api/v1/integrations/facebook/connect')->assertForbidden();

    // App configure नहीं
    config(['services.meta.app_id' => null]);
    freshBrowser();
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/integrations/facebook/connect')->assertUnprocessable();
});

it('completes OAuth, stores tokens encrypted and never returns them', function () {
    fakeGraph([
        'oauth/access_token' => fn (HttpRequest $r) => isset($r->data()['code']) ? ['access_token' => 'SHORT'] : ['access_token' => 'LONG-USER-TOKEN', 'expires_in' => 5183944],
        'debug_token' => ['data' => ['is_valid' => true, 'app_id' => '1234', 'expires_at' => now()->addDays(60)->timestamp, 'data_access_expires_at' => now()->addDays(90)->timestamp,
            'scopes' => ['pages_show_list', 'pages_read_engagement', 'pages_manage_metadata', 'pages_manage_ads', 'leads_retrieval']]],
        'me' => ['id' => 'FBU1', 'name' => 'Asha Owner'],
        'me/accounts' => ['data' => [
            ['id' => 'P1', 'name' => 'Asha Interiors', 'access_token' => 'PAGE-SECRET-1', 'tasks' => ['MANAGE', 'ADVERTISE']],
            ['id' => 'P2', 'name' => 'Asha Decor', 'access_token' => 'PAGE-SECRET-2', 'tasks' => ['ADVERTISE']],
        ]],
    ]);

    $url = $this->actingAs($this->owner, 'web')->postJson('/api/v1/integrations/facebook/connect')->json('url');
    parse_str(parse_url($url, PHP_URL_QUERY), $q);

    // गलत state → 422 (CSRF / दूसरे workspace का link)
    $this->postJson('/api/v1/integrations/facebook/callback', ['code' => 'abc', 'state' => 'forged'])->assertUnprocessable()->assertJsonValidationErrors('state');

    $res = $this->postJson('/api/v1/integrations/facebook/callback', ['code' => 'abc', 'state' => $q['state']])->assertOk();
    expect($res->json('data.connected'))->toBeTrue()
        ->and($res->json('data.integration.facebook_user'))->toBe('Asha Owner')
        ->and(collect($res->json('data.pages'))->pluck('name')->all())->toBe(['Asha Decor', 'Asha Interiors'])
        ->and($res->getContent())->not->toContain('PAGE-SECRET')->not->toContain('LONG-USER-TOKEN');

    // DB में encrypted — plain text नहीं
    $raw = DB::table('facebook_pages')->where('page_id', 'P1')->value('access_token');
    expect($raw)->not->toContain('PAGE-SECRET-1')
        ->and(FacebookPage::withoutTenantScope()->where('page_id', 'P1')->first()->access_token)->toBe('PAGE-SECRET-1')
        ->and(DB::table('integrations')->value('credentials'))->not->toContain('LONG-USER-TOKEN');

    // State एक बार ही चलता है
    $this->postJson('/api/v1/integrations/facebook/callback', ['code' => 'abc', 'state' => $q['state']])->assertUnprocessable();

    // हर token call में appsecret_proof, token header में (URL में नहीं)
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'me/accounts')
        && ! str_contains($r->url(), 'LONG-USER-TOKEN')
        && $r->hasHeader('Authorization', 'Bearer LONG-USER-TOKEN')
        && ($r->data()['appsecret_proof'] ?? null) === hash_hmac('sha256', 'LONG-USER-TOKEN', FB_SECRET));
});

it('rejects a login where required permissions were declined', function () {
    fakeGraph([
        'oauth/access_token' => ['access_token' => 'T'],
        'debug_token' => ['data' => ['is_valid' => true, 'app_id' => '1234', 'scopes' => ['pages_show_list']]],
    ]);
    $url = $this->actingAs($this->owner, 'web')->postJson('/api/v1/integrations/facebook/connect')->json('url');
    parse_str(parse_url($url, PHP_URL_QUERY), $q);

    $this->postJson('/api/v1/integrations/facebook/callback', ['code' => 'abc', 'state' => $q['state']])
        ->assertUnprocessable()->assertJsonValidationErrors('scopes');
    expect(Integration::withoutTenantScope()->count())->toBe(0);
});

it('subscribes a page to leadgen webhooks and syncs its forms', function () {
    $page = connectedPage($this->shop, subscribed: false);
    fakeGraph([
        'POST P1/subscribed_apps' => ['success' => true],
        'P1/leadgen_forms' => ['data' => [['id' => 'F1', 'name' => 'Kitchen enquiry', 'status' => 'ACTIVE'], ['id' => 'F2', 'name' => 'Old offer', 'status' => 'ARCHIVED']]],
    ]);

    $res = $this->actingAs($this->owner, 'web')->postJson("/api/v1/integrations/facebook/pages/{$page->id}/subscribe")->assertOk();

    expect($res->json('data.pages.0.is_subscribed'))->toBeTrue()
        ->and(collect($res->json('data.pages.0.forms'))->pluck('name')->all())->toBe(['Kitchen enquiry', 'Old offer']);
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && str_contains($r->url(), 'P1/subscribed_apps') && $r->data()['subscribed_fields'] === 'leadgen');

    // दूसरे workspace का owner इस page को छू नहीं सकता
    freshBrowser();
    $this->actingAs($this->other, 'web')->postJson("/api/v1/integrations/facebook/pages/{$page->id}/subscribe")->assertNotFound();
    $form = FacebookLeadForm::withoutTenantScope()->where('form_id', 'F1')->first();
    $this->patchJson("/api/v1/integrations/facebook/forms/{$form->id}", ['is_enabled' => false])->assertNotFound();
});

it('verifies the webhook subscription challenge', function () {
    $this->get('/api/v1/webhooks/meta/leadgen?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=12345')
        ->assertOk()->assertSee('12345');
    $this->get('/api/v1/webhooks/meta/leadgen?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=12345')->assertForbidden();
});

it('imports a webhook lead with source, UTM, form details and auto-assignment', function () {
    $page = connectedPage($this->shop);
    FacebookLeadForm::withoutTenantScope()->where('form_id', 'F1')->update(['assigned_user_id' => $this->agent->id]);
    fakeGraph(['L100' => fbLead('L100', ['full_name' => 'Ravi Kumar', 'phone_number' => '+91 98765 43210', 'email' => 'Ravi@Example.com', 'city' => 'Pune', 'budget?' => '5 lakh'])]);

    postLeadgen($this, 'P1', 'L100')->assertOk()->assertSee('EVENT_RECEIVED');

    $lead = Lead::withoutTenantScope()->firstOrFail();
    expect($lead->tenant_id)->toBe($this->shop->id)
        ->and($lead->name)->toBe('Ravi Kumar')
        ->and($lead->phone)->toBe('+919876543210')
        ->and($lead->email)->toBe('ravi@example.com')
        ->and($lead->requirement)->toContain('City: Pune')->toContain('Budget?: 5 lakh')
        ->and($lead->lead_source_id)->toBe(LeadSource::withoutTenantScope()->where('tenant_id', $this->shop->id)->where('slug', 'facebook')->value('id'))
        ->and([$lead->utm_source, $lead->utm_medium, $lead->utm_campaign])->toBe(['facebook', 'paid_social', 'diwali sale'])
        ->and($lead->external_id)->toBe('L100')
        ->and($lead->assigned_user_id)->toBe($this->agent->id)
        ->and($lead->created_by)->toBeNull()
        ->and($lead->custom_attributes['facebook'])->toMatchArray(['form' => 'Kitchen enquiry', 'ad' => 'Carousel A', 'page' => 'Asha Interiors'])
        ->and(FacebookLeadForm::withoutTenantScope()->first()->leads_count)->toBe(1)
        ->and(WebhookEvent::query()->first()->status)->toBe(WebhookEventStatus::Processed);

    // Meta वही webhook दोबारा भेजे (retry) → कोई नई lead नहीं
    postLeadgen($this, 'P1', 'L100')->assertOk();
    expect(Lead::withoutTenantScope()->count())->toBe(1)->and(WebhookEvent::query()->count())->toBe(1);
});

it('rejects webhooks without a valid Meta signature', function () {
    connectedPage($this->shop);
    $body = json_encode(['object' => 'page', 'entry' => []]);

    $this->call('POST', '/api/v1/webhooks/meta/leadgen', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=forged'], $body)->assertForbidden();
    $this->call('POST', '/api/v1/webhooks/meta/leadgen', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertForbidden();
    expect(WebhookEvent::query()->count())->toBe(0);
});

it('detects duplicate leads by phone or email but reopens closed ones as new', function () {
    connectedPage($this->shop);
    Lead::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'Ravi (existing)', 'phone' => '+919876543210', 'status' => LeadStatus::Contacted]);
    Lead::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'Old customer', 'email' => 'old@example.com', 'status' => LeadStatus::Converted]);
    fakeGraph([
        'L1' => fbLead('L1', ['full_name' => 'Ravi', 'phone_number' => '09876543210', 'need' => 'Wardrobe']),
        'L2' => fbLead('L2', ['full_name' => 'Old Customer', 'email' => 'OLD@example.com']),
    ]);
    $this->shop->forceFill(['country_code' => 'IN'])->save();

    postLeadgen($this, 'P1', 'L1');
    postLeadgen($this, 'P1', 'L2');

    // L1: open lead मौजूद → नई नहीं, timeline में दर्ज
    $existing = Lead::withoutTenantScope()->where('name', 'Ravi (existing)')->first();
    expect(Lead::withoutTenantScope()->where('external_id', 'L1')->exists())->toBeFalse()
        ->and(LeadActivity::withoutTenantScope()->where('lead_id', $existing->id)->where('description', 'like', 'Submitted again via Facebook%')->count())->toBe(1)
        ->and($existing->fresh()->custom_attributes['facebook']['duplicate_leadgen_ids'])->toBe(['L1'])
        ->and(FacebookLeadForm::withoutTenantScope()->first()->duplicates_count)->toBe(1);

    // L2: पुरानी lead converted थी → नया मौका, नई lead
    expect(Lead::withoutTenantScope()->where('external_id', 'L2')->value('email'))->toBe('old@example.com');
});

it('delivers a page lead only to workspaces that subscribed that page', function () {
    connectedPage($this->shop);
    connectedPage($this->otherShop);   // वही page दूसरे business में भी
    [, $third] = createTenantMember('owner@third.test', 'Third');
    connectedPage($third, subscribed: false);

    fakeGraph(['L9' => function (HttpRequest $r) {
        // हर workspace अपने ही page token से माँगे
        expect($r->header('Authorization')[0])->toStartWith('Bearer PAGE-TOKEN-');

        return fbLead('L9', ['full_name' => 'Meera', 'email' => 'meera@example.com']);
    }]);

    postLeadgen($this, 'P1', 'L9');

    expect(Lead::withoutTenantScope()->where('external_id', 'L9')->pluck('tenant_id')->sort()->values()->all())
        ->toBe(collect([$this->shop->id, $this->otherShop->id])->sort()->values()->all());
    Http::assertSentCount(2);
});

it('skips disabled forms', function () {
    connectedPage($this->shop);
    FacebookLeadForm::withoutTenantScope()->update(['is_enabled' => false]);
    fakeGraph([]);

    postLeadgen($this, 'P1', 'L5');

    expect(Lead::withoutTenantScope()->count())->toBe(0)
        ->and(WebhookEvent::query()->first()->error)->toBe('form_disabled');
    Http::assertNothingSent();
});

it('flags the page for reconnection when the token is revoked', function () {
    Notification::fake();
    $page = connectedPage($this->shop);
    Integration::withoutTenantScope()->update(['connected_by' => $this->owner->id]);
    fakeGraph(['L7' => [400, ['error' => ['message' => 'Error validating access token: The user has changed the password.', 'code' => 190]]]]);

    postLeadgen($this, 'P1', 'L7');

    expect($page->fresh()->status)->toBe('error')
        ->and($page->fresh()->last_error)->toContain('changed the password')
        ->and(Integration::withoutTenantScope()->first()->status->value)->toBe('error')
        ->and(Lead::withoutTenantScope()->count())->toBe(0);

    // Daily health check → एक email (दोबारा नहीं)
    fakeGraph(['debug_token' => ['data' => ['is_valid' => false, 'error' => ['message' => 'Session has expired']]]]);
    $page->forceFill(['status' => 'active'])->save();
    $this->artisan('facebook:check-connections')->assertSuccessful();
    $this->artisan('facebook:check-connections')->assertSuccessful();

    expect($page->fresh()->status)->toBe('error');
    Notification::assertSentToTimes($this->owner, FacebookReconnectRequired::class, 1);

    // UI में "reconnect" दिखता है
    $this->actingAs($this->owner, 'web')->getJson('/api/v1/integrations/facebook')->assertOk()
        ->assertJsonPath('data.pages.0.status', 'error')
        ->assertJsonPath('data.integration.status', 'error');
});

it('imports recent leads for a form without duplicating', function () {
    $page = connectedPage($this->shop);
    fakeGraph(['F1/leads' => ['data' => [
        fbLead('L21', ['full_name' => 'A One', 'email' => 'a1@example.com']),
        fbLead('L20', ['full_name' => 'B Two', 'email' => 'b2@example.com']),
    ]]]);
    $form = FacebookLeadForm::withoutTenantScope()->first();

    $this->actingAs($this->owner, 'web')->postJson("/api/v1/integrations/facebook/forms/{$form->id}/import")->assertStatus(202);
    $this->postJson("/api/v1/integrations/facebook/forms/{$form->id}/import")->assertStatus(202);

    expect(Lead::withoutTenantScope()->where('tenant_id', $this->shop->id)->orderBy('id')->pluck('external_id')->all())->toBe(['L20', 'L21'])
        ->and($form->fresh()->leads_count)->toBe(2);
});

it('updates form settings with a member of this workspace only', function () {
    connectedPage($this->shop);
    $form = FacebookLeadForm::withoutTenantScope()->first();

    $this->actingAs($this->owner, 'web')
        ->patchJson("/api/v1/integrations/facebook/forms/{$form->id}", ['assigned_user_id' => $this->other->ulid])
        ->assertUnprocessable()->assertJsonValidationErrors('assigned_user_id');
    $this->patchJson("/api/v1/integrations/facebook/forms/{$form->id}", ['assigned_user_id' => $this->agent->ulid, 'is_enabled' => false])
        ->assertOk()->assertJsonPath('data.pages.0.forms.0.assigned_user.name', $this->agent->name)
        ->assertJsonPath('data.pages.0.forms.0.is_enabled', false);
});

it('handles deauthorize and data deletion callbacks from Meta', function () {
    $page = connectedPage($this->shop);

    $this->post('/api/v1/webhooks/meta/deauthorize', ['signed_request' => 'bad.sig'])->assertStatus(400);
    $this->post('/api/v1/webhooks/meta/deauthorize', ['signed_request' => signedRequest(['user_id' => 'FBU1'])])->assertOk();
    expect($page->fresh()->access_token)->toBeNull()
        ->and($page->fresh()->is_subscribed)->toBeFalse()
        ->and(Integration::withoutTenantScope()->first()->credentials)->toBeNull();

    $res = $this->post('/api/v1/webhooks/meta/data-deletion', ['signed_request' => signedRequest(['user_id' => 'FBU1'])])->assertOk();
    expect(FacebookPage::withoutTenantScope()->count())->toBe(0);
    $this->getJson(parse_url($res->json('url'), PHP_URL_PATH))->assertOk()->assertJsonPath('status', 'completed')
        ->assertJsonPath('confirmation_code', $res->json('confirmation_code'));
});

it('disconnects, keeps existing leads, and only unsubscribes pages not shared with another workspace', function () {
    connectedPage($this->shop);
    connectedPage($this->otherShop);
    Lead::factory()->create(['tenant_id' => $this->shop->id, 'external_source' => 'facebook_lead_ads', 'external_id' => 'X1']);
    fakeGraph(['DELETE P1/subscribed_apps' => ['success' => true]]);

    $this->actingAs($this->owner, 'web')->deleteJson('/api/v1/integrations/facebook')->assertOk()->assertJsonPath('data.connected', false);

    expect(FacebookPage::withoutTenantScope()->where('tenant_id', $this->shop->id)->count())->toBe(0)
        ->and(FacebookPage::withoutTenantScope()->where('tenant_id', $this->otherShop->id)->value('is_subscribed'))->toBeTrue()
        ->and(Lead::withoutTenantScope()->where('external_id', 'X1')->exists())->toBeTrue();
    Http::assertNothingSent();   // P1 दूसरे business में subscribed है → Meta से subscription नहीं हटाया
});
