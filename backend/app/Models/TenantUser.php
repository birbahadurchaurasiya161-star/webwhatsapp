<?php

namespace App\Models;

use App\Enums\TenantUserStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * tenant_users 🏢 — User ↔ Tenant membership + role।
 *
 * यह Pivot model है (User::tenants() / Tenant::users() इसी से)।
 * BelongsToTenant scope जान-बूझकर नहीं: "मेरे सारे workspaces" दिखाने के लिए
 * user की सभी memberships पढ़नी पड़ती हैं, current tenant चाहे जो हो।
 */
#[Fillable(['tenant_id', 'user_id', 'role_id', 'status', 'invited_by', 'invited_at', 'joined_at'])]
class TenantUser extends Pivot
{
    protected $table = 'tenant_users';

    public $incrementing = true;

    protected function casts(): array
    {
        return [
            'status' => TenantUserStatus::class,
            'invited_at' => 'datetime',
            'joined_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
