<?php

use App\Enums\BillingCycle;
use App\Enums\SubscriptionStatus;
use App\Enums\TaskStatus;
use App\Enums\TenantUserStatus;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Task;
use App\Models\TeamInvitation;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\TeamInvitationNotification;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SubscriptionPlanSeeder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/** Invite भेजो और email वाले link से plain token निकालो (DB में सिर्फ़ hash है) */
function inviteToken(string $email): string
{
    $token = null;
    Notification::assertSentOnDemand(TeamInvitationNotification::class, function (TeamInvitationNotification $n, array $channels, AnonymousNotifiable $notifiable) use ($email, &$token) {
        if ($notifiable->routes['mail'] === $email) {
            $token = basename($n->invite['url']);

            return true;
        }

        return false;
    });

    return $token;
}

function customRole($tenant, string $name, array $permissions): Role
{
    $role = new Role(['name' => $name, 'slug' => str($name)->slug()->value(), 'is_system' => false]);
    $role->tenant_id = $tenant->id;
    $role->save();
    $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));

    return $role;
}

function membershipOf(User $user, $tenant): TenantUser
{
    return TenantUser::where('tenant_id', $tenant->id)->where('user_id', $user->id)->firstOrFail();
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    Notification::fake();

    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->admin] = createTenantMember('admin@shop.test', 'Shop', Role::ADMIN, $this->shop);
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');

    $this->agentRole = Role::system(Role::AGENT);
    $this->adminRole = Role::system(Role::ADMIN);
});

it('lists members, pending invites and assignable roles for the current workspace only', function () {
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/team/invitations', ['email' => 'new@shop.test', 'role_id' => $this->agentRole->id])->assertCreated();

    $res = $this->getJson('/api/v1/team')->assertOk();

    expect(collect($res->json('data.members'))->pluck('email')->all())->toBe(['owner@shop.test', 'admin@shop.test', 'agent@shop.test'])
        ->and($res->json('data.members.0'))->toMatchArray(['is_owner' => true, 'is_me' => true, 'status' => 'active'])
        ->and($res->json('data.invitations.0.email'))->toBe('new@shop.test')
        ->and(collect($res->json('meta.assignable_roles'))->pluck('slug')->all())->toBe(['admin', 'manager', 'agent'])  // owner कभी नहीं
        ->and($res->json('meta.abilities'))->toBe(['invite' => true, 'update' => true, 'remove' => true, 'manage_roles' => true]);

    // Agent: members.view नहीं → 403
    freshBrowser();
    $this->actingAs($this->agent, 'web')->getJson('/api/v1/team')->assertForbidden();
});

