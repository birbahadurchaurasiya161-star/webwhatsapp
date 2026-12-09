<?php

use App\Enums\ConversationStatus;
use App\Enums\MessageStatus;
use App\Enums\WebhookEventStatus;
use App\Enums\WhatsappAccountStatus;
use App\Enums\WhatsappNumberStatus;
use App\Events\InboxUpdated;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageStatusEvent;
use App\Models\Role;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Services\WhatsApp\ProviderRegistry;
use App\Services\WhatsApp\WhatsAppWebhookProcessor;
use App\Support\Tenancy\CurrentTenant;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

const WAH_SECRET = 'whatsapp-app-secret';

/** Meta जैसा signed POST */
function waHook($test, array $body, ?string $secret = WAH_SECRET): TestResponse
{
    $raw = json_encode($body);
    $headers = ['CONTENT_TYPE' => 'application/json'];
    if ($secret !== null) {
        $headers['HTTP_X_HUB_SIGNATURE_256'] = 'sha256='.hash_hmac('sha256', $raw, $secret);
    }

    return $test->call('POST', '/api/v1/webhooks/meta/whatsapp', [], [], [], $headers, $raw);
}

function waChange(string $field, array $value, string $waba = '102030'): array
{
    return ['object' => 'whatsapp_business_account', 'entry' => [['id' => $waba, 'changes' => [['field' => $field, 'value' => $value]]]]];
}

function waInbound(string $id, string $text = 'Hi, price for 2BHK?', string $from = '919876543210', int $ts = 1765000000, string $phoneId = 'PN-SHOP', array $extra = []): array
{
    return waChange('messages', [
        'messaging_product' => 'whatsapp',
        'metadata' => ['display_phone_number' => '15550161234', 'phone_number_id' => $phoneId],
        'contacts' => [['profile' => ['name' => 'Ravi Kumar'], 'wa_id' => $from]],
        'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) $ts, 'type' => 'text', 'text' => ['body' => $text], ...$extra]],
    ]);
}

function waStatus(string $wamid, string $status, int $ts = 1765000100, array $extra = []): array
{
    return waChange('messages', [
        'messaging_product' => 'whatsapp',
        'metadata' => ['display_phone_number' => '15550161234', 'phone_number_id' => 'PN-SHOP'],
        'statuses' => [['id' => $wamid, 'status' => $status, 'timestamp' => (string) $ts, 'recipient_id' => '919876543210', ...$extra]],
    ]);
}

beforeEach(function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config(['services.meta.app_id' => '111', 'services.meta.app_secret' => WAH_SECRET, 'services.meta.webhook_verify_token' => 'verify-me']);

    [$this->owner, $this->shop] = createTenantMember('owner@wah.test', 'Shop');
    [$this->other, $this->otherShop] = createTenantMember('owner@wah-other.test', 'Other');

    $this->account = WhatsappAccount::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'waba_id' => '102030', 'name' => 'Shop WABA', 'access_token' => 'tok-shop-0000000000000000', 'status' => 'active', 'provider' => 'meta_cloud']);
    $this->number = WhatsappNumber::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'whatsapp_account_id' => $this->account->id, 'phone_number_id' => 'PN-SHOP', 'display_phone_number' => '+1 555-016-1234', 'status' => 'connected', 'quality_rating' => 'green', 'is_default' => true]);

    $otherAccount = WhatsappAccount::withoutTenantScope()->create(['tenant_id' => $this->otherShop->id, 'waba_id' => '909090', 'name' => 'Other WABA', 'access_token' => 'tok-other-000000000000000', 'status' => 'active', 'provider' => 'meta_cloud']);
    $this->otherNumber = WhatsappNumber::withoutTenantScope()->create(['tenant_id' => $this->otherShop->id, 'whatsapp_account_id' => $otherAccount->id, 'phone_number_id' => 'PN-OTHER', 'display_phone_number' => '+91 90000 00000', 'status' => 'connected', 'quality_rating' => 'green']);
});

