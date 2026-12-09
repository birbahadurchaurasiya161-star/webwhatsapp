<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    // /api/public/* (website forms, tracking links) का CORS PublicCors middleware देता है
    'paths' => ['api/v1/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // सिर्फ़ हमारा React frontend ही browser से API call कर सके (.env → FRONTEND_URL)।
    // ज़्यादा origins चाहिए तो comma से अलग करें: FRONTEND_URL=http://localhost:5173,https://app.example.com
    'allowed_origins' => array_map('trim', explode(',', env('FRONTEND_URL', 'http://localhost:5173'))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Disposition'],

    'max_age' => 0,

    // Sanctum SPA login (cookies) के लिए ज़रूरी — इसी वजह से ऊपर '*' नहीं, exact origin है
    'supports_credentials' => true,

];
