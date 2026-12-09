<?php

use App\Enums\LeadStatus;
use App\Models\AuditLog;
use App\Models\InstagramAccount;
use App\Models\InstagramConversation;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TrackingLink;
use App\Models\TrackingLinkClick;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Marketing campaign analytics — GET /api/v1/reports/marketing (+ campaign-leads, CSV / PDF export)
|--------------------------------------------------------------------------
| "आज" = 2026-06-15 12:00 IST। Default range: पिछले 30 दिन (17 मई – 15 जून)।
*/

function mLead(Tenant $tenant, string $at, array $extra = []): Lead
{
    return Lead::factory()->create(['tenant_id' => $tenant->id, 'created_at' => Carbon::parse($at, 'Asia/Kolkata')->utc(), 'utm_source' => null, 'utm_medium' => null, 'utm_campaign' => null, 'lead_source_id' => null, ...$extra]);
}

function mFbLead(Tenant $tenant, string $at, array $fb, array $extra = []): Lead
{
    return mLead($tenant, $at, [
        'external_source' => 'facebook_lead_ads',
        'external_id' => (string) Str::ulid(),
        'utm_source' => 'facebook',
        'utm_medium' => ($fb['is_organic'] ?? false) ? 'organic' : 'paid_social',
        'utm_campaign' => isset($fb['campaign']) ? Str::lower($fb['campaign']) : null,
        'custom_attributes' => ['facebook' => ['form' => 'Contact form', 'platform' => 'fb', 'is_organic' => false, ...$fb]],
        ...$extra,
    ]);
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->travelTo(Carbon::parse('2026-06-15 12:00', 'Asia/Kolkata'));

    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');
    $s = $this->shop;

    // Facebook lead ads: 3 (2 "Diwali Sale" — 1 converted ₹5000; 1 organic, Instagram placement)
    mFbLead($s, '2026-06-10 10:00', ['campaign' => 'Diwali Sale', 'adset' => 'Delhi 25-40', 'ad' => 'Video A'], ['status' => LeadStatus::Converted, 'converted_at' => now()->subDay(), 'value' => 5000]);
    mFbLead($s, '2026-06-12 10:00', ['campaign' => 'Diwali Sale', 'adset' => 'Delhi 25-40', 'ad' => 'Carousel B']);
    mFbLead($s, '2026-06-14 10:00', ['campaign' => null, 'ad' => null, 'is_organic' => true, 'platform' => 'ig']);

    // Instagram DM: 1 ad से (converted), 1 organic
    $account = InstagramAccount::create(['tenant_id' => $s->id, 'ig_user_id' => '17841400000000001', 'username' => 'shop']);
    $adConv = InstagramConversation::forceCreate(['tenant_id' => $s->id, 'instagram_account_id' => $account->id, 'igsid' => 'ig-1', 'referral' => ['source' => 'ADS', 'ad_id' => '999', 'ad_title' => 'Reel promo'], 'created_at' => now()->subDays(3)]);
    InstagramConversation::forceCreate(['tenant_id' => $s->id, 'instagram_account_id' => $account->id, 'igsid' => 'ig-2', 'created_at' => now()->subDays(2)]);
    mLead($s, '2026-06-12 09:00', ['external_source' => 'instagram_dm', 'external_id' => 'a:1', 'utm_source' => 'instagram', 'utm_medium' => 'paid_social', 'utm_campaign' => 'reel promo', 'status' => LeadStatus::Converted, 'converted_at' => now(), 'value' => 1000,
        'custom_attributes' => ['instagram' => ['conversation_id' => $adConv->ulid, 'referral' => ['source' => 'ADS', 'ad_id' => '999', 'ad_title' => 'Reel promo']]]]);
    mLead($s, '2026-06-13 09:00', ['external_source' => 'instagram_dm', 'external_id' => 'a:2', 'utm_source' => 'instagram', 'utm_medium' => 'dm']);

    // YouTube: 1 link, 4 clicks इस अवधि में (+1 पुराना), 1 click से lead बनी
    $link = TrackingLink::create(['tenant_id' => $s->id, 'code' => 'abcd1234', 'name' => 'Launch video', 'platform' => 'youtube', 'video_title' => 'Product launch', 'destination_url' => 'https://shop.test', 'utm_source' => 'youtube', 'utm_medium' => 'video', 'utm_campaign' => 'yt-launch']);
    $ytLead = mLead($s, '2026-06-11 10:00', ['utm_source' => 'youtube', 'utm_medium' => 'video', 'utm_campaign' => 'yt-launch', 'lead_source_id' => LeadSource::withoutTenantScope()->where('tenant_id', $s->id)->where('slug', 'website')->value('id')]);
    foreach ([0, 1, 2, 3] as $i) {
        TrackingLinkClick::create(['tenant_id' => $s->id, 'tracking_link_id' => $link->id, 'click_id' => (string) Str::ulid(), 'is_mobile' => $i < 3, 'lead_id' => $i === 0 ? $ytLead->id : null, 'clicked_at' => now()->subDays(4 + $i)]);
    }
    TrackingLinkClick::create(['tenant_id' => $s->id, 'tracking_link_id' => $link->id, 'click_id' => (string) Str::ulid(), 'clicked_at' => now()->subDays(60)]);

    // Website (बिना UTM) + पिछली अवधि की 1 lead
    mLead($s, '2026-06-01 10:00', ['lead_source_id' => LeadSource::withoutTenantScope()->where('tenant_id', $s->id)->where('slug', 'website')->value('id'), 'status' => LeadStatus::Lost, 'lost_at' => now()]);
    mFbLead($s, '2026-05-01 10:00', ['campaign' => 'Old campaign']);

    // दूसरा business — कुछ भी नहीं दिखना चाहिए
    mFbLead($this->otherShop, '2026-06-10 10:00', ['campaign' => 'Diwali Sale']);
});

