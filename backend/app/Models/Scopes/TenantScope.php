<?php

namespace App\Models\Scopes;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Tenant-aware queries: हर query में अपने-आप `WHERE <table>.tenant_id = <current tenant>`।
 *
 *  - Tenant सेट है               → सिर्फ़ उसी tenant की rows
 *  - Tenant नहीं + strict (API)   → कोई row नहीं (WHERE 1 = 0) — fail closed
 *  - Tenant नहीं + console/seeder → कोई filter नहीं (system code)
 *
 * जान-बूझकर सारे tenants देखने हों (सिर्फ़ system code): Model::withoutTenantScope()->get()
 */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(CurrentTenant::class);
        $tenantId = $context->id();

        if ($tenantId !== null) {
            $builder->where($model->qualifyColumn('tenant_id'), $tenantId);
        } elseif ($context->isStrict()) {
            $builder->whereRaw('1 = 0');
        }
    }
}
