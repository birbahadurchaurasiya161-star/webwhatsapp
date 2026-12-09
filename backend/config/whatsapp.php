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
];
