<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\Admin\AdminUserResource;
use App\Models\User;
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

        if ($request->hasSession()) {
            $request->session()->regenerate();
            $request->session()->put(EnsureSuperAdmin::ACTIVITY_KEY, now()->getTimestamp());
        }

        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->saveQuietly();
        Audit::record($request, 'admin.login', $user);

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
