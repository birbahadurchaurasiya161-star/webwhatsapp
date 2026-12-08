<?php

use App\Models\Contact;
use App\Models\ContactActivity;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadNote;
use App\Models\LeadSource;
use App\Models\Role;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Carbon;

/*
|--------------------------------------------------------------------------
| Step 15 — Leads: CRUD, status, assign, notes, history, convert, isolation
|--------------------------------------------------------------------------
*/

function leadFor($tenant, array $attrs = []): Lead
{
    return Lead::factory()->create(['tenant_id' => $tenant->id, ...$attrs]);
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->travelTo(Carbon::parse('2026-06-15 12:00', 'Asia/Kolkata'));

    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->agent2] = createTenantMember('agent2@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');
});

it('creates a lead with all fields, normalizes input and logs history', function () {
    $source = LeadSource::withoutTenantScope()->where('tenant_id', $this->shop->id)->first();

    $id = $this->actingAs($this->owner, 'web')->postJson('/api/v1/leads', [
        'name' => '  Asha   Verma ',
        'phone' => '98765 43210',
        'email' => 'ASHA@x.test',
        'company' => 'Verma Traders',
        'requirement' => 'Needs 20 ACs for new office',
        'lead_source_id' => $source->id,
        'assigned_user_id' => $this->agent->ulid,
        'follow_up_at' => '2026-06-16T11:00:00+05:30',
        'reminder_at' => '2026-06-16T10:30:00+05:30',
        'value' => 150000,
        'tenant_id' => $this->otherShop->id,
    ])->assertCreated()
        ->assertJsonPath('data.name', 'Asha Verma')
        ->assertJsonPath('data.phone', '+919876543210')
        ->assertJsonPath('data.email', 'asha@x.test')
        ->assertJsonPath('data.status', 'new')
        ->assertJsonPath('data.assigned_user.name', $this->agent->name)
        ->assertJsonPath('data.created_by.name', $this->owner->name)
        ->assertJsonPath('data.source.name', $source->name)
        ->assertJsonPath('data.follow_up_at', '2026-06-16T05:30:00+00:00')
        ->assertJsonPath('data.contact', null)
        ->json('data.id');

    $lead = Lead::withoutTenantScope()->where('ulid', $id)->sole();
    expect($lead->tenant_id)->toBe($this->shop->id)
        ->and(LeadActivity::withoutTenantScope()->where('lead_id', $lead->id)->orderBy('id')->pluck('type')->map->value->all())
        ->toBe(['created', 'assigned', 'follow_up_set']);
});

it('validates lead input', function () {
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/leads', [
        'phone' => '123', 'email' => 'nope', 'status' => 'won', 'value' => -5,
    ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'phone', 'email', 'status', 'value']);

    // Reminder follow-up के बाद नहीं, और follow-up के बिना नहीं
    $this->postJson('/api/v1/leads', ['name' => 'A', 'phone' => '+919800000001', 'follow_up_at' => '2026-06-16T10:00:00+05:30', 'reminder_at' => '2026-06-16T11:00:00+05:30'])
        ->assertUnprocessable()->assertJsonPath('errors.reminder_at.0', 'The reminder must be on or before the follow-up time.');
    $this->postJson('/api/v1/leads', ['name' => 'A', 'phone' => '+919800000001', 'reminder_at' => '2026-06-16T11:00:00+05:30'])
        ->assertUnprocessable()->assertJsonPath('errors.reminder_at.0', 'Set a follow-up date before adding a reminder.');
});

