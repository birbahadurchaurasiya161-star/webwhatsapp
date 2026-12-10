<?php

namespace App\Services\Billing;

use App\Enums\BillingCycle;
use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Plan बदलना / payment confirm / lifecycle (trial, renewal, grace, downgrade) — docs/BILLING.md
 *
 * Payment gateway नहीं है: paid plan हमेशा एक order (payment request) से शुरू होता है और
 * markPaid() (super admin, payment reference के साथ — बाद में gateway webhook) से ही active होता है।
 */
class SubscriptionService
{
    public function __construct(private readonly Entitlements $entitlements) {}

    /**
     * Plan बदलने पर क्या होगा — UI में confirm से पहले दिखाने के लिए।
     *
     * @return array{action: 'switch_now'|'schedule'|'order', kind: ?string, plan_price: string, credit: string, amount: string,
     *               currency: string, effective_at: ?string, message: string}
     */
    public function quote(Tenant $tenant, SubscriptionPlan $plan, BillingCycle $cycle): array
    {
        $current = $this->entitlements->current($tenant);
        $this->assertChangeAllowed($current, $plan, $cycle);
        $price = $plan->isFree() ? '0.00' : $this->money((float) $plan->price($cycle));
        $base = ['plan_price' => $price, 'credit' => '0.00', 'amount' => $price, 'currency' => $plan->currency, 'effective_at' => null, 'kind' => null];
        $paidActive = $this->isPaidActive($current);

        // → Free
        if ($plan->isFree()) {
            if ($paidActive) {
                return [...$base, 'action' => 'schedule', 'effective_at' => $current->current_period_end?->toIso8601String(),
                    'message' => "You keep {$current->plan->name} until {$current->current_period_end->toFormattedDateString()}, then move to Free. Nothing is deleted."];
            }

            return [...$base, 'action' => 'switch_now', 'message' => 'You will move to the Free plan now. Nothing is deleted, but features and limits of Free apply.'];
        }

        // चालू paid plan से छोटा → period के अंत में
        if ($paidActive && $this->isDowngrade($current, $plan, $cycle)) {
            return [...$base, 'action' => 'schedule', 'kind' => OrderKind::Downgrade->value,
                'effective_at' => $current->current_period_end?->toIso8601String(),
                'message' => "You keep {$current->plan->name} until {$current->current_period_end->toFormattedDateString()}. Then a payment request for {$plan->name} ({$cycle->value}) is created."];
        }

        $kind = match (true) {
            $paidActive && $current->subscription_plan_id === $plan->id && $current->billing_cycle === $cycle => OrderKind::Renewal,
            $current?->status === SubscriptionStatus::PastDue && $current->subscription_plan_id === $plan->id && $current->billing_cycle === $cycle => OrderKind::Renewal,
            $paidActive => OrderKind::Upgrade,
            default => OrderKind::New,
        };
        $credit = $kind === OrderKind::Upgrade ? min((float) $price, $this->unusedCredit($current)) : 0.0;
        $amount = max(0, (float) $price - $credit);

        $message = match ($kind) {
            OrderKind::Renewal => "Renews {$plan->name} for one more ".($cycle === BillingCycle::Yearly ? 'year' : 'month').' after payment is confirmed.',
            OrderKind::Upgrade => "{$plan->name} starts as soon as payment is confirmed. Unused days of your current plan are credited.",
            default => "{$plan->name} starts as soon as payment is confirmed.",
        };

        return [...$base, 'action' => 'order', 'kind' => $kind->value, 'credit' => $this->money($credit), 'amount' => $this->money($amount), 'message' => $message];
    }

