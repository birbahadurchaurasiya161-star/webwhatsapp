<?php

use App\Enums\MessageStatus;
use App\Enums\WhatsappAccountStatus;
use App\Jobs\DownloadWhatsAppMedia;
use App\Models\Agent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageStatusEvent;
use App\Models\Role;
use App\Models\WhatsappAccount;
use App\Models\WhatsappApiLog;
use App\Models\WhatsappNumber;
use App\Notifications\WhatsAppReconnectRequired;
use App\Services\WhatsApp\WhatsAppMessagingService;
use App\Services\WhatsApp\WhatsAppProviderException;
use App\Support\Tenancy\CurrentTenant;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

const WAM_GRAPH = 'https://graph.facebook.com/v23.0';

/** Cloud API fake: messages / media upload / media download। $send = null → success, या [status, error] */
function fakeWaMessaging(?array $send = null, ?string $mediaBytes = null): void
{
    Http::swap(new HttpFactory(app('events')));
    Http::fake(function (HttpRequest $r) use ($send, $mediaBytes) {
        $url = strtok($r->url(), '?');

        return match (true) {
            $url === WAM_GRAPH.'/PN-SHOP/messages' && $send !== null => Http::response(['error' => [...$send[1], 'fbtrace_id' => 'TR1']], $send[0]),
            $url === WAM_GRAPH.'/PN-SHOP/messages' => Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['input' => '919876543210', 'wa_id' => '919876543210']], 'messages' => [['id' => 'wamid.OUT'.substr(md5((string) microtime(true)), 0, 8)]]]),
            $url === WAM_GRAPH.'/PN-SHOP/media' => Http::response(['id' => 'UPLOADED-MEDIA-1']),
            $url === WAM_GRAPH.'/MEDIA-IN-1' => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1', 'mime_type' => 'image/jpeg', 'sha256' => hash('sha256', (string) $mediaBytes), 'file_size' => strlen((string) $mediaBytes)]),
            str_starts_with($url, 'https://lookaside.fbsbx.com/') => Http::response((string) $mediaBytes, 200, ['Content-Type' => 'image/jpeg']),
            default => Http::response(['error' => ['code' => 100, 'message' => "Unfaked {$url}"]], 400),
        };
    });
}

/** सबसे छोटी असली JPEG / PNG bytes (finfo सही MIME पहचाने) */
function tinyJpeg(): string
{
    return base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config(['services.meta.app_id' => '111', 'services.meta.app_secret' => 'app-secret', 'services.meta.graph_version' => 'v23.0', 'services.meta.graph_url' => 'https://graph.facebook.com', 'services.meta.webhook_verify_token' => 'v']);
    Storage::fake('local');

    [$this->owner, $this->shop] = createTenantMember('owner@wam.test', 'Shop');
    [$this->other, $this->otherShop] = createTenantMember('owner@wam-other.test', 'Other');

    $this->account = WhatsappAccount::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'waba_id' => '102030', 'name' => 'Shop WABA', 'access_token' => 'EAAG-token-0000000000000000', 'status' => 'active', 'provider' => 'meta_cloud', 'connected_by' => $this->owner->id]);
    $this->number = WhatsappNumber::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'whatsapp_account_id' => $this->account->id, 'phone_number_id' => 'PN-SHOP', 'display_phone_number' => '+1 555-016-1234', 'status' => 'connected', 'quality_rating' => 'green', 'is_default' => true]);
    $this->contact = Contact::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'name' => 'Ravi Kumar', 'phone' => '+919876543210', 'wa_id' => '919876543210']);
    $this->conv = Conversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'contact_id' => $this->contact->id, 'whatsapp_number_id' => $this->number->id, 'status' => 'open', 'last_inbound_at' => now()->subHour(), 'window_expires_at' => now()->addHours(23)]);
});

function waSend($test, array $body): TestResponse
{
    return $test->post("/api/v1/whatsapp/conversations/{$test->conv->ulid}/messages", $body, ['Accept' => 'application/json']);
}

