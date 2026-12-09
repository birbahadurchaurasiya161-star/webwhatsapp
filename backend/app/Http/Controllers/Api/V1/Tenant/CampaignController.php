<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Enums\CampaignRecipientStatus as R;
use App\Enums\CampaignStatus as S;
use App\Enums\LeadStatus;
use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\ContactList;
use App\Models\LeadSource;
use App\Models\User;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Services\Billing\Entitlements;
use App\Services\Campaigns\CampaignAudience;
use App\Services\Campaigns\CampaignSender;
use App\Services\Campaigns\CampaignTracker;
use App\Services\WhatsApp\WhatsAppTemplateService;
use App\Support\Audit;
use App\Support\Inbox\InboxMembers;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * WhatsApp campaigns — current tenant।
 *
 *  GET    /campaigns?status=                     list (campaigns.view)
 *  GET    /campaigns/options                     builder: numbers, templates, lists, filters (campaigns.create)
 *  POST   /campaigns/preview                     audience → eligible / excluded counts (campaigns.create)
 *  POST   /campaigns  PUT /campaigns/{id}        draft (campaigns.create)
 *  GET    /campaigns/{id}                        detail + report (campaigns.view)
 *  GET    /campaigns/{id}/recipients?status=     (campaigns.view)
 *  POST   /campaigns/{id}/schedule {send_at?}    draft → scheduled / send now (campaigns.send)
 *  POST   /campaigns/{id}/unschedule | pause | resume | cancel   (campaigns.send)
 *  DELETE /campaigns/{id}                        draft / finished (campaigns.create)
 */
