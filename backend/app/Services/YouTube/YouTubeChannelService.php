<?php

namespace App\Services\YouTube;

use App\Models\Tenant;
use App\Models\User;
use App\Models\YoutubeChannel;
use App\Notifications\YouTubeReconnectRequired;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * YouTube channel connection (हर tenant का अपना) + उपलब्ध आँकड़े।
 *
 * YouTube कोई viewer / commenter / click करने वाले की निजी जानकारी नहीं देता —
 * यहाँ सिर्फ़ channel के aggregate आँकड़े (views, watch time, subscribers gained…) हैं।
 * Leads सिर्फ़ tracking link → website form से आती हैं (TrackingService / WebsiteFormService)।
 */
class YouTubeChannelService
{
    public function __construct(private readonly YouTubeApi $api) {}

    public function redirectUri(): string
    {
        return rtrim((string) config('saas.frontend_url'), '/').'/integrations/youtube/callback';
    }

    public function startConnect(Tenant $tenant, User $user): string
    {
        $this->assertConfigured();

        $state = Str::random(48);
        $verifier = Str::random(64);   // PKCE
        Cache::put("yt_oauth:{$state}", ['tenant_id' => $tenant->getKey(), 'user_id' => $user->getKey(), 'verifier' => $verifier], now()->addMinutes(10));

        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return $this->api->authUrl($this->redirectUri(), $state, $challenge);
    }

    public function completeConnect(Tenant $tenant, User $user, string $code, string $state): YoutubeChannel
    {
        $this->assertConfigured();

        $saved = Cache::pull("yt_oauth:{$state}");
        if (! is_array($saved) || $saved['tenant_id'] !== $tenant->getKey() || $saved['user_id'] !== $user->getKey()) {
            throw ValidationException::withMessages(['state' => 'This Google sign-in link has expired. Please click "Connect" again.']);
        }

        $token = $this->call(fn () => $this->api->exchangeCode($code, $this->redirectUri(), $saved['verifier']));
        $granted = array_filter(explode(' ', (string) ($token['scope'] ?? '')));
        $missing = array_values(array_diff(config('services.youtube.scopes'), $granted));
        if ($missing !== []) {
            $this->api->revoke($token['access_token'] ?? null);
            throw ValidationException::withMessages(['scopes' => 'Please tick all permission boxes on the Google screen (YouTube account and YouTube Analytics). Nothing was saved.']);
        }

        $channels = $this->call(fn () => $this->api->myChannel((string) $token['access_token'], $tenant->getKey()));
        $data = $channels['items'][0] ?? null;
        if (! $data) {
            $this->api->revoke($token['access_token']);
            throw ValidationException::withMessages(['channel' => 'This Google account has no YouTube channel. Create a channel on YouTube, or pick the account / brand account that owns it.']);
        }

        $channel = YoutubeChannel::query()->firstOrNew(['channel_id' => (string) $data['id']]);
        if (empty($token['refresh_token'])) {
            // Google refresh token सिर्फ़ consent पर देता है; पुराना हो तो वही रखो
            $token['refresh_token'] = $channel->refresh_token;
        }
        if (! ($token['refresh_token'] ?? null)) {
            throw ValidationException::withMessages(['code' => 'Google did not grant offline access. Please try connecting again.']);
        }

        $channel->tenant_id = $tenant->getKey();
        $channel->fill([
            ...$this->channelAttributes($data),
            'access_token' => (string) $token['access_token'],
            'refresh_token' => (string) $token['refresh_token'],
            'token_expires_at' => now()->addSeconds((int) ($token['expires_in'] ?? 3600)),
            'scopes' => array_values($granted),
            'status' => YoutubeChannel::STATUS_ACTIVE,
            'last_error' => null,
            'reconnect_notified_at' => null,
            'connected_by' => $user->getKey(),
        ])->save();

        return $channel;
    }

    /** channels.list (1 unit) — subscribers / views / videos */
    public function syncStats(YoutubeChannel $channel): YoutubeChannel
    {
        $res = $this->api->data($channel, 'channels', ['part' => 'snippet,statistics,contentDetails', 'id' => $channel->channel_id]);
        $data = $res['items'][0] ?? null;
        if (! $data) {
            throw new YouTubeException('This YouTube channel is no longer available.', 'auth');
        }
        $channel->forceFill([...$this->channelAttributes($data), 'status' => YoutubeChannel::STATUS_ACTIVE, 'last_error' => null])->save();

        return $channel;
    }