it('sends a text message through the Cloud API and shows Meta statuses only', function () {
    fakeWaMessaging();

    $res = waSend($this->actingAs($this->owner, 'web'), ['text' => 'Hello Ravi, the 2BHK is available.'])->assertAccepted();

    $message = Message::withoutTenantScope()->sole();
    Http::assertSent(fn (HttpRequest $r) => str_ends_with(strtok($r->url(), '?'), '/PN-SHOP/messages')
        && $r['to'] === '919876543210' && $r['type'] === 'text' && $r['text']['body'] === 'Hello Ravi, the 2BHK is available.');

    // API ने ली → "accepted" (sent नहीं) — sent / delivered / read सिर्फ़ webhook से
    expect($message->status)->toBe(MessageStatus::Accepted)->and($message->wa_message_id)->toStartWith('wamid.OUT')
        ->and($message->sent_at)->toBeNull()->and($message->sent_by_user_id)->toBe($this->owner->id)
        ->and($res->json('data.direction'))->toBe('out');

    expect(WhatsappApiLog::withoutTenantScope()->where('operation', 'send_message')->sole())
        ->success->toBeTrue()->endpoint->not->toContain('2BHK');

    $thread = $this->getJson("/api/v1/whatsapp/conversations/{$this->conv->ulid}")->assertOk();
    expect($thread->json('data.messages.0'))->toMatchArray(['status' => 'accepted', 'body' => 'Hello Ravi, the 2BHK is available.', 'sent_by' => $this->owner->name])
        ->and($thread->json('data.window_open'))->toBeTrue()->and($thread->json('data.blocked_reason'))->toBeNull();
});

it('applies a status webhook that arrived before the send finished', function () {
    // Meta का "sent" webhook wamid save होने से पहले — history में बिना message के
    MessageStatusEvent::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'wa_message_id' => 'wamid.RACE', 'status' => 'sent', 'occurred_at' => now()->subSecond(), 'received_at' => now()]);
    Http::swap(new HttpFactory(app('events')));
    Http::fake([WAM_GRAPH.'/PN-SHOP/messages*' => Http::response(['messages' => [['id' => 'wamid.RACE']]])]);

    waSend($this->actingAs($this->owner, 'web'), ['text' => 'Hi'])->assertAccepted();

    $m = Message::withoutTenantScope()->sole();
    expect($m->status)->toBe(MessageStatus::Sent)->and($m->sent_at)->not->toBeNull()
        ->and(MessageStatusEvent::withoutTenantScope()->sole()->message_id)->toBe($m->id);
});

