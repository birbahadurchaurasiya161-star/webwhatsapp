<?php

use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

const GENERIC_SENT = 'If an account exists for this email, we have sent a password reset link. Please check your inbox.';
const INVALID_LINK = 'This password reset link is invalid or has expired. Please request a new one.';

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    [$this->user] = createTenantMember('ravi@shop.test', 'Ravi Shop');
    Notification::fake();
});

/** Forgot password request भेजो और email में गया token लौटाओ */
function requestResetToken(string $email = 'ravi@shop.test'): ?string
{
    test()->postJson('/api/v1/auth/forgot-password', ['email' => $email])->assertOk();

    $token = null;
    Notification::assertSentTo(User::where('email', $email)->first(), ResetPassword::class, function ($n) use (&$token) {
        $token = $n->token;

        return true;
    });

    return $token;
}

function resetPayload(string $token, array $overrides = []): array
{
    return array_merge([
        'token' => $token,
        'email' => 'ravi@shop.test',
        'password' => 'NewSecret@456',
        'password_confirmation' => 'NewSecret@456',
    ], $overrides);
}

/*
| Forgot password
*/

it('emails a reset link that opens the React reset page', function () {
    $this->postJson('/api/v1/auth/forgot-password', ['email' => '  RAVI@Shop.test '])
        ->assertOk()
        ->assertJsonPath('message', GENERIC_SENT);

    Notification::assertSentTo($this->user, ResetPassword::class, function (ResetPassword $n) {
        $mail = $n->toMail($this->user);

        return $mail->subject === 'Reset your password — '.config('app.name')
            && $mail->actionUrl === config('saas.frontend_url').'/reset-password/'.$n->token.'?email=ravi%40shop.test'
            && str_contains(implode(' ', array_merge($mail->introLines, $mail->outroLines)), 'expires in 60 minutes');
    });
});

it('stores only a hash of the token, never the token itself', function () {
    $token = requestResetToken();
    $row = DB::table('password_reset_tokens')->where('email', 'ravi@shop.test')->first();

    expect($token)->toHaveLength(64)
        ->and($row->token)->not->toBe($token)
        ->and(Hash::check($token, $row->token))->toBeTrue();
});

it('gives the same answer for unknown and disabled accounts without sending email', function () {
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@shop.test'])
        ->assertOk()->assertJsonPath('message', GENERIC_SENT);

    $this->user->update(['status' => UserStatus::Disabled]);
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ravi@shop.test'])
        ->assertOk()->assertJsonPath('message', GENERIC_SENT);

    Notification::assertNothingSent();
});

it('sends at most one email per minute to the same user', function () {
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ravi@shop.test'])->assertOk();
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ravi@shop.test'])
        ->assertOk()->assertJsonPath('message', GENERIC_SENT);

    Notification::assertSentToTimes($this->user, ResetPassword::class, 1);

    $this->travel(61)->seconds();
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ravi@shop.test'])->assertOk();
    Notification::assertSentToTimes($this->user, ResetPassword::class, 2);
});

it('validates the forgot password email', function () {
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'not-an-email'])
        ->assertUnprocessable()->assertJsonValidationErrors(['email']);
});

it('rate limits forgot password requests', function () {
    foreach (range(1, 3) as $i) {
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ravi@shop.test'])->assertOk();
    }

    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ravi@shop.test'])->assertTooManyRequests();
});

/*
| Link validation
*/

it('reports whether a reset link is still valid', function () {
    $token = requestResetToken();

    $this->postJson('/api/v1/auth/reset-password/validate', ['token' => $token, 'email' => 'ravi@shop.test'])
        ->assertOk()->assertJsonPath('valid', true);

    $this->postJson('/api/v1/auth/reset-password/validate', ['token' => str_repeat('a', 64), 'email' => 'ravi@shop.test'])
        ->assertUnprocessable()->assertJsonPath('valid', false)->assertJsonPath('message', INVALID_LINK);

    $this->postJson('/api/v1/auth/reset-password/validate', ['token' => $token, 'email' => 'other@shop.test'])
        ->assertUnprocessable()->assertJsonPath('valid', false);
});

