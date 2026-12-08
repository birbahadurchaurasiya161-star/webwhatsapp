<?php

use App\Enums\ContactActivityType;
use App\Models\Contact;
use App\Models\ContactActivity;
use App\Services\Contacts\ContactService;
use App\Support\PhoneNumber;
use App\Support\Tenancy\CurrentTenant;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Stage 1 — schema, ContactService (activity history), PhoneNumber
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    [$this->user, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');
    app(CurrentTenant::class)->set($this->shop);
    $this->service = app(ContactService::class);
});

it('adds company/address columns and the contact_activities table', function () {
    expect(Schema::hasColumns('contacts', ['company', 'address']))->toBeTrue()
        ->and(Schema::hasColumns('contact_activities', ['tenant_id', 'contact_id', 'user_id', 'type', 'description', 'changes', 'created_at']))->toBeTrue()
        ->and(Schema::hasColumn('contact_activities', 'updated_at'))->toBeFalse();
});

it('logs created, updated (with old → new) and deleted activities', function () {
    $contact = $this->service->create(['name' => 'Asha', 'phone' => '+919800000001', 'company' => 'Acme'], $this->user);
    $this->service->update($contact, ['company' => 'Globex', 'name' => 'Asha'], $this->user);
    $this->service->update($contact, ['name' => 'Asha'], $this->user); // कोई बदलाव नहीं → log नहीं
    $this->service->delete($contact, $this->user);

    $activities = ContactActivity::where('contact_id', $contact->id)->orderBy('id')->get();

    expect($activities->pluck('type')->all())->toBe([ContactActivityType::Created, ContactActivityType::Updated, ContactActivityType::Deleted])
        ->and($activities[1]->changes)->toEqual(['company' => ['old' => 'Acme', 'new' => 'Globex']])
        ->and($activities[0]->user_id)->toBe($this->user->id)
        ->and($activities[0]->tenant_id)->toBe($this->shop->id)
        ->and(Contact::find($contact->id))->toBeNull()
        ->and(Contact::withTrashed()->find($contact->id)->trashed())->toBeTrue();
});

it('restores a soft-deleted contact instead of creating a duplicate phone', function () {
    $old = $this->service->create(['name' => 'Old', 'phone' => '+919800000002'], $this->user);
    $this->service->delete($old, $this->user);

    $again = $this->service->create(['name' => 'New name', 'phone' => '+919800000002'], $this->user);

    expect($again->id)->toBe($old->id)
        ->and($again->name)->toBe('New name')
        ->and(Contact::withTrashed()->where('phone', '+919800000002')->count())->toBe(1)
        ->and(ContactActivity::where('contact_id', $old->id)->pluck('type')->map->value->all())
        ->toContain('restored', 'updated');
});

it('keeps activities inside the tenant', function () {
    $contact = $this->service->create(['phone' => '+919800000003'], $this->user);

    app(CurrentTenant::class)->set($this->otherShop);
    expect(ContactActivity::count())->toBe(0);

    app(CurrentTenant::class)->set($this->shop);
    expect(ContactActivity::count())->toBe(1)
        ->and(fn () => ContactActivity::first()->update(['description' => 'x']))->toThrow(LogicException::class);
});

it('normalizes phone numbers to E.164', function (?string $raw, ?string $dial, ?string $expected) {
    expect(PhoneNumber::normalize($raw, $dial))->toBe($expected);
})->with([
    'already E.164' => ['+91 98765-43210', null, '+919876543210'],
    'local with default code' => ['98765 43210', '91', '+919876543210'],
    'leading zero' => ['098765 43210', '91', '+919876543210'],
    'country code without plus' => ['919876543210', '91', '+919876543210'],
    '00 prefix' => ['0091 98765 43210', null, '+919876543210'],
    'no default code' => ['9876543210', null, null],
    'too short' => ['12345', '91', null],
    'letters' => ['98765abcde', '91', null],
    'empty' => ['', '91', null],
]);
