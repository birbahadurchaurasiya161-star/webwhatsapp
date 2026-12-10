<?php

/*
|--------------------------------------------------------------------------
| SaaS settings — WebWhatsApp की अपनी settings
|--------------------------------------------------------------------------
| Code में हमेशा config('saas.x') पढ़ें, env() नहीं (config cache में env() काम नहीं करता)।
*/

return [

    // React app का पता — email के links इसी पर बनते हैं
    // FRONTEND_URL में comma से कई origins (CORS के लिए) हो सकते हैं — email links पहले वाले पर बनते हैं
    'frontend_url' => rtrim(trim(explode(',', (string) env('FRONTEND_URL', 'http://localhost:5173'))[0]), '/'),

    // नए registration को किस plan का trial मिले (subscription_plans.slug)
    'default_plan' => env('SAAS_DEFAULT_PLAN', 'pro'),

    // Plan में trial_days न हो तो यह
    'trial_days' => 14,

    // Email verification link कितने मिनट तक valid
    'verification_link_expires' => 60,

    // हर नए workspace में बनने वाली default team
    'default_team' => 'General',

    // Load balancer / Cloudflare / nginx proxy के पीछे: असली visitor IP (rate limits, admin IP allowlist, audit log)
    // '*' = हर proxy पर भरोसा (सिर्फ़ तब जब server सीधे internet पर न हो), या comma से proxy IPs / CIDR; खाली = कोई नहीं
    'trusted_proxies' => env('TRUSTED_PROXIES', ''),

    // Super Admin panel की सुरक्षा (docs/SUPER-ADMIN.md)
    // कितने मिनट कुछ न करने पर admin session ख़त्म (0 = बंद)
    'admin_idle_minutes' => (int) env('ADMIN_IDLE_TIMEOUT_MINUTES', 30),
    // सिर्फ़ इन IPs / CIDR से admin panel (comma से; खाली = कहीं से भी)
    // Super admin के लिए 2FA (authenticator app) ज़रूरी — production में default on
    // खाली छोड़ा = production में on (खाली line से गलती से बंद न हो)
    'admin_require_2fa' => in_array(env('ADMIN_REQUIRE_2FA'), [null, ''], true)
        ? env('APP_ENV') === 'production'
        : filter_var(env('ADMIN_REQUIRE_2FA'), FILTER_VALIDATE_BOOL),
    'admin_allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('ADMIN_ALLOWED_IPS', ''))))),

];