    /**
     * Workspace ने plan चुना — quote के हिसाब से: अभी बदलो / schedule करो / payment request बनाओ।
     *
     * @return array{action: string, order: ?SubscriptionOrder, subscription: Subscription}
     */
    public function change(Tenant $tenant, SubscriptionPlan $plan, BillingCycle $cycle, User $by): array
    {
        return DB::transaction(function () use ($tenant, $plan, $cycle, $by) {
            Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->first();
            $quote = $this->quote($tenant, $plan, $cycle);
            $current = $this->entitlements->current($tenant);

            if ($quote['action'] === 'switch_now') {
                $sub = $this->switchToFree($tenant, 'changed_by_user');

                return ['action' => 'switch_now', 'order' => null, 'subscription' => $sub];
            }

            if ($quote['action'] === 'schedule') {
                $current->forceFill([
                    'scheduled_plan_id' => $plan->id,
                    'scheduled_billing_cycle' => $cycle,
                    'scheduled_at' => $current->current_period_end,
                ])->save();
                $this->cancelOpenOrders($tenant, 'Replaced by a scheduled plan change.');

                return ['action' => 'schedule', 'order' => null, 'subscription' => $current->fresh(['plan', 'scheduledPlan'])];
            }

            // Paid plan → payment request; पहले से scheduled change हो तो हटाओ (user ने नया फ़ैसला लिया)
            if ($current?->scheduled_plan_id) {
                $current->forceFill(['scheduled_plan_id' => null, 'scheduled_billing_cycle' => null, 'scheduled_at' => null])->save();
            }
            $order = $this->createOrder($tenant, $plan, $cycle, OrderKind::from($quote['kind']), (float) $quote['credit'], $by);

            return ['action' => 'order', 'order' => $order, 'subscription' => $current?->fresh(['plan', 'scheduledPlan'])];
        });
    }

    public function cancelScheduledChange(Tenant $tenant): ?Subscription
    {
        $current = $this->entitlements->current($tenant);
        if (! $current?->scheduled_plan_id) {
            throw ValidationException::withMessages(['plan' => 'There is no scheduled plan change.']);
        }
        $current->forceFill(['scheduled_plan_id' => null, 'scheduled_billing_cycle' => null, 'scheduled_at' => null])->save();

        return $current->fresh(['plan', 'scheduledPlan']);
    }

    /**
     * Payment मिला (super admin ने reference के साथ confirm किया / gateway की status API ने SUCCESS कहा) → plan active।
     * हर बार: payment record (gateway attempt या नया manual) success + invoice — सब एक transaction में।
     */
    public function markPaid(SubscriptionOrder $order, string $method, string $reference, ?User $by, ?Carbon $paidAt = null, ?SubscriptionPayment $payment = null): Subscription
    {
        return DB::transaction(function () use ($order, $method, $reference, $by, $paidAt, $payment) {
            $order = SubscriptionOrder::withoutTenantScope()->lockForUpdate()->findOrFail($order->getKey());
            if ($order->status !== OrderStatus::Pending) {
                throw ValidationException::withMessages(['order' => "This payment request is already {$order->status->value}."]);
            }
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($order->tenant_id);
            $plan = $order->plan;
            $current = $this->entitlements->current($tenant);
            $period = $order->billing_cycle === BillingCycle::Yearly ? 'addYear' : 'addMonth';

            $order->forceFill([
                'status' => OrderStatus::Paid,
                'payment_method' => $method,
                'payment_reference' => $reference,
                'paid_at' => $paidAt ?? now(),
                'confirmed_by' => $by?->getKey(),
            ])->save();

            // Renewal: वही row आगे बढ़ाओ — period बिना gap के (grace में देर से paid हो तब भी पुराने end से)
            if ($order->kind === OrderKind::Renewal && $current
                && $current->subscription_plan_id === $plan->id && $current->billing_cycle === $order->billing_cycle) {
                $start = $current->current_period_end ?? now();
                $current->forceFill([
                    'status' => SubscriptionStatus::Active,
                    'current_period_start' => $start,
                    'current_period_end' => $start->copy()->{$period}(),
                    'amount' => $order->plan_price,
                    'subscription_order_id' => $order->id,
                    'ends_at' => null,
                ])->save();
                $sub = $current;
            } else {
                $this->closeCurrent($current, SubscriptionStatus::Canceled);
                $sub = Subscription::withoutTenantScope()->create([
                    'tenant_id' => $tenant->id,
                    'subscription_plan_id' => $plan->id,
                    'status' => SubscriptionStatus::Active,
                    'billing_cycle' => $order->billing_cycle,
                    'amount' => $order->plan_price,
                    'currency' => $order->currency,
                    'current_period_start' => now(),
                    'current_period_end' => now()->{$period}(),
                    'subscription_order_id' => $order->id,
                ]);
            }

            $tenant->forceFill(['status' => TenantStatus::Active, 'trial_ends_at' => null])->save();
            $this->cancelOpenOrders($tenant, 'Another payment was confirmed.', except: $order->id);
            $this->entitlements->forget($tenant);

            // Payment record: gateway वाली कोशिश success, नहीं तो manual (bank / UPI / cash …) का नया record
            if ($payment) {
                $payment->forceFill(['status' => 'success', 'reference' => $reference, 'paid_at' => $paidAt ?? now(), 'failure_reason' => null])->save();
            } else {
                $payment = SubscriptionPayment::withoutTenantScope()->create([
                    'tenant_id' => $order->tenant_id,
                    'subscription_order_id' => $order->id,
                    'gateway' => 'manual',
                    'method' => $method,
                    'amount' => $order->amount,
                    'currency' => $order->currency,
                    'status' => 'success',
                    'reference' => $reference,
                    'paid_at' => $paidAt ?? now(),
                    'created_by' => $by?->getKey(),
                ]);
            }
            app(Invoices::class)->issue($order, $payment, $sub);

            return $sub->fresh(['plan', 'scheduledPlan']);
        });
    }

