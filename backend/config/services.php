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

    /*
    | YouTube (Google OAuth + YouTube Data API v3 + YouTube Analytics API) — read-only
    | Google Cloud Console → APIs & Services → Credentials → OAuth client (Web)। Secrets सिर्फ़ .env में।
    */
    'youtube' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
        'token_url' => 'https://oauth2.googleapis.com/token',
        'revoke_url' => 'https://oauth2.googleapis.com/revoke',
        'data_url' => env('YOUTUBE_DATA_URL', 'https://www.googleapis.com/youtube/v3'),
        'analytics_url' => env('YOUTUBE_ANALYTICS_URL', 'https://youtubeanalytics.googleapis.com/v2'),
        'scopes' => [
            'https://www.googleapis.com/auth/youtube.readonly',
            'https://www.googleapis.com/auth/yt-analytics.readonly',
        ],
        // Google Cloud project का रोज़ का Data API quota (default 10,000) — पूरे platform में साझा
        'daily_quota' => (int) env('YOUTUBE_DAILY_QUOTA', 10000),
        // एक workspace अधिकतम कितने units/दिन (ताकि कोई एक पूरा quota न खा जाए)
        'tenant_daily_quota' => (int) env('YOUTUBE_TENANT_DAILY_QUOTA', 300),
        'cache_minutes' => (int) env('YOUTUBE_CACHE_MINUTES', 360),
        // Short links का base (production में छोटा domain map कर सकते हैं)
        'tracking_base_url' => env('TRACKING_LINK_BASE_URL') ?: rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/public/t',
    ],

    /*
    | WebsikhPay (UPI payment gateway) — subscription orders का online payment (docs/BILLING.md)
    | mode: test | live — हर mode का अपना URL + user_token (WebsikhPay dashboard → API Details)। सिर्फ़ .env में।
    | test mode production (APP_ENV=production) में बंद रहता है; live mode को https URL चाहिए।
    | Callback URL (WebsikhPay में set करें): {APP_URL}/api/v1/webhooks/websikhpay
    */
    'websikhpay' => [
        'mode' => env('WEBSIKHPAY_MODE', 'test') === 'live' ? 'live' : 'test',
        'test' => [
            'base_url' => rtrim((string) env('WEBSIKHPAY_TEST_BASE_URL', ''), '/'),
            'user_token' => env('WEBSIKHPAY_TEST_USER_TOKEN'),
        ],
        'live' => [
            'base_url' => rtrim((string) env('WEBSIKHPAY_LIVE_BASE_URL', ''), '/'),
            'user_token' => env('WEBSIKHPAY_LIVE_USER_TOKEN'),
        ],
        'timeout' => (int) env('WEBSIKHPAY_TIMEOUT', 20),
    ],

];
