<?php

namespace App\Services\Reports;

use App\Enums\LeadStatus;
use App\Models\FacebookLeadForm;
use App\Models\FacebookPage;
use App\Models\InstagramAccount;
use App\Models\InstagramConversation;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\TrackingLink;
use App\Models\TrackingLinkClick;
use App\Models\User;
use App\Models\YoutubeChannel;
use App\Services\Instagram\InstagramMessagingService;
use App\Services\Meta\FacebookLeadImporter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * Marketing campaign analytics (Step 31) — current business (TenantScope), सिर्फ़ वही leads जो user को दिखती हैं।
 *
 * सारी संख्याएँ CRM के अपने records से हैं:
 *  - leads (source, UTM, Facebook lead ad का campaign / ad / form, Instagram ad referral)
 *  - tracking_link_clicks (YouTube links पर असली clicks)
 *  - instagram_conversations (DM threads)
 * Ad spend, impressions, reach, CTR, cost per lead जैसे metrics Meta Ads / Instagram Insights API से आते हैं, जो इस CRM
 * में connected नहीं — इसलिए वे कभी अनुमान से नहीं भरे जाते; response में साफ़ "not_available" आता है।
 *
 * Conversion rate = इस अवधि में बनी leads में से कितनी अब तक converted (cohort) — LeadSourceReport जैसा ही।
 */
class MarketingReport
{
    public const CHANNELS = ['facebook', 'instagram', 'youtube', 'google_ads', 'website', 'whatsapp', 'other'];

    private const LIMIT = 25;

    private User $viewer;

    /** @var array{0: CarbonImmutable, 1: CarbonImmutable} */
    private array $period;

