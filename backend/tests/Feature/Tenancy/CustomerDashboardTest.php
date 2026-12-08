<?php

use App\Enums\ConversationStatus;
use App\Enums\LeadStatus;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Role;
use App\Models\Tenant;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Carbon;

/*
|--------------------------------------------------------------------------
| Customer dashboard — GET /api/v1/dashboard (असली data, date filter, permissions)
|--------------------------------------------------------------------------
| "आज" = 2026-06-15 12:00 IST (Asia/Kolkata = UTC+5:30)। Default range: पिछले 30 दिन।
*/

function source(Tenant $tenant, string $slug, string $type): LeadSource
{
    return LeadSource::withoutTenantScope()->firstOrCreate(
        ['tenant_id' => $tenant->id, 'slug' => $slug],
        ['name' => ucfirst($slug), 'type' => $type],
    );
}

function leadAt(Tenant $tenant, string $createdAt, array $extra = []): Lead
{
    return Lead::factory()->create(['tenant_id' => $tenant->id, 'created_at' => Carbon::parse($createdAt, 'Asia/Kolkata')->utc(), ...$extra]);
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->travelTo(Carbon::parse('2026-06-15 12:00', 'Asia/Kolkata'));

    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->agentUser] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');

    $this->agent = Agent::factory()->create(['tenant_id' => $this->shop->id, 'user_id' => $this->agentUser->id, 'display_name' => 'Asha']);

    $fb = source($this->shop, 'facebook', 'facebook_ads');
    $ig = source($this->shop, 'instagram', 'instagram');
    $web = LeadSource::withoutTenantScope()->where('tenant_id', $this->shop->id)->where('slug', 'website')->first();

    // इस अवधि (16 मई – 15 जून) में: 2 facebook, 1 instagram, 1 website, 1 बिना source
    leadAt($this->shop, '2026-06-14 10:00', ['lead_source_id' => $fb->id]);
    leadAt($this->shop, '2026-06-01 10:00', ['lead_source_id' => $fb->id, 'status' => LeadStatus::Converted, 'converted_at' => now()->subDay(), 'value' => 5000, 'assigned_user_id' => $this->agentUser->id]);
    leadAt($this->shop, '2026-05-20 10:00', ['lead_source_id' => $ig->id, 'assigned_user_id' => $this->agentUser->id]);
    leadAt($this->shop, '2026-06-15 00:10', ['lead_source_id' => $web->id]);   // IST में आज (UTC में कल)
    leadAt($this->shop, '2026-06-10 10:00');
    // पिछली अवधि (16 अप्रैल – 15 मई): 1 facebook
    leadAt($this->shop, '2026-05-01 10:00', ['lead_source_id' => $fb->id]);
    // बहुत पुराना, अब भी total में
    leadAt($this->shop, '2025-01-01 10:00', ['status' => LeadStatus::Lost, 'lost_at' => now()->subYear()]);

    // Conversations: 2 agent को (1 resolved, first response 10 min), 1 unassigned
    Conversation::factory()->create(['tenant_id' => $this->shop->id, 'assigned_agent_id' => $this->agent->id, 'created_at' => now()->subDays(2), 'first_response_at' => now()->subDays(2)->addMinutes(10), 'status' => ConversationStatus::Resolved, 'resolved_at' => now()->subDay()]);
    Conversation::factory()->create(['tenant_id' => $this->shop->id, 'assigned_agent_id' => $this->agent->id, 'created_at' => now()->subDays(3)]);
    Conversation::factory()->create(['tenant_id' => $this->shop->id, 'assigned_agent_id' => null, 'created_at' => now()->subDays(40)]);

    // दूसरा business — इसका कुछ भी नहीं दिखना चाहिए
    leadAt($this->otherShop, '2026-06-14 10:00', ['lead_source_id' => source($this->otherShop, 'facebook', 'facebook_ads')->id]);
    Conversation::factory()->create(['tenant_id' => $this->otherShop->id, 'created_at' => now()->subDay()]);
});

it('requires login and a workspace', function () {
    $this->getJson('/api/v1/dashboard')->assertUnauthorized();
});

it('returns real lead numbers for the default last 30 days in the business timezone', function () {
    $data = $this->actingAs($this->owner, 'web')->getJson('/api/v1/dashboard')->assertOk()->json('data');

    expect($data['range'])->toMatchArray(['from' => '2026-05-17', 'to' => '2026-06-15', 'days' => 30, 'timezone' => 'Asia/Kolkata'])
        ->and($data['leads']['total'])->toBe(7)
        ->and($data['leads']['new'])->toBe(['value' => 5, 'previous' => 1])
        ->and($data['leads']['converted'])->toBe(['value' => 1, 'previous' => 0])
        ->and($data['leads']['conversion_rate'])->toEqual(20)
        ->and($data['leads']['won_value'])->toEqual(5000)
        ->and($data['sources']['facebook'])->toBe(['value' => 2, 'previous' => 1])
        ->and($data['sources']['instagram'])->toBe(['value' => 1, 'previous' => 0])
        ->and($data['sources']['website'])->toBe(['value' => 1, 'previous' => 0])
        ->and(collect($data['sources']['breakdown'])->firstWhere('type', 'unknown')['count'])->toBe(1)
        ->and($data['trend']['bucket'])->toBe('day')
        ->and($data['trend']['points'])->toHaveCount(30)
        ->and(collect($data['trend']['points'])->firstWhere('date', '2026-06-15')['leads'])->toBe(1)
        ->and(collect($data['trend']['points'])->sum('leads'))->toBe(5);
});