it('is only for users with reports.view', function () {
    $this->getJson('/api/v1/reports/marketing')->assertUnauthorized();

    $this->actingAs($this->agent, 'web')->getJson('/api/v1/reports/marketing')->assertForbidden();
    $this->getJson('/api/v1/reports/marketing/export?format=csv')->assertForbidden();
});

it('summarises leads, conversion and channels from real records', function () {
    $data = $this->actingAs($this->owner, 'web')->getJson('/api/v1/reports/marketing')->assertOk()->json('data');

    expect($data['range'])->toMatchArray(['from' => '2026-05-17', 'to' => '2026-06-15', 'days' => 30])
        ->and($data['summary'])->toMatchArray(['leads' => 7, 'converted' => 2, 'lost' => 1, 'conversion_rate' => 28.6, 'converted_value' => 6000])
        ->and($data['summary']['previous'])->toMatchArray(['leads' => 1, 'converted' => 0]);

    $channels = collect($data['channels'])->keyBy('channel');
    expect($channels['facebook'])->toMatchArray(['leads' => 3, 'converted' => 1, 'conversion_rate' => 33.3, 'converted_value' => 5000])
        ->and($channels['instagram'])->toMatchArray(['leads' => 2, 'converted' => 1, 'conversion_rate' => 50])
        ->and($channels['youtube']['leads'])->toBe(1)     // utm_source youtube — website form से आई फिर भी YouTube
        ->and($channels['website']['leads'])->toBe(1)
        ->and(collect($data['sources'])->sum('leads'))->toBe(7)
        ->and(collect($data['sources'])->firstWhere('name', 'No source')['leads'])->toBe(5);
});

it('reports Facebook lead ads by campaign, ad set, ad, form, paid and placement', function () {
    $fb = $this->actingAs($this->owner, 'web')->getJson('/api/v1/reports/marketing')->json('data.facebook');

    expect($fb['totals'])->toMatchArray(['leads' => 3, 'converted' => 1])
        ->and($fb['paid']['leads'])->toBe(2)
        ->and($fb['organic']['leads'])->toBe(1)
        ->and($fb['platforms']['instagram']['leads'])->toBe(1)
        ->and($fb['platforms']['facebook']['leads'])->toBe(2)
        ->and($fb['campaigns'][0])->toMatchArray(['name' => 'Diwali Sale', 'leads' => 2, 'converted' => 1, 'conversion_rate' => 50, 'converted_value' => 5000])
        ->and(collect($fb['campaigns'])->firstWhere('name', '(not set)')['leads'])->toBe(1)
        ->and(collect($fb['ads'])->pluck('name')->sort()->values()->all())->toBe(['(not set)', 'Carousel B', 'Video A'])
        ->and($fb['adsets'][0])->toMatchArray(['name' => 'Delhi 25-40', 'leads' => 2])
        ->and($fb['forms'][0])->toMatchArray(['name' => 'Contact form', 'leads' => 3]);
});

it('reports Instagram DM leads, ad referrals and new conversations', function () {
    $ig = $this->actingAs($this->owner, 'web')->getJson('/api/v1/reports/marketing')->json('data.instagram');

    expect($ig['connected']['accounts'])->toBe(1)
        ->and($ig['dm_leads'])->toMatchArray(['leads' => 2, 'converted' => 1])
        ->and($ig['from_ads'])->toMatchArray(['leads' => 1, 'converted' => 1, 'conversion_rate' => 100])
        ->and($ig['organic']['leads'])->toBe(1)
        ->and($ig['conversations'])->toBe(['started' => 2, 'from_ads' => 1])
        ->and($ig['lead_ads']['leads'])->toBe(1)
        ->and($ig['ads'][0])->toMatchArray(['name' => 'Reel promo', 'leads' => 1]);
});

