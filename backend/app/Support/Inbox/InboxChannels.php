<?php

namespace App\Support\Inbox;

use App\Models\Tenant;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use App\Support\Tenancy\TenantResolver;

/**
 * Team Inbox के real-time (Reverb) private channels:
 *
 *  inbox.{tenantUlid}.all             — inbox.view_all वाले members (पूरी workspace की chats)
 *  inbox.{tenantUlid}.user.{userUlid} — एक user के लिए (assigned chats; view_assigned agents यहीं सुनते हैं)
 *
 * Channel पर सिर्फ़ ids जाती हैं (कौन सी chat बदली) — असली data browser API से लाता है, जहाँ policy फिर जाँचती है।
 */
class InboxChannels
{
    public static function all(string $tenantUlid): string
    {
        return "inbox.{$tenantUlid}.all";
    }

    public static function user(string $tenantUlid, string $userUlid): string
    {
        return "inbox.{$tenantUlid}.user.{$userUlid}";
    }

    /** Channel subscribe: tenant ulid client से आता है — membership + permission यहीं जाँचो */
    public static function authorize(User $user, string $tenantUlid, ?string $userUlid = null): bool
    {
        if ($userUlid !== null && $userUlid !== $user->ulid) {
            return false;
        }

        /** @var Tenant|null $tenant */
        $tenant = app(TenantResolver::class)->accessibleTenants($user)->where('ulid', $tenantUlid)->first();
        if (! $tenant) {
            return false;
        }

        return (bool) app(CurrentTenant::class)->runAs($tenant, function () use ($user, $userUlid) {
            $permissions = app(TenantPermissions::class);

            return $userUlid === null
                ? $permissions->has($user, 'inbox.view_all')
                : $permissions->hasAny($user, 'inbox.view_all', 'inbox.view_assigned');
        });
    }
}
