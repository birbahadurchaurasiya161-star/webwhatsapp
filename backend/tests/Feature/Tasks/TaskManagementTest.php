<?php

use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Role;
use App\Models\Task;
use App\Notifications\LeadFollowUpReminder;
use App\Notifications\TaskAssigned;
use App\Notifications\TaskDueReminder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| Step 17 — Tasks & follow-ups: CRUD, links, assign, due / overdue, dashboard,
| queued notifications, reminders, isolation.  "अब" = 2026-06-15 12:00 IST
|--------------------------------------------------------------------------
*/

function at(string $when): Carbon
{
    return Carbon::parse($when, 'Asia/Kolkata')->utc();
}

function taskFor($tenant, array $attrs = []): Task
{
    return Task::factory()->create(['tenant_id' => $tenant->id, ...$attrs]);
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->travelTo(Carbon::parse('2026-06-15 12:00', 'Asia/Kolkata'));

    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->agent2] = createTenantMember('agent2@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');
    $this->shop->update(['timezone' => 'Asia/Kolkata']);

    $this->lead = Lead::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'Asha Lead']);
    $this->customer = Contact::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'Ravi Customer', 'customer_since' => now()]);
});

it('creates, shows, updates and deletes a task', function () {
    Notification::fake();
    $this->actingAs($this->owner, 'web');

    $task = $this->postJson('/api/v1/tasks', [
        'title' => '  Call   back  ',
        'description' => 'Discuss pricing',
        'priority' => 'high',
        'due_at' => '2026-06-16T11:00:00+05:30',
        'reminder_at' => '2026-06-16T10:45:00+05:30',
        'lead_id' => $this->lead->ulid,
        'assigned_user_id' => $this->agent->ulid,
    ])->assertCreated()->json('data');

    expect($task)->toMatchArray([
        'title' => 'Call back', 'priority' => 'high', 'status' => 'pending', 'is_overdue' => false, 'is_mine' => true,
        'due_at' => '2026-06-16T05:30:00+00:00', 'reminder_at' => '2026-06-16T05:15:00+00:00',
    ])
        ->and($task['lead'])->toMatchArray(['id' => $this->lead->ulid, 'name' => 'Asha Lead'])
        ->and($task['assigned_user']['id'])->toBe($this->agent->ulid)
        ->and(LeadActivity::where('lead_id', $this->lead->id)->where('type', 'task_added')->value('description'))->toBe('Task added: Call back');

    $this->getJson("/api/v1/tasks/{$task['id']}")->assertOk()->assertJsonPath('data.title', 'Call back');

    // Lead से हटाकर customer से जोड़ो; complete करो
    $updated = $this->patchJson("/api/v1/tasks/{$task['id']}", ['contact_id' => $this->customer->ulid, 'lead_id' => null, 'status' => 'completed'])
        ->assertOk()->json('data');
    expect($updated['lead'])->toBeNull()
        ->and($updated['contact'])->toMatchArray(['name' => 'Ravi Customer', 'is_customer' => true])
        ->and($updated['completed_at'])->not->toBeNull()
        ->and($updated['completed_by']['id'])->toBe($this->owner->ulid);

    // फिर से खोलो → completed_at हट जाता है
    $this->patchJson("/api/v1/tasks/{$task['id']}", ['status' => 'in_progress'])->assertOk()
        ->assertJsonPath('data.completed_at', null)->assertJsonPath('data.completed_by', null);

    $this->deleteJson("/api/v1/tasks/{$task['id']}")->assertOk();
    $this->getJson("/api/v1/tasks/{$task['id']}")->assertNotFound();
    expect(Task::withTrashed()->where('ulid', $task['id'])->first()->trashed())->toBeTrue();
});

it('logs task completion on the linked lead timeline', function () {
    $task = taskFor($this->shop, ['title' => 'Send quote', 'lead_id' => $this->lead->id]);

    $this->actingAs($this->owner, 'web')->patchJson("/api/v1/tasks/{$task->ulid}", ['status' => 'completed'])->assertOk();

    expect(LeadActivity::where('lead_id', $this->lead->id)->where('type', 'task_completed')->value('description'))->toBe('Task completed: Send quote');
});

