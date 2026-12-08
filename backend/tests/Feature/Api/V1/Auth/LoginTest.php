<?php

use App\Enums\TenantStatus;
use App\Enums\TenantUserStatus;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    // Browser (React app) जैसी request — Sanctum तभी session cookie इस्तेमाल करता है
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    [$this->user, $this->tenant] = createTenantMember('ravi@shop.test', 'Ravi Shop');
});

function loginAs(string $email = 'ravi@shop.test', string $password = 'Secret@123', bool $remember = false): array
{
    return ['email' => $email, 'password' => $password, 'remember' => $remember];
}

it('logs in with valid credentials and returns the session', function () {
    $this->postJson('/api/v1/auth/login', loginAs())
        ->assertOk()
        ->assertJsonPath('message', 'Logged in successfully.')
        ->assertJsonPath('user.email', 'ravi@shop.test')
        ->assertJsonPath('tenant.id', $this->tenant->ulid)
        ->assertJsonPath('role', 'owner')
        ->assertJsonMissingPath('user.password');

    $this->assertAuthenticatedAs($this->user, 'web');

    $user = $this->user->fresh();
    expect($user->last_login_at)->not->toBeNull()
        ->and($user->last_login_ip)->toBe('127.0.0.1')
        ->and(AuditLog::withoutTenantScope()->where('event', 'user.login')->where('user_id', $user->id)->exists())->toBeTrue();
});

it('accepts the email in any case and with spaces', function () {
    $this->postJson('/api/v1/auth/login', loginAs('  RAVI@Shop.TEST '))->assertOk();
});

it('shows the same error for a wrong password and an unknown email', function () {
    $wrongPassword = $this->postJson('/api/v1/auth/login', loginAs(password: 'Wrong@123'));
    $unknownEmail = $this->postJson('/api/v1/auth/login', loginAs('nobody@shop.test'));

    $wrongPassword->assertUnprocessable()->assertJsonPath('errors.email.0', 'These credentials do not match our records.');
    $unknownEmail->assertUnprocessable()->assertJsonPath('errors.email.0', 'These credentials do not match our records.');
    $this->assertGuest('web');
});

it('validates the login form', function () {
    $this->postJson('/api/v1/auth/login', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'password']);

    $this->postJson('/api/v1/auth/login', ['email' => 'not-an-email', 'password' => 'x'])
        ->assertJsonValidationErrors(['email']);
});

it('locks the account for a minute after 5 wrong passwords', function () {
    foreach (range(1, 5) as $i) {
        $this->postJson('/api/v1/auth/login', loginAs(password: 'Wrong@123'))->assertUnprocessable();
    }

    // सही password भी अब काम नहीं करेगा
    $this->postJson('/api/v1/auth/login', loginAs())
        ->assertTooManyRequests()
        ->assertJsonPath('errors.email.0', fn (string $message) => str_starts_with($message, 'Too many login attempts.'));

    $this->assertGuest('web');

    // 61 सेकंड बाद फिर से login हो सकता है
    $this->travel(61)->seconds();
    $this->postJson('/api/v1/auth/login', loginAs())->assertOk();
});

it('sets a remember-me cookie only when asked', function () {
    $recaller = Auth::guard('web')->getRecallerName();

    $this->postJson('/api/v1/auth/login', loginAs())->assertOk()->assertCookieMissing($recaller);
    $this->postJson('/api/v1/auth/logout')->assertOk();

    $response = $this->postJson('/api/v1/auth/login', loginAs(remember: true))->assertOk()->assertCookie($recaller);
    expect($this->user->fresh()->remember_token)->not->toBeEmpty();

    // Cookie लगभग 30 दिन (AUTH_REMEMBER_MINUTES) तक valid
    $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === $recaller);
    expect($cookie->getExpiresTime())->toBeGreaterThan(now()->addDays(29)->timestamp)
        ->and($cookie->getExpiresTime())->toBeLessThan(now()->addDays(31)->timestamp)
        ->and($cookie->isHttpOnly())->toBeTrue();
});

