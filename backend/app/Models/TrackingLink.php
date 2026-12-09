<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * tracking_links 🏢 — YouTube video / campaign का short link।
 * Click → destination पर redirect (UTM + ytc click id के साथ) → website form → lead इसी link से जुड़ती है।
 */
#[Fillable([
    'tenant_id', 'code', 'name', 'platform', 'youtube_channel_id', 'youtube_video_id', 'video_title', 'placement',
    'destination_url', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'is_active',
    'clicks_count', 'leads_count', 'last_click_at', 'created_by',
])]
class TrackingLink extends Model
{
    use BelongsToTenant, HasPublicUlid;

    public const PLACEMENTS = ['description', 'pinned_comment', 'shorts', 'community', 'end_screen', 'channel_banner', 'ads', 'other'];

    /** Click id query param — website form इसे वापस भेजता है */
    public const CLICK_PARAM = 'ytc';

    /** DB defaults model में भी (create के तुरंत बाद सही UTM / counters) */
    protected $attributes = [
        'platform' => 'youtube',
        'utm_source' => 'youtube',
        'placement' => 'description',
        'is_active' => true,
        'clicks_count' => 0,
        'leads_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_click_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (TrackingLink $link): void {
            if (! $link->code) {
                do {
                    $code = Str::lower(Str::random(7));
                } while (self::withoutTenantScope()->where('code', $code)->exists());
                $link->code = $code;
            }
        });
    }

    /** @return HasMany<TrackingLinkClick, $this> */
    public function clicks(): HasMany
    {
        return $this->hasMany(TrackingLinkClick::class);
    }

    /** @return BelongsTo<YoutubeChannel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(YoutubeChannel::class, 'youtube_channel_id');
    }

    public function shortUrl(): string
    {
        return rtrim((string) config('services.youtube.tracking_base_url'), '/').'/'.$this->code;
    }

    /** Destination + UTM (+ click id) — पहले से मौजूद query params बने रहते हैं */
    public function destinationWith(?string $clickId = null): string
    {
        $parts = parse_url($this->destination_url);
        parse_str($parts['query'] ?? '', $query);
        $query = [...$query, ...array_filter([
            'utm_source' => $this->utm_source,
            'utm_medium' => $this->utm_medium,
            'utm_campaign' => $this->utm_campaign,
            'utm_content' => $this->utm_content ?: $this->youtube_video_id,
            self::CLICK_PARAM => $clickId,
        ])];

        $url = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '')
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '/');

        return $url.'?'.http_build_query($query).(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }

    public function videoUrl(): ?string
    {
        return $this->youtube_video_id ? 'https://www.youtube.com/watch?v='.$this->youtube_video_id : null;
    }
}
