<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Enums\ConversationStatus;
use App\Enums\LeadSourceType;
use App\Enums\LeadStatus;
use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\DashboardRequest;
use App\Models\Agent;
use App\Models\Contact;
use App\Models\ContactActivity;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSource;
use App\Models\Message;
use App\Models\Task;
use App\Models\User;
use App\Support\Tenancy\TenantPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/dashboard?from=&to= — customer dashboard के सारे widgets (current business का असली data)।
 *
 * Tenant isolation: हर query TenantScope से सिर्फ़ इसी business की।
 * Permissions (role से):
 *  - leads.view                       → lead widgets, sources, trend
 *  - inbox.view_all / view_assigned   → WhatsApp conversations (agent को सिर्फ़ अपनी chats)
 *  - reports.view                     → agent performance (owner/admin/manager)
 *  - contacts.view                    → contact widgets, contact activity
 *  - inbox.* (वही scope)              → WhatsApp message statistics + chart
 * जिस widget की permission नहीं, वह null आता है (UI "no access" दिखाता है)।
 *
 * हर गिनती के साथ "previous" = ठीक पहले की उतनी ही लंबी अवधि (तुलना के लिए)।
 */
class DashboardController extends Controller
{
    /** Widgets में अलग से दिखने वाले lead sources */
    private const SOURCE_WIDGETS = [
        'facebook' => LeadSourceType::FacebookAds,
        'instagram' => LeadSourceType::Instagram,
        'website' => LeadSourceType::Website,
        'whatsapp' => LeadSourceType::Whatsapp,
    ];

    private User $viewer;

    /** @return Builder<Lead> वही leads जो इस user को दिखती हैं (Lead::visibleTo) */
    private function leads(): Builder
    {
        return Lead::query()->visibleTo($this->viewer);
    }

    public function __invoke(DashboardRequest $request, TenantPermissions $permissions): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        [$from, $to] = $request->range();
        $days = (int) $from->diffInDays($to) + 1;
        $prevFrom = $from->subDays($days);
        $prevTo = $from->subMicrosecond();

        $period = [$from->utc(), $to->utc()];
        $previous = [$prevFrom->utc(), $prevTo->utc()];

        $canLeads = $permissions->has($user, 'leads.view');
        $this->viewer = $user;   // lead widgets: leads.view_all नहीं तो सिर्फ़ अपनी leads की गिनती
        $conversationScope = match (true) {
            $permissions->has($user, 'inbox.view_all') => 'all',
            $permissions->has($user, 'inbox.view_assigned') => 'assigned',
            default => null,
        };
        $canReports = $permissions->has($user, 'reports.view');
        $canTasks = $permissions->has($user, 'tasks.view');
        $canContacts = $permissions->has($user, 'contacts.view');
        $tz = $request->timezone();

