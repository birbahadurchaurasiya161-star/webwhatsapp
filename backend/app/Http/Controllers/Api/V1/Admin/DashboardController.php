<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\BillingCycle;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Enums\WhatsappAccountStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\AdminTenantResource;
use App\Models\Lead;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * GET /api/v1/admin/dashboard — पूरे platform के असली आँकड़े (DB से, कोई hardcoded data नहीं)।
 */
class DashboardController extends Controller
{
    private const TREND_DAYS = 30;

    public function __invoke(): JsonResponse
    {
        $since = now()->subDays(self::TREND_DAYS - 1)->startOfDay();

        $tenantsByStatus = $this->countBy(Tenant::query(), 'status', TenantStatus::values());
        $subsByStatus = $this->countBy(Subscription::query(), 'status', SubscriptionStatus::values());
        $waByStatus = $this->countBy(WhatsappAccount::query(), 'status', WhatsappAccountStatus::values());

        $customers = User::query()->where('is_super_admin', false);

        return response()->json([
            'data' => [
                'businesses' => [
                    'total' => array_sum($tenantsByStatus),
                    'by_status' => $tenantsByStatus,
                    'new_this_month' => Tenant::query()->where('created_at', '>=', now()->startOfMonth())->count(),
                ],
                'users' => [
                    'total' => (clone $customers)->count(),
                    'active' => (clone $customers)->where('status', UserStatus::Active)->count(),
                    'verified' => (clone $customers)->whereNotNull('email_verified_at')->count(),
                ],
                'subscriptions' => [
                    'active' => $subsByStatus[SubscriptionStatus::Active->value],
                    'trialing' => $subsByStatus[SubscriptionStatus::Trialing->value],
                    'by_status' => $subsByStatus,
                    'mrr' => $this->monthlyRecurringRevenue(),
                    'currency' => 'INR',
                    'by_plan' => $this->subscriptionsByPlan(),
                ],
                'leads' => [
                    'total' => Lead::query()->count(),
                    'last_30_days' => Lead::query()->where('created_at', '>=', $since)->count(),
                ],
                'whatsapp_accounts' => [
                    'total' => array_sum($waByStatus),
                    'by_status' => $waByStatus,
                ],
                'signups_trend' => $this->signupTrend($since),
                'recent_businesses' => AdminTenantResource::collection(
                    Tenant::query()
                        ->with(['latestSubscription.plan', 'ownerMembership.user'])
                        ->withCount('memberships')
                        ->latest('id')
                        ->limit(5)
                        ->get()
                ),
                'generated_at' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * @param  list<string>  $statuses
     * @return array<string, int> हर status (0 वाले भी)
     */
    private function countBy($query, string $column, array $statuses): array
    {
        $counts = $query->toBase()->selectRaw("{$column} as k, count(*) as c")->groupBy($column)->pluck('c', 'k');

        return collect($statuses)->mapWithKeys(fn (string $s) => [$s => (int) ($counts[$s] ?? 0)])->all();
    }

    /** Paid (active) subscriptions की monthly कमाई — yearly को 12 से भाग */
    private function monthlyRecurringRevenue(): float
    {
        $rows = Subscription::query()->toBase()
            ->where('status', SubscriptionStatus::Active->value)
            ->selectRaw('billing_cycle, sum(amount) as total')
            ->groupBy('billing_cycle')
            ->pluck('total', 'billing_cycle');

        $monthly = (float) ($rows[BillingCycle::Monthly->value] ?? 0);
        $yearly = (float) ($rows[BillingCycle::Yearly->value] ?? 0);

        return round($monthly + $yearly / 12, 2);
    }

    /** @return list<array{plan: string, slug: string, count: int}> */
    private function subscriptionsByPlan(): array
    {
        $counts = Subscription::query()->toBase()
            ->whereIn('status', [SubscriptionStatus::Active->value, SubscriptionStatus::Trialing->value])
            ->selectRaw('subscription_plan_id, count(*) as c')
            ->groupBy('subscription_plan_id')
            ->pluck('c', 'subscription_plan_id');

        return SubscriptionPlan::query()->orderBy('sort_order')->get(['id', 'name', 'slug'])
            ->map(fn (SubscriptionPlan $p) => ['plan' => $p->name, 'slug' => $p->slug, 'count' => (int) ($counts[$p->id] ?? 0)])
            ->values()
            ->all();
    }

    /** @return list<array{date: string, businesses: int}> पिछले 30 दिन, हर दिन (0 वाले भी) */
    private function signupTrend(Carbon $since): array
    {
        $perDay = Tenant::query()->where('created_at', '>=', $since)->pluck('created_at')
            ->countBy(fn (Carbon $date) => $date->toDateString());

        return collect(range(0, self::TREND_DAYS - 1))
            ->map(function (int $i) use ($since, $perDay) {
                $day = $since->copy()->addDays($i)->toDateString();

                return ['date' => $day, 'businesses' => (int) ($perDay[$day] ?? 0)];
            })
            ->all();
    }
}
