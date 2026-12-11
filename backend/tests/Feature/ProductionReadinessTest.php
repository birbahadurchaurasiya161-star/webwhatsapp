<?php

/*
|--------------------------------------------------------------------------
| Production readiness — security headers, production check command
|--------------------------------------------------------------------------
*/

it('adds security headers to API responses', function () {
    $this->getJson('/api/v1/platform')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'")
        ->assertHeaderMissing('Strict-Transport-Security'); // http + non-production
});

it('fails the production check for unsafe settings without printing secrets', function () {
    config(['app.debug' => true, 'services.meta.app_secret' => 'super-secret-meta-value']);

    $this->artisan('app:production-check')
        ->expectsOutputToContain('APP_DEBUG is off')
        ->doesntExpectOutputToContain('super-secret-meta-value')
        ->assertFailed();
});

it('passes the blocking production checks when configured safely', function () {
    app()->detectEnvironment(fn () => 'production');
    config([
        'app.debug' => false, 'app.url' => 'https://api.example.com', 'saas.frontend_url' => 'https://app.example.com',
        'session.secure' => true, 'mail.default' => 'smtp', 'queue.default' => 'redis',
    ]);

    $this->artisan('app:production-check')->assertSuccessful();
    app()->detectEnvironment(fn () => 'testing');
});

it('does not put the API-only content policy on HTML pages', function () {
    $this->get('/')->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeaderMissing('Content-Security-Policy');
});
