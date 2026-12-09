<?php

use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSource;
use App\Models\Role;
use App\Models\TrackingLink;
use App\Models\TrackingLinkClick;
use App\Models\WebsiteForm;
use App\Models\YoutubeChannel;
use App\Notifications\YouTubeReconnectRequired;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

const YT_BROWSER = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148';

/** Google APIs fake: "token" | "revoke" | "channels" | "videos" | "playlistItems" | "reports" → response / callable / [status, body] */
function fakeGoogle(array $routes): void
{
    Http::swap(new HttpFactory(app('events')));
    Http::fake(function (HttpRequest $request) use ($routes) {
        $url = strtok($request->url(), '?');
        $key = match (true) {
            str_contains($url, 'oauth2.googleapis.com/token') => 'token',
            str_contains($url, 'oauth2.googleapis.com/revoke') => 'revoke',
            str_contains($url, 'youtubeanalytics.googleapis.com') => 'reports',
            default => basename($url),
        };
        $route = $routes[$key] ?? null;
        if ($route === null) {
            return Http::response(['error' => ['code' => 404, 'message' => "Unfaked: {$key}"]], 404);
        }
        $result = is_callable($route) ? $route($request) : $route;

        return isset($result[0]) && is_int($result[0]) ? Http::response($result[1], $result[0]) : Http::response($result);
    });
}

function ytChannel($tenant, array $attrs = []): YoutubeChannel
{
    return YoutubeChannel::withoutTenantScope()->create([
        'tenant_id' => $tenant->id, 'channel_id' => 'UC123', 'title' => 'Asha Interiors', 'uploads_playlist_id' => 'UU123',
        'access_token' => 'ACCESS', 'refresh_token' => 'REFRESH', 'token_expires_at' => now()->addHour(), 'status' => 'active',
        'statistics' => ['subscribers' => 1200, 'views' => 50000, 'videos' => 40], 'stats_synced_at' => now(), ...$attrs,
    ]);
}

function ytLink($tenant, array $attrs = []): TrackingLink
{
    return TrackingLink::withoutTenantScope()->create([
        'tenant_id' => $tenant->id, 'name' => 'Kitchen tour', 'destination_url' => 'https://asha.example/contact?ref=yt',
        'utm_source' => 'youtube', 'utm_medium' => 'video', 'utm_campaign' => 'diwali-sale', 'youtube_video_id' => 'dQw4w9WgXcQ',
        'video_title' => 'Kitchen tour 2026', 'placement' => 'description', ...$attrs,
    ]);
}

function ytForm($tenant, array $attrs = []): WebsiteForm
{
    return WebsiteForm::withoutTenantScope()->create(['tenant_id' => $tenant->id, 'name' => 'Contact page', ...$attrs]);
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config([
        'services.youtube.client_id' => 'google-client',
        'services.youtube.client_secret' => 'google-secret',
        'services.youtube.daily_quota' => 10000,
        'services.youtube.tenant_daily_quota' => 300,
        'services.youtube.tracking_base_url' => 'https://go.test/t',
    ]);
    Cache::flush();

    [$this->owner, $this->shop] = createTenantMember('owner@yt.test', 'Shop');
    [$this->agent] = createTenantMember('agent@yt.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@yt-other.test', 'Other');
});

it('starts Google sign-in with read-only scopes, PKCE and offline access', function () {
    $url = $this->actingAs($this->owner, 'web')->postJson('/api/v1/youtube/connect')->assertOk()->json('url');
    parse_str(parse_url($url, PHP_URL_QUERY), $q);

    expect($url)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth')
        ->and(explode(' ', $q['scope']))->toBe(['https://www.googleapis.com/auth/youtube.readonly', 'https://www.googleapis.com/auth/yt-analytics.readonly'])
        ->and($q['access_type'])->toBe('offline')
        ->and($q['code_challenge_method'])->toBe('S256')
        ->and(strlen($q['code_challenge']))->toBe(43)
        ->and(Cache::get("yt_oauth:{$q['state']}")['tenant_id'])->toBe($this->shop->id);

    freshBrowser();
    $this->actingAs($this->agent, 'web')->postJson('/api/v1/youtube/connect')->assertForbidden();
});

