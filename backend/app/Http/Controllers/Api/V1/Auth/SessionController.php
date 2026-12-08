<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\TenantResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 *  - GET  /api/v1/auth/me      → login user + current workspace + role
 *  - POST /api/v1/auth/logout  → session ख़त्म
 */
class SessionController extends Controller
{
    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenant = $user->currentTenant;

        return response()->json([
            'user' => new UserResource($user),
            'tenant' => $tenant ? new TenantResource($tenant) : null,
            'role' => $tenant ? $user->roleIn($tenant)?->slug : null,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Logged out.']);
    }
}
