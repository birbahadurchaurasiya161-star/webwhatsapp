<?php

namespace Database\Seeders;

use App\Enums\AgentAvailability;
use App\Enums\AssignmentStrategy;
use App\Enums\BillingCycle;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Enums\TenantUserStatus;
use App\Models\Agent;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\Team;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * सिर्फ़ local development के लिए demo data। Production में कभी नहीं चलता।
 *
 * Login (local only) — password .env के SEED_DEMO_PASSWORD से (default: "password"):
 *   Super admin : admin@webwhatsapp.test
 *   Tenant owner: owner@demo.test
 *   Agent       : agent@demo.test
 */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('DemoDataSeeder skipped in production.');

            return;
        }

        $password = Hash::make(env('SEED_DEMO_PASSWORD', 'password'));

        // 1. Platform super admin (किसी tenant का member नहीं)
        $admin = User::updateOrCreate(['email' => 'admin@webwhatsapp.test'], [
            'name' => 'Platform Admin',
            'password' => $password,
        ]);
        $admin->forceFill(['is_super_admin' => true, 'email_verified_at' => now()])->save();

        // 2. Demo tenant (बनते ही 3 default lead sources अपने-आप)
        $tenant = Tenant::firstOrCreate(['slug' => 'demo-company'], [
            'name' => 'Demo Company',
            'email' => 'owner@demo.test',
            'status' => TenantStatus::Trialing,
            'trial_ends_at' => now()->addDays(14),
        ]);

        // 3. Owner और Agent users + memberships
        $owner = User::updateOrCreate(['email' => 'owner@demo.test'], ['name' => 'Demo Owner', 'password' => $password]);
        $agentUser = User::updateOrCreate(['email' => 'agent@demo.test'], ['name' => 'Demo Agent', 'password' => $password]);

        foreach ([[$owner, Role::OWNER], [$agentUser, Role::AGENT]] as [$user, $roleSlug]) {
            $tenant->memberships()->updateOrCreate(['user_id' => $user->id], [
                'role_id' => Role::system($roleSlug)->id,
                'status' => TenantUserStatus::Active,
                'joined_at' => now(),
            ]);
            $user->forceFill(['current_tenant_id' => $tenant->id, 'email_verified_at' => now()])->save();
        }

        // 4. Trial subscription (Pro plan) — पहले से कोई subscription हो तो नहीं छूते
        $plan = SubscriptionPlan::where('slug', 'pro')->firstOrFail();
        $tenant->subscriptions()->exists() || $tenant->subscriptions()->create(['subscription_plan_id' => $plan->id,
            'status' => SubscriptionStatus::Trialing,
            'billing_cycle' => BillingCycle::Monthly,
            'amount' => $plan->price_monthly,
            'currency' => $plan->currency,
            'trial_ends_at' => $tenant->trial_ends_at,
        ]);

        // 5. Support team + agent profile
        $team = Team::withoutTenantScope()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'Support'],
            ['assignment_strategy' => AssignmentStrategy::RoundRobin, 'is_active' => true],
        );

        $agent = Agent::withoutTenantScope()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'user_id' => $agentUser->id],
            ['display_name' => 'Demo Agent', 'availability' => AgentAvailability::Online, 'is_active' => true],
        );

        $agent->teams()->syncWithoutDetaching([$team->id]);
    }
}