it('validates input and the reminder rules', function () {
    $this->actingAs($this->owner, 'web');

    $this->postJson('/api/v1/tasks', [])->assertUnprocessable()->assertJsonValidationErrors('title');
    $this->postJson('/api/v1/tasks', ['title' => 'X1', 'priority' => 'asap', 'status' => 'done'])
        ->assertUnprocessable()->assertJsonValidationErrors(['priority', 'status']);
    $this->postJson('/api/v1/tasks', ['title' => 'Both', 'lead_id' => $this->lead->ulid, 'contact_id' => $this->customer->ulid])
        ->assertUnprocessable()->assertJsonValidationErrors(['lead_id' => 'Link the task to a lead or a contact, not both.']);
    $this->postJson('/api/v1/tasks', ['title' => 'Rem', 'reminder_at' => '2026-06-16T10:00:00+05:30'])
        ->assertUnprocessable()->assertJsonValidationErrors(['reminder_at' => 'Set a due date before adding a reminder.']);
    $this->postJson('/api/v1/tasks', ['title' => 'Rem', 'due_at' => '2026-06-16T10:00:00+05:30', 'reminder_at' => '2026-06-16T11:00:00+05:30'])
        ->assertUnprocessable()->assertJsonValidationErrors(['reminder_at' => 'The reminder must be on or before the due time.']);
});

it('lets agents assign only to themselves and auto-assigns their own tasks', function () {
    Notification::fake();
    $this->actingAs($this->agent, 'web');

    $mine = $this->postJson('/api/v1/tasks', ['title' => 'My task'])->assertCreated()->json('data');
    expect($mine['assigned_user']['id'])->toBe($this->agent->ulid);

    $this->postJson('/api/v1/tasks', ['title' => 'For agent2', 'assigned_user_id' => $this->agent2->ulid])->assertForbidden();
    $this->patchJson("/api/v1/tasks/{$mine['id']}", ['assigned_user_id' => null])->assertOk()->assertJsonPath('data.assigned_user', null);

    $theirs = taskFor($this->shop, ['assigned_user_id' => $this->agent2->id]);
    $this->patchJson("/api/v1/tasks/{$theirs->ulid}", ['assigned_user_id' => $this->agent->ulid])->assertForbidden();
    $this->patchJson("/api/v1/tasks/{$theirs->ulid}", ['status' => 'completed'])->assertOk();

    // Agent के पास tasks.delete नहीं: अपना बनाया task delete कर सकता है, दूसरे का नहीं
    $this->deleteJson("/api/v1/tasks/{$theirs->ulid}")->assertForbidden();
    $this->deleteJson("/api/v1/tasks/{$mine['id']}")->assertOk();

    expect($this->getJson('/api/v1/tasks')->json('meta.abilities'))->toBe(['create' => true, 'update' => true, 'delete' => false, 'assign' => false]);
    Notification::assertNothingSent(); // खुद को assign करने पर email नहीं
});

it('queues an email when a task is assigned to someone else', function () {
    Queue::fake();
    $this->actingAs($this->owner, 'web');

    $id = $this->postJson('/api/v1/tasks', [
        'title' => 'Prepare demo', 'assigned_user_id' => $this->agent->ulid, 'contact_id' => $this->customer->ulid,
        'due_at' => '2026-06-16T11:00:00+05:30',
    ])->assertCreated()->json('data.id');

    Queue::assertPushed(SendQueuedNotifications::class, fn ($job) => $job->notification instanceof TaskAssigned
        && $job->notifiables->first()->is($this->agent));

    // Mail में snapshot (model नहीं) — worker को tenant data दोबारा नहीं पढ़ना पड़ता
    $job = Queue::pushedJobs()[SendQueuedNotifications::class][0]['job'];
    $mail = $job->notification->toMail($this->agent);
    expect($mail->subject)->toBe('New task: Prepare demo')
        ->and(implode(' ', $mail->introLines))->toContain('Customer: Ravi Customer')->toContain('16 Jun 2026, 11:00 AM')
        ->and($mail->actionUrl)->toEndWith("/tasks?task={$id}");

    // Re-assign to agent2 → एक और; same assignee पर update → नहीं
    $this->patchJson("/api/v1/tasks/{$id}", ['assigned_user_id' => $this->agent2->ulid])->assertOk();
    $this->patchJson("/api/v1/tasks/{$id}", ['title' => 'Prepare demo v2'])->assertOk();
    Queue::assertPushed(SendQueuedNotifications::class, 2);
});

it('uses the queue for every task and lead notification', function () {
    expect(new TaskAssigned(taskFor($this->shop), 'Shop', 'UTC'))->toBeInstanceOf(ShouldQueue::class)
        ->and(new TaskDueReminder(taskFor($this->shop), 'Shop', 'UTC'))->toBeInstanceOf(ShouldQueue::class)
        ->and(new LeadFollowUpReminder($this->lead, 'Shop', 'UTC'))->toBeInstanceOf(ShouldQueue::class);
});

