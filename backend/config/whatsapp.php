<?php

use App\Services\WhatsApp\Meta\MetaCloudProvider;

/*
| WhatsApp Business Platform — provider layer (docs/WHATSAPP_ARCHITECTURE.md)
| Meta app id / secret / graph version / webhook verify token: config/services.php → meta
*/
return [

    // whatsapp_accounts.provider → implementation (नया BSP = यहाँ एक line + उसकी class)
    'providers' => [
        'meta_cloud' => MetaCloudProvider::class,
    ],

    'default_provider' => 'meta_cloud',

    'meta' => [
        // Facebook Login for Business → Embedded Signup configuration id
        'embedded_signup_config_id' => env('WHATSAPP_EMBEDDED_SIGNUP_CONFIG_ID'),

        // Embedded Signup token में ये permissions ज़रूरी
        'required_scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging'],

        // WABA पर subscribe होने वाले webhook fields (App Dashboard में भी यही चुनें)
        'webhook_fields' => [
            'messages', 'message_template_status_update', 'message_template_quality_update',
            'template_category_update', 'phone_number_quality_update', 'phone_number_name_update',
            'account_update', 'account_review_update', 'business_capability_update', 'security',
        ],

        'template_fields' => 'id,name,language,status,category,quality_score,components,rejected_reason',
        'number_fields' => 'id,display_phone_number,verified_name,name_status,code_verification_status,quality_rating,messaging_limit_tier,throughput,platform_type,status',
        'account_fields' => 'id,name,currency,timezone_id,message_template_namespace,account_review_status,business_verification_status,owner_business_info',

        'timeout' => 20,
        'media_timeout' => 60,
    ],
    /*
    | Media (Cloud API "Supported media types") — type => [mime types, max bytes]
    | Meta की सीमाएँ: image 5 MB, video / audio 16 MB, document 100 MB, sticker 100 KB (static) / 500 KB (animated)।
    | Document पर platform cap (upload / storage) — Meta की 100 MB से ज़्यादा कभी नहीं।
    */
    'media' => [
        'image' => ['mimes' => ['image/jpeg', 'image/png'], 'max_bytes' => 5 * 1024 * 1024],
        'video' => ['mimes' => ['video/mp4', 'video/3gpp'], 'max_bytes' => 16 * 1024 * 1024],
        'audio' => ['mimes' => ['audio/aac', 'audio/amr', 'audio/mpeg', 'audio/mp4', 'audio/ogg'], 'max_bytes' => 16 * 1024 * 1024],
        'document' => [
            'mimes' => [
                'application/pdf', 'text/plain', 'application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            ],
            'max_bytes' => min(100, (int) env('WHATSAPP_MAX_DOCUMENT_MB', 25)) * 1024 * 1024,
        ],
        'sticker' => ['mimes' => ['image/webp'], 'max_bytes' => 500 * 1024],
        // आने वाली files (Meta से download) — इससे बड़ी save नहीं
        'max_inbound_bytes' => 100 * 1024 * 1024,
        'disk' => env('WHATSAPP_MEDIA_DISK', 'local'),   // private disk — files सिर्फ़ login के बाद API से
    ],

    // Free-form messages सिर्फ़ customer के आख़िरी message से 24 घंटे तक (customer service window)
    'service_window_hours' => 24,
];
