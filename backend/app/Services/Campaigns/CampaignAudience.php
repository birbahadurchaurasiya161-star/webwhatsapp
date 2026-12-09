<?php

namespace App\Services\Campaigns;

use App\Enums\CampaignRecipientStatus;
use App\Enums\OptInStatus;
use App\Models\Contact;
use App\Models\ContactList;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Campaign audience: lists + filters → contacts; फिर हर contact की eligibility (WhatsApp policy)।
 *
 * audience_filter (campaigns.audience_filter):
 *  list_ids[], exclude_list_ids[], sources[], country_codes[], owner_ids[], created_from, created_to (Y-m-d),
 *  active_within_days, lead_statuses[], lead_source_ids[]
 *
 * Eligible = सिर्फ़ ये (क्रम में पहला कारण log होता है):
 *  unsubscribed       opted out (STOP / खुद बताया) — कभी नहीं
 *  no_opt_in          opt-in दर्ज नहीं — business-initiated message के लिए WhatsApp opt-in माँगता है
 *  invalid_phone      E.164 नहीं
 *  stopped_marketing  Meta 131050: customer ने WhatsApp में आपके marketing messages बंद किए (MARKETING template)
 *  us_marketing_paused  Meta US (+1) numbers पर marketing templates deliver नहीं करता (MARKETING)
 *  recently_messaged  पिछले 24 घंटे में किसी campaign का MARKETING message मिला (frequency cap — per-user limits / spam reports से बचाव)
 */
class CampaignAudience
{
    public const REASONS = [
        'unsubscribed' => 'Unsubscribed (opted out)',
        'no_opt_in' => 'No WhatsApp opt-in recorded',
        'invalid_phone' => 'Invalid phone number',
        'stopped_marketing' => 'Stopped marketing messages in WhatsApp',
        'us_marketing_paused' => 'US number — WhatsApp does not deliver marketing templates to the US',
        'recently_messaged' => 'Got a marketing campaign message in the last 24 hours',
        'canceled' => 'Campaign was canceled before sending',
    ];

    /** +1 वाले non-US देश — country_code इनमें हो तो US नहीं माना जाता */
    private const NANP_NON_US = ['CA', 'AG', 'AI', 'AS', 'BB', 'BM', 'BS', 'DM', 'DO', 'GD', 'GU', 'JM', 'KN', 'KY', 'LC', 'MP', 'MS', 'PR', 'SX', 'TC', 'TT', 'VC', 'VG', 'VI'];

    public const FREQUENCY_CAP_HOURS = 24;

    /** Lists + filters से मिलने वाले contacts (policy से पहले) */
    public function query(array $f): Builder
    {
        $tz = app(CurrentTenant::class)->get()?->timezone ?: 'UTC';
        $ids = fn (string $k) => array_values(array_filter(array_map('intval', (array) ($f[$k] ?? []))));

        return Contact::query()
            ->when($ids('list_ids'), fn (Builder $q, array $lists) => $q->whereIn('id', DB::table('contact_list_members')->select('contact_id')->whereIn('contact_list_id', $lists)))
            ->when($ids('exclude_list_ids'), fn (Builder $q, array $lists) => $q->whereNotIn('id', DB::table('contact_list_members')->select('contact_id')->whereIn('contact_list_id', $lists)))
            ->when(array_filter((array) ($f['sources'] ?? [])), fn (Builder $q, array $s) => $q->whereIn('source', $s))
            ->when(array_filter((array) ($f['country_codes'] ?? [])), fn (Builder $q, array $c) => $q->whereIn('country_code', array_map('strtoupper', $c)))
            ->when($ids('owner_ids'), fn (Builder $q, array $o) => $q->whereIn('owner_user_id', $o))
            ->when($f['created_from'] ?? null, fn (Builder $q, string $d) => $q->where('created_at', '>=', CarbonImmutable::createFromFormat('Y-m-d', $d, $tz)->startOfDay()->utc()))
            ->when($f['created_to'] ?? null, fn (Builder $q, string $d) => $q->where('created_at', '<=', CarbonImmutable::createFromFormat('Y-m-d', $d, $tz)->endOfDay()->utc()))
            ->when((int) ($f['active_within_days'] ?? 0) > 0, fn (Builder $q) => $q->where('last_message_at', '>=', now()->subDays((int) $f['active_within_days'])))
            ->when(array_filter((array) ($f['lead_statuses'] ?? [])) || $ids('lead_source_ids'), function (Builder $q) use ($f, $ids) {
                $q->whereHas('leads', fn (Builder $l) => $l
                    ->when(array_filter((array) ($f['lead_statuses'] ?? [])), fn (Builder $l, array $s) => $l->whereIn('status', $s))
                    ->when($ids('lead_source_ids'), fn (Builder $l, array $s) => $l->whereIn('lead_source_id', $s)));
            });
    }

