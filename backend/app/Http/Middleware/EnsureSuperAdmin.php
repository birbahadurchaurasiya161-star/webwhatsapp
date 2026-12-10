<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\IpUtils;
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
    public const ACTIVITY_KEY = 'admin.last_activity';

    public function __construct(private readonly CurrentTenant $currentTenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! self::ipAllowed($request)) {
            return response()->json(['message' => 'The admin panel is not available from this network.'], 403);
        }

        if (! $user || ! $user->is_super_admin) {
            return response()->json(['message' => 'This area is restricted to platform administrators.'], 403);
        }

        if ($user->status !== UserStatus::Active || ! $user->hasVerifiedEmail()) {
            Auth::guard('web')->logout();

            return response()->json(['message' => 'Your administrator account is not active.'], 403);
        }

        // Idle timeout: X मिनट कुछ न किया → session ख़त्म, फिर से login
        $idle = (int) config('saas.admin_idle_minutes');
        if ($idle > 0 && $request->hasSession()) {
            $last = (int) $request->session()->get(self::ACTIVITY_KEY, 0);
            if ($last > 0 && now()->getTimestamp() - $last > $idle * 60) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Your admin session expired after inactivity. Please sign in again.', 'reason' => 'idle_timeout'], 401);
            }
            $request->session()->put(self::ACTIVITY_KEY, now()->getTimestamp());
        }

        // 2FA ज़रूरी पर अभी setup नहीं → सिर्फ़ setup वाले routes
        if (config('saas.admin_require_2fa') && $user->two_factor_confirmed_at === null
            && ! $request->routeIs('api.v1.admin.me', 'api.v1.admin.security.*')) {
            return response()->json(['message' => 'Turn on two-factor sign-in to use the admin panel.', 'reason' => 'two_factor_setup_required'], 403);
        }

        $this->currentTenant->enterPlatformMode();

        return $next($request);
    }

    /** ADMIN_ALLOWED_IPS खाली = सब; नहीं तो IP / CIDR match */
    public static function ipAllowed(Request $request): bool
    {
        $allowed = (array) config('saas.admin_allowed_ips');

        return $allowed === [] || IpUtils::checkIp((string) $request->ip(), $allowed);
    }
}
