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
        'admin_webhook_url' => env('ADMIN_SLACK_WEBHOOK_URL'),
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'connect_webhook_secret' => env('STRIPE_CONNECT_WEBHOOK_SECRET'),
        // Keep decimal percentages as strings; monetary calculations convert
        // them to integer basis points and never use binary floating point.
        'platform_commission_percent' => env('STRIPE_COMMISSION_PERCENT', '15.00'),
    ],

    'payment' => [
        'gateway' => env('PAYMENT_GATEWAY', 'stripe'),
        'financial_recovery_scheduler_enabled' => filter_var(env('FINANCIAL_RECOVERY_SCHEDULER_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'translation_model' => env('GEMINI_TRANSLATION_MODEL', 'gemini-3.5-flash-lite'),
    ],

    // Spec 014: public base URL encoded in the voucher QR (FR-002, SC-009).
    // The QR resolves to {public_base_url}/v/{booking_reference}. Default is
    // the production origin; override locally (e.g. http://localhost:3000) so
    // scanned vouchers resolve to the local frontend during E2E.
    'voucher' => [
        'public_base_url' => rtrim(env('SERVICES_VOUCHER_PUBLIC_BASE_URL', 'https://bookly.travel'), '/'),
    ],

];
