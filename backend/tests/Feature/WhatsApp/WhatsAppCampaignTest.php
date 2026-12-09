<?php

use App\Events\InboxUpdated;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactList;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Role;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/', 'Accept' => 'application/json']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config(['services.meta.app_id' => '111', 'services.meta.app_secret' => 'cmp-secret', 'services.meta.graph_version' => 'v23.0', 'services.meta.graph_url' => 'https://graph.facebook.com']);
    Queue::fake([SendWhatsAppMessage::class]);   // Meta को असल में कुछ नहीं जाता
    Event::fake([InboxUpdated::class]);

    [$this->owner, $this->shop] = createTenantMember('owner@cmp.test', 'Shop');
    [$this->agent] = createTenantMember('agent@cmp.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@cmp-other.test', 'Other');

    $this->account = WhatsappAccount::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'waba_id' => '9001', 'name' => 'Shop', 'access_token' => 'EAAG-x', 'status' => 'active', 'provider' => 'meta_cloud', 'connected_by' => $this->owner->id]);
    $this->number = WhatsappNumber::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'whatsapp_account_id' => $this->account->id, 'phone_number_id' => 'PN-CMP', 'display_phone_number' => '+1 555-010-9001', 'status' => 'connected', 'is_default' => true, 'messaging_limit_tier' => 'TIER_1K', 'quality_rating' => 'green']);
    $this->template = WhatsappTemplate::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'whatsapp_account_id' => $this->account->id, 'provider_template_id' => 'T-1', 'name' => 'diwali_offer', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'APPROVED',
        'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, enjoy 20% off this Diwali!', 'example' => ['body_text' => [['Ravi']]]]]]);
    $this->list = ContactList::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'name' => 'VIP']);
});

function cmpContact($test, string $name, array $attrs = [], bool $inList = true): Contact
{
    static $n = 100;
    $c = Contact::withoutTenantScope()->create(['tenant_id' => $test->shop->id, 'name' => $name, 'phone' => '+91987650'.$n++, 'country_code' => 'IN', 'opt_in_status' => 'opted_in', ...$attrs]);
    if ($inList) {
        DB::table('contact_list_members')->insert(['tenant_id' => $test->shop->id, 'contact_list_id' => $test->list->id, 'contact_id' => $c->id, 'created_at' => now()]);
    }

    return $c;
}

function cmpPayload($test, array $extra = []): array
{
    return ['name' => 'Diwali blast', 'whatsapp_number_id' => $test->number->id, 'template_id' => $test->template->ulid,
        'variables' => ['body' => ['{{contact.first_name}}']], 'audience' => ['list_ids' => [$test->list->ulid]], ...$extra];
}

function cmpCampaign($test, array $extra = []): Campaign
{
    $id = test()->actingAs($test->owner, 'web')->postJson('/api/v1/campaigns', cmpPayload($test, $extra))->assertCreated()->json('data.id');

    return Campaign::withoutTenantScope()->where('ulid', $id)->firstOrFail();
}

function cmpWebhook($test, array $statuses): void
{
    $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '9001', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '15550109001', 'phone_number_id' => 'PN-CMP'], 'statuses' => $statuses,
    ]]]]]]);
    $test->call('POST', '/api/v1/webhooks/meta/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'cmp-secret')], $raw)->assertOk();
}

it('builds drafts only from approved templates and keeps campaigns private to the workspace', function () {
    $this->actingAs($this->agent, 'web')->postJson('/api/v1/campaigns', cmpPayload($this))->assertForbidden();

    freshBrowser();
    $this->actingAs($this->owner, 'web');
    $pending = WhatsappTemplate::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'whatsapp_account_id' => $this->account->id, 'provider_template_id' => 'T-2', 'name' => 'pending_one', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'PENDING', 'components' => [['type' => 'BODY', 'text' => 'Hi']]]);
    $this->postJson('/api/v1/campaigns', cmpPayload($this, ['template_id' => $pending->ulid]))->assertUnprocessable()->assertJsonValidationErrors('template_id');
    $this->postJson('/api/v1/campaigns', cmpPayload($this, ['variables' => ['body' => []]]))->assertUnprocessable()->assertJsonValidationErrors('variables.body');

    $id = $this->postJson('/api/v1/campaigns', cmpPayload($this))->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.template.category', 'MARKETING')
        ->json('data.id');
    $this->getJson("/api/v1/campaigns/{$id}")->assertOk()->assertJsonPath('data.audience_filter.list_ids.0', $this->list->ulid);

    freshBrowser();
    $this->actingAs($this->other, 'web')->getJson("/api/v1/campaigns/{$id}")->assertNotFound();
    $this->postJson('/api/v1/campaigns/preview', ['audience' => ['list_ids' => [$this->list->ulid]]])->assertUnprocessable();
});

