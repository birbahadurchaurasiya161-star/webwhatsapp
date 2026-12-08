<?php

use App\Models\Contact;
use App\Models\ContactActivity;
use App\Models\Role;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Carbon;

/*
|--------------------------------------------------------------------------
| Stage 2 — /api/v1/contacts CRUD, search/filter/sort, duplicates, activity, isolation
|--------------------------------------------------------------------------
*/

function contactIn($tenant, array $attrs = []): Contact
{
    return Contact::factory()->create(['tenant_id' => $tenant->id, ...$attrs]);
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');
});

it('creates a contact with all fields, normalizes input and logs activity', function () {
    $response = $this->actingAs($this->owner, 'web')->postJson('/api/v1/contacts', [
        'name' => '  Asha   Verma ',
        'phone' => '98765 43210',               // Shop का country IN → +91
        'email' => ' Asha@Example.COM ',
        'company' => 'Acme Pvt Ltd',
        'address' => '12 MG Road, Pune',
        'tenant_id' => $this->otherShop->id,    // नज़रअंदाज़ होना चाहिए
    ])->assertCreated()
        ->assertJsonPath('data.name', 'Asha Verma')
        ->assertJsonPath('data.phone', '+919876543210')
        ->assertJsonPath('data.email', 'asha@example.com')
        ->assertJsonPath('data.company', 'Acme Pvt Ltd')
        ->assertJsonPath('data.address', '12 MG Road, Pune')
        ->assertJsonPath('data.source', 'manual')
        ->assertJsonMissingPath('data.tenant_id');

    $contact = Contact::withoutTenantScope()->where('ulid', $response->json('data.id'))->first();
    expect($contact->tenant_id)->toBe($this->shop->id)
        ->and(ContactActivity::withoutTenantScope()->where('contact_id', $contact->id)->value('type')->value)->toBe('created');
});

it('validates required, format and length rules', function () {
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/contacts', [
        'email' => 'not-an-email',
        'company' => str_repeat('x', 151),
        'address' => str_repeat('x', 501),
    ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'phone', 'email', 'company', 'address']);

    $this->postJson('/api/v1/contacts', ['name' => 'Test', 'phone' => '12345'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.phone.0', 'Enter a valid mobile number with country code, e.g. +919876543210.');
});