    public function cancelOrder(SubscriptionOrder $order, string $reason): SubscriptionOrder
    {
        if ($order->status !== OrderStatus::Pending) {
            throw ValidationException::withMessages(['order' => "This payment request is already {$order->status->value}."]);
        }
        $order->forceFill(['status' => OrderStatus::Canceled, 'cancel_reason' => mb_substr($reason, 0, 255)])->save();

        return $order;
    }

    /**
     * Super admin का manual override (जैसे offline deal / comp plan) — current row नहीं बदलती,
     * नई row बनती है ताकि history रहे। Audit controller में।
     */
    public function assignByAdmin(Tenant $tenant, SubscriptionPlan $plan, BillingCycle $cycle, SubscriptionStatus $status): Subscription
    {
        return DB::transaction(function () use ($tenant, $plan, $cycle, $status) {
            Tenant::query()->whereKey($tenant->getKey())->lockForUpdate()->first();
            $current = $this->entitlements->current($tenant);
            $this->closeCurrent($current, SubscriptionStatus::Canceled);
            $this->cancelOpenOrders($tenant, 'Plan changed by platform admin.');

            $free = $plan->isFree();
            $trialEnds = $status === SubscriptionStatus::Trialing
                ? ($current?->status === SubscriptionStatus::Trialing && $current->trial_ends_at?->isFuture()
                    ? $current->trial_ends_at
                    : now()->addDays(max(1, (int) ($plan->trial_days ?: config('saas.trial_days')))))
                : null;
            $periodEnd = match (true) {
                $free || $status === SubscriptionStatus::Trialing => null,
                in_array($status, [SubscriptionStatus::Canceled, SubscriptionStatus::Expired], true) => now(),
                default => $cycle === BillingCycle::Yearly ? now()->addYear() : now()->addMonth(),
            };

            $sub = Subscription::withoutTenantScope()->create([
                'tenant_id' => $tenant->getKey(),
                'subscription_plan_id' => $plan->id,
                'status' => $status,
                'billing_cycle' => $cycle,
                'amount' => $free ? 0 : $plan->price($cycle),
                'currency' => $plan->currency,
                'trial_ends_at' => $trialEnds,
                'current_period_start' => $status === SubscriptionStatus::Trialing ? null : now(),
                'current_period_end' => $periodEnd,
                'ends_at' => in_array($status, [SubscriptionStatus::Canceled, SubscriptionStatus::Expired], true) ? now() : null,
            ]);
            $tenant->forceFill([
                'status' => $status === SubscriptionStatus::Trialing ? TenantStatus::Trialing : TenantStatus::Active,
                'trial_ends_at' => $trialEnds,
            ])->save();
            $this->entitlements->forget($tenant);

            return $sub->load('plan');
        });
    }