    /** हाल के uploads + उनके public आँकड़े (2 units, cached) */
    public function recentVideos(YoutubeChannel $channel, bool $fresh = false): array
    {
        $key = "yt_videos:{$channel->id}";
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(config('services.youtube.cache_minutes')), function () use ($channel) {
            if (! $channel->uploads_playlist_id) {
                return [];
            }
            $items = $this->api->data($channel, 'playlistItems', ['part' => 'contentDetails', 'playlistId' => $channel->uploads_playlist_id, 'maxResults' => 25]);
            $ids = collect($items['items'] ?? [])->pluck('contentDetails.videoId')->filter()->values();
            if ($ids->isEmpty()) {
                return [];
            }

            return $this->videoDetails($channel, $ids->all());
        });
    }

    /**
     * YouTube Analytics (पिछले N दिन; Google का data 2–3 दिन देर से) — cached।
     *
     * @return array<string, mixed>
     */
    public function analytics(YoutubeChannel $channel, int $days = 28, bool $fresh = false): array
    {
        $key = "yt_analytics:{$channel->id}:{$days}";
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(config('services.youtube.cache_minutes')), function () use ($channel, $days) {
            $end = CarbonImmutable::now()->subDay()->toDateString();
            $start = CarbonImmutable::now()->subDays($days)->toDateString();
            $range = ['startDate' => $start, 'endDate' => $end];

            $daily = $this->rows($this->api->analytics($channel, [
                ...$range,
                'metrics' => 'views,estimatedMinutesWatched,averageViewDuration,subscribersGained,subscribersLost,likes,comments,shares',
                'dimensions' => 'day',
                'sort' => 'day',
            ]));

            $traffic = $this->rows($this->api->analytics($channel, [
                ...$range,
                'metrics' => 'views',
                'dimensions' => 'insightTrafficSourceType',
                'sort' => '-views',
            ]));

            $top = $this->rows($this->api->analytics($channel, [
                ...$range,
                'metrics' => 'views,estimatedMinutesWatched,averageViewDuration',
                'dimensions' => 'video',
                'sort' => '-views',
                'maxResults' => 10,
            ]));

            $titles = $top ? collect($this->videoDetails($channel, array_column($top, 'video')))->keyBy('id') : collect();

            $sum = fn (string $m) => (int) array_sum(array_column($daily, $m));
            $views = $sum('views');

            return [
                'start_date' => $start,
                'end_date' => $end,
                'totals' => [
                    'views' => $views,
                    'watch_minutes' => $sum('estimatedMinutesWatched'),
                    'average_view_duration' => $views > 0 ? (int) round(array_sum(array_map(fn ($r) => $r['averageViewDuration'] * $r['views'], $daily)) / $views) : 0,
                    'subscribers_gained' => $sum('subscribersGained'),
                    'subscribers_lost' => $sum('subscribersLost'),
                    'likes' => $sum('likes'),
                    'comments' => $sum('comments'),
                    'shares' => $sum('shares'),
                ],
                'daily' => array_map(fn ($r) => ['date' => $r['day'], 'views' => (int) $r['views'], 'watch_minutes' => (int) $r['estimatedMinutesWatched'], 'subscribers' => (int) $r['subscribersGained'] - (int) $r['subscribersLost']], $daily),
                'traffic_sources' => array_map(fn ($r) => ['source' => $r['insightTrafficSourceType'], 'views' => (int) $r['views']], $traffic),
                'top_videos' => array_map(fn ($r) => [
                    'id' => $r['video'],
                    'title' => $titles[$r['video']]['title'] ?? $r['video'],
                    'thumbnail' => $titles[$r['video']]['thumbnail'] ?? null,
                    'views' => (int) $r['views'],
                    'watch_minutes' => (int) $r['estimatedMinutesWatched'],
                    'average_view_duration' => (int) $r['averageViewDuration'],
                ], $top),
                'fetched_at' => now()->toIso8601String(),
            ];
        });
    }

    /**
     * रोज़: stats refresh; token रद्द → error + एक email; 30 दिन पुराने आँकड़े हटाओ (Developer Policy)।
     *
     * @return 'ok'|'error'|'skipped'
     */
    public function checkHealth(YoutubeChannel $channel): string
    {
        try {
            $this->syncStats($channel);
            $channel->forceFill(['reconnect_notified_at' => null])->save();

            return 'ok';
        } catch (YouTubeException $e) {
            if ($e->isAuth()) {
                $this->markNeedsReconnect($channel, $e->getMessage());

                return 'error';
            }

            return 'skipped';   // quota / network — कल फिर
        } finally {
            if ($channel->stats_synced_at && $channel->stats_synced_at->lt(now()->subDays(YoutubeChannel::MAX_DATA_AGE_DAYS))) {
                $channel->forceFill(['statistics' => null])->save();
            }
        }
    }

    public function markNeedsReconnect(YoutubeChannel $channel, string $reason): void
    {
        $channel->forceFill(['status' => YoutubeChannel::STATUS_ERROR, 'last_error' => mb_strimwidth($reason, 0, 500)])->save();
        Cache::forget("yt_videos:{$channel->id}");

        if ($channel->reconnect_notified_at === null) {
            $channel->connectedBy?->notify(new YouTubeReconnectRequired($channel->title, $reason));
            $channel->forceFill(['reconnect_notified_at' => now()])->save();
        }
    }

    /** Disconnect: Google पर token revoke + सारा stored YouTube data मिटाओ (links / leads रहते हैं) */
    public function disconnect(YoutubeChannel $channel): void
    {
        $this->api->revoke($channel->refresh_token ?? $channel->access_token);
        Cache::forget("yt_videos:{$channel->id}");
        foreach ([7, 28, 90] as $d) {
            Cache::forget("yt_analytics:{$channel->id}:{$d}");
        }
        $channel->delete();
    }

    // ───────────────────────── helpers ─────────────────────────

    /** @return list<array<string, mixed>> */
    private function videoDetails(YoutubeChannel $channel, array $ids): array
    {
        $res = $this->api->data($channel, 'videos', ['part' => 'snippet,statistics', 'id' => implode(',', array_slice($ids, 0, 50))]);

        return collect($res['items'] ?? [])->map(fn ($v) => [
            'id' => (string) $v['id'],
            'title' => (string) ($v['snippet']['title'] ?? ''),
            'published_at' => $v['snippet']['publishedAt'] ?? null,
            'thumbnail' => $v['snippet']['thumbnails']['medium']['url'] ?? $v['snippet']['thumbnails']['default']['url'] ?? null,
            'views' => (int) ($v['statistics']['viewCount'] ?? 0),
            'likes' => isset($v['statistics']['likeCount']) ? (int) $v['statistics']['likeCount'] : null,
            'comments' => isset($v['statistics']['commentCount']) ? (int) $v['statistics']['commentCount'] : null,
        ])->values()->all();
    }

    /** Analytics {columnHeaders, rows} → [['day' => …, 'views' => …], …] */
    private function rows(array $report): array
    {
        $cols = array_column($report['columnHeaders'] ?? [], 'name');

        return array_map(fn ($row) => array_combine($cols, $row), $report['rows'] ?? []);
    }

    private function channelAttributes(array $data): array
    {
        $stats = $data['statistics'] ?? [];

        return [
            'title' => mb_substr((string) ($data['snippet']['title'] ?? 'YouTube channel'), 0, 191),
            'custom_url' => isset($data['snippet']['customUrl']) ? mb_substr((string) $data['snippet']['customUrl'], 0, 191) : null,
            'thumbnail_url' => $data['snippet']['thumbnails']['default']['url'] ?? null,
            'uploads_playlist_id' => $data['contentDetails']['relatedPlaylists']['uploads'] ?? null,
            'statistics' => [
                'subscribers' => ($stats['hiddenSubscriberCount'] ?? false) ? null : (int) ($stats['subscriberCount'] ?? 0),
                'views' => (int) ($stats['viewCount'] ?? 0),
                'videos' => (int) ($stats['videoCount'] ?? 0),
            ],
            'stats_synced_at' => now(),
        ];
    }

    private function call(callable $fn): array
    {
        try {
            return $fn();
        } catch (YouTubeException $e) {
            throw ValidationException::withMessages(['youtube' => $e->getMessage()]);
        }
    }

    private function assertConfigured(): void
    {
        if (! $this->api->isConfigured()) {
            throw ValidationException::withMessages(['youtube' => 'YouTube integration is not configured on this platform yet. Please contact support.']);
        }
    }
}
