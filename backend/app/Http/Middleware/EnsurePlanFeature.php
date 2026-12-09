<?php

namespace App\Http\Middleware;

use App\Services\Billing\Entitlements;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware 'feature:campaigns' — workspace के plan में feature नहीं तो नया काम (POST/PUT/PATCH) 403।
 * GET / DELETE चलते हैं: downgrade के बाद भी पुराना data दिखे और हटाया / disconnect किया जा सके।
 * 'feature:reports_export,any' → हर method पर जाँच।
 * 'tenant' middleware के बाद ही लगाएँ।
 */
class EnsurePlanFeature
{
    public function __construct(private readonly Entitlements $entitlements, private readonly CurrentTenant $tenant) {}

    public function handle(Request $request, Closure $next, string $feature, string $mode = 'write'): Response
    {
        // GET / DELETE हमेशा: पुराना data देखना और हटाना / disconnect करना downgrade के बाद भी
        if ($mode === 'write' && ($request->isMethodSafe() || $request->isMethod('DELETE'))) {
            return $next($request);
        }
        $tenant = $this->tenant->get();
        if ($tenant && ! $this->entitlements->hasFeature($tenant, $feature)) {
            $label = config("billing.features.{$feature}.0", $feature);

            return response()->json([
                'message' => "{$label} is not included in your {$this->entitlements->plan($tenant)->name} plan. Upgrade on the Billing page to use it.",
                'code' => 'feature_not_in_plan',
                'feature' => $feature,
            ], 403);
        }

        return $next($request);
    }
}