    /** @return array<string, mixed> */
    public function build(User $viewer, CarbonImmutable $from, CarbonImmutable $to, string $tz): array
    {
        $this->viewer = $viewer;
        $this->period = [$from->utc(), $to->utc()];
        $days = (int) $from->diffInDays($to) + 1;
        $previous = [$from->subDays($days)->utc(), $from->subMicrosecond()->utc()];

        $summary = $this->metrics($this->aggregate($this->leads())->first());
        $before = $this->metrics($this->aggregate($this->leads($previous))->first());

        return [
            'range' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'days' => $days,
                'timezone' => $tz,
                'previous_from' => $from->subDays($days)->toDateString(),
                'previous_to' => $from->subDay()->toDateString(),
            ],
            'summary' => [...$summary, 'previous' => ['leads' => $before['leads'], 'converted' => $before['converted'], 'conversion_rate' => $before['conversion_rate']]],
            'channels' => $this->channels(),
            'sources' => $this->sources(),
            'facebook' => $this->facebook(),
            'instagram' => $this->instagram(),
            'youtube' => $this->youtube(),
            'campaigns' => $this->campaigns(),
            'daily' => $this->daily($from, $to, $tz),
            'not_available' => [
                'facebook' => ['Ad spend', 'Impressions', 'Reach', 'Link clicks', 'CTR', 'Cost per lead'],
                'instagram' => ['Reach', 'Impressions', 'Profile visits', 'Ad spend'],
                'youtube' => ['Video views and watch time for this date range (see the YouTube page for Google’s own analytics)'],
                'reason' => 'These numbers come from Meta Ads / Instagram Insights, which are not connected to this CRM. They are never estimated.',
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /** Campaign-wise leads — एक campaign (UTM source + campaign) की leads की सूची */
    public function campaignLeads(User $viewer, CarbonImmutable $from, CarbonImmutable $to, ?string $source, ?string $campaign): Collection
    {
        $this->viewer = $viewer;
        $this->period = [$from->utc(), $to->utc()];

        return $this->leads()
            ->with('source:id,name')
            ->where(fn (Builder $q) => $source === null ? $q->whereNull('utm_source') : $q->where('utm_source', $source))
            ->where(fn (Builder $q) => $campaign === null ? $q->whereNull('utm_campaign') : $q->where('utm_campaign', $campaign))
            ->latest('id')
            ->limit(200)
            ->get()
            ->map(fn (Lead $l) => [
                'id' => $l->ulid,
                'name' => $l->name ?: $l->phone,
                'phone' => $l->phone,
                'status' => $l->status?->value,
                'value' => $l->value !== null ? (float) $l->value : null,
                'source' => $l->source?->name,
                'utm_medium' => $l->utm_medium,
                'created_at' => $l->created_at?->toIso8601String(),
            ]);
    }

    /* ------------------------------------------------------------------ helpers */

    /**
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}|null  $range
     * @return Builder<Lead>
     */
    private function leads(?array $range = null): Builder
    {
        return Lead::query()->visibleTo($this->viewer)->whereBetween('leads.created_at', $range ?? $this->period);
    }

    /**
     * leads, converted, lost, value — एक SQL में
     *
     * @param  Builder<Lead>|QueryBuilder  $query
     * @return Collection<int, object>
     */
    private function aggregate(Builder|QueryBuilder $query, ?string $groupBy = null, ?int $limit = null): Collection
    {
        $base = $query instanceof Builder ? $query->toBase() : $query;
        $base->selectRaw('count(*) as leads')
            ->selectRaw('sum(case when leads.status = ? then 1 else 0 end) as converted', [LeadStatus::Converted->value])
            ->selectRaw('sum(case when leads.status = ? then 1 else 0 end) as lost', [LeadStatus::Lost->value])
            ->selectRaw('sum(case when leads.status = ? then coalesce(leads.value, 0) else 0 end) as converted_value', [LeadStatus::Converted->value]);

        if ($groupBy !== null) {
            $base->selectRaw("{$groupBy} as grp")->groupBy('grp')->orderByDesc('leads');
        }
        if ($limit !== null) {
            $base->limit($limit);
        }

        return $base->get();
    }

    /** @return array{leads: int, converted: int, lost: int, open: int, conversion_rate: float|null, converted_value: float} */
    private function metrics(?object $row): array
    {
        $leads = (int) ($row->leads ?? 0);
        $converted = (int) ($row->converted ?? 0);
        $lost = (int) ($row->lost ?? 0);

        return [
            'leads' => $leads,
            'converted' => $converted,
            'lost' => $lost,
            'open' => $leads - $converted - $lost,
            'conversion_rate' => $leads > 0 ? round($converted / $leads * 100, 1) : null,
            'converted_value' => round((float) ($row->converted_value ?? 0), 2),
        ];
    }

    /** JSON column का एक field (MySQL) — JSON null → SQL NULL */
    private function json(string $path): string
    {
        return "nullif(json_unquote(json_extract(leads.custom_attributes, '{$path}')), 'null')";
    }

    /**
     * हर lead का marketing channel — पहले पक्का निशान (Facebook lead ad / Instagram DM), फिर UTM source, फिर lead source का type।
     */
    private function channelSql(): string
    {
        $fb = FacebookLeadImporter::SOURCE;
        $ig = InstagramMessagingService::LEAD_SOURCE;

        return "case
            when leads.external_source = '{$fb}' then 'facebook'
            when leads.external_source = '{$ig}' then 'instagram'
            when lower(leads.utm_source) in ('facebook', 'fb') then 'facebook'
            when lower(leads.utm_source) in ('instagram', 'ig') then 'instagram'
            when lower(leads.utm_source) in ('youtube', 'yt') then 'youtube'
            when lower(leads.utm_source) in ('google', 'google_ads', 'adwords') then 'google_ads'
            when ls.type = 'facebook_ads' then 'facebook'
            when ls.type = 'instagram' then 'instagram'
            when ls.type = 'youtube' then 'youtube'
            when ls.type = 'google_ads' then 'google_ads'
            when ls.type = 'website' then 'website'
            when ls.type = 'whatsapp' then 'whatsapp'
            else 'other' end";
    }

    /** @param  array{0: CarbonImmutable, 1: CarbonImmutable}|null  $range */
    private function withSources(?array $range = null): QueryBuilder
    {
        return $this->leads($range)->toBase()->leftJoin('lead_sources as ls', 'ls.id', '=', 'leads.lead_source_id');
    }

    /* ------------------------------------------------------------------ sections */

    /** Channel comparison (Facebook, Instagram, YouTube …) — हर channel की leads, converted, rate, value, हिस्सा */
    private function channels(): array
    {
        $rows = $this->aggregate($this->withSources(), $this->channelSql())->keyBy('grp');
        $total = (int) $rows->sum('leads');

        return collect(self::CHANNELS)
            ->map(fn (string $c) => ['channel' => $c, ...$this->metrics($rows->get($c)), 'share' => $total > 0 ? round(((int) ($rows->get($c)->leads ?? 0)) / $total * 100, 1) : null])
            ->values()->all();
    }

    /** Lead source comparison — workspace के हर lead source की तुलना */
    private function sources(): array
    {
        $rows = $this->aggregate($this->leads(), 'leads.lead_source_id')->keyBy('grp');
        $total = (int) $rows->sum('leads');

        $list = LeadSource::query()->orderBy('name')->get(['id', 'name', 'type', 'is_active'])
            ->map(fn (LeadSource $s) => [
                'name' => $s->name,
                'type' => $s->type?->value,
                ...$this->metrics($rows->get($s->id)),
            ])
            ->filter(fn (array $r) => $r['leads'] > 0);

        if ($rows->has('') || $rows->has(null)) {
            $list->push(['name' => 'No source', 'type' => null, ...$this->metrics($rows->get('') ?? $rows->get(null))]);
        }

        return $list->sortByDesc('leads')->values()
            ->map(fn (array $r) => [...$r, 'share' => $total > 0 ? round($r['leads'] / $total * 100, 1) : null])
            ->all();
    }

    /** Facebook Lead Ads — Meta ने जो भेजा (campaign / ad set / ad / form के नाम) उसी से */
    private function facebook(): array
    {
        $fb = fn (): Builder => $this->leads()->where('external_source', FacebookLeadImporter::SOURCE);
        $group = fn (string $path) => $this->aggregate($fb(), "coalesce({$this->json($path)}, '(not set)')", self::LIMIT)
            ->map(fn ($r) => ['name' => $r->grp, ...$this->metrics($r)])->values()->all();

        $split = $this->aggregate($fb(), "case when {$this->json('$.facebook.is_organic')} = 'true' then 'organic' else 'paid' end")->keyBy('grp');
        $platform = $this->aggregate($fb(), "coalesce({$this->json('$.facebook.platform')}, 'unknown')")->keyBy('grp');

        return [
            'connected' => [
                'pages' => FacebookPage::query()->count(),
                'forms' => FacebookLeadForm::query()->count(),
            ],
            'totals' => $this->metrics($this->aggregate($fb())->first()),
            'paid' => $this->metrics($split->get('paid')),
            'organic' => $this->metrics($split->get('organic')),
            // Meta lead ads Facebook और Instagram दोनों placements पर चलते हैं — Meta 'platform' बताता है
            'platforms' => [
                'facebook' => $this->metrics($platform->get('fb')),
                'instagram' => $this->metrics($platform->get('ig')),
                'unknown' => $this->metrics($platform->get('unknown')),
            ],
            'campaigns' => $group('$.facebook.campaign'),
            'adsets' => $group('$.facebook.adset'),
            'ads' => $group('$.facebook.ad'),
            'forms' => $group('$.facebook.form'),
        ];
    }

    /** Instagram — DM से बनी leads (ad referral हो तो ad का नाम), नई conversations, और Instagram पर चले lead ads */
    private function instagram(): array
    {
        $dm = fn (): Builder => $this->leads()->where('external_source', InstagramMessagingService::LEAD_SOURCE);
        $fromAd = "upper(coalesce({$this->json('$.instagram.referral.source')}, '')) = 'ADS'";
        $split = $this->aggregate($dm(), "case when {$fromAd} then 'ads' else 'organic' end")->keyBy('grp');

        $conversations = InstagramConversation::query()->whereBetween('created_at', $this->period);

        return [
            'connected' => ['accounts' => InstagramAccount::query()->count()],
            'dm_leads' => $this->metrics($this->aggregate($dm())->first()),
            'from_ads' => $this->metrics($split->get('ads')),
            'organic' => $this->metrics($split->get('organic')),
            'conversations' => [
                'started' => (clone $conversations)->count(),
                'from_ads' => (clone $conversations)->whereRaw("upper(coalesce(nullif(json_unquote(json_extract(referral, '$.source')), 'null'), '')) = 'ADS'")->count(),
            ],
            'lead_ads' => $this->metrics($this->aggregate($this->leads()->where('external_source', FacebookLeadImporter::SOURCE)->whereRaw("{$this->json('$.facebook.platform')} = 'ig'"))->first()),
            'ads' => $this->aggregate($dm()->whereRaw($fromAd), "coalesce({$this->json('$.instagram.referral.ad_title')}, {$this->json('$.instagram.referral.ad_id')}, '(not set)')", self::LIMIT)
                ->map(fn ($r) => ['name' => $r->grp, ...$this->metrics($r)])->values()->all(),
        ];
    }

    /** YouTube — tracking links पर असली clicks → उन clicks से बनी leads → converted */
    private function youtube(): array
    {
        $links = TrackingLink::query()->where('platform', 'youtube')->get(['id', 'ulid', 'name', 'video_title', 'utm_campaign', 'placement', 'is_active']);
        $clicks = TrackingLinkClick::query()->toBase()
            ->whereIn('tracking_link_id', $links->pluck('id'))
            ->whereBetween('clicked_at', $this->period)
            ->selectRaw('tracking_link_id, count(*) as clicks, sum(is_mobile) as mobile')
            ->groupBy('tracking_link_id')->get()->keyBy('tracking_link_id');

        // इस अवधि में बनी (और user को दिखने वाली) leads जो किसी YouTube link के click से आईं
        $clickLeads = TrackingLinkClick::query()->toBase()
            ->whereIn('tracking_link_id', $links->pluck('id'))
            ->whereNotNull('lead_id')
            ->whereIn('lead_id', $this->leads()->select('leads.id'))
            ->select('tracking_link_id', 'lead_id')->distinct()->get();

        $leadStats = $clickLeads->isEmpty() ? collect() : Lead::query()->toBase()
            ->whereIn('id', $clickLeads->pluck('lead_id')->unique())
            ->get(['id', 'status', 'value'])->keyBy('id');

        $byLink = $clickLeads->groupBy('tracking_link_id');
        $rowFor = function (iterable $leadIds) use ($leadStats): array {
            $rows = collect($leadIds)->unique()->map(fn ($id) => $leadStats->get($id))->filter();
            $converted = $rows->where('status', LeadStatus::Converted->value);

            return $this->metrics((object) [
                'leads' => $rows->count(),
                'converted' => $converted->count(),
                'lost' => $rows->where('status', LeadStatus::Lost->value)->count(),
                'converted_value' => $converted->sum(fn ($r) => (float) $r->value),
            ]);
        };

        $linkRows = $links->map(function (TrackingLink $l) use ($clicks, $byLink, $rowFor) {
            $c = (int) ($clicks->get($l->id)->clicks ?? 0);
            $m = $rowFor(($byLink->get($l->id) ?? collect())->pluck('lead_id'));

            return [
                'id' => $l->ulid,
                'name' => $l->name,
                'video_title' => $l->video_title,
                'campaign' => $l->utm_campaign,
                'placement' => $l->placement,
                'clicks' => $c,
                ...$m,
                'click_to_lead_rate' => $c > 0 ? round($m['leads'] / $c * 100, 1) : null,
            ];
        })->filter(fn ($r) => $r['clicks'] > 0 || $r['leads'] > 0)->sortByDesc('clicks')->values();

        $totalClicks = (int) $clicks->sum('clicks');
        $totals = $rowFor($clickLeads->pluck('lead_id'));

        $campaigns = $linkRows->groupBy(fn ($r) => $r['campaign'] ?? '(not set)')->map(function (Collection $rows, string $name) use ($links, $byLink, $rowFor) {
            $ids = $links->filter(fn ($l) => ($l->utm_campaign ?? '(not set)') === $name)->pluck('id');
            $m = $rowFor($ids->flatMap(fn ($id) => ($byLink->get($id) ?? collect())->pluck('lead_id')));
            $c = (int) $rows->sum('clicks');

            return ['name' => $name, 'links' => $rows->count(), 'clicks' => $c, ...$m, 'click_to_lead_rate' => $c > 0 ? round($m['leads'] / $c * 100, 1) : null];
        })->sortByDesc('clicks')->values();

        return [
            'connected' => ['channels' => YoutubeChannel::query()->count(), 'links' => $links->count()],
            'clicks' => $totalClicks,
            'mobile_clicks' => (int) $clicks->sum('mobile'),
            'totals' => [...$totals, 'click_to_lead_rate' => $totalClicks > 0 ? round($totals['leads'] / $totalClicks * 100, 1) : null],
            // UTM / source से YouTube मानी गई सारी leads (link click के बिना आई भी)
            'all_leads' => $this->metrics($this->aggregate($this->withSources()->whereRaw("({$this->channelSql()}) = 'youtube'"))->first()),
            'links' => $linkRows->take(self::LIMIT)->all(),
            'campaigns' => $campaigns->take(self::LIMIT)->all(),
        ];
    }

    /** UTM campaign report + campaign-wise leads — utm_source / utm_medium / utm_campaign के हर combination की leads */
    private function campaigns(): array
    {
        $rows = $this->leads()->toBase()
            ->selectRaw('leads.utm_source as source, leads.utm_medium as medium, leads.utm_campaign as campaign')
            ->selectRaw('count(*) as leads')
            ->selectRaw('sum(case when leads.status = ? then 1 else 0 end) as converted', [LeadStatus::Converted->value])
            ->selectRaw('sum(case when leads.status = ? then 1 else 0 end) as lost', [LeadStatus::Lost->value])
            ->selectRaw('sum(case when leads.status = ? then coalesce(leads.value, 0) else 0 end) as converted_value', [LeadStatus::Converted->value])
            ->selectRaw('min(leads.created_at) as first_lead_at, max(leads.created_at) as last_lead_at')
            ->where(fn (QueryBuilder $q) => $q->whereNotNull('leads.utm_campaign')->orWhereNotNull('leads.utm_source'))
            ->groupBy('leads.utm_source', 'leads.utm_medium', 'leads.utm_campaign')
            ->orderByDesc('leads')
            ->limit(200)
            ->get();

        return [
            'rows' => $rows->map(fn ($r) => [
                'source' => $r->source,
                'medium' => $r->medium,
                'campaign' => $r->campaign,
                ...$this->metrics($r),
                'first_lead_at' => $r->first_lead_at ? CarbonImmutable::parse($r->first_lead_at, 'UTC')->toIso8601String() : null,
                'last_lead_at' => $r->last_lead_at ? CarbonImmutable::parse($r->last_lead_at, 'UTC')->toIso8601String() : null,
            ])->values()->all(),
            'without_utm' => $this->metrics($this->aggregate($this->leads()->whereNull('utm_campaign')->whereNull('utm_source'))->first()),
        ];
    }

    /**
     * Date-wise — हर दिन (62 दिन से लंबी range में हर हफ़्ता) हर channel की नई leads और उनमें से converted।
     * SQL में छोटे UTC टुकड़े (60 या 15 मिनट), फिर business timezone के दिन में (dashboard जैसा)।
     */
    private function daily(CarbonImmutable $from, CarbonImmutable $to, string $tz): array
    {
        $bucket = $from->diffInDays($to) + 1 > 62 ? 'week' : 'day';
        $key = fn (CarbonImmutable $d) => $bucket === 'week' ? $d->startOfWeek()->toDateString() : $d->toDateString();
        $minutes = ($from->getOffset() % 3600 === 0 && $to->getOffset() % 3600 === 0) ? 60 : 15;
        $epoch = CarbonImmutable::parse('2000-01-01 00:00:00', 'UTC');

        $rows = $this->withSources()
            ->selectRaw("({$this->channelSql()}) as channel")
            ->selectRaw("floor(timestampdiff(minute, '2000-01-01 00:00:00', leads.created_at) / ?) as b", [$minutes])
            ->selectRaw('count(*) as leads')
            ->selectRaw('sum(case when leads.status = ? then 1 else 0 end) as converted', [LeadStatus::Converted->value])
            ->groupBy('channel', 'b')
            ->get();

        $points = [];
        for ($cursor = $bucket === 'week' ? $from->startOfWeek() : $from; $cursor <= $to; $cursor = $bucket === 'week' ? $cursor->addWeek() : $cursor->addDay()) {
            $points[$cursor->toDateString()] = ['date' => $cursor->toDateString(), 'leads' => 0, 'converted' => 0, ...array_fill_keys(self::CHANNELS, 0)];
        }

        foreach ($rows as $row) {
            $k = $key($epoch->addMinutes((int) $row->b * $minutes)->setTimezone($tz));
            if (! isset($points[$k])) {
                continue;
            }
            $points[$k]['leads'] += (int) $row->leads;
            $points[$k]['converted'] += (int) $row->converted;
            $points[$k][$row->channel] += (int) $row->leads;
        }

        return ['bucket' => $bucket, 'points' => array_values($points)];
    }
}
