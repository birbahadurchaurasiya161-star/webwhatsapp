<?php

use App\Enums\BillingCycle;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappAccount;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SubscriptionPlanSeeder;
use Illuminate\Database\Eloquent\MassAssignmentException;

/*
|--------------------------------------------------------------------------
| Super Admin Panel — सिर्फ़ platform administrators; असली DB data
|--------------------------------------------------------------------------
*/

function superAdmin(string $email = 'root@platform.test'): User
{
    $admin = User::factory()->create(['email' => $email, 'password' => 'Admin@12345']);
    $admin->forceFill(['is_super_admin' => true])->save();

    return $admin->fresh();
}

function subscribe(Tenant $tenant, string $slug, SubscriptionStatus $status, BillingCycle $cycle = BillingCycle::Monthly): Subscription
{
    $plan = SubscriptionPlan::where('slug', $slug)->firstOrFail();

    return Subscription::create([
        'tenant_id' => $tenant->id,
        'subscription_plan_id' => $plan->id,
        'status' => $status,
        'billing_cycle' => $cycle,
        'amount' => $cycle === BillingCycle::Yearly ? $plan->price_yearly : $plan->price_monthly,
        'currency' => 'INR',
    ]);
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class, SubscriptionPlanSeeder::class]);

    $this->admin = superAdmin();

    [$this->ravi, $this->shopA] = createTenantMember('ravi@a.test', 'Ravi Shop');
    [$this->priya, $this->shopB] = createTenantMember('priya@b.test', 'Priya Store');
    $this->shopB->forceFill(['status' => TenantStatus::Trialing])->save();

    // Platform statistics exact रहें — createTenantMember वाला test plan यहाँ नहीं चाहिए
    Subscription::withoutTenantScope()->delete();
    SubscriptionPlan::where('slug', 'test-unlimited')->delete();

    subscribe($this->shopA, 'basic', SubscriptionStatus::Active);                          // 999/month
    subscribe($this->shopB, 'pro', SubscriptionStatus::Trialing);

    Contact::factory()->count(2)->create(['tenant_id' => $this->shopA->id]);
    Lead::factory()->count(3)->create(['tenant_id' => $this->shopA->id]);
    Lead::factory()->create(['tenant_id' => $this->shopB->id]);
    WhatsappAccount::factory()->create(['tenant_id' => $this->shopA->id]);
});

/*
| Access control
*/

it('blocks guests and business users from every admin endpoint', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized();

    // Business owner (Ravi) — login है, पर super admin नहीं
    $this->actingAs($this->ravi, 'web')
        ->json($method, $uri)
        ->assertForbidden()
        ->assertJsonPath('message', 'This area is restricted to platform administrators.');
})->with([
    ['GET', '/api/v1/admin/me'],
    ['GET', '/api/v1/admin/dashboard'],
    ['GET', '/api/v1/admin/tenants'],
    ['PATCH', '/api/v1/admin/tenants/x/status'],
    ['GET', '/api/v1/admin/users'],
    ['GET', '/api/v1/admin/plans'],
    ['POST', '/api/v1/admin/plans'],
    ['GET', '/api/v1/admin/settings'],
    ['PUT', '/api/v1/admin/settings'],
    ['GET', '/api/v1/admin/audit-logs'],
]);

it('cannot become super admin by sending is_super_admin in a request', function () {
    // is_super_admin fillable नहीं — mass assignment पर Laravel रोक देता है
    expect(fn () => $this->ravi->update(['is_super_admin' => true, 'name' => 'Ravi K']))
        ->toThrow(MassAssignmentException::class);

    expect($this->ravi->fresh()->is_super_admin)->toBeFalse();
    $this->actingAs($this->ravi->fresh(), 'web')->getJson('/api/v1/admin/me')->assertForbidden();
});

it('logs in a super admin through the admin login', function () {
    $this->postJson('/api/v1/admin/auth/login', ['email' => 'root@platform.test', 'password' => 'Admin@12345'])
        ->assertOk()
        ->assertJsonPath('user.email', 'root@platform.test')
        ->assertJsonPath('user.is_super_admin', true);

    $this->getJson('/api/v1/admin/me')->assertOk();
    expect(AuditLog::where('event', 'admin.login')->where('user_id', $this->admin->id)->exists())->toBeTrue();
});

