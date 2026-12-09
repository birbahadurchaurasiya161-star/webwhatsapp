<?php

use App\Enums\MessageStatus;
use App\Models\MessageStatusEvent;
use App\Models\Tenant;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsApp\Data\MediaFile;
use App\Services\WhatsApp\Data\OnboardingPayload;
use App\Services\WhatsApp\Data\OutboundMessage;
use App\Services\WhatsApp\Data\TemplateDraft;
use App\Services\WhatsApp\Events\AccountUpdated;
use App\Services\WhatsApp\Events\InboundMessage;
use App\Services\WhatsApp\Events\NumberUpdated;
use App\Services\WhatsApp\Events\StatusUpdate;
use App\Services\WhatsApp\Events\TemplateStatusChanged;
use App\Services\WhatsApp\Meta\MetaCloudProvider;
use App\Services\WhatsApp\ProviderRegistry;
use App\Services\WhatsApp\WhatsAppProviderException;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeWhatsAppProvider;

const WA_GRAPH = 'https://graph.facebook.com/v23.0';

/** Graph API fake: "METHOD path" (query के बिना) → body | [status, body] | callable */
function fakeWaGraph(array $routes): void
{
    Http::swap(new HttpFactory(app('events')));
    Http::fake(function (HttpRequest $request) use ($routes) {
        $path = ltrim(str_replace(WA_GRAPH, '', strtok($request->url(), '?')), '/');
        $key = $request->method().' '.$path;
        $route = $routes[$key] ?? $routes[$path] ?? null;
        if ($route === null) {
            return Http::response(['error' => ['message' => "Unfaked {$key}", 'code' => 100]], 400);
        }
        $result = is_callable($route) && ! is_array($route) ? $route($request) : $route;

        return is_array($result) && isset($result[0]) && is_int($result[0]) ? Http::response($result[1], $result[0]) : Http::response($result);
    });
}

function waNumber(array $accountAttrs = [], string $phoneNumberId = 'PN1'): WhatsappNumber
{
    $tenant = Tenant::factory()->create();
    $account = WhatsappAccount::factory()->create(['tenant_id' => $tenant->id, 'waba_id' => 'WABA1', 'access_token' => 'TOKEN-SECRET', ...$accountAttrs]);

    return WhatsappNumber::factory()->create(['tenant_id' => $tenant->id, 'whatsapp_account_id' => $account->id, 'phone_number_id' => $phoneNumberId]);
}

beforeEach(function () {
    config([
        'services.meta.app_id' => '111',
        'services.meta.app_secret' => 'app-secret',
        'services.meta.graph_version' => 'v23.0',
        'services.meta.graph_url' => 'https://graph.facebook.com',
    ]);
    $this->meta = app(MetaCloudProvider::class);
});

it('stores the new WhatsApp fields securely and keeps message status moving forward', function () {
    $number = waNumber();
    $number->forceFill(['two_step_pin' => '123456'])->save();

    expect(DB::table('whatsapp_numbers')->value('two_step_pin'))->not->toContain('123456')
        ->and($number->fresh()->two_step_pin)->toBe('123456')
        ->and($number->fresh()->toArray())->not->toHaveKey('two_step_pin')
        ->and($number->account->fresh()->toArray())->not->toHaveKey('access_token')
        ->and($number->account->provider)->toBe('meta_cloud');

    expect(MessageStatus::Sent->canAdvanceTo(MessageStatus::Delivered))->toBeTrue()
        ->and(MessageStatus::Read->canAdvanceTo(MessageStatus::Delivered))->toBeFalse()
        ->and(MessageStatus::Sent->canAdvanceTo(MessageStatus::Failed))->toBeTrue()
        ->and(MessageStatus::Delivered->canAdvanceTo(MessageStatus::Failed))->toBeFalse();
});

