<?php

use App\Enums\OrderStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Billing\SubscriptionService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SubscriptionPlanSeeder;

/*
|--------------------------------------------------------------------------
| Subscription plans — limits, features, upgrade / downgrade, trial, renewal (docs/BILLING.md)
|--------------------------------------------------------------------------
*/

function billingAdmin(): User
{
    $admin = User::factory()->create(['email' => 'billing-root@platform.test']);
    $admin->forceFill(['is_super_admin' => true])->save();

    return $admin->fresh();
}

function plan(string $slug): SubscriptionPlan
{
    return SubscriptionPlan::query()->where('slug', $slug)->firstOrFail();
}

/** Time travel / सीधे DB बदलाव के बाद — असली app में हर request नया होता है */
function newRequest(): void
{
    app()->forgetScopedInstances();
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class, SubscriptionPlanSeeder::class]);
    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->otherOwner, $this->other] = createTenantMember('owner@other.test', 'Other');
});

it('seeds Free, Basic, Pro and Enterprise with monthly and yearly prices', function () {
    $plans = SubscriptionPlan::query()->where('is_active', true)->orderBy('sort_order')->get();

    expect($plans->pluck('slug')->all())->toBe(['free', 'basic', 'pro', 'enterprise'])
        ->and(plan('basic')->price_yearly)->toBe('9990.00')
        ->and(plan('free')->hasFeature('campaigns'))->toBeFalse()
        ->and(plan('pro')->max_leads)->toBe(25000)
        ->and(plan('enterprise')->max_contacts)->toBeNull();
});

it('shows the workspace plan, usage and features from real data', function () {
    subscribeTenant($this->shop, 'basic');
    Contact::factory()->count(2)->create(['tenant_id' => $this->shop->id]);
    Contact::factory()->count(3)->create(['tenant_id' => $this->other->id]);   // दूसरे workspace के — नहीं गिने

    $data = $this->actingAs($this->owner, 'web')->getJson('/api/v1/billing')->assertOk()->json('data');

    expect($data['effective_plan']['slug'])->toBe('basic')
        ->and(collect($data['plans'])->pluck('slug')->all())->toBe(['free', 'basic', 'pro', 'enterprise'])
        ->and(collect($data['usage'])->firstWhere('key', 'max_contacts'))->toMatchArray(['used' => 2, 'limit' => 5000])
        ->and(collect($data['usage'])->firstWhere('key', 'max_users'))->toMatchArray(['used' => 2, 'limit' => 3])
        ->and(collect($data['features'])->firstWhere('key', 'automation')['enabled'])->toBeFalse()
        ->and($data['can_manage'])->toBeTrue();
});

it('requires billing permissions', function () {
    $this->actingAs($this->agent, 'web')->getJson('/api/v1/billing')->assertForbidden();
    $this->actingAs($this->agent, 'web')->postJson('/api/v1/billing/change', ['plan_id' => plan('pro')->id, 'billing_cycle' => 'monthly'])->assertForbidden();
});

it('blocks manual contacts and leads over the plan limit but keeps existing data', function () {
    subscribeTenant($this->shop, 'free');
    plan('free')->update(['max_contacts' => 1, 'max_leads' => 1]);
    Contact::factory()->create(['tenant_id' => $this->shop->id]);
    Lead::factory()->create(['tenant_id' => $this->shop->id]);

    $this->actingAs($this->owner, 'web')->postJson('/api/v1/contacts', ['name' => 'New', 'phone' => '+919812345678'])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/leads', ['name' => 'New lead', 'phone' => '+919812345679'])
        ->assertUnprocessable()->assertJsonValidationErrors('name');

    expect(Contact::withoutTenantScope()->where('tenant_id', $this->shop->id)->count())->toBe(1);
});

it('blocks plan features for changes but still allows reading old data', function () {
    subscribeTenant($this->shop, 'free');

    $this->actingAs($this->owner, 'web')->getJson('/api/v1/campaigns')->assertOk();
    $this->postJson('/api/v1/campaigns', ['name' => 'Sale'])
        ->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('feature', 'campaigns');
    $this->postJson('/api/v1/automations', [])->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
});

