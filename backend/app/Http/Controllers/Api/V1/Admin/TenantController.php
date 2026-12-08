<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\BillingCycle;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\AdminTenantResource;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Customer (business) management — Super Admin
 *
 *  GET   /admin/tenants                     list + search + status/plan filter
 *  GET   /admin/tenants/{ulid}              detail + members + usage
 *  PATCH /admin/tenants/{ulid}/status       activate / suspend / cancel (reason ज़रूरी)
 *  PATCH /admin/tenants/{ulid}/subscription plan / billing cycle / status बदलना
 *
 * Suspend/cancel होते ही उस business के सारे users का API access बंद:
 * TenantResolver सिर्फ़ trialing/active tenant ही मानता है (login और हर tenant route पर)।
 */
class TenantController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(TenantStatus::class)],
            'plan' => ['nullable', 'string', 'max:50'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $tenants = Tenant::query()
            ->with(['latestSubscription.plan', 'ownerMembership.user'])
            ->withCount(['memberships', 'contacts', 'leads', 'whatsappAccounts'])
            ->when($validated['search'] ?? null, function ($query, string $search) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $query->where(fn ($q) => $q
                    ->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('slug', 'like', $like)
                    ->orWhereHas('users', fn ($u) => $u->where('email', 'like', $like)));
            })
            ->when($validated['status'] ?? null, fn ($q, string $status) => $q->where('status', $status))
            ->when($validated['plan'] ?? null, fn ($q, string $plan) => $q->whereHas(
                'latestSubscription.plan', fn ($p) => $p->where('slug', $plan)
            ))
            ->latest('id')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        return AdminTenantResource::collection($tenants);
    }

    public function show(Tenant $tenant): JsonResponse
    {
        $tenant->load(['latestSubscription.plan', 'ownerMembership.user'])
            ->loadCount(['memberships', 'contacts', 'leads', 'whatsappAccounts', 'conversations']);

        $members = TenantUser::query()
            ->where('tenant_id', $tenant->id)
            ->with(['user:id,ulid,name,email,status,last_login_at,email_verified_at', 'role:id,name,slug'])
            ->orderBy('id')
            ->get()
            ->map(fn (TenantUser $m) => [
                'id' => $m->user->ulid,
                'name' => $m->user->name,
                'email' => $m->user->email,
                'role' => $m->role->name,
                'membership_status' => $m->status->value,
                'user_status' => $m->user->status->value,
                'email_verified' => $m->user->email_verified_at !== null,
                'last_login_at' => $m->user->last_login_at?->toIso8601String(),
            ]);

        return response()->json([
            'data' => (new AdminTenantResource($tenant))->resolve(),
            'members' => $members,
        ]);
    }

    public function updateStatus(Request $request, Tenant $tenant): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::enum(TenantStatus::class)],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $old = $tenant->status->value;

        if ($old === $validated['status']) {
            return response()->json(['message' => 'The business already has this status.'], 422);
        }

        $tenant->forceFill(['status' => $validated['status']])->save();

        Audit::record($request, 'admin.tenant.status_changed', $tenant, $tenant->id,
            ['status' => $old],
            ['status' => $validated['status'], 'reason' => $validated['reason']],
        );

        return response()->json([
            'message' => "Business status changed to {$validated['status']}.",
            'data' => (new AdminTenantResource($tenant))->resolve(),
        ]);
    }

    public function updateSubscription(Request $request, Tenant $tenant): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', Rule::exists('subscription_plans', 'id')],
            'billing_cycle' => ['required', Rule::enum(BillingCycle::class)],
            'status' => ['required', Rule::enum(SubscriptionStatus::class)],
        ]);

        $plan = SubscriptionPlan::query()->findOrFail($validated['plan_id']);
        $cycle = BillingCycle::from($validated['billing_cycle']);
        $current = $tenant->latestSubscription()->with('plan')->first();
        $before = $current ? [
            'plan' => $current->plan?->slug,
            'billing_cycle' => $current->billing_cycle->value,
            'status' => $current->status->value,
        ] : null;

        $subscription = DB::transaction(function () use ($tenant, $plan, $cycle, $validated, $current) {
            $attributes = [
                'subscription_plan_id' => $plan->id,
                'billing_cycle' => $cycle,
                'status' => $validated['status'],
                'amount' => $cycle === BillingCycle::Yearly ? $plan->price_yearly : $plan->price_monthly,
                'currency' => $plan->currency,
            ];

            if ($current) {
                $current->update($attributes);

                return $current;
            }

            return Subscription::create($attributes + [
                'tenant_id' => $tenant->id,
                'current_period_start' => now(),
                'current_period_end' => $cycle === BillingCycle::Yearly ? now()->addYear() : now()->addMonth(),
            ]);
        });

        Audit::record($request, 'admin.tenant.subscription_changed', $tenant, $tenant->id,
            $before,
            ['plan' => $plan->slug, 'billing_cycle' => $cycle->value, 'status' => $validated['status']],
        );

        $tenant->setRelation('latestSubscription', $subscription->load('plan'));
        $tenant->load('ownerMembership.user');

        return response()->json([
            'message' => 'Subscription updated.',
            'data' => (new AdminTenantResource($tenant))->resolve(),
        ]);
    }
}