it('moves through all statuses, stamping converted/lost dates and logging each change', function () {
    $lead = leadFor($this->shop);
    freshBrowser();
    $this->actingAs($this->owner, 'web');

    foreach (['contacted', 'interested', 'qualified', 'converted'] as $status) {
        $this->patchJson("/api/v1/leads/{$lead->ulid}", ['status' => $status])->assertOk()->assertJsonPath('data.status', $status);
    }
    expect($lead->fresh()->converted_at)->not->toBeNull();

    $this->patchJson("/api/v1/leads/{$lead->ulid}", ['status' => 'lost', 'lost_reason' => 'Budget'])->assertOk();
    $lead->refresh();
    expect($lead->converted_at)->toBeNull()->and($lead->lost_at)->not->toBeNull()->and($lead->lost_reason)->toBe('Budget');

    $this->getJson("/api/v1/leads/{$lead->ulid}/activities")
        ->assertJsonPath('data.0.description', 'Status changed from Converted to Lost')
        ->assertJsonPath('data.0.changes.status.new', 'lost')
        ->assertJsonCount(6, 'data');   // 5 status changes + lost_reason वाला details update
});

it('logs field changes with old and new values', function () {
    $lead = leadFor($this->shop, ['company' => 'Old Co']);

    freshBrowser();
    $this->actingAs($this->owner, 'web')->patchJson("/api/v1/leads/{$lead->ulid}", ['company' => 'New Co', 'requirement' => 'Bigger order'])->assertOk();

    $activity = LeadActivity::withoutTenantScope()->where('lead_id', $lead->id)->sole();
    expect($activity->type->value)->toBe('updated')
        ->and($activity->changes['company'])->toEqual(['old' => 'Old Co', 'new' => 'New Co'])
        ->and($activity->user_id)->toBe($this->owner->id);
});

it('assigns leads only with permission (agents may take or drop their own)', function () {
    $lead = leadFor($this->shop, ['assigned_user_id' => $this->agent->id]);

    // Agent: अपनी lead दूसरे को assign नहीं कर सकता
    freshBrowser();
    $this->actingAs($this->agent, 'web')->postJson("/api/v1/leads/{$lead->ulid}/assign", ['user_id' => $this->agent2->ulid])->assertForbidden();
    // खुद को दोबारा (no-op) और छोड़ना — ठीक
    $this->postJson("/api/v1/leads/{$lead->ulid}/assign", ['user_id' => $this->agent->ulid])->assertOk()->assertJsonPath('data.assigned_user.name', $this->agent->name);
    $this->postJson("/api/v1/leads/{$lead->ulid}/assign", ['user_id' => null])->assertOk()->assertJsonPath('data.assigned_user', null);
    // छोड़ने के बाद lead उसे दिखती ही नहीं (leads.view_all नहीं) → 404
    $this->postJson("/api/v1/leads/{$lead->ulid}/assign", ['user_id' => $this->agent->ulid])->assertNotFound();

    // Owner: किसी भी member को; दूसरे business के user को नहीं
    freshBrowser();
    $this->actingAs($this->owner, 'web')->postJson("/api/v1/leads/{$lead->ulid}/assign", ['user_id' => $this->agent2->ulid])->assertOk();
    $this->postJson("/api/v1/leads/{$lead->ulid}/assign", ['user_id' => $this->other->ulid])->assertUnprocessable()->assertJsonValidationErrors('user_id');

    // Agent दूसरे की lead को खुद पर नहीं खींच सकता (उसे वो दिखती भी नहीं)
    freshBrowser();
    $this->actingAs($this->agent, 'web')->postJson("/api/v1/leads/{$lead->ulid}/assign", ['user_id' => $this->agent->ulid])->assertNotFound();

    expect($lead->fresh()->assigned_user_id)->toBe($this->agent2->id)
        ->and(LeadActivity::withoutTenantScope()->where('lead_id', $lead->id)->where('type', 'assigned')->count())->toBe(2);
});

it('auto-assigns a lead to the agent who creates it', function () {
    freshBrowser();
    $this->actingAs($this->agent, 'web')
        ->postJson('/api/v1/leads', ['name' => 'Walk-in', 'phone' => '+919811111111'])
        ->assertCreated()->assertJsonPath('data.assigned_user.name', $this->agent->name);

    $this->postJson('/api/v1/leads', ['name' => 'X', 'phone' => '+919811111112', 'assigned_user_id' => $this->agent2->ulid])->assertForbidden();
});

