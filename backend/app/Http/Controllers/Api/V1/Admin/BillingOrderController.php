<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\OrderStatus;
use App\Http\Controllers\Api\V1\Tenant\BillingController;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionOrder;
use App\Models\Tenant;
use App\Services\Billing\SubscriptionService;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Super Admin: payment requests — असली payment मिलने पर reference के साथ confirm (तभी plan active)।
 * कोई fake / automatic "paid" नहीं (docs/BILLING.md)।
 */
class BillingOrderController extends Controller
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(OrderStatus::class)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $orders = SubscriptionOrder::withoutTenantScope()
            ->with(['plan', 'tenant:id,ulid,name,email', 'confirmer:id,name'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['search'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q
                ->where('number', 'like', "%{$term}%")
                ->orWhere('payment_reference', 'like', "%{$term}%")
                ->orWhereHas('tenant', fn ($t) => $t->where('name', 'like', "%{$term}%"))))
            ->latest('id')
            ->paginate(25);

        return response()->json([
            'data' => collect($orders->items())->map(fn (SubscriptionOrder $o) => [
                ...BillingController::presentOrder($o),
                'tenant' => $o->tenant ? ['id' => $o->tenant->ulid, 'name' => $o->tenant->name, 'email' => $o->tenant->email] : null,
                'confirmed_by' => $o->confirmer?->name,
            ]),
            'meta' => ['current_page' => $orders->currentPage(), 'last_page' => $orders->lastPage(), 'total' => $orders->total(), 'from' => $orders->firstItem(), 'to' => $orders->lastItem()],
            'payment_methods' => config('billing.payment_methods'),
        ]);
    }

    public function markPaid(Request $request, string $order): JsonResponse
    {
        $model = $this->find($order);
        $data = $request->validate([
            'payment_method' => ['required', Rule::in(config('billing.payment_methods'))],
            'payment_reference' => ['required', 'string', 'min:3', 'max:191'],
            'paid_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);

        $sub = $this->subscriptions->markPaid($model, $data['payment_method'], trim($data['payment_reference']), $request->user(),
            isset($data['paid_at']) ? Carbon::parse($data['paid_at']) : null);

        Audit::record($request, 'admin.billing.order_paid', $model, $model->tenant_id,
            ['status' => OrderStatus::Pending->value],
            ['status' => OrderStatus::Paid->value, 'number' => $model->number, 'amount' => (float) $model->amount,
                'payment_method' => $data['payment_method'], 'plan' => $sub->plan?->slug]);

        return response()->json(['message' => "Payment for {$model->number} confirmed. {$sub->plan?->name} is now active."]);
    }

    public function cancel(Request $request, string $order): JsonResponse
    {
        $model = $this->find($order);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $this->subscriptions->cancelOrder($model, $data['reason']);
        Audit::record($request, 'admin.billing.order_canceled', $model, $model->tenant_id,
            ['status' => OrderStatus::Pending->value], ['status' => OrderStatus::Canceled->value, 'reason' => $data['reason']]);

        return response()->json(['message' => "Payment request {$model->number} canceled."]);
    }

    public function extendTrial(Request $request, Tenant $tenant): JsonResponse
    {
        $data = $request->validate(['trial_ends_at' => ['required', 'date', 'after:now', 'before:+1 year']]);
        $before = $tenant->trial_ends_at?->toIso8601String();
        $this->subscriptions->extendTrial($tenant, Carbon::parse($data['trial_ends_at']));
        Audit::record($request, 'admin.billing.trial_extended', $tenant, $tenant->id, ['trial_ends_at' => $before], ['trial_ends_at' => $data['trial_ends_at']]);

        return response()->json(['message' => 'Trial extended.']);
    }

    private function find(string $ulid): SubscriptionOrder
    {
        return SubscriptionOrder::withoutTenantScope()->where('ulid', $ulid)->firstOrFail();
    }
}
