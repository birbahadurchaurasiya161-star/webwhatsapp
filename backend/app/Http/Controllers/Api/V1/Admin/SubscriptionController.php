<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\OrderStatus;
use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Super Admin → Subscriptions: हर business की अभी की subscription (सबसे नई row) — filter, renewal / trial ख़त्म होने की तारीख।
 * बदलाव (plan बदलना, trial बढ़ाना) business detail page से — वहीं audit होता है।
 */
class SubscriptionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(array_column(SubscriptionStatus::cases(), 'value'))],
            'plan' => ['nullable', 'string', 'max:64'],
            'expiring' => ['nullable', 'integer', Rule::in([7, 14, 30])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $current = fn (): Builder => Subscription::withoutTenantScope()
            ->whereIn('id', Subscription::withoutTenantScope()->selectRaw('max(id)')->groupBy('tenant_id'));

        $subs = $current()
            ->with(['plan:id,name,slug', 'scheduledPlan:id,name', 'tenant:id,ulid,name,email,status'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['plan'] ?? null, fn ($q, $slug) => $q->whereHas('plan', fn ($p) => $p->where('slug', $slug)))
            ->when($data['expiring'] ?? null, fn ($q, $days) => $q->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', SubscriptionStatus::Trialing)->whereBetween('trial_ends_at', [now(), now()->addDays((int) $days)]))
                ->orWhere(fn ($q) => $q->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::PastDue])->whereBetween('current_period_end', [now(), now()->addDays((int) $days)]))))
            ->when($data['search'] ?? null, fn ($q, $term) => $q->whereHas('tenant', fn ($t) => $t
                ->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%")))
            ->orderByRaw('coalesce(trial_ends_at, current_period_end) is null, coalesce(trial_ends_at, current_period_end) asc')
            ->paginate(25);

        $openOrders = SubscriptionOrder::withoutTenantScope()->where('status', OrderStatus::Pending)
            ->whereIn('tenant_id', collect($subs->items())->pluck('tenant_id'))->get(['tenant_id', 'number', 'amount'])->keyBy('tenant_id');

        $byStatus = collect(SubscriptionStatus::cases())->mapWithKeys(fn ($s) => [$s->value => 0])
            ->merge($current()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->map(fn ($c) => (int) $c));

        return response()->json([
            'data' => collect($subs->items())->map(fn (Subscription $s) => [
                'id' => $s->id,
                'tenant' => $s->tenant ? ['id' => $s->tenant->ulid, 'name' => $s->tenant->name, 'email' => $s->tenant->email, 'status' => $s->tenant->status?->value] : null,
                'plan' => $s->plan ? ['name' => $s->plan->name, 'slug' => $s->plan->slug] : null,
                'status' => $s->status?->value,
                'billing_cycle' => $s->billing_cycle?->value,
                'amount' => (float) $s->amount,
                'currency' => $s->currency,
                'trial_ends_at' => $s->trial_ends_at?->toIso8601String(),
                'current_period_end' => $s->current_period_end?->toIso8601String(),
                'canceled_at' => $s->canceled_at?->toIso8601String(),
                'scheduled_change' => $s->scheduledPlan ? ['plan' => $s->scheduledPlan->name, 'billing_cycle' => $s->scheduled_billing_cycle?->value, 'at' => $s->scheduled_at?->toIso8601String()] : null,
                'open_order' => isset($openOrders[$s->tenant_id]) ? ['number' => $openOrders[$s->tenant_id]->number, 'amount' => (float) $openOrders[$s->tenant_id]->amount] : null,
            ]),
            'meta' => ['current_page' => $subs->currentPage(), 'last_page' => $subs->lastPage(), 'total' => $subs->total(),
                'from' => $subs->firstItem(), 'to' => $subs->lastItem()],
            'summary' => [
                'by_status' => $byStatus,
                'expiring_7d' => $current()->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('status', SubscriptionStatus::Trialing)->whereBetween('trial_ends_at', [now(), now()->addDays(7)]))
                    ->orWhere(fn ($q) => $q->where('status', SubscriptionStatus::Active)->whereBetween('current_period_end', [now(), now()->addDays(7)])))->count(),
                'open_orders' => SubscriptionOrder::withoutTenantScope()->where('status', OrderStatus::Pending)->count(),
            ],
        ]);
    }
}