it('blocks a disabled user', function () {
    $this->user->update(['status' => UserStatus::Disabled]);

    $this->postJson('/api/v1/auth/login', loginAs())
        ->assertForbidden()
        ->assertJsonPath('message', 'Your account has been disabled. Please contact support.');

    $this->assertGuest('web');
});

it('blocks a user whose only workspace is suspended', function () {
    $this->tenant->update(['status' => TenantStatus::Suspended]);

    $this->postJson('/api/v1/auth/login', loginAs())
        ->assertForbidden()
        ->assertJsonPath('message', 'Your workspace is not active. Please contact support.');

    $this->assertGuest('web');
});

it('moves the user to another active workspace when the current one is suspended', function () {
    $other = Tenant::factory()->create(['name' => 'Second Shop']);
    $other->memberships()->create([
        'user_id' => $this->user->id,
        'role_id' => Role::system(Role::AGENT)->id,
        'status' => TenantUserStatus::Active,
    ]);
    $this->tenant->update(['status' => TenantStatus::Suspended]);

    $this->postJson('/api/v1/auth/login', loginAs())
        ->assertOk()
        ->assertJsonPath('tenant.id', $other->ulid)
        ->assertJsonPath('role', 'agent');

    expect($this->user->fresh()->current_tenant_id)->toBe($other->id);
});

it('does not log in soft deleted users', function () {
    $this->user->delete();

    $this->postJson('/api/v1/auth/login', loginAs())->assertUnprocessable();
});

it('logs out and rotates the remember token', function () {
    $this->postJson('/api/v1/auth/login', loginAs(remember: true))->assertOk();
    $tokenBefore = $this->user->fresh()->remember_token;

    $this->postJson('/api/v1/auth/logout')->assertOk()->assertJsonPath('message', 'Logged out.');

    $this->assertGuest('web');
    expect($this->user->fresh()->remember_token)->not->toBe($tokenBefore);

    app('auth')->forgetGuards(); // अगली request = नया PHP process
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
});

it('protects private API routes from guests', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
})->with([
    ['GET', '/api/v1/auth/me'],
    ['POST', '/api/v1/auth/logout'],
    ['POST', '/api/v1/auth/logout-other-devices'],
    ['GET', '/api/v1/workspace'],
    ['GET', '/api/v1/workspaces'],
    ['POST', '/api/v1/workspaces/01jabcdefghjkmnpqrstvwxyz0/switch'],
]);

it('requires a verified email for workspace routes', function () {
    $this->user->forceFill(['email_verified_at' => null])->save();

    $this->actingAs($this->user, 'web')->getJson('/api/v1/workspace')
        ->assertForbidden()
        ->assertJsonPath('message', 'Your email address is not verified.');

    // /auth/me फिर भी चलता है — ताकि React "verify your email" दिखा सके
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.email_verified', false);
});

it('logs out other devices after confirming the password', function () {
    $this->postJson('/api/v1/auth/login', loginAs())->assertOk();
    $hashBefore = $this->user->fresh()->password;

    $this->postJson('/api/v1/auth/logout-other-devices', ['password' => 'Wrong@123'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);

    $this->postJson('/api/v1/auth/logout-other-devices', ['password' => 'Secret@123'])->assertOk();

    $user = $this->user->fresh();
    expect($user->password)->not->toBe($hashBefore)          // नया hash → बाकी sessions अमान्य
        ->and(Hash::check('Secret@123', $user->password))->toBeTrue(); // password वही
    $this->assertAuthenticatedAs($user, 'web');               // यह device logged in रहा
});

it('kicks out a session whose password hash is outdated', function () {
    // Device A login
    $this->postJson('/api/v1/auth/login', loginAs())->assertOk();
    $this->getJson('/api/v1/auth/me')->assertOk();

    // किसी दूसरे device से "logout other devices" (password hash बदला)
    User::whereKey($this->user->id)->update(['password' => Hash::make('Secret@123')]);
    Auth::guard('web')->forgetUser();

    // Device A की अगली request → Sanctum AuthenticateSession उसे logout कर देता है
    $this->getJson('/api/v1/auth/me')
        ->assertUnauthorized();
});