it('rejects duplicate mobile and email inside the same workspace only', function () {
    contactIn($this->shop, ['phone' => '+919800000001', 'email' => 'dup@x.test']);
    contactIn($this->otherShop, ['phone' => '+919800000009', 'email' => 'other@x.test']);

    $this->actingAs($this->owner, 'web')
        ->postJson('/api/v1/contacts', ['name' => 'Test', 'phone' => '+91 98000 00001', 'email' => 'DUP@x.test'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.phone.0', 'A contact with this phone number already exists in your workspace.')
        ->assertJsonPath('errors.email.0', 'A contact with this email already exists in your workspace.');

    // दूसरे business में वही phone/email → कोई दिक्कत नहीं (और उसका होना पता भी नहीं चलता)
    $this->postJson('/api/v1/contacts', ['name' => 'Test', 'phone' => '+919800000009', 'email' => 'other@x.test'])->assertCreated();
});

it('allows keeping own phone/email on update but not taking another contact\'s', function () {
    $a = contactIn($this->shop, ['phone' => '+919800000001', 'email' => 'a@x.test']);
    contactIn($this->shop, ['phone' => '+919800000002', 'email' => 'b@x.test']);

    $this->actingAs($this->owner, 'web')
        ->patchJson("/api/v1/contacts/{$a->ulid}", ['phone' => '+919800000001', 'email' => 'a@x.test', 'company' => 'New Co'])
        ->assertOk()->assertJsonPath('data.company', 'New Co');

    $this->patchJson("/api/v1/contacts/{$a->ulid}", ['email' => 'b@x.test', 'phone' => '+919800000002'])
        ->assertUnprocessable()->assertJsonValidationErrors(['phone', 'email']);

    $update = ContactActivity::withoutTenantScope()->where('contact_id', $a->id)->where('type', 'updated')->sole();
    expect($update->changes)->toEqual(['company' => ['old' => null, 'new' => 'New Co']]);
});

it('restores a deleted contact when the same mobile is added again', function () {
    $old = contactIn($this->shop, ['phone' => '+919800000005', 'name' => 'Old']);
    $this->actingAs($this->owner, 'web')->deleteJson("/api/v1/contacts/{$old->ulid}")->assertOk();
    $this->getJson("/api/v1/contacts/{$old->ulid}")->assertNotFound();

    $this->postJson('/api/v1/contacts', ['name' => 'Back', 'phone' => '+919800000005'])
        ->assertCreated()
        ->assertJsonPath('data.id', $old->ulid)
        ->assertJsonPath('data.name', 'Back');
});

it('shows a contact with counts and its activity timeline (newest first)', function () {
    $this->actingAs($this->owner, 'web');
    $id = $this->postJson('/api/v1/contacts', ['name' => 'Ravi', 'phone' => '+919800000006'])->json('data.id');
    $this->patchJson("/api/v1/contacts/{$id}", ['email' => 'ravi@x.test'])->assertOk();

    $this->getJson("/api/v1/contacts/{$id}")
        ->assertOk()
        ->assertJsonPath('data.leads_count', 0)
        ->assertJsonPath('data.conversations_count', 0)
        ->assertJsonPath('data.owner.name', $this->owner->name);

    $this->getJson("/api/v1/contacts/{$id}/activities")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.type', 'updated')
        ->assertJsonPath('data.0.changes.email.new', 'ravi@x.test')
        ->assertJsonPath('data.0.user.name', $this->owner->name)
        ->assertJsonPath('data.1.type', 'created');
});

it('searches by name, email, company and phone (with spaces)', function () {
    contactIn($this->shop, ['name' => 'Asha Verma', 'phone' => '+919811111111', 'email' => 'asha@x.test']);
    contactIn($this->shop, ['name' => 'Bala', 'phone' => '+919822222222', 'company' => 'Globex']);
    contactIn($this->shop, ['name' => 'Chitra 100%', 'phone' => '+919833333333']);
    contactIn($this->otherShop, ['name' => 'Asha Other', 'phone' => '+919844444444']);

    $this->actingAs($this->owner, 'web');
    $names = fn (string $q) => collect($this->getJson('/api/v1/contacts?search='.urlencode($q))->assertOk()->json('data'))->pluck('name')->all();

    expect($names('asha'))->toBe(['Asha Verma'])
        ->and($names('globex'))->toBe(['Bala'])
        ->and($names('98222 22222'))->toBe(['Bala'])
        ->and($names('asha@x'))->toBe(['Asha Verma'])
        ->and($names('%'))->toBe(['Chitra 100%']);   // % wildcard की तरह नहीं, अक्षर की तरह
});

it('filters by opt-in, source, email presence and created date; sorts and paginates', function () {
    $this->travelTo(Carbon::parse('2026-06-15 12:00', 'Asia/Kolkata'));
    contactIn($this->shop, ['name' => 'Zed', 'source' => 'csv_import', 'email' => 'z@x.test', 'created_at' => now()->subDays(10)]);
    contactIn($this->shop, ['name' => 'Amy', 'source' => 'manual', 'opt_in_status' => 'opted_out', 'created_at' => now()->subDays(2)]);
    contactIn($this->shop, ['name' => 'Moe', 'source' => 'manual', 'created_at' => now()]);

    $this->actingAs($this->owner, 'web');
    $names = fn (string $qs) => collect($this->getJson("/api/v1/contacts?{$qs}")->assertOk()->json('data'))->pluck('name')->all();

    expect($names('source=csv_import'))->toBe(['Zed'])
        ->and($names('opt_in_status=opted_out'))->toBe(['Amy'])
        ->and($names('has_email=1'))->toBe(['Zed'])
        ->and($names('has_email=0&sort=name'))->toBe(['Amy', 'Moe'])
        ->and($names('created_from=2026-06-12&created_to=2026-06-15&sort=name&direction=desc'))->toBe(['Moe', 'Amy'])
        ->and($names(''))->toBe(['Moe', 'Amy', 'Zed']);   // default: नया पहले

    $this->getJson('/api/v1/contacts?per_page=5&page=1')
        ->assertJsonPath('meta.total', 3)->assertJsonPath('meta.per_page', 5)
        ->assertJsonPath('meta.abilities.import', true);

    $this->getJson('/api/v1/contacts?sort=password&per_page=1000&created_from=bad')
        ->assertUnprocessable()->assertJsonValidationErrors(['sort', 'per_page', 'created_from']);
});

it('never exposes another tenant\'s contact or its activities', function () {
    $theirs = contactIn($this->otherShop);
    ContactActivity::create(['tenant_id' => $this->otherShop->id, 'contact_id' => $theirs->id, 'type' => 'created', 'description' => 'x']);

    $this->actingAs($this->owner, 'web');
    $this->getJson("/api/v1/contacts/{$theirs->ulid}")->assertNotFound();
    $this->getJson("/api/v1/contacts/{$theirs->ulid}/activities")->assertNotFound();
    $this->patchJson("/api/v1/contacts/{$theirs->ulid}", ['name' => 'Hacked'])->assertNotFound();
    $this->deleteJson("/api/v1/contacts/{$theirs->ulid}")->assertNotFound();
    $this->getJson('/api/v1/contacts')->assertJsonCount(0, 'data');

    expect($theirs->fresh()->name)->not->toBe('Hacked');
});

it('enforces role permissions (agent cannot delete)', function () {
    $c = contactIn($this->shop);
    $c->forceFill(['owner_user_id' => $this->agent->id])->save();   // अपना contact — दिखता है, पर delete permission नहीं

    $this->actingAs($this->agent, 'web');
    $this->getJson('/api/v1/contacts')->assertOk()->assertJsonPath('meta.abilities.delete', false);
    $this->deleteJson("/api/v1/contacts/{$c->ulid}")->assertForbidden();
    expect(Contact::withoutTenantScope()->find($c->id))->not->toBeNull();
});
