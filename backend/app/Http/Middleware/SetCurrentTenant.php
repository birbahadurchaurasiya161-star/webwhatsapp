<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware 'tenant' — हर tenant वाले API route पर लगता है (auth:sanctum के बाद)।
 *
 * 1. User disabled है → session ख़त्म, 403
 * 2. User का valid workspace निकालो (TenantResolver) — कोई नहीं → 403
 * 3. CurrentTenant set करो → अब हर tenant model query (TenantScope) सिर्फ़ इसी tenant का data देगी
 *
 * यह route model binding (SubstituteBindings) से पहले चलता है (bootstrap/app.php में priority),
 * ताकि /contacts/{contact} में दूसरे tenant का contact मिले ही नहीं (404)।
 */
class SetCurrentTenant
{
    public function __construct(
        private readonly TenantResolver $resolver,
        private readonly CurrentTenant $currentTenant,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($user->status !== UserStatus::Active) {
            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return response()->json(['message' => 'Your account has been disabled. Please contact support.'], 403);
        }

        $tenant = $this->resolver->resolve($user);

        if (! $tenant) {
            return response()->json(['message' => 'You do not have access to an active workspace.'], 403);
        }

        $this->currentTenant->set($tenant);

        return $next($request);
    }
}
