<?php

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Role;
use App\Notifications\LeadFollowUpReminder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

/*
|--------------------------------------------------------------------------
| Step 15 — Leads: search / filters / counts, CSV export, follow-up reminders
|--------------------------------------------------------------------------
| "अब" = 2026-06-15 12:00 IST
*/

function ist(string $at): Carbon
{
    return Carbon::parse($at, 'Asia/Kolkata')->utc();
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->travelTo(Carbon::parse('2026-06-15 12:00', 'Asia/Kolkata'));

    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');

    $make = fn (array $a) => Lead::factory()->create(['tenant_id' => $this->shop->id, ...$a]);
    $this->overdue = $make(['name' => 'Overdue Om', 'status' => 'contacted', 'assigned_user_id' => $this->agent->id, 'follow_up_at' => ist('2026-06-14 10:00')]);
    $this->today = $make(['name' => 'Today Tara', 'status' => 'interested', 'assigned_user_id' => $this->agent->id, 'follow_up_at' => ist('2026-06-15 18:00'), 'company' => 'Globex']);
    $this->upcoming = $make(['name' => 'Later Lal', 'status' => 'qualified', 'follow_up_at' => ist('2026-06-20 10:00'), 'phone' => '+919855555555']);
    $this->closed = $make(['name' => 'Done Dev', 'status' => 'converted', 'follow_up_at' => ist('2026-06-10 10:00'), 'requirement' => 'Solar panels']);
    Lead::factory()->create(['tenant_id' => $this->otherShop->id, 'name' => 'Hidden Other', 'status' => 'new']);
});

it('searches name, company, requirement and phone', function () {
    freshBrowser();
    $this->actingAs($this->owner, 'web');
    $names = fn (string $q) => collect($this->getJson('/api/v1/leads?search='.urlencode($q))->assertOk()->json('data'))->pluck('name')->all();

    expect($names('tara'))->toBe(['Today Tara'])
        ->and($names('globex'))->toBe(['Today Tara'])
        ->and($names('solar'))->toBe(['Done Dev'])
        ->and($names('98555 55555'))->toBe(['Later Lal'])
        ->and($names('hidden'))->toBe([]);
});

it('filters by status, assignee and follow-up, with status counts and my follow-ups', function () {
    freshBrowser();
    $this->actingAs($this->agent, 'web');
    $names = fn (string $qs) => collect($this->getJson("/api/v1/leads?{$qs}")->assertOk()->json('data'))->pluck('name')->sort()->values()->all();

    expect($names('status=contacted,interested'))->toBe(['Overdue Om', 'Today Tara'])
        ->and($names('assigned_to=me'))->toBe(['Overdue Om', 'Today Tara'])
        ->and($names('assigned_to=unassigned'))->toBe([])           // agent (leads.view_all नहीं) को unassigned leads दिखती ही नहीं
        ->and($names('assigned_to='.$this->other->ulid))->toBe([])
        ->and($names('follow_up=overdue'))->toBe(['Overdue Om'])      // बंद (converted) lead overdue नहीं
        ->and($names('follow_up=today'))->toBe(['Today Tara'])
        ->and($names('follow_up=upcoming'))->toBe([]);

    $meta = $this->getJson('/api/v1/leads?status=new&search=o')->json('meta');
    expect($meta['status_counts'])->toMatchArray(['contacted' => 1, 'interested' => 1, 'qualified' => 0, 'converted' => 0, 'new' => 0])
        ->and($meta['follow_ups'])->toBe(['overdue' => 1, 'today' => 1])
        ->and($meta['abilities'])->toMatchArray(['create' => true, 'assign' => false, 'export' => false, 'delete' => false, 'view_all' => false]);

    // Owner (leads.view_all) सब देखता है
    freshBrowser();
    $this->actingAs($this->owner, 'web');
    expect($names('assigned_to=unassigned'))->toBe(['Done Dev', 'Later Lal'])
        ->and($names('follow_up=upcoming'))->toBe(['Later Lal']);
    freshBrowser();
    $this->actingAs($this->agent, 'web');

    $this->getJson('/api/v1/leads?status=won&sort=hack&follow_up=soon')->assertUnprocessable()
        ->assertJsonValidationErrors(['status', 'sort', 'follow_up']);
});

