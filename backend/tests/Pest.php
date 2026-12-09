<?php

use App\Enums\BillingCycle;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantUserStatus;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)   // हर test साफ़ database (webwhatsapp_testing) पर
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/*
|--------------------------------------------------------------------------
| Auth / Tenancy helpers
|--------------------------------------------------------------------------
| createTenantMember('a@x.test', 'Shop A') → [User, Tenant]
| User उस tenant का active member बनता है (default role: owner) और वही उसका current workspace।
| Roles चाहिए, इसलिए test में पहले RoleSeeder चलाएँ।
*/
function createTenantMember(
    string $email,
    string $business,
    string $role = Role::OWNER,
    ?Tenant $tenant = null,
    string $password = 'Secret@123',
): array {
    $user = User::factory()->create(['email' => $email, 'password' => $password]);
    if (! $tenant) {
        $tenant = Tenant::factory()->create(['name' => $business]);
        // असली app में हर workspace की subscription होती है (registration)। Tests: सब features, कोई limit नहीं —
        // billing / limit वाले tests subscribeTenant() से अपना plan देते हैं।
        subscribeTenant($tenant, testPlan());
    }

    $tenant->memberships()->create([
        'user_id' => $user->id,
        'role_id' => Role::system($role)->id,
        'status' => TenantUserStatus::Active,
        'joined_at' => now(),
    ]);

    $user->forceFill(['current_tenant_id' => $tenant->id])->save();

    return [$user->fresh(), $tenant];
}

/** Tests का plan: हर feature, कोई limit नहीं (inactive — billing page पर नहीं दिखता) */
function testPlan(): SubscriptionPlan
{
    return SubscriptionPlan::query()->firstOrCreate(['slug' => 'test-unlimited'], [
        'name' => 'Test Unlimited', 'price_monthly' => 1, 'price_yearly' => 10, 'currency' => 'INR', 'trial_days' => 0,
        'is_active' => false, 'sort_order' => 99,
        'features' => array_map(fn () => true, config('billing.features')),
    ]);
}

/** Workspace को plan दो (latest subscription = current) */
function subscribeTenant(Tenant $tenant, SubscriptionPlan|string $plan, array $attributes = []): Subscription
{
    $plan = is_string($plan) ? SubscriptionPlan::query()->where('slug', $plan)->firstOrFail() : $plan;

    return Subscription::withoutTenantScope()->create([
        'tenant_id' => $tenant->id,
        'subscription_plan_id' => $plan->id,
        'status' => SubscriptionStatus::Active,
        'billing_cycle' => BillingCycle::Monthly,
        'amount' => $plan->price_monthly,
        'currency' => $plan->currency,
        'current_period_start' => now(),
        'current_period_end' => $plan->isFree() ? null : now()->addMonth(),
        ...$attributes,
    ]);
}

/**
 * Test में सारी requests एक ही app instance में चलती हैं — auth guard और session याद रहते हैं।
 * असली दुनिया में "दूसरा browser / नई request" जैसा बनाने के लिए दोनों भूल जाओ।
 */
function freshBrowser(): void
{
    app('auth')->forgetGuards();
    app('session')->driver()->flush();
    // Scoped services (TenantPermissions का per-request cache) — असली app में हर request नया होता है
    app()->forgetScopedInstances();
}
