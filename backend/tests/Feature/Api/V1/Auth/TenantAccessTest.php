<?php

use App\Enums\TenantStatus;
use App\Enums\TenantUserStatus;
use App\Enums\UserStatus;
use App\Models\Contact;
use App\Models\Role;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Route;

/*
| "एक tenant दूसरे tenant का data/account कभी न देख पाए" — इसकी जाँच।
| Tenant A: Ravi Shop (ravi + agent amit)   Tenant B: Priya Store (priya)
*/

beforeEach(function () {
    // Browser (React app) जैसी request — Sanctum तभी session cookie इस्तेमाल करता है
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    [$this->ravi, $this->shopA] = createTenantMember('ravi@a.test', 'Ravi Shop');
    [$this->amit] = createTenantMember('amit@a.test', 'Ravi Shop', Role::AGENT, $this->shopA);
    [$this->priya, $this->shopB] = createTenantMember('priya@b.test', 'Priya Store');

    $this->contactA = Contact::factory()->create(['tenant_id' => $this->shopA->id, 'name' => 'Customer of A']);
    $this->contactB = Contact::factory()->create(['tenant_id' => $this->shopB->id, 'name' => 'Customer of B']);

    // सिर्फ़ test के लिए एक tenant-scoped route (आगे असली Contacts API इसी तरह बनेगा)
    Route::middleware(['api', 'auth:sanctum', 'verified', 'tenant'])->group(function () {
        Route::get('/api/v1/_test/contacts', fn () => Contact::query()->pluck('name'));
        Route::get('/api/v1/_test/contacts/{contact}', fn (Contact $contact) => ['name' => $contact->name]);
    });
});

it('shows only the members of the current workspace', function () {
    $this->actingAs($this->ravi, 'web')->getJson('/api/v1/workspace')
        ->assertOk()
        ->assertJsonPath('tenant.id', $this->shopA->ulid)
        ->assertJsonCount(2, 'members')
        ->assertJsonPath('members.0.email', 'ravi@a.test')
        ->assertJsonPath('members.1.email', 'amit@a.test')
        ->assertJsonMissing(['email' => 'priya@b.test']);
});

it('lists only workspaces the user belongs to', function () {
    $this->actingAs($this->ravi, 'web')->getJson('/api/v1/workspaces')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->shopA->ulid)
        ->assertJsonPath('data.0.current', true);
});

it('cannot switch into another tenant', function () {
    $this->actingAs($this->ravi, 'web')
        ->postJson("/api/v1/workspaces/{$this->shopB->ulid}/switch")
        ->assertNotFound()
        ->assertJsonPath('message', 'Workspace not found.');

    expect($this->ravi->fresh()->current_tenant_id)->toBe($this->shopA->id);
});

it('can switch between its own workspaces', function () {
    $this->shopB->memberships()->create([
        'user_id' => $this->ravi->id,
        'role_id' => Role::system(Role::MANAGER)->id,
        'status' => TenantUserStatus::Active,
    ]);

    $this->actingAs($this->ravi, 'web')
        ->postJson("/api/v1/workspaces/{$this->shopB->ulid}/switch")
        ->assertOk()
        ->assertJsonPath('tenant.id', $this->shopB->ulid)
        ->assertJsonPath('role', 'manager');

    $this->getJson('/api/v1/_test/contacts')->assertOk()->assertExactJson(['Customer of B']);
});

it('cannot switch into an invited (not yet accepted) workspace', function () {
    $this->shopB->memberships()->create([
        'user_id' => $this->ravi->id,
        'role_id' => Role::system(Role::AGENT)->id,
        'status' => TenantUserStatus::Invited,
    ]);

    $this->actingAs($this->ravi, 'web')
        ->postJson("/api/v1/workspaces/{$this->shopB->ulid}/switch")
        ->assertNotFound();
});

it('scopes every tenant query to the current workspace', function () {
    $this->actingAs($this->ravi, 'web')->getJson('/api/v1/_test/contacts')
        ->assertOk()->assertExactJson(['Customer of A']);

    freshBrowser(); // Priya अपने browser से
    $this->actingAs($this->priya, 'web')->getJson('/api/v1/_test/contacts')
        ->assertOk()->assertExactJson(['Customer of B']);
});

it("returns 404 for another tenant's record id", function () {
    $this->actingAs($this->ravi, 'web')
        ->getJson("/api/v1/_test/contacts/{$this->contactA->ulid}")
        ->assertOk()->assertJsonPath('name', 'Customer of A');

    $this->getJson("/api/v1/_test/contacts/{$this->contactB->ulid}")->assertNotFound();
});

it('ignores a forged current_tenant_id', function () {
    // मान लो किसी bug से current_tenant_id दूसरे tenant पर चला गया
    $this->ravi->forceFill(['current_tenant_id' => $this->shopB->id])->save();

    $this->actingAs($this->ravi, 'web')->getJson('/api/v1/workspace')
        ->assertOk()->assertJsonPath('tenant.id', $this->shopA->ulid);

    expect($this->ravi->fresh()->current_tenant_id)->toBe($this->shopA->id);
});

it('blocks access right after the membership is removed', function () {
    $this->shopA->memberships()->where('user_id', $this->amit->id)->delete();

    $this->actingAs($this->amit, 'web')->getJson('/api/v1/_test/contacts')
        ->assertForbidden()
        ->assertJsonPath('message', 'You do not have access to an active workspace.');
});

it('blocks access when the workspace is suspended', function () {
    $this->shopA->update(['status' => TenantStatus::Suspended]);

    $this->actingAs($this->ravi, 'web')->getJson('/api/v1/workspace')->assertForbidden();

    freshBrowser(); // दूसरे tenant (Priya) पर कोई असर नहीं
    $this->actingAs($this->priya, 'web')->getJson('/api/v1/workspace')->assertOk();
});

it('logs out a user who gets disabled during the session', function () {
    $this->ravi->update(['status' => UserStatus::Disabled]);

    $this->actingAs($this->ravi, 'web')->getJson('/api/v1/workspace')
        ->assertForbidden()
        ->assertJsonPath('message', 'Your account has been disabled. Please contact support.');

    $this->assertGuest('web');
});
