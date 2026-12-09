<?php

use App\Actions\Auth\RegisterBusiness;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Enums\TenantUserStatus;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\LeadSource;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Team;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SubscriptionPlanSeeder;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class, SubscriptionPlanSeeder::class]);
    Notification::fake();
});

function registrationPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Ravi Sharma',
        'business_name' => 'Sharma Electronics',
        'email' => 'Ravi@Sharma.test',
        'phone' => '+91 98765-43210',
        'password' => 'Secret@123',
        'password_confirmation' => 'Secret@123',
    ], $overrides);
}

/** Tenant-scoped models — test में current tenant set नहीं है, इसलिए scope हटाकर गिनते हैं */
function countFor(string $model, Tenant $tenant): int
{
    return $model::withoutTenantScope()->where('tenant_id', $tenant->id)->count();
}

it('registers a business with tenant, owner and default workspace', function () {
    $response = $this->postJson('/api/v1/auth/register', registrationPayload());

    $response->assertCreated()
        ->assertJsonPath('user.email', 'ravi@sharma.test')
        ->assertJsonPath('user.phone', '+919876543210')
        ->assertJsonPath('user.email_verified', false)
        ->assertJsonPath('tenant.name', 'Sharma Electronics')
        ->assertJsonPath('tenant.slug', 'sharma-electronics')
        ->assertJsonPath('tenant.status', 'trialing')
        ->assertJsonPath('role', 'owner');

    // 1. User — password hashed, plain text कहीं नहीं
    $user = User::where('email', 'ravi@sharma.test')->firstOrFail();
    expect($user->password)->not->toBe('Secret@123')
        ->and(Hash::check('Secret@123', $user->password))->toBeTrue()
        ->and($user->is_super_admin)->toBeFalse()
        ->and($user->email_verified_at)->toBeNull();

    // 2. Tenant
    $tenant = Tenant::where('slug', 'sharma-electronics')->firstOrFail();
    expect($tenant->status)->toBe(TenantStatus::Trialing)
        ->and($tenant->trial_ends_at)->not->toBeNull();

    // 3. Owner membership
    $membership = $tenant->memberships()->where('user_id', $user->id)->firstOrFail();
    expect($membership->role->slug)->toBe(Role::OWNER)
        ->and($membership->status)->toBe(TenantUserStatus::Active);

    // 4. Default workspace
    expect($user->current_tenant_id)->toBe($tenant->id);

    $subscription = Subscription::withoutTenantScope()->where('tenant_id', $tenant->id)->firstOrFail();
    expect($subscription->status)->toBe(SubscriptionStatus::Trialing)
        ->and($subscription->plan->slug)->toBe('pro');

    $team = Team::withoutTenantScope()->where('tenant_id', $tenant->id)->firstOrFail();
    $agent = Agent::withoutTenantScope()->where('tenant_id', $tenant->id)->firstOrFail();
    expect($team->name)->toBe('General')
        ->and($agent->user_id)->toBe($user->id)
        ->and($agent->teams()->pluck('teams.id')->all())->toBe([$team->id])
        ->and(countFor(LeadSource::class, $tenant))->toBe(7)
        ->and(countFor(AuditLog::class, $tenant))->toBe(1);

    // Sanctum session login हो गया
    $this->assertAuthenticatedAs($user, 'web');

    // Verification email गया
    Notification::assertSentTo($user, VerifyEmail::class);
});

it('never exposes the password or numeric ids', function () {
    $json = $this->postJson('/api/v1/auth/register', registrationPayload())->json();

    expect(json_encode($json))->not->toContain('Secret@123')->not->toContain('password')
        ->and($json['user']['id'])->toBeString()->toHaveLength(26)
        ->and($json['tenant']['id'])->toBeString()->toHaveLength(26);
});

it('validates required fields', function () {
    $this->postJson('/api/v1/auth/register', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'business_name', 'email', 'phone', 'password']);

    expect(User::count())->toBe(0)->and(Tenant::count())->toBe(0);
});

it('rejects invalid input', function (array $override, string $field) {
    $this->postJson('/api/v1/auth/register', registrationPayload($override))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'bad email' => [['email' => 'not-an-email'], 'email'],
    'phone without country code' => [['phone' => '9876543210'], 'phone'],
    'phone too short' => [['phone' => '+91123'], 'phone'],
    'weak password' => [['password' => 'password', 'password_confirmation' => 'password'], 'password'],
    'short password' => [['password' => 'Ab1', 'password_confirmation' => 'Ab1'], 'password'],
    'password mismatch' => [['password_confirmation' => 'Different@123'], 'password'],
    'name too short' => [['name' => 'R'], 'name'],
]);

