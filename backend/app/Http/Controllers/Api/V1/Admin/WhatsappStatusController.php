<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\QualityRating;
use App\Enums\WhatsappAccountStatus;
use App\Http\Controllers\Controller;
use App\Models\Scopes\TenantScope;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use App\Models\WhatsappApiLog;
use App\Models\WhatsappNumber;
use App\Models\WhatsappTemplate;
use App\Support\Monitoring\SecretMasker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Super Admin → WhatsApp: हर business का WhatsApp connection (Meta Cloud API) — सिर्फ़ पढ़ना।
 * Status / quality / template status वही जो Meta से sync हुआ (WhatsApp health check job) — हम खुद नहीं बनाते।
 * Access token कभी response में नहीं।
 */
class WhatsappStatusController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([...array_column(WhatsappAccountStatus::cases(), 'value'), 'attention'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $day = now()->subDay();
        $soon = now()->addDays(7);

        $accounts = WhatsappAccount::withoutTenantScope()
            ->with(['tenant:id,ulid,name,status', 'numbers' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)])
            ->when($data['status'] ?? null, function ($q, $status) use ($soon) {
                if ($status !== 'attention') {
                    return $q->where('status', $status);
                }

                // ध्यान चाहिए: खराब status, token जल्द expire, webhook subscribe नहीं, या कोई error
                return $q->where(fn ($q) => $q
                    ->whereIn('status', [WhatsappAccountStatus::Error, WhatsappAccountStatus::Restricted, WhatsappAccountStatus::Banned, WhatsappAccountStatus::Disconnected])
                    ->orWhere(fn ($q) => $q->whereNotNull('token_expires_at')->where('token_expires_at', '<', $soon))
                    ->orWhereNull('webhook_subscribed_at')
                    ->orWhereNotNull('last_error'));
            })
            ->when($data['search'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$term}%")->orWhere('waba_id', 'like', "%{$term}%")
                ->orWhereHas('tenant', fn ($t) => $t->where('name', 'like', "%{$term}%"))))
            ->latest('id')
            ->paginate(20);

        $ids = collect($accounts->items())->pluck('id');
        $tenantIds = collect($accounts->items())->pluck('tenant_id')->unique();
        $templates = WhatsappTemplate::withoutTenantScope()->whereIn('whatsapp_account_id', $ids)
            ->selectRaw('whatsapp_account_id, upper(status) as s, count(*) as c')->groupBy('whatsapp_account_id', 's')->get()
            ->groupBy('whatsapp_account_id');
        $apiErrors = WhatsappApiLog::withoutTenantScope()->whereIn('whatsapp_account_id', $ids)->where('success', false)
            ->where('created_at', '>=', $day)->selectRaw('whatsapp_account_id, count(*) as c')->groupBy('whatsapp_account_id')
            ->pluck('c', 'whatsapp_account_id');
        $lastWebhook = WebhookEvent::query()->whereIn('tenant_id', $tenantIds)->where('source', 'meta')
            ->selectRaw('tenant_id, max(received_at) as at')->groupBy('tenant_id')->pluck('at', 'tenant_id');

        $numbers = WhatsappNumber::withoutTenantScope();

        return response()->json([
            'data' => collect($accounts->items())->map(function (WhatsappAccount $a) use ($templates, $apiErrors, $lastWebhook, $soon) {
                $t = ($templates[$a->id] ?? collect())->pluck('c', 's');

                return [
                    'id' => $a->id,
                    'tenant' => $a->tenant ? ['id' => $a->tenant->ulid, 'name' => $a->tenant->name, 'status' => $a->tenant->status?->value] : null,
                    'name' => $a->name,
                    'waba_id' => $a->waba_id,
                    'connection_method' => $a->connection_method,
                    'status' => $a->status?->value,
                    'account_review_status' => $a->account_review_status,
                    'business_verification_status' => $a->business_verification_status,
                    'token_expires_at' => $a->token_expires_at?->toIso8601String(),
                    'token_expiring' => $a->token_expires_at !== null && $a->token_expires_at->lt($soon),
                    'webhook_subscribed_at' => $a->webhook_subscribed_at?->toIso8601String(),
                    'last_webhook_at' => isset($lastWebhook[$a->tenant_id]) ? Carbon::parse($lastWebhook[$a->tenant_id])->toIso8601String() : null,
                    'last_health_check_at' => $a->last_health_check_at?->toIso8601String(),
                    'last_synced_at' => $a->last_synced_at?->toIso8601String(),
                    'last_error' => $a->last_error ? SecretMasker::mask(mb_strimwidth($a->last_error, 0, 300, '…')) : null,
                    'api_errors_24h' => (int) ($apiErrors[$a->id] ?? 0),
                    'templates' => [
                        'approved' => (int) ($t['APPROVED'] ?? 0),
                        'pending' => (int) ($t['PENDING'] ?? 0) + (int) ($t['IN_APPEAL'] ?? 0),
                        'rejected' => (int) ($t['REJECTED'] ?? 0),
                        'other' => (int) $t->except(['APPROVED', 'PENDING', 'IN_APPEAL', 'REJECTED'])->sum(),
                    ],
                    'numbers' => $a->numbers->map(fn (WhatsappNumber $n) => [
                        'display_phone_number' => $n->display_phone_number,
                        'verified_name' => $n->verified_name,
                        'status' => $n->status?->value,
                        'quality_rating' => $n->quality_rating?->value,
                        'messaging_limit_tier' => $n->messaging_limit_tier,
                        'is_test_number' => (bool) $n->is_test_number,
                    ])->values(),
                ];
            }),
            'meta' => ['current_page' => $accounts->currentPage(), 'last_page' => $accounts->lastPage(), 'total' => $accounts->total(),
                'from' => $accounts->firstItem(), 'to' => $accounts->lastItem()],
            'summary' => [
                'accounts_by_status' => collect(WhatsappAccountStatus::cases())->mapWithKeys(fn ($s) => [$s->value => 0])
                    ->merge(WhatsappAccount::withoutTenantScope()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c)),
                'numbers_by_quality' => collect(QualityRating::cases())->mapWithKeys(fn ($s) => [$s->value => 0])
                    ->merge((clone $numbers)->selectRaw('quality_rating, count(*) as c')->groupBy('quality_rating')->pluck('c', 'quality_rating')->map(fn ($c) => (int) $c)),
                'numbers_total' => (clone $numbers)->count(),
                'token_expiring_7d' => WhatsappAccount::withoutTenantScope()->whereNotNull('token_expires_at')->where('token_expires_at', '<', $soon)->count(),
                'webhook_not_subscribed' => WhatsappAccount::withoutTenantScope()->whereNull('webhook_subscribed_at')->count(),
                'api_errors_24h' => WhatsappApiLog::withoutTenantScope()->where('success', false)->where('created_at', '>=', $day)->count(),
                'last_webhook_at' => ($at = WebhookEvent::query()->where('source', 'meta')->max('received_at'))
                    ? Carbon::parse($at)->toIso8601String() : null,
            ],
        ]);
    }
}
