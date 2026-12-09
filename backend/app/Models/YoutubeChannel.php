<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * youtube_channels 🏢 — tenant का जुड़ा YouTube channel (Google OAuth, read-only scopes)।
 * 🔒 access_token / refresh_token: encrypted + Hidden।
 */
#[Fillable([
    'tenant_id', 'channel_id', 'title', 'custom_url', 'thumbnail_url', 'uploads_playlist_id', 'access_token', 'refresh_token',
    'token_expires_at', 'scopes', 'status', 'last_error', 'statistics', 'stats_synced_at', 'reconnect_notified_at', 'connected_by',
])]
#[Hidden(['access_token', 'refresh_token'])]
class YoutubeChannel extends Model
{
    use BelongsToTenant;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ERROR = 'error';

    /** YouTube API Developer Policy: stored API data 30 दिन से ज़्यादा refresh के बिना नहीं */
    public const MAX_DATA_AGE_DAYS = 30;

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'scopes' => 'array',
            'statistics' => 'array',
            'stats_synced_at' => 'datetime',
            'reconnect_notified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }

    public function isUsable(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->refresh_token !== null;
    }
}