    /** Super admin: trial बढ़ाना (सिर्फ़ trialing subscription) */
    public function extendTrial(Tenant $tenant, Carbon $until): Subscription
    {
        $current = $this->entitlements->current($tenant);
        if ($current?->status !== SubscriptionStatus::Trialing) {
            throw ValidationException::withMessages(['trial_ends_at' => 'Only a workspace that is on a trial can have its trial extended.']);
        }
        $current->forceFill(['trial_ends_at' => $until])->save();
        $tenant->forceFill(['trial_ends_at' => $until, 'status' => TenantStatus::Trialing])->save();
        $this->entitlements->forget($tenant);

        return $current;
    }

    /**
     * Scheduler (billing:process, हर घंटे) — trial ख़त्म, period ख़त्म (renewal / scheduled change), grace ख़त्म, पुराने orders।
     *
     * @return array<string, int>
     */
    public function process(?Carbon $now = null): array
    {
        $now ??= now();
        $stats = ['trials_ended' => 0, 'renewals_due' => 0, 'scheduled_applied' => 0, 'moved_to_free' => 0, 'orders_expired' => 0];
        $grace = (int) config('billing.grace_days');

        // हर tenant की सिर्फ़ current (latest) subscription देखनी है
        $latestIds = Subscription::withoutTenantScope()->selectRaw('MAX(id)')->groupBy('tenant_id');
        $subs = Subscription::withoutTenantScope()->whereIn('id', $latestIds)->with(['plan', 'scheduledPlan'])
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', SubscriptionStatus::Trialing->value)->where('trial_ends_at', '<=', $now))
                ->orWhere(fn ($q) => $q->where('status', SubscriptionStatus::Active->value)->whereNotNull('current_period_end')->where('current_period_end', '<=', $now))
                ->orWhere(fn ($q) => $q->where('status', SubscriptionStatus::PastDue->value)->where('current_period_end', '<=', $now->copy()->subDays($grace))))
            ->get();

        foreach ($subs as $sub) {
            DB::transaction(function () use ($sub, &$stats) {
                $tenant = Tenant::query()->lockForUpdate()->find($sub->tenant_id);
                if (! $tenant) {
                    return;
                }
                $fresh = Subscription::withoutTenantScope()->lockForUpdate()->find($sub->id);
                if ($fresh->id !== $this->entitlements->current($tenant)?->id) {
                    return;   // बीच में बदल गया
                }

                if ($fresh->status === SubscriptionStatus::Trialing) {
                    $this->switchToFree($tenant, 'trial_ended', SubscriptionStatus::Expired);
                    $stats['trials_ended']++;
                } elseif ($fresh->status === SubscriptionStatus::PastDue) {
                    $this->switchToFree($tenant, 'grace_ended', SubscriptionStatus::Expired);
                    $stats['moved_to_free']++;
                } elseif ($fresh->scheduled_plan_id) {
                    $this->applyScheduled($tenant, $fresh);
                    $stats['scheduled_applied']++;
                } elseif ($fresh->plan?->isFree()) {
                    $fresh->forceFill(['current_period_end' => null])->save();
                } else {
                    // Gateway नहीं → auto charge नहीं; past_due + renewal request
                    $fresh->forceFill(['status' => SubscriptionStatus::PastDue])->save();
                    if (! $this->openOrder($tenant)) {
                        $this->createOrder($tenant, $fresh->plan, $fresh->billing_cycle, OrderKind::Renewal, 0, null);
                    }
                    $stats['renewals_due']++;
                }
                $this->entitlements->forget($tenant);
            });
        }

