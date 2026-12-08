<?php

namespace App\Support\Tenancy;

use App\Enums\TenantUserStatus;
use App\Models\TenantUser;
use App\Models\User;

/**
 * Authorization: "क्या यह user *current tenant* में यह काम कर सकता है?"
 *
 * Permission हमेशा current tenant की membership के role से आती है।
 * (Ravi Shop A में owner है पर Shop B में agent — तो B में owner वाले काम नहीं कर सकता।)
 * एक request में permissions एक ही बार database से आती हैं (cache)।
 */
class TenantPermissions
{
    /** @var array<string, list<string>> */
    private array $cache = [];

    public function __construct(private readonly CurrentTenant $currentTenant) {}

    public function has(User $user, string $permission): bool
    {
        return in_array($permission, $this->forUser($user), true);
    }

    public function hasAny(User $user, string ...$permissions): bool
    {
        return array_intersect($permissions, $this->forUser($user)) !== [];
    }

    /** @return list<string> */
    public function forUser(User $user): array
    {
        $tenantId = $this->currentTenant->id();

        if ($tenantId === null) {
            return []; // tenant नहीं → कोई permission नहीं
        }

        return $this->cache[$user->getKey().':'.$tenantId] ??= TenantUser::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->getKey())
            ->where('status', TenantUserStatus::Active)
            ->first()
            ?->role
            ?->permissions()
            ->pluck('name')
            ->all() ?? [];
    }
}
