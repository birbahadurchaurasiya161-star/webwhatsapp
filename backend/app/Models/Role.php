<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * roles 🔀 — tenant_id NULL = system role (owner/admin/manager/agent)।
 *
 * BelongsToTenant trait जान-बूझकर नहीं लगाया: उसका scope system roles (tenant_id NULL)
 * को छुपा देता। इसकी जगह Role::availableTo($tenant) से "system + इस tenant के custom roles"।
 */
#[Fillable(['tenant_id', 'name', 'slug', 'description', 'is_system'])]
class Role extends Model
{
    public const OWNER = 'owner';

    public const ADMIN = 'admin';

    public const MANAGER = 'manager';

    public const AGENT = 'agent';

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsToMany<Permission, $this> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permission');
    }

    /** @return HasMany<TenantUser, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantUser::class);
    }

    /** System roles + दिए गए tenant के custom roles */
    public function scopeAvailableTo(Builder $query, Tenant|int $tenant): void
    {
        $tenantId = $tenant instanceof Tenant ? $tenant->getKey() : $tenant;

        $query->where(fn (Builder $q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $tenantId));
    }

    public function scopeSystem(Builder $query): void
    {
        $query->whereNull('tenant_id');
    }

    public static function system(string $slug): self
    {
        return static::query()->system()->where('slug', $slug)->firstOrFail();
    }

    public function hasPermission(string $permission): bool
    {
        return $this->permissions()->where('name', $permission)->exists();
    }
}
