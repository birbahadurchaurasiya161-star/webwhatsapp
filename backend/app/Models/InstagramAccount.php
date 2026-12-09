<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * instagram_accounts 🏢 — tenant का जुड़ा Instagram Professional account (Instagram Login)।
 * 🔒 access_token: encrypted + Hidden।
 */
#[Fillable([
    'tenant_id', 'ig_user_id', 'app_scoped_id', 'username', 'name', 'account_type', 'profile_picture_url',
    'access_token', 'token_expires_at', 'token_refreshed_at', 'scopes', 'is_subscribed', 'status', 'last_error',
    'reconnect_notified_at', 'auto_create_leads', 'assigned_user_id', 'connected_by', 'last_webhook_at',
])]
#[Hidden(['access_token'])]
class InstagramAccount extends Model
{
    use BelongsToTenant;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ERROR = 'error';

    public const STATUS_DISCONNECTED = 'disconnected';

    /** Messaging के लिए eligible account types (Personal नहीं) */
    public const ELIGIBLE_TYPES = ['BUSINESS', 'MEDIA_CREATOR'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'token_refreshed_at' => 'datetime',
            'reconnect_notified_at' => 'datetime',
            'last_webhook_at' => 'datetime',
            'scopes' => 'array',
            'is_subscribed' => 'boolean',
            'auto_create_leads' => 'boolean',
        ];
    }

    /** @return HasMany<InstagramConversation, $this> */
    public function conversations(): HasMany
    {
        return $this->hasMany(InstagramConversation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function isUsable(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->access_token !== null
            && ($this->token_expires_at === null || $this->token_expires_at->isFuture());
    }

    public function markNeedsReconnect(string $reason): void
    {
        $this->forceFill(['status' => self::STATUS_ERROR, 'last_error' => mb_strimwidth($reason, 0, 500)])->save();
    }
}
