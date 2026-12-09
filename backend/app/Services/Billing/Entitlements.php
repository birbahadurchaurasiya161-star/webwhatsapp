<?php

namespace App\Services\Billing;

use App\Enums\SubscriptionStatus;
use App\Enums\TenantUserStatus;
use App\Enums\WhatsappNumberStatus;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\TeamInvitation;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\WhatsappNumber;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Workspace को अभी क्या मिलता है — effective plan, limits, usage, features।
 *
 * Effective plan = current subscription का plan, अगर वह "चालू" है:
 *   trialing  → trial_ends_at अभी भविष्य में
 *   active    → period ख़त्म नहीं हुई (या ख़त्म हुए grace_days से कम) / Free (कोई period नहीं)
 *   past_due  → period end + grace_days अभी भविष्य में
 * वरना Free plan — scheduler (billing:process) देर से चले तब भी expired plan की सुविधाएँ नहीं मिलतीं।
 *
 * सारी queries tenant_id से explicit (withoutTenantScope) — console / admin में भी सही।
 */
class Entitlements
{
    /** @var array<int, SubscriptionPlan> */
    private array $plans = [];

    public function current(Tenant $tenant): ?Subscription
    {
        return Subscription::withoutTenantScope()->where('tenant_id', $tenant->getKey())
            ->with(['plan', 'scheduledPlan'])->latest('id')->first();
    }

    public function isInGoodStanding(Subscription $s, ?Carbon $now = null): bool
    {
        $now ??= now();
        $grace = (int) config('billing.grace_days');

        return match ($s->status) {
            SubscriptionStatus::Trialing => $s->trial_ends_at !== null && $s->trial_ends_at->isAfter($now),
            SubscriptionStatus::Active => $s->current_period_end === null || $s->current_period_end->copy()->addDays($grace)->isAfter($now),
            SubscriptionStatus::PastDue => $s->current_period_end !== null && $s->current_period_end->copy()->addDays($grace)->isAfter($now),
            default => false,
        };
    }

    public function plan(Tenant $tenant): SubscriptionPlan
    {
        $key = (int) $tenant->getKey();
        if (isset($this->plans[$key])) {
            return $this->plans[$key];
        }
        $current = $this->current($tenant);

        return $this->plans[$key] = ($current?->plan && $this->isInGoodStanding($current))
            ? $current->plan
            : $this->freePlan();
    }

    /** Subscription बदलने के बाद (same request में) cache साफ़ */
    public function forget(Tenant $tenant): void
    {
        unset($this->plans[(int) $tenant->getKey()]);
    }

    public function freePlan(): SubscriptionPlan
    {
        return SubscriptionPlan::query()->where('slug', config('billing.free_plan'))->first()
            // Free plan seed न हुआ हो (पुराना DB) — सबसे सख़्त default, कुछ भी unlimited नहीं
            ?? new SubscriptionPlan([
                'slug' => config('billing.free_plan'), 'name' => 'Free', 'price_monthly' => 0, 'price_yearly' => 0,
                'max_users' => 1, 'max_whatsapp_numbers' => 1, 'max_contacts' => 500, 'max_leads' => 250,
                'max_campaigns_per_month' => 0, 'features' => [],
            ]);
    }

    public function limit(Tenant $tenant, string $column): ?int
    {
        return $this->plan($tenant)->limit($column);
    }

    public function hasFeature(Tenant $tenant, string $feature): bool
    {
        return $this->plan($tenant)->hasFeature($feature);
    }

    /** @return array<string, int> plan limit column => अभी का इस्तेमाल */
    public function usage(Tenant $tenant): array
    {
        return array_combine(
            array_keys(config('billing.limits')),
            array_map(fn (string $c) => $this->used($tenant, $c), array_keys(config('billing.limits'))),
        );
    }

    public function used(Tenant $tenant, string $column): int
    {
        $id = $tenant->getKey();

        return match ($column) {
            // Active members + pending (expire न हुए) invites — invite भेजते समय seat बुक
            'max_users' => TenantUser::query()->where('tenant_id', $id)->where('status', TenantUserStatus::Active)->count()
                + TeamInvitation::withoutTenantScope()->where('tenant_id', $id)->pending()->where('expires_at', '>', now())->count(),
            'max_whatsapp_numbers' => WhatsappNumber::withoutTenantScope()->where('tenant_id', $id)
                ->where('status', '!=', WhatsappNumberStatus::Disconnected->value)->count(),
            'max_contacts' => Contact::withoutTenantScope()->where('tenant_id', $id)->count(),
            'max_leads' => Lead::withoutTenantScope()->where('tenant_id', $id)->count(),
            // इस महीने बने campaigns (business के timezone में)
            'max_campaigns_per_month' => Campaign::withoutTenantScope()->where('tenant_id', $id)
                ->where('created_at', '>=', now($tenant->timezone ?: config('app.timezone'))->startOfMonth()->utc())->count(),
            default => 0,
        };
    }

    /** NULL = unlimited */
    public function remaining(Tenant $tenant, string $column): ?int
    {
        $limit = $this->limit($tenant, $column);

        return $limit === null ? null : max(0, $limit - $this->used($tenant, $column));
    }

    /**
     * $count और जोड़ने की जगह है? नहीं तो 422 (field = $field)।
     *
     * @throws ValidationException
     */
    public function assertCanAdd(Tenant $tenant, string $column, int $count = 1, string $field = 'plan'): void
    {
        $limit = $this->limit($tenant, $column);
        if ($limit === null) {
            return;
        }
        $used = $this->used($tenant, $column);
        if ($used + $count > $limit) {
            throw ValidationException::withMessages([$field => $this->limitMessage($tenant, $column, $limit, $used)]);
        }
    }

    public function limitMessage(Tenant $tenant, string $column, int $limit, int $used): string
    {
        $label = strtolower((string) (config('billing.limits')[$column] ?? $column));
        $plan = $this->plan($tenant)->name;

        return $limit === 0
            ? "Your {$plan} plan does not include {$label}. Upgrade your plan on the Billing page."
            : "Your {$plan} plan allows {$limit} {$label} and you are using {$used}. Upgrade your plan on the Billing page to add more.";
    }
}
