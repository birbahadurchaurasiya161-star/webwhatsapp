<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 'super.admin' — Super Admin Panel के हर route पर (auth:sanctum के बाद)।
 *
 * - is_super_admin = true (DB flag; किसी form/API से सेट नहीं हो सकता — User::$fillable में नहीं)
 * - account active + email verified
 * - फिर platform mode: tenant scope हटता है ताकि सारे businesses के आँकड़े दिखें।
 *   यह सिर्फ़ यहीं होता है — आम users के लिए हर API request strict (fail closed) ही रहती है।
 */
class EnsureSuperAdmin
{
    public function __construct(private readonly CurrentTenant $currentTenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user || ! $user->is_super_admin) {
            return response()->json(['message' => 'This area is restricted to platform administrators.'], 403);
        }

        if ($user->status !== UserStatus::Active || ! $user->hasVerifiedEmail()) {
            Auth::guard('web')->logout();

            return response()->json(['message' => 'Your administrator account is not active.'], 403);
        }

        $this->currentTenant->enterPlatformMode();

        return $next($request);
    }
}