it('connects a channel, stores tokens encrypted and verifies the PKCE verifier', function () {
    $url = $this->actingAs($this->owner, 'web')->postJson('/api/v1/youtube/connect')->json('url');
    parse_str(parse_url($url, PHP_URL_QUERY), $q);
    $verifier = Cache::get("yt_oauth:{$q['state']}")['verifier'];
    fakeGoogle([
        'token' => fn (HttpRequest $r) => ['access_token' => 'ACCESS-1', 'refresh_token' => 'REFRESH-SECRET', 'expires_in' => 3599,
            'scope' => 'https://www.googleapis.com/auth/youtube.readonly https://www.googleapis.com/auth/yt-analytics.readonly',
            'verifier_ok' => rtrim(strtr(base64_encode(hash('sha256', $r->data()['code_verifier'], true)), '+/', '-_'), '=') === $q['code_challenge']],
        'channels' => ['items' => [['id' => 'UC123', 'snippet' => ['title' => 'Asha Interiors', 'customUrl' => '@asha'], 'statistics' => ['subscriberCount' => '1200', 'viewCount' => '50000', 'videoCount' => '40'], 'contentDetails' => ['relatedPlaylists' => ['uploads' => 'UU123']]]]],
    ]);

    $res = $this->postJson('/api/v1/youtube/callback', ['code' => 'abc', 'state' => $q['state']])->assertOk();

    expect($res->json('data.channels.0.title'))->toBe('Asha Interiors')
        ->and($res->json('data.channels.0.statistics.subscribers'))->toBe(1200)
        ->and($res->getContent())->not->toContain('REFRESH-SECRET')
        ->and(DB::table('youtube_channels')->value('refresh_token'))->not->toContain('REFRESH-SECRET')
        ->and(YoutubeChannel::withoutTenantScope()->first()->refresh_token)->toBe('REFRESH-SECRET')
        ->and($res->json('data.quota.used'))->toBe(1);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'oauth2.googleapis.com/token') && $r->data()['code_verifier'] === $verifier);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/channels') && $r->hasHeader('Authorization', 'Bearer ACCESS-1') && ! str_contains($r->url(), 'ACCESS-1'));
});

it('refuses partial consent and accounts without a channel', function () {
    $start = function () {
        $url = $this->actingAs($this->owner, 'web')->postJson('/api/v1/youtube/connect')->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);

        return $q['state'];
    };

    fakeGoogle(['token' => ['access_token' => 'A', 'refresh_token' => 'R', 'scope' => 'https://www.googleapis.com/auth/youtube.readonly'], 'revoke' => []]);
    $this->postJson('/api/v1/youtube/callback', ['code' => 'x', 'state' => $start()])->assertUnprocessable()->assertJsonValidationErrors('scopes');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'revoke'));

    fakeGoogle([
        'token' => ['access_token' => 'A', 'refresh_token' => 'R', 'scope' => implode(' ', config('services.youtube.scopes'))],
        'channels' => ['items' => []],
        'revoke' => [],
    ]);
    $this->postJson('/api/v1/youtube/callback', ['code' => 'x', 'state' => $start()])->assertUnprocessable()->assertJsonValidationErrors('channel');
    $this->postJson('/api/v1/youtube/callback', ['code' => 'x', 'state' => 'forged'])->assertUnprocessable()->assertJsonValidationErrors('state');

    expect(YoutubeChannel::withoutTenantScope()->count())->toBe(0);
});

