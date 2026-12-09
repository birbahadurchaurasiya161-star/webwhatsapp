<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | Meta (Facebook) Developer App — पूरे platform का एक app; हर tenant इसी से अपना account जोड़ता है।
    | Secrets सिर्फ़ .env में (git में कभी नहीं)। Graph version app dashboard वाले version से मिलाएँ।
    */
    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'graph_version' => env('META_GRAPH_VERSION', 'v23.0'),
        'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),
        'graph_url' => env('META_GRAPH_URL', 'https://graph.facebook.com'),
        'dialog_url' => env('META_DIALOG_URL', 'https://www.facebook.com'),
        // Lead Ads के लिए ज़रूरी permissions (App Review में यही माँगी जाती हैं)
        'lead_ads_scopes' => [
            'pages_show_list',
            'pages_read_engagement',
            'pages_manage_metadata',
            'pages_manage_ads',
            'leads_retrieval',
            'business_management',
        ],
    ],

    /*
    | Instagram API with Instagram Login (Business Login for Instagram)
    | App Dashboard → Instagram → "API setup with Instagram login" वाला Instagram App ID / Secret
    | (Meta App ID से अलग)। Secrets सिर्फ़ .env में।
    */
    'instagram' => [
        'app_id' => env('INSTAGRAM_APP_ID'),
        'app_secret' => env('INSTAGRAM_APP_SECRET'),
        'graph_version' => env('INSTAGRAM_GRAPH_VERSION', env('META_GRAPH_VERSION', 'v23.0')),
        'graph_url' => env('INSTAGRAM_GRAPH_URL', 'https://graph.instagram.com'),
        'oauth_url' => env('INSTAGRAM_OAUTH_URL', 'https://www.instagram.com/oauth/authorize'),
        'token_url' => env('INSTAGRAM_TOKEN_URL', 'https://api.instagram.com/oauth/access_token'),
        // सिर्फ़ messaging के लिए ज़रूरी (comments / publishing / insights नहीं माँगते)
        'scopes' => [
            'instagram_business_basic',
            'instagram_business_manage_messages',
        ],
        'webhook_fields' => ['messages', 'messaging_postbacks', 'messaging_seen', 'message_reactions', 'messaging_referral'],
    ],

];
