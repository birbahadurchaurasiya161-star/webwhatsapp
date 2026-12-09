<?php

/*
| Free Assets + Templates Library (Step 32)
| API keys सिर्फ़ server की .env में — frontend तक कभी नहीं जाते।
*/
return [
    // Uploads / downloaded stock files — private disk, controller से stream होते हैं
    'disk' => env('ASSETS_DISK', 'local'),

    'upload' => [
        'max_kb' => 10 * 1024,
        // SVG जानबूझकर नहीं (script चला सकता है)
        'mimes' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
    ],

    // Stock search results का cache — provider rate limits (Pexels 200/घंटा, Unsplash demo 50/घंटा) बचाने के लिए
    'search_cache_minutes' => 60,

    'providers' => [
        'pexels' => [
            'key' => env('PEXELS_API_KEY'),
            'base_url' => 'https://api.pexels.com/v1',
        ],
        'unsplash' => [
            'key' => env('UNSPLASH_ACCESS_KEY'),
            'base_url' => 'https://api.unsplash.com',
            // Unsplash attribution links पर utm_source=<app name>&utm_medium=referral ज़रूरी
            'app_name' => env('UNSPLASH_APP_NAME', 'webwhatsapp_crm'),
        ],
        'pixabay' => [
            'key' => env('PIXABAY_API_KEY'),
            'base_url' => 'https://pixabay.com/api/',
        ],
    ],
];