it('keeps templates and status events inside their tenant', function () {
    $mine = waNumber();
    $theirs = waNumber(['waba_id' => 'WABA2'], 'PN2');
    $current = app(CurrentTenant::class);

    foreach ([$mine, $theirs] as $n) {
        WhatsappTemplate::withoutTenantScope()->create(['tenant_id' => $n->tenant_id, 'whatsapp_account_id' => $n->whatsapp_account_id, 'name' => 'order_update', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED']);
        MessageStatusEvent::withoutTenantScope()->create(['tenant_id' => $n->tenant_id, 'wa_message_id' => 'wamid.'.$n->id, 'status' => 'sent', 'received_at' => now()]);
    }

    $current->runAs($mine->tenant, function () use ($mine) {
        expect(WhatsappTemplate::query()->count())->toBe(1)
            ->and(WhatsappTemplate::query()->first()->isSendable())->toBeTrue()
            ->and(MessageStatusEvent::query()->sole()->wa_message_id)->toBe('wamid.'.$mine->id)
            ->and($mine->account->templates()->count())->toBe(1);
    });

    // एक status एक message पर दो बार नहीं (duplicate webhook)
    expect(fn () => MessageStatusEvent::withoutTenantScope()->create(['tenant_id' => $mine->tenant_id, 'wa_message_id' => 'wamid.'.$mine->id, 'status' => 'sent', 'received_at' => now()]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('resolves the provider from the account and supports extra providers', function () {
    $number = waNumber();
    $registry = app(ProviderRegistry::class);

    expect($registry->for($number))->toBeInstanceOf(MetaCloudProvider::class)
        ->and($registry->keys())->toBe(['meta_cloud']);

    config(['whatsapp.providers.fake' => FakeWhatsAppProvider::class]);
    $number->account->forceFill(['provider' => 'fake'])->save();
    $fake = app(ProviderRegistry::class)->for($number->fresh());
    expect($fake)->toBeInstanceOf(FakeWhatsAppProvider::class)->toBeInstanceOf(WhatsAppProvider::class)
        ->and($fake->send($number, OutboundMessage::text('+919800000000', 'Hi'))->providerMessageId)->toStartWith('wamid.FAKE');

    expect(fn () => $registry->make('unknown_bsp'))->toThrow(WhatsAppProviderException::class);
});

it('completes embedded signup and verifies the token before trusting ids', function () {
    fakeWaGraph([
        'GET oauth/access_token' => fn (HttpRequest $r) => $r->data()['code'] === 'CODE' && $r->data()['client_secret'] === 'app-secret' ? ['access_token' => 'BISU-TOKEN', 'token_type' => 'bearer'] : [400, ['error' => ['code' => 100]]],
        'GET debug_token' => ['data' => ['is_valid' => true, 'app_id' => '111', 'expires_at' => 0, 'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging'],
            'granular_scopes' => [['scope' => 'whatsapp_business_management', 'target_ids' => ['WABA1']], ['scope' => 'whatsapp_business_messaging', 'target_ids' => ['WABA1']]]]],
        'GET WABA1' => ['id' => 'WABA1', 'name' => 'Asha Interiors', 'currency' => 'INR', 'timezone_id' => '71', 'account_review_status' => 'APPROVED', 'owner_business_info' => ['id' => 'BIZ9']],
        'GET WABA1/phone_numbers' => ['data' => [['id' => 'PN1', 'display_phone_number' => '+91 98765 43210', 'verified_name' => 'Asha Interiors', 'quality_rating' => 'GREEN', 'messaging_limit_tier' => 'TIER_1K', 'throughput' => ['level' => 'STANDARD'], 'name_status' => 'APPROVED']]],
    ]);

    $result = $this->meta->completeSignup(new OnboardingPayload('CODE', 'WABA1', ['PN1']));

    expect($result->accessToken)->toBe('BISU-TOKEN')
        ->and($result->expiresAt)->toBeNull()
        ->and($result->account->toAttributes())->toMatchArray(['waba_id' => 'WABA1', 'name' => 'Asha Interiors', 'meta_business_id' => 'BIZ9', 'account_review_status' => 'APPROVED'])
        ->and($result->numbers[0]->toAttributes())->toMatchArray(['phone_number_id' => 'PN1', 'quality_rating' => 'green', 'throughput_level' => 'STANDARD'])
        ->and(print_r($result, true))->not->toContain('BISU-TOKEN');

    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'WABA1/phone_numbers')
        && $r->hasHeader('Authorization', 'Bearer BISU-TOKEN')
        && str_contains($r->url(), 'appsecret_proof='.hash_hmac('sha256', 'BISU-TOKEN', 'app-secret'))
        && ! str_contains($r->url(), 'BISU-TOKEN'));

    // Frontend ने कोई और WABA भेजा जो token पर granted नहीं
    expect(fn () => $this->meta->completeSignup(new OnboardingPayload('CODE', 'WABA_OTHER')))->toThrow(WhatsAppProviderException::class, 'not shared');
    // Number इस WABA का नहीं
    expect(fn () => $this->meta->completeSignup(new OnboardingPayload('CODE', 'WABA1', ['PN_OTHER'])))->toThrow(WhatsAppProviderException::class, 'does not belong');
});

it('rejects signup tokens with missing permissions or from another app', function () {
    $debug = fn (array $over) => fakeWaGraph([
        'GET oauth/access_token' => ['access_token' => 'T'],
        'GET debug_token' => ['data' => ['is_valid' => true, 'app_id' => '111', 'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging'], ...$over]],
    ]);

    $debug(['scopes' => ['whatsapp_business_management']]);
    expect(fn () => $this->meta->completeSignup(new OnboardingPayload('C', 'WABA1')))->toThrow(WhatsAppProviderException::class, 'whatsapp_business_messaging');

    $debug(['app_id' => '999']);
    expect(fn () => $this->meta->completeSignup(new OnboardingPayload('C', 'WABA1')))->toThrow(WhatsAppProviderException::class, 'could not be verified');

    config(['services.meta.app_secret' => '']);
    try {
        $this->meta->completeSignup(new OnboardingPayload('C'));
    } catch (WhatsAppProviderException $e) {
        expect($e->kind)->toBe(WhatsAppProviderException::CONFIG);
    }
});

it('sends messages as JSON with the official Cloud API shape', function () {
    $number = waNumber();
    fakeWaGraph(['POST PN1/messages' => ['messaging_product' => 'whatsapp', 'contacts' => [['input' => '919876543210', 'wa_id' => '919876543210']], 'messages' => [['id' => 'wamid.ABC', 'message_status' => 'accepted']]]]);

    $result = $this->meta->send($number, OutboundMessage::text('+91 98765-43210', 'Hello!', replyTo: 'wamid.PREV'));
    $this->meta->send($number, OutboundMessage::template('+919876543210', 'order_update', 'en', [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'A-12']]]]));

    expect($result->providerMessageId)->toBe('wamid.ABC')->and($result->recipientWaId)->toBe('919876543210');
    Http::assertSent(fn (HttpRequest $r) => $r->isJson() && $r->data() === [
        'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => '919876543210', 'type' => 'text',
        'text' => ['body' => 'Hello!', 'preview_url' => false], 'context' => ['message_id' => 'wamid.PREV'],
    ]);
    Http::assertSent(fn (HttpRequest $r) => ($r->data()['template']['language']['code'] ?? null) === 'en' && $r->data()['template']['components'][0]['parameters'][0]['text'] === 'A-12');
    expect(fn () => new OutboundMessage('1', 'fax', []))->toThrow(InvalidArgumentException::class);
});

