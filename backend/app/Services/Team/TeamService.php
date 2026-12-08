<?php

namespace App\Services\Team;

use App\Enums\TaskStatus;
use App\Enums\TenantUserStatus;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Role;
use App\Models\Task;
use App\Models\TeamInvitation;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\TeamInvitationNotification;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Team Management का सारा business logic — controllers सिर्फ़ validation + response।
 *
 * सुरक्षा नियम (हर action पर):
 *  1. Owner membership को कोई नहीं बदल/हटा सकता (workspace बिना मालिक के न रहे)।
 *  2. कोई अपनी ही membership नहीं बदल सकता (खुद को suspend / role बदलकर lock-out या escalation नहीं)।
 *  3. Privilege escalation नहीं: जिस role में ऐसी permission है जो आपके पास नहीं, वो role आप किसी को नहीं दे सकते।
 *     (Manager → किसी को Admin नहीं बना सकता।) Owner role तो API से कभी नहीं दिया जाता।
 *  4. सब कुछ current tenant के अंदर — membership, role, invite।
 */
class TeamService
{
    /** Scoped service — हर बार container से (लंबे चलने वाले worker में पुराना cache न रहे) */
    private function permissions(): TenantPermissions
    {
        return app(TenantPermissions::class);
    }

    // ───────────────────────── Invites ─────────────────────────

    /** @param  array{email: string, name?: ?string, role_id: int}  $data */
    public function invite(Tenant $tenant, array $data, User $by): TeamInvitation
    {
        $role = $this->grantableRole($tenant, $data['role_id'], $by);
        $email = strtolower(trim($data['email']));

        $alreadyMember = TenantUser::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereHas('user', fn ($q) => $q->where('email', $email))
            ->exists();
        if ($alreadyMember) {
            throw ValidationException::withMessages(['email' => 'This person is already a member of your workspace.']);
        }

        if (TeamInvitation::query()->pending()->where('email', $email)->where('expires_at', '>', now())->exists()) {
            throw ValidationException::withMessages(['email' => 'An invitation has already been sent to this email. Use "Resend" instead.']);
        }

        $this->assertSeatAvailable($tenant);

        return DB::transaction(function () use ($tenant, $data, $email, $role, $by): TeamInvitation {
            // पुराने expired invites हटाओ — list साफ़ रहे
            TeamInvitation::query()->pending()->where('email', $email)->delete();

            $invitation = new TeamInvitation([
                'email' => $email,
                'name' => $data['name'] ?? null,
                'role_id' => $role->getKey(),
                'invited_by' => $by->getKey(),
            ]);
            $invitation->tenant_id = $tenant->getKey();
            $token = $invitation->issueToken();
            $invitation->last_sent_at = now();
            $invitation->save();

            $this->send($invitation, $token, $tenant, $role, $by);

            return $invitation;
        });
    }

    /** नया token + नई expiry (पुराना link बेकार) */
    public function resend(Tenant $tenant, TeamInvitation $invitation, User $by): TeamInvitation
    {
        if (! $invitation->isPending()) {
            throw ValidationException::withMessages(['invitation' => 'This invitation has already been accepted.']);
        }
        if ($invitation->last_sent_at?->gt(now()->subMinute())) {
            throw ValidationException::withMessages(['invitation' => 'Please wait a minute before resending.']);
        }

        return DB::transaction(function () use ($tenant, $invitation, $by): TeamInvitation {
            $token = $invitation->issueToken();
            $invitation->last_sent_at = now();
            $invitation->save();

            $this->send($invitation, $token, $tenant, $invitation->role, $by);

            return $invitation;
        });
    }

    private function send(TeamInvitation $invitation, string $token, Tenant $tenant, Role $role, User $by): void
    {
        Notification::route('mail', $invitation->email)
            ->notify(new TeamInvitationNotification($invitation, $token, $tenant->name, $role->name, $by->name));
    }

    /**
     * Invite link से join। User का email = invite का email होना ज़रूरी (controller जाँचता है)।
     * Invite के बाद role बदला/मिटाया गया हो तो भी सुरक्षित: role अब भी इसी tenant का होना चाहिए।
     */
    public function accept(TeamInvitation $invitation, User $user): TenantUser
    {
        return DB::transaction(function () use ($invitation, $user): TenantUser {
            /** @var TeamInvitation $locked */
            $locked = TeamInvitation::withoutTenantScope()->lockForUpdate()->findOrFail($invitation->getKey());
            if (! $locked->isPending() || $locked->isExpired()) {
                throw ValidationException::withMessages(['token' => 'This invitation is no longer valid.']);
            }

            $role = Role::query()->availableTo($locked->tenant_id)->whereKey($locked->role_id)->first();
            if (! $role || $role->slug === Role::OWNER) {
                throw ValidationException::withMessages(['token' => 'This invitation is no longer valid.']);
            }

            $membership = TenantUser::query()->firstOrNew([
                'tenant_id' => $locked->tenant_id,
                'user_id' => $user->getKey(),
            ]);
            if ($membership->exists) {
                throw ValidationException::withMessages(['token' => 'You are already a member of this workspace.']);
            }

            $membership->fill([
                'role_id' => $role->getKey(),
                'status' => TenantUserStatus::Active,
                'invited_by' => $locked->invited_by,
                'invited_at' => $locked->created_at,
                'joined_at' => now(),
            ])->save();

            $locked->forceFill(['accepted_at' => now(), 'accepted_by' => $user->getKey()])->save();

            // Join करते ही नया workspace खुले
            $user->forceFill(['current_tenant_id' => $locked->tenant_id])->save();

            return $membership;
        });
    }