it('previews the audience and excludes contacts that are not eligible under WhatsApp rules', function () {
    cmpContact($this, 'Asha Patel');
    cmpContact($this, 'Bina Shah');
    cmpContact($this, 'No Consent', ['opt_in_status' => 'unknown']);
    cmpContact($this, 'Stopped', ['opt_in_status' => 'opted_out']);
    cmpContact($this, 'No Marketing', ['marketing_opted_out_at' => now()]);
    cmpContact($this, 'US Customer', ['phone' => '+12025550100', 'country_code' => 'US']);
    cmpContact($this, 'Not In List', [], false);

    $res = $this->actingAs($this->owner, 'web')->postJson('/api/v1/campaigns/preview', ['template_id' => $this->template->ulid, 'audience' => ['list_ids' => [$this->list->ulid]]])->assertOk();
    expect($res->json('data.matched'))->toBe(6)
        ->and($res->json('data.eligible'))->toBe(2)
        ->and($res->json('data.excluded'))->toEqual(['no_opt_in' => 1, 'unsubscribed' => 1, 'stopped_marketing' => 1, 'us_marketing_paused' => 1]);

    // Utility template: marketing-only नियम लागू नहीं (opt-in फिर भी ज़रूरी)
    $utility = WhatsappTemplate::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'whatsapp_account_id' => $this->account->id, 'provider_template_id' => 'T-3', 'name' => 'order_update', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Your order is ready']]]);
    $this->postJson('/api/v1/campaigns/preview', ['template_id' => $utility->ulid, 'audience' => ['list_ids' => [$this->list->ulid]]])->assertOk()
        ->assertJsonPath('data.eligible', 4);
});

it('sends through a rate-limited queue, skips ineligible contacts and completes', function () {
    foreach (range(1, 12) as $i) {
        cmpContact($this, "Customer {$i}");
    }
    $blocked = cmpContact($this, 'Stopped', ['opt_in_status' => 'opted_out']);
    $campaign = cmpCampaign($this, ['rate_per_minute' => 10]);

    $this->postJson("/api/v1/campaigns/{$campaign->ulid}/schedule")->assertOk()->assertJsonPath('data.status', 'running');

    $messages = Message::withoutTenantScope()->where('campaign_id', $campaign->id)->get();
    expect($messages)->toHaveCount(10)
        ->and($messages->first()->type->value)->toBe('template')
        ->and($messages->first()->body)->toBe('Hi Customer, enjoy 20% off this Diwali!')
        ->and($messages->first()->sent_by_user_id)->toBeNull();
    Queue::assertPushed(SendWhatsAppMessage::class, 10);
    expect(CampaignRecipient::withoutTenantScope()->where('contact_id', $blocked->id)->value('skip_reason'))->toBe('unsubscribed');

    // अगले मिनट — बचे 2, फिर completed
    $this->artisan('campaigns:run')->assertSuccessful();
    $campaign->refresh();
    expect(Message::withoutTenantScope()->where('campaign_id', $campaign->id)->count())->toBe(12)
        ->and($campaign->status->value)->toBe('completed')
        ->and($campaign->total_recipients)->toBe(12)
        ->and($campaign->skipped_count)->toBe(1);

    // दोबारा चलाने पर कुछ दोबारा नहीं जाता
    $this->artisan('campaigns:run')->assertSuccessful();
    expect(Message::withoutTenantScope()->where('campaign_id', $campaign->id)->count())->toBe(12);
});

