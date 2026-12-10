<?php

use App\Http\Middleware\EnforceTenantContext;
use App\Http\Middleware\EnsurePlanFeature;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetCurrentTenant;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Reverb channel auth: /api/v1/broadcasting/auth — SPA session (Sanctum) + CSRF
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['prefix' => 'api/v1', 'middleware' => ['api', 'auth:sanctum', 'throttle:120,1']])
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum SPA login: React app (SANCTUM_STATEFUL_DOMAINS) से आने वाली API requests
        // को session cookie + CSRF सुरक्षा मिलती है। Mobile/3rd-party clients token से चलेंगे।
        $middleware->statefulApi();

        // हर response पर security headers (nosniff, frame deny, CSP, production में HSTS)
        $middleware->append(SecurityHeaders::class);

        // हर API request: tenant context strict (tenant सेट न हो तो tenant data खाली) + अंत में साफ़
        $middleware->api(prepend: [EnforceTenantContext::class]);

        // 'tenant' → membership जाँचकर current workspace set करना (tenant isolation)
        $middleware->alias([
            'tenant' => SetCurrentTenant::class,
            // 'super.admin' → सिर्फ़ platform administrators (Super Admin Panel)
            'super.admin' => EnsureSuperAdmin::class,
            // 'feature:campaigns' → plan में feature न हो तो बदलाव 403 (docs/BILLING.md)
            'feature' => EnsurePlanFeature::class,
        ]);

        // Route model binding से पहले tenant set हो, ताकि दूसरे tenant का record मिले ही नहीं (404)
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: SetCurrentTenant::class);
        // Admin routes: पहले super admin जाँच (403), उसके बाद ही records ढूँढे जाएँ
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureSuperAdmin::class);

        // API पर बिना login request आए तो login page पर redirect नहीं,
        // सीधे JSON में 401 Unauthenticated लौटे।
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api/*') ? null : '/login'
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