it('answers the Meta verification challenge only with the right verify token', function () {
    $this->get('/api/v1/webhooks/meta/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=1158201444')
        ->assertOk()->assertContent('1158201444');
    $this->get('/api/v1/webhooks/meta/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1')->assertForbidden();

    config(['services.meta.webhook_verify_token' => '']);
    $this->get('/api/v1/webhooks/meta/whatsapp?hub.mode=subscribe&hub.verify_token=&hub.challenge=1')->assertForbidden();
});

it('rejects unsigned or wrongly signed webhooks and stores nothing', function () {
    waHook($this, waInbound('wamid.A'), null)->assertForbidden();
    waHook($this, waInbound('wamid.A'), 'not-the-secret')->assertForbidden();

    config(['services.meta.app_secret' => '']);
    waHook($this, waInbound('wamid.A'), '')->assertForbidden();

    expect(WebhookEvent::query()->count())->toBe(0)->and(Message::withoutTenantScope()->count())->toBe(0);
});

it('acknowledges fast and hands the work to a queue job', function () {
    Queue::fake();

    waHook($this, waInbound('wamid.Q'))->assertOk()->assertContent('EVENT_RECEIVED');

    $event = WebhookEvent::query()->sole();
    expect($event->event_type)->toBe('whatsapp.messages')->and($event->status)->toBe(WebhookEventStatus::Received)
        ->and($event->signature_valid)->toBeTrue()->and($event->tenant_id)->toBeNull();
    Queue::assertPushed(ProcessWhatsAppWebhook::class, fn ($job) => $job->webhookEventId === $event->id);
});

it('saves an incoming message with contact and conversation in the right workspace', function () {
    Event::fake([InboxUpdated::class]);
    waHook($this, waInbound('wamid.HBg1'))->assertOk();

    $message = Message::withoutTenantScope()->sole();
    $contact = Contact::withoutTenantScope()->sole();
    $conversation = Conversation::withoutTenantScope()->sole();

    expect($message)->tenant_id->toBe($this->shop->id)
        ->whatsapp_number_id->toBe($this->number->id)
        ->body->toBe('Hi, price for 2BHK?')
        ->status->toBe(MessageStatus::Received)
        ->and($message->direction->value)->toBe('inbound')
        ->and($contact)->name->toBe('Ravi Kumar')->phone->toBe('+919876543210')->wa_id->toBe('919876543210')->source->toBe('whatsapp')
        ->and($conversation)->status->toBe(ConversationStatus::Open)->unread_count->toBe(1)
        ->last_message_preview->toBe('Hi, price for 2BHK?')
        ->and($conversation->window_expires_at->timestamp)->toBe(1765000000 + 86400);

    $event = WebhookEvent::query()->sole();
    expect($event->status)->toBe(WebhookEventStatus::Processed)->and($event->tenant_id)->toBe($this->shop->id)
        ->and(json_encode($event->payload))->not->toContain('2BHK')            // raw text payload से हटा
        ->and($event->payload['result'])->toBe(['message' => 1]);

    // Real-time: inbox screens को सिर्फ़ ids (message text नहीं)
    Event::assertDispatched(InboxUpdated::class, fn (InboxUpdated $e) => $e->type === 'message.received'
        && $e->conversationId === $conversation->ulid && $e->messageId === $message->id
        && ! str_contains((string) json_encode($e->broadcastWith()), '2BHK'));
});

it('handles duplicate deliveries idempotently', function () {
    waHook($this, waInbound('wamid.DUP'))->assertOk();
    waHook($this, waInbound('wamid.DUP'))->assertOk();                           // Meta retry: same payload
    expect(WebhookEvent::query()->count())->toBe(1);

    // Same message id, different envelope (e.g. batched differently) → दूसरा event, पर message एक ही
    waHook($this, waInbound('wamid.DUP', 'Hi, price for 2BHK?', extra: ['context' => ['id' => 'x']]))->assertOk();

    expect(WebhookEvent::query()->count())->toBe(2)
        ->and(WebhookEvent::query()->latest('id')->first()->payload['result'])->toBe(['duplicate' => 1])
        ->and(Message::withoutTenantScope()->count())->toBe(1)
        ->and(Conversation::withoutTenantScope()->sole()->unread_count)->toBe(1);

    // Job दोबारा चले (queue retry) तो भी कुछ नहीं बदलता
    (new ProcessWhatsAppWebhook(WebhookEvent::query()->first()->id))->handle(app(ProviderRegistry::class), app(WhatsAppWebhookProcessor::class), app(CurrentTenant::class));
    expect(Message::withoutTenantScope()->count())->toBe(1);
});