it('shows YouTube Analytics metrics and caches them', function () {
    $channel = ytChannel($this->shop);
    fakeGoogle([
        'reports' => fn (HttpRequest $r) => match ($r->data()['dimensions']) {
            'day' => ['columnHeaders' => array_map(fn ($n) => ['name' => $n], ['day', 'views', 'estimatedMinutesWatched', 'averageViewDuration', 'subscribersGained', 'subscribersLost', 'likes', 'comments', 'shares']),
                'rows' => [['2026-12-01', 100, 300, 120, 5, 1, 10, 2, 3], ['2026-12-02', 300, 900, 200, 7, 0, 20, 4, 6]]],
            'insightTrafficSourceType' => ['columnHeaders' => [['name' => 'insightTrafficSourceType'], ['name' => 'views']], 'rows' => [['YT_SEARCH', 250], ['EXT_URL', 150]]],
            'video' => ['columnHeaders' => [['name' => 'video'], ['name' => 'views'], ['name' => 'estimatedMinutesWatched'], ['name' => 'averageViewDuration']], 'rows' => [['dQw4w9WgXcQ', 400, 1200, 180]]],
        },
        'videos' => ['items' => [['id' => 'dQw4w9WgXcQ', 'snippet' => ['title' => 'Kitchen tour 2026'], 'statistics' => ['viewCount' => '400']]]],
    ]);

    $res = $this->actingAs($this->owner, 'web')->getJson("/api/v1/youtube/channels/{$channel->id}/analytics?days=28")->assertOk();
    expect($res->json('data.totals'))->toMatchArray(['views' => 400, 'watch_minutes' => 1200, 'subscribers_gained' => 12, 'subscribers_lost' => 1, 'average_view_duration' => 180])
        ->and($res->json('data.traffic_sources.1'))->toBe(['source' => 'EXT_URL', 'views' => 150])
        ->and($res->json('data.top_videos.0.title'))->toBe('Kitchen tour 2026');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'youtubeanalytics') && $r->data()['ids'] === 'channel==MINE');

    $calls = count(Http::recorded());
    $this->getJson("/api/v1/youtube/channels/{$channel->id}/analytics?days=28")->assertOk();
    expect(count(Http::recorded()))->toBe($calls);   // cache

    // दूसरे workspace का channel → 404
    freshBrowser();
    $this->actingAs($this->other, 'web')->getJson("/api/v1/youtube/channels/{$channel->id}/analytics")->assertNotFound();
});

it('refreshes expired access tokens and flags revoked Google access', function () {
    Notification::fake();
    $channel = ytChannel($this->shop, ['token_expires_at' => now()->subMinute(), 'connected_by' => $this->owner->id]);
    fakeGoogle([
        'token' => ['access_token' => 'ACCESS-NEW', 'expires_in' => 3600],
        'playlistItems' => ['items' => [['contentDetails' => ['videoId' => 'dQw4w9WgXcQ']]]],
        'videos' => ['items' => [['id' => 'dQw4w9WgXcQ', 'snippet' => ['title' => 'Kitchen tour'], 'statistics' => ['viewCount' => '9']]]],
    ]);

    $this->actingAs($this->owner, 'web')->getJson("/api/v1/youtube/channels/{$channel->id}/videos")->assertOk()->assertJsonPath('data.0.title', 'Kitchen tour');
    expect($channel->fresh()->access_token)->toBe('ACCESS-NEW')->and($channel->fresh()->refresh_token)->toBe('REFRESH');

    // refresh token रद्द (invalid_grant) → reconnect + एक email
    $channel->fresh()->forceFill(['token_expires_at' => now()->subMinute()])->save();
    fakeGoogle(['token' => [400, ['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.']]]);
    $this->artisan('youtube:check-channels')->assertSuccessful();
    $this->artisan('youtube:check-channels')->assertSuccessful();

    expect($channel->fresh()->status)->toBe('error');
    Notification::assertSentToTimes($this->owner, YouTubeReconnectRequired::class, 1);
    $this->getJson("/api/v1/youtube/channels/{$channel->id}/analytics")->assertStatus(409)->assertJsonPath('reason', 'reconnect');
});