it('classifies Meta errors so callers know whether to retry', function (array $error, int $status, string $kind, bool $retry) {
    $number = waNumber();
    fakeWaGraph(['POST PN1/messages' => [$status, ['error' => $error]]]);

    try {
        $this->meta->send($number, OutboundMessage::text('919876543210', 'Hi'));
        $this->fail('expected exception');
    } catch (WhatsAppProviderException $e) {
        expect($e->kind)->toBe($kind)->and($e->isRetryable())->toBe($retry)->and($e->getMessage())->not->toContain('TOKEN-SECRET');
    }
})->with([
    'window closed' => [['code' => 131047, 'message' => 'Re-engagement message'], 400, 'policy', false],
    'throughput' => [['code' => 130429, 'message' => 'Rate limit hit'], 400, 'rate', true],
    'pair rate' => [['code' => 131056, 'message' => 'Pair rate'], 400, 'rate', true],
    'token expired' => [['code' => 190, 'type' => 'OAuthException', 'message' => 'Session expired'], 401, 'auth', false],
    'permission' => [['code' => 200, 'type' => 'OAuthException', 'message' => 'Permission'], 403, 'auth', false],
    'undeliverable' => [['code' => 131026, 'message' => 'Undeliverable'], 400, 'recipient', false],
    'template paused' => [['code' => 132015, 'message' => 'Paused'], 400, 'policy', false],
    'meta down' => [['code' => 131000, 'message' => 'Something went wrong'], 500, 'transient', true],
    'bad param' => [['code' => 100, 'message' => 'Invalid parameter'], 400, 'invalid', false],
]);

it('treats network failures as transient and requires a token', function () {
    $number = waNumber();
    Http::swap(new HttpFactory(app('events')));
    Http::fake(fn () => throw new ConnectionException('down'));

    try {
        $this->meta->send($number, OutboundMessage::text('919876543210', 'Hi'));
    } catch (WhatsAppProviderException $e) {
        expect($e->kind)->toBe('transient')->and($e->isRetryable())->toBeTrue();
    }

    $number->account->forceFill(['access_token' => ''])->save();
    try {
        $this->meta->markRead($number->fresh(), 'wamid.X');
    } catch (WhatsAppProviderException $e) {
        expect($e->needsReconnect())->toBeTrue();
    }
});