it('maps tenants only through the connected WABA and its own numbers', function () {
    // Unknown WABA → ignored
    waHook($this, waInbound('wamid.U1', phoneId: 'PN-X') + [])->assertOk();
    waHook($this, waChange('messages', waInbound('wamid.U2')['entry'][0]['changes'][0]['value'], '555555'))->assertOk();
    // Shop's WABA but the other workspace's phone number id → ignored, never written to the other tenant
    waHook($this, waInbound('wamid.U3', phoneId: 'PN-OTHER'))->assertOk();

    expect(Message::withoutTenantScope()->count())->toBe(0)
        ->and(WebhookEvent::query()->pluck('status')->map->value->unique()->values()->all())->toBe(['ignored'])
        ->and(WebhookEvent::query()->whereNotNull('error')->count())->toBe(3);

    // Same customer messages both workspaces → separate contacts / conversations
    waHook($this, waInbound('wamid.S1'))->assertOk();
    waHook($this, waChange('messages', waInbound('wamid.O1', phoneId: 'PN-OTHER')['entry'][0]['changes'][0]['value'], '909090'))->assertOk();
    expect(Contact::withoutTenantScope()->where('phone', '+919876543210')->pluck('tenant_id')->sort()->values()->all())->toBe([$this->shop->id, $this->otherShop->id])
        ->and(Message::withoutTenantScope()->where('wa_message_id', 'wamid.O1')->value('tenant_id'))->toBe($this->otherShop->id);

    // Disconnected account → no longer receives
    $this->account->delete();
    waHook($this, waInbound('wamid.S2'))->assertOk();
    expect(Message::withoutTenantScope()->where('wa_message_id', 'wamid.S2')->exists())->toBeFalse();
});

it('reuses the existing contact and reopens a resolved conversation', function () {
    $contact = Contact::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'name' => 'Ravi (CRM name)', 'phone' => '+919876543210']);
    $conversation = Conversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'contact_id' => $contact->id, 'whatsapp_number_id' => $this->number->id, 'status' => 'resolved', 'resolved_at' => now()]);

    waHook($this, waInbound('wamid.R1'))->assertOk();

    expect(Contact::withoutTenantScope()->count())->toBe(1)
        ->and($contact->fresh())->name->toBe('Ravi (CRM name)')->wa_id->toBe('919876543210')
        ->and($conversation->fresh())->status->toBe(ConversationStatus::Open)->resolved_at->toBeNull();
});

