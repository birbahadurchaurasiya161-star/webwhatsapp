<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\RegisterBusiness;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\TenantResource;
use App\Http\Resources\UserResource;
use App\Support\SystemSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * POST /api/v1/auth/register
 *
 * 1. RegisterRequest validation (गलत data → 422 + हर field का error)
 * 2. RegisterBusiness: user + tenant + membership + workspace (एक transaction)
 * 3. Sanctum SPA login (session cookie) — user सीधे "check your email" page पर
 */
class RegisterController extends Controller
{
    public function __invoke(RegisterRequest $request, RegisterBusiness $registerBusiness, SystemSettings $settings): JsonResponse
    {
        // Super Admin → System Settings से नए signups बंद किए जा सकते हैं
        if (! $settings->get('registration_enabled')) {
            return response()->json(['message' => 'New registrations are currently closed. Please try again later.'], 403);
        }

        ['user' => $user, 'tenant' => $tenant] = $registerBusiness->handle(
            $request->safe()->only(['name', 'business_name', 'email', 'phone', 'password']),
            $request->ip(),
            $request->userAgent(),
        );

        Auth::guard('web')->login($user);

        // Session fixation attack से बचाव: login के बाद नई session id
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return response()->json([
            'message' => 'Registration successful. Please check your email to verify your account.',
            'user' => new UserResource($user),
            'tenant' => new TenantResource($tenant),
            'role' => 'owner',
        ], 201);
    }
}