    // ───────────────────────── Members ─────────────────────────

    /** Role बदलना और/या active ↔ suspended */
    public function updateMember(Tenant $tenant, TenantUser $member, array $data, User $by): TenantUser
    {
        $this->assertManageable($member, $by);

        if (isset($data['role_id']) && (int) $data['role_id'] !== (int) $member->role_id) {
            $member->role_id = $this->grantableRole($tenant, (int) $data['role_id'], $by)->getKey();
        }

        if (isset($data['status'])) {
            $status = TenantUserStatus::from($data['status']);
            if ($status === TenantUserStatus::Invited) {
                throw ValidationException::withMessages(['status' => 'Status must be active or suspended.']);
            }
            if ($status === TenantUserStatus::Active && $member->status !== TenantUserStatus::Active) {
                $this->assertSeatAvailable($tenant);
            }
            $member->status = $status;
        }

        $member->save();

        return $member;
    }

    /**
     * Workspace से हटाना। User account बना रहता है (दूसरे workspaces में हो सकता है)।
     * उसकी open leads / contacts / open tasks unassigned हो जाते हैं — ताकि कोई काम "ghost" के पास न अटके।
     */
    public function removeMember(Tenant $tenant, TenantUser $member, User $by): void
    {
        $this->assertManageable($member, $by);

        DB::transaction(function () use ($tenant, $member): void {
            $userId = $member->user_id;

            Lead::query()->where('assigned_user_id', $userId)->update(['assigned_user_id' => null]);
            Contact::query()->where('owner_user_id', $userId)->update(['owner_user_id' => null]);
            Task::query()->where('assigned_user_id', $userId)->whereIn('status', TaskStatus::openValues())
                ->update(['assigned_user_id' => null]);

            $member->delete();

            User::query()->whereKey($userId)->where('current_tenant_id', $tenant->getKey())
                ->update(['current_tenant_id' => null]);
        });
    }

    // ───────────────────────── Guards ─────────────────────────

    /** Owner और खुद की membership — दोनों API से नहीं बदलतीं */
    public function assertManageable(TenantUser $member, User $by): void
    {
        if ($member->user_id === $by->getKey()) {
            throw new AuthorizationException('You cannot change your own membership.');
        }
        if ($member->role?->slug === Role::OWNER) {
            throw new AuthorizationException('The workspace owner cannot be changed.');
        }
    }

    /**
     * Role इसी workspace में उपलब्ध हो (system या इसका custom), owner न हो,
     * और उसकी हर permission देने वाले के पास भी हो।
     */
    public function grantableRole(Tenant $tenant, int $roleId, User $by): Role
    {
        $role = Role::query()->availableTo($tenant)->whereKey($roleId)->with('permissions:id,name')->first();
        if (! $role || $role->slug === Role::OWNER) {
            throw ValidationException::withMessages(['role_id' => 'Select a valid role.']);
        }

        $this->assertCanGrant($role->permissions->pluck('name')->all(), $by);

        return $role;
    }

    /** @param  list<string>  $permissions */
    public function assertCanGrant(array $permissions, User $by): void
    {
        $missing = array_diff($permissions, $this->permissions()->forUser($by));
        if ($missing !== []) {
            throw new AuthorizationException('You cannot grant access that you do not have yourself.');
        }
    }

    /** Plan की max_users सीमा: active members + pending invites */
    public function assertSeatAvailable(Tenant $tenant): void
    {
        $limit = $tenant->latestSubscription?->plan?->max_users;
        if ($limit === null) {
            return;
        }

        $used = TenantUser::query()->where('tenant_id', $tenant->getKey())->where('status', TenantUserStatus::Active)->count()
            + TeamInvitation::query()->pending()->where('expires_at', '>', now())->count();

        if ($used >= $limit) {
            throw ValidationException::withMessages([
                'email' => "Your plan allows {$limit} team members. Upgrade your plan to add more.",
            ]);
        }
    }
}
