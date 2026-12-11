<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\Tenant\WhatsappAccountResource;
use App\Models\Tenant;
use App\Models\WhatsappAccount;
use App\Models\WhatsappApiLog;
use App\Models\WhatsappNumber;
use App\Services\WhatsApp\Data\OnboardingPayload;
use App\Services\WhatsApp\ProviderRegistry;
use App\Services\WhatsApp\WhatsAppConnectionService;
use App\Support\Audit;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * WhatsApp Cloud API connection (current tenant)।
 *
 *  GET    /whatsapp-accounts                         accounts + numbers + platform setup + abilities  (whatsapp.view)
 *  GET    /whatsapp-accounts/{id}                                                                     (whatsapp.view)
 *  POST   /whatsapp-accounts          {waba_id, access_token, phone_number_id?}  connect               (whatsapp.manage)
 *  POST   /whatsapp-accounts/{id}/reconnect  {access_token}                                           (whatsapp.manage)
 *  POST   /whatsapp-accounts/{id}/health-check                                                        (whatsapp.manage)
 *  GET    /whatsapp-accounts/{id}/logs?failed=1        API logs (30 दिन)                               (whatsapp.manage)
 *  DELETE /whatsapp-accounts/{id}                     disconnect (token मिटता है)                      (whatsapp.manage)
 *  POST   /whatsapp-numbers/{id}/register  {pin}                                                      (whatsapp.manage)
 *  POST   /whatsapp-numbers/{id}/default                                                              (whatsapp.manage)
 *
 * Access token सिर्फ़ request body में आता है, encrypt होकर save; कभी वापस नहीं भेजा जाता।
 */
class WhatsappAccountController extends Controller
{
    public function __construct(private readonly WhatsAppConnectionService $connections) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', WhatsappAccount::class);

