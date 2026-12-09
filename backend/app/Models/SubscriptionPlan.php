<?php

namespace App\Models;

use App\Enums\BillingCycle;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * subscription_plans 🌐 — Free / Basic / Pro / Enterprise (+ पुराने legacy plans)। Limit NULL = unlimited।
 */
#[Fillable([
    'name', 'slug', 'description', 'price_monthly', 'price_yearly', 'currency', 'trial_days',
    'max_users', 'max_contacts', 'max_leads', 'max_whatsapp_numbers', 'max_campaigns_per_month',
    'features', 'is_active', 'sort_order',
])]
class SubscriptionPlan extends Model
{
    protected function casts(): array
    {
        return [
            'price_monthly' => 'decimal:2',
            'price_yearly' => 'decimal:2',
            'features' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function hasFeature(string $feature): bool
    {
        return (bool) ($this->features[$feature] ?? false);
    }

    public function isFree(): bool
    {
        return (float) $this->price_monthly <= 0 && (float) $this->price_yearly <= 0;
    }

    public function price(BillingCycle $cycle): string
    {
        return $cycle === BillingCycle::Yearly ? (string) $this->price_yearly : (string) $this->price_monthly;
    }

    /** Limit column (max_users …) — NULL = unlimited */
    public function limit(string $column): ?int
    {
        $value = $this->getAttribute($column);

        return $value === null ? null : (int) $value;
    }
}
