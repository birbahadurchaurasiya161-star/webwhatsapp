<?php

use App\Events\InboxUpdated;
use App\Models\Agent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Role;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Inbox\InboxChannels;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/', 'Accept' => 'application/json']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    [$this->owner, $this->shop] = createTenantMember('owner@ti.test', 'Shop');
    [$this->agentA] = createTenantMember('agent-a@ti.test', 'Shop', Role::AGENT, $this->shop);
    [$this->agentB] = createTenantMember('agent-b@ti.test', 'Shop', Role::AGENT, $this->shop);
    [$this->manager] = createTenantMember('manager@ti.test', 'Shop', Role::MANAGER, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@ti-other.test', 'Other');

    $account = WhatsappAccount::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'waba_id' => '7001', 'name' => 'Shop', 'access_token' => 'EAAG-x', 'status' => 'active', 'provider' => 'meta_cloud', 'connected_by' => $this->owner->id]);
    $this->number = WhatsappNumber::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'whatsapp_account_id' => $account->id, 'phone_number_id' => 'PN-TI', 'display_phone_number' => '+1 555-010-7001', 'status' => 'connected', 'is_default' => true]);

    $this->contact = Contact::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'name' => 'Ravi Kumar', 'phone' => '+919876500001', 'email' => 'ravi@example.com', 'company' => 'Ravi Traders', 'owner_user_id' => $this->owner->id]);
    $this->conv = Conversation::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'contact_id' => $this->contact->id, 'whatsapp_number_id' => $this->number->id, 'status' => 'open', 'unread_count' => 3, 'last_message_at' => now()]);
});

function tiConv($test, array $attrs = []): Conversation
{
    static $n = 10;
    $contact = Contact::withoutTenantScope()->create(['tenant_id' => $test->shop->id, 'name' => 'Customer '.$n, 'phone' => '+9198765000'.$n++]);

    return Conversation::withoutTenantScope()->create(['tenant_id' => $test->shop->id, 'contact_id' => $contact->id, 'whatsapp_number_id' => $test->number->id, 'status' => 'open', 'last_message_at' => now(), ...$attrs]);
}

it('assigns chats to agents, who then see only their own chats', function () {
    Event::fake([InboxUpdated::class]);
    $url = "/api/v1/whatsapp/conversations/{$this->conv->ulid}";

    // Agent अभी नहीं देख सकता (assigned नहीं), और assign भी नहीं कर सकता
    $this->actingAs($this->agentA, 'web')->getJson($url)->assertNotFound();
    $this->getJson('/api/v1/whatsapp/conversations')->assertOk()->assertJsonCount(0, 'data');

    freshBrowser();
    $this->actingAs($this->owner, 'web')->getJson('/api/v1/whatsapp/conversations')->assertOk()
        ->assertJsonPath('meta.abilities.assign', true)
        ->assertJsonFragment(['id' => $this->agentA->ulid, 'name' => $this->agentA->name, 'scope' => 'assigned']);
    $this->patchJson("{$url}/assignment", ['user_id' => $this->agentA->ulid])->assertOk()
        ->assertJsonPath('data.assignee.id', $this->agentA->ulid);
    expect(Agent::withoutTenantScope()->where('user_id', $this->agentA->id)->where('tenant_id', $this->shop->id)->exists())->toBeTrue();

    Event::assertDispatched(InboxUpdated::class, fn (InboxUpdated $e) => $e->type === 'conversation.assigned'
        && in_array(InboxChannels::all($this->shop->ulid), $e->channels, true)
        && in_array(InboxChannels::user($this->shop->ulid, $this->agentA->ulid), $e->channels, true));

    freshBrowser();
    $this->actingAs($this->agentA, 'web')->getJson($url)->assertOk();
    $this->getJson('/api/v1/whatsapp/conversations?assigned=me')->assertOk()->assertJsonCount(1, 'data');
    $this->patchJson("{$url}/assignment", ['user_id' => $this->agentB->ulid])->assertForbidden();

    // Manager दूसरे agent को देता है → पहले agent से छिन जाता है (उसे भी event जाता है)
    freshBrowser();
    $this->actingAs($this->manager, 'web')->patchJson("{$url}/assignment", ['user_id' => $this->agentB->ulid])->assertOk();
    Event::assertDispatched(InboxUpdated::class, fn (InboxUpdated $e) => in_array(InboxChannels::user($this->shop->ulid, $this->agentA->ulid), $e->channels, true)
        && in_array(InboxChannels::user($this->shop->ulid, $this->agentB->ulid), $e->channels, true));
    freshBrowser();
    $this->actingAs($this->agentA, 'web')->getJson($url)->assertNotFound();
    freshBrowser();
    $this->actingAs($this->agentB, 'web')->getJson($url)->assertOk();

    // दूसरे workspace का user / ऐसा user जो inbox नहीं देख सकता → assign नहीं
    freshBrowser();
    $this->actingAs($this->owner, 'web')->patchJson("{$url}/assignment", ['user_id' => $this->other->ulid])->assertUnprocessable()->assertJsonValidationErrors('user_id');
    $this->patchJson("{$url}/assignment", ['user_id' => null])->assertOk()->assertJsonPath('data.assignee', null);
});