it('uploads and sends images and documents with type and size validation', function () {
    fakeWaMessaging();
    $this->actingAs($this->owner, 'web');

    waSend($this, ['file' => UploadedFile::fake()->createWithContent('plan.jpg', tinyJpeg()), 'caption' => 'Floor plan'])->assertAccepted()
        ->assertJsonPath('data.type', 'image')->assertJsonPath('data.media.state', 'ready');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with(strtok($r->url(), '?'), '/PN-SHOP/media'));
    Http::assertSent(fn (HttpRequest $r) => str_ends_with(strtok($r->url(), '?'), '/PN-SHOP/messages') && ($r['image'] ?? null) === ['id' => 'UPLOADED-MEDIA-1', 'caption' => 'Floor plan']);

    waSend($this, ['file' => UploadedFile::fake()->createWithContent('Price list (May).pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF")])->assertAccepted()
        ->assertJsonPath('data.type', 'document')->assertJsonPath('data.media.filename', 'Price list (May).pdf');
    Http::assertSent(fn (HttpRequest $r) => ($r['document']['filename'] ?? null) === 'Price list (May).pdf');

    // Type: extension .jpg पर असल में HTML → reject (bytes से जाँच)
    waSend($this, ['file' => UploadedFile::fake()->createWithContent('photo.jpg', '<html><script>alert(1)</script></html>')])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    // Size: 5 MB से बड़ी image
    waSend($this, ['file' => UploadedFile::fake()->createWithContent('big.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==').str_repeat("\0", 5 * 1024 * 1024 + 10))])
        ->assertUnprocessable()->assertJsonFragment(['file' => ['WhatsApp allows image files up to 5 MB. This file is 5 MB.']]);
    waSend($this, ['file' => UploadedFile::fake()->createWithContent('run.exe', "MZ\x90\x00".str_repeat("\0", 100))])->assertUnprocessable();

    expect(Message::withoutTenantScope()->count())->toBe(2);
    $img = Message::withoutTenantScope()->where('type', 'image')->sole();
    Storage::disk('local')->assertExists($img->media_path);
    expect($img->media_path)->toStartWith("whatsapp/{$this->shop->id}/outbound/");

    // Private file: सिर्फ़ उसी workspace को
    $this->get("/api/v1/whatsapp/messages/{$img->id}/media")->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
    freshBrowser();
    $this->actingAs($this->other, 'web')->getJson("/api/v1/whatsapp/messages/{$img->id}/media")->assertNotFound();
});

it('enforces the 24-hour window, opt-out and account state before calling WhatsApp', function () {
    fakeWaMessaging();
    $this->actingAs($this->owner, 'web');

    $this->conv->forceFill(['window_expires_at' => now()->subMinute()])->save();
    waSend($this, ['text' => 'Hi'])->assertUnprocessable()->assertJsonFragment(['message' => ['The 24-hour customer service window is closed. WhatsApp only allows an approved template message until the customer writes again.']]);
    $this->getJson("/api/v1/whatsapp/conversations/{$this->conv->ulid}")->assertJsonPath('data.window_open', false);

    $this->conv->forceFill(['window_expires_at' => now()->addHour()])->save();
    $this->contact->forceFill(['opt_in_status' => 'opted_out'])->save();
    waSend($this, ['text' => 'Hi'])->assertUnprocessable()->assertJsonFragment(['message' => ['This contact opted out of WhatsApp messages.']]);

    $this->contact->forceFill(['opt_in_status' => 'unknown'])->save();
    $this->account->forceFill(['status' => WhatsappAccountStatus::Error])->save();
    waSend($this, ['text' => 'Hi'])->assertUnprocessable()->assertJsonValidationErrors('message');

    $this->account->forceFill(['status' => WhatsappAccountStatus::Active])->save();
    config(['services.meta.app_secret' => '']);
    waSend($this, ['text' => 'Hi'])->assertUnprocessable()->assertJsonFragment(['message' => ['WhatsApp is not configured on this platform yet (Meta app ID / secret missing). Please contact support.']]);

    config(['services.meta.app_secret' => 'app-secret']);
    $this->number->delete();
    waSend($this, ['text' => 'Hi'])->assertUnprocessable()->assertJsonFragment(['message' => ['This WhatsApp number is no longer connected. Reconnect it in Integrations to reply.']]);

    expect(Message::withoutTenantScope()->count())->toBe(0);
    Http::assertNothingSent();
});

it('turns Cloud API errors into clear failed messages', function () {
    Notification::fake();
    $this->actingAs($this->owner, 'web');

    // Policy (window बंद, Meta की तरफ़ से) → तुरंत failed + Meta का कारण
    fakeWaMessaging([400, ['code' => 131047, 'message' => 'Re-engagement message']]);
    waSend($this, ['text' => 'Hi'])->assertAccepted();
    expect(Message::withoutTenantScope()->latest('id')->first())
        ->status->toBe(MessageStatus::Failed)->error_code->toBe('131047')
        ->error_message->toBe('More than 24 hours have passed since the customer last replied. Send an approved template instead.');

    // Token रद्द → failed + account "needs reconnect" + email
    fakeWaMessaging([401, ['code' => 190, 'message' => 'Error validating access token']]);
    waSend($this, ['text' => 'Hi again'])->assertAccepted();
    expect(Message::withoutTenantScope()->latest('id')->first()->status)->toBe(MessageStatus::Failed)
        ->and($this->account->fresh()->status)->toBe(WhatsappAccountStatus::Error);
    Notification::assertSentTo($this->owner, WhatsAppReconnectRequired::class);

    expect(WhatsappApiLog::withoutTenantScope()->where('success', false)->pluck('error_code')->all())->toBe(['131047', '190']);
});

it('retries temporary Cloud API errors instead of failing', function () {
    fakeWaMessaging([500, ['code' => 131000, 'message' => 'Something went wrong']]);
    $this->actingAs($this->owner, 'web');

    // sync queue: पहली कोशिश retryable error फेंकती है → job release (यहाँ exception) — message अभी failed नहीं
    $message = app(WhatsAppMessagingService::class);
    app(CurrentTenant::class)->runAs($this->shop, function () use ($message) {
        $m = Message::create(['tenant_id' => $this->shop->id, 'conversation_id' => $this->conv->id, 'contact_id' => $this->contact->id, 'whatsapp_number_id' => $this->number->id, 'direction' => 'outbound', 'type' => 'text', 'body' => 'Hi', 'status' => 'queued']);
        expect(fn () => $message->deliver($m))->toThrow(WhatsAppProviderException::class);
        expect($m->fresh()->status)->toBe(MessageStatus::Queued);

        fakeWaMessaging();
        $message->deliver($m->fresh());
        expect($m->fresh()->status)->toBe(MessageStatus::Accepted);
    });
});

it('downloads incoming media into private storage', function () {
    $bytes = tinyJpeg();
    fakeWaMessaging(mediaBytes: $bytes);

    $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '102030', 'changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => 'PN-SHOP'],
        'contacts' => [['profile' => ['name' => 'Ravi'], 'wa_id' => '919876543210']],
        'messages' => [['from' => '919876543210', 'id' => 'wamid.IN-IMG', 'timestamp' => (string) now()->timestamp, 'type' => 'image', 'image' => ['id' => 'MEDIA-IN-1', 'mime_type' => 'image/jpeg', 'caption' => 'Is this the one?']]],
    ]]]]]]);
    $this->call('POST', '/api/v1/webhooks/meta/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'app-secret')], $raw)->assertOk();

    $m = Message::withoutTenantScope()->where('wa_message_id', 'wamid.IN-IMG')->sole();
    expect($m->media_path)->toStartWith("whatsapp/{$this->shop->id}/inbound/")->toEndWith('.jpg')
        ->and($m->media_size)->toBe(strlen($bytes))->and($m->media_mime_type)->toBe('image/jpeg');
    expect(Storage::disk('local')->get($m->media_path))->toBe($bytes);
    Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://lookaside.fbsbx.com/') && $r->hasHeader('Authorization', 'Bearer EAAG-token-0000000000000000'));

    $this->actingAs($this->owner, 'web')->getJson("/api/v1/whatsapp/conversations/{$this->conv->ulid}")->assertOk()
        ->assertJsonPath('data.messages.0.media.state', 'ready')->assertJsonPath('data.messages.0.body', 'Is this the one?');
});