it('invites an employee with a hashed, queued, single-use token', function () {
    $this->actingAs($this->owner, 'web')
        ->postJson('/api/v1/team/invitations', ['email' => ' Priya@Example.COM ', 'name' => 'Priya', 'role_id' => $this->agentRole->id])
        ->assertCreated()
        ->assertJsonPath('data.email', 'priya@example.com')
        ->assertJsonMissingPath('data.token_hash');

    $token = inviteToken('priya@example.com');
    $invite = TeamInvitation::withoutTenantScope()->firstOrFail();

    expect(strlen($token))->toBe(64)
        ->and($invite->token_hash)->toBe(hash('sha256', $token))          // plain token DB में नहीं
        ->and($invite->tenant_id)->toBe($this->shop->id)
        ->and($invite->expires_at->isFuture())->toBeTrue();

    // Duplicate pending invite और पहले से member → 422
    $this->postJson('/api/v1/team/invitations', ['email' => 'priya@example.com', 'role_id' => $this->agentRole->id])->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->postJson('/api/v1/team/invitations', ['email' => 'agent@shop.test', 'role_id' => $this->agentRole->id])->assertUnprocessable()->assertJsonValidationErrors('email');

    // Owner role कभी नहीं, दूसरे business का custom role भी नहीं
    $foreign = customRole($this->otherShop, 'Spy', ['contacts.view']);
    $this->postJson('/api/v1/team/invitations', ['email' => 'x@example.com', 'role_id' => Role::system(Role::OWNER)->id])->assertUnprocessable()->assertJsonValidationErrors('role_id');
    $this->postJson('/api/v1/team/invitations', ['email' => 'x@example.com', 'role_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors('role_id');

    // Agent: members.invite नहीं
    freshBrowser();
    $this->actingAs($this->agent, 'web')->postJson('/api/v1/team/invitations', ['email' => 'y@example.com', 'role_id' => $this->agentRole->id])->assertForbidden();
});

it('lets a new person accept an invite by creating an account', function () {
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/team/invitations', ['email' => 'priya@example.com', 'role_id' => $this->agentRole->id]);
    $token = inviteToken('priya@example.com');
    freshBrowser();
    auth()->guard('web')->logout();

    $this->getJson("/api/v1/invitations/{$token}")->assertOk()
        ->assertJsonPath('data.business', 'Shop')
        ->assertJsonPath('data.role', 'Agent')
        ->assertJsonPath('data.account_exists', false);

    $this->postJson("/api/v1/invitations/{$token}/accept", ['name' => 'Priya', 'password' => 'Secret@123', 'password_confirmation' => 'nope'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');

    $this->postJson("/api/v1/invitations/{$token}/accept", ['name' => 'Priya', 'password' => 'Secret@123', 'password_confirmation' => 'Secret@123'])
        ->assertOk()
        ->assertJsonPath('role', 'agent')
        ->assertJsonPath('tenant.name', 'Shop');

    $priya = User::where('email', 'priya@example.com')->firstOrFail();
    expect($priya->hasVerifiedEmail())->toBeTrue()
        ->and(membershipOf($priya, $this->shop)->status)->toBe(TenantUserStatus::Active)
        ->and($priya->current_tenant_id)->toBe($this->shop->id);

    // Logged in — workspace खुल जाता है
    $this->getJson('/api/v1/contacts')->assertOk();

    // वही link दोबारा → 410; गलत token → 404
    freshBrowser();
    $this->getJson("/api/v1/invitations/{$token}")->assertStatus(410);
    $this->getJson('/api/v1/invitations/'.str_repeat('a', 64))->assertNotFound();
});

it('requires existing accounts to log in as the invited email before joining', function () {
    [$ravi] = createTenantMember('ravi@elsewhere.test', 'Elsewhere');
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/team/invitations', ['email' => 'ravi@elsewhere.test', 'role_id' => $this->agentRole->id]);
    $token = inviteToken('ravi@elsewhere.test');
    freshBrowser();
    auth()->guard('web')->logout();

    // Guest → login करो (password से किसी और का account नहीं बनता)
    $this->postJson("/api/v1/invitations/{$token}/accept", ['name' => 'X', 'password' => 'Secret@123', 'password_confirmation' => 'Secret@123'])
        ->assertStatus(409)->assertJsonPath('code', 'login_required');

    // दूसरे account से login → 409
    $this->actingAs($this->agent, 'web')->postJson("/api/v1/invitations/{$token}/accept")->assertStatus(409)->assertJsonPath('code', 'wrong_account');
    expect(TenantUser::where('user_id', $this->agent->id)->count())->toBe(1);

    // सही account → join
    freshBrowser();
    $this->actingAs($ravi, 'web')->postJson("/api/v1/invitations/{$token}/accept")->assertOk()->assertJsonPath('tenant.name', 'Shop');
    expect(membershipOf($ravi, $this->shop)->role_id)->toBe($this->agentRole->id)
        ->and(TenantUser::where('user_id', $ravi->id)->count())->toBe(2);   // पुराना workspace भी बना रहता है
});

it('rejects expired invitations and allows resend with a fresh token', function () {
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/team/invitations', ['email' => 'late@example.com', 'role_id' => $this->agentRole->id]);
    $old = inviteToken('late@example.com');
    $invite = TeamInvitation::withoutTenantScope()->firstOrFail();

    $this->travel(8)->days();
    $this->getJson("/api/v1/invitations/{$old}")->assertStatus(410);

    $this->postJson("/api/v1/team/invitations/{$invite->ulid}/resend")->assertOk();
    $fresh = TeamInvitation::withoutTenantScope()->firstOrFail();
    expect($fresh->token_hash)->not->toBe(hash('sha256', $old))
        ->and($fresh->expires_at->isFuture())->toBeTrue();
    $this->getJson("/api/v1/invitations/{$old}")->assertNotFound();   // पुराना link बेकार

    // Cancel; दूसरे business का owner इसे छू भी नहीं सकता
    freshBrowser();
    $this->actingAs($this->other, 'web')->deleteJson("/api/v1/team/invitations/{$invite->ulid}")->assertNotFound();
    freshBrowser();
    $this->actingAs($this->owner, 'web')->deleteJson("/api/v1/team/invitations/{$invite->ulid}")->assertOk();
    expect(TeamInvitation::withoutTenantScope()->count())->toBe(0);
});

it('changes roles and deactivates members, which blocks their access', function () {
    $this->actingAs($this->owner, 'web');
    $manager = Role::system(Role::MANAGER);

    $this->patchJson("/api/v1/team/members/{$this->agent->ulid}", ['role_id' => $manager->id])->assertOk()->assertJsonPath('data.role.slug', 'manager');
    $this->patchJson("/api/v1/team/members/{$this->agent->ulid}", ['status' => 'suspended'])->assertOk()->assertJsonPath('data.status', 'suspended');

    // Suspended member workspace नहीं खोल सकता
    freshBrowser();
    $this->actingAs($this->agent, 'web')->getJson('/api/v1/contacts', ['X-Tenant' => $this->shop->ulid])->assertForbidden();

    freshBrowser();
    $this->actingAs($this->owner, 'web')->patchJson("/api/v1/team/members/{$this->agent->ulid}", ['status' => 'active'])->assertOk()->assertJsonPath('message', 'Member activated.');
    freshBrowser();
    $this->actingAs($this->agent, 'web')->getJson('/api/v1/contacts', ['X-Tenant' => $this->shop->ulid])->assertOk();
});

it('protects the owner, yourself and prevents privilege escalation', function () {
    $this->actingAs($this->admin, 'web');

    // Owner को कोई नहीं छू सकता; खुद की membership नहीं
    $this->patchJson("/api/v1/team/members/{$this->owner->ulid}", ['status' => 'suspended'])->assertForbidden();
    $this->deleteJson("/api/v1/team/members/{$this->owner->ulid}")->assertForbidden();
    $this->patchJson("/api/v1/team/members/{$this->admin->ulid}", ['role_id' => $this->agentRole->id])->assertForbidden();
    $this->patchJson("/api/v1/team/members/{$this->agent->ulid}", ['role_id' => Role::system(Role::OWNER)->id])->assertUnprocessable();
    $this->patchJson("/api/v1/team/members/{$this->agent->ulid}", ['status' => 'invited'])->assertUnprocessable();

    // दूसरे business का member → 404
    $this->patchJson("/api/v1/team/members/{$this->other->ulid}", ['status' => 'suspended'])->assertNotFound();

    // "Recruiter" सिर्फ़ invite कर सकता है — अपने से बड़ा role (Agent/Admin) नहीं दे सकता
    $recruiterRole = customRole($this->shop, 'Recruiter', ['members.view', 'members.invite', 'contacts.view']);
    [$rita] = createTenantMember('rita@shop.test', 'Shop', Role::AGENT, $this->shop);
    membershipOf($rita, $this->shop)->update(['role_id' => $recruiterRole->id]);

    freshBrowser();
    $this->actingAs($rita, 'web');
    $this->postJson('/api/v1/team/invitations', ['email' => 'a@example.com', 'role_id' => $this->adminRole->id])->assertForbidden();
    $this->postJson('/api/v1/team/invitations', ['email' => 'a@example.com', 'role_id' => $this->agentRole->id])->assertForbidden();
    $this->postJson('/api/v1/team/invitations', ['email' => 'a@example.com', 'role_id' => $recruiterRole->id])->assertCreated();
    expect(collect($this->getJson('/api/v1/team')->json('meta.assignable_roles'))->pluck('slug')->all())->toBe(['recruiter']);

    expect(membershipOf($this->owner, $this->shop)->status)->toBe(TenantUserStatus::Active);
});

it('removes a member and unassigns their open work', function () {
    $lead = Lead::factory()->create(['tenant_id' => $this->shop->id, 'assigned_user_id' => $this->agent->id]);
    $contact = Contact::factory()->create(['tenant_id' => $this->shop->id, 'owner_user_id' => $this->agent->id]);
    $open = Task::factory()->create(['tenant_id' => $this->shop->id, 'assigned_user_id' => $this->agent->id, 'status' => TaskStatus::Pending]);
    $done = Task::factory()->create(['tenant_id' => $this->shop->id, 'assigned_user_id' => $this->agent->id, 'status' => TaskStatus::Completed]);
    // दूसरे business में उसी user id का data — छुआ नहीं जाना चाहिए
    $foreignLead = Lead::factory()->create(['tenant_id' => $this->otherShop->id, 'assigned_user_id' => $this->agent->id]);

    $this->actingAs($this->owner, 'web')->deleteJson("/api/v1/team/members/{$this->agent->ulid}")->assertOk();

    expect(TenantUser::where('tenant_id', $this->shop->id)->where('user_id', $this->agent->id)->exists())->toBeFalse()
        ->and(User::find($this->agent->id))->not->toBeNull()
        ->and(Lead::withoutTenantScope()->find($lead->id)->assigned_user_id)->toBeNull()
        ->and(Contact::withoutTenantScope()->find($contact->id)->owner_user_id)->toBeNull()
        ->and(Task::withoutTenantScope()->find($open->id)->assigned_user_id)->toBeNull()
        ->and(Task::withoutTenantScope()->find($done->id)->assigned_user_id)->toBe($this->agent->id)
        ->and(Lead::withoutTenantScope()->find($foreignLead->id)->assigned_user_id)->toBe($this->agent->id);

    // Agent अब workspace नहीं खोल सकता
    freshBrowser();
    $this->actingAs($this->agent, 'web')->getJson('/api/v1/contacts', ['X-Tenant' => $this->shop->ulid])->assertForbidden();
});

it('manages custom roles with a permission matrix', function () {
    $this->actingAs($this->owner, 'web');

    $res = $this->getJson('/api/v1/team/roles')->assertOk();
    $contacts = collect($res->json('meta.groups'))->firstWhere('group', 'contacts');
    expect(array_keys($contacts['columns']))->toBe(['view', 'create', 'edit', 'delete', 'export'])
        ->and($contacts['columns']['edit']['name'])->toBe('contacts.update')
        ->and(collect($contacts['more'])->pluck('name')->all())->toContain('contacts.view_all', 'contacts.assign')
        ->and(collect($res->json('data'))->pluck('slug')->all())->toBe(['owner', 'admin', 'manager', 'agent']);

    $id = $this->postJson('/api/v1/team/roles', ['name' => 'Telecaller', 'permissions' => ['leads.view', 'leads.update']])
        ->assertCreated()->assertJsonPath('data.slug', 'telecaller')->json('data.id');
    $this->postJson('/api/v1/team/roles', ['name' => 'Telecaller', 'permissions' => ['leads.view']])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/team/roles', ['name' => 'Admin', 'permissions' => ['leads.view']])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/team/roles', ['name' => 'Hacker', 'permissions' => ['root.everything']])->assertUnprocessable();

    $this->putJson("/api/v1/team/roles/{$id}", ['name' => 'Tele Caller', 'permissions' => ['leads.view', 'leads.export']])->assertOk();
    expect(Role::find($id)->permissions()->pluck('name')->sort()->values()->all())->toBe(['leads.export', 'leads.view']);

    // System role नहीं बदलता; दूसरे business का role → 404
    $this->putJson("/api/v1/team/roles/{$this->agentRole->id}", ['name' => 'X', 'permissions' => ['leads.view']])->assertForbidden();
    $foreign = customRole($this->otherShop, 'Spy', ['contacts.view']);
    $this->putJson("/api/v1/team/roles/{$foreign->id}", ['name' => 'Mine', 'permissions' => ['leads.view']])->assertNotFound();
    $this->deleteJson("/api/v1/team/roles/{$foreign->id}")->assertNotFound();

    // इस्तेमाल में role नहीं मिटता
    $this->patchJson("/api/v1/team/members/{$this->agent->ulid}", ['role_id' => $id])->assertOk();
    $this->deleteJson("/api/v1/team/roles/{$id}")->assertUnprocessable();
    $this->patchJson("/api/v1/team/members/{$this->agent->ulid}", ['role_id' => $this->agentRole->id])->assertOk();
    $this->deleteJson("/api/v1/team/roles/{$id}")->assertOk();
    expect(Role::find($id))->toBeNull();

    // Admin: billing.manage खुद के पास नहीं → role में भी नहीं डाल सकता; Agent roles manage नहीं कर सकता
    freshBrowser();
    $this->actingAs($this->admin, 'web')->postJson('/api/v1/team/roles', ['name' => 'Accounts', 'permissions' => ['billing.manage']])->assertForbidden();
    freshBrowser();
    $this->actingAs($this->agent, 'web')->postJson('/api/v1/team/roles', ['name' => 'Mine', 'permissions' => ['leads.view']])->assertForbidden();
});

it('does not let a role manager edit their own role', function () {
    $hr = customRole($this->shop, 'HR', ['members.view', 'roles.manage', 'leads.view']);
    membershipOf($this->agent, $this->shop)->update(['role_id' => $hr->id]);

    $this->actingAs($this->agent, 'web')->putJson("/api/v1/team/roles/{$hr->id}", ['name' => 'HR', 'permissions' => ['leads.view']])->assertForbidden();
});

it('shows users only the leads and contacts they own unless they can view all', function () {
    $mineLead = Lead::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'Mine', 'assigned_user_id' => $this->agent->id]);
    $createdLead = Lead::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'Created', 'created_by' => $this->agent->id]);
    $otherLead = Lead::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'Theirs', 'assigned_user_id' => $this->admin->id]);
    $mineContact = Contact::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'My Client', 'owner_user_id' => $this->agent->id]);
    $otherContact = Contact::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'Their Client', 'owner_user_id' => $this->admin->id]);

    $this->actingAs($this->agent, 'web');
    expect(collect($this->getJson('/api/v1/leads')->json('data'))->pluck('name')->sort()->values()->all())->toBe(['Created', 'Mine'])
        ->and(collect($this->getJson('/api/v1/contacts')->json('data'))->pluck('name')->all())->toBe(['My Client']);

    $this->getJson("/api/v1/leads/{$otherLead->ulid}")->assertNotFound();
    $this->patchJson("/api/v1/leads/{$otherLead->ulid}", ['name' => 'x'])->assertNotFound();
    $this->getJson("/api/v1/contacts/{$otherContact->ulid}")->assertNotFound();
    $this->getJson("/api/v1/contacts/{$mineContact->ulid}")->assertOk();
    $this->getJson("/api/v1/leads/{$createdLead->ulid}")->assertOk();

    // Owner सब देखता है
    freshBrowser();
    $this->actingAs($this->owner, 'web');
    expect(count($this->getJson('/api/v1/leads')->json('data')))->toBe(3)
        ->and(count($this->getJson('/api/v1/contacts')->json('data')))->toBe(2);

    // Custom role को "View all" देने पर वही user सब देखता है
    $viewer = customRole($this->shop, 'Viewer', ['leads.view', 'leads.view_all', 'contacts.view']);
    membershipOf($this->agent, $this->shop)->update(['role_id' => $viewer->id]);
    freshBrowser();
    $this->actingAs($this->agent, 'web');
    expect(count($this->getJson('/api/v1/leads')->json('data')))->toBe(3)
        ->and(count($this->getJson('/api/v1/contacts')->json('data')))->toBe(1);
});