it('filters by status (open, pending, closed), assignee, unread and search with counts', function () {
    $agent = Agent::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'user_id' => $this->agentA->id, 'display_name' => 'A']);
    tiConv($this, ['status' => 'pending', 'assigned_agent_id' => $agent->id]);
    tiConv($this, ['status' => 'closed']);
    tiConv($this, ['status' => 'resolved']);   // पुराना status → closed tab में

    $this->actingAs($this->owner, 'web');
    $res = $this->getJson('/api/v1/whatsapp/conversations')->assertOk();
    expect($res->json('meta.counts'))->toBe(['open' => 1, 'pending' => 1, 'closed' => 2])
        ->and($res->json('meta.unread_chats'))->toBe(1)
        ->and($res->json('meta.realtime.channels'))->toBe([InboxChannels::all($this->shop->ulid)]);

    $this->getJson('/api/v1/whatsapp/conversations?status=closed')->assertJsonCount(2, 'data')->assertJsonPath('data.0.status', 'closed');
    $this->getJson('/api/v1/whatsapp/conversations?status=pending')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/whatsapp/conversations?unread=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.unread_count', 3);
    $this->getJson('/api/v1/whatsapp/conversations?assigned=unassigned')->assertJsonCount(3, 'data');
    $this->getJson("/api/v1/whatsapp/conversations?assigned={$this->agentA->ulid}")->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/whatsapp/conversations?search=ravi@example')->assertJsonCount(1, 'data');

    // Status बदलना
    $url = "/api/v1/whatsapp/conversations/{$this->conv->ulid}";
    $this->patchJson($url, ['status' => 'pending'])->assertOk()->assertJsonPath('data.status', 'pending');
    $this->patchJson($url, ['status' => 'closed'])->assertOk()->assertJsonPath('data.status', 'closed');
    expect($this->conv->fresh()->resolved_at)->not->toBeNull();
    $this->patchJson($url, ['status' => 'open'])->assertOk()->assertJsonPath('data.status', 'open');
    $this->patchJson($url, ['status' => 'archived'])->assertUnprocessable();

    // Agent को channel सिर्फ़ अपना
    freshBrowser();
    $this->actingAs($this->agentA, 'web')->getJson('/api/v1/whatsapp/conversations')
        ->assertJsonPath('meta.realtime.channels', [InboxChannels::user($this->shop->ulid, $this->agentA->ulid)])
        ->assertJsonPath('meta.counts', ['open' => 0, 'pending' => 1, 'closed' => 0])
        ->assertJsonPath('meta.agents', []);
});

it('resets unread count when a chat is opened and tells other screens', function () {
    Event::fake([InboxUpdated::class]);

    $this->actingAs($this->owner, 'web')->getJson("/api/v1/whatsapp/conversations/{$this->conv->ulid}")->assertOk();

    expect($this->conv->fresh()->unread_count)->toBe(0);
    Event::assertDispatched(InboxUpdated::class, fn (InboxUpdated $e) => $e->type === 'conversation.read' && $e->conversationId === $this->conv->ulid);
});

