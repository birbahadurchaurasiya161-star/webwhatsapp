<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\TrackingLink;
use App\Models\TrackingLinkClick;
use App\Models\User;
use App\Models\WebsiteForm;
use App\Models\YoutubeChannel;
use App\Services\YouTube\YouTubeApi;
use App\Services\YouTube\YouTubeChannelService;
use App\Services\YouTube\YouTubeException;
use App\Services\YouTube\YouTubeQuota;
use App\Support\Audit;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * YouTube module (tenant):
 *
 *  GET    /youtube                                  → channels + links / forms summary + quota + abilities
 *  POST   /youtube/connect                          → Google sign-in URL           (integrations.manage)
 *  POST   /youtube/callback  {code, state}          → channel save                 (integrations.manage)
 *  GET    /youtube/channels/{channel}/analytics?days=7|28|90&refresh=1  → YouTube Analytics (cached)
 *  GET    /youtube/channels/{channel}/videos?refresh=1                  → हाल के uploads (cached)
 *  POST   /youtube/channels/{channel}/sync          → channel stats अभी            (integrations.manage)
 *  DELETE /youtube/channels/{channel}               → disconnect + Google revoke   (integrations.manage)
 *
 * देखना: reports.view / lead_sources.manage / integrations.manage में से कोई।
 */
class YouTubeController extends Controller
{
    public function __construct(private readonly YouTubeChannelService $youtube) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->authorizeView($user);

        return response()->json(['data' => $this->overview(), 'meta' => ['abilities' => $this->abilities($user)]]);
    }

    public function connect(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());

        return response()->json(['url' => $this->youtube->startConnect($this->tenant(), $request->user())]);
    }

    public function callback(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());
        $data = $request->validate([
            'code' => ['required', 'string', 'max:2000'],
            'state' => ['required', 'string', 'max:100'],
        ]);

        $channel = $this->youtube->completeConnect($this->tenant(), $request->user(), $data['code'], $data['state']);
        Audit::record($request, 'integration.youtube.connected', $channel, $this->tenant()->getKey(), null, ['channel' => $channel->title]);

        return response()->json(['message' => "{$channel->title} connected. Create tracking links for your videos to start getting leads.", 'data' => $this->overview()]);
    }

    public function analytics(Request $request, YoutubeChannel $channel): JsonResponse
    {
        $this->authorizeView($request->user());
        $days = in_array((int) $request->query('days'), [7, 28, 90], true) ? (int) $request->query('days') : 28;

        return $this->guarded($channel, fn () => $this->youtube->analytics($channel, $days, $request->boolean('refresh')));
    }

    public function videos(Request $request, YoutubeChannel $channel): JsonResponse
    {
        $this->authorizeView($request->user());

        return $this->guarded($channel, fn () => $this->youtube->recentVideos($channel, $request->boolean('refresh')));
    }

    public function sync(Request $request, YoutubeChannel $channel): JsonResponse
    {
        $this->authorizeManage($request->user());

        $result = $this->guarded($channel, fn () => $this->youtube->syncStats($channel) && true);

        return $result->status() === 200
            ? response()->json(['message' => 'Channel numbers updated.', 'data' => $this->overview()])
            : $result;
    }

    public function destroy(Request $request, YoutubeChannel $channel): JsonResponse
    {
        $this->authorizeManage($request->user());
        $this->youtube->disconnect($channel);
        Audit::record($request, 'integration.youtube.disconnected', $channel, $this->tenant()->getKey(), null, ['channel' => $channel->title]);

        return response()->json(['message' => "{$channel->title} disconnected and Google access revoked. Tracking links and leads are kept.", 'data' => $this->overview()]);
    }

    // ───────────────────────── helpers ─────────────────────────

    /** YouTube errors → साफ़ response (quota = 429 + पुराना data दिखता रहे; auth = reconnect) */
    private function guarded(YoutubeChannel $channel, callable $fn): JsonResponse
    {
        if (! $channel->isUsable()) {
            return response()->json(['message' => 'Reconnect this channel to see YouTube analytics.', 'reason' => 'reconnect'], 409);
        }

        try {
            return response()->json(['data' => $fn()]);
        } catch (YouTubeException $e) {
            if ($e->isAuth()) {
                $this->youtube->markNeedsReconnect($channel, $e->getMessage());

                return response()->json(['message' => $e->getMessage(), 'reason' => 'reconnect'], 409);
            }

            return response()->json(['message' => $e->getMessage(), 'reason' => $e->isQuota() ? 'quota' : 'error'], $e->isQuota() ? 429 : 502);
        }
    }

    /** @return array<string, mixed> */
    private function overview(): array
    {
        $since = now()->subDays(30);

        return [
            'configured' => app(YouTubeApi::class)->isConfigured(),
            'required_permissions' => config('services.youtube.scopes'),
            'quota' => app(YouTubeQuota::class)->tenantSummary($this->tenant()->getKey()),
            'channels' => YoutubeChannel::query()->with('connectedBy:id,name')->orderBy('title')->get()->map(fn (YoutubeChannel $c) => [
                'id' => $c->id,
                'channel_id' => $c->channel_id,
                'title' => $c->title,
                'custom_url' => $c->custom_url,
                'thumbnail_url' => $c->thumbnail_url,
                'status' => $c->status,
                'last_error' => $c->last_error,
                'statistics' => $c->statistics,
                'stats_synced_at' => $c->stats_synced_at?->toIso8601String(),
                'connected_by' => $c->connectedBy?->name,
                'connected_at' => $c->created_at?->toIso8601String(),
            ])->values(),
            'summary' => [
                'links' => TrackingLink::query()->where('platform', 'youtube')->count(),
                'clicks_30d' => TrackingLinkClick::query()->whereHas('link', fn ($q) => $q->where('platform', 'youtube'))->where('clicked_at', '>=', $since)->count(),
                'leads_30d' => Lead::query()->whereHas('source', fn ($q) => $q->where('slug', 'youtube'))->where('created_at', '>=', $since)->count(),
                'forms' => WebsiteForm::query()->count(),
            ],
        ];
    }

    /** @return array<string, bool> */
    private function abilities(User $user): array
    {
        $p = app(TenantPermissions::class);

        return [
            'connect' => $p->has($user, 'integrations.manage'),
            'manage_links' => $p->has($user, 'lead_sources.manage'),
        ];
    }

    private function tenant(): Tenant
    {
        /** @var Tenant */
        return app(CurrentTenant::class)->get();
    }

    private function authorizeView(User $user): void
    {
        abort_unless(app(TenantPermissions::class)->hasAny($user, 'reports.view', 'lead_sources.manage', 'integrations.manage'), 403, 'You do not have permission to view YouTube tracking.');
    }

    private function authorizeManage(User $user): void
    {
        abort_unless(app(TenantPermissions::class)->has($user, 'integrations.manage'), 403, 'You do not have permission to manage integrations.');
    }
}
