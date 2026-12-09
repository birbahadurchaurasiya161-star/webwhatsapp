<?php

use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Role;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

const WAT_GRAPH = 'https://graph.facebook.com/v23.0';

/** Meta templates + messages API fake। $create = Meta का create response */
function fakeWaTemplates(array $list = [], array $create = ['id' => 'TPL-NEW', 'status' => 'PENDING', 'category' => 'UTILITY']): void
{
    Http::swap(new HttpFactory(app('events')));
    Http::fake(function (HttpRequest $r) use ($list, $create) {
        $url = strtok($r->url(), '?');

        return match (true) {
            $url === WAT_GRAPH.'/102030/message_templates' && $r->method() === 'GET' => Http::response(['data' => $list, 'paging' => ['cursors' => []]]),
            $url === WAT_GRAPH.'/102030/message_templates' && $r->method() === 'POST' => Http::response($create),
            $url === WAT_GRAPH.'/102030/message_templates' && $r->method() === 'DELETE' => Http::response(['success' => true]),
            $url === WAT_GRAPH.'/PN-SHOP/messages' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.TPL1']]]),
            $url === WAT_GRAPH.'/PN-SHOP/media' => Http::response(['id' => 'HDR-MEDIA-1']),
            default => Http::response(['error' => ['code' => 100, 'message' => "Unfaked {$url}"]], 400),
        };
    });
}

function metaTemplate(string $name, string $status, array $components, ?string $reason = null, string $category = 'UTILITY'): array
{
    return array_filter(['id' => 'ID-'.$name, 'name' => $name, 'language' => 'en', 'status' => $status, 'category' => $category, 'components' => $components, 'rejected_reason' => $reason]);
}

function orderTemplate(): array
{
    return [
        ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Order {{1}}'],
        ['type' => 'BODY', 'text' => 'Hi {{1}}, your order is {{2}}. Thank you!'],
        ['type' => 'FOOTER', 'text' => 'Shop Pvt Ltd'],
        ['type' => 'BUTTONS', 'buttons' => [
            ['type' => 'URL', 'text' => 'Track order', 'url' => 'https://shop.example/track/{{1}}'],
            ['type' => 'QUICK_REPLY', 'text' => 'Talk to us'],
        ]],
    ];
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/', 'Accept' => 'application/json']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config(['services.meta.app_id' => '111', 'services.meta.app_secret' => 'app-secret', 'services.meta.graph_version' => 'v23.0', 'services.meta.graph_url' => 'https://graph.facebook.com']);
    Storage::fake('local');

    [$this->owner, $this->shop] = createTenantMember('owner@wat.test', 'Shop');
    [$this->other] = createTenantMember('owner@wat-other.test', 'Other');

    $this->account = WhatsappAccount::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'waba_id' => '102030', 'name' => 'Shop WABA', 'access_token' => 'EAAG-token-0000000000000000', 'status' => 'active', 'provider' => 'meta_cloud', 'connected_by' => $this->owner->id]);
    $this->number = WhatsappNumber::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'whatsapp_account_id' => $this->account->id, 'phone_number_id' => 'PN-SHOP', 'display_phone_number' => '+1 555-016-1234', 'status' => 'connected', 'is_default' => true]);
    $this->contact = Contact::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'name' => 'Ravi', 'phone' => '+919876543210', 'wa_id' => '919876543210']);
});

function waTemplate($test, string $name, string $status, array $components, string $category = 'UTILITY'): WhatsappTemplate
{
    return WhatsappTemplate::withoutTenantScope()->create(['tenant_id' => $test->shop->id, 'whatsapp_account_id' => $test->account->id, 'provider_template_id' => 'ID-'.$name, 'name' => $name, 'language' => 'en', 'category' => $category, 'status' => $status, 'components' => $components]);
}