it('pauses and resumes, and re-checks opt-out right before sending', function () {
    $first = cmpContact($this, 'First');
    $later = cmpContact($this, 'Later Stop');
    $campaign = cmpCampaign($this, ['rate_per_minute' => 10]);
    $this->postJson("/api/v1/campaigns/{$campaign->ulid}/schedule", ['send_at' => now()->addHour()->toIso8601String()])->assertOk()->assertJsonPath('data.status', 'scheduled');

    $this->postJson("/api/v1/campaigns/{$campaign->ulid}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
    $this->travel(2)->hours();
    $this->artisan('campaigns:run')->assertSuccessful();
    expect(Message::withoutTenantScope()->where('campaign_id', $campaign->id)->count())->toBe(0);

    // बीच में customer ने STOP भेजा
    $later->update(['opt_in_status' => 'opted_out']);
    $this->postJson("/api/v1/campaigns/{$campaign->ulid}/resume")->assertOk()->assertJsonPath('data.status', 'scheduled');
    $this->artisan('campaigns:run')->assertSuccessful();

    expect(Message::withoutTenantScope()->where('campaign_id', $campaign->id)->pluck('contact_id')->all())->toBe([$first->id])
        ->and(CampaignRecipient::withoutTenantScope()->where('contact_id', $later->id)->value('skip_reason'))->toBe('unsubscribed');
});

it('reports delivered, read, failed and replied from Meta webhooks, and auto-pauses on spam limits', function () {
    $a = cmpContact($this, 'Asha');
    $b = cmpContact($this, 'Bina');
    $c = cmpContact($this, 'Chetan');
    cmpContact($this, 'Dev');
    $campaign = cmpCampaign($this, ['rate_per_minute' => 10]);
    $this->postJson("/api/v1/campaigns/{$campaign->ulid}/schedule")->assertOk();

    // Meta ने request ली (SendWhatsAppMessage जैसा) — wamid मिला
    $wamid = [];
    foreach (Message::withoutTenantScope()->where('campaign_id', $campaign->id)->get() as $m) {
        $m->forceFill(['wa_message_id' => 'wamid.C'.$m->contact_id, 'status' => 'accepted'])->save();
        $wamid[$m->contact_id] = 'wamid.C'.$m->contact_id;
    }
    $ts = (string) now()->timestamp;
    cmpWebhook($this, [
        ['id' => $wamid[$a->id], 'status' => 'sent', 'timestamp' => $ts, 'recipient_id' => '1'],
        ['id' => $wamid[$a->id], 'status' => 'delivered', 'timestamp' => $ts, 'recipient_id' => '1'],
        ['id' => $wamid[$a->id], 'status' => 'read', 'timestamp' => $ts, 'recipient_id' => '1'],
        ['id' => $wamid[$b->id], 'status' => 'delivered', 'timestamp' => $ts, 'recipient_id' => '1'],
        ['id' => $wamid[$c->id], 'status' => 'failed', 'timestamp' => $ts, 'recipient_id' => '1', 'errors' => [['code' => 131050, 'title' => 'User has stopped marketing messages']]],
    ]);

    $show = $this->getJson("/api/v1/campaigns/{$campaign->ulid}")->assertOk();
    expect($show->json('data.stats'))->toMatchArray(['recipients' => 4, 'sent' => 2, 'delivered' => 2, 'read' => 1, 'failed' => 1])
        ->and($show->json('data.report.errors.0.code'))->toBe('131050')
        ->and($c->fresh()->marketing_opted_out_at)->not->toBeNull();   // अगली marketing campaign से अपने-आप बाहर

    $this->getJson("/api/v1/campaigns/{$campaign->ulid}/recipients?status=failed")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.contact.name', 'Chetan');

    // Asha ने जवाब दिया → replied
    $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '9001', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '15550109001', 'phone_number_id' => 'PN-CMP'],
        'contacts' => [['profile' => ['name' => 'Asha'], 'wa_id' => ltrim($a->phone, '+')]],
        'messages' => [['from' => ltrim($a->phone, '+'), 'id' => 'wamid.REPLY1', 'timestamp' => $ts, 'type' => 'text', 'text' => ['body' => 'Interested!']]],
    ]]]]]]);
    $this->call('POST', '/api/v1/webhooks/meta/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'cmp-secret')], $raw)->assertOk();
    expect($campaign->fresh()->replied_count)->toBe(1);

    // Spam rate limit → campaign रुक जाती है (आगे भेजना number को नुकसान पहुँचाता)
    $campaign->update(['status' => 'running']);
    cmpWebhook($this, [['id' => array_values($wamid)[3], 'status' => 'failed', 'timestamp' => $ts, 'recipient_id' => '1', 'errors' => [['code' => 131048, 'title' => 'Spam rate limit hit']]]]);
    expect($campaign->fresh()->status->value)->toBe('paused')
        ->and($campaign->fresh()->pause_reason)->toContain('spam');
});

