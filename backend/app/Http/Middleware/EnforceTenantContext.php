<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * हर API request पर (api middleware group): tenant context "strict" करो।
 *
 * मतलब: जब तक 'tenant' middleware user की membership जाँचकर tenant सेट न करे,
 * tenant models (Contact, Lead…) की हर query खाली लौटेगी।
 * कोई developer किसी नए route पर 'tenant' middleware लगाना भूल जाए → data leak नहीं, खाली list।
 *
 * Request ख़त्म होने पर context साफ़ (terminate)।
 */
class EnforceTenantContext
{
    public function __construct(private readonly CurrentTenant $currentTenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->currentTenant->forget();
        $this->currentTenant->enableStrictMode();

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->currentTenant->forget();
    }
}