it('syncs templates from Meta with real statuses and rejection reasons, per tenant', function () {
    waTemplate($this, 'deleted_in_meta', 'APPROVED', orderTemplate());
    fakeWaTemplates([
        metaTemplate('order_update', 'APPROVED', orderTemplate()),
        metaTemplate('new_offer', 'PENDING', [['type' => 'BODY', 'text' => 'Big sale today!']], category: 'MARKETING'),
        metaTemplate('bad_one', 'REJECTED', [['type' => 'BODY', 'text' => 'Click here']], 'INVALID_FORMAT'),
    ]);

    $this->actingAs($this->owner, 'web')->postJson('/api/v1/whatsapp/templates/sync')->assertOk()
        ->assertJsonPath('result', ['created' => 3, 'updated' => 0, 'removed' => 1]);

    $res = $this->getJson('/api/v1/whatsapp/templates')->assertOk();
    $byName = collect($res->json('data'))->keyBy('name');
    expect($byName)->toHaveCount(3)
        ->and($byName['order_update']['status'])->toBe('APPROVED')
        ->and($byName['order_update']['sendable'])->toBeTrue()
        ->and($byName['order_update']['body_variables'])->toBe(2)
        ->and($byName['order_update']['header_variables'])->toBe(1)
        ->and($byName['order_update']['footer'])->toBe('Shop Pvt Ltd')
        ->and($byName['order_update']['buttons'][0]['needs_value'])->toBeTrue()
        ->and($byName['new_offer']['status'])->toBe('PENDING')
        ->and($byName['new_offer']['sendable'])->toBeFalse()
        ->and($byName['new_offer']['category'])->toBe('MARKETING')
        ->and($byName['bad_one']['status'])->toBe('REJECTED')
        ->and($byName['bad_one']['rejected_reason'])->toBe('INVALID_FORMAT')
        ->and($res->json('meta.counts.APPROVED'))->toBe(1);

    // दूसरा workspace कुछ नहीं देखता
    freshBrowser();
    $this->actingAs($this->other, 'web')->getJson('/api/v1/whatsapp/templates')->assertOk()->assertJsonCount(0, 'data');
});

it('creates a template on Meta and keeps Meta status (pending, never auto-approved)', function () {
    fakeWaTemplates();

    $this->actingAs($this->owner, 'web')->postJson('/api/v1/whatsapp/templates', [
        'whatsapp_account_id' => $this->account->id,
        'name' => 'order_update',
        'language' => 'en',
        'category' => 'UTILITY',
        'header' => ['format' => 'TEXT', 'text' => 'Order {{1}}', 'example' => '#1001'],
        'body' => ['text' => 'Hi {{1}}, your order is {{2}}. Thank you!', 'examples' => ['Ravi', 'shipped']],
        'footer' => ['text' => 'Shop Pvt Ltd'],
        'buttons' => [
            ['type' => 'URL', 'text' => 'Track order', 'url' => 'https://shop.example/track/{{1}}', 'example' => 'A1001'],
            ['type' => 'PHONE_NUMBER', 'text' => 'Call us', 'phone_number' => '+91 98765 43210'],
        ],
    ])->assertCreated()->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.sendable', false);

    $t = WhatsappTemplate::withoutTenantScope()->sole();
    expect($t->status)->toBe('PENDING')->and($t->provider_template_id)->toBe('TPL-NEW')->and($t->created_by)->toBe($this->owner->id);

    Http::assertSent(function (HttpRequest $r) {
        if ($r->method() !== 'POST') {
            return false;
        }
        $c = collect($r['components'])->keyBy('type');

        return $r['name'] === 'order_update'
            && $c['HEADER']['example']['header_text'] === ['#1001']
            && $c['BODY']['example']['body_text'] === [['Ravi', 'shipped']]
            && $c['BUTTONS']['buttons'][0]['example'] === ['https://shop.example/track/A1001']
            && $c['BUTTONS']['buttons'][1]['phone_number'] === '+919876543210';
    });
});

it('validates template rules before calling Meta', function (array $override, string $errorKey) {
    fakeWaTemplates();
    $base = ['whatsapp_account_id' => $this->account->id, 'name' => 'promo_one', 'language' => 'en', 'category' => 'MARKETING', 'body' => ['text' => 'Hello there, enjoy the sale.']];

    $this->actingAs($this->owner, 'web')->postJson('/api/v1/whatsapp/templates', array_replace_recursive($base, $override))
        ->assertUnprocessable()->assertJsonValidationErrors($errorKey);
    Http::assertNothingSent();
})->with([
    'bad name' => [['name' => 'Promo One'], 'name'],
    'variable at start' => [['body' => ['text' => '{{1}} your order shipped', 'examples' => ['Ravi']]], 'body.text'],
    'variable gap' => [['body' => ['text' => 'Hi {{1}} and {{3}} ok', 'examples' => ['a', 'b']]], 'body.text'],
    'missing example' => [['body' => ['text' => 'Hi {{1}}, welcome.']], 'body.examples'],
    'footer variable' => [['footer' => ['text' => 'Bye {{1}}']], 'footer.text'],
    'too many website buttons' => [['buttons' => [
        ['type' => 'URL', 'text' => 'A', 'url' => 'https://a.example'],
        ['type' => 'URL', 'text' => 'B', 'url' => 'https://b.example'],
        ['type' => 'URL', 'text' => 'C', 'url' => 'https://c.example'],
    ]], 'buttons'],
    'authentication category' => [['category' => 'AUTHENTICATION'], 'category'],
]);