it('lists, filters and counts upcoming and overdue tasks', function () {
    $make = fn (string $title, array $a = []) => taskFor($this->shop, ['title' => $title, ...$a]);
    $make('Overdue call', ['due_at' => at('2026-06-14 10:00'), 'assigned_user_id' => $this->agent->id, 'priority' => 'urgent']);
    $make('Later today', ['due_at' => at('2026-06-15 17:00'), 'assigned_user_id' => $this->agent->id]);
    $make('Next week', ['due_at' => at('2026-06-22 10:00'), 'priority' => 'high', 'lead_id' => $this->lead->id]);
    $make('No date', ['priority' => 'low']);
    $make('Old done', ['due_at' => at('2026-06-10 10:00'), 'status' => 'completed']);
    taskFor($this->otherShop, ['title' => 'Hidden other', 'due_at' => at('2026-06-14 10:00')]);

    $this->actingAs($this->agent, 'web');
    $titles = fn (string $qs) => collect($this->getJson("/api/v1/tasks?{$qs}")->assertOk()->json('data'))->pluck('title')->all();

    expect($titles('due=overdue'))->toBe(['Overdue call'])            // completed task overdue नहीं
        ->and($titles('due=today'))->toBe(['Later today'])
        ->and($titles('due=upcoming'))->toBe(['Next week'])
        ->and($titles('due=none'))->toBe(['No date'])
        ->and($titles('status=open'))->toBe(['Overdue call', 'Later today', 'Next week', 'No date'])   // due date asc, खाली आख़िर में
        ->and($titles('status=completed'))->toBe(['Old done'])
        ->and($titles('assigned_to=me&status=open'))->toBe(['Overdue call', 'Later today'])
        ->and($titles('priority=urgent,high'))->toBe(['Overdue call', 'Next week'])
        ->and($titles("lead={$this->lead->ulid}"))->toBe(['Next week'])
        ->and($titles('search=week'))->toBe(['Next week'])
        ->and($titles('sort=priority&direction=desc&status=open'))->toBe(['Overdue call', 'Next week', 'Later today', 'No date'])
        ->and($titles('search=hidden'))->toBe([]);

    expect($this->getJson('/api/v1/tasks?assigned_to=me')->json('meta.counts'))
        ->toBe(['open' => 2, 'overdue' => 1, 'today' => 1, 'upcoming' => 0, 'completed' => 0, 'all' => 2]);
    expect($this->getJson('/api/v1/tasks')->json('meta.counts'))
        ->toBe(['open' => 4, 'overdue' => 1, 'today' => 1, 'upcoming' => 1, 'completed' => 1, 'all' => 5]);

    $this->getJson('/api/v1/tasks?status=done&due=soon&sort=hack')->assertUnprocessable()
        ->assertJsonValidationErrors(['status', 'due', 'sort']);
});

it('shows my task and lead follow-up reminders on the dashboard', function () {
    taskFor($this->shop, ['title' => 'Overdue call', 'due_at' => at('2026-06-14 10:00'), 'assigned_user_id' => $this->agent->id, 'lead_id' => $this->lead->id]);
    taskFor($this->shop, ['title' => 'Later today', 'due_at' => at('2026-06-15 17:00'), 'assigned_user_id' => $this->agent->id, 'contact_id' => $this->customer->id]);
    taskFor($this->shop, ['title' => 'Tomorrow', 'due_at' => at('2026-06-16 10:00'), 'assigned_user_id' => $this->agent->id]);
    taskFor($this->shop, ['title' => 'Not mine', 'due_at' => at('2026-06-14 10:00'), 'assigned_user_id' => $this->agent2->id]);
    Lead::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'Lead due', 'assigned_user_id' => $this->agent->id, 'follow_up_at' => at('2026-06-15 15:00')]);

    $follow = $this->actingAs($this->agent, 'web')->getJson('/api/v1/dashboard')->assertOk()->json('data.follow_ups');

    expect($follow['tasks'])->toMatchArray(['overdue' => 1, 'today' => 1])
        ->and(collect($follow['tasks']['items'])->pluck('title')->all())->toBe(['Overdue call', 'Later today'])
        ->and($follow['tasks']['items'][0]['related'])->toMatchArray(['type' => 'lead', 'name' => 'Asha Lead'])
        ->and($follow['tasks']['items'][1]['related'])->toMatchArray(['type' => 'customer', 'name' => 'Ravi Customer'])
        ->and($follow['leads'])->toMatchArray(['overdue' => 0, 'today' => 1])
        ->and($follow['leads']['items'][0]['name'])->toBe('Lead due');
});