class CampaignController extends Controller
{
    public function __construct(
        private readonly CampaignAudience $audience,
        private readonly CampaignSender $sender,
        private readonly CampaignTracker $tracker,
        private readonly WhatsAppTemplateService $templates,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->require($request->user(), 'campaigns.view');
        $status = $request->validate(['status' => ['nullable', 'in:draft,scheduled,running,paused,completed,canceled,failed']])['status'] ?? null;

        $page = Campaign::query()->with(['whatsappNumber:id,display_phone_number,verified_name', 'creator:id,name'])
            ->when($status, fn ($q, $s) => $q->where('status', $s))
            ->latest('id')->paginate(20);
        $counts = Campaign::query()->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status');

        return response()->json([
            'data' => collect($page->items())->map(fn (Campaign $c) => $this->present($c))->values(),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
                'counts' => $counts->isEmpty() ? (object) [] : $counts,
                'abilities' => $this->abilities($request->user()),
            ],
        ]);
    }

    public function options(Request $request): JsonResponse
    {
        $this->require($request->user(), 'campaigns.create');

        $numbers = WhatsappNumber::query()->with('account:id,name')->orderByDesc('is_default')->orderBy('id')->get()
            ->map(fn (WhatsappNumber $n) => [
                'id' => $n->id, 'name' => $n->verified_name ?: $n->display_phone_number, 'phone' => $n->display_phone_number,
                'account_id' => $n->whatsapp_account_id, 'quality' => $n->quality_rating?->value,
                'daily_limit' => $this->sender->dailyLimit($n), 'remaining_today' => min($this->sender->remainingToday($n), 10_000_000),
                'limit_known' => (bool) $n->messaging_limit_tier,
            ])->values();

        $templates = WhatsappTemplate::query()->where('status', 'APPROVED')->orderBy('name')->get()->map(function (WhatsappTemplate $t) {
            $d = $this->templates->describe($t);
            $media = in_array($d['header_format'], ['IMAGE', 'VIDEO', 'DOCUMENT', 'LOCATION'], true);

            return [
                'id' => $t->ulid, 'name' => $t->name, 'language' => $t->language, 'category' => $t->category, 'account_id' => $t->whatsapp_account_id,
                'usable' => $d['sendable'] && ! $media,
                'reason' => $media ? 'Media header templates are not supported in campaigns yet.' : $d['unsupported_reason'],
                'body' => $d['body'], 'body_variables' => $d['body_variables'], 'header_text' => $d['header_text'],
                'header_variables' => $d['header_variables'], 'footer' => $d['footer'], 'buttons' => $d['buttons'],
            ];
        })->values();

        return response()->json(['data' => [
            'numbers' => $numbers,
            'templates' => $templates,
            'lists' => ContactList::query()->orderBy('name')->get(['ulid', 'name'])->map(fn ($l) => ['id' => $l->ulid, 'name' => $l->name])->values(),
            'sources' => Contact::query()->whereNotNull('source')->distinct()->orderBy('source')->pluck('source')->values(),
            'country_codes' => Contact::query()->whereNotNull('country_code')->distinct()->orderBy('country_code')->pluck('country_code')->values(),
            'owners' => array_map(fn ($m) => ['id' => $m['id'], 'name' => $m['name']], InboxMembers::active(false)),
            'lead_statuses' => LeadStatus::values(),
            'lead_sources' => LeadSource::query()->orderBy('name')->get(['id', 'name'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values(),
            'reasons' => CampaignAudience::REASONS,
            'frequency_cap_hours' => CampaignAudience::FREQUENCY_CAP_HOURS,
        ]]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->require($request->user(), 'campaigns.create');
        $filter = $this->audienceFilter($request);
        $template = $request->input('template_id') ? WhatsappTemplate::query()->where('ulid', (string) $request->input('template_id'))->first() : null;
        $marketing = strtoupper((string) ($template?->category ?? 'MARKETING')) === 'MARKETING';

        return response()->json(['data' => [...$this->audience->preview($filter, $marketing), 'marketing' => $marketing]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->require($request->user(), 'campaigns.create');
        $data = $this->validated($request);
        app(Entitlements::class)->assertCanAdd(app(CurrentTenant::class)->get(), 'max_campaigns_per_month', 1, 'name');

        $campaign = Campaign::create([...$data, 'tenant_id' => app(CurrentTenant::class)->id(), 'status' => S::Draft,
            'created_by' => $request->user()->getKey(), 'updated_by' => $request->user()->getKey()]);
        Audit::record($request, 'campaign.created', $campaign, $campaign->tenant_id, null, ['name' => $campaign->name]);

        return response()->json(['data' => $this->present($campaign->load(['whatsappNumber', 'creator']))], 201);
    }

    public function update(Request $request, Campaign $campaign): JsonResponse
    {
        $this->require($request->user(), 'campaigns.create');
        abort_unless($campaign->status === S::Draft, 422, 'Only draft campaigns can be edited. Unschedule it first.');

        $campaign->fill([...$this->validated($request), 'updated_by' => $request->user()->getKey()])->save();

        return response()->json(['data' => $this->present($campaign->load(['whatsappNumber', 'creator']))]);
    }

    public function show(Request $request, Campaign $campaign): JsonResponse
    {
        $this->require($request->user(), 'campaigns.view');
        $campaign->load(['whatsappNumber', 'creator']);

        $skipped = CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', R::Skipped)
            ->select('skip_reason', DB::raw('count(*) as n'))->groupBy('skip_reason')->pluck('n', 'skip_reason');
        $errors = CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', R::Failed)
            ->select('error_code', 'error_message', DB::raw('count(*) as n'))->groupBy('error_code', 'error_message')->orderByDesc('n')->limit(10)->get()
            ->map(fn ($r) => ['code' => $r->error_code, 'message' => $r->error_message, 'count' => (int) $r->n]);
        $pending = CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', R::Pending)->count();
        $queued = CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', R::Queued)->count();

        return response()->json(['data' => [
            ...$this->present($campaign),
            'template_variables' => $campaign->template_variables ?? (object) [],
            'audience_filter' => $this->presentFilter((array) $campaign->audience_filter),
            'report' => [
                'pending' => $pending,
                'sending' => $queued,
                'skipped_by_reason' => $skipped->mapWithKeys(fn ($n, $k) => [$k ?: 'unknown' => (int) $n]),
                'errors' => $errors,
                'reasons' => CampaignAudience::REASONS,
            ],
            'abilities' => $this->abilities($request->user()),
        ]]);
    }

    public function recipients(Request $request, Campaign $campaign): JsonResponse
    {
        $this->require($request->user(), 'campaigns.view');
        $f = $request->validate(['status' => ['nullable', 'in:pending,queued,sent,delivered,read,failed,skipped,replied']]);

        $page = CampaignRecipient::query()->where('campaign_id', $campaign->id)->with('contact:id,ulid,name,phone')
            ->when($f['status'] ?? null, fn ($q, $s) => $s === 'replied' ? $q->whereNotNull('replied_at') : $q->where('status', $s))
            ->orderBy('id')->paginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn (CampaignRecipient $r) => [
                'id' => $r->id,
                'contact' => $r->contact ? ['id' => $r->contact->ulid, 'name' => $r->contact->name, 'phone' => $r->contact->phone] : null,
                'status' => $r->status->value,
                'skip_reason' => $r->skip_reason,
                'error_code' => $r->error_code,
                'error_message' => $r->error_message,
                'sent_at' => $r->sent_at?->toIso8601String(),
                'delivered_at' => $r->delivered_at?->toIso8601String(),
                'read_at' => $r->read_at?->toIso8601String(),
                'replied_at' => $r->replied_at?->toIso8601String(),
                'failed_at' => $r->failed_at?->toIso8601String(),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function schedule(Request $request, Campaign $campaign): JsonResponse
    {
        $this->require($request->user(), 'campaigns.send');
        abort_unless($campaign->status === S::Draft, 422, 'Only draft campaigns can be scheduled.');
        $sendAt = $request->validate(['send_at' => ['nullable', 'date', 'after:now', 'before:+60 days']])['send_at'] ?? null;

        if ($reason = $this->sender->blocker($campaign)) {
            throw ValidationException::withMessages(['campaign' => $reason]);
        }
        $marketing = strtoupper((string) $campaign->template_category) === 'MARKETING';
        $preview = $this->audience->preview((array) $campaign->audience_filter, $marketing);
        if ($preview['eligible'] === 0) {
            throw ValidationException::withMessages(['audience' => 'No contact in this audience is eligible to receive WhatsApp messages (opt-in required). Check the audience preview.']);
        }

        $campaign->forceFill([
            'status' => S::Scheduled, 'scheduled_at' => $sendAt ? Carbon::parse($sendAt) : now(),
            'pause_reason' => null, 'updated_by' => $request->user()->getKey(),
        ])->save();
        Audit::record($request, 'campaign.scheduled', $campaign, $campaign->tenant_id, null, ['scheduled_at' => $campaign->scheduled_at?->toIso8601String(), 'eligible' => $preview['eligible']]);

        // "Send now" → तुरंत snapshot + पहला batch (बाकी scheduler हर मिनट)
        if (! $sendAt) {
            $this->sender->launch($campaign) && $this->sender->tick($campaign->refresh());
        }

        return response()->json(['data' => $this->present($campaign->refresh()->load(['whatsappNumber', 'creator'])),
            'message' => $sendAt ? 'Campaign scheduled.' : 'Campaign started. Messages are sent gradually.']);
    }

    public function unschedule(Request $request, Campaign $campaign): JsonResponse
    {
        $this->require($request->user(), 'campaigns.send');
        abort_unless($campaign->status === S::Scheduled || ($campaign->status === S::Paused && ! $campaign->started_at), 422, 'Only campaigns that have not started can go back to draft.');
        $campaign->forceFill(['status' => S::Draft, 'scheduled_at' => null, 'pause_reason' => null, 'paused_at' => null])->save();

        return response()->json(['data' => $this->present($campaign->load(['whatsappNumber', 'creator']))]);
    }

    public function pause(Request $request, Campaign $campaign): JsonResponse
    {
        $this->require($request->user(), 'campaigns.send');
        abort_unless(in_array($campaign->status, [S::Running, S::Scheduled], true), 422, 'Only running or scheduled campaigns can be paused.');
        $this->tracker->pause($campaign, 'Paused by '.$request->user()->name.'.');
        Audit::record($request, 'campaign.paused', $campaign, $campaign->tenant_id);

        return response()->json(['data' => $this->present($campaign->refresh()->load(['whatsappNumber', 'creator']))]);
    }

    public function resume(Request $request, Campaign $campaign): JsonResponse
    {
        $this->require($request->user(), 'campaigns.send');
        abort_unless($campaign->status === S::Paused, 422, 'Only paused campaigns can be resumed.');
        if ($reason = $this->sender->blocker($campaign)) {
            throw ValidationException::withMessages(['campaign' => $reason]);
        }

        // शुरू नहीं हुई थी → फिर scheduled (समय निकल गया हो तो अभी); शुरू हो चुकी → running
        $campaign->forceFill($campaign->started_at
            ? ['status' => S::Running, 'pause_reason' => null, 'paused_at' => null]
            : ['status' => S::Scheduled, 'scheduled_at' => $campaign->scheduled_at?->isFuture() ? $campaign->scheduled_at : now(), 'pause_reason' => null, 'paused_at' => null])->save();
        Audit::record($request, 'campaign.resumed', $campaign, $campaign->tenant_id);

        return response()->json(['data' => $this->present($campaign->load(['whatsappNumber', 'creator']))]);
    }

    public function cancel(Request $request, Campaign $campaign): JsonResponse
    {
        $this->require($request->user(), 'campaigns.send');
        abort_unless(in_array($campaign->status, [S::Draft, S::Scheduled, S::Running, S::Paused], true), 422, 'This campaign has already finished.');

        $campaign->forceFill(['status' => S::Canceled, 'canceled_at' => now()])->save();
        CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', R::Pending)
            ->update(['status' => R::Skipped->value, 'skip_reason' => 'canceled', 'updated_at' => now()]);
        $this->tracker->recount($campaign);
        Audit::record($request, 'campaign.canceled', $campaign, $campaign->tenant_id);

        return response()->json(['data' => $this->present($campaign->refresh()->load(['whatsappNumber', 'creator']))]);
    }

    public function destroy(Request $request, Campaign $campaign): JsonResponse
    {
        $this->require($request->user(), 'campaigns.create');
        abort_unless(in_array($campaign->status, [S::Draft, S::Completed, S::Canceled, S::Failed], true), 422, 'Pause and cancel the campaign before deleting it.');
        $campaign->delete();
        Audit::record($request, 'campaign.deleted', $campaign, $campaign->tenant_id, ['name' => $campaign->name]);

        return response()->json(['message' => 'Campaign deleted.']);
    }

    // ───────────────────────── validation ─────────────────────────

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'whatsapp_number_id' => ['required', 'integer'],
            'template_id' => ['required', 'string', 'size:26'],
            'rate_per_minute' => ['nullable', 'integer', 'min:10', 'max:1000'],
        ]);

        $number = WhatsappNumber::query()->find($data['whatsapp_number_id']);
        if (! $number) {
            throw ValidationException::withMessages(['whatsapp_number_id' => 'Choose a WhatsApp number from this workspace.']);
        }
        $template = WhatsappTemplate::query()->where('ulid', $data['template_id'])->first();
        if (! $template) {
            throw ValidationException::withMessages(['template_id' => 'Choose a template.']);
        }
        if (strtoupper((string) $template->status) !== 'APPROVED') {
            throw ValidationException::withMessages(['template_id' => "Template “{$template->name}” is not approved by Meta (status: ".strtolower((string) $template->status).').']);
        }
        if ($template->whatsapp_account_id !== $number->whatsapp_account_id) {
            throw ValidationException::withMessages(['template_id' => 'This template belongs to a different WhatsApp Business Account than the chosen number.']);
        }
        $d = $this->templates->describe($template);
        if (in_array($d['header_format'], ['IMAGE', 'VIDEO', 'DOCUMENT', 'LOCATION'], true) || ! $d['sendable']) {
            throw ValidationException::withMessages(['template_id' => $d['unsupported_reason'] ?? 'Templates with a media header cannot be used in campaigns yet.']);
        }

        // Variables (placeholders की इजाज़त: {{contact.first_name}} …)
        $v = (array) $request->input('variables', []);
        $body = array_values(array_map(fn ($x) => trim(mb_substr((string) $x, 0, 200)), (array) ($v['body'] ?? [])));
        if (count($body) !== $d['body_variables'] || in_array('', $body, true)) {
            throw ValidationException::withMessages(['variables.body' => "Fill all {$d['body_variables']} body variable(s)."]);
        }
        $header = trim((string) ($v['header_text'] ?? ''));
        if ($d['header_variables'] > 0 && $header === '') {
            throw ValidationException::withMessages(['variables.header_text' => 'Fill the header variable.']);
        }
        $buttons = [];
        foreach ($d['buttons'] as $i => $b) {
            if ($b['needs_value']) {
                $val = trim((string) ($v['buttons'][$i] ?? ''));
                if ($val === '') {
                    throw ValidationException::withMessages(["variables.buttons.{$i}" => "Fill the value for button “{$b['text']}”."]);
                }
                $buttons[$i] = mb_substr($val, 0, 200);
            }
        }

        return [
            'name' => $data['name'],
            'whatsapp_number_id' => $number->id,
            'template_id' => $template->id,
            'template_name' => $template->name,
            'template_language' => $template->language,
            'template_category' => strtoupper((string) $template->category),
            'template_variables' => ['header_text' => $d['header_variables'] > 0 ? mb_substr($header, 0, 60) : null, 'body' => $body, 'buttons' => $buttons],
            'audience_filter' => $this->audienceFilter($request),
            'rate_per_minute' => $data['rate_per_minute'] ?? 60,
        ];
    }

    /** API (ulids) → stored filter (ids) — सिर्फ़ इसी workspace के */
    private function audienceFilter(Request $request): array
    {
        $a = $request->validate([
            'audience' => ['nullable', 'array'],
            'audience.list_ids' => ['nullable', 'array', 'max:50'], 'audience.list_ids.*' => ['string', 'size:26'],
            'audience.exclude_list_ids' => ['nullable', 'array', 'max:50'], 'audience.exclude_list_ids.*' => ['string', 'size:26'],
            'audience.sources' => ['nullable', 'array', 'max:50'], 'audience.sources.*' => ['string', 'max:30'],
            'audience.country_codes' => ['nullable', 'array', 'max:50'], 'audience.country_codes.*' => ['string', 'size:2'],
            'audience.owner_ids' => ['nullable', 'array', 'max:100'], 'audience.owner_ids.*' => ['string', 'size:26'],
            'audience.created_from' => ['nullable', 'date_format:Y-m-d'],
            'audience.created_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:audience.created_from'],
            'audience.active_within_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'audience.lead_statuses' => ['nullable', 'array'], 'audience.lead_statuses.*' => ['string', 'in:'.implode(',', LeadStatus::values())],
            'audience.lead_source_ids' => ['nullable', 'array', 'max:50'], 'audience.lead_source_ids.*' => ['integer'],
        ])['audience'] ?? [];

        $lists = CampaignAudience::listIds((array) ($a['list_ids'] ?? []));
        if (count($lists) !== count(array_unique((array) ($a['list_ids'] ?? [])))) {
            throw ValidationException::withMessages(['audience.list_ids' => 'Choose contact lists from this workspace.']);
        }

        return array_filter([
            'list_ids' => $lists,
            'exclude_list_ids' => CampaignAudience::listIds((array) ($a['exclude_list_ids'] ?? [])),
            'sources' => array_values((array) ($a['sources'] ?? [])),
            'country_codes' => array_values(array_map('strtoupper', (array) ($a['country_codes'] ?? []))),
            'owner_ids' => CampaignAudience::userIds((array) ($a['owner_ids'] ?? [])),
            'created_from' => $a['created_from'] ?? null,
            'created_to' => $a['created_to'] ?? null,
            'active_within_days' => $a['active_within_days'] ?? null,
            'lead_statuses' => array_values((array) ($a['lead_statuses'] ?? [])),
            'lead_source_ids' => LeadSource::query()->whereIn('id', (array) ($a['lead_source_ids'] ?? []))->pluck('id')->all(),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** stored ids → API ulids */
    private function presentFilter(array $f): array
    {
        $lists = fn (string $k) => ContactList::withTrashed()->whereIn('id', (array) ($f[$k] ?? []))->pluck('ulid')->all();

        return [
            ...$f,
            'list_ids' => $lists('list_ids'),
            'exclude_list_ids' => $lists('exclude_list_ids'),
            'owner_ids' => User::query()->whereIn('id', (array) ($f['owner_ids'] ?? []))->pluck('ulid')->all(),
        ];
    }

    // ───────────────────────── presenters ─────────────────────────

    /** @return array<string, mixed> */
    private function present(Campaign $c): array
    {
        $template = $c->template_id ? WhatsappTemplate::query()->find($c->template_id) : null;
        $delivered = $c->delivered_count;

        return [
            'id' => $c->ulid,
            'name' => $c->name,
            'status' => $c->status->value,
            'pause_reason' => $c->pause_reason,
            'number' => $c->whatsappNumber ? ['id' => $c->whatsappNumber->id, 'name' => $c->whatsappNumber->verified_name ?: $c->whatsappNumber->display_phone_number, 'phone' => $c->whatsappNumber->display_phone_number] : null,
            'template' => ['id' => $template?->ulid, 'name' => $c->template_name, 'language' => $c->template_language, 'category' => $c->template_category, 'status' => $template?->status],
            'rate_per_minute' => $c->rate_per_minute,
            'scheduled_at' => $c->scheduled_at?->toIso8601String(),
            'started_at' => $c->started_at?->toIso8601String(),
            'paused_at' => $c->paused_at?->toIso8601String(),
            'completed_at' => $c->completed_at?->toIso8601String(),
            'canceled_at' => $c->canceled_at?->toIso8601String(),
            'stats' => [
                'recipients' => $c->total_recipients,
                'sent' => $c->sent_count,
                'delivered' => $delivered,
                'read' => $c->read_count,
                'replied' => $c->replied_count,
                'failed' => $c->failed_count,
                'skipped' => $c->skipped_count,
                'delivery_rate' => $c->sent_count + $c->failed_count > 0 ? round($delivered * 100 / ($c->sent_count + $c->failed_count), 1) : null,
                'read_rate' => $delivered > 0 ? round($c->read_count * 100 / $delivered, 1) : null,
            ],
            'created_by' => $c->creator?->name,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, bool> */
    private function abilities(User $user): array
    {
        return ['create' => $this->permissions()->has($user, 'campaigns.create'), 'send' => $this->permissions()->has($user, 'campaigns.send')];
    }

    private function permissions(): TenantPermissions
    {
        return app(TenantPermissions::class);
    }

    private function require(User $user, string $permission): void
    {
        abort_unless($this->permissions()->has($user, $permission), 403, 'You do not have permission to perform this action.');
    }
}
