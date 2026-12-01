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

    'resend' => [
        'key' => env('RESEND_KEY'),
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

    'wildberries' => [
        // Используются, только если у аккаунта нет своего API-сервиса/активного токена
        'host' => env('WB_API_HOST', 'http://109.73.206.144:6969'),
        'key' => env('WB_API_KEY'),
        'timeout' => (int) env('WB_API_TIMEOUT', 30),
        'max_attempts' => (int) env('WB_API_MAX_ATTEMPTS', 6),
        'page_limit' => (int) env('WB_API_PAGE_LIMIT', 500),
    ],

];