        $stats['orders_expired'] = SubscriptionOrder::withoutTenantScope()->where('status', OrderStatus::Pending->value)
            ->where('expires_at', '<=', $now)->update(['status' => OrderStatus::Expired->value, 'updated_at' => $now]);

        return $stats;
    }

    public function openOrder(Tenant $tenant): ?SubscriptionOrder
    {
        return SubscriptionOrder::withoutTenantScope()->where('tenant_id', $tenant->getKey())
            ->where('status', OrderStatus::Pending->value)->where('expires_at', '>', now())->latest('id')->first();
    }

    // ───────────────────────── internals ─────────────────────────

    private function assertChangeAllowed(?Subscription $current, SubscriptionPlan $plan, BillingCycle $cycle): void
    {
        // Inactive (legacy) plan: नए लोगों के लिए नहीं, पर जो उस पर हैं वे renew कर सकते हैं
        if (! $plan->is_active && $current?->subscription_plan_id !== $plan->id) {
            throw ValidationException::withMessages(['plan' => 'This plan is no longer available.']);
        }
        if (! $current) {
            return;
        }
        $same = $current->subscription_plan_id === $plan->id && ($plan->isFree() || $current->billing_cycle === $cycle);
        if (! $same) {
            return;
        }
        // Trial वाले plan को अभी ख़रीदना ठीक है; past_due में renewal ठीक है
        if ($plan->isFree() && $this->entitlements->isInGoodStanding($current)) {
            throw ValidationException::withMessages(['plan' => 'You are already on the Free plan.']);
        }
        if ($this->isPaidActive($current) && $current->current_period_end->isAfter(now()->addDays(7))) {
            throw ValidationException::withMessages(['plan' => "You are already on {$plan->name}. You can renew in the last 7 days of your billing period."]);
        }
    }

    /** Paid, payment confirmed, period चल रही है (trial / Free / past_due नहीं) */
    private function isPaidActive(?Subscription $s): bool
    {
        return $s !== null && $s->status === SubscriptionStatus::Active && ! $s->plan?->isFree()
            && $s->current_period_end !== null && $s->current_period_end->isFuture();
    }

    /** Monthly के हिसाब से सस्ता = downgrade; वही plan yearly → monthly भी */
    private function isDowngrade(Subscription $current, SubscriptionPlan $plan, BillingCycle $cycle): bool
    {
        if ($current->subscription_plan_id === $plan->id) {
            return $current->billing_cycle === BillingCycle::Yearly && $cycle === BillingCycle::Monthly;
        }

        return $this->monthlyEquivalent($plan, $cycle) < $this->monthlyEquivalent($current->plan, $current->billing_cycle);
    }

    private function monthlyEquivalent(SubscriptionPlan $plan, BillingCycle $cycle): float
    {
        return $cycle === BillingCycle::Yearly ? (float) $plan->price_yearly / 12 : (float) $plan->price_monthly;
    }

    /** चालू paid period के बचे हिस्से की कीमत */
    private function unusedCredit(?Subscription $s): float
    {
        if (! $this->isPaidActive($s) || ! $s->current_period_start) {
            return 0.0;
        }
        $total = $s->current_period_start->diffInSeconds($s->current_period_end);
        $left = now()->diffInSeconds($s->current_period_end);

        return $total > 0 ? round((float) $s->amount * max(0, min(1, $left / $total)), 2) : 0.0;
    }

    private function createOrder(Tenant $tenant, SubscriptionPlan $plan, BillingCycle $cycle, OrderKind $kind, float $credit, ?User $by): SubscriptionOrder
    {
        $this->cancelOpenOrders($tenant, 'Replaced by a new payment request.');
        $price = (float) $plan->price($cycle);
        $order = SubscriptionOrder::withoutTenantScope()->create([
            'tenant_id' => $tenant->getKey(),
            'number' => 'TMP-'.Str::ulid(),
            'subscription_plan_id' => $plan->id,
            'billing_cycle' => $cycle,
            'kind' => $kind,
            'plan_price' => $price,
            'credit' => $credit,
            'amount' => max(0, $price - $credit),
            'currency' => $plan->currency,
            'status' => OrderStatus::Pending,
            'expires_at' => now()->addDays((int) config('billing.order_expiry_days')),
            'requested_by' => $by?->getKey(),
        ]);
        $order->forceFill(['number' => sprintf('ORD-%s-%06d', now()->format('Y'), $order->id)])->save();

        return $order->load('plan');
    }

    private function cancelOpenOrders(Tenant $tenant, string $reason, ?int $except = null): void
    {
        SubscriptionOrder::withoutTenantScope()->where('tenant_id', $tenant->getKey())->where('status', OrderStatus::Pending->value)
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->update(['status' => OrderStatus::Canceled->value, 'cancel_reason' => $reason, 'updated_at' => now()]);
    }

    private function closeCurrent(?Subscription $current, SubscriptionStatus $as): void
    {
        $current?->forceFill([
            'status' => $as,
            'ends_at' => now(),
            'canceled_at' => $as === SubscriptionStatus::Canceled ? now() : $current->canceled_at,
            'scheduled_plan_id' => null,
            'scheduled_billing_cycle' => null,
            'scheduled_at' => null,
        ])->save();
    }

    private function switchToFree(Tenant $tenant, string $reason, SubscriptionStatus $closeAs = SubscriptionStatus::Canceled): Subscription
    {
        $free = $this->entitlements->freePlan();
        if (! $free->exists) {
            throw ValidationException::withMessages(['plan' => 'The Free plan is not set up. Please contact support.']);
        }
        $this->closeCurrent($this->entitlements->current($tenant), $closeAs);
        $this->cancelOpenOrders($tenant, 'Moved to the Free plan.');
        $sub = Subscription::withoutTenantScope()->create([
            'tenant_id' => $tenant->getKey(),
            'subscription_plan_id' => $free->id,
            'status' => SubscriptionStatus::Active,
            'billing_cycle' => BillingCycle::Monthly,
            'amount' => 0,
            'currency' => $free->currency,
            'current_period_start' => now(),
        ]);
        $tenant->forceFill(['status' => TenantStatus::Active, 'trial_ends_at' => null])->save();
        $this->entitlements->forget($tenant);

        return $sub->load('plan');
    }

    /** Period ख़त्म: scheduled plan पर — Free तुरंत, paid → past_due + payment request (grace में वही plan) */
    private function applyScheduled(Tenant $tenant, Subscription $current): void
    {
        $plan = SubscriptionPlan::query()->find($current->scheduled_plan_id);
        if (! $plan || $plan->isFree()) {
            $this->switchToFree($tenant, 'scheduled_downgrade', SubscriptionStatus::Expired);

            return;
        }
        $cycle = $current->scheduled_billing_cycle ?? $current->billing_cycle;
        $end = $current->current_period_end;
        $this->closeCurrent($current, SubscriptionStatus::Expired);
        Subscription::withoutTenantScope()->create([
            'tenant_id' => $tenant->getKey(),
            'subscription_plan_id' => $plan->id,
            'status' => SubscriptionStatus::PastDue,
            'billing_cycle' => $cycle,
            'amount' => $plan->price($cycle),
            'currency' => $plan->currency,
            'current_period_start' => $end,
            'current_period_end' => $end,
        ]);
        $this->createOrder($tenant, $plan, $cycle, OrderKind::Downgrade, 0, null);
    }

    private function money(float $v): string
    {
        return number_format($v, 2, '.', '');
    }
}