it('filters by a custom date range', function () {
    $data = $this->actingAs($this->owner, 'web')
        ->getJson('/api/v1/dashboard?from=2026-06-01&to=2026-06-15')
        ->assertOk()
        ->json('data');

    expect($data['range']['days'])->toBe(15)
        ->and($data['range']['previous_from'])->toBe('2026-05-17')
        ->and($data['leads']['new']['value'])->toBe(4)
        ->and($data['sources']['instagram']['value'])->toBe(0);
});

it('groups long ranges by week', function () {
    $this->actingAs($this->owner, 'web')
        ->getJson('/api/v1/dashboard?from=2026-01-01&to=2026-06-15')
        ->assertOk()
        ->assertJsonPath('data.trend.bucket', 'week');
});

it('validates the date range', function (string $query, string $field) {
    $this->actingAs($this->owner, 'web')
        ->getJson("/api/v1/dashboard?{$query}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'bad format' => ['from=15-06-2026&to=2026-06-15', 'from'],
    'to before from' => ['from=2026-06-15&to=2026-06-01', 'to'],
    'only from' => ['from=2026-06-01', 'to'],
    'too long' => ['from=2024-01-01&to=2026-06-15', 'to'],
]);

it('counts conversations and agent performance for owners', function () {
    $data = $this->actingAs($this->owner, 'web')->getJson('/api/v1/dashboard')->json('data');

    expect($data['conversations'])->toMatchArray(['scope' => 'all', 'value' => 2, 'previous' => 1, 'open' => 2, 'unassigned' => 1, 'resolved' => 1])
        ->and($data['agents'])->toHaveCount(1)
        ->and($data['agents'][0])->toMatchArray([
            'name' => 'Asha',
            'conversations' => 2,
            'resolved' => 1,
            'avg_first_response_seconds' => 600,
            'leads' => 2,
            'won' => 1,
        ]);
});

it('limits an agent to their own conversations and hides agent performance', function () {
    // Agent की नहीं, unassigned chat इस अवधि में
    Conversation::factory()->create(['tenant_id' => $this->shop->id, 'assigned_agent_id' => null, 'created_at' => now()->subDay()]);

    $data = $this->actingAs($this->agentUser, 'web')->getJson('/api/v1/dashboard')->assertOk()->json('data');

    expect($data['conversations'])->toMatchArray(['scope' => 'assigned', 'value' => 2, 'unassigned' => null])
        ->and($data['agents'])->toBeNull()
        ->and($data['access'])->toBe(['leads' => true, 'conversations' => 'assigned', 'reports' => false, 'tasks' => true])
        ->and($data['leads']['total'])->toBe(2);   // leads.view_all नहीं → सिर्फ़ उसे assign हुई 2 leads
});

it('never includes another business\'s data', function () {
    $data = $this->actingAs($this->other, 'web')->getJson('/api/v1/dashboard')->json('data');

    expect($data['leads']['total'])->toBe(1)
        ->and($data['sources']['facebook']['value'])->toBe(1)
        ->and($data['conversations']['value'])->toBe(1)
        ->and($data['agents'])->toBe([]);

    // tenant_id भेजकर भी नहीं
    expect($this->getJson("/api/v1/dashboard?tenant_id={$this->shop->id}")->json('data.leads.total'))->toBe(1);
});

it('returns zeros, not errors, for a brand new business', function () {
    [$fresh] = createTenantMember('new@biz.test', 'Brand New');

    $data = $this->actingAs($fresh, 'web')->getJson('/api/v1/dashboard')->assertOk()->json('data');

    expect($data['leads']['total'])->toBe(0)
        ->and($data['leads']['conversion_rate'])->toBeNull()
        ->and($data['conversations']['value'])->toBe(0)
        ->and($data['agents'])->toBe([])
        ->and(collect($data['trend']['points'])->sum('leads'))->toBe(0);
});

it('stamps converted_at when a lead is marked converted so it counts as converted', function () {
    $this->actingAs($this->owner, 'web');
    $lead = leadAt($this->shop, '2026-06-14 10:00');

    $this->patchJson("/api/v1/leads/{$lead->ulid}", ['status' => 'converted'])->assertOk();
    expect($lead->fresh()->converted_at)->not->toBeNull();
    expect($this->getJson('/api/v1/dashboard')->json('data.leads.converted.value'))->toBe(2);

    // Converted से हटाया → converted_at साफ़, converted में नहीं
    $this->patchJson("/api/v1/leads/{$lead->ulid}", ['status' => 'lost'])->assertOk();
    expect($lead->fresh())->converted_at->toBeNull()->lost_at->not->toBeNull();
    expect($this->getJson('/api/v1/dashboard')->json('data.leads.converted.value'))->toBe(1);
});
