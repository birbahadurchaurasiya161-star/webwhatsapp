<?php

namespace App\Models\Scopes;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Global scope: हर query में अपने-आप `WHERE <table>.tenant_id = <current tenant>` जोड़ता है।
 *
 * अगर कोई current tenant सेट नहीं है (जैसे seeders, artisan commands, super admin area)
 * तो filter नहीं लगता। Tenant routes पर middleware हमेशा tenant सेट करेगा।
 * जान-बूझकर सारे tenants देखने हों: Model::withoutTenantScope()->get()
 */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenantId = app(CurrentTenant::class)->id();

        if ($tenantId !== null) {
            $builder->where($model->qualifyColumn('tenant_id'), $tenantId);
        }
    }
}