it('enforces the workspace quota share and Google quota errors', function () {
    $channel = ytChannel($this->shop);
    config(['services.youtube.tenant_daily_quota' => 2]);
    fakeGoogle(['channels' => ['items' => [['id' => 'UC123', 'snippet' => ['title' => 'Asha'], 'statistics' => [], 'contentDetails' => []]]]]);

    $this->actingAs($this->owner, 'web')->postJson("/api/v1/youtube/channels/{$channel->id}/sync")->assertOk();
    $this->postJson("/api/v1/youtube/channels/{$channel->id}/sync")->assertOk();
    $this->postJson("/api/v1/youtube/channels/{$channel->id}/sync")->assertStatus(429)->assertJsonPath('reason', 'quota');
    expect(count(Http::recorded()))->toBe(2);

    // Google ने quotaExceeded लौटाया → सारी Data API calls दिन भर बंद
    config(['services.youtube.tenant_daily_quota' => 300]);
    fakeGoogle(['channels' => [403, ['error' => ['code' => 403, 'message' => 'quota', 'errors' => [['reason' => 'quotaExceeded']]]]]]);
    $this->postJson("/api/v1/youtube/channels/{$channel->id}/sync")->assertStatus(429);
    $this->postJson("/api/v1/youtube/channels/{$channel->id}/sync")->assertStatus(429);
    expect(count(Http::recorded()))->toBe(1)
        ->and($channel->fresh()->status)->toBe('active');   // quota ≠ reconnect
});

it('creates tracking links from YouTube URLs with UTM parameters', function () {
    $res = $this->actingAs($this->owner, 'web')->postJson('/api/v1/tracking-links', [
        'name' => 'Kitchen tour',
        'destination_url' => 'https://asha.example/contact?ref=yt',
        'video' => 'https://youtu.be/dQw4w9WgXcQ?t=10',
        'utm_campaign' => 'Diwali Sale',
    ])->assertCreated();

    expect($res->json('data.youtube_video_id'))->toBe('dQw4w9WgXcQ')
        ->and($res->json('data.short_url'))->toStartWith('https://go.test/t/')
        ->and($res->json('data.utm_campaign'))->toBe('diwali-sale')
        ->and($res->json('data.final_url'))->toBe('https://asha.example/contact?ref=yt&utm_source=youtube&utm_medium=video&utm_campaign=diwali-sale&utm_content=dQw4w9WgXcQ');

    $this->postJson('/api/v1/tracking-links', ['name' => 'x', 'destination_url' => 'javascript:alert(1)'])->assertUnprocessable()->assertJsonValidationErrors('destination_url');
    $this->postJson('/api/v1/tracking-links', ['name' => 'x', 'destination_url' => 'https://a.example', 'video' => 'https://vimeo.com/1'])->assertUnprocessable()->assertJsonValidationErrors('video');

    freshBrowser();
    $this->actingAs($this->agent, 'web')->postJson('/api/v1/tracking-links', ['name' => 'x', 'destination_url' => 'https://a.example'])->assertForbidden();
});

it('counts clicks without storing personal data and redirects with a click id', function () {
    $link = ytLink($this->shop);

    $res = $this->withHeaders(['User-Agent' => YT_BROWSER, 'Referer' => 'https://m.youtube.com/watch?v=dQw4w9WgXcQ'])->get("/api/public/t/{$link->code}")->assertRedirect();
    $location = $res->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $q);

    $click = TrackingLinkClick::withoutTenantScope()->firstOrFail();
    expect($location)->toStartWith('https://asha.example/contact?')
        ->and($q)->toMatchArray(['ref' => 'yt', 'utm_source' => 'youtube', 'utm_campaign' => 'diwali-sale', 'utm_content' => 'dQw4w9WgXcQ', 'ytc' => $click->click_id])
        ->and($click->referrer_host)->toBe('m.youtube.com')
        ->and($click->is_mobile)->toBeTrue()
        ->and(array_keys($click->getAttributes()))->not->toContain('ip_address')
        ->and($link->fresh()->clicks_count)->toBe(1);

    // Link preview bots गिने नहीं जाते; inactive link फिर भी redirect करता है
    $this->withHeaders(['User-Agent' => 'facebookexternalhit/1.1'])->get("/api/public/t/{$link->code}")->assertRedirect();
    $link->forceFill(['is_active' => false])->save();
    $this->withHeaders(['User-Agent' => YT_BROWSER])->get("/api/public/t/{$link->code}")->assertRedirect();
    expect($link->fresh()->clicks_count)->toBe(1);

    $this->get('/api/public/t/nope123')->assertNotFound();
});

