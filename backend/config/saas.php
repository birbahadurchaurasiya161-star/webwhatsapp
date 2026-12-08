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
    'default_plan' => env('SAAS_DEFAULT_PLAN', 'growth'),

    // Plan में trial_days न हो तो यह
    'trial_days' => 14,

    // Email verification link कितने मिनट तक valid
    'verification_link_expires' => 60,

    // हर नए workspace में बनने वाली default team
    'default_team' => 'General',

];
