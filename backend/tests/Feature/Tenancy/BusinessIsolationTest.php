<?php

use App\Enums\IntegrationStatus;
use App\Enums\TenantUserStatus;
use App\Models\Agent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Role;
use App\Models\Team;
use App\Models\Tenant;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantViolation;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Business A कभी Business B का data नहीं देख / बदल सकता
|--------------------------------------------------------------------------
| Business A: "Ravi Shop"   — ravi (owner), amit (agent)
| Business B: "Priya Store" — priya (owner)
| दोनों के पास: contact, lead, WhatsApp account + number, conversation, integration
*/

/** एक business का पूरा data (system code की तरह — CurrentTenant के बिना, tenant_id खुद देकर) */
function seedBusiness(Tenant $tenant, string $prefix, ?Agent $agent = null): array
{
    $contact = Contact::factory()->create(['tenant_id' => $tenant->id, 'name' => "{$prefix} Customer", 'phone' => '+919000000001']);
    $lead = Lead::factory()->create(['tenant_id' => $tenant->id, 'contact_id' => $contact->id, 'name' => "{$prefix} Lead"]);
    $account = WhatsappAccount::factory()->create(['tenant_id' => $tenant->id, 'name' => "{$prefix} WABA", 'access_token' => "SECRET-TOKEN-{$prefix}"]);
    $number = WhatsappNumber::factory()->create(['tenant_id' => $tenant->id, 'whatsapp_account_id' => $account->id]);
    $conversation = Conversation::factory()->create([
        'tenant_id' => $tenant->id,
        'contact_id' => $contact->id,
        'whatsapp_number_id' => $number->id,
        'assigned_agent_id' => $agent?->id,
        'last_message_preview' => "{$prefix} chat",
    ]);
    $integration = Integration::create([
        'tenant_id' => $tenant->id,
        'provider' => 'google_sheets',
        'name' => "{$prefix} Sheets",
        'status' => IntegrationStatus::Active,
        'credentials' => ['api_key' => "SECRET-KEY-{$prefix}"],
    ]);
    $team = Team::factory()->create(['tenant_id' => $tenant->id, 'name' => "{$prefix} Team"]);
    $source = LeadSource::withoutTenantScope()->where('tenant_id', $tenant->id)->firstOrFail();

    return [
        'contacts' => $contact->ulid,
        'leads' => $lead->ulid,
        'whatsapp-accounts' => $account->id,
        'conversations' => $conversation->ulid,
        'integrations' => $integration->id,
        'contact' => $contact,
        'lead' => $lead,
        'team' => $team,
        'source' => $source,
    ];
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    [$this->ravi, $this->shopA] = createTenantMember('ravi@a.test', 'Ravi Shop');
    [$this->amit] = createTenantMember('amit@a.test', 'Ravi Shop', Role::AGENT, $this->shopA);
    [$this->priya, $this->shopB] = createTenantMember('priya@b.test', 'Priya Store');

    $this->amitAgent = Agent::factory()->create(['tenant_id' => $this->shopA->id, 'user_id' => $this->amit->id, 'display_name' => 'Amit']);

    $this->a = seedBusiness($this->shopA, 'A', $this->amitAgent);
    $this->b = seedBusiness($this->shopB, 'B');
});

dataset('tenant resources', ['contacts', 'leads', 'whatsapp-accounts', 'conversations', 'integrations']);

/*
| 1. List / show — हर resource
*/

it('lists only the current business\'s records', function (string $resource) {
    $ids = $this->actingAs($this->ravi, 'web')
        ->getJson("/api/v1/{$resource}")
        ->assertOk()
        ->json('data.*.id');

    expect($ids)->toBe([$this->a[$resource]])
        ->and($ids)->not->toContain($this->b[$resource]);

    // Business B को भी सिर्फ़ अपना
    freshBrowser();
    expect($this->actingAs($this->priya, 'web')->getJson("/api/v1/{$resource}")->json('data.*.id'))
        ->toBe([$this->b[$resource]]);
})->with('tenant resources');