it('reports YouTube link clicks, leads from clicks and click-to-lead rate', function () {
    $yt = $this->actingAs($this->owner, 'web')->getJson('/api/v1/reports/marketing')->json('data.youtube');

    expect($yt['clicks'])->toBe(4)               // 60 दिन पुराना click नहीं
        ->and($yt['mobile_clicks'])->toBe(3)
        ->and($yt['totals'])->toMatchArray(['leads' => 1, 'click_to_lead_rate' => 25])
        ->and($yt['links'][0])->toMatchArray(['name' => 'Launch video', 'video_title' => 'Product launch', 'clicks' => 4, 'leads' => 1, 'click_to_lead_rate' => 25])
        ->and($yt['campaigns'][0])->toMatchArray(['name' => 'yt-launch', 'links' => 1, 'clicks' => 4, 'leads' => 1]);
});

it('reports UTM campaigns, campaign-wise leads and date-wise numbers', function () {
    $this->actingAs($this->owner, 'web');
    $data = $this->getJson('/api/v1/reports/marketing')->json('data');

    $diwali = collect($data['campaigns']['rows'])->firstWhere('campaign', 'diwali sale');
    expect($diwali)->toMatchArray(['source' => 'facebook', 'medium' => 'paid_social', 'leads' => 2, 'converted' => 1])
        ->and($data['campaigns']['without_utm']['leads'])->toBe(1)
        ->and($data['daily']['points'])->toHaveCount(30)
        ->and(collect($data['daily']['points'])->sum('leads'))->toBe(7)
        ->and(collect($data['daily']['points'])->firstWhere('date', '2026-06-10'))->toMatchArray(['leads' => 1, 'converted' => 1, 'facebook' => 1]);

    $leads = $this->getJson('/api/v1/reports/marketing/campaign-leads?source=facebook&campaign=diwali%20sale')->assertOk()->json('data');
    expect($leads)->toHaveCount(2)->and(collect($leads)->pluck('status')->sort()->values()->all())->toBe(['converted', 'new']);
});

it('follows the date range', function () {
    $data = $this->actingAs($this->owner, 'web')->getJson('/api/v1/reports/marketing?from=2026-06-11&to=2026-06-15')->json('data');

    expect($data['summary']['leads'])->toBe(5)
        ->and($data['facebook']['totals']['leads'])->toBe(2)
        ->and($data['youtube']['clicks'])->toBe(1)              // सिर्फ़ 11 जून वाला
        ->and($data['daily']['points'])->toHaveCount(5);

    $this->getJson('/api/v1/reports/marketing?from=2026-06-15&to=2026-06-01')->assertUnprocessable();
});

it('never shows another business\'s data, even with a tenant_id', function () {
    $data = $this->actingAs($this->other, 'web')->getJson("/api/v1/reports/marketing?tenant_id={$this->shop->id}")->json('data');

    expect($data['summary']['leads'])->toBe(1)
        ->and($data['facebook']['campaigns'][0]['leads'])->toBe(1)
        ->and($data['youtube']['clicks'])->toBe(0)
        ->and($data['instagram']['conversations']['started'])->toBe(0);
});

it('marks ad platform metrics as not available instead of estimating them', function () {
    $data = $this->actingAs($this->owner, 'web')->getJson('/api/v1/reports/marketing')->json('data');

    expect($data['not_available']['facebook'])->toContain('Ad spend', 'Impressions', 'Cost per lead')
        ->and($data['facebook'])->not->toHaveKeys(['spend', 'impressions', 'reach', 'ctr']);
});

it('exports the same numbers as CSV and PDF, and audits the export', function () {
    $this->actingAs($this->owner, 'web');

    $csv = $this->get('/api/v1/reports/marketing/export?format=csv&from=2026-05-17&to=2026-06-15');
    $csv->assertOk()->assertDownload('marketing-report-2026-05-17-to-2026-06-15.csv');
    $body = $csv->streamedContent();
    expect($body)->toStartWith("\xEF\xBB\xBF")
        ->toContain('Facebook campaigns')
        ->toContain('"Diwali Sale",2,1,0,1,50,5000')
        ->toContain('Date-wise leads')
        ->toContain('Not available (never estimated)');

    $pdf = $this->get('/api/v1/reports/marketing/export?format=pdf');
    $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
    expect(substr($pdf->getContent(), 0, 5))->toBe('%PDF-');

    expect(AuditLog::withoutTenantScope()->where('event', 'reports.marketing_exported')->count())->toBe(2);
    $this->get('/api/v1/reports/marketing/export?format=xls')->assertUnprocessable();
});
