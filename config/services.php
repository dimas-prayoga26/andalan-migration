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
    ],

    'google' => [
        'api_key' => env('GOOGLE_API_KEY'),
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    ],

    'ipdata' => [
        'api_key' => env('IPDATA_API_KEY', 'b549a55faa524dfb28a1d6ff730fa245baa3262b0a3d836b8031464e'),
    ],

    /*
    | Self-hosted Postiz public API used by the CMS social media menus. The URL is the full public API base,
    | for example https://postiz.example.com/api/public/v1, and the key comes from Postiz Settings.
    */
    'postiz' => [
        'url' => env('POSTIZ_API_URL'),
        'key' => env('POSTIZ_API_KEY'),
        'timeout' => (int) env('POSTIZ_TIMEOUT', 15),
    ],

    /*
    | Claude API used to write captions and design images in the CMS. The key comes from the Claude Console, not from a claude.ai plan,
    | and the timeout is in seconds. Without a key, AI is turned off.
    */
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
        'timeout' => (int) env('ANTHROPIC_TIMEOUT', 180),
    ],

];
