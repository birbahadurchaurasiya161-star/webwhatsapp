<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * subscription_payments 🏢 — एक order पर payment की हर कोशिश (gateway / manual) + refund tracking।
 * Card / UPI details कभी नहीं — सिर्फ़ gateway order id और UTR।
 */
#[Fillable([
    'tenant_id', 'subscription_order_id', 'gateway', 'mode', 'gateway_order_id', 'method', 'amount', 'currency',
    'status', 'reference', 'failure_reason', 'paid_at', 'last_checked_at', 'created_by',
])]
class SubscriptionPayment extends Model
{
    use BelongsToTenant, HasPublicUlid;

    /** review = पैसा आया पर अपने-आप activate नहीं हो सका (कम amount / order बंद / दोहरा) — super admin देखे */
    public const STATUSES = ['created', 'pending', 'success', 'failed', 'review'];

    public const REFUND_STATUSES = ['none', 'pending', 'processed', 'failed'];

    protected $attributes = ['status' => 'created', 'refund_status' => 'none', 'refunded_amount' => 0];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'refund_requested_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SubscriptionOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SubscriptionOrder::class, 'subscription_order_id');
    }

    /** @return HasOne<Invoice, $this> */
    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    public function isFinal(): bool
    {
        return in_array($this->status, ['success', 'failed'], true);
    }
}
