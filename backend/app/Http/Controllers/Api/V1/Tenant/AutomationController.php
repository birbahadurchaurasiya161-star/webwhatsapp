<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Enums\TaskPriority;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\LeadSource;
use App\Models\User;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Services\Automation\AutomationActions;
use App\Services\Automation\AutomationEngine;
use App\Services\Automation\BusinessHours;
use App\Services\WhatsApp\WhatsAppTemplateService;
use App\Support\Audit;
use App\Support\Inbox\InboxMembers;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * WhatsApp automations (rule-based) — current tenant।
 *
 *  GET    /automations                 list + builder options (automations.view)
 *  POST   /automations                 बनाओ (automations.manage) — नई automation बंद (disabled) रहती है
 *  GET    /automations/{id}
 *  PUT    /automations/{id}
 *  PATCH  /automations/{id}/status     {is_active}
 *  DELETE /automations/{id}
 *  GET    /automations/logs?automation=&status=&trigger=   चलने का log (automations.view)
 */
class AutomationController extends Controller
{
    /** हर trigger पर कौन-से actions मायने रखते हैं */
    private const ACTIONS_BY_TRIGGER = [
        'keyword' => ['send_text', 'send_template', 'assign_conversation', 'create_lead', 'assign_lead', 'create_task'],
        'welcome' => ['send_text', 'send_template', 'assign_conversation', 'create_lead', 'assign_lead', 'create_task'],
        'outside_hours' => ['send_text', 'send_template', 'assign_conversation', 'create_lead', 'create_task'],
        'unanswered' => ['send_text', 'send_template', 'assign_conversation', 'create_task'],
        'no_customer_reply' => ['send_text', 'send_template', 'create_task'],
        'lead_created' => ['assign_lead', 'send_template', 'create_task'],
    ];

    public function __construct(private readonly WhatsAppTemplateService $templates) {}

    public function index(Request $request): JsonResponse
    {
        $this->require($request->user(), 'automations.view');

        $list = Automation::query()->with('creator:id,name')->orderByDesc('is_active')->orderBy('priority')->orderBy('id')->get();
        $manage = $this->permissions()->has($request->user(), 'automations.manage');

        return response()->json([
            'data' => $list->map(fn (Automation $a) => $this->present($a))->values(),
            'meta' => [
                'abilities' => ['manage' => $manage],
                'actions_by_trigger' => self::ACTIONS_BY_TRIGGER,
                'stop_words' => AutomationEngine::STOP_WORDS,
                'start_words' => AutomationEngine::START_WORDS,
                'max_per_hour' => AutomationActions::MAX_PER_HOUR,
                'timezone' => app(CurrentTenant::class)->get()?->timezone ?? 'UTC',
                // Builder options सिर्फ़ manage वालों को
                ...($manage ? $this->options() : []),
            ],
        ]);
    }

