<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * subscription_orders 🏢 — paid plan / renewal / upgrade का payment request।
 * Gateway नहीं है: super admin payment मिलने की पुष्टि (reference के साथ) करता है → plan active।
 */
#[Fillable([
    'tenant_id', 'number', 'subscription_plan_id', 'billing_cycle', 'kind', 'plan_price', 'credit', 'amount', 'currency',
    'status', 'expires_at', 'payment_method', 'payment_reference', 'gateway', 'gateway_order_id', 'paid_at',
    'confirmed_by', 'requested_by', 'cancel_reason', 'notes',
])]
class SubscriptionOrder extends Model
{
    use BelongsToTenant, HasPublicUlid;

    protected $attributes = ['status' => 'pending', 'credit' => 0];

    protected function casts(): array
    {
        return [
            'billing_cycle' => BillingCycle::class,
            'kind' => OrderKind::class,
            'status' => OrderStatus::class,
            'plan_price' => 'decimal:2',
            'credit' => 'decimal:2',
            'amount' => 'decimal:2',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SubscriptionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /** @return HasMany<SubscriptionPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    /** @return HasOne<Invoice, $this> */
    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    public function isOpen(): bool
    {
        return $this->status === OrderStatus::Pending && (! $this->expires_at || $this->expires_at->isFuture());
    }
}
