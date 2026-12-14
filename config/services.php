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

    'social_publicator' => [
        'enabled' => (bool) env('SOCIAL_PUBLICATOR_WEBHOOK_ENABLED', false),
        'webhook_url' => env('SOCIAL_PUBLICATOR_WEBHOOK_URL'),
        'webhook_key_id' => env('SOCIAL_PUBLICATOR_WEBHOOK_KEY_ID', 'key-2026-01'),
        'webhook_secret' => env('SOCIAL_PUBLICATOR_WEBHOOK_SECRET'),
        'timeout' => env('SOCIAL_PUBLICATOR_WEBHOOK_TIMEOUT', 15),
    ],

    'eltoque' => [
        'token' => env('ELTOQUE_API_TOKEN'),
        'base_url' => env('ELTOQUE_API_BASE_URL', 'https://tasas.eltoque.com'),
    ],

    'gmail_zelle' => [
        'access_token' => env('GMAIL_ZELLE_ACCESS_TOKEN'),
        'refresh_token' => env('GMAIL_ZELLE_REFRESH_TOKEN'),
        'client_id' => env('GMAIL_ZELLE_CLIENT_ID'),
        'client_secret' => env('GMAIL_ZELLE_CLIENT_SECRET'),
        'token_url' => env('GMAIL_ZELLE_TOKEN_URL', 'https://oauth2.googleapis.com/token'),
        'query' => env('GMAIL_ZELLE_QUERY', 'from:(zelle OR notifications@zelle.com) newer_than:14d'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