it('adds, edits and deletes notes with author rules', function () {
    // agent को assign, agent2 ने बनाई — दोनों को दिखती है
    $lead = leadFor($this->shop, ['assigned_user_id' => $this->agent->id, 'created_by' => $this->agent2->id]);

    $noteId = $this->actingAs($this->agent, 'web')->postJson("/api/v1/leads/{$lead->ulid}/notes", ['body' => 'Called, wants a demo'])
        ->assertCreated()->assertJsonPath('data.is_mine', true)->json('data.id');
    $this->postJson("/api/v1/leads/{$lead->ulid}/notes", ['body' => ''])->assertUnprocessable();

    // दूसरा agent edit/delete नहीं कर सकता
    freshBrowser();
    $this->actingAs($this->agent2, 'web')->patchJson("/api/v1/leads/{$lead->ulid}/notes/{$noteId}", ['body' => 'x'])->assertForbidden();
    $this->deleteJson("/api/v1/leads/{$lead->ulid}/notes/{$noteId}")->assertForbidden();

    freshBrowser();
    $this->actingAs($this->agent, 'web')->patchJson("/api/v1/leads/{$lead->ulid}/notes/{$noteId}", ['body' => 'Demo on Monday'])->assertOk()->assertJsonPath('data.body', 'Demo on Monday');
    $this->getJson("/api/v1/leads/{$lead->ulid}/notes")->assertJsonCount(1, 'data')->assertJsonPath('data.0.user.name', $this->agent->name);

    // Owner (leads.delete) किसी का भी note हटा सकता है
    freshBrowser();
    $this->actingAs($this->owner, 'web')->deleteJson("/api/v1/leads/{$lead->ulid}/notes/{$noteId}")->assertOk();
    expect(LeadNote::withoutTenantScope()->count())->toBe(0)
        ->and(LeadActivity::withoutTenantScope()->where('type', 'note_added')->count())->toBe(1);
});

it('converts a lead to a new contact, then to a customer', function () {
    $lead = leadFor($this->shop, ['name' => 'Ravi', 'phone' => '+919822222222', 'email' => 'ravi@x.test', 'company' => 'RK']);
    freshBrowser();
    $this->actingAs($this->owner, 'web');

    $this->postJson("/api/v1/leads/{$lead->ulid}/convert", ['as' => 'contact'])
        ->assertOk()
        ->assertJsonPath('data.status', 'new')
        ->assertJsonPath('data.contact.name', 'Ravi')
        ->assertJsonPath('data.contact.is_customer', false);

    $contact = Contact::withoutTenantScope()->where('phone', '+919822222222')->sole();
    expect($contact->tenant_id)->toBe($this->shop->id)->and($contact->email)->toBe('ravi@x.test')->and($contact->source)->toBe('lead');

    $this->postJson("/api/v1/leads/{$lead->ulid}/convert", ['as' => 'customer'])
        ->assertOk()
        ->assertJsonPath('data.status', 'converted')
        ->assertJsonPath('data.contact.is_customer', true);

    expect(Contact::withoutTenantScope()->where('phone', '+919822222222')->count())->toBe(1)
        ->and($contact->fresh()->customer_since)->not->toBeNull()
        ->and(ContactActivity::withoutTenantScope()->where('contact_id', $contact->id)->pluck('type')->map->value->all())
        ->toContain('created', 'lead_converted');
});