it('marks incoming media unavailable when Meta no longer has it', function () {
    Http::swap(new HttpFactory(app('events')));
    Http::fake([WAM_GRAPH.'/MEDIA-GONE*' => Http::response(['error' => ['code' => 100, 'message' => 'Unsupported get request']], 400)]);
    $m = Message::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'conversation_id' => $this->conv->id, 'contact_id' => $this->contact->id, 'whatsapp_number_id' => $this->number->id, 'direction' => 'inbound', 'type' => 'document', 'media_id' => 'MEDIA-GONE', 'status' => 'received']);

    DownloadWhatsAppMedia::dispatchSync($this->shop->id, $m->id);

    expect($m->fresh()->media_path)->toBeNull()->and($m->fresh()->payload['media_error'])->not->toBeEmpty();
    $this->actingAs($this->owner, 'web')->getJson("/api/v1/whatsapp/conversations/{$this->conv->ulid}")->assertJsonPath('data.messages.0.media.state', 'unavailable');
});

it('lists conversations per number and respects inbox visibility', function () {
    $second = WhatsappNumber::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'whatsapp_account_id' => $this->account->id, 'phone_number_id' => 'PN-2', 'display_phone_number' => '+91 98765 00000', 'status' => 'connected', 'quality_rating' => 'green']);
    $c2 = Conversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'contact_id' => Contact::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'name' => 'Asha', 'phone' => '+919800000002'])->id, 'whatsapp_number_id' => $second->id, 'status' => 'open', 'last_message_at' => now()]);
    Conversation::withoutTenantScope()->create(['tenant_id' => $this->otherShop->id, 'contact_id' => Contact::withoutTenantScope()->create(['tenant_id' => $this->otherShop->id, 'name' => 'Other', 'phone' => '+919800000003'])->id, 'whatsapp_number_id' => $this->number->id, 'status' => 'open']);

    $this->actingAs($this->owner, 'web');
    $this->getJson('/api/v1/whatsapp/conversations')->assertOk()->assertJsonCount(2, 'data')->assertJsonCount(2, 'meta.numbers')
        ->assertJsonPath('meta.numbers.0.is_default', true);
    $this->getJson("/api/v1/whatsapp/conversations?number={$second->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Asha')
        ->assertJsonPath('data.0.number.display_phone_number', '+91 98765 00000');
    $this->getJson('/api/v1/whatsapp/conversations?search=ravi')->assertJsonCount(1, 'data');

    // Agent: सिर्फ़ assigned chat; बाकी 404; भेज सकता है (inbox.reply)
    [$agentUser] = createTenantMember('agent@wam.test', 'Shop', Role::AGENT, $this->shop);
    $agent = Agent::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'user_id' => $agentUser->id, 'display_name' => 'Agent A']);
    $c2->forceFill(['assigned_agent_id' => $agent->id])->save();
    freshBrowser();
    $this->actingAs($agentUser, 'web')->getJson('/api/v1/whatsapp/conversations')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Asha');
    $this->getJson("/api/v1/whatsapp/conversations/{$this->conv->ulid}")->assertNotFound();
    waSend($this, ['text' => 'Hi'])->assertNotFound();

    // Other workspace: कुछ नहीं
    freshBrowser();
    $this->actingAs($this->other, 'web')->getJson("/api/v1/whatsapp/conversations/{$this->conv->ulid}")->assertNotFound();
    waSend($this, ['text' => 'Hi'])->assertNotFound();

    // पुराना 'resolved' अब 'closed'
    freshBrowser();
    $this->actingAs($this->owner, 'web')->patchJson("/api/v1/whatsapp/conversations/{$this->conv->ulid}", ['status' => 'resolved'])->assertOk()->assertJsonPath('data.status', 'closed');
});
