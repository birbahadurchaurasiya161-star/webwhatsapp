<?php

use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Tenant;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\QueryException;

/*
| सबसे ज़रूरी tests: एक tenant कभी दूसरे tenant का data न देख / बदल सके।
*/

beforeEach(function () {
    $this->tenantA = Tenant::factory()->create();
    $this->tenantB = Tenant::factory()->create();
    $this->contactA = Contact::factory()->create(['tenant_id' => $this->tenantA->id]);
    $this->contactB = Contact::factory()->create(['tenant_id' => $this->tenantB->id]);
});

it('only returns the current tenant\'s rows', function () {
    app(CurrentTenant::class)->set($this->tenantA);

    expect(Contact::pluck('id')->all())->toBe([$this->contactA->id])
        ->and(Contact::find($this->contactB->id))->toBeNull()                 // ID से भी नहीं
        ->and(Contact::where('ulid', $this->contactB->ulid)->exists())->toBeFalse();
});

it('blocks updates and deletes on another tenant\'s rows', function () {
    app(CurrentTenant::class)->set($this->tenantA);

    expect(Contact::whereKey($this->contactB->id)->update(['name' => 'Hacked']))->toBe(0)
        ->and(Contact::whereKey($this->contactB->id)->delete())->toBe(0);

    expect(Contact::withoutTenantScope()->find($this->contactB->id)->name)->not->toBe('Hacked');
});

it('fills tenant_id automatically from the current tenant', function () {
    app(CurrentTenant::class)->set($this->tenantA);

    $contact = Contact::create(['phone' => '+919000000001']);

    expect($contact->tenant_id)->toBe($this->tenantA->id);
});

it('refuses to save tenant data when no tenant is known', function () {
    // कोई current tenant नहीं + tenant_id नहीं दिया → database NOT NULL रोक देता है
    expect(fn () => Contact::create(['phone' => '+919000000002']))->toThrow(QueryException::class);
});

it('lets system code see every tenant only when asked explicitly', function () {
    app(CurrentTenant::class)->set($this->tenantA);

    expect(Contact::count())->toBe(1)
        ->and(Contact::withoutTenantScope()->count())->toBe(2);
});

it('runAs switches tenant temporarily and restores the previous one', function () {
    $current = app(CurrentTenant::class);
    $current->set($this->tenantA);

    $seen = $current->runAs($this->tenantB, fn () => Contact::pluck('id')->all());

    expect($seen)->toBe([$this->contactB->id])
        ->and($current->id())->toBe($this->tenantA->id);
});

it('allows the same phone in two tenants but not twice in one tenant', function () {
    Contact::factory()->create(['tenant_id' => $this->tenantB->id, 'phone' => $this->contactA->phone]);

    expect(fn () => Contact::factory()->create([
        'tenant_id' => $this->tenantA->id,
        'phone' => $this->contactA->phone,
    ]))->toThrow(QueryException::class);
});

it('hides platform-level audit logs from tenant users', function () {
    AuditLog::create(['tenant_id' => null, 'event' => 'plan.updated']);              // super admin action
    AuditLog::create(['tenant_id' => $this->tenantA->id, 'event' => 'contact.deleted']);
    AuditLog::create(['tenant_id' => $this->tenantB->id, 'event' => 'contact.deleted']);

    app(CurrentTenant::class)->set($this->tenantA);

    expect(AuditLog::pluck('event')->all())->toBe(['contact.deleted'])
        ->and(AuditLog::withoutTenantScope()->count())->toBe(3);
});

it('deletes all tenant data when a tenant is permanently deleted', function () {
    $this->tenantA->forceDelete();

    expect(Contact::withoutTenantScope()->withTrashed()->whereKey($this->contactA->id)->exists())->toBeFalse()
        ->and(Contact::withoutTenantScope()->whereKey($this->contactB->id)->exists())->toBeTrue();
});