it('stores media references, replies and unsupported types', function () {
    waHook($this, waInbound('wamid.T1'))->assertOk();
    waHook($this, waChange('messages', [
        'metadata' => ['phone_number_id' => 'PN-SHOP'],
        'contacts' => [['profile' => ['name' => 'Ravi'], 'wa_id' => '919876543210']],
        'messages' => [
            ['from' => '919876543210', 'id' => 'wamid.IMG', 'timestamp' => '1765000200', 'type' => 'image', 'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'caption' => 'Floor plan'], 'context' => ['id' => 'wamid.T1']],
            ['from' => '919876543210', 'id' => 'wamid.UNS', 'timestamp' => '1765000300', 'type' => 'unsupported'],
        ],
    ]))->assertOk();

    $img = Message::withoutTenantScope()->where('wa_message_id', 'wamid.IMG')->sole();
    expect($img)->type->value->toBe('image')->media_id->toBe('MEDIA1')->media_mime_type->toBe('image/jpeg')->body->toBe('Floor plan')
        ->and($img->reply_to_message_id)->toBe(Message::withoutTenantScope()->where('wa_message_id', 'wamid.T1')->value('id'))
        ->and(Message::withoutTenantScope()->where('wa_message_id', 'wamid.UNS')->sole()->type->value)->toBe('system')
        ->and(Conversation::withoutTenantScope()->sole()->unread_count)->toBe(3);
});

it('updates sent, delivered, read and failed statuses without going backwards', function () {
    $conversation = Conversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'contact_id' => Contact::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'phone' => '+919876543210'])->id, 'whatsapp_number_id' => $this->number->id]);
    $out = fn (string $wamid) => Message::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id, 'whatsapp_number_id' => $this->number->id, 'direction' => 'outbound', 'type' => 'text', 'body' => 'Hello', 'wa_message_id' => $wamid, 'status' => 'queued']);

    Event::fake([InboxUpdated::class]);
    $m = $out('wamid.OUT1');
    waHook($this, waStatus('wamid.OUT1', 'sent', 1765000100, ['pricing' => ['billable' => true, 'category' => 'utility', 'pricing_model' => 'PMP']]));
    waHook($this, waStatus('wamid.OUT1', 'read', 1765000300));          // read पहले
    waHook($this, waStatus('wamid.OUT1', 'delivered', 1765000200));     // delivered देर से
    waHook($this, waStatus('wamid.OUT1', 'read', 1765000300));          // duplicate

    $m->refresh();
    expect($m->status)->toBe(MessageStatus::Read)
        ->and($m->sent_at->timestamp)->toBe(1765000100)->and($m->delivered_at->timestamp)->toBe(1765000200)->and($m->read_at->timestamp)->toBe(1765000300)
        ->and($m->pricing_category->value)->toBe('utility')->and($m->billable)->toBeTrue()
        ->and(MessageStatusEvent::withoutTenantScope()->where('wa_message_id', 'wamid.OUT1')->count())->toBe(3);
    Event::assertDispatchedTimes(InboxUpdated::class, 3);   // duplicate पर नहीं

    $f = $out('wamid.OUT2');
    waHook($this, waStatus('wamid.OUT2', 'failed', 1765000150, ['errors' => [['code' => 131026, 'title' => 'Message undeliverable', 'error_data' => ['details' => 'Receiver is incapable of receiving this message']]]]));
    expect($f->fresh())->status->toBe(MessageStatus::Failed)->error_code->toBe('131026')
        ->error_message->toBe('Message undeliverable: Receiver is incapable of receiving this message');

    // Status for a message we don't have yet → recorded in history, linked later
    waHook($this, waStatus('wamid.UNKNOWN', 'delivered'));
    expect(MessageStatusEvent::withoutTenantScope()->where('wa_message_id', 'wamid.UNKNOWN')->sole())
        ->tenant_id->toBe($this->shop->id)->message_id->toBeNull();
});

it('applies template, number and account updates reported by Meta', function () {
    $tpl = WhatsappTemplate::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'whatsapp_account_id' => $this->account->id, 'provider_template_id' => 'TPL1', 'name' => 'offer', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'PENDING']);

    waHook($this, waChange('message_template_status_update', ['event' => 'REJECTED', 'message_template_id' => 'TPL1', 'message_template_name' => 'offer', 'message_template_language' => 'en', 'reason' => 'INVALID_FORMAT']));
    waHook($this, waChange('phone_number_quality_update', ['display_phone_number' => '15550161234', 'event' => 'FLAGGED', 'current_limit' => 'TIER_250']));
    waHook($this, waChange('phone_number_name_update', ['display_phone_number' => '15550161234', 'decision' => 'APPROVED', 'requested_verified_name' => 'Shop Interiors']));
    waHook($this, waChange('account_update', ['event' => 'ACCOUNT_VIOLATION']));

    expect($tpl->fresh())->status->toBe('REJECTED')->rejected_reason->toBe('INVALID_FORMAT')
        ->and($this->number->fresh())->status->toBe(WhatsappNumberStatus::Flagged)->messaging_limit_tier->toBe('TIER_250')
        ->name_status->toBe('APPROVED')->verified_name->toBe('Shop Interiors')
        ->and($this->account->fresh()->status)->toBe(WhatsappAccountStatus::Restricted);
});

