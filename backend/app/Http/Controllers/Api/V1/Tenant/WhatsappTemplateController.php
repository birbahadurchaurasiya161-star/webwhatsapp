<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Services\WhatsApp\WhatsAppTemplateService;
use App\Support\Audit;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * WhatsApp message templates (current tenant)।
 *
 *  GET    /whatsapp/templates?account=&status=&category=&search=   list (templates.view)
 *  POST   /whatsapp/templates/sync   {account_id?}                   Meta से ताज़ा list (templates.manage)
 *  POST   /whatsapp/templates                                        Meta पर नया template (review के लिए) (templates.manage)
 *  DELETE /whatsapp/templates/{ulid}                                 Meta से भी हटाओ (templates.manage)
 *  GET    /whatsapp/templates/sendable?number={id}                   inbox picker: उस number के WABA के APPROVED (inbox.reply)
 *
 * Status हमेशा Meta का; APPROVED के अलावा कुछ भेजा नहीं जा सकता।
 */
class WhatsappTemplateController extends Controller
{
    public function __construct(
        private readonly WhatsAppTemplateService $templates,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->require($request->user(), 'templates.view');
        $filters = $request->validate([
            'account' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'max:20'],
            'category' => ['nullable', 'in:MARKETING,UTILITY,AUTHENTICATION'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $list = WhatsappTemplate::query()
            ->with('account:id,name,waba_id')
            ->when($filters['account'] ?? null, fn ($q, $id) => $q->where('whatsapp_account_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', strtoupper($s)))
            ->when($filters['category'] ?? null, fn ($q, $c) => $q->where('category', $c))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where('name', 'like', '%'.addcslashes($s, '%_\\').'%'))
            ->orderBy('name')->orderBy('language')
            ->get();

        $counts = WhatsappTemplate::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json([
            'data' => $list->map(fn (WhatsappTemplate $t) => $this->present($t))->values(),
            'meta' => [
                'counts' => $counts->isEmpty() ? (object) [] : $counts,
                'accounts' => WhatsappAccount::query()->orderBy('id')->get(['id', 'name', 'waba_id', 'status'])->map(fn ($a) => ['id' => $a->id, 'name' => $a->name ?? $a->waba_id, 'status' => $a->status?->value]),
                'languages' => WhatsAppTemplateService::LANGUAGES,
                'abilities' => ['manage' => $this->permissions()->has($request->user(), 'templates.manage')],
                'last_synced_at' => WhatsappTemplate::query()->max('last_synced_at'),
            ],
        ]);
    }

    public function sync(Request $request): JsonResponse
    {
        $this->require($request->user(), 'templates.manage');
        $data = $request->validate(['account_id' => ['nullable', 'integer']]);

        $accounts = WhatsappAccount::query()->whereNotNull('access_token')
            ->when($data['account_id'] ?? null, fn ($q, $id) => $q->whereKey($id))->get();
        abort_if($accounts->isEmpty(), 422, 'Connect a WhatsApp Business Account first.');

        $total = ['created' => 0, 'updated' => 0, 'removed' => 0];
        foreach ($accounts as $account) {
            foreach ($this->templates->sync($account) as $k => $v) {
                $total[$k] += $v;
            }
        }

        return response()->json(['message' => "Templates synced from Meta: {$total['created']} new, {$total['updated']} updated, {$total['removed']} removed.", 'result' => $total]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->require($request->user(), 'templates.manage');
        $data = $request->validate([
            'whatsapp_account_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'language' => ['required', Rule::in(array_keys(WhatsAppTemplateService::LANGUAGES))],
            'category' => ['required', 'in:MARKETING,UTILITY'],
            'allow_category_change' => ['boolean'],
            'header' => ['nullable', 'array'],
            'header.format' => ['nullable', 'in:NONE,TEXT'],
            'header.text' => ['nullable', 'string', 'max:60'],
            'header.example' => ['nullable', 'string', 'max:60'],
            'body' => ['required', 'array'],
            'body.text' => ['required', 'string', 'max:1024'],
            'body.examples' => ['nullable', 'array', 'max:20'],
            'body.examples.*' => ['nullable', 'string', 'max:200'],
            'footer' => ['nullable', 'array'],
            'footer.text' => ['nullable', 'string', 'max:60'],
            'buttons' => ['nullable', 'array', 'max:10'],
            'buttons.*.type' => ['required', 'in:QUICK_REPLY,URL,PHONE_NUMBER'],
            'buttons.*.text' => ['required', 'string', 'max:25'],
            'buttons.*.url' => ['nullable', 'string', 'max:2000'],
            'buttons.*.example' => ['nullable', 'string', 'max:200'],
            'buttons.*.phone_number' => ['nullable', 'string', 'max:20'],
        ], [
            'name.regex' => 'Use only lowercase letters, numbers and underscores (e.g. order_update).',
        ]);

        $account = WhatsappAccount::query()->whereKey($data['whatsapp_account_id'])->whereNotNull('access_token')->first();
        abort_unless($account, 422, 'Choose a connected WhatsApp Business Account.');

        $template = $this->templates->create($account, $request->user(), $data);
        Audit::record($request, 'whatsapp.template.created', $template, app(CurrentTenant::class)->id(), null, ['name' => $template->name, 'language' => $template->language]);

        return response()->json([
            'message' => strtoupper((string) $template->status) === 'APPROVED'
                ? 'Template created and approved by Meta.'
                : 'Template submitted to Meta for review. Status: '.strtolower((string) $template->status).'. You can send it once Meta approves it.',
            'data' => $this->present($template->load('account:id,name,waba_id')),
        ], 201);
    }

    public function destroy(Request $request, string $template): JsonResponse
    {
        $this->require($request->user(), 'templates.manage');
        $model = WhatsappTemplate::query()->where('ulid', $template)->with('account')->firstOrFail();

        $this->templates->delete($model);
        Audit::record($request, 'whatsapp.template.deleted', $model, app(CurrentTenant::class)->id(), null, ['name' => $model->name, 'language' => $model->language]);

        return response()->json(['message' => "Template “{$model->name}” ({$model->language}) deleted from Meta."]);
    }

    public function sendable(Request $request): JsonResponse
    {
        $this->require($request->user(), 'inbox.reply');
        $data = $request->validate(['number' => ['required', 'integer']]);
        $number = WhatsappNumber::query()->findOrFail($data['number']);

        $list = WhatsappTemplate::query()
            ->where('whatsapp_account_id', $number->whatsapp_account_id)
            ->where('status', 'APPROVED')
            ->orderBy('name')
            ->get()
            ->map(fn (WhatsappTemplate $t) => $this->present($t))
            ->filter(fn ($t) => $t['sendable'])
            ->values();

        return response()->json(['data' => $list]);
    }

    // ───────────────────────── helpers ─────────────────────────

    /** @return array<string, mixed> */
    private function present(WhatsappTemplate $t): array
    {
        return [
            'id' => $t->ulid,
            'name' => $t->name,
            'language' => $t->language,
            'language_label' => WhatsAppTemplateService::LANGUAGES[$t->language] ?? $t->language,
            'category' => $t->category,
            'status' => strtoupper((string) $t->status),
            'quality_score' => $t->quality_score,
            'rejected_reason' => $t->rejected_reason,
            'account' => $t->account ? ['id' => $t->account->id, 'name' => $t->account->name ?? $t->account->waba_id] : null,
            ...$this->templates->describe($t),
            'last_synced_at' => $t->last_synced_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
        ];
    }

    /** हर request पर ताज़ा (controller instance route पर cache रहता है) */
    private function permissions(): TenantPermissions
    {
        return app(TenantPermissions::class);
    }

    private function require(User $user, string $permission): void
    {
        abort_unless($this->permissions()->has($user, $permission), 403, 'You do not have permission to perform this action.');
    }
}
