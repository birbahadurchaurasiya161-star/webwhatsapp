<?php

namespace App\Support\Inbox;

use App\Enums\TenantUserStatus;
use App\Enums\UserStatus;
use App\Models\TenantUser;
use App\Support\Tenancy\CurrentTenant;

/** Current workspace के active members (assign करने लायक) — inbox और automations दोनों के लिए */
class InboxMembers
{
    /**
     * @param  bool  $inboxOnly  सिर्फ़ जिनके पास inbox देखने की permission है
     * @return list<array{id: string, user_id: int, name: string, scope: string}>
     */
    public static function active(bool $inboxOnly = true): array
    {
        return TenantUser::query()
            ->where('tenant_id', app(CurrentTenant::class)->id())
            ->where('status', TenantUserStatus::Active)
            ->with(['user:id,ulid,name,status', 'role.permissions:id,name'])
            ->get()
            ->filter(fn (TenantUser $m) => $m->user && $m->user->status === UserStatus::Active)
            ->map(function (TenantUser $m) use ($inboxOnly) {
                $perms = $m->role?->permissions->pluck('name') ?? collect();
                $scope = $perms->contains('inbox.view_all') ? 'all' : ($perms->contains('inbox.view_assigned') ? 'assigned' : 'none');
                if ($inboxOnly && $scope === 'none') {
                    return null;
                }

                return ['id' => $m->user->ulid, 'user_id' => $m->user->id, 'name' => $m->user->name, 'scope' => $scope];
            })
            ->filter()
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }
}
