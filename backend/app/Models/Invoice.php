<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * invoices 🏢 — confirmed payment का invoice। बनने के बाद बदलता नहीं (seller / buyer snapshot)।
 */
#[Fillable([
    'tenant_id', 'subscription_order_id', 'subscription_payment_id', 'series', 'year', 'sequence', 'number', 'mode',
    'issued_at', 'seller', 'buyer', 'items', 'subtotal', 'credit', 'total', 'currency',
])]
class Invoice extends Model
{
    use BelongsToTenant, HasPublicUlid;

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'seller' => 'array',
            'buyer' => 'array',
            'items' => 'array',
            'subtotal' => 'decimal:2',
            'credit' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<SubscriptionOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SubscriptionOrder::class, 'subscription_order_id');
    }

    /** @return BelongsTo<SubscriptionPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id');
    }
}