it('logs failures and lets managers retry them', function () {
    $this->mock(WhatsAppWebhookProcessor::class)->shouldReceive('process')->once()->andThrow(new RuntimeException('Database went away'));

    waHook($this, waInbound('wamid.F1'))->assertOk();                           // Meta को फिर भी 200

    $event = WebhookEvent::query()->sole();
    expect($event->status)->toBe(WebhookEventStatus::Failed)->and($event->error)->toBe('Database went away')
        ->and($event->tenant_id)->toBe($this->shop->id)->and($event->payload['value']['messages'][0]['id'])->toBe('wamid.F1');

    // Managers see it in their workspace only
    $this->actingAs($this->owner, 'web')->getJson('/api/v1/whatsapp-webhook-events?status=failed')->assertOk()
        ->assertJsonPath('data.0.error', 'Database went away')->assertJsonPath('meta.last_24h.failed', 1);
    freshBrowser();
    $this->actingAs($this->other, 'web')->getJson('/api/v1/whatsapp-webhook-events')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("/api/v1/whatsapp-webhook-events/{$event->id}/retry")->assertNotFound();
    [$agent] = createTenantMember('agent@wah.test', 'Shop', Role::AGENT, $this->shop);
    freshBrowser();
    $this->actingAs($agent, 'web')->getJson('/api/v1/whatsapp-webhook-events')->assertForbidden();

    // Retry (processor works now)
    $this->app->forgetInstance(WhatsAppWebhookProcessor::class);
    $this->app->offsetUnset(WhatsAppWebhookProcessor::class);
    freshBrowser();
    $this->actingAs($this->owner, 'web')->postJson("/api/v1/whatsapp-webhook-events/{$event->id}/retry")->assertOk()->assertJsonPath('status', 'processed');
    expect(Message::withoutTenantScope()->where('wa_message_id', 'wamid.F1')->exists())->toBeTrue();
});

it('re-queues failed and stuck events and prunes old processed ones', function () {
    $mk = fn (array $a) => WebhookEvent::query()->create(['source' => 'meta', 'event_type' => 'whatsapp.messages', 'external_id' => 'wa:'.uniqid('', true), 'payload' => ['waba_id' => '102030', 'field' => 'messages', 'value' => waInbound($a['wamid'])['entry'][0]['changes'][0]['value']], 'signature_valid' => true, ...array_diff_key($a, ['wamid' => 1])]);

    $failed = $mk(['wamid' => 'wamid.RF', 'status' => 'failed', 'attempts' => 5, 'received_at' => now()->subHour()]);
    $stuck = $mk(['wamid' => 'wamid.RS', 'status' => 'received', 'attempts' => 0, 'received_at' => now()->subHour()]);
    $fresh = $mk(['wamid' => 'wamid.RN', 'status' => 'received', 'attempts' => 0, 'received_at' => now()]);
    $gaveUp = $mk(['wamid' => 'wamid.RG', 'status' => 'failed', 'attempts' => 15, 'received_at' => now()->subHour()]);
    $old = $mk(['wamid' => 'wamid.RO', 'status' => 'processed', 'attempts' => 1, 'received_at' => now()->subDays(31)]);

    $this->artisan('whatsapp:retry-webhooks')->assertSuccessful();

    expect($failed->fresh()->status)->toBe(WebhookEventStatus::Processed)
        ->and($stuck->fresh()->status)->toBe(WebhookEventStatus::Processed)
        ->and($fresh->fresh()->status)->toBe(WebhookEventStatus::Received)         // अभी queue में है
        ->and($gaveUp->fresh()->status)->toBe(WebhookEventStatus::Failed)
        ->and($old->fresh())->toBeNull()
        ->and(Message::withoutTenantScope()->pluck('wa_message_id')->sort()->values()->all())->toBe(['wamid.RF', 'wamid.RS']);
});
