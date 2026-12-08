<?php

namespace App\Models;

use App\Enums\TenantUserStatus;
use App\Enums\UserStatus;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * users 🌐 — हर login करने वाला इंसान। tenant_id नहीं (एक user कई tenants में हो सकता है)।
 *
 * सुरक्षा: is_super_admin, current_tenant_id और 2FA fields जान-बूझकर Fillable में नहीं हैं,
 * ताकि कोई form भरकर खुद को super admin न बना सके या किसी दूसरे tenant पर switch न कर सके।
 * इन्हें सिर्फ़ code से सेट करें: $user->forceFill(['current_tenant_id' => $tenant->id])->save()
 */
#[Fillable(['name', 'email', 'password', 'phone', 'avatar_path', 'status'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasPublicUlid, Notifiable, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'status' => UserStatus::class,
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    /** @return HasMany<TenantUser, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantUser::class);
    }

    /** @return BelongsToMany<Tenant, $this, TenantUser> */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_users')
            ->using(TenantUser::class)
            ->withPivot(['id', 'role_id', 'status', 'invited_by', 'invited_at', 'joined_at'])
            ->withTimestamps();
    }

    /** अभी चुना हुआ workspace */
    /** @return BelongsTo<Tenant, $this> */
    public function currentTenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'current_tenant_id');
    }

    /** हर tenant में इस user की agent profile (current tenant तक सीमित) */
    /** @return HasMany<Agent, $this> */
    public function agents(): HasMany
    {
        return $this->hasMany(Agent::class);
    }

    /** क्या यह user इस tenant का active member है? */
    public function isActiveMemberOf(Tenant $tenant): bool
    {
        return $this->memberships()
            ->where('tenant_id', $tenant->getKey())
            ->where('status', TenantUserStatus::Active)
            ->exists();
    }

    /** इस tenant में user का role (member न हो तो null) */
    public function roleIn(Tenant $tenant): ?Role
    {
        return $this->memberships()
            ->where('tenant_id', $tenant->getKey())
            ->first()
            ?->role;
    }
}
