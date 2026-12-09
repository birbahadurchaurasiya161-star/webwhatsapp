<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Enums\LeadStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\LeadIndexRequest;
use App\Http\Requests\Tenant\LeadRequest;
use App\Http\Resources\Tenant\LeadActivityResource;
use App\Http\Resources\Tenant\LeadResource;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\User;
use App\Rules\ActiveTenantMember;
use App\Services\Billing\Entitlements;
use App\Services\Leads\LeadExporter;
use App\Services\Leads\LeadService;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * /api/v1/leads — सिर्फ़ current tenant की leads।
 *
 * Isolation: 'tenant' middleware → TenantScope → LeadPolicy (record + permission) → LeadRequest
 * (हर ID — contact, source, assigned user — इसी tenant में)। हर बदलाव LeadService से → timeline।
 */
class LeadController extends Controller
{
    private const RELATIONS = ['contact', 'source', 'assignedUser', 'creator', 'team'];

    public function __construct(private readonly LeadService $leads) {}

    public function index(LeadIndexRequest $request, TenantPermissions $permissions): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Lead::class);

        $user = $request->user();
        $leads = $request->sorted()->with(self::RELATIONS)->paginate($request->perPage())->withQueryString();

        // Status tabs: बाकी filters वही, सिर्फ़ status हटाकर गिनती
        $counts = $request->leads(withStatus: false)->toBase()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        // "मेरे" open follow-ups (banner के लिए)
        $now = CarbonImmutable::now($request->timezone());
        $mine = Lead::query()->where('assigned_user_id', $user->getKey())->whereIn('status', LeadStatus::openValues());

        return LeadResource::collection($leads)->additional(['meta' => [
            'abilities' => collect(['create', 'update', 'delete', 'assign', 'export', 'view_all'])
                ->mapWithKeys(fn (string $a) => [$a => $permissions->has($user, "leads.{$a}")])
                ->put('manage_sources', $permissions->has($user, 'lead_sources.manage'))
                ->put('view_reports', $permissions->has($user, 'reports.view')),
            'status_counts' => collect(LeadStatus::values())->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)]),
            'follow_ups' => [
                'overdue' => (clone $mine)->where('follow_up_at', '<', now())->count(),
                'today' => (clone $mine)->whereBetween('follow_up_at', [now(), $now->endOfDay()->utc()])->count(),
            ],
        ]]);
    }

    public function store(LeadRequest $request): JsonResponse
    {
        Gate::authorize('create', Lead::class);

        $data = $this->attributes($request, null);
        // Assign permission नहीं → lead बनाने वाले को ही assign
        if (! array_key_exists('assigned_user_id', $data) && Gate::denies('assign', Lead::class)) {
            $data['assigned_user_id'] = $request->user()->getKey();
        }

        // Plan की lead limit — सिर्फ़ manual; Lead Ads / forms / WhatsApp से आए leads कभी नहीं रुकते (docs/BILLING.md)
        app(Entitlements::class)->assertCanAdd(app(CurrentTenant::class)->get(), 'max_leads', 1, 'name');
        $lead = $this->leads->create($data, $request->user());

        return (new LeadResource($lead->refresh()->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    public function show(Lead $lead): LeadResource
    {
        Gate::authorize('view', $lead);

        return new LeadResource($lead->load(self::RELATIONS)->loadCount('notes'));
    }

    public function update(LeadRequest $request, Lead $lead): LeadResource
    {
        Gate::authorize('update', $lead);

        $this->leads->update($lead, $this->attributes($request, $lead), $request->user());

        return new LeadResource($lead->refresh()->load(self::RELATIONS)->loadCount('notes'));
    }

    public function destroy(Request $request, Lead $lead): JsonResponse
    {
        Gate::authorize('delete', $lead);

        $this->leads->delete($lead, $request->user());

        return response()->json(['message' => 'Lead deleted.']);
    }

    /** POST /leads/{lead}/assign  { "user_id": "<member ulid>" | null } */
    public function assign(Request $request, Lead $lead): LeadResource
    {
        Gate::authorize('update', $lead);
        $data = $request->validate(['user_id' => ['present', 'nullable', 'string', new ActiveTenantMember]], [], ['user_id' => 'team member']);

        $userId = $data['user_id'] ? User::query()->where('ulid', $data['user_id'])->value('id') : null;
        $this->authorizeAssignment($request->user(), $lead, $userId);

        $this->leads->update($lead, ['assigned_user_id' => $userId], $request->user());

        return new LeadResource($lead->refresh()->load(self::RELATIONS)->loadCount('notes'));
    }

    /** POST /leads/{lead}/convert  { "as": "contact" | "customer" } */
    public function convert(Request $request, Lead $lead): LeadResource
    {
        Gate::authorize('update', $lead);
        Gate::authorize('create', Contact::class);
        $data = $request->validate(['as' => ['required', Rule::in(['contact', 'customer'])]]);

        $this->leads->convert($lead, $data['as'], $request->user());

        return new LeadResource($lead->refresh()->load(self::RELATIONS)->loadCount('notes'));
    }

    /** GET /leads/{lead}/activities — timeline, नया पहले */
    public function activities(Request $request, Lead $lead): AnonymousResourceCollection
    {
        Gate::authorize('view', $lead);
        $perPage = min(50, max(5, (int) $request->query('per_page', 20)));

        return LeadActivityResource::collection($lead->activities()->with('user:id,ulid,name')->paginate($perPage));
    }

    /** GET /leads/export — list वाले filters → CSV */
    public function export(LeadIndexRequest $request, LeadExporter $exporter): StreamedResponse
    {
        Gate::authorize('export', Lead::class);

        return $exporter->download($request->sorted()->with(['source', 'assignedUser']), app(CurrentTenant::class)->get());
    }

    /**
     * Public ULIDs → database ids (lookups TenantScope से — दूसरे tenant का कुछ नहीं मिलता)।
     *
     * @return array<string, mixed>
     */
    private function attributes(LeadRequest $request, ?Lead $lead): array
    {
        $data = $request->validated();

        // "2026-06-16T11:00:00+05:30" → UTC Carbon (string सीधे देने पर Eloquent offset छोड़ देता है)
        foreach (['follow_up_at', 'reminder_at'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = $data[$field] ? Carbon::parse($data[$field])->utc() : null;
            }
        }

        if (array_key_exists('contact_id', $data)) {
            $data['contact_id'] = $data['contact_id']
                ? Contact::query()->where('ulid', $data['contact_id'])->firstOrFail()->getKey()
                : null;
        }

        if (array_key_exists('assigned_user_id', $data)) {
            $data['assigned_user_id'] = $data['assigned_user_id']
                ? User::query()->where('ulid', $data['assigned_user_id'])->value('id')
                : null;
            $this->authorizeAssignment($request->user(), $lead, $data['assigned_user_id']);
        }

        return $data;
    }

    /** खुद को assign करना / अपनी lead छोड़ना हर किसी को; बाकी के लिए leads.assign */
    private function authorizeAssignment(User $user, ?Lead $lead, ?int $assigneeId): void
    {
        $current = $lead?->assigned_user_id;
        if ($assigneeId === $current) {
            return;
        }
        $selfOnly = ($assigneeId === null || $assigneeId === $user->getKey())
            && ($current === null || $current === $user->getKey());

        if (! $selfOnly) {
            Gate::authorize('assign', $lead ?? Lead::class);
        }
    }
}