    public function show(Request $request, Automation $automation): JsonResponse
    {
        $this->require($request->user(), 'automations.view');

        return response()->json(['data' => $this->present($automation->load('creator:id,name'))]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->require($request->user(), 'automations.manage');
        $data = $this->validated($request);

        $automation = Automation::create([
            ...$data,
            'tenant_id' => app(CurrentTenant::class)->id(),
            'is_active' => false,   // पहले review, फिर खुद enable
            'created_by' => $request->user()->getKey(),
            'updated_by' => $request->user()->getKey(),
        ]);
        Audit::record($request, 'automation.created', $automation, $automation->tenant_id, null, ['name' => $automation->name, 'trigger' => $automation->trigger]);

        return response()->json(['data' => $this->present($automation->load('creator:id,name'))], 201);
    }

    public function update(Request $request, Automation $automation): JsonResponse
    {
        $this->require($request->user(), 'automations.manage');
        $data = $this->validated($request, $automation);

        $automation->fill([...$data, 'updated_by' => $request->user()->getKey()])->save();
        Audit::record($request, 'automation.updated', $automation, $automation->tenant_id, null, ['name' => $automation->name]);

        return response()->json(['data' => $this->present($automation->load('creator:id,name'))]);
    }

    public function setStatus(Request $request, Automation $automation): JsonResponse
    {
        $this->require($request->user(), 'automations.manage');
        $active = $request->validate(['is_active' => ['required', 'boolean']])['is_active'];

        if ($active && ! $automation->is_active) {
            // Template अब भी approved है? (Meta status बदल सकता है)
            $this->checkTemplates((array) $automation->actions);
        }
        $automation->forceFill([
            'is_active' => $active,
            // हर बार enable पर — बंद रहने के दौरान के पुराने events पर follow-ups नहीं
            'activated_at' => $active && ! $automation->is_active ? now() : $automation->activated_at,
            'updated_by' => $request->user()->getKey(),
        ])->save();
        Audit::record($request, $active ? 'automation.enabled' : 'automation.disabled', $automation, $automation->tenant_id);

        return response()->json(['data' => $this->present($automation->load('creator:id,name'))]);
    }

    public function destroy(Request $request, Automation $automation): JsonResponse
    {
        $this->require($request->user(), 'automations.manage');
        $automation->forceFill(['is_active' => false])->save();
        $automation->delete();
        Audit::record($request, 'automation.deleted', $automation, $automation->tenant_id, ['name' => $automation->name]);

        return response()->json(['message' => 'Automation deleted. Its logs are kept.']);
    }

    public function logs(Request $request): JsonResponse
    {
        $this->require($request->user(), 'automations.view');
        $f = $request->validate([
            'automation' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'in:succeeded,partial,skipped,failed'],
            'trigger' => ['nullable', 'string', 'max:30'],
        ]);

        $page = AutomationRun::query()
            ->with(['automation:id,ulid,name,deleted_at', 'contact:id,ulid,name,phone', 'conversation:id,ulid'])
            ->when($f['automation'] ?? null, function ($q, $ulid) {
                $id = Automation::withTrashed()->where('ulid', $ulid)->value('id');
                $q->where('automation_id', $id ?? 0);
            })
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['trigger'] ?? null, fn ($q, $t) => $q->where('trigger', $t))
            ->where('status', '!=', 'running')
            ->latest('id')
            ->paginate(30);