it('treats a link older than 60 minutes as expired', function () {
    $token = requestResetToken();
    $this->travel(61)->minutes();

    $this->postJson('/api/v1/auth/reset-password/validate', ['token' => $token, 'email' => 'ravi@shop.test'])
        ->assertUnprocessable()->assertJsonPath('valid', false);

    $this->postJson('/api/v1/auth/reset-password', resetPayload($token))
        ->assertUnprocessable()
        ->assertJsonPath('message', INVALID_LINK)
        ->assertJsonValidationErrors(['token']);

    expect(Hash::check('Secret@123', $this->user->fresh()->password))->toBeTrue();
});

/*
| Reset password
*/

it('resets the password with a valid link', function () {
    Event::fake([PasswordReset::class]);
    $token = requestResetToken();
    $this->user->setRememberToken('old-remember-token');
    $this->user->save();

    $this->postJson('/api/v1/auth/reset-password', resetPayload($token))
        ->assertOk()
        ->assertJsonPath('message', 'Your password has been reset. You can now log in with your new password.');

    $user = $this->user->fresh();
    expect(Hash::check('NewSecret@456', $user->password))->toBeTrue()
        ->and(Hash::check('Secret@123', $user->password))->toBeFalse()
        ->and($user->remember_token)->not->toBe('old-remember-token')
        ->and(DB::table('password_reset_tokens')->where('email', 'ravi@shop.test')->exists())->toBeFalse()
        ->and(AuditLog::withoutTenantScope()->where('event', 'user.password_reset')->where('user_id', $user->id)->exists())->toBeTrue();

    Event::assertDispatched(PasswordReset::class);

    // नए password से login, पुराने से नहीं
    $this->postJson('/api/v1/auth/login', ['email' => 'ravi@shop.test', 'password' => 'Secret@123'])->assertUnprocessable();
    $this->postJson('/api/v1/auth/login', ['email' => 'ravi@shop.test', 'password' => 'NewSecret@456'])->assertOk();
});

it('allows a reset link to be used only once', function () {
    $token = requestResetToken();

    $this->postJson('/api/v1/auth/reset-password', resetPayload($token))->assertOk();
    $this->postJson('/api/v1/auth/reset-password', resetPayload($token, [
        'password' => 'Another@789', 'password_confirmation' => 'Another@789',
    ]))->assertUnprocessable()->assertJsonPath('message', INVALID_LINK);
});

it('invalidates the old link when a new one is requested', function () {
    $first = requestResetToken();
    $this->travel(61)->seconds();
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ravi@shop.test'])->assertOk();

    $this->postJson('/api/v1/auth/reset-password', resetPayload($first))->assertUnprocessable();
});

it('rejects a token used with a different email', function () {
    [$priya] = createTenantMember('priya@b.test', 'Priya Store');
    $token = requestResetToken();

    // Ravi का token लेकर Priya का password बदलने की कोशिश
    $this->postJson('/api/v1/auth/reset-password', resetPayload($token, ['email' => 'priya@b.test']))
        ->assertUnprocessable()->assertJsonPath('message', INVALID_LINK);

    expect(Hash::check('Secret@123', $priya->fresh()->password))->toBeTrue();
});

it('validates the new password', function (array $override, string $field) {
    $token = requestResetToken();

    $this->postJson('/api/v1/auth/reset-password', resetPayload($token, $override))
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);

    // Validation fail पर token बचा रहता है — user दोबारा कोशिश कर सकता है
    expect(Password::broker()->tokenExists($this->user, $token))->toBeTrue();
})->with([
    'too short' => [['password' => 'Ab1', 'password_confirmation' => 'Ab1'], 'password'],
    'no uppercase' => [['password' => 'secret@123', 'password_confirmation' => 'secret@123'], 'password'],
    'no number' => [['password' => 'Secret@abc', 'password_confirmation' => 'Secret@abc'], 'password'],
    'mismatch' => [['password_confirmation' => 'Different@456'], 'password'],
    'missing token' => [['token' => ''], 'token'],
]);

it('logs out other sessions after a password reset', function () {
    // Device A पर login
    $this->postJson('/api/v1/auth/login', ['email' => 'ravi@shop.test', 'password' => 'Secret@123'])->assertOk();
    $this->getJson('/api/v1/auth/me')->assertOk();

    // किसी और जगह से password reset
    $token = requestResetToken();
    $this->postJson('/api/v1/auth/reset-password', resetPayload($token))->assertOk();

    // Device A की अगली request — पुराना password hash → logout
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
});
