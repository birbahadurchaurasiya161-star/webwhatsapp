<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\Admin\AdminUserResource;
use App\Models\User;
use App\Services\Security\TwoFactor;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 *  - POST /api/v1/admin/auth/login → सिर्फ़ super admin (बाकी सबको वही "credentials" error)
 *  - GET  /api/v1/admin/me         → admin panel का session check
 *
 * Logout: आम /api/v1/auth/logout ही।
 */
class AdminAuthController extends Controller
{
    private const PENDING_KEY = 'admin.2fa_pending';

    public function __construct(private readonly TwoFactor $twoFactor) {}

    public function login(LoginRequest $request): JsonResponse
    {
        // Allowlist से बाहर का IP — password जाँचे बिना (brute force भी नहीं)
        if (! EnsureSuperAdmin::ipAllowed($request)) {
            Audit::record($request, 'admin.login_blocked_ip', null, null, null, ['ip' => $request->ip()]);

            return response()->json(['message' => 'Admin sign-in is not allowed from this network.'], 403);
        }

        // Admin पर "remember me" नहीं — session idle timeout के साथ ख़त्म हो
        $request->merge(['remember' => false]);
        $request->authenticate();

        /** @var User $user */
        $user = Auth::guard('web')->user();

        // Business user या disabled admin: password सही हो तब भी वही generic error —
        // ताकि कोई यह पता न लगा सके कि कौन-सा email admin है।
        if (! $user->is_super_admin || $user->status !== UserStatus::Active || ! $user->hasVerifiedEmail()) {
            // Logout से पहले log — ताकि दिखे कि किस user ने admin panel में घुसने की कोशिश की
            Audit::record($request, 'admin.login_denied', $user);

            Auth::guard('web')->logout();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            throw ValidationException::withMessages([
                'email' => 'These credentials do not match our records.',
            ]);
        }

        // 2FA चालू → अभी login नहीं; password सही होने का निशान session में (5 मिनट), फिर code
        if ($this->twoFactor->enabled($user)) {
            Auth::guard('web')->logout();
            $request->session()->regenerate();
            $request->session()->put(self::PENDING_KEY, ['user_id' => $user->getKey(), 'expires_at' => now()->addMinutes(5)->getTimestamp(), 'attempts' => 0]);

            return response()->json(['message' => 'Enter the code from your authenticator app.', 'two_factor' => true]);
        }

        return $this->completeLogin($request, $user, null);
    }

    /** Login का दूसरा step: authenticator code या recovery code */
    public function twoFactor(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required_without:recovery_code', 'nullable', 'string', 'max:10'],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:20'],
        ]);
        $pending = $request->session()->get(self::PENDING_KEY);
        $user = $pending && $pending['expires_at'] >= now()->getTimestamp() ? User::query()->find($pending['user_id']) : null;

        if (! $user || ! $user->is_super_admin || $user->status !== UserStatus::Active || ! $this->twoFactor->enabled($user)) {
            $request->session()->forget(self::PENDING_KEY);
            throw ValidationException::withMessages(['code' => 'Your sign-in expired. Enter your email and password again.']);
        }

        $via = ! empty($data['code']) ? 'authenticator' : 'recovery_code';
        $ok = $via === 'authenticator'
            ? $this->twoFactor->verify($user, $user->two_factor_secret, $data['code'])
            : $this->twoFactor->useRecoveryCode($user, $data['recovery_code']);

        if (! $ok) {
            $pending['attempts']++;
            // 5 गलत codes → फिर से password से शुरू
            $pending['attempts'] >= 5 ? $request->session()->forget(self::PENDING_KEY) : $request->session()->put(self::PENDING_KEY, $pending);
            Audit::record($request, 'admin.two_factor.failed', $user);

            throw ValidationException::withMessages(['code' => $pending['attempts'] >= 5
                ? 'Too many wrong codes. Enter your email and password again.'
                : 'That code is not valid.']);
        }

        $request->session()->forget(self::PENDING_KEY);
        Auth::guard('web')->login($user);

        return $this->completeLogin($request, $user, $via);
    }

    private function completeLogin(Request $request, User $user, ?string $twoFactorVia): JsonResponse
    {
        if ($request->hasSession()) {
            $request->session()->regenerate();
            $request->session()->put(EnsureSuperAdmin::ACTIVITY_KEY, now()->getTimestamp());
        }

        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->saveQuietly();
        Audit::record($request, 'admin.login', $user, null, null, $twoFactorVia ? ['two_factor' => $twoFactorVia] : null);

        return response()->json([
            'message' => 'Logged in successfully.',
            'user' => new AdminUserResource($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => new AdminUserResource($request->user())]);
    }
}
