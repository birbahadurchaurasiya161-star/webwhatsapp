<?php

namespace App\Models\Concerns;

use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantViolation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * हर tenant-owned model (Contact, Lead, Conversation, WhatsappAccount, Integration …) पर यह trait।
 *
 * 1. पढ़ते समय: TenantScope → सिर्फ़ current tenant का data
 * 2. बनाते समय: tenant_id खाली → current tenant से भरो
 *               tenant_id किसी *दूसरे* tenant का → TenantViolation (कभी save नहीं)
 * 3. Update में tenant_id बदलना मना — record एक tenant से दूसरे में "move" नहीं हो सकता
 *
 * इसलिए अगर कोई frontend से आया tenant_id गलती से model में भर दे, तब भी
 * data दूसरे business में नहीं जा सकता।
 *
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            $currentId = app(CurrentTenant::class)->id();

            if ($currentId === null) {
                return; // system code (seeder, webhook से पहले) — tenant_id खुद देना होगा
            }

            if (empty($model->tenant_id)) {
                $model->tenant_id = $currentId;
            } elseif ((int) $model->tenant_id !== $currentId) {
                throw TenantViolation::crossTenantWrite($model::class, (int) $model->tenant_id, $currentId);
            }
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('tenant_id') && $model->getOriginal('tenant_id') !== null) {
                throw TenantViolation::tenantChange($model::class);
            }
        });
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** सारे tenants का data (सिर्फ़ super admin / system jobs के लिए) */
    public static function withoutTenantScope(): Builder
    {
        return static::withoutGlobalScope(TenantScope::class);
    }

    /** यह record current tenant का है? (Policies में दोहरी जाँच) */
    public function belongsToCurrentTenant(): bool
    {
        $currentId = app(CurrentTenant::class)->id();

        return $currentId !== null && (int) $this->tenant_id === $currentId;
    }
}
