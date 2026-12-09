<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\TrackingLink;
use App\Models\TrackingLinkClick;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Tracking links (YouTube video / campaign) — देखना: reports.view / lead_sources.manage; बनाना / बदलना: lead_sources.manage।
 *
 *  GET    /tracking-links?campaign=&video=&search=
 *  POST   /tracking-links
 *  GET    /tracking-links/{link}          → रोज़ के clicks (30 दिन) + leads
 *  PATCH  /tracking-links/{link}
 *  DELETE /tracking-links/{link}
 *  GET    /tracking-links/campaigns       → campaign-wise clicks / leads
 */
class TrackingLinkController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeView($request->user());
        $filters = $request->validate([
            'campaign' => ['nullable', 'string', 'max:150'],
            'video' => ['nullable', 'string', 'max:20'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $links = TrackingLink::query()
            ->where('platform', 'youtube')
            ->when($filters['campaign'] ?? null, fn ($q, $c) => $q->where('utm_campaign', $c))
            ->when($filters['video'] ?? null, fn ($q, $v) => $q->where('youtube_video_id', $v))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('name', 'like', '%'.addcslashes($s, '%_\\').'%')
                ->orWhere('video_title', 'like', '%'.addcslashes($s, '%_\\').'%')
                ->orWhere('utm_campaign', 'like', '%'.addcslashes($s, '%_\\').'%')))
            ->latest('id')
            ->limit(200)
            ->get();

        return response()->json(['data' => $links->map(fn (TrackingLink $l) => $this->resource($l))->values()]);
    }

    public function campaigns(Request $request): JsonResponse
    {
        $this->authorizeView($request->user());

        $rows = TrackingLink::query()
            ->where('platform', 'youtube')
            ->selectRaw('COALESCE(utm_campaign, ?) as campaign, COUNT(*) as links, SUM(clicks_count) as clicks, SUM(leads_count) as leads', ['(no campaign)'])
            ->groupBy('campaign')
            ->orderByDesc('leads')
            ->get()
            ->map(fn ($r) => [
                'campaign' => $r->campaign,
                'links' => (int) $r->links,
                'clicks' => (int) $r->clicks,
                'leads' => (int) $r->leads,
                'conversion_rate' => (int) $r->clicks > 0 ? round($r->leads / $r->clicks * 100, 1) : 0,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManage($request->user());
        $data = $this->validated($request);

        $link = TrackingLink::query()->create([...$data, 'platform' => 'youtube', 'created_by' => $request->user()->getKey()]);

        return response()->json(['message' => 'Tracking link created. Paste it in your video description.', 'data' => $this->resource($link)], 201);
    }

    public function show(Request $request, TrackingLink $link): JsonResponse
    {
        $this->authorizeView($request->user());

        $daily = TrackingLinkClick::query()
            ->where('tracking_link_id', $link->id)
            ->where('clicked_at', '>=', now()->subDays(29)->startOfDay())
            ->selectRaw('DATE(clicked_at) as day, COUNT(*) as clicks, SUM(is_mobile) as mobile')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->keyBy('day');

        $series = collect(range(29, 0))->map(function ($ago) use ($daily) {
            $day = now()->subDays($ago)->toDateString();

            return ['date' => $day, 'clicks' => (int) ($daily[$day]->clicks ?? 0)];
        });

        $leadIds = TrackingLinkClick::query()->where('tracking_link_id', $link->id)->whereNotNull('lead_id')->distinct()->pluck('lead_id');
        $leads = Lead::query()->whereIn('id', $leadIds)->latest('id')->limit(20)->get(['id', 'ulid', 'name', 'status', 'created_at']);

        return response()->json(['data' => [
            ...$this->resource($link),
            'daily' => $series,
            'mobile_share' => $link->clicks_count > 0 ? round($daily->sum('mobile') / max(1, $daily->sum('clicks')) * 100) : 0,
            'leads' => $leads->map(fn (Lead $l) => ['id' => $l->ulid, 'name' => $l->name, 'status' => $l->status?->value, 'created_at' => $l->created_at?->toIso8601String()]),
        ]]);
    }

    public function update(Request $request, TrackingLink $link): JsonResponse
    {
        $this->authorizeManage($request->user());
        $link->fill($this->validated($request, partial: true))->save();

        return response()->json(['message' => 'Tracking link updated.', 'data' => $this->resource($link)]);
    }

    public function destroy(Request $request, TrackingLink $link): JsonResponse
    {
        $this->authorizeManage($request->user());
        $link->delete();

        return response()->json(['message' => 'Tracking link deleted. Leads it brought in are kept.']);
    }

    // ───────────────────────── helpers ─────────────────────────

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$req, 'string', 'max:150'],
            'destination_url' => [$req, 'string', 'max:2000', 'url:http,https'],
            'youtube_channel_id' => ['sometimes', 'nullable', 'integer', Rule::exists('youtube_channels', 'id')->where('tenant_id', app(CurrentTenant::class)->id())],
            'video' => ['sometimes', 'nullable', 'string', 'max:300'],
            'video_title' => ['sometimes', 'nullable', 'string', 'max:191'],
            'placement' => ['sometimes', Rule::in(TrackingLink::PLACEMENTS)],
            'utm_medium' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[\w\-.]+$/'],
            'utm_campaign' => ['sometimes', 'nullable', 'string', 'max:150'],
            'utm_content' => ['sometimes', 'nullable', 'string', 'max:150'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'destination_url.url' => 'Enter a full website address starting with https://',
            'utm_medium.regex' => 'Use letters, numbers, dashes or underscores only.',
        ]);

        if (array_key_exists('video', $data)) {
            $videoId = $this->videoId($data['video']);
            if ($data['video'] && ! $videoId) {
                throw ValidationException::withMessages(['video' => 'Paste a YouTube video link (youtube.com/watch?v=…, youtu.be/…, or a Shorts link) or the 11-character video ID.']);
            }
            $data['youtube_video_id'] = $videoId;
            unset($data['video']);
        }
        if (isset($data['utm_campaign'])) {
            $data['utm_campaign'] = Str::of($data['utm_campaign'])->lower()->replaceMatches('/\s+/', '-')->limit(150, '')->toString();
        }
        if (! $partial) {
            $data['utm_medium'] ??= 'video';
            $data['placement'] ??= 'description';
        }

        return $data;
    }

    /** YouTube URL / ID → 11-char video id */
    private function videoId(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9_-]{11}$/', $value)) {
            return $value;
        }
        if (preg_match('~(?:youtube\.com/(?:watch\?(?:.*&)?v=|shorts/|live/|embed/)|youtu\.be/)([A-Za-z0-9_-]{11})~i', $value, $m)) {
            return $m[1];
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function resource(TrackingLink $l): array
    {
        return [
            'id' => $l->ulid,
            'name' => $l->name,
            'code' => $l->code,
            'short_url' => $l->shortUrl(),
            'destination_url' => $l->destination_url,
            'final_url' => $l->destinationWith(),
            'youtube_channel_id' => $l->youtube_channel_id,
            'youtube_video_id' => $l->youtube_video_id,
            'video_url' => $l->videoUrl(),
            'video_title' => $l->video_title,
            'placement' => $l->placement,
            'utm_source' => $l->utm_source,
            'utm_medium' => $l->utm_medium,
            'utm_campaign' => $l->utm_campaign,
            'utm_content' => $l->utm_content,
            'is_active' => $l->is_active,
            'clicks_count' => $l->clicks_count,
            'leads_count' => $l->leads_count,
            'conversion_rate' => $l->clicks_count > 0 ? round($l->leads_count / $l->clicks_count * 100, 1) : 0,
            'last_click_at' => $l->last_click_at?->toIso8601String(),
            'created_at' => $l->created_at?->toIso8601String(),
        ];
    }

    private function authorizeView(User $user): void
    {
        abort_unless(app(TenantPermissions::class)->hasAny($user, 'reports.view', 'lead_sources.manage', 'integrations.manage'), 403, 'You do not have permission to view tracking links.');
    }

    private function authorizeManage(User $user): void
    {
        abort_unless(app(TenantPermissions::class)->has($user, 'lead_sources.manage'), 403, 'You do not have permission to manage tracking links.');
    }
}