it('sends an approved template with variables even when the 24-hour window is closed', function () {
    fakeWaTemplates();
    $t = waTemplate($this, 'order_update', 'APPROVED', orderTemplate());
    $conv = Conversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'contact_id' => $this->contact->id, 'whatsapp_number_id' => $this->number->id, 'status' => 'open', 'last_inbound_at' => now()->subDays(3), 'window_expires_at' => now()->subDays(2)]);

    // window बंद → normal text नहीं
    $this->actingAs($this->owner, 'web')->postJson("/api/v1/whatsapp/conversations/{$conv->ulid}/messages", ['text' => 'hi'])->assertUnprocessable();

    $this->postJson("/api/v1/whatsapp/conversations/{$conv->ulid}/template", [
        'template_id' => $t->ulid, 'header_text' => '#1001', 'body' => ['Ravi', 'shipped'], 'buttons' => ['0' => 'A1001'],
    ])->assertAccepted()
        ->assertJsonPath('data.body', 'Hi Ravi, your order is shipped. Thank you!')
        ->assertJsonPath('data.template.header', 'Order #1001');

    $m = Message::withoutTenantScope()->sole();
    expect($m->type)->toBe(MessageType::Template)->and($m->status)->toBe(MessageStatus::Accepted)->and($m->wa_message_id)->toBe('wamid.TPL1');

    Http::assertSent(function (HttpRequest $r) {
        if (! str_ends_with(strtok($r->url(), '?'), '/messages')) {
            return false;
        }
        $c = collect($r['template']['components'])->keyBy('type');

        return $r['type'] === 'template' && $r['template']['name'] === 'order_update' && $r['template']['language']['code'] === 'en'
            && $c['header']['parameters'][0]['text'] === '#1001'
            && array_column($c['body']['parameters'], 'text') === ['Ravi', 'shipped']
            && $c['button']['sub_type'] === 'url' && $c['button']['index'] === '0' && $c['button']['parameters'][0]['text'] === 'A1001';
    });
});

it('refuses to send templates that Meta has not approved or with missing variables', function () {
    fakeWaTemplates();
    $pending = waTemplate($this, 'wait_review', 'PENDING', [['type' => 'BODY', 'text' => 'Hello there']]);
    $rejected = waTemplate($this, 'bad_one', 'REJECTED', [['type' => 'BODY', 'text' => 'Hello there']]);
    $approved = waTemplate($this, 'order_update', 'APPROVED', orderTemplate());
    $conv = Conversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'contact_id' => $this->contact->id, 'whatsapp_number_id' => $this->number->id, 'status' => 'open']);
    $url = "/api/v1/whatsapp/conversations/{$conv->ulid}/template";

    $this->actingAs($this->owner, 'web')->postJson($url, ['template_id' => $pending->ulid])->assertUnprocessable()->assertJsonValidationErrors('template');
    $this->postJson($url, ['template_id' => $rejected->ulid])->assertUnprocessable()->assertJsonValidationErrors('template');
    $this->postJson($url, ['template_id' => $approved->ulid, 'header_text' => '#1', 'body' => ['Ravi']])
        ->assertUnprocessable()->assertJsonValidationErrors(['body.2', 'buttons.0']);
    $this->postJson($url, ['template_id' => $approved->ulid, 'header_text' => '#1', 'body' => ["Ravi\nline", 'x'], 'buttons' => ['0' => 'A']])
        ->assertUnprocessable()->assertJsonValidationErrors('body.1');

    expect(Message::withoutTenantScope()->count())->toBe(0);
    Http::assertNothingSent();
});