it('stops when the template is no longer approved or the daily messaging limit is used up', function () {
    foreach (range(1, 3) as $i) {
        cmpContact($this, "C{$i}");
    }
    $campaign = cmpCampaign($this);

    // Daily limit: TIER_50 और 49 contacts को आज template जा चुका → सिर्फ़ 1
    $this->number->update(['messaging_limit_tier' => 'TIER_50']);
    foreach (range(1, 49) as $i) {
        $c = cmpContact($this, "Old {$i}", [], false);
        $conv = Conversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'contact_id' => $c->id, 'whatsapp_number_id' => $this->number->id, 'status' => 'open']);
        Message::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'conversation_id' => $conv->id, 'contact_id' => $c->id, 'whatsapp_number_id' => $this->number->id, 'direction' => 'outbound', 'type' => 'template', 'status' => 'delivered']);
    }
    $this->postJson("/api/v1/campaigns/{$campaign->ulid}/schedule")->assertOk();
    expect(Message::withoutTenantScope()->where('campaign_id', $campaign->id)->count())->toBe(1);

    // Meta ने template pause किया → अगली बार campaign रुकती है, resume भी नहीं होता
    $this->template->update(['status' => 'PAUSED']);
    $this->number->update(['messaging_limit_tier' => 'TIER_1K']);
    $this->artisan('campaigns:run')->assertSuccessful();
    expect($campaign->fresh()->status->value)->toBe('paused')
        ->and(Message::withoutTenantScope()->where('campaign_id', $campaign->id)->count())->toBe(1);
    $this->postJson("/api/v1/campaigns/{$campaign->ulid}/resume")->assertUnprocessable();

    $this->postJson("/api/v1/campaigns/{$campaign->ulid}/cancel")->assertOk()->assertJsonPath('data.status', 'canceled');
    expect(CampaignRecipient::withoutTenantScope()->where('campaign_id', $campaign->id)->where('skip_reason', 'canceled')->count())->toBe(2);
});

it('does not schedule a campaign that nobody is eligible for', function () {
    cmpContact($this, 'No Consent', ['opt_in_status' => 'unknown']);
    $campaign = cmpCampaign($this);
    $this->postJson("/api/v1/campaigns/{$campaign->ulid}/schedule")->assertUnprocessable()->assertJsonValidationErrors('audience');
});

it('manages contact lists and records opt-in only with consent', function () {
    $mine = cmpContact($this, 'Mine', ['opt_in_status' => 'unknown'], false);
    $stopped = cmpContact($this, 'Stopped', ['opt_in_status' => 'opted_out'], false);
    $foreign = Contact::withoutTenantScope()->create(['tenant_id' => $this->otherShop->id, 'name' => 'Foreign', 'phone' => '+919000000001']);

    $this->actingAs($this->owner, 'web');
    $list = $this->postJson('/api/v1/contact-lists', ['name' => 'Diwali leads'])->assertCreated()->json('data.id');
    $this->postJson("/api/v1/contact-lists/{$list}/members", ['contact_ids' => [$mine->ulid, $stopped->ulid, $foreign->ulid]])->assertOk()->assertJsonPath('added', 2);

    $this->postJson("/api/v1/contact-lists/{$list}/opt-in", ['status' => 'opted_in'])->assertUnprocessable()->assertJsonValidationErrors('consent');
    $this->postJson("/api/v1/contact-lists/{$list}/opt-in", ['status' => 'opted_in', 'consent' => true])->assertOk()->assertJsonPath('changed', 1);
    expect($mine->fresh()->opt_in_status->value)->toBe('opted_in')
        ->and($stopped->fresh()->opt_in_status->value)->toBe('opted_out');   // unsubscribed खुद START भेजे

    $this->getJson('/api/v1/contact-lists')->assertOk()->assertJsonPath('data.0.members_count', 2)->assertJsonPath('data.0.opted_out_count', 1);
    $this->getJson("/api/v1/contact-lists/{$list}/members")->assertOk()->assertJsonCount(2, 'data');
    $this->getJson("/api/v1/contact-lists/{$list}/members?search=Mine")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.opt_in_status', 'opted_in');
    $this->deleteJson("/api/v1/contact-lists/{$list}/members", ['contact_ids' => [$stopped->ulid]])->assertOk()->assertJsonPath('removed', 1);
});