it('rejects a duplicate email (case insensitive)', function () {
    $this->postJson('/api/v1/auth/register', registrationPayload())->assertCreated();
    $this->postJson('/api/v1/auth/logout')->assertOk();

    $this->postJson('/api/v1/auth/register', registrationPayload(['email' => 'RAVI@sharma.test']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);

    expect(Tenant::count())->toBe(1);
});

it('gives every tenant a unique slug', function () {
    $action = app(RegisterBusiness::class);
    $first = $action->handle(registrationPayload(['email' => 'a@shop.test', 'phone' => '+919000000001']));
    $second = $action->handle(registrationPayload(['email' => 'b@shop.test', 'phone' => '+919000000002']));

    expect($first['tenant']->slug)->toBe('sharma-electronics')
        ->and($second['tenant']->slug)->toStartWith('sharma-electronics-')
        ->and($second['tenant']->slug)->not->toBe($first['tenant']->slug);
});

it('rolls back everything when a step fails', function () {
    // Default plan भी नहीं और Free fallback भी नहीं → बीच में fail
    config(['saas.default_plan' => 'does-not-exist']);
    SubscriptionPlan::query()->where('slug', 'free')->delete();

    expect(fn () => app(RegisterBusiness::class)->handle(registrationPayload()))
        ->toThrow(ModelNotFoundException::class);

    expect(User::count())->toBe(0)->and(Tenant::count())->toBe(0);
    Notification::assertNothingSent();
});

it('verifies the email through the signed link', function () {
    $this->postJson('/api/v1/auth/register', registrationPayload())->assertCreated();
    $user = User::firstOrFail();

    $url = URL::temporarySignedRoute('api.v1.auth.verification.verify', now()->addHour(), [
        'user' => $user->ulid,
        'hash' => sha1($user->email),
    ], absolute: false);

    $this->getJson($url)->assertOk()->assertJsonPath('verified', true);
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();

    // दोबारा click — कोई error नहीं
    $this->getJson($url)->assertOk()->assertJsonPath('message', 'Your email is already verified.');
});

it('sends a verification link that points to the React app', function () {
    $this->postJson('/api/v1/auth/register', registrationPayload())->assertCreated();
    $user = User::firstOrFail();

    Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification) use ($user) {
        $url = $notification->toMail($user)->actionUrl;

        return str_starts_with($url, config('saas.frontend_url').'/verify-email/'.$user->ulid.'/')
            && str_contains($url, 'signature=') && str_contains($url, 'expires=');
    });
});

it('rejects tampered, expired or wrong-hash links', function () {
    $this->postJson('/api/v1/auth/register', registrationPayload())->assertCreated();
    $user = User::firstOrFail();
    $params = ['user' => $user->ulid, 'hash' => sha1($user->email)];

    $valid = URL::temporarySignedRoute('api.v1.auth.verification.verify', now()->addHour(), $params, absolute: false);
    $this->getJson($valid.'x')->assertForbidden();

    $expired = URL::temporarySignedRoute('api.v1.auth.verification.verify', now()->subMinute(), $params, absolute: false);
    $this->getJson($expired)->assertForbidden();

    $wrongHash = URL::temporarySignedRoute('api.v1.auth.verification.verify', now()->addHour(), ['user' => $user->ulid, 'hash' => sha1('other@x.test')], absolute: false);
    $this->getJson($wrongHash)->assertForbidden();

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('resends the verification email for a logged in user', function () {
    $this->postJson('/api/v1/auth/register', registrationPayload())->assertCreated();

    $this->postJson('/api/v1/auth/email/verification-notification')->assertAccepted();
    Notification::assertSentToTimes(User::firstOrFail(), VerifyEmail::class, 2);
});

it('requires login for me, logout and resend', function () {
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    $this->postJson('/api/v1/auth/logout')->assertUnauthorized();
    $this->postJson('/api/v1/auth/email/verification-notification')->assertUnauthorized();
});

it('returns the current user, workspace and role from /me', function () {
    $this->postJson('/api/v1/auth/register', registrationPayload())->assertCreated();

    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('user.name', 'Ravi Sharma')
        ->assertJsonPath('tenant.name', 'Sharma Electronics')
        ->assertJsonPath('role', 'owner');

    $this->postJson('/api/v1/auth/logout')->assertOk();
    $this->assertGuest('web');
});

it('rate limits registration attempts', function () {
    foreach (range(1, 5) as $i) {
        $this->postJson('/api/v1/auth/register', [])->assertUnprocessable();
    }

    $this->postJson('/api/v1/auth/register', [])->assertTooManyRequests();
});
