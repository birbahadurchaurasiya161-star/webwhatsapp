<?php

namespace App\Http\Resources;

use App\Models\Tenant;
use App\Models\User;

/**
 * Login / me / workspace switch — सबका एक जैसा response:
 * { user: {...}, tenant: {...} | null, role: 'owner' | 'admin' | ... | null }
 */
final class AuthSession
{
    /** @return array{user: UserResource, tenant: TenantResource|null, role: string|null} */
    public static function make(User $user, ?Tenant $tenant): array
    {
        return [
            'user' => new UserResource($user),
            'tenant' => $tenant ? new TenantResource($tenant) : null,
            'role' => $tenant ? $user->roleIn($tenant)?->slug : null,
        ];
    }
}
