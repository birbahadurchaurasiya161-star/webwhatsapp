<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Enums\SubscriptionStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * subscriptions 🏢 — किस tenant का कौन-सा plan।
 */
#[Fillable([
    'tenant_id', 'subscription_plan_id', 'status', 'billing_cycle', 'amount', 'currency',
    'trial_ends_at', 'current_period_start', 'current_period_end', 'canceled_at', 'ends_at',
    'gateway', 'gateway_subscription_id', 'scheduled_plan_id', 'scheduled_billing_cycle', 'scheduled_at',
    'subscription_order_id',
])]
class Subscription extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'billing_cycle' => BillingCycle::class,
            'amount' => 'decimal:2',
            'trial_ends_at' => 'datetime',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'canceled_at' => 'datetime',
            'ends_at' => 'datetime',
            'scheduled_billing_cycle' => BillingCycle::class,
            'scheduled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SubscriptionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    /**
     * Period ख़त्म होने पर लागू होने वाला plan (downgrade / cancel → Free)
     *
     * @return BelongsTo<SubscriptionPlan, $this>
     */
    public function scheduledPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'scheduled_plan_id');
    }

    /** @return BelongsTo<SubscriptionOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SubscriptionOrder::class, 'subscription_order_id');
    }
}