it('uploads and downloads media with checksum verification', function () {
    $number = waNumber();
    $bytes = 'jpeg-bytes';
    Http::swap(new HttpFactory(app('events')));
    Http::fake([
        'graph.facebook.com/v23.0/PN1/media*' => Http::response(['id' => 'MEDIA1']),
        'graph.facebook.com/v23.0/MEDIA9*' => Http::response(['url' => 'https://lookaside.fbsbx.com/x?mid=9', 'mime_type' => 'image/jpeg', 'sha256' => hash('sha256', $bytes)]),
        'graph.facebook.com/v23.0/MEDIABAD*' => Http::response(['url' => 'https://lookaside.fbsbx.com/x?mid=bad', 'mime_type' => 'image/jpeg', 'sha256' => str_repeat('0', 64)]),
        'lookaside.fbsbx.com/*' => Http::response($bytes),
    ]);

    expect($this->meta->uploadMedia($number, new MediaFile('png', 'image/png', 'a.png')))->toBe('MEDIA1');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'PN1/media') && $r->isMultipart());
    $file = $this->meta->downloadMedia($number, 'MEDIA9');
    expect($file->contents)->toBe($bytes)->and($file->mimeType)->toBe('image/jpeg');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'lookaside') && $r->hasHeader('Authorization', 'Bearer TOKEN-SECRET'));

    expect(fn () => $this->meta->downloadMedia($number, 'MEDIABAD'))->toThrow(WhatsAppProviderException::class, 'incomplete');
});

it('lists templates across pages and validates new templates', function () {
    $number = waNumber();
    fakeWaGraph([
        'GET WABA1/message_templates' => fn (HttpRequest $r) => ($r->data()['after'] ?? null) === 'CUR2'
            ? ['data' => [['id' => 'T2', 'name' => 'promo', 'language' => 'hi', 'status' => 'PAUSED', 'category' => 'MARKETING', 'quality_score' => ['score' => 'RED']]], 'paging' => ['cursors' => ['after' => 'CUR3']]]
            : ['data' => [['id' => 'T1', 'name' => 'order_update', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'rejected_reason' => 'NONE', 'components' => [['type' => 'BODY', 'text' => 'Order {{1}}']]]], 'paging' => ['cursors' => ['after' => 'CUR2'], 'next' => 'https://graph.facebook.com/next']],
        'POST WABA1/message_templates' => ['id' => 'T3', 'status' => 'PENDING', 'category' => 'UTILITY'],
    ]);

    $list = $this->meta->listTemplates($number->account);
    expect($list)->toHaveCount(2)
        ->and($list[0]->toAttributes())->toMatchArray(['provider_template_id' => 'T1', 'status' => 'APPROVED', 'rejected_reason' => null])
        ->and($list[1]->qualityScore)->toBe('RED');

    $created = $this->meta->createTemplate($number->account, new TemplateDraft('shipping_update', 'en', 'UTILITY', [['type' => 'BODY', 'text' => 'Shipped {{1}}']]));
    expect($created->providerTemplateId)->toBe('T3')->and($created->status)->toBe('PENDING');

    expect(fn () => $this->meta->createTemplate($number->account, new TemplateDraft('Bad Name', 'en', 'UTILITY', [])))->toThrow(WhatsAppProviderException::class, 'lowercase')
        ->and(fn () => $this->meta->createTemplate($number->account, new TemplateDraft('ok', 'en', 'PROMO', [])))->toThrow(WhatsAppProviderException::class, 'category');
});

it('verifies webhook signatures against the raw body', function () {
    $body = '{"object":"whatsapp_business_account","entry":[]}';
    $good = 'sha256='.hash_hmac('sha256', $body, 'app-secret');

    expect($this->meta->verifyWebhook($body, ['X-Hub-Signature-256' => $good]))->toBeTrue()
        ->and($this->meta->verifyWebhook($body, ['x-hub-signature-256' => [$good]]))->toBeTrue()
        ->and($this->meta->verifyWebhook($body.' ', ['X-Hub-Signature-256' => $good]))->toBeFalse()
        ->and($this->meta->verifyWebhook($body, ['X-Hub-Signature-256' => 'sha256=bad']))->toBeFalse()
        ->and($this->meta->verifyWebhook($body, []))->toBeFalse();
});

