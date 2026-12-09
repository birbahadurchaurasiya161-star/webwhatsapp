<?php

namespace App\Services\YouTube;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * YouTube Data API quota — Google Cloud project का एक साझा budget (default 10,000 units/दिन),
 * Pacific Time की आधी रात को reset।
 *
 *  - Platform budget: daily_quota का 90% (10% emergency reserve)
 *  - Tenant budget: tenant_daily_quota (एक workspace पूरा quota न खा जाए)
 *  - Google ने quotaExceeded बताया → PT midnight तक सारी Data API calls बंद
 *
 * Units (Google docs): channels.list / videos.list / playlistItems.list = 1, search.list = 100 (हम इस्तेमाल नहीं करते)।
 */
class YouTubeQuota
{
    private const RESERVE = 0.10;

    public function reserve(int $tenantId, int $units): void
    {
        if ($this->blockedUntil()) {
            throw YouTubeException::quota('YouTube’s daily API limit has been reached. Fresh data will be available after '.$this->resetLabel().'.');
        }

        $day = $this->day();
        $platformLimit = (int) floor(config('services.youtube.daily_quota') * (1 - self::RESERVE));
        $tenantLimit = (int) config('services.youtube.tenant_daily_quota');

        if ($this->used() + $units > $platformLimit) {
            throw YouTubeException::quota('YouTube data refresh is paused for today to stay within Google’s limits. Try again after '.$this->resetLabel().'.');
        }
        if ($this->usedBy($tenantId) + $units > $tenantLimit) {
            throw YouTubeException::quota('Your workspace has used today’s YouTube data refreshes. Showing the latest saved numbers; fresh data after '.$this->resetLabel().'.');
        }

        $ttl = $this->resetsAt()->addHour();
        Cache::add("yt_quota:{$day}", 0, $ttl);
        Cache::add("yt_quota:{$day}:t{$tenantId}", 0, $ttl);
        Cache::increment("yt_quota:{$day}", $units);
        Cache::increment("yt_quota:{$day}:t{$tenantId}", $units);
    }

    /** Google ने 403 quotaExceeded / dailyLimitExceeded लौटाया */
    public function markExhausted(): void
    {
        Cache::put('yt_quota_blocked', $this->resetsAt()->getTimestamp(), $this->resetsAt());
    }

    public function used(): int
    {
        return (int) Cache::get("yt_quota:{$this->day()}", 0);
    }

    public function usedBy(int $tenantId): int
    {
        return (int) Cache::get("yt_quota:{$this->day()}:t{$tenantId}", 0);
    }

    public function blockedUntil(): ?CarbonImmutable
    {
        $ts = Cache::get('yt_quota_blocked');

        return $ts && $ts > now()->getTimestamp() ? CarbonImmutable::createFromTimestamp((int) $ts) : null;
    }

    /** @return array{used: int, limit: int, resets_at: string} */
    public function tenantSummary(int $tenantId): array
    {
        return [
            'used' => $this->usedBy($tenantId),
            'limit' => (int) config('services.youtube.tenant_daily_quota'),
            'resets_at' => $this->resetsAt()->toIso8601String(),
        ];
    }

    public function resetsAt(): CarbonImmutable
    {
        return CarbonImmutable::now('America/Los_Angeles')->addDay()->startOfDay()->utc();
    }

    private function day(): string
    {
        return CarbonImmutable::now('America/Los_Angeles')->toDateString();
    }

    private function resetLabel(): string
    {
        return $this->resetsAt()->setTimezone(config('app.timezone'))->format('d M, h:i A');
    }
}
