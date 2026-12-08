<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuthSession;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Tenancy\TenantResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 *  - GET  /api/v1/auth/me                     → login user + current workspace + role
 *  - POST /api/v1/auth/logout                 → इस device से logout
 *  - POST /api/v1/auth/logout-other-devices   → बाकी सारे devices/browsers से logout (password चाहिए)
 */
class SessionController extends Controller
{
    public function me(Request $request, TenantResolver $resolver): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(AuthSession::make($user, $resolver->resolve($user)));
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $this->audit($request, $user, 'user.logout');

        // Session ख़त्म + remember-me cookie हटती है + remember_token बदल जाता है
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Logged out.']);
    }

    /**
     * Laravel password hash को दोबारा बनाता है (password वही रहता है)।
     * बाकी devices की session/remember cookie में पुराना hash है → अगली request पर वो अपने-आप logout।
     * (Sanctum का AuthenticateSession middleware यह जाँच करता है।)
     */
    public function logoutOtherDevices(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'current_password:web'],
        ]);

        Auth::guard('web')->logoutOtherDevices($validated['password']);

        /** @var User $user */
        $user = $request->user();
        $this->audit($request, $user, 'user.logout_other_devices');

        return response()->json(['message' => 'You have been logged out of all other devices.']);
    }

    private function audit(Request $request, User $user, string $event): void
    {
        AuditLog::create([
            'tenant_id' => $user->current_tenant_id,
            'user_id' => $user->getKey(),
            'event' => $event,
            'auditable_type' => User::class,
            'auditable_id' => $user->getKey(),
            'ip_address' => $request->ip(),
        ]);
    }
}
