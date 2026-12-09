<?php

use App\Events\InboxUpdated;
use App\Jobs\RunAutomations;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Role;
use App\Models\Task;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Services\Automation\AutomationActions;
use App\Services\Leads\LeadService;
use App\Support\Tenancy\CurrentTenant;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/', 'Accept' => 'application/json']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config(['services.meta.app_id' => '111', 'services.meta.app_secret' => 'app-secret', 'services.meta.graph_version' => 'v23.0', 'services.meta.graph_url' => 'https://graph.facebook.com']);
    Queue::fake([SendWhatsAppMessage::class]);   // Meta को असल में कुछ नहीं जाता
    Event::fake([InboxUpdated::class]);

    [$this->owner, $this->shop] = createTenantMember('owner@au.test', 'Shop');
    [$this->agentA] = createTenantMember('agent-a@au.test', 'Shop', Role::AGENT, $this->shop);
    [$this->agentB] = createTenantMember('agent-b@au.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@au-other.test', 'Other');

    $this->account = WhatsappAccount::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'waba_id' => '8001', 'name' => 'Shop', 'access_token' => 'EAAG-x', 'status' => 'active', 'provider' => 'meta_cloud', 'connected_by' => $this->owner->id]);
    $this->number = WhatsappNumber::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'whatsapp_account_id' => $this->account->id, 'phone_number_id' => 'PN-AU', 'display_phone_number' => '+1 555-010-8001', 'status' => 'connected', 'is_default' => true]);
    $this->contact = Contact::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'name' => 'Ravi Kumar', 'phone' => '+919876511111']);
    $this->conv = Conversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'contact_id' => $this->contact->id, 'whatsapp_number_id' => $this->number->id, 'status' => 'open', 'last_message_at' => now(), 'window_expires_at' => now()->addDay()]);
});

function auRule($test, string $trigger, array $conditions, array $actions, array $extra = []): Automation
{
    return Automation::withoutTenantScope()->create(['tenant_id' => $test->shop->id, 'name' => ucfirst($trigger).' rule', 'trigger' => $trigger, 'conditions' => $conditions, 'actions' => $actions, 'is_active' => true, 'activated_at' => now()->subDay(), ...$extra]);
}

function auInbound($test, string $text, array $attrs = []): Message
{
    static $n = 1;
    $m = Message::withoutTenantScope()->create(['tenant_id' => $test->shop->id, 'conversation_id' => $test->conv->id, 'contact_id' => $test->contact->id, 'whatsapp_number_id' => $test->number->id, 'direction' => 'inbound', 'type' => 'text', 'body' => $text, 'status' => 'received', 'wa_message_id' => 'wamid.AU'.$n++, 'sent_at' => now(), ...$attrs]);
    RunAutomations::dispatchSync($test->shop->id, 'message', $m->id);

    return $m;
}

function auOutbound($test): Collection
{
    return Message::withoutTenantScope()->where('conversation_id', $test->conv->id)->where('direction', 'outbound')->orderBy('id')->get();
}

function auTemplate($test, string $status = 'APPROVED', array $components = []): WhatsappTemplate
{
    return WhatsappTemplate::withoutTenantScope()->create(['tenant_id' => $test->shop->id, 'whatsapp_account_id' => $test->account->id, 'provider_template_id' => 'T-'.uniqid(), 'name' => 'welcome_'.strtolower($status), 'language' => 'en', 'category' => 'UTILITY', 'status' => $status,
        'components' => $components ?: [['type' => 'BODY', 'text' => 'Hello {{1}}, thanks for contacting us!', 'example' => ['body_text' => [['Ravi']]]]]]);
}