it('queues due task reminders once, to an active member, inside the right tenant', function () {
    Notification::fake();
    $due = taskFor($this->shop, ['title' => 'Due', 'assigned_user_id' => $this->agent->id, 'due_at' => at('2026-06-15 12:30'), 'reminder_at' => at('2026-06-15 11:59')]);
    $unassigned = taskFor($this->shop, ['title' => 'Unassigned', 'created_by' => $this->owner->id, 'due_at' => at('2026-06-15 13:00'), 'reminder_at' => at('2026-06-15 11:00')]);
    taskFor($this->shop, ['title' => 'Later', 'assigned_user_id' => $this->agent->id, 'due_at' => at('2026-06-20 10:00'), 'reminder_at' => at('2026-06-20 09:00')]);
    taskFor($this->shop, ['title' => 'Done', 'status' => 'completed', 'assigned_user_id' => $this->agent->id, 'due_at' => at('2026-06-15 12:30'), 'reminder_at' => at('2026-06-15 11:00')]);
    $theirs = taskFor($this->otherShop, ['title' => 'Other shop', 'assigned_user_id' => $this->other->id, 'due_at' => at('2026-06-15 12:30'), 'reminder_at' => at('2026-06-15 11:00')]);

    $this->artisan('tasks:send-reminders')->assertSuccessful();
    $this->artisan('tasks:send-reminders')->assertSuccessful();   // दूसरी बार कुछ नहीं

    Notification::assertSentToTimes($this->agent, TaskDueReminder::class, 1);
    Notification::assertSentToTimes($this->owner, TaskDueReminder::class, 1);   // unassigned → बनाने वाला
    Notification::assertSentToTimes($this->other, TaskDueReminder::class, 1);
    expect($due->fresh()->reminder_sent_at)->not->toBeNull()
        ->and($unassigned->fresh()->reminder_sent_at)->not->toBeNull()
        ->and($theirs->fresh()->tenant_id)->toBe($this->otherShop->id);

    // Reminder का समय बदला → दोबारा भेजा जा सकता है
    $due->update(['reminder_at' => at('2026-06-15 11:58')]);
    expect($due->fresh()->reminder_sent_at)->toBeNull();

    // Agent अब member नहीं → email नहीं, पर दोबारा कोशिश भी नहीं
    $this->agent->memberships()->update(['status' => 'suspended']);
    $this->artisan('tasks:send-reminders')->assertSuccessful();
    Notification::assertSentToTimes($this->agent, TaskDueReminder::class, 1);
    expect($due->fresh()->reminder_sent_at)->not->toBeNull();
});

it('isolates tasks between workspaces', function () {
    $theirs = taskFor($this->otherShop, ['title' => 'Secret task']);
    $theirLead = Lead::factory()->create(['tenant_id' => $this->otherShop->id]);
    $theirContact = Contact::factory()->create(['tenant_id' => $this->otherShop->id]);
    $this->actingAs($this->owner, 'web');

    $this->getJson("/api/v1/tasks/{$theirs->ulid}")->assertNotFound();
    $this->patchJson("/api/v1/tasks/{$theirs->ulid}", ['title' => 'Hacked'])->assertNotFound();
    $this->deleteJson("/api/v1/tasks/{$theirs->ulid}")->assertNotFound();
    $this->postJson('/api/v1/tasks', ['title' => 'X1', 'lead_id' => $theirLead->ulid])->assertUnprocessable()->assertJsonValidationErrors('lead_id');
    $this->postJson('/api/v1/tasks', ['title' => 'X1', 'contact_id' => $theirContact->ulid])->assertUnprocessable()->assertJsonValidationErrors('contact_id');
    $this->postJson('/api/v1/tasks', ['title' => 'X1', 'assigned_user_id' => $this->other->ulid])->assertUnprocessable()->assertJsonValidationErrors('assigned_user_id');
    // tenant_id input से नहीं लिया जाता
    $mine = $this->postJson('/api/v1/tasks', ['title' => 'Mine', 'tenant_id' => $this->otherShop->id])->assertCreated()->json('data.id');

    expect(Task::withoutTenantScope()->where('ulid', $mine)->value('tenant_id'))->toBe($this->shop->id)
        ->and($theirs->fresh()->title)->toBe('Secret task')
        ->and(collect($this->getJson("/api/v1/tasks?lead={$theirLead->ulid}")->json('data')))->toBeEmpty();
});