it('upgrades a paid plan with credit for unused days, only after payment is confirmed', function () {
    subscribeTenant($this->shop, 'basic', ['current_period_start' => now()->subDays(15), 'current_period_end' => now()->addDays(15)]);

    $quote = $this->actingAs($this->owner, 'web')->postJson('/api/v1/billing/quote', ['plan_id' => plan('pro')->id, 'billing_cycle' => 'monthly'])
        ->assertOk()->json('data');
    expect($quote['action'])->toBe('order')->and($quote['kind'])->toBe('upgrade')
        ->and((float) $quote['credit'])->toBeGreaterThan(450)->toBeLessThan(550)
        ->and((float) $quote['amount'])->toBe(round(2999 - (float) $quote['credit'], 2));

    $this->postJson('/api/v1/billing/change', ['plan_id' => plan('pro')->id, 'billing_cycle' => 'monthly'])->assertOk()->assertJsonPath('data.action', 'order');
    $order = SubscriptionOrder::withoutTenantScope()->where('tenant_id', $this->shop->id)->sole();
    expect($order->status)->toBe(OrderStatus::Pending)->and($order->number)->toStartWith('ORD-');

    // Payment confirm होने तक Basic ही
    newRequest();
    expect($this->getJson('/api/v1/billing')->json('data.effective_plan.slug'))->toBe('basic');

    freshBrowser();
    $this->actingAs(billingAdmin(), 'web')->postJson("/api/v1/admin/billing/orders/{$order->ulid}/mark-paid", ['payment_method' => 'upi', 'payment_reference' => 'UPI-REF-1001'])
        ->assertOk();

    $current = Subscription::withoutTenantScope()->where('tenant_id', $this->shop->id)->latest('id')->first();
    expect($current->plan->slug)->toBe('pro')->and($current->status)->toBe(SubscriptionStatus::Active)
        ->and($current->current_period_end->isAfter(now()->addDays(27)))->toBeTrue()
        ->and($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($order->fresh()->payment_reference)->toBe('UPI-REF-1001');
});

it('does not let a workspace user confirm its own payment', function () {
    subscribeTenant($this->shop, 'free');
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/billing/change', ['plan_id' => plan('pro')->id, 'billing_cycle' => 'yearly'])->assertOk();
    $order = SubscriptionOrder::withoutTenantScope()->sole();

    $this->postJson("/api/v1/admin/billing/orders/{$order->ulid}/mark-paid", ['payment_method' => 'upi', 'payment_reference' => 'FAKE-1'])->assertForbidden();
    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
});

it('keeps payment requests isolated per workspace', function () {
    subscribeTenant($this->shop, 'free');
    $this->actingAs($this->owner, 'web')->postJson('/api/v1/billing/change', ['plan_id' => plan('basic')->id, 'billing_cycle' => 'monthly'])->assertOk();
    $order = SubscriptionOrder::withoutTenantScope()->sole();

    freshBrowser();
    $this->actingAs($this->otherOwner, 'web')->postJson("/api/v1/billing/orders/{$order->ulid}/cancel")->assertNotFound();
    expect($this->getJson('/api/v1/billing')->json('data.orders'))->toBe([])
        ->and($order->fresh()->status)->toBe(OrderStatus::Pending);
});

it('schedules a downgrade for the end of the period, then moves to Free after grace without payment', function () {
    subscribeTenant($this->shop, 'pro', ['current_period_start' => now()->subDays(20), 'current_period_end' => now()->addDays(10)]);

    $this->actingAs($this->owner, 'web')->postJson('/api/v1/billing/change', ['plan_id' => plan('basic')->id, 'billing_cycle' => 'monthly'])
        ->assertOk()->assertJsonPath('data.action', 'schedule');
    newRequest();
    $data = $this->getJson('/api/v1/billing')->json('data');
    expect($data['effective_plan']['slug'])->toBe('pro')
        ->and($data['subscription']['scheduled_change']['plan']['name'])->toBe('Basic');

    // Period ख़त्म → Basic past_due + payment request
    $this->travel(11)->days();
    newRequest();
    app(SubscriptionService::class)->process();
    $current = Subscription::withoutTenantScope()->where('tenant_id', $this->shop->id)->latest('id')->first();
    expect($current->plan->slug)->toBe('basic')->and($current->status)->toBe(SubscriptionStatus::PastDue)
        ->and(SubscriptionOrder::withoutTenantScope()->where('status', 'pending')->sole()->kind->value)->toBe('downgrade');

    // Grace (7 दिन) में payment नहीं → Free, data वैसा ही
    $this->travel(8)->days();
    newRequest();
    app(SubscriptionService::class)->process();
    $current = Subscription::withoutTenantScope()->where('tenant_id', $this->shop->id)->latest('id')->first();
    expect($current->plan->slug)->toBe('free')->and($current->status)->toBe(SubscriptionStatus::Active);
});

it('ends a trial on Free without deleting data, even before the scheduler runs', function () {
    subscribeTenant($this->shop, 'pro', ['status' => SubscriptionStatus::Trialing, 'trial_ends_at' => now()->addDays(3), 'current_period_start' => null, 'current_period_end' => null]);
    Contact::factory()->count(3)->create(['tenant_id' => $this->shop->id]);

    $this->travel(4)->days();
    newRequest();
    // Scheduler अभी नहीं चला — फिर भी Pro की सुविधाएँ नहीं
    expect($this->actingAs($this->owner, 'web')->getJson('/api/v1/billing')->json('data.effective_plan.slug'))->toBe('free');

    $stats = app(SubscriptionService::class)->process();
    expect($stats['trials_ended'])->toBe(1)
        ->and($this->shop->fresh()->status)->toBe(TenantStatus::Active)
        ->and(Contact::withoutTenantScope()->where('tenant_id', $this->shop->id)->count())->toBe(3)
        ->and(Subscription::withoutTenantScope()->where('tenant_id', $this->shop->id)->where('status', 'expired')->count())->toBe(1);
});

it('creates a renewal request at period end and extends the period from the old end when paid', function () {
    $end = now()->addDays(2);
    subscribeTenant($this->shop, 'basic', ['current_period_start' => now()->subDays(28), 'current_period_end' => $end]);

    $this->travel(3)->days();
    newRequest();
    app(SubscriptionService::class)->process();
    $order = SubscriptionOrder::withoutTenantScope()->where('tenant_id', $this->shop->id)->sole();
    expect($order->kind->value)->toBe('renewal');

    // Grace में अभी भी Basic
    newRequest();
    expect($this->actingAs($this->owner, 'web')->getJson('/api/v1/billing')->json('data.effective_plan.slug'))->toBe('basic');

    app(SubscriptionService::class)->markPaid($order, 'bank_transfer', 'NEFT-778', billingAdmin());
    $current = Subscription::withoutTenantScope()->where('tenant_id', $this->shop->id)->latest('id')->first();
    expect($current->status)->toBe(SubscriptionStatus::Active)
        ->and($current->current_period_start->timestamp)->toBe($end->timestamp)
        ->and($current->current_period_end->timestamp)->toBe($end->copy()->addMonth()->timestamp);
});

it('switches a trial to Free immediately and refuses inactive plans', function () {
    subscribeTenant($this->shop, 'pro', ['status' => SubscriptionStatus::Trialing, 'trial_ends_at' => now()->addDays(5), 'current_period_end' => null]);

    $this->actingAs($this->owner, 'web')->postJson('/api/v1/billing/change', ['plan_id' => plan('free')->id, 'billing_cycle' => 'monthly'])
        ->assertOk()->assertJsonPath('data.action', 'switch_now');
    $this->postJson('/api/v1/billing/change', ['plan_id' => plan('free')->id, 'billing_cycle' => 'monthly'])->assertUnprocessable();

    plan('basic')->update(['is_active' => false]);
    $this->postJson('/api/v1/billing/change', ['plan_id' => plan('basic')->id, 'billing_cycle' => 'monthly'])
        ->assertUnprocessable()->assertJsonValidationErrors('plan');
});