        return response()->json([
            'data' => WhatsappAccountResource::collection($this->accounts()),
            'meta' => [
                'setup' => $this->setup(),
                'abilities' => ['manage' => app(TenantPermissions::class)->has($request->user(), 'whatsapp.manage')],
            ],
        ]);
    }

    public function show(WhatsappAccount $whatsappAccount): WhatsappAccountResource
    {
        Gate::authorize('view', $whatsappAccount);

        return new WhatsappAccountResource($whatsappAccount->load(['numbers', 'connectedBy']));
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $data = $request->validate([
            'waba_id' => ['required', 'string', 'regex:/^\d{5,25}$/'],
            'phone_number_id' => ['nullable', 'string', 'regex:/^\d{5,25}$/'],
            'access_token' => ['required', 'string', 'min:20', 'max:1024'],
        ], [
            'waba_id.regex' => 'The WhatsApp Business Account ID contains only digits (see WhatsApp Manager / API Setup).',
            'phone_number_id.regex' => 'The phone number ID contains only digits (see API Setup in your Meta app).',
        ]);

        $account = $this->connections->connect($this->tenant(), $request->user(), $data['waba_id'], $data['access_token'], $data['phone_number_id'] ?? null);
        Audit::record($request, 'integration.whatsapp.connected', $account, $this->tenant()->getKey(), null, ['waba_id' => $account->waba_id, 'numbers' => $account->numbers->count()]);

        return $this->result($account->wasRecentlyCreated ? 'WhatsApp Business Account connected.' : 'WhatsApp Business Account connected again.', 201);
    }

    /**
     * Embedded Signup popup पूरा होने पर: { code, waba_id?, phone_number_id? } (Meta JS SDK + postMessage)।
     * Number को Cloud API पर चालू करने के लिए उसके बाद "Register" (6-digit PIN) — वही मौजूदा endpoint।
     */
    public function signup(Request $request): JsonResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $data = $request->validate([
            'code' => ['required', 'string', 'min:10', 'max:2048'],
            'waba_id' => ['nullable', 'string', 'regex:/^\d{5,25}$/'],
            'phone_number_id' => ['nullable', 'string', 'regex:/^\d{5,25}$/'],
        ]);

        $account = $this->connections->connectViaSignup($this->tenant(), $request->user(), new OnboardingPayload(
            code: $data['code'],
            wabaId: $data['waba_id'] ?? null,
            phoneNumberIds: array_values(array_filter([$data['phone_number_id'] ?? null])),
        ));
        Audit::record($request, 'integration.whatsapp.connected', $account, $this->tenant()->getKey(), null, ['waba_id' => $account->waba_id, 'numbers' => $account->numbers->count(), 'method' => 'embedded_signup']);

        return $this->result($account->wasRecentlyCreated ? 'WhatsApp Business Account connected.' : 'WhatsApp Business Account connected again.', 201);
    }

    public function reconnect(Request $request, WhatsappAccount $whatsappAccount): JsonResponse
    {
        Gate::authorize('manage', $whatsappAccount);
        $data = $request->validate(['access_token' => ['required', 'string', 'min:20', 'max:1024']]);

        $this->connections->reconnect($whatsappAccount, $request->user(), $data['access_token']);
        Audit::record($request, 'integration.whatsapp.reconnected', $whatsappAccount, $this->tenant()->getKey());

        return $this->result('WhatsApp reconnected with the new access token.');
    }

    public function healthCheck(Request $request, WhatsappAccount $whatsappAccount): JsonResponse
    {
        Gate::authorize('manage', $whatsappAccount);
        $result = $this->connections->healthCheck($whatsappAccount);

        return $this->result(match ($result) {
            'ok' => 'Connection is healthy.',
            'warning' => 'Connection works, but needs attention: '.$whatsappAccount->fresh()->last_error,
            default => 'Connection failed: '.$whatsappAccount->fresh()->last_error,
        }, tone: $result === 'ok' ? 'success' : 'error');
    }

    public function logs(Request $request, WhatsappAccount $whatsappAccount): JsonResponse
    {
        Gate::authorize('manage', $whatsappAccount);

        $logs = WhatsappApiLog::query()
            ->where('whatsapp_account_id', $whatsappAccount->id)
            ->when($request->boolean('failed'), fn ($q) => $q->where('success', false))
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json(['data' => $logs->map(fn (WhatsappApiLog $l) => [
            'id' => $l->id,
            'operation' => $l->operation,
            'method' => $l->method,
            'endpoint' => $l->endpoint,
            'http_status' => $l->http_status,
            'success' => $l->success,
            'error_kind' => $l->error_kind,
            'error_code' => $l->error_code,
            'error_message' => $l->error_message,
            'fbtrace_id' => $l->fbtrace_id,
            'duration_ms' => $l->duration_ms,
            'created_at' => $l->created_at?->toIso8601String(),
        ])]);
    }

    public function destroy(Request $request, WhatsappAccount $whatsappAccount): JsonResponse
    {
        Gate::authorize('manage', $whatsappAccount);
        $this->connections->disconnect($whatsappAccount);
        Audit::record($request, 'integration.whatsapp.disconnected', $whatsappAccount, $this->tenant()->getKey(), null, ['waba_id' => $whatsappAccount->waba_id]);

        return $this->result('WhatsApp disconnected. The access token was deleted; past conversations are kept.');
    }

    public function registerNumber(Request $request, WhatsappNumber $whatsappNumber): JsonResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        abort_unless($whatsappNumber->belongsToCurrentTenant(), 404);
        $data = $request->validate(['pin' => ['required', 'digits:6']], ['pin.digits' => 'The two-step verification PIN must be exactly 6 digits.']);

        $this->connections->registerNumber($whatsappNumber, $data['pin']);
        Audit::record($request, 'integration.whatsapp.number_registered', $whatsappNumber, $this->tenant()->getKey());

        return $this->result("{$whatsappNumber->display_phone_number} is registered on the WhatsApp Cloud API.");
    }

    public function makeDefault(Request $request, WhatsappNumber $whatsappNumber): JsonResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        abort_unless($whatsappNumber->belongsToCurrentTenant(), 404);
        $this->connections->setDefault($whatsappNumber);

        return $this->result("{$whatsappNumber->display_phone_number} is now the default sending number.");
    }

    // ───────────────────────── helpers ─────────────────────────

    private function result(string $message, int $status = 200, string $tone = 'success'): JsonResponse
    {
        return response()->json(['message' => $message, 'tone' => $tone, 'data' => WhatsappAccountResource::collection($this->accounts())], $status);
    }

    private function accounts()
    {
        return WhatsappAccount::query()->with(['numbers' => fn ($q) => $q->orderByDesc('is_default')->orderBy('id'), 'connectedBy:id,name'])->orderBy('id')->get();
    }

    /**
     * Platform (Meta app) की तैयारी — कोई secret value नहीं, सिर्फ़ set है / नहीं।
     *
     * @return array<string, mixed>
     */
    private function setup(): array
    {
        return [
            'provider_configured' => app(ProviderRegistry::class)->make()->isConfigured(),
            'app_id' => config('services.meta.app_id') ?: null,        // public value (JS SDK में भी)
            'app_secret_set' => filled(config('services.meta.app_secret')),
            'webhook_verify_token_set' => filled(config('services.meta.webhook_verify_token')),
            'embedded_signup_configured' => filled(config('whatsapp.meta.embedded_signup_config_id')),
            // Public values (Meta JS SDK popup में browser को चाहिए) — कोई secret नहीं
            'embedded_signup_config_id' => config('whatsapp.meta.embedded_signup_config_id') ?: null,
            'graph_version' => config('services.meta.graph_version'),
            'required_permissions' => config('whatsapp.meta.required_scopes'),
            'webhooks_ready' => filled(config('services.meta.app_secret')) && filled(config('services.meta.webhook_verify_token')),
            'webhook_callback_url' => route('api.v1.webhooks.meta.whatsapp'),
            'webhook_fields' => ['messages', 'message_template_status_update', 'phone_number_quality_update', 'phone_number_name_update', 'account_review_update', 'account_update'],
        ];
    }

    private function tenant(): Tenant
    {
        /** @var Tenant */
        return app(CurrentTenant::class)->get();
    }
}