it('links conversion to an existing contact with the same mobile without overwriting it', function () {
    $existing = Contact::factory()->create(['tenant_id' => $this->shop->id, 'phone' => '+919833333333', 'name' => 'Existing', 'company' => null]);
    Contact::factory()->create(['tenant_id' => $this->shop->id, 'phone' => '+919833333334', 'email' => 'taken@x.test']);
    $lead = leadFor($this->shop, ['name' => 'Lead Name', 'phone' => '+919833333333', 'company' => 'Filled Co', 'email' => 'taken@x.test']);

    freshBrowser();
    $this->actingAs($this->owner, 'web')->postJson("/api/v1/leads/{$lead->ulid}/convert", ['as' => 'contact'])
        ->assertOk()->assertJsonPath('data.contact.id', $existing->ulid);

    $existing->refresh();
    expect($existing->name)->toBe('Existing')        // मौजूदा data नहीं बदला
        ->and($existing->company)->toBe('Filled Co')  // खाली field भरा
        ->and($existing->email)->toBeNull()           // दूसरे contact का email नहीं लिया
        ->and(Contact::withoutTenantScope()->where('phone', '+919833333333')->count())->toBe(1);
});

it('never links a conversion to another business\'s contact', function () {
    Contact::factory()->create(['tenant_id' => $this->otherShop->id, 'phone' => '+919844444444']);
    $lead = leadFor($this->shop, ['phone' => '+919844444444']);

    freshBrowser();
    $this->actingAs($this->owner, 'web')->postJson("/api/v1/leads/{$lead->ulid}/convert", ['as' => 'customer'])->assertOk();

    expect(Contact::withoutTenantScope()->where('phone', '+919844444444')->pluck('tenant_id')->sort()->values()->all())
        ->toBe([$this->shop->id, $this->otherShop->id])
        ->and(Contact::withoutTenantScope()->where('tenant_id', $this->otherShop->id)->value('customer_since'))->toBeNull();
});

it('blocks every lead endpoint for another business\'s lead', function () {
    $theirs = leadFor($this->otherShop, ['name' => 'Secret']);
    $note = LeadNote::create(['tenant_id' => $this->otherShop->id, 'lead_id' => $theirs->id, 'body' => 'secret note']);
    $mine = leadFor($this->shop);

    freshBrowser();
    $this->actingAs($this->owner, 'web');
    $this->getJson("/api/v1/leads/{$theirs->ulid}")->assertNotFound();
    $this->patchJson("/api/v1/leads/{$theirs->ulid}", ['name' => 'Hacked'])->assertNotFound();
    $this->deleteJson("/api/v1/leads/{$theirs->ulid}")->assertNotFound();
    $this->postJson("/api/v1/leads/{$theirs->ulid}/assign", ['user_id' => null])->assertNotFound();
    $this->postJson("/api/v1/leads/{$theirs->ulid}/convert", ['as' => 'contact'])->assertNotFound();
    $this->getJson("/api/v1/leads/{$theirs->ulid}/activities")->assertNotFound();
    $this->getJson("/api/v1/leads/{$theirs->ulid}/notes")->assertNotFound();
    $this->postJson("/api/v1/leads/{$theirs->ulid}/notes", ['body' => 'x'])->assertNotFound();
    // अपनी lead के URL में दूसरे tenant का note id
    $this->patchJson("/api/v1/leads/{$mine->ulid}/notes/{$note->id}", ['body' => 'x'])->assertNotFound();
    $this->deleteJson("/api/v1/leads/{$mine->ulid}/notes/{$note->id}")->assertNotFound();

    expect($theirs->fresh()->name)->toBe('Secret')->and($note->fresh()->body)->toBe('secret note')
        ->and(collect($this->getJson('/api/v1/leads')->json('data'))->pluck('name'))->not->toContain('Secret');
});

it('deletes leads only with permission', function () {
    $lead = leadFor($this->shop, ['assigned_user_id' => $this->agent->id]);

    freshBrowser();
    $this->actingAs($this->agent, 'web')->deleteJson("/api/v1/leads/{$lead->ulid}")->assertForbidden();
    freshBrowser();
    $this->actingAs($this->owner, 'web')->deleteJson("/api/v1/leads/{$lead->ulid}")->assertOk();

    expect(Lead::withoutTenantScope()->find($lead->id))->toBeNull()
        ->and(Lead::withoutTenantScope()->withTrashed()->find($lead->id))->not->toBeNull();
});