    /**
     * Preview: कितने match, कितने eligible, बाकी किस कारण बाहर।
     *
     * @return array{matched: int, eligible: int, excluded: array<string, int>, sample: list<array<string, mixed>>}
     */
    public function preview(array $filter, bool $marketing): array
    {
        $recent = $marketing ? $this->recentlyMessaged() : [];
        $out = ['matched' => 0, 'eligible' => 0, 'excluded' => [], 'sample' => []];

        $this->query($filter)->select(['id', 'ulid', 'name', 'phone', 'country_code', 'opt_in_status', 'marketing_opted_out_at'])
            ->chunkById(1000, function ($contacts) use (&$out, $marketing, $recent) {
                foreach ($contacts as $c) {
                    $out['matched']++;
                    $reason = $this->reason($c, $marketing, $recent);
                    if ($reason) {
                        $out['excluded'][$reason] = ($out['excluded'][$reason] ?? 0) + 1;
                    } else {
                        $out['eligible']++;
                        if (count($out['sample']) < 5) {
                            $out['sample'][] = ['id' => $c->ulid, 'name' => $c->name, 'phone' => $c->phone];
                        }
                    }
                }
            });

        return $out;
    }

    /** null = eligible */
    public function reason(Contact $c, bool $marketing, array $recentlyMessaged = []): ?string
    {
        return match (true) {
            $c->opt_in_status === OptInStatus::OptedOut => 'unsubscribed',
            $c->opt_in_status !== OptInStatus::OptedIn => 'no_opt_in',
            ! preg_match('/^\+[1-9]\d{7,14}$/', (string) $c->phone) => 'invalid_phone',
            $marketing && $c->marketing_opted_out_at !== null => 'stopped_marketing',
            $marketing && $this->isUsNumber($c) => 'us_marketing_paused',
            $marketing && isset($recentlyMessaged[$c->id]) => 'recently_messaged',
            default => null,
        };
    }

    public function isUsNumber(Contact $c): bool
    {
        $cc = strtoupper((string) $c->country_code);
        if ($cc === 'US') {
            return true;
        }

        // +1 और देश पता नहीं → सावधानी से US माना (marketing नहीं भेजा जाता)
        return str_starts_with((string) $c->phone, '+1') && ! in_array($cc, self::NANP_NON_US, true);
    }

    /**
     * पिछले 24 घंटे में किसी (दूसरी) campaign का MARKETING message पाने वाले contacts।
     *
     * @return array<int, true>
     */
    public function recentlyMessaged(?int $exceptCampaignId = null): array
    {
        return DB::table('campaign_recipients as r')
            ->join('campaigns as c', 'c.id', '=', 'r.campaign_id')
            ->where('r.tenant_id', app(CurrentTenant::class)->id())
            ->where('c.template_category', 'MARKETING')
            ->when($exceptCampaignId, fn ($q, $id) => $q->where('r.campaign_id', '!=', $id))
            ->whereIn('r.status', [CampaignRecipientStatus::Queued->value, CampaignRecipientStatus::Sent->value, CampaignRecipientStatus::Delivered->value, CampaignRecipientStatus::Read->value])
            ->where('r.updated_at', '>=', now()->subHours(self::FREQUENCY_CAP_HOURS))
            ->pluck('r.contact_id')
            ->flip()
            ->map(fn () => true)
            ->all();
    }

    /** API ulids → ids (सिर्फ़ इस workspace के) */
    public static function listIds(array $ulids): array
    {
        return $ulids ? ContactList::query()->whereIn('ulid', $ulids)->pluck('id')->all() : [];
    }

    public static function userIds(array $ulids): array
    {
        return $ulids ? User::query()->whereIn('ulid', $ulids)->whereHas('memberships', fn ($q) => $q->where('tenant_id', app(CurrentTenant::class)->id()))->pluck('id')->all() : [];
    }
}