it('lets managers build automations (disabled first) and blocks agents and other workspaces', function () {
    $payload = ['name' => 'Price reply', 'trigger' => 'keyword', 'conditions' => ['keywords' => ['price', 'rate'], 'match' => 'contains'], 'actions' => [['type' => 'send_text', 'text' => 'Hi {{contact.first_name}}, our price list is on the way.']]];

    $this->actingAs($this->agentA, 'web')->getJson('/api/v1/automations')->assertForbidden();
    $this->postJson('/api/v1/automations', $payload)->assertForbidden();

    freshBrowser();
    $id = $this->actingAs($this->owner, 'web')->postJson('/api/v1/automations', $payload)->assertCreated()
        ->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.cooldown_minutes', 60)
        ->json('data.id');
    $this->getJson('/api/v1/automations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.abilities.manage', true);
    $this->patchJson("/api/v1/automations/{$id}/status", ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
    expect(Automation::withoutTenantScope()->where('ulid', $id)->value('activated_at'))->not->toBeNull();

    // STOP opt-out के लिए reserved; template Meta-approved ही; action trigger के लायक
    $this->postJson('/api/v1/automations', [...$payload, 'conditions' => ['keywords' => ['STOP']]])->assertUnprocessable()->assertJsonValidationErrors('conditions.keywords');
    $pending = auTemplate($this, 'PENDING');
    $this->postJson('/api/v1/automations', [...$payload, 'actions' => [['type' => 'send_template', 'template_id' => $pending->ulid]]])->assertUnprocessable()->assertJsonValidationErrors('actions.0.template_id');
    $this->postJson('/api/v1/automations', [...$payload, 'trigger' => 'lead_created', 'conditions' => [], 'actions' => [['type' => 'send_text', 'text' => 'x']]])->assertUnprocessable()->assertJsonValidationErrors('actions.0.type');
    $this->postJson('/api/v1/automations', [...$payload, 'actions' => [['type' => 'assign_conversation', 'user_ids' => [$this->other->ulid]]]])->assertUnprocessable()->assertJsonValidationErrors('actions.0.user_ids');

    freshBrowser();
    $this->actingAs($this->other, 'web')->getJson("/api/v1/automations/{$id}")->assertNotFound();
    $this->getJson('/api/v1/automations')->assertOk()->assertJsonCount(0, 'data');
});

it('replies to keywords once per message, with a cooldown, and logs every run', function () {
    $rule = auRule($this, 'keyword', ['keywords' => ['price'], 'match' => 'contains'], [['type' => 'send_text', 'text' => 'Hi {{contact.first_name}}, prices start at ₹999.']], ['cooldown_minutes' => 60]);

    $m = auInbound($this, 'What is the PRICE?');
    $out = auOutbound($this);
    expect($out)->toHaveCount(1)
        ->and($out[0]->body)->toBe('Hi Ravi, prices start at ₹999.')
        ->and($out[0]->sent_by_user_id)->toBeNull()
        ->and($out[0]->payload['automation']['id'])->toBe($rule->ulid)
        ->and($this->conv->fresh()->first_response_at)->toBeNull();   // automation team का जवाब नहीं
    Queue::assertPushed(SendWhatsAppMessage::class, 1);

    // वही message दोबारा (webhook retry / दूसरा worker) → कुछ नहीं
    RunAutomations::dispatchSync($this->shop->id, 'message', $m->id);
    expect(auOutbound($this))->toHaveCount(1)
        ->and(AutomationRun::withoutTenantScope()->where('automation_id', $rule->id)->count())->toBe(1);

    // Cooldown में नया message → skip (log में कारण)
    auInbound($this, 'price again?');
    expect(auOutbound($this))->toHaveCount(1);
    $skipped = AutomationRun::withoutTenantScope()->where('automation_id', $rule->id)->latest('id')->first();
    expect($skipped->status)->toBe('skipped')->and($skipped->reason)->toContain('Cooldown');

    // शब्द के बीच में नहीं ("priceless" ≠ "price"); बंद automation नहीं चलती
    $this->travel(2)->hours();
    auInbound($this, 'priceless');
    $rule->update(['is_active' => false]);
    auInbound($this, 'price');
    expect(auOutbound($this))->toHaveCount(1);

    $this->actingAs($this->owner, 'web')->getJson('/api/v1/automations/logs')->assertOk()
        ->assertJsonPath('data.0.status', 'skipped')
        ->assertJsonPath('data.1.status', 'succeeded')
        ->assertJsonPath('data.1.contact.name', 'Ravi Kumar')
        ->assertJsonPath('data.1.results.0.status', 'done');
});

it('honours STOP and START and never messages opted-out customers', function () {
    auRule($this, 'keyword', ['keywords' => ['hello'], 'match' => 'contains'], [['type' => 'send_text', 'text' => 'Hi!']]);

    auInbound($this, 'STOP');
    expect($this->contact->fresh()->opt_in_status->value)->toBe('opted_out')
        ->and(AutomationRun::withoutTenantScope()->whereNull('automation_id')->value('trigger'))->toBe('opt_out');

    auInbound($this, 'hello');
    expect(auOutbound($this))->toHaveCount(0);

    auInbound($this, 'Start');
    expect($this->contact->fresh()->opt_in_status->value)->toBe('opted_in');
    auInbound($this, 'hello there');
    expect(auOutbound($this))->toHaveCount(1);
});

it('sends the welcome message only on the first message, and runs one rule per message by priority', function () {
    auRule($this, 'welcome', ['returning_after_days' => 0], [['type' => 'send_text', 'text' => 'Welcome to {{business.name}}!']], ['priority' => 10]);
    auRule($this, 'keyword', ['keywords' => ['hi'], 'match' => 'contains'], [['type' => 'send_text', 'text' => 'Keyword reply']], ['priority' => 20]);

    auInbound($this, 'hi');            // welcome जीतता है, keyword नहीं (stop_processing)
    auInbound($this, 'hi again');      // अब welcome नहीं → keyword
    expect(auOutbound($this)->pluck('body')->all())->toBe(['Welcome to Shop!', 'Keyword reply']);
});

it('replies outside business hours in the workspace timezone', function () {
    $hours = ['days' => ['mon' => ['from' => '09:00', 'to' => '18:00'], 'tue' => ['from' => '09:00', 'to' => '18:00']]];
    auRule($this, 'outside_hours', $hours, [['type' => 'send_text', 'text' => 'We are closed now, we will reply at 9 AM.']]);

    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00', 'Asia/Kolkata'));   // Monday, open
    auInbound($this, 'anyone there?');
    expect(auOutbound($this))->toHaveCount(0);

    Carbon::setTestNow(Carbon::parse('2026-12-07 20:30', 'Asia/Kolkata'));   // Monday night
    $this->conv->update(['window_expires_at' => now()->addDay()]);
    auInbound($this, 'hello?');
    expect(auOutbound($this))->toHaveCount(1);
    Carbon::setTestNow();
});

it('follows WhatsApp rules: no free text outside the window, templates only when approved and opted in', function () {
    $template = auTemplate($this);
    $rule = auRule($this, 'keyword', ['keywords' => ['offer']], [
        ['type' => 'send_text', 'text' => 'Free text'],
        ['type' => 'send_template', 'template_id' => $template->ulid, 'variables' => ['body' => ['{{contact.first_name}}']]],
    ]);
    $this->conv->update(['window_expires_at' => now()->subMinute()]);

    // Window बंद + opt-in नहीं → कुछ नहीं जाता
    auInbound($this, 'offer');
    $run = AutomationRun::withoutTenantScope()->where('automation_id', $rule->id)->latest('id')->first();
    expect(auOutbound($this))->toHaveCount(0)
        ->and($run->status)->toBe('skipped')
        ->and($run->results[0]['detail'])->toContain('24-hour')
        ->and($run->results[1]['detail'])->toContain('not opted in');

    // Opted in → approved template जाता है (free text अब भी नहीं)
    $this->contact->update(['opt_in_status' => 'opted_in']);
    auInbound($this, 'offer please');
    $out = auOutbound($this);
    expect($out)->toHaveCount(1)->and($out[0]->type->value)->toBe('template')
        ->and(AutomationRun::withoutTenantScope()->where('automation_id', $rule->id)->latest('id')->value('status'))->toBe('partial');

    // Meta ने template reject किया → नहीं भेजा जाता, enable भी नहीं होता
    $template->update(['status' => 'REJECTED']);
    $rule->update(['is_active' => false]);
    $this->actingAs($this->owner, 'web')->patchJson("/api/v1/automations/{$rule->ulid}/status", ['is_active' => true])->assertUnprocessable();
});

it('limits automated messages per chat per hour', function () {
    auRule($this, 'keyword', ['keywords' => ['ping']], [['type' => 'send_text', 'text' => 'pong']], ['cooldown_minutes' => 0]);
    foreach (range(1, AutomationActions::MAX_PER_HOUR + 2) as $i) {
        auInbound($this, "ping {$i}");
    }
    expect(auOutbound($this))->toHaveCount(AutomationActions::MAX_PER_HOUR)
        ->and(AutomationRun::withoutTenantScope()->latest('id')->value('reason'))->toContain('Safety limit');
});

it('assigns new leads round-robin and creates a reminder task', function () {
    auRule($this, 'lead_created', [], [
        ['type' => 'assign_lead', 'user_ids' => [$this->agentA->ulid, $this->agentB->ulid]],
        ['type' => 'create_task', 'title' => 'Call {{lead.name}}', 'assign_to' => 'lead_owner', 'due_in_minutes' => 30],
    ]);

    $leads = app(CurrentTenant::class)->runAs($this->shop, fn () => [
        app(LeadService::class)->create(['name' => 'Lead One', 'phone' => '+919800000001'], null),
        app(LeadService::class)->create(['name' => 'Lead Two', 'phone' => '+919800000002'], null),
    ]);

    $owners = collect($leads)->map(fn ($l) => Lead::withoutTenantScope()->find($l->id)->assigned_user_id)->all();
    expect($owners)->toEqualCanonicalizing([$this->agentA->id, $this->agentB->id]);   // बारी-बारी, दोनों को एक
    $task = Task::withoutTenantScope()->where('lead_id', $leads[0]->id)->first();
    expect($task->title)->toBe('Call Lead One')
        ->and($task->assigned_user_id)->toBe($owners[0])
        ->and($task->reminder_at)->not->toBeNull();
});

it('creates follow-up reminders for unanswered chats once, and ignores chats from before enabling', function () {
    $rule = auRule($this, 'unanswered', ['after_minutes' => 30], [['type' => 'create_task', 'title' => 'Reply to {{contact.name}}', 'assign_to' => 'chat_assignee', 'due_in_minutes' => 0]], ['activated_at' => now()->subHours(3)]);

    $this->travel(-45)->minutes();
    auInbound($this, 'Is anyone there?');
    $this->conv->update(['last_message_at' => now()]);
    $this->travelBack();

    $this->artisan('automations:follow-ups')->assertSuccessful();
    $this->artisan('automations:follow-ups')->assertSuccessful();
    expect(Task::withoutTenantScope()->where('title', 'Reply to Ravi Kumar')->count())->toBe(1);

    // Team ने जवाब दे दिया → follow-up नहीं (नया rule, नई chat)
    $rule->update(['activated_at' => now()]);   // अभी enable हुआ → पुराने messages पर नहीं
    Task::withoutTenantScope()->delete();
    AutomationRun::withoutTenantScope()->delete();
    $this->artisan('automations:follow-ups')->assertSuccessful();
    expect(Task::withoutTenantScope()->count())->toBe(0);
});

it('runs end to end from a signed Meta webhook, once even if Meta delivers it twice', function () {
    config(['services.meta.app_secret' => 'au-secret']);
    auRule($this, 'keyword', ['keywords' => ['price']], [['type' => 'send_text', 'text' => 'Our prices: …']]);

    $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '8001', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '15550108001', 'phone_number_id' => 'PN-AU'],
        'contacts' => [['profile' => ['name' => 'Ravi'], 'wa_id' => '919876511111']],
        'messages' => [['from' => '919876511111', 'id' => 'wamid.HOOK1', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'price?']]],
    ]]]]]]);
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'au-secret')];

    $this->call('POST', '/api/v1/webhooks/meta/whatsapp', [], [], [], $headers, $raw)->assertOk();
    $this->call('POST', '/api/v1/webhooks/meta/whatsapp', [], [], [], $headers, $raw)->assertOk();

    $replies = Message::withoutTenantScope()->where('tenant_id', $this->shop->id)->where('direction', 'outbound')->get();
    expect($replies)->toHaveCount(1)->and($replies[0]->body)->toBe('Our prices: …');
});