it('turns a website form submission into an attributed YouTube lead', function () {
    $link = ytLink($this->shop);
    $form = ytForm($this->shop, ['allowed_domains' => ['asha.example'], 'assigned_user_id' => $this->agent->id]);
    $this->shop->forceFill(['country_code' => 'IN'])->save();
    $this->withHeaders(['User-Agent' => YT_BROWSER])->get("/api/public/t/{$link->code}");
    $clickId = TrackingLinkClick::withoutTenantScope()->value('click_id');

    $this->withHeaders(['Origin' => 'https://www.asha.example'])->postJson("/api/public/forms/{$form->public_key}", [
        'name' => 'Ravi Kumar', 'phone' => '98765 43210', 'message' => 'Need a modular kitchen', 'ytc' => $clickId, 'page_url' => 'https://www.asha.example/contact',
    ])->assertCreated()->assertHeader('Access-Control-Allow-Origin', '*');

    $lead = Lead::withoutTenantScope()->firstOrFail();
    expect($lead->tenant_id)->toBe($this->shop->id)
        ->and($lead->phone)->toBe('+919876543210')
        ->and($lead->lead_source_id)->toBe(LeadSource::withoutTenantScope()->where('tenant_id', $this->shop->id)->where('slug', 'youtube')->value('id'))
        ->and([$lead->utm_source, $lead->utm_medium, $lead->utm_campaign])->toBe(['youtube', 'video', 'diwali-sale'])
        ->and($lead->assigned_user_id)->toBe($this->agent->id)
        ->and($lead->custom_attributes['tracking'])->toMatchArray(['link' => 'Kitchen tour', 'youtube_video_id' => 'dQw4w9WgXcQ', 'click_id' => $clickId])
        ->and($link->fresh()->leads_count)->toBe(1)
        ->and(TrackingLinkClick::withoutTenantScope()->value('lead_id'))->toBe($lead->id)
        ->and($form->fresh()->submissions_count)->toBe(1);

    // वही व्यक्ति दोबारा → duplicate, timeline में दर्ज
    $this->withHeaders(['Origin' => 'https://asha.example'])->postJson("/api/public/forms/{$form->public_key}", ['phone' => '+91 98765-43210', 'message' => 'Any update?'])->assertCreated();
    expect(Lead::withoutTenantScope()->count())->toBe(1)
        ->and(LeadActivity::withoutTenantScope()->where('lead_id', $lead->id)->where('description', 'like', 'Submitted website form again%')->count())->toBe(1);
});

it('attributes UTM-only submissions and falls back to Website', function () {
    $form = ytForm($this->shop);

    $this->postJson("/api/public/forms/{$form->public_key}", ['email' => 'a@example.com', 'utm_source' => 'yt', 'utm_campaign' => 'Shorts Promo'])->assertCreated();
    $this->postJson("/api/public/forms/{$form->public_key}", ['email' => 'b@example.com'])->assertCreated();

    $sources = Lead::withoutTenantScope()->orderBy('id')->get()->map(fn ($l) => LeadSource::withoutTenantScope()->find($l->lead_source_id)->slug)->all();
    expect($sources)->toBe(['youtube', 'website'])
        ->and(Lead::withoutTenantScope()->orderBy('id')->value('utm_campaign'))->toBe('shorts promo');
});

