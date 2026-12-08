<?php

namespace App\Models;

use App\Enums\LeadSourceType;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * lead_sources 🏢 — Lead कहाँ से आया। नया tenant बनते ही 3 default sources (Tenant::booted)।
 */
#[Fillable(['tenant_id', 'name', 'slug', 'type', 'is_active'])]
class LeadSource extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'type' => LeadSourceType::class,
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<Lead, $this> */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }
}
