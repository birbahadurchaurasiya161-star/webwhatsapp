<?php

namespace App\Support\Tenancy;

use App\Enums\TenantStatus;
use App\Enums\TenantUserStatus;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * "यह user किन workspaces (tenants) में जा सकता है?" — Tenant isolation की असली जाँच यहीं है।
 *
 * User किसी tenant में तभी जा सकता है जब:
 *   1. tenant_users में उसकी membership हो, status = active
 *   2. tenant का status trialing या active हो (suspended/canceled नहीं)
 *
 * current_tenant_id सिर्फ़ "पसंद" है — हर request पर ऊपर वाली जाँच फिर से होती है,
 * इसलिए membership हटते ही या tenant suspend होते ही access तुरंत बंद।
 */
class TenantResolver
{
    /** @return Builder<Tenant> */
    public function accessibleTenants(User $user): Builder
    {
        // Super admin कभी किसी workspace में नहीं — platform और business access पूरी तरह अलग
        if ($user->is_super_admin) {
            return Tenant::query()->whereRaw('1 = 0');
        }

        return Tenant::query()
            ->whereIn('status', [TenantStatus::Trialing, TenantStatus::Active])
            ->whereHas('memberships', fn (Builder $q) => $q
                ->where('user_id', $user->getKey())
                ->where('status', TenantUserStatus::Active));
    }

    public function canAccess(User $user, Tenant $tenant): bool
    {
        return $this->accessibleTenants($user)->whereKey($tenant->getKey())->exists();
    }

    /**
     * User का current tenant। current_tenant_id अब valid नहीं (membership हटी / tenant suspend)
     * तो पहला valid workspace चुनकर save करता है; कोई नहीं तो null।
     */
    public function resolve(User $user): ?Tenant
    {
        if ($user->current_tenant_id) {
            $tenant = $this->accessibleTenants($user)->whereKey($user->current_tenant_id)->first();
            if ($tenant) {
                return $tenant;
            }
        }

        $tenant = $this->accessibleTenants($user)->orderBy('tenants.id')->first();

        if ($user->current_tenant_id !== $tenant?->getKey()) {
            $user->forceFill(['current_tenant_id' => $tenant?->getKey()])->saveQuietly();
        }

        return $tenant;
    }

    /** दूसरे workspace पर जाना — सिर्फ़ तभी जब user उसका active member हो */
    public function switchTo(User $user, Tenant $tenant): bool
    {
        if (! $this->canAccess($user, $tenant)) {
            return false;
        }

        $user->forceFill(['current_tenant_id' => $tenant->getKey()])->saveQuietly();

        return true;
    }
}
