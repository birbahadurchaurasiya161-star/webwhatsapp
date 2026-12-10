<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Enums\BillingCycle;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\Billing\Invoices;
use App\Services\Billing\OnlinePayments;
use App\Services\Billing\SubscriptionService;
use App\Support\Audit;
use App\Support\SystemSettings;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Workspace का Billing page — plan, usage, payment requests (docs/BILLING.md)।
 * देखना: billing.view · plan बदलना / request cancel: billing.manage
 * Tenant हमेशा CurrentTenant से (membership जाँची हुई) — frontend से tenant_id कभी नहीं।
 */
class BillingController extends Controller
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly SubscriptionService $subscriptions,
        private readonly CurrentTenant $current,
        private readonly OnlinePayments $online,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $this->require($request->user(), 'billing.view');
        $tenant = $this->tenant();
        $current = $this->entitlements->current($tenant);
        $plan = $this->entitlements->plan($tenant);
        $usage = $this->entitlements->usage($tenant);
        $open = $this->subscriptions->openOrder($tenant);

        $plans = SubscriptionPlan::query()
            ->where(fn ($q) => $q->where('is_active', true)->when($current, fn ($q) => $q->orWhere('id', $current->subscription_plan_id)))
            ->orderBy('sort_order')->orderBy('id')->get();

        return response()->json([
            'data' => [
                'subscription' => $current ? $this->presentSubscription($current) : null,
                // जो अभी सच में लागू है (trial ख़त्म / grace ख़त्म → Free, scheduler देर से चले तब भी)
                'effective_plan' => $this->presentPlan($plan),
                'usage' => collect(config('billing.limits'))->map(fn (string $label, string $col) => [
                    'key' => $col,
                    'label' => $label,
                    'used' => $usage[$col],
                    'limit' => $plan->limit($col),
                ])->values(),
                'features' => collect(config('billing.features'))->map(fn (array $f, string $key) => [
                    'key' => $key, 'label' => $f[0], 'description' => $f[1], 'enabled' => $plan->hasFeature($key),
                ])->values(),
                'plans' => $plans->map(fn (SubscriptionPlan $p) => $this->presentPlan($p))->values(),
                'open_order' => $open ? $this->presentOrder($open) : null,
                'orders' => SubscriptionOrder::query()->with('plan')->latest('id')->limit(20)->get()
                    ->map(fn (SubscriptionOrder $o) => $this->presentOrder($o))->values(),
                'payment_instructions' => app(SystemSettings::class)->get('billing_instructions'),
                // Online (UPI) payment — WebsikhPay configured हो तो
                'online_payment' => [
                    'enabled' => $this->online->enabled(),
                    'mode' => $this->online->mode(),
                    'mobile' => $this->defaultMobile($request->user(), $tenant),
                ],
                // हर payment कोशिश (gateway / manual) — success, failure, refund
                'payments' => SubscriptionPayment::query()->with('order:id,number')->latest('id')->limit(30)->get()
                    ->map(fn (SubscriptionPayment $p) => self::presentPayment($p))->values(),
                'invoices' => Invoice::query()->latest('id')->limit(30)->get()
                    ->map(fn (Invoice $i) => self::presentInvoice($i))->values(),
                'grace_days' => (int) config('billing.grace_days'),
                'can_manage' => $this->permissions()->has($request->user(), 'billing.manage'),
            ],
        ]);
    }

    /** Confirm से पहले: क्या होगा, कितना देना होगा */
    public function quote(Request $request): JsonResponse
    {
        $this->require($request->user(), 'billing.manage');
        [$plan, $cycle] = $this->planInput($request);

        return response()->json(['data' => $this->subscriptions->quote($this->tenant(), $plan, $cycle)]);
    }

    public function change(Request $request): JsonResponse
    {
        $this->require($request->user(), 'billing.manage');
        [$plan, $cycle] = $this->planInput($request);
        $tenant = $this->tenant();
        $before = $this->entitlements->current($tenant);

        $result = $this->subscriptions->change($tenant, $plan, $cycle, $request->user());

        Audit::record($request, 'billing.plan_change_requested', $result['order'] ?? $result['subscription'], $tenant->id,
            $before ? ['plan' => $before->plan?->slug, 'billing_cycle' => $before->billing_cycle->value, 'status' => $before->status->value] : null,
            ['plan' => $plan->slug, 'billing_cycle' => $cycle->value, 'action' => $result['action'], 'order' => $result['order']?->number],
        );

        $message = match ($result['action']) {
            'switch_now' => 'You are now on the Free plan.',
            'schedule' => 'Plan change scheduled for the end of your billing period.',
            default => "Payment request {$result['order']->number} created. Your plan changes when the payment is confirmed.",
        };

        return response()->json(['message' => $message, 'data' => ['action' => $result['action']]]);
    }

    public function cancelScheduled(Request $request): JsonResponse
    {
        $this->require($request->user(), 'billing.manage');
        $tenant = $this->tenant();
        $sub = $this->subscriptions->cancelScheduledChange($tenant);
        Audit::record($request, 'billing.scheduled_change_canceled', $sub, $tenant->id);

        return response()->json(['message' => 'Scheduled plan change canceled.']);
    }

    public function cancelOrder(Request $request, SubscriptionOrder $order): JsonResponse
    {
        $this->require($request->user(), 'billing.manage');
        // Route binding tenant scope से — दूसरे workspace का order 404
        $this->subscriptions->cancelOrder($order, 'Canceled by the workspace.');
        Audit::record($request, 'billing.order_canceled', $order, $order->tenant_id, ['status' => OrderStatus::Pending->value], ['status' => OrderStatus::Canceled->value]);

        return response()->json(['message' => "Payment request {$order->number} canceled."]);
    }

    /** Open payment request का online (UPI) payment शुरू करो → gateway का payment URL */
    public function pay(Request $request, SubscriptionOrder $order): JsonResponse
    {
        $this->require($request->user(), 'billing.manage');
        // Route binding tenant scope से — दूसरे workspace का order 404
        $data = $request->validate([
            'mobile' => ['required', 'string', 'regex:/^[6-9]\d{9}$/'],
        ], ['mobile.regex' => 'Enter a valid 10-digit Indian mobile number.']);

        // Mobile सिर्फ़ gateway को जाता है (वह UPI app के लिए माँगता है) — हम store नहीं करते
        $payment = $this->online->start($order->load('plan'), $data['mobile'], $request->user()->getKey());
        Audit::record($request, 'billing.online_payment_started', $order, $order->tenant_id, null, [
            'gateway' => OnlinePayments::GATEWAY, 'mode' => $payment->mode, 'gateway_order_id' => $payment->gateway_order_id,
        ]);

        return response()->json(['data' => ['payment_url' => $payment->getAttribute('payment_url'), 'mode' => $payment->mode]]);
    }

    /** Gateway से लौटने पर: असली status gateway API से (redirect पर भरोसा नहीं) */
    public function verifyPayment(Request $request, SubscriptionOrder $order): JsonResponse
    {
        $this->require($request->user(), 'billing.view');
        $wasPaid = $order->status === OrderStatus::Paid;
        $result = $this->online->verify($order);

        if ($result === 'paid' && ! $wasPaid) {
            Audit::record($request, 'billing.online_payment_paid', $order, $order->tenant_id,
                ['status' => OrderStatus::Pending->value], ['status' => OrderStatus::Paid->value, 'gateway_order_id' => $order->gateway_order_id]);
        }

        $message = match ($result) {
            'paid' => "Payment received for {$order->number}. Your plan is now active.",
            'pending' => 'We have not received the payment yet. If you have paid, it can take a minute — check again shortly.',
            'failed' => 'The payment failed or was cancelled. You can try again.',
            'needs_review' => 'We received a payment that needs a manual check. Our team will review it and update your plan or refund it.',
            default => 'No online payment was found for this request yet.',
        };

        return response()->json(['message' => $message, 'data' => ['result' => $result]]);
    }

    /** Invoice PDF — tenant scope से (दूसरे workspace का invoice 404) */
    public function invoicePdf(Request $request, Invoice $invoice): Response
    {
        $this->require($request->user(), 'billing.view');

        return app(Invoices::class)->pdf($invoice);
    }

    // ───────────────────────── helpers ─────────────────────────

    /** @return array<string, mixed> */
    public static function presentPayment(SubscriptionPayment $p): array
    {
        return [
            'id' => $p->ulid,
            'order_number' => $p->order?->number,
            'gateway' => $p->gateway,
            'mode' => $p->mode,
            'method' => $p->method,
            'amount' => (float) $p->amount,
            'currency' => $p->currency,
            'status' => $p->status,
            'reference' => $p->reference,
            'failure_reason' => $p->failure_reason,
            'paid_at' => $p->paid_at?->toIso8601String(),
            'created_at' => $p->created_at?->toIso8601String(),
            'refund' => [
                'status' => $p->refund_status,
                'amount' => (float) $p->refunded_amount,
                'reference' => $p->refund_reference,
                'reason' => $p->refund_reason,
                'refunded_at' => $p->refunded_at?->toIso8601String(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function presentInvoice(Invoice $i): array
    {
        return [
            'id' => $i->ulid,
            'number' => $i->number,
            'mode' => $i->mode,
            'issued_at' => $i->issued_at?->toIso8601String(),
            'description' => $i->items[0]['description'] ?? null,
            'total' => (float) $i->total,
            'currency' => $i->currency,
        ];
    }

    /** Gateway के लिए 10-digit mobile: user का, नहीं तो workspace का */
    private function defaultMobile(User $user, Tenant $tenant): ?string
    {
        foreach ([$user->phone, $tenant->phone] as $phone) {
            $digits = preg_replace('/\D/', '', (string) $phone);
            $last10 = strlen($digits) >= 10 ? substr($digits, -10) : '';
            if (preg_match('/^[6-9]\d{9}$/', $last10)) {
                return $last10;
            }
        }

        return null;
    }

    /** @return array{0: SubscriptionPlan, 1: BillingCycle} */
    private function planInput(Request $request): array
    {
        $data = $request->validate([
            'plan_id' => ['required', 'integer', Rule::exists('subscription_plans', 'id')],
            'billing_cycle' => ['required', Rule::enum(BillingCycle::class)],
        ]);

        return [SubscriptionPlan::query()->findOrFail($data['plan_id']), BillingCycle::from($data['billing_cycle'])];
    }

    private function tenant(): Tenant
    {
        return $this->current->get() ?? abort(404);
    }

    private function permissions(): TenantPermissions
    {
        return app(TenantPermissions::class);
    }

    private function require(User $user, string $permission): void
    {
        abort_unless($this->permissions()->has($user, $permission), 403, 'You do not have permission to perform this action.');
    }

    /** @return array<string, mixed> */
    public static function presentPlan(SubscriptionPlan $p): array
    {
        return [
            'id' => $p->id,
            'slug' => $p->slug,
            'name' => $p->name,
            'description' => $p->description,
            'price_monthly' => (float) $p->price_monthly,
            'price_yearly' => (float) $p->price_yearly,
            'currency' => $p->currency,
            'trial_days' => (int) $p->trial_days,
            'is_free' => $p->isFree(),
            'is_active' => (bool) $p->is_active,
            'limits' => collect(array_keys(config('billing.limits')))->mapWithKeys(fn (string $c) => [$c => $p->limit($c)]),
            'features' => collect(array_keys(config('billing.features')))->mapWithKeys(fn (string $f) => [$f => $p->hasFeature($f)]),
        ];
    }

    /** @return array<string, mixed> */
    public static function presentSubscription(Subscription $s): array
    {
        return [
            'plan' => $s->plan ? ['id' => $s->plan->id, 'name' => $s->plan->name, 'slug' => $s->plan->slug] : null,
            'status' => $s->status->value,
            'billing_cycle' => $s->billing_cycle->value,
            'amount' => (float) $s->amount,
            'currency' => $s->currency,
            'trial_ends_at' => $s->trial_ends_at?->toIso8601String(),
            'current_period_start' => $s->current_period_start?->toIso8601String(),
            'current_period_end' => $s->current_period_end?->toIso8601String(),
            'grace_ends_at' => $s->current_period_end?->copy()->addDays((int) config('billing.grace_days'))->toIso8601String(),
            'scheduled_change' => $s->scheduledPlan ? [
                'plan' => ['id' => $s->scheduledPlan->id, 'name' => $s->scheduledPlan->name],
                'billing_cycle' => ($s->scheduled_billing_cycle ?? $s->billing_cycle)->value,
                'at' => $s->scheduled_at?->toIso8601String(),
            ] : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function presentOrder(SubscriptionOrder $o): array
    {
        return [
            'id' => $o->ulid,
            'number' => $o->number,
            'kind' => $o->kind->value,
            'plan' => $o->plan ? ['id' => $o->plan->id, 'name' => $o->plan->name] : null,
            'billing_cycle' => $o->billing_cycle->value,
            'plan_price' => (float) $o->plan_price,
            'credit' => (float) $o->credit,
            'amount' => (float) $o->amount,
            'currency' => $o->currency,
            // Pending पर expiry बीत गई हो पर scheduler न चला हो → expired दिखाओ
            'status' => $o->status === OrderStatus::Pending && $o->expires_at?->isPast() ? OrderStatus::Expired->value : $o->status->value,
            'expires_at' => $o->expires_at?->toIso8601String(),
            'payment_method' => $o->payment_method,
            'payment_reference' => $o->payment_reference,
            'paid_at' => $o->paid_at?->toIso8601String(),
            'cancel_reason' => $o->cancel_reason,
            'created_at' => $o->created_at?->toIso8601String(),
        ];
    }
}
