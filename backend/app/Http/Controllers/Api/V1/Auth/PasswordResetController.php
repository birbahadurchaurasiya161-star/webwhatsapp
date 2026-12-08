<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Laravel का built-in Password Broker इस्तेमाल करता है (कोई custom token logic नहीं):
 *
 *  - POST /api/v1/auth/forgot-password            → email पर reset link
 *  - POST /api/v1/auth/reset-password/validate    → link अभी valid है? (React पहले ही "expired" दिखा सके)
 *  - POST /api/v1/auth/reset-password             → नया password save
 *
 * Token सुरक्षा (Laravel की):
 *  - 64 अक्षर का random token; database (password_reset_tokens) में सिर्फ़ उसका bcrypt hash
 *  - 60 मिनट में expire (config/auth.php → passwords.users.expire)
 *  - एक बार इस्तेमाल के बाद delete; नया link माँगने पर पुराना बेकार
 *  - एक user के लिए 60 सेकंड में एक ही email (throttle)
 */
class PasswordResetController extends Controller
{
    /** हर स्थिति में एक ही जवाब — ताकि कोई यह पता न लगा सके कि कौन-सा email registered है */
    private const SENT_MESSAGE = 'If an account exists for this email, we have sent a password reset link. Please check your inbox.';

    private const INVALID_LINK_MESSAGE = 'This password reset link is invalid or has expired. Please request a new one.';

    public function forgot(Request $request): JsonResponse
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $validated = $request->validate(['email' => ['required', 'string', 'email', 'max:191']]);

        // सिर्फ़ active users को link (disabled account का password reset नहीं)।
        // नतीजा (sent / user नहीं मिला / throttled) user को नहीं बताते — जवाब हमेशा एक जैसा।
        Password::broker()->sendResetLink([
            'email' => $validated['email'],
            'status' => UserStatus::Active->value,
        ]);

        return response()->json(['message' => self::SENT_MESSAGE]);
    }

    public function validateToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:191'],
        ]);

        $user = Password::broker()->getUser(['email' => Str::lower($validated['email'])]);

        if (! $user || ! Password::broker()->tokenExists($user, $validated['token'])) {
            return response()->json(['message' => self::INVALID_LINK_MESSAGE, 'valid' => false], 422);
        }

        return response()->json(['message' => 'This reset link is valid.', 'valid' => true]);
    }

    public function reset(Request $request): JsonResponse
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);

        $validated = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:191'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
        ], [
            'password.confirmed' => 'The passwords do not match.',
        ]);

        $status = Password::broker()->reset($validated, function (User $user, string $password) use ($request) {
            // 'hashed' cast password को bcrypt करेगा।
            // remember_token बदला → पुरानी "Remember me" cookies बेकार।
            // Password hash बदला → बाकी devices की sessions भी अपने-आप ख़त्म (AuthenticateSession)।
            $user->forceFill(['password' => $password])
                ->setRememberToken(Str::random(60));
            $user->save();

            event(new PasswordReset($user));

            AuditLog::create([
                'tenant_id' => $user->current_tenant_id,
                'user_id' => $user->getKey(),
                'event' => 'user.password_reset',
                'auditable_type' => User::class,
                'auditable_id' => $user->getKey(),
                'ip_address' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            ]);
        });

        if ($status !== Password::PASSWORD_RESET) {
            // INVALID_TOKEN (गलत/expired/इस्तेमाल हो चुका) या INVALID_USER — दोनों का एक ही message
            return response()->json([
                'message' => self::INVALID_LINK_MESSAGE,
                'errors' => ['token' => [self::INVALID_LINK_MESSAGE]],
            ], 422);
        }

        return response()->json(['message' => 'Your password has been reset. You can now log in with your new password.']);
    }
}