it('sends an image-header template after uploading the header media', function () {
    fakeWaTemplates();
    $t = waTemplate($this, 'new_arrivals', 'APPROVED', [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'New stock is here!']], 'MARKETING');
    $conv = Conversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'contact_id' => $this->contact->id, 'whatsapp_number_id' => $this->number->id, 'status' => 'open']);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

    $this->actingAs($this->owner, 'web')->post("/api/v1/whatsapp/conversations/{$conv->ulid}/template", ['template_id' => $t->ulid])->assertUnprocessable()->assertJsonValidationErrors('header_file');

    $this->post("/api/v1/whatsapp/conversations/{$conv->ulid}/template", [
        'template_id' => $t->ulid,
        'header_file' => UploadedFile::fake()->createWithContent('shoes.png', $png),
    ])->assertAccepted();

    Http::assertSent(fn (HttpRequest $r) => str_ends_with(strtok($r->url(), '?'), '/messages')
        && $r['template']['components'][0]['parameters'][0] === ['type' => 'image', 'image' => ['id' => 'HDR-MEDIA-1']]);
});

it('starts a new chat with a template from the default number and assigns it for agents', function () {
    fakeWaTemplates();
    $t = waTemplate($this, 'welcome_msg', 'APPROVED', [['type' => 'BODY', 'text' => 'Welcome to our shop.']]);

    $this->actingAs($this->owner, 'web')->postJson('/api/v1/whatsapp/conversations', [
        'contact_id' => $this->contact->ulid, 'whatsapp_number_id' => $this->number->id, 'template_id' => $t->ulid,
    ])->assertCreated()->assertJsonStructure(['conversation_id']);

    $conv = Conversation::withoutTenantScope()->sole();
    expect($conv->whatsapp_number_id)->toBe($this->number->id)->and($conv->contact_id)->toBe($this->contact->id);

    // दूसरे workspace का contact / number नहीं
    freshBrowser();
    $this->actingAs($this->other, 'web')->postJson('/api/v1/whatsapp/conversations', [
        'contact_id' => $this->contact->ulid, 'whatsapp_number_id' => $this->number->id, 'template_id' => $t->ulid,
    ])->assertNotFound();
});

it('deletes a template on Meta and enforces template permissions', function () {
    fakeWaTemplates();
    $t = waTemplate($this, 'old_promo', 'APPROVED', [['type' => 'BODY', 'text' => 'Old promo']], 'MARKETING');
    [$agent] = createTenantMember('agent@wat.test', 'Shop', Role::AGENT, $this->shop);

    $this->actingAs($agent, 'web')->getJson('/api/v1/whatsapp/templates')->assertForbidden();
    $this->deleteJson("/api/v1/whatsapp/templates/{$t->ulid}")->assertForbidden();
    // agent inbox picker में approved templates देख सकता है
    $this->getJson("/api/v1/whatsapp/templates/sendable?number={$this->number->id}")->assertOk()->assertJsonCount(1, 'data');

    freshBrowser();
    $this->actingAs($this->other, 'web')->deleteJson("/api/v1/whatsapp/templates/{$t->ulid}")->assertNotFound();

    freshBrowser();
    $this->actingAs($this->owner, 'web')->deleteJson("/api/v1/whatsapp/templates/{$t->ulid}")->assertOk();
    expect(WhatsappTemplate::withoutTenantScope()->count())->toBe(0);
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_contains($r->url(), 'name=old_promo') && str_contains($r->url(), 'hsm_id=ID-old_promo'));
});

it('shows Meta API errors when creating a template instead of fake success', function () {
    Http::swap(new HttpFactory(app('events')));
    Http::fake(['*' => Http::response(['error' => ['code' => 100, 'error_subcode' => 2388024, 'message' => 'Message template already exists', 'error_user_msg' => 'Content in this language already exists.', 'fbtrace_id' => 'X']], 400)]);

    $this->actingAs($this->owner, 'web')->postJson('/api/v1/whatsapp/templates', [
        'whatsapp_account_id' => $this->account->id, 'name' => 'dup_name', 'language' => 'en', 'category' => 'UTILITY', 'body' => ['text' => 'Hello there.'],
    ])->assertUnprocessable()->assertJsonValidationErrors('template');

    expect(WhatsappTemplate::withoutTenantScope()->count())->toBe(0);
});