it('keeps internal notes inside the team', function () {
    Event::fake([InboxUpdated::class]);
    $agent = Agent::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'user_id' => $this->agentA->id, 'display_name' => 'A']);
    $this->conv->forceFill(['assigned_agent_id' => $agent->id])->save();
    $url = "/api/v1/whatsapp/conversations/{$this->conv->ulid}/notes";

    $this->actingAs($this->owner, 'web')->postJson($url, ['body' => 'VIP customer, offer free delivery.'])->assertCreated();
    freshBrowser();
    $this->actingAs($this->agentA, 'web')->postJson($url, ['body' => 'Called him, will pay tomorrow.'])->assertCreated();
    $notes = $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->json('data');
    expect($notes[0]['author']['name'])->toBe($this->agentA->name);

    // Agent owner का note नहीं हटा सकता, अपना हटा सकता है
    $ownerNote = collect($notes)->firstWhere('author.id', $this->owner->ulid);
    $this->deleteJson("{$url}/{$ownerNote['id']}")->assertForbidden();
    $this->deleteJson("{$url}/{$notes[0]['id']}")->assertOk();

    // जिसे chat नहीं दिखती, उसे notes भी नहीं
    freshBrowser();
    $this->actingAs($this->agentB, 'web')->getJson($url)->assertNotFound();
    $this->postJson($url, ['body' => 'x'])->assertNotFound();
    freshBrowser();
    $this->actingAs($this->other, 'web')->getJson($url)->assertNotFound();

    expect(ConversationNote::withoutTenantScope()->count())->toBe(1)
        ->and(Message::withoutTenantScope()->count())->toBe(0);   // customer को कुछ नहीं गया
    Event::assertDispatched(InboxUpdated::class, fn (InboxUpdated $e) => $e->type === 'note.added' && ! array_key_exists('body', $e->broadcastWith()));
});

it('shows the customer profile only as far as the user may see the contact', function () {
    Lead::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'contact_id' => $this->contact->id, 'name' => 'Ravi 2BHK', 'status' => 'new', 'assigned_user_id' => $this->owner->id, 'created_by' => $this->owner->id]);
    $agent = Agent::withoutTenantScope()->create(['tenant_id' => $this->shop->id, 'user_id' => $this->agentA->id, 'display_name' => 'A']);
    $this->conv->forceFill(['assigned_agent_id' => $agent->id])->save();
    $url = "/api/v1/whatsapp/conversations/{$this->conv->ulid}";

    $this->actingAs($this->owner, 'web')->getJson($url)->assertOk()
        ->assertJsonPath('data.profile.can_view_contact', true)
        ->assertJsonPath('data.profile.email', 'ravi@example.com')
        ->assertJsonPath('data.profile.company', 'Ravi Traders')
        ->assertJsonPath('data.profile.leads.0.name', 'Ravi 2BHK')
        ->assertJsonPath('data.profile.conversations', 1);

    // Agent: contact उसका नहीं (contacts.view सिर्फ़ अपने) → सिर्फ़ नाम / नंबर
    freshBrowser();
    $this->actingAs($this->agentA, 'web')->getJson($url)->assertOk()
        ->assertJsonPath('data.profile.can_view_contact', false)
        ->assertJsonPath('data.profile.phone', '+919876500001')
        ->assertJsonPath('data.profile.email', null)
        ->assertJsonPath('data.profile.leads', []);
});

it('authorizes real-time channels by workspace membership and permission', function () {
    $t = $this->shop->ulid;

    expect(InboxChannels::authorize($this->owner, $t))->toBeTrue()
        ->and(InboxChannels::authorize($this->manager, $t))->toBeTrue()
        ->and(InboxChannels::authorize($this->agentA, $t))->toBeFalse()                       // सब chats वाला channel नहीं
        ->and(InboxChannels::authorize($this->agentA, $t, $this->agentA->ulid))->toBeTrue()   // अपना channel
        ->and(InboxChannels::authorize($this->agentA, $t, $this->agentB->ulid))->toBeFalse()  // दूसरे का नहीं
        ->and(InboxChannels::authorize($this->other, $t))->toBeFalse()                        // दूसरा workspace
        ->and(InboxChannels::authorize($this->other, $t, $this->other->ulid))->toBeFalse()
        ->and(InboxChannels::authorize($this->owner, 'not-a-tenant'))->toBeFalse();

    // Channel auth route login माँगता है
    $this->postJson('/api/v1/broadcasting/auth', ['channel_name' => "private-inbox.{$t}.all", 'socket_id' => '1.1'])->assertUnauthorized();
});

it('broadcasts outgoing messages without message text', function () {
    Event::fake([InboxUpdated::class]);
    $this->conv->forceFill(['last_inbound_at' => now(), 'window_expires_at' => now()->addDay()])->save();
    config(['services.meta.app_id' => '111', 'services.meta.app_secret' => 's', 'queue.default' => 'null']);

    $this->actingAs($this->owner, 'web')->postJson("/api/v1/whatsapp/conversations/{$this->conv->ulid}/messages", ['text' => 'Secret price is 50 lakh'])->assertAccepted();

    Event::assertDispatched(InboxUpdated::class, function (InboxUpdated $e) {
        $payload = json_encode($e->broadcastWith());

        return $e->type === 'message.sent' && ! str_contains((string) $payload, 'Secret') && $e->broadcastAs() === 'inbox.updated';
    });
});
