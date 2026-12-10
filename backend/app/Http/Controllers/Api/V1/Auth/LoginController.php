<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\AuthSession;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * POST /api/v1/auth/login   { email, password, remember }
 *
 * 1. Email + password जाँच (rate limited) — LoginRequest
 * 2. Account disabled तो नहीं?
 * 3. कोई active workspace है? (suspended tenant के users login नहीं कर सकते)
 * 4. नई session id (session fixation से बचाव) + last login + audit log
 */
class LoginController extends Controller
{
    public function __invoke(LoginRequest $request, TenantResolver $resolver): JsonResponse
    {
        $request->authenticate();

        /** @var User $user */
        $user = Auth::guard('web')->user();

        if ($user->status !== UserStatus::Active) {
            $this->reject($request);

            return response()->json(['message' => 'Your account has been disabled. Please contact support.'], 403);
        }

        // Platform admins business login से नहीं — सिर्फ़ /admin/login (अलग session rules)
        if ($user->is_super_admin) {
            $this->reject($request);

            return response()->json(['message' => 'Platform administrators must sign in at the admin panel.'], 403);
        }

        $tenant = $resolver->resolve($user);

        if (! $tenant) {
            $this->reject($request);

            return response()->json(['message' => 'Your workspace is not active. Please contact support.'], 403);
        }

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->saveQuietly();

        AuditLog::create([
            'tenant_id' => $tenant?->getKey(),
            'user_id' => $user->getKey(),
            'event' => 'user.login',
            'auditable_type' => User::class,
            'auditable_id' => $user->getKey(),
            'new_values' => ['remember' => $request->boolean('remember')],
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
        ]);

        return response()->json([
            'message' => 'Logged in successfully.',
            ...AuthSession::make($user, $tenant),
        ]);
    }

    /** Password सही था पर login की अनुमति नहीं — session और remember cookie दोनों हटाओ */
    private function reject(Request $request): void
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