it('returns 404 when opening another business\'s record by id', function (string $resource) {
    $this->actingAs($this->ravi, 'web')->getJson("/api/v1/{$resource}/{$this->a[$resource]}")->assertOk();

    $this->getJson("/api/v1/{$resource}/{$this->b[$resource]}")->assertNotFound();
})->with('tenant resources');

it('requires login for every tenant resource', function (string $resource) {
    $this->getJson("/api/v1/{$resource}")->assertUnauthorized();
})->with('tenant resources');

/*
| 2. Update / delete दूसरे business का record
*/

it('cannot update or delete another business\'s contact or lead', function () {
    $this->actingAs($this->ravi, 'web');

    $this->patchJson("/api/v1/contacts/{$this->b['contacts']}", ['name' => 'Hacked'])->assertNotFound();
    $this->deleteJson("/api/v1/contacts/{$this->b['contacts']}")->assertNotFound();
    $this->patchJson("/api/v1/leads/{$this->b['leads']}", ['name' => 'Hacked'])->assertNotFound();
    $this->deleteJson("/api/v1/leads/{$this->b['leads']}")->assertNotFound();

    expect($this->b['contact']->fresh()->name)->toBe('B Customer')
        ->and($this->b['contact']->fresh()->deleted_at)->toBeNull()
        ->and($this->b['lead']->fresh()->name)->toBe('B Lead')
        ->and($this->b['lead']->fresh()->deleted_at)->toBeNull();
});

/*
| 3. Frontend से आया tenant_id — कभी भरोसा नहीं
*/

it('ignores a tenant_id sent by the frontend', function () {
    $response = $this->actingAs($this->ravi, 'web')->postJson('/api/v1/contacts', [
        'tenant_id' => $this->shopB->id,             // B में घुसाने की कोशिश
        'name' => 'Sneaky',
        'phone' => '+919111111111',
    ])->assertCreated();

    $contact = Contact::withoutTenantScope()->where('ulid', $response->json('data.id'))->firstOrFail();
    expect($contact->tenant_id)->toBe($this->shopA->id);

    // ?tenant_id= query string से भी कुछ नहीं बदलता
    $this->getJson("/api/v1/contacts?tenant_id={$this->shopB->id}")
        ->assertOk()
        ->assertJsonMissing(['name' => 'B Customer']);
});

it('rejects an X-Tenant header for a business the user does not belong to', function () {
    $this->actingAs($this->ravi, 'web')
        ->getJson('/api/v1/contacts', ['X-Tenant' => $this->shopB->ulid])
        ->assertForbidden()
        ->assertJsonPath('message', 'You do not have access to this workspace.');

    $this->getJson('/api/v1/contacts', ['X-Tenant' => 'not-a-real-tenant'])->assertForbidden();
});

it('allows an X-Tenant header for the user\'s own second business', function () {
    $this->shopB->memberships()->create([
        'user_id' => $this->ravi->id,
        'role_id' => Role::system(Role::MANAGER)->id,
        'status' => TenantUserStatus::Active,
    ]);

    $this->actingAs($this->ravi, 'web')
        ->getJson('/api/v1/contacts', ['X-Tenant' => $this->shopB->ulid])
        ->assertOk()
        ->assertJsonPath('data.0.name', 'B Customer')
        ->assertJsonCount(1, 'data');

    // Header के बिना → current workspace (A)
    $this->getJson('/api/v1/contacts')->assertJsonPath('data.0.name', 'A Customer');
});

it('ignores an invited (not yet accepted) membership in the X-Tenant header', function () {
    $this->shopB->memberships()->create([
        'user_id' => $this->ravi->id,
        'role_id' => Role::system(Role::AGENT)->id,
        'status' => TenantUserStatus::Invited,
    ]);

    $this->actingAs($this->ravi, 'web')
        ->getJson('/api/v1/contacts', ['X-Tenant' => $this->shopB->ulid])
        ->assertForbidden();
});