        return response()->json([
            'data' => [
                'range' => [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'days' => $days,
                    'timezone' => $request->timezone(),
                    'previous_from' => $prevFrom->toDateString(),
                    'previous_to' => $prevTo->toDateString(),
                ],
                'leads' => $canLeads ? $this->leadStats($period, $previous) : null,
                'sources' => $canLeads ? $this->sourceStats($period, $previous) : null,
                'trend' => $canLeads ? $this->leadTrend($from, $to, $request->timezone()) : null,
                'conversations' => $conversationScope ? $this->conversationStats($period, $previous, $conversationScope, $user) : null,
                'agents' => $canReports ? $this->agentPerformance($period) : null,
                'follow_ups' => ($canTasks || $canLeads) ? $this->followUps($user, $canTasks, $canLeads, $request->timezone()) : null,
                'pending_follow_ups' => ($canTasks || $canLeads) ? $this->pendingFollowUps($user, $canTasks, $canLeads) : null,
                'contacts' => $canContacts ? $this->contactStats($user, $period, $previous) : null,
                'messages' => $conversationScope ? $this->messageStats($this->messages($conversationScope, $user), $period, $previous, $from, $to, $tz) : null,
                'activities' => ($canLeads || $canContacts) ? $this->recentActivities($user, $canLeads, $canContacts, $period) : null,
                'access' => [
                    'leads' => $canLeads,
                    'conversations' => $conversationScope,
                    'reports' => $canReports,
                    'tasks' => $canTasks,
                    'contacts' => $canContacts,
                ],
                'generated_at' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $period
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $previous
     * @return array<string, mixed>
     */
    private function leadStats(array $period, array $previous): array
    {
        $new = fn (array $range) => $this->leads()->whereBetween('created_at', $range)->count();
        $converted = fn (array $range) => $this->leads()
            ->where('status', LeadStatus::Converted->value)
            ->whereBetween('converted_at', $range)
            ->count();

        $newNow = $new($period);
        $convertedNow = $converted($period);
        $byStatus = $this->leads()->toBase()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        return [
            'total' => $this->leads()->count(),
            'open' => $this->leads()->whereNotIn('status', [LeadStatus::Converted->value, LeadStatus::Lost->value])->count(),
            'by_status' => collect(LeadStatus::values())->mapWithKeys(fn ($s) => [$s => (int) ($byStatus[$s] ?? 0)]),
            'new' => ['value' => $newNow, 'previous' => $new($previous)],
            'converted' => ['value' => $convertedNow, 'previous' => $converted($previous)],
            // इस अवधि में बने leads में से कितने won हुए
            'conversion_rate' => $newNow > 0
                ? round($this->leads()->whereBetween('created_at', $period)->where('status', LeadStatus::Converted->value)->count() / $newNow * 100, 1)
                : null,
            'won_value' => (float) $this->leads()->where('status', LeadStatus::Converted->value)->whereBetween('converted_at', $period)->sum('value'),
        ];
    }

    /**
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $period
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $previous
     * @return array<string, mixed>
     */
    private function sourceStats(array $period, array $previous): array
    {
        // lead_source_id → type (इसी business के sources)
        $types = LeadSource::query()->pluck('type', 'id');

        $countByType = function (array $range) use ($types): array {
            $bySource = $this->leads()->toBase()
                ->whereBetween('created_at', $range)
                ->selectRaw('lead_source_id, count(*) as c')
                ->groupBy('lead_source_id')
                ->pluck('c', 'lead_source_id');

            $result = [];
            foreach ($bySource as $sourceId => $count) {
                $type = $types[$sourceId] ?? 'unknown';
                $type = $type instanceof LeadSourceType ? $type->value : (string) $type;
                $result[$type] = ($result[$type] ?? 0) + (int) $count;
            }

            return $result;
        };

        $now = $countByType($period);
        $before = $countByType($previous);

        $widgets = [];
        foreach (self::SOURCE_WIDGETS as $key => $type) {
            $widgets[$key] = ['value' => $now[$type->value] ?? 0, 'previous' => $before[$type->value] ?? 0];
        }

        arsort($now);

        return [
            ...$widgets,
            'breakdown' => collect($now)->map(fn ($count, $type) => ['type' => $type, 'count' => $count])->values(),
        ];
    }

    /** @return array{bucket: string, points: list<array{date: string, leads: int, converted: int}>} */
    private function leadTrend(CarbonImmutable $from, CarbonImmutable $to, string $tz): array
    {
        // 62 दिन से लंबी range → हफ़्ते के हिसाब से (chart पढ़ने लायक रहे)
        $bucket = $from->diffInDays($to) + 1 > 62 ? 'week' : 'day';
        $key = fn (CarbonImmutable $d) => $bucket === 'week' ? $d->startOfWeek()->toDateString() : $d->toDateString();

        $created = $this->leads()->whereBetween('created_at', [$from->utc(), $to->utc()])->pluck('created_at')
            ->countBy(fn ($at) => $key(CarbonImmutable::instance($at)->setTimezone($tz)));
        $won = $this->leads()->where('status', LeadStatus::Converted->value)->whereBetween('converted_at', [$from->utc(), $to->utc()])->pluck('converted_at')
            ->countBy(fn ($at) => $key(CarbonImmutable::instance($at)->setTimezone($tz)));

        $points = [];
        for ($cursor = $bucket === 'week' ? $from->startOfWeek() : $from; $cursor <= $to; $cursor = $bucket === 'week' ? $cursor->addWeek() : $cursor->addDay()) {
            $k = $cursor->toDateString();
            $points[] = ['date' => $k, 'leads' => (int) ($created[$k] ?? 0), 'converted' => (int) ($won[$k] ?? 0)];
        }

        return ['bucket' => $bucket, 'points' => $points];
    }

    /**
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $period
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $previous
     * @return array<string, mixed>
     */
    private function conversationStats(array $period, array $previous, string $scope, User $user): array
    {
        $base = function () use ($scope, $user): Builder {
            $query = Conversation::query();
            if ($scope === 'assigned') {
                // Agent → सिर्फ़ उसकी अपनी chats
                $query->whereIn('assigned_agent_id', Agent::query()->where('user_id', $user->getKey())->select('id'));
            }

            return $query;
        };

        return [
            'scope' => $scope,
            'value' => $base()->whereBetween('created_at', $period)->count(),
            'previous' => $base()->whereBetween('created_at', $previous)->count(),
            'open' => $base()->whereIn('status', [ConversationStatus::Open->value, ConversationStatus::Pending->value])->count(),
            'unassigned' => $scope === 'all'
                ? $base()->whereNull('assigned_agent_id')->whereIn('status', [ConversationStatus::Open->value, ConversationStatus::Pending->value])->count()
                : null,
            'resolved' => $base()->whereBetween('resolved_at', $period)->count(),
        ];
    }

    /**
     * हर agent: इस अवधि में मिली chats, resolve कीं, पहला जवाब कितनी देर में, leads और won।
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $period
     * @return list<array<string, mixed>>
     */
    private function agentPerformance(array $period): array
    {
        $agents = Agent::query()->with('user:id,ulid,name,email')->where('is_active', true)->orderBy('display_name')->get();

        if ($agents->isEmpty()) {
            return [];
        }

        $assigned = Conversation::query()->toBase()
            ->whereBetween('created_at', $period)
            ->whereNotNull('assigned_agent_id')
            ->selectRaw('assigned_agent_id, count(*) as c, avg(case when first_response_at is not null then timestampdiff(second, created_at, first_response_at) end) as frt')
            ->groupBy('assigned_agent_id')
            ->get()
            ->keyBy('assigned_agent_id');

        $resolved = Conversation::query()->toBase()
            ->whereBetween('resolved_at', $period)
            ->whereNotNull('assigned_agent_id')
            ->selectRaw('assigned_agent_id, count(*) as c')
            ->groupBy('assigned_agent_id')
            ->pluck('c', 'assigned_agent_id');

        $userIds = $agents->pluck('user_id')->all();
        $leads = Lead::query()->toBase()
            ->whereIn('assigned_user_id', $userIds)
            ->whereBetween('created_at', $period)
            ->selectRaw('assigned_user_id, count(*) as c')
            ->groupBy('assigned_user_id')
            ->pluck('c', 'assigned_user_id');
        $won = Lead::query()->toBase()
            ->whereIn('assigned_user_id', $userIds)
            ->where('status', LeadStatus::Converted->value)
            ->whereBetween('converted_at', $period)
            ->selectRaw('assigned_user_id, count(*) as c')
            ->groupBy('assigned_user_id')
            ->pluck('c', 'assigned_user_id');

        return $agents
            ->map(function (Agent $agent) use ($assigned, $resolved, $leads, $won) {
                $row = $assigned[$agent->id] ?? null;

                return [
                    'id' => $agent->user?->ulid,
                    'name' => $agent->display_name ?: $agent->user?->name,
                    'email' => $agent->user?->email,
                    'availability' => $agent->availability?->value,
                    'conversations' => (int) ($row->c ?? 0),
                    'resolved' => (int) ($resolved[$agent->id] ?? 0),
                    'avg_first_response_seconds' => $row && $row->frt !== null ? (int) round((float) $row->frt) : null,
                    'leads' => (int) ($leads[$agent->user_id] ?? 0),
                    'won' => (int) ($won[$agent->user_id] ?? 0),
                ];
            })
            ->sortByDesc(fn ($a) => [$a['resolved'], $a['conversations'], $a['won']])
            ->values()
            ->all();
    }

    /**
     * "मेरे" follow-up reminders — मुझे assigned open tasks और lead follow-ups जो overdue हैं या आज due हैं।
     * Dashboard की date range से अलग: हमेशा "अभी" के हिसाब से।
     *
     * @return array<string, mixed>
     */
    private function followUps(User $user, bool $canTasks, bool $canLeads, string $timezone): array
    {
        $endOfToday = CarbonImmutable::now($timezone)->endOfDay()->utc();
        $limit = 8;

        $tasks = null;
        if ($canTasks) {
            $mine = fn () => Task::query()->where('assigned_user_id', $user->getKey())->whereIn('status', TaskStatus::openValues());
            $tasks = [
                'overdue' => $mine()->where('due_at', '<', now())->count(),
                'today' => $mine()->whereBetween('due_at', [now(), $endOfToday])->count(),
                'items' => $mine()->with(['lead', 'contact'])
                    ->whereNotNull('due_at')->where('due_at', '<=', $endOfToday)
                    ->orderBy('due_at')->limit($limit)->get()
                    ->map(fn (Task $t) => [
                        'id' => $t->ulid,
                        'title' => $t->title,
                        'priority' => $t->priority?->value,
                        'due_at' => $t->due_at?->toIso8601String(),
                        'is_overdue' => $t->isOverdue(),
                        'related' => match (true) {
                            $t->lead !== null => ['type' => 'lead', 'id' => $t->lead->ulid, 'name' => $t->lead->name ?: $t->lead->phone],
                            $t->contact !== null => [
                                'type' => $t->contact->customer_since ? 'customer' : 'contact',
                                'id' => $t->contact->ulid,
                                'name' => $t->contact->name ?: $t->contact->phone,
                            ],
                            default => null,
                        },
                    ])->values(),
            ];
        }

        $leads = null;
        if ($canLeads) {
            $mine = fn () => Lead::query()->where('assigned_user_id', $user->getKey())->whereIn('status', LeadStatus::openValues());
            $leads = [
                'overdue' => $mine()->where('follow_up_at', '<', now())->count(),
                'today' => $mine()->whereBetween('follow_up_at', [now(), $endOfToday])->count(),
                'items' => $mine()->whereNotNull('follow_up_at')->where('follow_up_at', '<=', $endOfToday)
                    ->orderBy('follow_up_at')->limit($limit)->get()
                    ->map(fn (Lead $l) => [
                        'id' => $l->ulid,
                        'name' => $l->name ?: $l->phone,
                        'status' => $l->status?->value,
                        'follow_up_at' => $l->follow_up_at?->toIso8601String(),
                        'is_overdue' => (bool) $l->follow_up_at?->isPast(),
                    ])->values(),
            ];
        }

        return ['tasks' => $tasks, 'leads' => $leads];
    }

    /**
     * Contacts — कुल (जो इस user को दिखते हैं), इस अवधि में नए, opt-in स्थिति।
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $period
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $previous
     * @return array<string, mixed>
     */
    private function contactStats(User $user, array $period, array $previous): array
    {
        $contacts = fn (): Builder => Contact::query()->visibleTo($user);
        $optIn = $contacts()->toBase()->selectRaw('opt_in_status, count(*) as c')->groupBy('opt_in_status')->pluck('c', 'opt_in_status');

        return [
            'total' => $contacts()->count(),
            'new' => [
                'value' => $contacts()->whereBetween('created_at', $period)->count(),
                'previous' => $contacts()->whereBetween('created_at', $previous)->count(),
            ],
            'customers' => $contacts()->whereNotNull('customer_since')->count(),
            'opted_in' => (int) ($optIn['opted_in'] ?? 0),
            'opted_out' => (int) ($optIn['opted_out'] ?? 0),
        ];
    }

    /**
     * Pending follow-ups — अभी खुले काम: open leads जिन पर follow-up date लगी है + open tasks।
     * leads.view_all वाले (owner/admin/manager) → पूरी team; बाकी → सिर्फ़ अपने।
     *
     * @return array<string, mixed>
     */
    private function pendingFollowUps(User $user, bool $canTasks, bool $canLeads): array
    {
        $team = Lead::seesAll($user);

        $leads = $canLeads
            ? fn (): Builder => Lead::query()->visibleTo($user)->whereIn('status', LeadStatus::openValues())->whereNotNull('follow_up_at')
            : null;
        $tasks = $canTasks
            ? fn (): Builder => Task::query()
                ->whereIn('status', TaskStatus::openValues())
                ->when(! $team, fn (Builder $q) => $q->where('assigned_user_id', $user->getKey()))
            : null;

        $leadCount = $leads ? $leads()->count() : 0;
        $taskCount = $tasks ? $tasks()->count() : 0;

        return [
            'scope' => $team ? 'team' : 'mine',
            'total' => $leadCount + $taskCount,
            'overdue' => ($leads ? $leads()->where('follow_up_at', '<', now())->count() : 0)
                + ($tasks ? $tasks()->where('due_at', '<', now())->count() : 0),
            'leads' => $leads ? $leadCount : null,
            'tasks' => $tasks ? $taskCount : null,
        ];
    }

    /** @return Builder<Message> WhatsApp messages — inbox scope वाला agent सिर्फ़ अपनी chats के */
    private function messages(string $scope, User $user): Builder
    {
        $query = Message::query();
        if ($scope === 'assigned') {
            $query->whereIn('conversation_id', Conversation::query()
                ->whereIn('assigned_agent_id', Agent::query()->where('user_id', $user->getKey())->select('id'))
                ->select('id'));
        }

        return $query;
    }

    /**
     * WhatsApp message statistics — सब कुछ messages table के असली status से (जो Meta webhooks भरते हैं)।
     * sent = WhatsApp ने लिया (sent + delivered + read), delivered = delivered + read।
     *
     * @param  Builder<Message>  $base
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $period
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $previous
     * @return array<string, mixed>
     */
    private function messageStats(Builder $base, array $period, array $previous, CarbonImmutable $from, CarbonImmutable $to, string $tz): array
    {
        $q = fn (): Builder => (clone $base);
        $byStatus = $q()->toBase()->where('direction', 'outbound')->whereBetween('created_at', $period)
            ->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');
        $sum = fn (string ...$statuses): int => array_sum(array_map(fn ($s) => (int) ($byStatus[$s] ?? 0), $statuses));

        $sent = $sum('sent', 'delivered', 'read');
        $delivered = $sum('delivered', 'read');
        $read = $sum('read');
        $failed = $sum('failed');
        $pending = $sum('queued', 'accepted');
        $count = fn (string $direction, array $range): int => $q()->where('direction', $direction)->whereBetween('created_at', $range)->count();

        return [
            'outbound' => ['value' => $sent + $failed + $pending, 'previous' => $count('outbound', $previous)],
            'received' => ['value' => $count('inbound', $period), 'previous' => $count('inbound', $previous)],
            'sent' => $sent,
            'delivered' => $delivered,
            'read' => $read,
            'failed' => $failed,
            'pending' => $pending,
            'templates' => $q()->where('direction', 'outbound')->whereBetween('created_at', $period)->whereNotNull('template_id')->count(),
            'campaign' => $q()->where('direction', 'outbound')->whereBetween('created_at', $period)->whereNotNull('campaign_id')->count(),
            'delivery_rate' => $sent > 0 ? round($delivered / $sent * 100, 1) : null,
            'read_rate' => $delivered > 0 ? round($read / $delivered * 100, 1) : null,
            'trend' => $this->messageTrend($q(), $from, $to, $tz),
        ];
    }

    /**
     * हर दिन / हफ़्ते: भेजे और आए messages।
     * Timestamps SQL में छोटे UTC टुकड़ों (60 या 15 मिनट) में गिने जाते हैं, फिर PHP में business के timezone
     * के दिन में जोड़े जाते हैं — लाखों messages भी PHP में नहीं आते, और IST (+5:30) जैसे offset भी सही दिन में।
     *
     * @param  Builder<Message>  $query
     * @return array{bucket: string, points: list<array{date: string, sent: int, received: int}>}
     */
    private function messageTrend(Builder $query, CarbonImmutable $from, CarbonImmutable $to, string $tz): array
    {
        [$bucket, $key, $points] = $this->buckets($from, $to);
        $minutes = ($from->getOffset() % 3600 === 0 && $to->getOffset() % 3600 === 0) ? 60 : 15;
        $epoch = CarbonImmutable::parse('2000-01-01 00:00:00', 'UTC');

        $rows = $query->toBase()
            ->whereBetween('created_at', [$from->utc(), $to->utc()])
            ->selectRaw("direction, floor(timestampdiff(minute, '2000-01-01 00:00:00', created_at) / ?) as b, count(*) as c", [$minutes])
            ->groupBy('direction', 'b')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $k = $key($epoch->addMinutes((int) $row->b * $minutes)->setTimezone($tz));
            $field = $row->direction === 'inbound' ? 'received' : 'sent';
            $counts[$k][$field] = ($counts[$k][$field] ?? 0) + (int) $row->c;
        }

        return [
            'bucket' => $bucket,
            'points' => array_map(fn (string $d) => ['date' => $d, 'sent' => $counts[$d]['sent'] ?? 0, 'received' => $counts[$d]['received'] ?? 0], $points),
        ];
    }

    /**
     * Chart के buckets — leadTrend जैसा नियम (62 दिन से लंबी range → हफ़्ते)।
     *
     * @return array{0: string, 1: \Closure(CarbonImmutable): string, 2: list<string>}
     */
    private function buckets(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $bucket = $from->diffInDays($to) + 1 > 62 ? 'week' : 'day';
        $key = fn (CarbonImmutable $d) => $bucket === 'week' ? $d->startOfWeek()->toDateString() : $d->toDateString();

        $points = [];
        for ($cursor = $bucket === 'week' ? $from->startOfWeek() : $from; $cursor <= $to; $cursor = $bucket === 'week' ? $cursor->addWeek() : $cursor->addDay()) {
            $points[] = $cursor->toDateString();
        }

        return [$bucket, $key, $points];
    }

    /**
     * Recent activities — इस अवधि की नई lead + contact activity (सिर्फ़ वही records जो user को दिखते हैं)।
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $period
     * @return list<array<string, mixed>>
     */
    private function recentActivities(User $user, bool $canLeads, bool $canContacts, array $period): array
    {
        $limit = 15;
        $items = collect();

        if ($canLeads) {
            $items = $items->concat(
                LeadActivity::query()
                    ->with(['lead:id,ulid,name,phone,deleted_at', 'user:id,name'])
                    ->when(! Lead::seesAll($user), fn (Builder $q) => $q->whereIn('lead_id', Lead::query()->withTrashed()->visibleTo($user)->select('id')))
                    ->whereBetween('created_at', $period)
                    ->latest('id')->limit($limit)->get()
                    ->map(fn (LeadActivity $a) => [
                        'id' => 'lead-'.$a->id,
                        'subject_type' => 'lead',
                        'subject_id' => $a->lead?->trashed() ? null : $a->lead?->ulid,
                        'subject_name' => $a->lead ? ($a->lead->name ?: $a->lead->phone) : null,
                        'type' => $a->type?->value,
                        'description' => $a->description,
                        'user' => $a->user?->name,
                        'at' => $a->created_at?->toIso8601String(),
                    ])
            );
        }

        if ($canContacts) {
            $items = $items->concat(
                ContactActivity::query()
                    ->with(['contact:id,ulid,name,phone,deleted_at', 'user:id,name'])
                    ->when(! Contact::seesAll($user), fn (Builder $q) => $q->whereIn('contact_id', Contact::query()->withTrashed()->visibleTo($user)->select('id')))
                    ->whereBetween('created_at', $period)
                    ->latest('id')->limit($limit)->get()
                    ->map(fn (ContactActivity $a) => [
                        'id' => 'contact-'.$a->id,
                        'subject_type' => 'contact',
                        'subject_id' => $a->contact?->trashed() ? null : $a->contact?->ulid,
                        'subject_name' => $a->contact ? ($a->contact->name ?: $a->contact->phone) : null,
                        'type' => $a->type?->value,
                        'description' => $a->description,
                        'user' => $a->user?->name,
                        'at' => $a->created_at?->toIso8601String(),
                    ])
            );
        }

        return $items->sortByDesc('at')->take($limit)->values()->all();
    }
}
