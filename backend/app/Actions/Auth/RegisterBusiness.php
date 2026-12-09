<?php

namespace App\Actions\Auth;

use App\Enums\AgentAvailability;
use App\Enums\AssignmentStrategy;
use App\Enums\BillingCycle;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Enums\TenantUserStatus;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\Team;
use App\Models\Tenant;
use App\Models\User;
use App\Support\SystemSettings;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * नया business register करना — सब कुछ एक DB transaction में:
 * कोई भी step fail हो तो कुछ भी सेव नहीं होता (आधा-अधूरा account नहीं बनता)।
 *
 *  1. Owner user बनाना (password अपने-आप bcrypt hash — User model का 'hashed' cast)
 *  2. Tenant बनाना (= workspace; 3 default lead sources अपने-आप)
 *  3. Owner को tenant से जोड़ना (tenant_users, role = owner)
 *  4. Default workspace तैयार करना:
 *     - user का current workspace = यह tenant
 *     - default plan का free trial
 *     - "General" team + owner की agent profile
 *  5. Audit log
 *  6. Transaction सफल होने के बाद: verification email
 */
class RegisterBusiness
{
    /**
     * @param  array{name: string, business_name: string, email: string, phone: string, password: string}  $data
     * @return array{user: User, tenant: Tenant}
     */
    public function handle(array $data, ?string $ip = null, ?string $userAgent = null): array
    {
        [$user, $tenant] = DB::transaction(function () use ($data, $ip, $userAgent) {
            // Default plan: Super Admin → System Settings (न हो तो config/saas.php)
            $plan = SubscriptionPlan::where('slug', app(SystemSettings::class)->get('default_plan'))->where('is_active', true)->first()
                ?? SubscriptionPlan::where('slug', config('saas.default_plan'))->where('is_active', true)->first()
                ?? SubscriptionPlan::where('slug', config('billing.free_plan'))->firstOrFail();
            $ownerRole = Role::system(Role::OWNER);
            // Free plan (या trial_days = 0) → कोई trial नहीं, सीधे active
            $withTrial = ! $plan->isFree() && (int) $plan->trial_days > 0;
            $trialEndsAt = $withTrial ? now()->addDays((int) $plan->trial_days) : null;

            // 1. Owner user
            $user = User::create([
                'name' => $data['name'],
                'email' => Str::lower($data['email']),
                'phone' => $data['phone'],
                'password' => $data['password'],
            ]);

            // 2. Tenant (workspace)
            $tenant = Tenant::create([
                'name' => $data['business_name'],
                'slug' => $this->uniqueSlug($data['business_name']),
                'email' => $user->email,
                'phone' => $data['phone'],
                'status' => $withTrial ? TenantStatus::Trialing : TenantStatus::Active,
                'trial_ends_at' => $trialEndsAt,
            ]);

            // 3. Owner membership
            $tenant->memberships()->create([
                'user_id' => $user->id,
                'role_id' => $ownerRole->id,
                'status' => TenantUserStatus::Active,
                'joined_at' => now(),
            ]);

            // 4. Default workspace setup
            $user->forceFill(['current_tenant_id' => $tenant->id])->save();

            $tenant->subscriptions()->create([
                'subscription_plan_id' => $plan->id,
                'status' => $withTrial ? SubscriptionStatus::Trialing : SubscriptionStatus::Active,
                'billing_cycle' => BillingCycle::Monthly,
                'amount' => $withTrial ? $plan->price_monthly : 0,
                'currency' => $plan->currency,
                'trial_ends_at' => $trialEndsAt,
                'current_period_start' => $withTrial ? null : now(),
            ]);

            $team = Team::create([
                'tenant_id' => $tenant->id,
                'name' => config('saas.default_team'),
                'assignment_strategy' => AssignmentStrategy::Manual,
            ]);

            $agent = Agent::create([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'display_name' => $user->name,
                'availability' => AgentAvailability::Offline,
            ]);
            $agent->teams()->attach($team->id);

            // 5. Audit log (password कभी log में नहीं)
            AuditLog::create([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'event' => 'tenant.registered',
                'auditable_type' => Tenant::class,
                'auditable_id' => $tenant->id,
                'new_values' => ['business_name' => $tenant->name, 'plan' => $plan->slug, 'owner_email' => $user->email],
                'ip_address' => $ip,
                'user_agent' => $userAgent ? Str::limit($userAgent, 500, '') : null,
            ]);

            return [$user, $tenant];
        });

        // 6. Verification email — transaction के बाद, ताकि rollback हुए account को email न जाए।
        //    Mail server की गड़बड़ी से registration fail न हो: error log होगा, user "Resend" दबा सकता है।
        try {
            event(new Registered($user));
        } catch (Throwable $e) {
            report($e);
        }

        return ['user' => $user, 'tenant' => $tenant];
    }

    /** "Sharma Electronics" → "sharma-electronics" (पहले से हो तो "sharma-electronics-x7k2") */
    private function uniqueSlug(string $businessName): string
    {
        $base = Str::limit(Str::slug($businessName), 60, '') ?: 'workspace';
        $slug = $base;

        while (Tenant::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.Str::lower(Str::random(4));
        }

        return $slug;
    }
}
