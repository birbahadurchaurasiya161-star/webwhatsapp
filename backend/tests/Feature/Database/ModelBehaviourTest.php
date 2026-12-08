<?php

use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Role;
use App\Models\Team;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('gives public models a ULID while keeping a numeric primary key', function () {
    $contact = Contact::factory()->create();

    expect($contact->id)->toBeInt()
        ->and($contact->ulid)->toHaveLength(26)
        ->and($contact->getRouteKeyName())->toBe('ulid');
});

it('creates the seven default lead sources for every new tenant', function () {
    $tenant = Tenant::factory()->create();

    expect($tenant->leadSources()->pluck('slug')->all())
        ->toEqualCanonicalizing(['website', 'facebook', 'instagram', 'whatsapp', 'google-ads', 'youtube', 'manual']);
});

it('stores WhatsApp access tokens encrypted and never exposes them', function () {
    $account = WhatsappAccount::factory()->create(['access_token' => 'EAAG-secret-token']);

    $raw = DB::table('whatsapp_accounts')->where('id', $account->id)->value('access_token');

    expect($raw)->not->toContain('EAAG-secret-token')                       // DB में encrypted
        ->and($account->fresh()->access_token)->toBe('EAAG-secret-token')    // model में decrypt
        ->and($account->toArray())->not->toHaveKey('access_token');          // JSON में hidden
});

it('stores integration credentials encrypted and hidden', function () {
    $tenant = Tenant::factory()->create();
    $integration = Integration::create([
        'tenant_id' => $tenant->id, 'provider' => 'shopify', 'name' => 'Store',
        'credentials' => ['api_key' => 'shpat_secret'],
    ]);

    expect(DB::table('integrations')->where('id', $integration->id)->value('credentials'))->not->toContain('shpat_secret')
        ->and($integration->fresh()->credentials)->toBe(['api_key' => 'shpat_secret'])
        ->and($integration->toArray())->not->toHaveKey('credentials');
});

it('links conversation, contact, number, account and messages', function () {
    $conversation = Conversation::factory()->create();
    Message::factory()->count(3)->create(['conversation_id' => $conversation->id]);

    $conversation->load('contact', 'whatsappNumber.account', 'messages');

    expect($conversation->messages)->toHaveCount(3)
        ->and($conversation->contact->tenant_id)->toBe($conversation->tenant_id)
        ->and($conversation->whatsappNumber->account->tenant_id)->toBe($conversation->tenant_id)
        ->and($conversation->status)->toBe(ConversationStatus::Open)
        ->and($conversation->messages->first()->direction)->toBe(MessageDirection::Inbound);
});

it('rejects a duplicate WhatsApp message id (webhook idempotency)', function () {
    $message = Message::factory()->create();

    expect(fn () => Message::factory()->create([
        'conversation_id' => $message->conversation_id,
        'wa_message_id' => $message->wa_message_id,
    ]))->toThrow(QueryException::class);
});

it('finds a tenant from the webhook phone_number_id', function () {
    $number = WhatsappNumber::factory()->create();

    expect(WhatsappNumber::findByPhoneNumberId($number->phone_number_id)?->tenant_id)->toBe($number->tenant_id)
        ->and(WhatsappNumber::findByPhoneNumberId('does-not-exist'))->toBeNull();
});

it('tracks the 24-hour service window', function () {
    $open = Conversation::factory()->create(['window_expires_at' => now()->addHours(5)]);
    $closed = Conversation::factory()->create(['window_expires_at' => now()->subMinute()]);

    expect($open->isWithinServiceWindow())->toBeTrue()
        ->and($closed->isWithinServiceWindow())->toBeFalse();
});

it('connects agents and teams many-to-many', function () {
    $tenant = Tenant::factory()->create();
    $agent = Agent::factory()->create(['tenant_id' => $tenant->id]);
    $sales = Team::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Sales']);
    $support = Team::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Support']);

    $agent->teams()->attach([$sales->id, $support->id]);

    expect($agent->teams()->pluck('name')->all())->toEqualCanonicalizing(['Sales', 'Support'])
        ->and($sales->agents()->first()->is($agent))->toBeTrue();
});

it('links users to tenants with a role and resolves system plus custom roles', function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $tenant = Tenant::factory()->create();
    $other = Tenant::factory()->create();
    $user = User::factory()->create();

    $tenant->memberships()->create(['user_id' => $user->id, 'role_id' => Role::system(Role::MANAGER)->id, 'status' => 'active']);
    Role::create(['tenant_id' => $tenant->id, 'name' => 'Sales Lead', 'slug' => 'sales-lead']);
    Role::create(['tenant_id' => $other->id, 'name' => 'Other', 'slug' => 'other']);

    expect($user->tenants()->pluck('tenants.id')->all())->toBe([$tenant->id])
        ->and($user->roleIn($tenant)->slug)->toBe('manager')
        ->and($user->roleIn($tenant)->hasPermission('campaigns.send'))->toBeTrue()
        ->and($user->roleIn($tenant)->hasPermission('billing.manage'))->toBeFalse()
        ->and($user->isActiveMemberOf($other))->toBeFalse()
        ->and(Role::availableTo($tenant)->pluck('slug')->all())
        ->toEqualCanonicalizing(['owner', 'admin', 'manager', 'agent', 'sales-lead']);
});

it('protects super admin and tenant switching from mass assignment', function () {
    $user = User::factory()->create();

    expect(fn () => $user->fill(['is_super_admin' => true]))->toThrow(MassAssignmentException::class)
        ->and(fn () => $user->fill(['current_tenant_id' => 1]))->toThrow(MassAssignmentException::class);
});

it('keeps audit logs append-only', function () {
    $log = AuditLog::create(['event' => 'login.success']);

    expect(fn () => $log->update(['event' => 'tampered']))->toThrow(LogicException::class)
        ->and(fn () => $log->delete())->toThrow(LogicException::class);
});

it('creates a lead without a contact (linked later on convert)', function () {
    $lead = Lead::factory()->create();

    expect($lead->contact_id)->toBeNull()
        ->and($lead->name)->not->toBeEmpty()
        ->and($lead->phone)->toStartWith('+91')
        ->and($lead->ulid)->toHaveLength(26);
});