/*
| 4. Tenant-aware validation — दूसरे business की IDs से link नहीं
*/

it('rejects linking a lead to another business\'s records', function (string $field, Closure $value) {
    $payload = ['contact_id' => $this->a['contacts'], 'name' => 'New deal', 'phone' => '+919000000077', $field => $value($this)];

    $this->actingAs($this->ravi, 'web')
        ->postJson('/api/v1/leads', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    expect(Lead::withoutTenantScope()->where('name', 'New deal')->exists())->toBeFalse();
})->with([
    'contact of B' => ['contact_id', fn ($t) => $t->b['contacts']],
    'team of B' => ['team_id', fn ($t) => $t->b['team']->id],
    'lead source of B' => ['lead_source_id', fn ($t) => $t->b['source']->id],
    'user of B' => ['assigned_user_id', fn ($t) => $t->priya->ulid],
]);

it('creates a lead when every linked record belongs to the same business', function () {
    $this->actingAs($this->ravi, 'web')->postJson('/api/v1/leads', [
        'contact_id' => $this->a['contacts'],
        'name' => 'Bulk order',
        'phone' => '+919000000078',
        'team_id' => $this->a['team']->id,
        'lead_source_id' => $this->a['source']->id,
        'assigned_user_id' => $this->amit->ulid,
        'value' => 25000,
    ])
        ->assertCreated()
        ->assertJsonPath('data.contact.id', $this->a['contacts'])
        ->assertJsonPath('data.assigned_user.name', $this->amit->name)
        ->assertJsonPath('data.team.name', 'A Team');
});

it('cannot move an existing lead to another business\'s contact', function () {
    $this->actingAs($this->ravi, 'web')
        ->patchJson("/api/v1/leads/{$this->a['leads']}", ['contact_id' => $this->b['contacts']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['contact_id']);

    expect($this->a['lead']->fresh()->contact_id)->toBe($this->a['contact']->id);
});

it('checks phone uniqueness only inside the same business', function () {
    // B के पास +919000000001 है — A में भी वही number हो सकता है? A के पास पहले से है → 422
    $this->actingAs($this->ravi, 'web')
        ->postJson('/api/v1/contacts', ['name' => 'Test', 'phone' => '+919000000001'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.phone.0', 'A contact with this phone number already exists in your workspace.');

    // नया number A में चलेगा, भले B में भी जोड़ा जाए
    $this->postJson('/api/v1/contacts', ['name' => 'Test', 'phone' => '+919222222222'])->assertCreated();
    freshBrowser();
    $this->actingAs($this->priya, 'web')->postJson('/api/v1/contacts', ['name' => 'Test', 'phone' => '+919222222222'])->assertCreated();
});

/*
| 5. Secrets कभी response में नहीं
*/

it('never exposes WhatsApp tokens or integration credentials', function () {
    $this->actingAs($this->ravi, 'web');

    $wa = $this->getJson('/api/v1/whatsapp-accounts')->assertOk();
    $int = $this->getJson("/api/v1/integrations/{$this->a['integrations']}")->assertOk();

    expect($wa->getContent())->not->toContain('SECRET-TOKEN')->not->toContain('access_token')
        ->and($int->getContent())->not->toContain('SECRET-KEY')->not->toContain('api_key')
        ->and($int->json('data.has_credentials'))->toBeTrue();
});

/*
| 6. Authorization — role permissions (current business के role से)
*/

it('limits an agent to what the agent role allows', function () {
    // Agent को सिर्फ़ अपने records दिखते हैं — ये उसे assign हैं, फिर भी delete की permission नहीं
    Contact::withoutTenantScope()->where('ulid', $this->a['contacts'])->update(['owner_user_id' => $this->amit->id]);
    Lead::withoutTenantScope()->where('ulid', $this->a['leads'])->update(['assigned_user_id' => $this->amit->id]);

    $this->actingAs($this->amit, 'web');

    $this->getJson('/api/v1/contacts')->assertOk();
    $this->postJson('/api/v1/contacts', ['name' => 'Test', 'phone' => '+919333333333'])->assertCreated();
    $this->deleteJson("/api/v1/contacts/{$this->a['contacts']}")
        ->assertForbidden()
        ->assertJsonPath('message', 'You do not have permission to perform this action.');
    $this->deleteJson("/api/v1/leads/{$this->a['leads']}")->assertForbidden();
    $this->getJson('/api/v1/whatsapp-accounts')->assertForbidden();
    $this->getJson('/api/v1/integrations')->assertForbidden();
});

it('shows an agent only the conversations assigned to them', function () {
    $unassigned = Conversation::factory()->create([
        'tenant_id' => $this->shopA->id,
        'contact_id' => $this->a['contact']->id,
        'whatsapp_number_id' => WhatsappNumber::withoutTenantScope()->where('tenant_id', $this->shopA->id)->value('id'),
        'assigned_agent_id' => null,
    ]);

    $this->actingAs($this->amit, 'web')
        ->getJson('/api/v1/conversations')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->a['conversations'])
        ->assertJsonPath('data.0.assigned_agent', 'Amit');

    $this->getJson("/api/v1/conversations/{$unassigned->ulid}")->assertNotFound();

    // Owner सारी chats देखता है
    freshBrowser();
    $this->actingAs($this->ravi, 'web')->getJson('/api/v1/conversations')->assertJsonCount(2, 'data');
});

it('uses the role of the current business, not of another business', function () {
    // Priya, Business A में सिर्फ़ agent है (B में owner)
    $this->shopA->memberships()->create([
        'user_id' => $this->priya->id,
        'role_id' => Role::system(Role::AGENT)->id,
        'status' => TenantUserStatus::Active,
    ]);

    $this->actingAs($this->priya, 'web');
    $this->getJson('/api/v1/integrations')->assertOk();                                       // B: owner
    $this->getJson('/api/v1/integrations', ['X-Tenant' => $this->shopA->ulid])->assertForbidden(); // A: agent
});

/*
| 7. Model / policy level की दीवारें (code में bug हो तब भी)
*/

it('refuses to save a record into another tenant', function () {
    app(CurrentTenant::class)->set($this->shopA);

    expect(fn () => Contact::create(['tenant_id' => $this->shopB->id, 'phone' => '+919444444444']))
        ->toThrow(TenantViolation::class);

    expect(fn () => $this->a['contact']->update(['tenant_id' => $this->shopB->id]))
        ->toThrow(TenantViolation::class, 'cannot be changed');

    expect(Contact::withoutTenantScope()->where('phone', '+919444444444')->exists())->toBeFalse();
});

it('denies the policy even if a cross-tenant record slips past the query scope', function () {
    app(CurrentTenant::class)->set($this->shopA);
    $foreign = Contact::withoutTenantScope()->findOrFail($this->b['contact']->id);

    $result = Gate::forUser($this->ravi)->inspect('view', $foreign);

    expect($result->denied())->toBeTrue()
        ->and($result->status())->toBe(404);
});

it('returns no tenant data on an API route that forgot the tenant middleware', function () {
    // गलती से 'tenant' middleware छूट गया — fail closed: कोई data नहीं, सारे tenants का data कभी नहीं
    Route::middleware(['api', 'auth:sanctum'])->get('/api/v1/_test/unscoped-contacts', fn () => [
        'count' => Contact::count(),
        'leads' => Lead::count(),
    ]);

    $this->actingAs($this->ravi, 'web')
        ->getJson('/api/v1/_test/unscoped-contacts')
        ->assertOk()
        ->assertExactJson(['count' => 0, 'leads' => 0]);
});

it('clears the tenant context after every request', function () {
    $this->actingAs($this->ravi, 'web')->getJson('/api/v1/contacts')->assertOk();

    expect(app(CurrentTenant::class)->check())->toBeFalse()
        ->and(app(CurrentTenant::class)->isStrict())->toBeFalse();
});
