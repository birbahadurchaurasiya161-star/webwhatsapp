<?php

namespace App\Rules;

use App\Enums\TenantUserStatus;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * User ULID current tenant का active member होना चाहिए।
 * (Lead किसी दूसरे business के user को assign नहीं हो सकती।)
 */
class ActiveTenantMember implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $tenantId = app(CurrentTenant::class)->id();

        $isMember = $tenantId !== null && is_string($value) && User::query()
            ->where('ulid', $value)
            ->whereHas('memberships', fn ($q) => $q
                ->where('tenant_id', $tenantId)
                ->where('status', TenantUserStatus::Active))
            ->exists();

        if (! $isMember) {
            $fail('The selected :attribute is not a member of this workspace.');
        }
    }
}
