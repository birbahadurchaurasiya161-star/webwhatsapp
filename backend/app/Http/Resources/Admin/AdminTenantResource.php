<?php

namespace App\Http\Resources\Admin;

use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Super admin के लिए business (tenant) का JSON। Counts सिर्फ़ तब जब query में withCount किए गए हों।
 *
 * @mixin Tenant
 */
class AdminTenantResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $owner = $this->relationLoaded('ownerMembership') ? $this->ownerMembership?->user : null;
        $subscription = $this->relationLoaded('latestSubscription') ? $this->latestSubscription : null;

        return [
            'id' => $this->ulid,
            'name' => $this->name,
            'slug' => $this->slug,
            'email' => $this->email,
            'phone' => $this->phone,
            'country_code' => $this->country_code,
            'timezone' => $this->timezone,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'trial_ends_at' => $this->trial_ends_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'owner' => $owner ? [
                'id' => $owner->ulid,
                'name' => $owner->name,
                'email' => $owner->email,
            ] : null,
            'subscription' => $subscription ? [
                'plan' => $subscription->plan?->name,
                'plan_slug' => $subscription->plan?->slug,
                'plan_id' => $subscription->subscription_plan_id,
                'status' => $subscription->status->value,
                'billing_cycle' => $subscription->billing_cycle->value,
                'amount' => (float) $subscription->amount,
                'currency' => $subscription->currency,
                'trial_ends_at' => $subscription->trial_ends_at?->toIso8601String(),
                'current_period_end' => $subscription->current_period_end?->toIso8601String(),
            ] : null,
            'counts' => array_filter([
                'users' => $this->memberships_count ?? null,
                'contacts' => $this->contacts_count ?? null,
                'leads' => $this->leads_count ?? null,
                'whatsapp_accounts' => $this->whatsapp_accounts_count ?? null,
                'conversations' => $this->conversations_count ?? null,
            ], fn ($v) => $v !== null),
        ];
    }
}
