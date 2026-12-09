<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * facebook_pages 🏢 — tenant का जुड़ा हुआ Facebook Page।
 * 🔒 access_token: encrypted (APP_KEY) + Hidden — API response / logs में कभी नहीं।
 */
#[Fillable([
    'tenant_id', 'integration_id', 'page_id', 'name', 'access_token', 'tasks',
    'is_subscribed', 'subscribed_at', 'status', 'last_error', 'last_lead_at',
])]
#[Hidden(['access_token'])]
class FacebookPage extends Model
{
    use BelongsToTenant;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ERROR = 'error';

    public const STATUS_DISCONNECTED = 'disconnected';

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'tasks' => 'array',
            'is_subscribed' => 'boolean',
            'subscribed_at' => 'datetime',
            'last_lead_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Integration, $this> */
    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    /** @return HasMany<FacebookLeadForm, $this> */
    public function forms(): HasMany
    {
        return $this->hasMany(FacebookLeadForm::class);
    }

    public function isUsable(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->access_token !== null;
    }

    /** Token रद्द / permission हटी → reconnect तक leads रुकीं */
    public function markNeedsReconnect(string $reason): void
    {
        $this->forceFill(['status' => self::STATUS_ERROR, 'last_error' => mb_strimwidth($reason, 0, 500)])->save();
    }
}
