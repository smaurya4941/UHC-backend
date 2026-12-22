<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    /*
    | Razorpay (online payment for appointment bookings, 22 Dec 2026). Keys come from the Razorpay
    | dashboard: Settings → API keys (key id + secret) and Settings → Webhooks (webhook secret).
    | Use rzp_test_ keys locally and rzp_live_ keys only on the production server. Never commit them.
    */
    'razorpay' => [
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
        'base_url' => rtrim(env('RAZORPAY_BASE_URL', 'https://api.razorpay.com/v1'), '/'),
        'timeout' => (int) env('RAZORPAY_TIMEOUT', 15),
        // Name and colour shown in the Razorpay checkout window.
        'merchant_name' => env('RAZORPAY_MERCHANT_NAME', 'Unified Health Clinics'),
        'theme_color' => env('RAZORPAY_THEME_COLOR', '#075da5'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
