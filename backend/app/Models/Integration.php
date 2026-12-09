<?php

namespace App\Models;

use App\Enums\IntegrationStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * integrations 🏢 — Shopify, Google Sheets, Razorpay …
 * 🔒 credentials: encrypted JSON + Hidden (API response में कभी नहीं)।
 */
#[Fillable([
    'tenant_id', 'provider', 'name', 'status', 'credentials', 'settings',
    'last_synced_at', 'last_error', 'connected_by',
])]
#[Hidden(['credentials'])]
class Integration extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected function casts(): array
    {
        return [
            'status' => IntegrationStatus::class,
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'last_synced_at' => 'datetime',
        ];
    }

    public const FACEBOOK_LEAD_ADS = 'facebook_lead_ads';

    /** @return HasMany<FacebookPage, $this> */
    public function facebookPages(): HasMany
    {
        return $this->hasMany(FacebookPage::class);
    }

    /** @return BelongsTo<User, $this> */
    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }
}
