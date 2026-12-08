<?php

use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Role;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/*
|--------------------------------------------------------------------------
| Step 16 — Lead sources: defaults, custom sources, UTM, filters, report, isolation
|--------------------------------------------------------------------------
*/

function sourceId($tenant, string $slug): int
{
    return LeadSource::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('slug', $slug)->value('id');
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->manager] = createTenantMember('manager@shop.test', 'Shop', Role::MANAGER, $this->shop);
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');
});

it('gives every new workspace the seven default sources', function () {
    $names = collect($this->actingAs($this->agent, 'web')->getJson('/api/v1/lead-sources')->assertOk()->json('data'));

    expect($names->pluck('name')->all())
        ->toEqualCanonicalizing(['Facebook', 'Google Ads', 'Instagram', 'Manual Entry', 'WhatsApp', 'Website', 'YouTube'])
        ->and($names->every(fn ($s) => $s['is_system']))->toBeTrue()
        ->and(LeadSource::withoutGlobalScopes()->where('tenant_id', $this->otherShop->id)->count())->toBe(7);
});

it('lets owners create, rename, deactivate and delete custom sources', function () {
    $this->actingAs($this->owner, 'web');

    $id = $this->postJson('/api/v1/lead-sources', ['name' => '  Trade   Fair ', 'type' => 'other'])
        ->assertCreated()->assertJsonPath('data.name', 'Trade Fair')
        ->assertJsonPath('data.slug', 'trade-fair')->assertJsonPath('data.is_system', false)->json('data.id');

    // नाम इसी workspace में unique; दूसरे workspace में वही नाम चलेगा
    $this->postJson('/api/v1/lead-sources', ['name' => 'trade fair'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/lead-sources', ['name' => 'Website'])->assertUnprocessable()->assertJsonValidationErrors('name');

    $this->patchJson("/api/v1/lead-sources/{$id}", ['name' => 'Expo 2026', 'is_active' => false])
        ->assertOk()->assertJsonPath('data.name', 'Expo 2026')->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.slug', 'trade-fair');

    // बंद source form list में नहीं, ?all=1 में है
    expect(collect($this->getJson('/api/v1/lead-sources')->json('data'))->pluck('id'))->not->toContain($id)
        ->and(collect($this->getJson('/api/v1/lead-sources?all=1')->json('data'))->firstWhere('id', $id)['leads_count'])->toBe(0);

    $this->deleteJson("/api/v1/lead-sources/{$id}")->assertOk();
    expect(LeadSource::withoutGlobalScopes()->find($id))->toBeNull();
});

it('protects default sources and sources that have leads', function () {
    $this->actingAs($this->owner, 'web');
    $website = sourceId($this->shop, 'website');

    $this->deleteJson("/api/v1/lead-sources/{$website}")->assertUnprocessable()->assertJsonValidationErrors('source');
    $this->patchJson("/api/v1/lead-sources/{$website}", ['type' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('type');
    $this->patchJson("/api/v1/lead-sources/{$website}", ['name' => 'Our Website', 'is_active' => false])->assertOk();

    $custom = $this->postJson('/api/v1/lead-sources', ['name' => 'Referral'])->json('data.id');
    $lead = Lead::factory()->create(['tenant_id' => $this->shop->id, 'lead_source_id' => $custom]);
    $lead->delete(); // soft-deleted lead भी गिनी जाती है

    $this->deleteJson("/api/v1/lead-sources/{$custom}")->assertUnprocessable()
        ->assertJsonValidationErrors(['source' => '1 lead use this source']);
});

it('only lets users with lead_sources.manage change sources', function () {
    $id = sourceId($this->shop, 'website');

    foreach ([$this->manager, $this->agent] as $user) {
        freshBrowser();
        $this->actingAs($user, 'web');
        $this->postJson('/api/v1/lead-sources', ['name' => 'Nope'])->assertForbidden();
        $this->patchJson("/api/v1/lead-sources/{$id}", ['name' => 'Nope'])->assertForbidden();
        $this->deleteJson("/api/v1/lead-sources/{$id}")->assertForbidden();
        $this->getJson('/api/v1/lead-sources?all=1')->assertForbidden();
    }

    expect($this->getJson('/api/v1/leads')->json('meta.abilities'))->toMatchArray(['manage_sources' => false, 'view_reports' => false]);
});

it('keeps sources isolated between workspaces', function () {
    $theirs = sourceId($this->otherShop, 'website');
    $this->actingAs($this->owner, 'web');

    $this->patchJson("/api/v1/lead-sources/{$theirs}", ['name' => 'Hacked'])->assertNotFound();
    $this->deleteJson("/api/v1/lead-sources/{$theirs}")->assertNotFound();
    $this->postJson('/api/v1/leads', ['name' => 'X', 'phone' => '+919811111111', 'lead_source_id' => $theirs])
        ->assertUnprocessable()->assertJsonValidationErrors('lead_source_id');

    expect(LeadSource::withoutGlobalScopes()->find($theirs)->name)->toBe('Website');
});

it('saves UTM fields and fills the source from utm_source', function () {
    $this->actingAs($this->owner, 'web');

    $lead = $this->postJson('/api/v1/leads', [
        'name' => 'Asha', 'phone' => '+919811111111',
        'utm_source' => ' FB ', 'utm_medium' => 'CPC', 'utm_campaign' => 'Diwali-Sale',
    ])->assertCreated()->json('data');

    expect($lead['utm_source'])->toBe('fb')
        ->and($lead['utm_medium'])->toBe('cpc')
        ->and($lead['utm_campaign'])->toBe('diwali-sale')
        ->and($lead['source']['name'])->toBe('Facebook');

    // चुना हुआ source UTM से नहीं बदलता; अनजान utm_source → कोई source नहीं
    $chosen = $this->postJson('/api/v1/leads', ['name' => 'B', 'phone' => '+919822222222', 'utm_source' => 'google', 'lead_source_id' => sourceId($this->shop, 'manual')])->json('data');
    $unknown = $this->postJson('/api/v1/leads', ['name' => 'C', 'phone' => '+919833333333', 'utm_source' => 'newsletter'])->json('data');
    expect($chosen['source']['name'])->toBe('Manual Entry')->and($unknown['source'])->toBeNull();

    $this->patchJson("/api/v1/leads/{$lead['id']}", ['utm_campaign' => 'Holi'])->assertOk()->assertJsonPath('data.utm_campaign', 'holi');
    $this->getJson("/api/v1/leads/{$lead['id']}/activities")->assertJsonPath('data.0.changes.utm_campaign.old', 'diwali-sale')->assertJsonPath('data.0.changes.utm_campaign.new', 'holi');
});

it('does not allow an inactive source on new leads but keeps it on existing ones', function () {
    $this->actingAs($this->owner, 'web');
    $yt = sourceId($this->shop, 'youtube');
    $lead = Lead::factory()->create(['tenant_id' => $this->shop->id, 'lead_source_id' => $yt]);
    LeadSource::withoutGlobalScopes()->whereKey($yt)->update(['is_active' => false]);

    $this->postJson('/api/v1/leads', ['name' => 'X', 'phone' => '+919811111111', 'lead_source_id' => $yt])
        ->assertUnprocessable()->assertJsonValidationErrors('lead_source_id');
    $this->patchJson("/api/v1/leads/{$lead->ulid}", ['lead_source_id' => $yt, 'name' => 'Still YT'])->assertOk();
});

it('filters leads by source, no source and UTM values', function () {
    $fb = sourceId($this->shop, 'facebook');
    $make = fn (array $a) => Lead::factory()->create(['tenant_id' => $this->shop->id, ...$a]);
    $make(['name' => 'Fb One', 'lead_source_id' => $fb, 'utm_source' => 'fb', 'utm_campaign' => 'diwali']);
    $make(['name' => 'Fb Two', 'lead_source_id' => $fb, 'utm_source' => 'fb', 'utm_campaign' => 'holi', 'utm_medium' => 'cpc']);
    $make(['name' => 'Walk In', 'lead_source_id' => null]);

    $this->actingAs($this->owner, 'web');
    $names = fn (string $qs) => collect($this->getJson("/api/v1/leads?{$qs}")->assertOk()->json('data'))->pluck('name')->sort()->values()->all();

    expect($names("source={$fb}"))->toBe(['Fb One', 'Fb Two'])
        ->and($names('source=none'))->toBe(['Walk In'])
        ->and($names('utm_campaign=Diwali'))->toBe(['Fb One'])
        ->and($names('utm_medium=cpc'))->toBe(['Fb Two'])
        ->and($names('search=holi'))->toBe(['Fb Two']);

    $this->getJson('/api/v1/leads?source=abc')->assertUnprocessable()->assertJsonValidationErrors('source');
});

it('reports lead count and conversion per source for the workspace only', function () {
    $fb = sourceId($this->shop, 'facebook');
    $web = sourceId($this->shop, 'website');
    $make = fn (array $a) => Lead::factory()->create(['tenant_id' => $this->shop->id, ...$a]);
    $make(['lead_source_id' => $fb, 'status' => 'converted', 'value' => 1000, 'utm_source' => 'fb', 'utm_campaign' => 'diwali']);
    $make(['lead_source_id' => $fb, 'status' => 'lost', 'utm_source' => 'fb', 'utm_campaign' => 'diwali']);
    $make(['lead_source_id' => $fb, 'status' => 'new', 'utm_source' => 'fb']);
    $make(['lead_source_id' => $fb, 'status' => 'converted', 'value' => 500, 'created_at' => now()->subMonths(2)]);
    $make(['lead_source_id' => $web, 'status' => 'qualified']);
    $make(['lead_source_id' => null, 'status' => 'converted', 'value' => 200]);
    Lead::factory()->create(['tenant_id' => $this->otherShop->id, 'lead_source_id' => sourceId($this->otherShop, 'facebook'), 'status' => 'converted']);

    $this->actingAs($this->manager, 'web');
    $report = $this->getJson('/api/v1/lead-sources/report')->assertOk()->json();
    $facebook = collect($report['data'])->firstWhere('name', 'Facebook');

    expect($facebook)->toMatchArray(['total' => 4, 'open' => 1, 'converted' => 2, 'lost' => 1, 'conversion_rate' => 50, 'converted_value' => 1500])
        ->and($report['data'][0]['name'])->toBe('Facebook')                       // सबसे ज़्यादा leads पहले
        ->and(collect($report['data'])->firstWhere('name', 'Website')['open'])->toBe(1)
        ->and($report['unattributed'])->toMatchArray(['total' => 1, 'converted' => 1])
        ->and($report['totals'])->toMatchArray(['total' => 6, 'converted' => 3, 'conversion_rate' => 50])
        ->and($report['utm']['sources'][0])->toMatchArray(['value' => 'fb', 'total' => 3, 'converted' => 1])
        ->and($report['utm']['campaigns'][0])->toMatchArray(['value' => 'diwali', 'total' => 2, 'conversion_rate' => 50]);

    // Date range (business timezone) — 2 महीने पुरानी lead बाहर
    $from = now()->subWeek()->toDateString();
    $ranged = $this->getJson("/api/v1/lead-sources/report?from={$from}")->json();
    expect(collect($ranged['data'])->firstWhere('name', 'Facebook')['total'])->toBe(3)
        ->and($ranged['totals']['total'])->toBe(5);

    $this->getJson('/api/v1/lead-sources/report?from=2026-12-10&to=2026-12-01')->assertUnprocessable();

    freshBrowser();
    $this->actingAs($this->agent, 'web')->getJson('/api/v1/lead-sources/report')->assertForbidden();
});

it('exports UTM columns in the leads CSV', function () {
    Lead::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'Utm Lead', 'utm_source' => 'fb', 'utm_medium' => 'cpc', 'utm_campaign' => 'diwali']);

    $csv = $this->actingAs($this->owner, 'web')->get('/api/v1/leads/export')->assertOk()->streamedContent();

    expect($csv)->toContain('"UTM source","UTM medium","UTM campaign"')
        ->and($csv)->toContain('fb,cpc,diwali');
});
