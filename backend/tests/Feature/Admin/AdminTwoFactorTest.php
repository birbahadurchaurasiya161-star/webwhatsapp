<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Security\TwoFactor;

/*
|--------------------------------------------------------------------------
| Super admin two-factor sign-in (TOTP, RFC 6238)
|--------------------------------------------------------------------------
*/

function tfAdmin(): User
{
    $admin = User::factory()->create(['email' => 'tf@platform.test', 'password' => 'Admin@12345']);
    $admin->forceFill(['is_super_admin' => true])->save();

    return $admin->fresh();
}

/** Admin का 2FA चालू करके secret लौटाओ */
function enableTwoFactor(User $admin): string
{
    $tf = app(TwoFactor::class);
    $secret = $tf->generateSecret();
    $admin->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => ['aaaaa-bbbbb', 'ccccc-ddddd']])->save();

    return $secret;
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->admin = tfAdmin();
    $this->tf = app(TwoFactor::class);
});

it('matches the RFC 6238 test vector', function () {
    // RFC 6238 Appendix B: ASCII "12345678901234567890", T = 59 s → 94287082 (6 digits: 287082)
    expect($this->tf->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1))->toBe('287082')
        ->and($this->tf->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(1111111109, 30)))->toBe('081804');
});

it('sets up two-factor sign-in with a password, QR code and a confirming code', function () {
    $this->actingAs($this->admin, 'web');
    $this->postJson('/api/v1/admin/security/two-factor', ['password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('password');

    $start = $this->postJson('/api/v1/admin/security/two-factor', ['password' => 'Admin@12345'])->assertOk()->json('data');
    expect($start['qr_svg'])->toContain('<svg')->and($start['otpauth_uri'])->toStartWith('otpauth://totp/');
    $secret = str_replace(' ', '', $start['secret']);

    $this->postJson('/api/v1/admin/security/two-factor/confirm', ['code' => '000000'])->assertUnprocessable();
    $codes = $this->postJson('/api/v1/admin/security/two-factor/confirm', ['code' => $this->tf->currentCode($secret)])
        ->assertOk()->json('data.recovery_codes');

    expect($codes)->toHaveCount(8)
        ->and($this->admin->fresh()->two_factor_confirmed_at)->not->toBeNull()
        ->and($this->getJson('/api/v1/admin/me')->json('user.two_factor_enabled'))->toBeTrue()
        ->and(AuditLog::where('event', 'admin.two_factor.enabled')->exists())->toBeTrue();
    // Secret कभी API में वापस नहीं
    expect($this->getJson('/api/v1/admin/security')->getContent())->not->toContain($secret);
});

it('asks for a code after the password and logs in only with a valid one', function () {
    $secret = enableTwoFactor($this->admin);

    $this->postJson('/api/v1/admin/auth/login', ['email' => 'tf@platform.test', 'password' => 'Admin@12345'])
        ->assertOk()->assertJsonPath('two_factor', true);
    $this->assertGuest('web');
    $this->getJson('/api/v1/admin/me')->assertUnauthorized();

    $this->postJson('/api/v1/admin/auth/two-factor', ['code' => '123456'])->assertUnprocessable();
    $this->assertGuest('web');

    $code = $this->tf->currentCode($secret);
    $this->postJson('/api/v1/admin/auth/two-factor', ['code' => $code])->assertOk()->assertJsonPath('user.email', 'tf@platform.test');
    $this->assertAuthenticatedAs($this->admin, 'web');
    expect(AuditLog::where('event', 'admin.login')->latest('id')->first()->new_values)->toBe(['two_factor' => 'authenticator']);
});

it('does not accept the same code twice', function () {
    $secret = enableTwoFactor($this->admin);
    $code = $this->tf->currentCode($secret);
    expect($this->tf->verify($this->admin, $secret, $code))->toBeTrue()
        ->and($this->tf->verify($this->admin, $secret, $code))->toBeFalse();
});

it('accepts each recovery code once', function () {
    enableTwoFactor($this->admin);

    $this->postJson('/api/v1/admin/auth/login', ['email' => 'tf@platform.test', 'password' => 'Admin@12345'])->assertOk();
    $this->postJson('/api/v1/admin/auth/two-factor', ['recovery_code' => 'AAAAA-BBBBB'])->assertOk();
    expect($this->admin->fresh()->two_factor_recovery_codes)->toBe(['ccccc-ddddd']);

    $this->postJson('/api/v1/auth/logout')->assertOk();
    freshBrowser();
    $this->postJson('/api/v1/admin/auth/login', ['email' => 'tf@platform.test', 'password' => 'Admin@12345'])->assertOk();
    $this->postJson('/api/v1/admin/auth/two-factor', ['recovery_code' => 'aaaaa-bbbbb'])->assertUnprocessable();
});

it('needs the password step first and expires it', function () {
    $secret = enableTwoFactor($this->admin);
    $this->postJson('/api/v1/admin/auth/two-factor', ['code' => $this->tf->currentCode($secret)])->assertUnprocessable();

    $this->postJson('/api/v1/admin/auth/login', ['email' => 'tf@platform.test', 'password' => 'Admin@12345'])->assertOk();
    $this->travel(6)->minutes();
    $this->postJson('/api/v1/admin/auth/two-factor', ['code' => $this->tf->currentCode($secret)])
        ->assertUnprocessable()->assertJsonPath('errors.code.0', 'Your sign-in expired. Enter your email and password again.');
    $this->assertGuest('web');
});

it('starts over after five wrong codes', function () {
    $secret = enableTwoFactor($this->admin);
    $this->postJson('/api/v1/admin/auth/login', ['email' => 'tf@platform.test', 'password' => 'Admin@12345'])->assertOk();
    foreach (range(1, 5) as $i) {
        $this->postJson('/api/v1/admin/auth/two-factor', ['code' => '000000'])->assertUnprocessable();
    }
    $this->postJson('/api/v1/admin/auth/two-factor', ['code' => $this->tf->currentCode($secret)])->assertUnprocessable();
    $this->assertGuest('web');
});

it('blocks the panel until two-factor is set up when it is required', function () {
    config(['saas.admin_require_2fa' => true]);
    $this->actingAs($this->admin, 'web');

    $this->getJson('/api/v1/admin/dashboard')->assertForbidden()->assertJsonPath('reason', 'two_factor_setup_required');
    $this->getJson('/api/v1/admin/me')->assertOk()->assertJsonPath('user.two_factor_required', true);
    $this->getJson('/api/v1/admin/security')->assertOk();

    enableTwoFactor($this->admin);
    $this->getJson('/api/v1/admin/dashboard')->assertOk();
});

it('turns two-factor off only with the password and a code', function () {
    $secret = enableTwoFactor($this->admin);
    $this->actingAs($this->admin, 'web');

    $this->deleteJson('/api/v1/admin/security/two-factor', ['password' => 'Admin@12345', 'code' => '000000'])->assertUnprocessable();
    $this->deleteJson('/api/v1/admin/security/two-factor', ['password' => 'Admin@12345', 'code' => $this->tf->currentCode($secret)])
        ->assertOk()->assertJsonPath('data.enabled', false);
    expect($this->admin->fresh()->two_factor_secret)->toBeNull();
});