it('rejects a business user on the admin login with the generic message', function () {
    $this->postJson('/api/v1/admin/auth/login', ['email' => 'ravi@a.test', 'password' => 'Secret@123'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'These credentials do not match our records.');

    $this->getJson('/api/v1/admin/me')->assertUnauthorized();
    expect(AuditLog::where('event', 'admin.login_denied')->where('user_id', $this->ravi->id)->exists())->toBeTrue();
});

it('rejects wrong admin passwords and disabled admins', function () {
    $this->postJson('/api/v1/admin/auth/login', ['email' => 'root@platform.test', 'password' => 'wrong'])
        ->assertUnprocessable();

    $this->admin->forceFill(['status' => UserStatus::Disabled])->save();
    $this->postJson('/api/v1/admin/auth/login', ['email' => 'root@platform.test', 'password' => 'Admin@12345'])
        ->assertUnprocessable();

    // पहले से logged-in disabled admin भी बाहर
    freshBrowser();
    $this->actingAs($this->admin->fresh(), 'web')->getJson('/api/v1/admin/dashboard')->assertForbidden();
});

/*
| Dashboard — असली आँकड़े
*/

it('returns real platform-wide statistics', function () {
    $data = $this->actingAs($this->admin, 'web')->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');

    expect($data['businesses']['total'])->toBe(2)
        ->and($data['businesses']['by_status']['active'])->toBe(1)
        ->and($data['businesses']['by_status']['trialing'])->toBe(1)
        ->and($data['users']['total'])->toBe(2)                 // super admin गिना नहीं जाता
        ->and($data['subscriptions']['active'])->toBe(1)
        ->and($data['subscriptions']['trialing'])->toBe(1)
        ->and((float) $data['subscriptions']['mrr'])->toBe(999.0)
        ->and($data['leads']['total'])->toBe(4)                 // दोनों businesses के (हर lead के साथ उसका contact भी बनता है)
        ->and($data['whatsapp_accounts']['total'])->toBe(1)
        ->and($data['signups_trend'])->toHaveCount(30)
        ->and(collect($data['signups_trend'])->sum('businesses'))->toBe(2)
        ->and($data['recent_businesses'])->toHaveCount(2)
        ->and(collect($data['subscriptions']['by_plan'])->firstWhere('slug', 'pro')['count'])->toBe(1);
});

it('counts yearly subscriptions as one twelfth in MRR', function () {
    Subscription::withoutTenantScope()->where('tenant_id', $this->shopB->id)->update(['status' => 'active', 'billing_cycle' => 'yearly', 'amount' => 12000]);

    expect((float) $this->actingAs($this->admin, 'web')->getJson('/api/v1/admin/dashboard')->json('data.subscriptions.mrr'))
        ->toBe(1999.0);
});

/*
| Customer management
*/

it('lists, searches and filters businesses with usage counts', function () {
    $this->actingAs($this->admin, 'web');

    $all = $this->getJson('/api/v1/admin/tenants')->assertOk();
    expect($all->json('meta.total'))->toBe(2);

    $a = collect($all->json('data'))->firstWhere('name', 'Ravi Shop');
    expect($a['owner']['email'])->toBe('ravi@a.test')
        ->and($a['subscription']['plan_slug'])->toBe('basic')
        ->and($a['counts'])->toMatchArray(['users' => 1, 'contacts' => 2, 'leads' => 3, 'whatsapp_accounts' => 1]);

    expect($this->getJson('/api/v1/admin/tenants?search=priya@b')->json('data.*.name'))->toBe(['Priya Store'])
        ->and($this->getJson('/api/v1/admin/tenants?status=trialing')->json('data.*.name'))->toBe(['Priya Store'])
        ->and($this->getJson('/api/v1/admin/tenants?plan=basic')->json('data.*.name'))->toBe(['Ravi Shop']);

    $this->getJson('/api/v1/admin/tenants?status=hacked')->assertUnprocessable();
});

it('shows a business with its members', function () {
    $this->actingAs($this->admin, 'web')
        ->getJson("/api/v1/admin/tenants/{$this->shopA->ulid}")
        ->assertOk()
        ->assertJsonPath('data.name', 'Ravi Shop')
        ->assertJsonPath('members.0.email', 'ravi@a.test')
        ->assertJsonPath('members.0.role', 'Owner');

    $this->getJson('/api/v1/admin/tenants/01zzzzzzzzzzzzzzzzzzzzzzzz')->assertNotFound();
});

it('suspends a business, which locks its users out, and logs it', function () {
    $this->actingAs($this->admin, 'web')
        ->patchJson("/api/v1/admin/tenants/{$this->shopA->ulid}/status", ['status' => 'suspended'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reason']);

    $this->patchJson("/api/v1/admin/tenants/{$this->shopA->ulid}/status", ['status' => 'suspended', 'reason' => 'Payment fraud'])
        ->assertOk()
        ->assertJsonPath('data.status', 'suspended');

    $log = AuditLog::withoutTenantScope()->where('event', 'admin.tenant.status_changed')->firstOrFail();
    expect($log->tenant_id)->toBe($this->shopA->id)
        ->and($log->user_id)->toBe($this->admin->id)
        ->and($log->old_values)->toBe(['status' => 'active'])
        ->and($log->new_values)->toEqual(['status' => 'suspended', 'reason' => 'Payment fraud']);

    // Ravi अब login नहीं कर सकता और tenant API भी बंद
    freshBrowser();
    $this->postJson('/api/v1/auth/login', ['email' => 'ravi@a.test', 'password' => 'Secret@123'])->assertForbidden();
    freshBrowser();
    $this->actingAs($this->ravi, 'web')->getJson('/api/v1/contacts')->assertForbidden();

    // दोबारा activate
    freshBrowser();
    $this->actingAs($this->admin, 'web')
        ->patchJson("/api/v1/admin/tenants/{$this->shopA->ulid}/status", ['status' => 'active', 'reason' => 'Resolved'])
        ->assertOk();
    freshBrowser();
    $this->actingAs($this->ravi, 'web')->getJson('/api/v1/contacts')->assertOk();
});

it('changes a business plan with the plan price at the time', function () {
    $pro = SubscriptionPlan::where('slug', 'pro')->first();

    $this->actingAs($this->admin, 'web')
        ->patchJson("/api/v1/admin/tenants/{$this->shopA->ulid}/subscription", [
            'plan_id' => $pro->id, 'billing_cycle' => 'yearly', 'status' => 'active',
        ])
        ->assertOk()
        ->assertJsonPath('data.subscription.plan_slug', 'pro')
        ->assertJsonPath('data.subscription.amount', 29990);

    $log = AuditLog::withoutTenantScope()->where('event', 'admin.tenant.subscription_changed')->firstOrFail();
    expect($log->old_values)->toEqual(['plan' => 'basic', 'billing_cycle' => 'monthly', 'status' => 'active'])
        ->and($log->new_values['plan'])->toBe('pro');
});

/*
| Users
*/

it('lists customer users with their businesses but not super admins', function () {
    $response = $this->actingAs($this->admin, 'web')->getJson('/api/v1/admin/users')->assertOk();

    expect($response->json('data.*.email'))->toEqualCanonicalizing(['ravi@a.test', 'priya@b.test'])
        ->and(collect($response->json('data'))->firstWhere('email', 'ravi@a.test')['businesses'][0]['name'])->toBe('Ravi Shop')
        ->and($response->getContent())->not->toContain('password')->not->toContain('remember_token');
});

it('disables a user, which blocks their login', function () {
    $this->actingAs($this->admin, 'web')
        ->patchJson("/api/v1/admin/users/{$this->ravi->ulid}/status", ['status' => 'disabled', 'reason' => 'Spam'])
        ->assertOk()
        ->assertJsonPath('data.status', 'disabled');

    freshBrowser();
    $this->postJson('/api/v1/auth/login', ['email' => 'ravi@a.test', 'password' => 'Secret@123'])
        ->assertForbidden()
        ->assertJsonPath('message', 'Your account has been disabled. Please contact support.');
});

it('cannot change a super admin from the users screen', function () {
    $other = superAdmin('second@platform.test');

    $this->actingAs($this->admin, 'web')
        ->patchJson("/api/v1/admin/users/{$other->ulid}/status", ['status' => 'disabled', 'reason' => 'test'])
        ->assertForbidden();

    expect($other->fresh()->status)->toBe(UserStatus::Active);
});

/*
| Plans
*/

it('lists plans with subscriber counts', function () {
    $plans = collect($this->actingAs($this->admin, 'web')->getJson('/api/v1/admin/plans')->assertOk()->json('data'));

    expect($plans->pluck('slug')->all())->toBe(['free', 'basic', 'pro', 'enterprise'])
        ->and($plans->firstWhere('slug', 'basic')['active_subscriptions'])->toBe(1);
});

it('creates and updates a plan with validation', function () {
    $this->actingAs($this->admin, 'web');
    $payload = [
        'name' => 'Scale', 'slug' => 'scale', 'description' => 'Big teams',
        'price_monthly' => 9999, 'price_yearly' => 99990, 'currency' => 'inr', 'trial_days' => 30,
        'max_users' => null, 'max_contacts' => null, 'max_whatsapp_numbers' => 10, 'max_campaigns_per_month' => null,
        'max_leads' => 0,
        'features' => ['automation' => true, 'evil_feature' => true], 'is_active' => true, 'sort_order' => 4,
    ];

    $id = $this->postJson('/api/v1/admin/plans', $payload)
        ->assertCreated()
        ->assertJsonPath('data.currency', 'INR')
        ->assertJsonPath('data.features.automation', true)
        ->assertJsonPath('data.max_leads', 0)
        ->assertJsonMissingPath('data.features.evil_feature')
        ->json('data.id');

    $this->postJson('/api/v1/admin/plans', $payload)->assertUnprocessable()->assertJsonValidationErrors(['slug']);
    $this->postJson('/api/v1/admin/plans', [...$payload, 'slug' => 'Bad Slug!', 'price_monthly' => -1])
        ->assertJsonValidationErrors(['slug', 'price_monthly']);

    $this->patchJson("/api/v1/admin/plans/{$id}", [...$payload, 'price_monthly' => 8999, 'is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.price_monthly', 8999)
        ->assertJsonPath('data.is_active', false);

    expect(AuditLog::where('event', 'admin.plan.updated')->first()->new_values)
        ->toMatchArray(['is_active' => false]);
});

it('does not change existing subscription prices when a plan price changes', function () {
    $growth = SubscriptionPlan::where('slug', 'basic')->first();

    $this->actingAs($this->admin, 'web')->patchJson("/api/v1/admin/plans/{$growth->id}", [
        ...$growth->only(['name', 'slug', 'description', 'currency', 'trial_days', 'max_users', 'max_contacts', 'max_whatsapp_numbers', 'max_campaigns_per_month', 'features', 'sort_order']),
        'price_monthly' => 1299, 'price_yearly' => 12990, 'is_active' => true,
    ])->assertOk();

    expect((float) Subscription::withoutTenantScope()->where('tenant_id', $this->shopA->id)->value('amount'))->toBe(999.0);
});

/*
| System settings — सच में लागू होती हैं
*/

it('saves settings and closes registration', function () {
    $this->actingAs($this->admin, 'web')
        ->putJson('/api/v1/admin/settings', [
            'platform_name' => 'ChatDesk', 'support_email' => 'help@chatdesk.test',
            'registration_enabled' => false, 'default_plan' => 'basic',
        ])
        ->assertOk()
        ->assertJsonPath('data.platform_name', 'ChatDesk')
        ->assertJsonPath('data.registration_enabled', false);

    expect(AuditLog::where('event', 'admin.settings.updated')->first()->new_values)
        ->toMatchArray(['platform_name' => 'ChatDesk', 'registration_enabled' => false]);

    freshBrowser();
    $this->getJson('/api/v1/platform')
        ->assertOk()
        ->assertExactJson(['data' => ['platform_name' => 'ChatDesk', 'support_email' => 'help@chatdesk.test', 'registration_enabled' => false]]);

    $this->postJson('/api/v1/auth/register', [
        'name' => 'New Owner', 'business_name' => 'New Biz', 'email' => 'new@biz.test',
        'phone' => '+919876543210', 'password' => 'Str0ng@Pass!', 'password_confirmation' => 'Str0ng@Pass!',
    ])->assertForbidden()->assertJsonPath('message', 'New registrations are currently closed. Please try again later.');
});

it('uses the default plan from settings for new registrations', function () {
    $this->actingAs($this->admin, 'web')->putJson('/api/v1/admin/settings', [
        'platform_name' => 'WebWhatsApp', 'support_email' => null, 'registration_enabled' => true, 'default_plan' => 'basic',
    ])->assertOk();

    freshBrowser();
    $this->postJson('/api/v1/auth/register', [
        'name' => 'New Owner', 'business_name' => 'New Biz', 'email' => 'new@biz.test',
        'phone' => '+919876543210', 'password' => 'Str0ng@Pass!', 'password_confirmation' => 'Str0ng@Pass!',
    ])->assertCreated();

    $tenant = Tenant::where('name', 'New Biz')->firstOrFail();
    expect(Subscription::withoutTenantScope()->where('tenant_id', $tenant->id)->first()->plan()->value('slug'))->toBe('basic');
});

it('rejects an inactive or unknown default plan and never exposes secrets', function () {
    SubscriptionPlan::where('slug', 'basic')->update(['is_active' => false]);

    $response = $this->actingAs($this->admin, 'web')->putJson('/api/v1/admin/settings', [
        'platform_name' => 'X1', 'registration_enabled' => true, 'default_plan' => 'basic',
    ])->assertUnprocessable()->assertJsonPath('errors.default_plan.0', 'The default plan must be an active plan.');

    $settings = $this->getJson('/api/v1/admin/settings')->assertOk()->getContent();
    expect($settings)->not->toContain((string) config('app.key'))
        ->and($settings)->not->toContain('DB_PASSWORD');
});

/*
| Audit logs
*/

it('lists and filters audit logs across all businesses and masks secrets', function () {
    AuditLog::create(['tenant_id' => $this->shopA->id, 'user_id' => $this->ravi->id, 'event' => 'contact.created', 'new_values' => ['name' => 'X']]);
    AuditLog::create(['tenant_id' => $this->shopB->id, 'user_id' => $this->priya->id, 'event' => 'integration.connected', 'new_values' => ['api_key' => 'sk-live-123', 'nested' => ['password' => 'p']]]);

    $this->actingAs($this->admin, 'web');

    $all = $this->getJson('/api/v1/admin/audit-logs')->assertOk();
    expect($all->json('total'))->toBe(2)
        ->and($all->json('events'))->toContain('contact.created', 'integration.connected')
        ->and($all->getContent())->not->toContain('sk-live-123');

    $b = $this->getJson("/api/v1/admin/audit-logs?tenant={$this->shopB->ulid}")->json('data');
    expect($b)->toHaveCount(1)
        ->and($b[0]['business']['name'])->toBe('Priya Store')
        ->and($b[0]['new_values'])->toEqual(['api_key' => '••••••', 'nested' => ['password' => '••••••']]);

    expect($this->getJson('/api/v1/admin/audit-logs?event=contact.created')->json('data.0.user.email'))->toBe('ravi@a.test')
        ->and($this->getJson('/api/v1/admin/audit-logs?user=priya')->json('total'))->toBe(1)
        ->and($this->getJson('/api/v1/admin/audit-logs?from=2000-01-01&to=2000-01-02')->json('total'))->toBe(0);
});

it('keeps tenant isolation strict for business users after admin requests', function () {
    $this->actingAs($this->admin, 'web')->getJson('/api/v1/admin/dashboard')->assertOk();

    freshBrowser();
    expect($this->actingAs($this->ravi, 'web')->getJson('/api/v1/leads')->json('data'))->toHaveCount(3);

    // Super admin किसी tenant का member नहीं → tenant APIs पर उसे भी data नहीं
    freshBrowser();
    $this->actingAs($this->admin, 'web')->getJson('/api/v1/leads')->assertForbidden();
});
