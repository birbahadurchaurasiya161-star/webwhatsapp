<?php

namespace App\Policies;

use App\Models\Contact;
use App\Models\Lead;
use App\Models\User;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * सारी Tenant Policies का base — हर record पर दो जाँच:
 *
 *  1. Record current tenant का है?   नहीं → 404 (दूसरे tenant के record का होना भी न पता चले)
 *     (TenantScope पहले ही रोक देता है — यह दूसरी दीवार है, defence in depth)
 *  2. User के role में permission है? नहीं → 403
 */
abstract class TenantPolicy
{
    public function __construct(protected readonly TenantPermissions $permissions) {}

    protected function check(User $user, string $permission, ?Model $record = null): Response
    {
        if ($record !== null && ! $record->belongsToCurrentTenant()) {
            return Response::denyAsNotFound();
        }

        return $this->permissions->has($user, $permission)
            ? Response::allow()
            : Response::deny('You do not have permission to perform this action.');
    }

    /**
     * check() + data visibility: user को यह record दिखता ही नहीं (view_all नहीं, अपना भी नहीं) → 404।
     * "record है पर आपका नहीं" भी नहीं बताते — दूसरे tenant वाले record जैसा ही बर्ताव।
     */
    protected function checkVisible(User $user, string $permission, Lead|Contact $record): Response
    {
        if ($record->belongsToCurrentTenant() && ! $record->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        return $this->check($user, $permission, $record);
    }
}