it('sorts by follow-up date with empty dates last', function () {
    Lead::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'No Date', 'follow_up_at' => null]);

    $names = collect($this->actingAs($this->owner, 'web')->getJson('/api/v1/leads?sort=follow_up_at')->json('data'))->pluck('name')->all();
    expect($names)->toBe(['Done Dev', 'Overdue Om', 'Today Tara', 'Later Lal', 'No Date']);
});

it('exports filtered leads of this business only, as CSV', function () {
    Lead::factory()->create(['tenant_id' => $this->shop->id, 'name' => '=cmd|calc', 'status' => 'new']);

    $csv = $this->actingAs($this->owner, 'web')->get('/api/v1/leads/export?sort=name')->assertOk()->streamedContent();
    expect($csv)->toStartWith("\xEF\xBB\xBFName,Mobile,Email,Company,Requirement,Status,Source,\"UTM source\",\"UTM medium\",\"UTM campaign\",\"Assigned to\"")
        ->and($csv)->toContain("'=cmd|calc")
        ->and($csv)->toContain('Today Tara')
        ->and($csv)->toContain(',Interested,')
        ->and($csv)->toContain($this->agent->name)
        ->and($csv)->not->toContain('Hidden Other');

    $filtered = $this->get('/api/v1/leads/export?status=qualified')->streamedContent();
    expect($filtered)->toContain('Later Lal')->not->toContain('Today Tara');

    freshBrowser();
    $this->actingAs($this->agent, 'web')->getJson('/api/v1/leads/export')->assertForbidden();
});

it('lists the business\'s lead sources', function () {
    freshBrowser();
    $this->actingAs($this->owner, 'web')->getJson('/api/v1/lead-sources')->assertOk()->assertJsonCount(7, 'data');
});

it('emails due reminders once, to the assignee, and logs it', function () {
    Notification::fake();
    $this->overdue->update(['reminder_at' => ist('2026-06-15 11:55')]);           // due
    $this->upcoming->update(['reminder_at' => ist('2026-06-20 09:00')]);          // अभी नहीं
    $this->closed->update(['reminder_at' => ist('2026-06-15 11:00')]);            // बंद lead → नहीं
    $otherLead = Lead::factory()->create(['tenant_id' => $this->otherShop->id, 'created_by' => $this->other->id, 'follow_up_at' => ist('2026-06-15 12:30'), 'reminder_at' => ist('2026-06-15 11:59')]);

    $this->artisan('leads:send-reminders')->assertSuccessful();
    $this->artisan('leads:send-reminders')->assertSuccessful();   // दोबारा नहीं जाता

    Notification::assertSentToTimes($this->agent, LeadFollowUpReminder::class, 1);
    Notification::assertSentToTimes($this->other, LeadFollowUpReminder::class, 1);   // unassigned → बनाने वाला
    Notification::assertNotSentTo($this->owner, LeadFollowUpReminder::class);

    expect($this->overdue->fresh()->reminder_sent_at)->not->toBeNull()
        ->and($this->upcoming->fresh()->reminder_sent_at)->toBeNull()
        ->and($this->closed->fresh()->reminder_sent_at)->toBeNull()
        ->and(LeadActivity::withoutTenantScope()->where('lead_id', $this->overdue->id)->value('description'))->toBe("Follow-up reminder sent to {$this->agent->name}")
        ->and(LeadActivity::withoutTenantScope()->where('lead_id', $otherLead->id)->value('tenant_id'))->toBe($this->otherShop->id);

    // Reminder का समय बदला → फिर से भेजा जा सकता है
    $this->overdue->refresh()->update(['reminder_at' => ist('2026-06-15 11:58')]);
    expect($this->overdue->fresh()->reminder_sent_at)->toBeNull();
});

it('builds a reminder email with a link to the lead', function () {
    $mail = (new LeadFollowUpReminder($this->today, 'Shop', 'Asia/Kolkata'))->toMail($this->agent);

    expect($mail->subject)->toBe('Follow-up reminder: Today Tara')
        ->and($mail->actionUrl)->toBe(config('saas.frontend_url').'/leads/'.$this->today->ulid)
        ->and(implode(' ', $mail->introLines))->toContain('15 Jun 2026, 06:00 PM');
});
