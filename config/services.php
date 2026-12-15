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

    // Ringkasan alert dan laporan eksekutif ke grup Telegram. Kosong = nonaktif.
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        // Satu atau beberapa chat ID (grup biasanya diawali "-100"), dipisah koma.
        'chat_ids' => env('TELEGRAM_CHAT_IDS'),
        // String acak untuk perintah bot (webhook). Kosong = bot tidak menjawab.
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    ],

    // Endpoint Prometheus /api/metrics (docs/monitoring.md). Kosong = nonaktif.
    'metrics' => [
        'token' => env('METRICS_TOKEN'),
    ],

];
