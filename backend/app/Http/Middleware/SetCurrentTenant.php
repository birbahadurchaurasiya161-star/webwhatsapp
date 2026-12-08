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
 * Tenant Middleware — route middleware 'tenant' (auth:sanctum के बाद)।
 *
 * 1. User disabled है → session ख़त्म, 403
 * 2. Workspace चुनो:
 *      - "X-Tenant" header (tenant ULID) आया → user उसका active member है? नहीं → 403
 *      - header नहीं → user का current workspace (TenantResolver फिर से जाँचता है)
 * 3. Request में आया कोई भी `tenant_id` हटा दो — frontend का tenant_id कभी इस्तेमाल नहीं होता
 * 4. CurrentTenant set → अब हर tenant query (TenantScope) सिर्फ़ इसी tenant की
 *
 * यह route model binding (SubstituteBindings) से पहले चलता है (bootstrap/app.php में priority),
 * ताकि /contacts/{contact} में दूसरे tenant का contact मिले ही नहीं (404)।
 */
class SetCurrentTenant
{
    public const HEADER = 'X-Tenant';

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

        $requested = $request->header(self::HEADER);

        if ($requested !== null && $requested !== '') {
            // Frontend ने tenant बताया — भरोसा नहीं, membership जाँचो
            $tenant = $this->resolver->accessibleTenants($user)->where('ulid', $requested)->first();

            if (! $tenant) {
                return response()->json(['message' => 'You do not have access to this workspace.'], 403);
            }
        } else {
            $tenant = $this->resolver->resolve($user);

            if (! $tenant) {
                return response()->json(['message' => 'You do not have access to an active workspace.'], 403);
            }
        }

        // Body / query string में आया tenant_id हमेशा हटाओ
        $request->query->remove('tenant_id');
        $request->request->remove('tenant_id');
        if ($request->isJson()) {
            $request->json()->remove('tenant_id');
        }

        $this->currentTenant->set($tenant);

        return $next($request);
    }
}