it('protects public forms with domain checks, validation, honeypot and tenant isolation', function () {
    $form = ytForm($this->shop, ['allowed_domains' => ['asha.example']]);
    $otherLink = ytLink($this->otherShop);
    $this->withHeaders(['User-Agent' => YT_BROWSER])->get("/api/public/t/{$otherLink->code}");
    $foreignClick = TrackingLinkClick::withoutTenantScope()->value('click_id');

    $this->withHeaders(['Origin' => 'https://evil.example'])->postJson("/api/public/forms/{$form->public_key}", ['email' => 'x@example.com'])->assertForbidden();
    $this->withHeaders(['Origin' => 'https://asha.example'])->postJson("/api/public/forms/{$form->public_key}", ['name' => 'No contact'])->assertUnprocessable();
    $this->withHeaders(['Origin' => 'https://asha.example'])->postJson("/api/public/forms/{$form->public_key}", ['email' => 'bot@example.com', '_hp' => 'filled'])->assertCreated();
    $this->postJson('/api/public/forms/wf_unknown', ['email' => 'x@example.com'])->assertNotFound();

    // दूसरे workspace का click id → इस workspace की lead से नहीं जुड़ता
    $this->withHeaders(['Origin' => 'https://asha.example'])->postJson("/api/public/forms/{$form->public_key}", ['email' => 'real@example.com', 'ytc' => $foreignClick])->assertCreated();

    $lead = Lead::withoutTenantScope()->sole();
    expect($lead->email)->toBe('real@example.com')
        ->and($lead->custom_attributes['tracking'])->not->toHaveKey('click_id')
        ->and($otherLink->fresh()->leads_count)->toBe(0);

    // CORS preflight
    $this->call('OPTIONS', "/api/public/forms/{$form->public_key}")->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
});

it('serves the embed script and rotates form keys', function () {
    $form = ytForm($this->shop);
    $this->get("/api/public/forms/{$form->public_key}/embed.js")->assertOk()
        ->assertHeader('Content-Type', 'application/javascript; charset=utf-8')
        ->assertSee('data-crm-form', false)->assertSee($form->public_key, false);

    $old = $form->public_key;
    $res = $this->actingAs($this->owner, 'web')->postJson("/api/v1/website-forms/{$form->ulid}/rotate-key")->assertOk();
    expect($res->json('data.public_key'))->not->toBe($old);
    $this->postJson("/api/public/forms/{$old}", ['email' => 'x@example.com'])->assertNotFound();
});

it('shows link stats and campaign summary only for this workspace', function () {
    $link = ytLink($this->shop);
    ytLink($this->otherShop, ['utm_campaign' => 'their-campaign']);
    $this->withHeaders(['User-Agent' => YT_BROWSER])->get("/api/public/t/{$link->code}");
    Lead::factory()->create(['tenant_id' => $this->shop->id, 'status' => LeadStatus::New]);

    $this->actingAs($this->owner, 'web');
    $this->getJson('/api/v1/tracking-links/campaigns')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.campaign', 'diwali-sale')->assertJsonPath('data.0.clicks', 1);
    $show = $this->getJson("/api/v1/tracking-links/{$link->ulid}")->assertOk();
    expect(collect($show->json('data.daily'))->sum('clicks'))->toBe(1)->and($show->json('data.daily'))->toHaveCount(30);

    $theirs = TrackingLink::withoutTenantScope()->where('tenant_id', $this->otherShop->id)->first();
    $this->getJson("/api/v1/tracking-links/{$theirs->ulid}")->assertNotFound();
    $this->deleteJson("/api/v1/tracking-links/{$theirs->ulid}")->assertNotFound();
});

it('disconnects a channel, revokes Google access and keeps links', function () {
    $channel = ytChannel($this->shop);
    $link = ytLink($this->shop, ['youtube_channel_id' => $channel->id]);
    fakeGoogle(['revoke' => []]);

    $this->actingAs($this->owner, 'web')->deleteJson("/api/v1/youtube/channels/{$channel->id}")->assertOk()->assertJsonCount(0, 'data.channels');

    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'revoke') && $r->data()['token'] === 'REFRESH');
    expect(YoutubeChannel::withoutTenantScope()->count())->toBe(0)
        ->and($link->fresh())->not->toBeNull()
        ->and($link->fresh()->youtube_channel_id)->toBeNull();
});

it('drops stored channel statistics older than 30 days', function () {
    $channel = ytChannel($this->shop, ['stats_synced_at' => now()->subDays(31)]);
    fakeGoogle(['channels' => [503, ['error' => ['code' => 503, 'message' => 'backend', 'errors' => [['reason' => 'backendError']]]]]]);

    $this->artisan('youtube:check-channels')->assertSuccessful();

    expect($channel->fresh()->statistics)->toBeNull()->and($channel->fresh()->status)->toBe('active');
});