        return response()->json([
            'data' => collect($page->items())->map(fn (AutomationRun $r) => [
                'id' => $r->id,
                'automation' => $r->automation ? ['id' => $r->automation->ulid, 'name' => $r->automation->name, 'deleted' => $r->automation->trashed()] : null,
                'trigger' => $r->trigger,
                'status' => $r->status,
                'reason' => $r->reason,
                'results' => $r->results ?? [],
                'contact' => $r->contact ? ['id' => $r->contact->ulid, 'name' => $r->contact->name, 'phone' => $r->contact->phone] : null,
                'conversation_id' => $r->conversation?->ulid,
                'created_at' => $r->created_at?->toIso8601String(),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    // ───────────────────────── validation ─────────────────────────

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Automation $existing = null): array
    {
        $base = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'trigger' => ['required', Rule::in(Automation::TRIGGERS)],
            'priority' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'stop_processing' => ['nullable', 'boolean'],
            'cooldown_minutes' => ['nullable', 'integer', 'min:0', 'max:43200'],
            'conditions' => ['nullable', 'array'],
            'actions' => ['required', 'array', 'min:1', 'max:10'],
            'actions.*' => ['required', 'array'],
            'actions.*.type' => ['required', 'string'],
        ]);
        $trigger = $base['trigger'];
        $conditions = $this->conditions($trigger, (array) ($base['conditions'] ?? []));
        // validate() nested keys में से सिर्फ़ validated (type) लौटाता है — पूरे action यहाँ से, नीचे field-by-field जाँच
        $actions = $this->actions($trigger, (array) $request->input('actions'));

        return [
            'name' => $base['name'],
            'description' => $base['description'] ?? null,
            'trigger' => $trigger,
            'priority' => $base['priority'] ?? $existing?->priority ?? 100,
            'stop_processing' => $base['stop_processing'] ?? $existing?->stop_processing ?? true,
            // Welcome / keyword पर default cooldown — एक customer पर बार-बार वही जवाब नहीं
            'cooldown_minutes' => $base['cooldown_minutes'] ?? $existing?->cooldown_minutes ?? (in_array($trigger, ['keyword', 'outside_hours'], true) ? 60 : 0),
            'conditions' => $conditions,
            'actions' => $actions,
        ];
    }

    /** @return array<string, mixed> */
    private function conditions(string $trigger, array $c): array
    {
        $numberIds = WhatsappNumber::query()->pluck('id')->all();
        $out = [];
        if (in_array($trigger, Automation::INBOUND_TRIGGERS, true)) {
            $ids = array_values(array_unique(array_map('intval', (array) ($c['number_ids'] ?? []))));
            if (array_diff($ids, $numberIds)) {
                $this->fail('conditions.number_ids', 'Choose WhatsApp numbers from this workspace.');
            }
            $out['number_ids'] = $ids;
        }

        switch ($trigger) {
            case 'keyword':
                $keywords = array_values(array_unique(array_filter(array_map(fn ($k) => trim(mb_substr((string) $k, 0, 60)), (array) ($c['keywords'] ?? [])), fn ($k) => $k !== '')));
                if (! $keywords || count($keywords) > 30) {
                    $this->fail('conditions.keywords', 'Add between 1 and 30 keywords.');
                }
                $reserved = array_intersect(array_map('mb_strtolower', $keywords), [...AutomationEngine::STOP_WORDS, ...AutomationEngine::START_WORDS]);
                if ($reserved) {
                    $this->fail('conditions.keywords', '“'.implode('”, “', $reserved).'” is reserved for opt-out / opt-in and handled automatically.');
                }
                $match = (string) ($c['match'] ?? 'contains');
                if (! in_array($match, ['contains', 'exact', 'starts_with'], true)) {
                    $this->fail('conditions.match', 'Choose how keywords match.');
                }
                $out += ['keywords' => $keywords, 'match' => $match];
                break;
            case 'welcome':
                $days = (int) ($c['returning_after_days'] ?? 0);
                if ($days < 0 || $days > 365) {
                    $this->fail('conditions.returning_after_days', 'Use 0 to 365 days.');
                }
                $out['returning_after_days'] = $days;
                break;
            case 'outside_hours':
                $tz = (string) ($c['timezone'] ?? '');
                if ($tz !== '' && ! in_array($tz, timezone_identifiers_list(), true)) {
                    $this->fail('conditions.timezone', 'Choose a valid timezone.');
                }
                $days = [];
                foreach (BusinessHours::DAYS as $d) {
                    $v = $c['days'][$d] ?? null;
                    if (! is_array($v) || empty($v['from']) || empty($v['to'])) {
                        $days[$d] = null;

                        continue;
                    }
                    $from = (string) $v['from'];
                    $to = (string) $v['to'];
                    if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $from) || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$|^24:00$/', $to) || $from >= $to) {
                        $this->fail("conditions.days.{$d}", 'Opening time must be before closing time (HH:MM).');
                    }
                    $days[$d] = ['from' => $from, 'to' => $to];
                }
                if (! array_filter($days)) {
                    $this->fail('conditions.days', 'Set business hours for at least one day.');
                }
                $out += ['timezone' => $tz ?: null, 'days' => $days];
                break;
            case 'unanswered':
            case 'no_customer_reply':
                $min = (int) ($c['after_minutes'] ?? 0);
                if ($min < 5 || $min > 10080) {
                    $this->fail('conditions.after_minutes', 'Wait between 5 minutes and 7 days.');
                }
                $out['after_minutes'] = $min;
                break;
            case 'lead_created':
                $ids = array_values(array_unique(array_map('intval', (array) ($c['lead_source_ids'] ?? []))));
                if ($ids && LeadSource::query()->whereIn('id', $ids)->count() !== count($ids)) {
                    $this->fail('conditions.lead_source_ids', 'Choose lead sources from this workspace.');
                }
                $out['lead_source_ids'] = $ids;
                break;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function actions(string $trigger, array $actions): array
    {
        $allowed = self::ACTIONS_BY_TRIGGER[$trigger];
        $memberIds = array_column(InboxMembers::active(false), 'id');
        $inboxIds = array_column(InboxMembers::active(), 'id');
        $out = [];

        foreach (array_values($actions) as $i => $a) {
            $type = (string) ($a['type'] ?? '');
            $key = "actions.{$i}";
            if (! in_array($type, $allowed, true)) {
                $this->fail("{$key}.type", 'This action is not available for the chosen trigger.');
            }

            switch ($type) {
                case 'send_text':
                    $text = trim((string) ($a['text'] ?? ''));
                    if ($text === '' || mb_strlen($text) > 1000) {
                        $this->fail("{$key}.text", 'Write a message (up to 1000 characters).');
                    }
                    $out[] = ['type' => $type, 'text' => $text];
                    break;
                case 'send_template':
                    $out[] = $this->templateAction($a, $key);
                    break;
                case 'assign_conversation':
                case 'assign_lead':
                    $ids = array_values(array_unique(array_map('strval', (array) ($a['user_ids'] ?? []))));
                    $pool = $type === 'assign_conversation' ? $inboxIds : $memberIds;
                    if (! $ids || array_diff($ids, $pool)) {
                        $this->fail("{$key}.user_ids", $type === 'assign_conversation'
                            ? 'Choose active teammates who can use the inbox.'
                            : 'Choose active teammates.');
                    }
                    $out[] = ['type' => $type, 'user_ids' => $ids, 'only_if_unassigned' => (bool) ($a['only_if_unassigned'] ?? true)];
                    break;
                case 'create_lead':
                    $ids = array_values(array_unique(array_map('strval', (array) ($a['user_ids'] ?? []))));
                    if (array_diff($ids, $memberIds)) {
                        $this->fail("{$key}.user_ids", 'Choose active teammates.');
                    }
                    $out[] = ['type' => $type, 'user_ids' => $ids];
                    break;
                case 'create_task':
                    $assignTo = (string) ($a['assign_to'] ?? 'chat_assignee');
                    if (! in_array($assignTo, ['chat_assignee', 'lead_owner', 'user'], true)) {
                        $this->fail("{$key}.assign_to", 'Choose who gets the reminder.');
                    }
                    if ($assignTo === 'user' && ! in_array((string) ($a['user_id'] ?? ''), $memberIds, true)) {
                        $this->fail("{$key}.user_id", 'Choose an active teammate.');
                    }
                    $title = trim((string) ($a['title'] ?? ''));
                    if ($title === '' || mb_strlen($title) > 200) {
                        $this->fail("{$key}.title", 'Write a reminder title (up to 200 characters).');
                    }
                    $due = (int) ($a['due_in_minutes'] ?? 60);
                    if ($due < 0 || $due > 43200) {
                        $this->fail("{$key}.due_in_minutes", 'Due time must be within 30 days.');
                    }
                    $priority = TaskPriority::tryFrom((string) ($a['priority'] ?? 'medium'))?->value ?? 'medium';
                    $out[] = ['type' => $type, 'title' => $title, 'assign_to' => $assignTo, 'user_id' => $assignTo === 'user' ? (string) $a['user_id'] : null, 'due_in_minutes' => $due, 'priority' => $priority];
                    break;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function templateAction(array $a, string $key): array
    {
        $template = WhatsappTemplate::query()->where('ulid', (string) ($a['template_id'] ?? ''))->first();
        if (! $template) {
            $this->fail("{$key}.template_id", 'Choose a template.');
        }
        $this->assertTemplateUsable($template, "{$key}.template_id");
        $d = $this->templates->describe($template);

        $body = array_values(array_map(fn ($v) => trim(mb_substr((string) $v, 0, 200)), (array) ($a['variables']['body'] ?? [])));
        if (count($body) !== $d['body_variables'] || in_array('', $body, true)) {
            $this->fail("{$key}.variables.body", "Fill all {$d['body_variables']} body variable(s).");
        }
        $header = trim((string) ($a['variables']['header_text'] ?? ''));
        if ($d['header_variables'] > 0 && $header === '') {
            $this->fail("{$key}.variables.header_text", 'Fill the header variable.');
        }
        $buttons = [];
        foreach ($d['buttons'] as $bi => $b) {
            if ($b['needs_value']) {
                $v = trim((string) ($a['variables']['buttons'][$bi] ?? ''));
                if ($v === '') {
                    $this->fail("{$key}.variables.buttons.{$bi}", "Fill the value for button “{$b['text']}”.");
                }
                $buttons[$bi] = mb_substr($v, 0, 200);
            }
        }

        return [
            'type' => 'send_template',
            'template_id' => $template->ulid,
            'template_name' => $template->name,
            'variables' => ['header_text' => $d['header_variables'] > 0 ? mb_substr($header, 0, 60) : null, 'body' => $body, 'buttons' => $buttons],
        ];
    }

    private function assertTemplateUsable(WhatsappTemplate $template, string $field): void
    {
        if (strtoupper((string) $template->status) !== 'APPROVED') {
            $this->fail($field, "Template “{$template->name}” is not approved by Meta (status: ".strtolower((string) $template->status).'). Only approved templates can be used.');
        }
        $d = $this->templates->describe($template);
        if (in_array($d['header_format'], ['IMAGE', 'VIDEO', 'DOCUMENT', 'LOCATION'], true)) {
            $this->fail($field, 'Templates with a media header cannot be used in automations yet.');
        }
        if (! $d['sendable']) {
            $this->fail($field, $d['unsupported_reason'] ?? 'This template cannot be sent.');
        }
    }

    private function checkTemplates(array $actions): void
    {
        foreach ($actions as $i => $a) {
            if (($a['type'] ?? null) !== 'send_template') {
                continue;
            }
            $template = WhatsappTemplate::query()->where('ulid', (string) ($a['template_id'] ?? ''))->first();
            if (! $template) {
                $this->fail('is_active', 'A template used by this automation no longer exists. Edit the automation first.');
            }
            $this->assertTemplateUsable($template, 'is_active');
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    // ───────────────────────── presenters ─────────────────────────

    /** @return array<string, mixed> */
    private function options(): array
    {
        $approved = WhatsappTemplate::query()->where('status', 'APPROVED')->orderBy('name')->get()
            ->map(function (WhatsappTemplate $t) {
                $d = $this->templates->describe($t);
                $media = in_array($d['header_format'], ['IMAGE', 'VIDEO', 'DOCUMENT', 'LOCATION'], true);

                return [
                    'id' => $t->ulid, 'name' => $t->name, 'language' => $t->language, 'category' => $t->category,
                    'usable' => $d['sendable'] && ! $media,
                    'reason' => $media ? 'Media header templates are not supported in automations yet.' : $d['unsupported_reason'],
                    'body' => $d['body'], 'body_variables' => $d['body_variables'],
                    'header_text' => $d['header_text'], 'header_variables' => $d['header_variables'],
                    'footer' => $d['footer'], 'buttons' => $d['buttons'],
                ];
            })->values();

        return [
            'templates' => $approved,
            'members' => array_map(fn ($m) => ['id' => $m['id'], 'name' => $m['name'], 'inbox' => $m['scope'] !== 'none'], InboxMembers::active(false)),
            'numbers' => WhatsappNumber::query()->orderByDesc('is_default')->orderBy('id')->get()->map(fn (WhatsappNumber $n) => ['id' => $n->id, 'name' => $n->verified_name ?: $n->display_phone_number, 'phone' => $n->display_phone_number])->values(),
            'lead_sources' => LeadSource::query()->orderBy('name')->get(['id', 'name'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function present(Automation $a): array
    {
        return [
            'id' => $a->ulid,
            'name' => $a->name,
            'description' => $a->description,
            'trigger' => $a->trigger,
            'conditions' => $a->conditions ?? (object) [],
            'actions' => $a->actions ?? [],
            'is_active' => $a->is_active,
            'priority' => $a->priority,
            'stop_processing' => $a->stop_processing,
            'cooldown_minutes' => $a->cooldown_minutes,
            'runs_count' => $a->runs_count,
            'failures_count' => $a->failures_count,
            'last_run_at' => $a->last_run_at?->toIso8601String(),
            'activated_at' => $a->activated_at?->toIso8601String(),
            'created_by' => $a->creator?->name,
            'updated_at' => $a->updated_at?->toIso8601String(),
        ];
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