it('normalizes Meta webhook payloads into provider-neutral events', function () {
    $payload = ['object' => 'whatsapp_business_account', 'entry' => [
        ['id' => 'WABA1', 'time' => 1765000000, 'changes' => [
            ['field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp',
                'metadata' => ['display_phone_number' => '919876543210', 'phone_number_id' => 'PN1'],
                'contacts' => [['profile' => ['name' => 'Ravi'], 'wa_id' => '919811111111']],
                'messages' => [
                    ['from' => '919811111111', 'id' => 'wamid.IN1', 'timestamp' => '1765000001', 'type' => 'text', 'text' => ['body' => 'Hi, price?']],
                    ['from' => '919811111111', 'id' => 'wamid.IN2', 'timestamp' => '1765000002', 'type' => 'image', 'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'sha256' => 'abc', 'caption' => 'this one'], 'context' => ['id' => 'wamid.OUT0']],
                ],
                'statuses' => [
                    ['id' => 'wamid.OUT1', 'status' => 'delivered', 'timestamp' => '1765000003', 'recipient_id' => '919811111111', 'pricing' => ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'utility']],
                    ['id' => 'wamid.OUT2', 'status' => 'failed', 'timestamp' => '1765000004', 'recipient_id' => '919822222222', 'errors' => [['code' => 131047, 'title' => 'Re-engagement message', 'error_data' => ['details' => 'More than 24 hours']]]],
                ],
            ]],
            ['field' => 'message_template_status_update', 'value' => ['event' => 'REJECTED', 'message_template_id' => 'T1', 'message_template_name' => 'promo', 'message_template_language' => 'en', 'reason' => 'INCORRECT_CATEGORY']],
            ['field' => 'phone_number_quality_update', 'value' => ['display_phone_number' => '919876543210', 'event' => 'DOWNGRADE', 'current_limit' => 'TIER_250']],
            ['field' => 'account_update', 'value' => ['event' => 'ACCOUNT_RESTRICTION', 'restriction_info' => [['restriction_type' => 'RESTRICTED_BIZ_INITIATED_MESSAGING']]]],
        ]],
    ]];

    $events = $this->meta->parseWebhook($payload);
    [$in1, $in2, $s1, $s2, $tpl, $num, $acct] = $events;

    expect($events)->toHaveCount(7)
        ->and($in1)->toBeInstanceOf(InboundMessage::class)
        ->and([$in1->phoneNumberId(), $in1->fromWaId, $in1->profileName, $in1->text, $in1->dedupeKey()])->toBe(['PN1', '919811111111', 'Ravi', 'Hi, price?', 'msg:wamid.IN1'])
        ->and($in2->media)->toBe(['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'sha256' => 'abc', 'caption' => 'this one'])
        ->and([$in2->text, $in2->contextMessageId])->toBe(['this one', 'wamid.OUT0'])
        ->and($s1)->toBeInstanceOf(StatusUpdate::class)
        ->and([$s1->status, $s1->pricing['category'], $s1->dedupeKey()])->toBe(['delivered', 'utility', 'status:wamid.OUT1:delivered'])
        ->and([$s2->status, $s2->errorCode, $s2->errorDetails])->toBe(['failed', '131047', 'More than 24 hours'])
        ->and($tpl)->toBeInstanceOf(TemplateStatusChanged::class)
        ->and([$tpl->wabaId(), $tpl->status, $tpl->reason])->toBe(['WABA1', 'REJECTED', 'INCORRECT_CATEGORY'])
        ->and($num)->toBeInstanceOf(NumberUpdated::class)
        ->and([$num->event, $num->currentLimit])->toBe(['DOWNGRADE', 'TIER_250'])
        ->and($acct)->toBeInstanceOf(AccountUpdated::class)
        ->and($acct->event)->toBe('ACCOUNT_RESTRICTION');

    // Usernames: phone नहीं, सिर्फ़ business-scoped user id
    $username = $this->meta->parseWebhook(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA1', 'changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => 'PN1'],
        'contacts' => [['profile' => ['name' => 'Anon'], 'user_id' => 'IN.BSUID123']],
        'messages' => [['from_user_id' => 'IN.BSUID123', 'id' => 'wamid.U1', 'timestamp' => '1765000005', 'type' => 'text', 'text' => ['body' => 'hey']]],
    ]]]]]]);
    expect([$username[0]->fromWaId, $username[0]->fromBsuid, $username[0]->profileName])->toBe([null, 'IN.BSUID123', 'Anon']);

    // दूसरे objects / खराब data → कुछ नहीं
    expect($this->meta->parseWebhook(['object' => 'page', 'entry' => [['id' => '1']]]))->toBe([])
        ->and($this->meta->parseWebhook(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'W', 'changes' => [['field' => 'messages', 'value' => ['messages' => [['id' => 'x']]]]]]]]))->toBe([]);
});