it('assigns contacts to team members only with contacts.assign', function () {
    $this->actingAs($this->agent, 'web');

    // Agent का बनाया contact अपने-आप उसका
    $id = $this->postJson('/api/v1/contacts', ['name' => 'Walk In', 'phone' => '+919800000001'])
        ->assertCreated()->assertJsonPath('data.owner.name', $this->agent->name)->json('data.id');
    $this->postJson('/api/v1/contacts', ['name' => 'X', 'phone' => '+919800000002', 'owner_id' => $this->admin->ulid])->assertForbidden();
    $this->patchJson("/api/v1/contacts/{$id}", ['owner_id' => $this->admin->ulid])->assertForbidden();

    // Owner: किसी भी member को; दूसरे business के user को नहीं
    freshBrowser();
    $this->actingAs($this->owner, 'web');
    $this->patchJson("/api/v1/contacts/{$id}", ['owner_id' => $this->other->ulid])->assertUnprocessable()->assertJsonValidationErrors('owner_id');
    $this->patchJson("/api/v1/contacts/{$id}", ['owner_id' => $this->admin->ulid])->assertOk()->assertJsonPath('data.owner.name', $this->admin->name);
    expect(collect($this->getJson('/api/v1/contacts?owner='.$this->admin->ulid)->json('data'))->pluck('id')->all())->toBe([$id])
        ->and($this->getJson('/api/v1/contacts?owner=none')->json('data'))->toBe([]);

    // History में नाम
    $change = collect($this->getJson("/api/v1/contacts/{$id}/activities")->json('data'))->firstWhere('type', 'updated');
    expect($change['changes']['owner'])->toEqual(['old' => $this->agent->name, 'new' => $this->admin->name]);

    // अब agent को वो contact नहीं दिखता
    freshBrowser();
    $this->actingAs($this->agent, 'web')->getJson("/api/v1/contacts/{$id}")->assertNotFound();
});

it('enforces the plan seat limit on invites', function () {
    $this->seed(SubscriptionPlanSeeder::class);
    $plan = SubscriptionPlan::where('slug', 'starter')->firstOrFail();   // max_users = 3
    Subscription::create([
        'tenant_id' => $this->shop->id, 'subscription_plan_id' => $plan->id, 'status' => SubscriptionStatus::Active,
        'billing_cycle' => BillingCycle::Monthly, 'amount' => $plan->price_monthly, 'currency' => 'INR',
    ]);

    // पहले से 3 active members (owner, admin, agent)
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/team/invitations', ['email' => 'four@example.com', 'role_id' => $this->agentRole->id])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
    expect($this->getJson('/api/v1/team')->json('meta.seats'))->toBe(['used' => 3, 'limit' => 3]);
});
