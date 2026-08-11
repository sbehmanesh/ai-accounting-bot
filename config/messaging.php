<?php

/**
 * Messaging configuration (Decisions 6, 12, 14).
 *
 * Per-platform transport settings for Telegram and Bale, webhook security
 * (Telegram shared-secret header; Bale unguessable path + structural validation
 * + optional IP allowlist), and media validation limits. All secrets come from
 * the environment; nothing is hard-coded.
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Public base URL for webhook registration
    |--------------------------------------------------------------------------
    |
    | The fully-qualified webhook URL is built as: base_url + '/' + webhook_path.
    | For Bale the path should contain a long unguessable random segment since
    | Bale offers no shared-secret webhook verification (Decision 6).
    */

    'webhook_base_url' => rtrim((string) env('MESSAGING_WEBHOOK_BASE_URL', config('app.url')), '/'),

    /*
    |--------------------------------------------------------------------------
    | Platforms
    */

    'platforms' => [

        'telegram' => [
            'bot_token'        => env('TELEGRAM_BOT_TOKEN'),
            'api_base'         => env('TELEGRAM_API_BASE', 'https://api.telegram.org'),
            // The Telegram route is fixed; security is the secret_token header.
            'webhook_path'     => env('TELEGRAM_WEBHOOK_PATH', 'webhooks/telegram'),
            'webhook_secret'   => env('TELEGRAM_WEBHOOK_SECRET'),
            // Header Telegram echoes back when a secret_token was registered.
            'secret_header'    => 'X-Telegram-Bot-Api-Secret-Token',
            'allowed_updates'  => ['message', 'callback_query'],
        ],

        'bale' => [
            'bot_token'        => env('BALE_BOT_TOKEN'),
            'api_base'         => env('BALE_API_BASE', 'https://tapi.bale.ai'),
            // Bale has no webhook secret, so the path must be unguessable.
            'webhook_path'     => env('BALE_WEBHOOK_PATH', 'webhooks/bale'),
            // Optional Bale egress IP allowlist (comma-separated).
            'ip_allowlist'     => array_filter(array_map('trim', explode(',', (string) env('BALE_WEBHOOK_IP_ALLOWLIST', '')))),
            'allowed_updates'  => ['message', 'callback_query'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pending interaction TTL (Decision 9)
    |
    | A pending clarification/confirmation older than this (minutes) is ignored.
    */

    'pending_interaction_ttl_minutes' => (int) env('MESSAGING_PENDING_TTL_MINUTES', 30),

    /*
    |--------------------------------------------------------------------------
    | Link-code flow (Decision 13 / unified-identity linking)
    */

    'link' => [
        'code_ttl_minutes' => (int) env('MESSAGING_LINK_CODE_TTL_MINUTES', 10),
        'code_length'      => (int) env('MESSAGING_LINK_CODE_LENGTH', 6),
    ],

    /*
    |--------------------------------------------------------------------------
    | Media handling (Decision 12 / spec: media-handling)
    |
    | Downloads go to a dedicated `media-tmp` disk; validation limits below are
    | enforced before the model ever sees the bytes.
    */

    'media' => [
        'disk'             => env('MESSAGING_MEDIA_DISK', 'media-tmp'),
        // Temp files older than this are purged by the scheduled cleanup command.
        'retention_minutes' => (int) env('MESSAGING_MEDIA_RETENTION_MINUTES', 60),

        'limits' => [
            'image' => [
                'max_size'         => (int) env('MESSAGING_IMAGE_MAX_SIZE', 10 * 1024 * 1024), // 10 MB
                'allowed_mime'     => ['image/jpeg', 'image/png', 'image/webp'],
                'max_width'        => (int) env('MESSAGING_IMAGE_MAX_WIDTH', 4096),
                'max_height'       => (int) env('MESSAGING_IMAGE_MAX_HEIGHT', 4096),
            ],
            'audio' => [
                'max_size'         => (int) env('MESSAGING_AUDIO_MAX_SIZE', 20 * 1024 * 1024), // 20 MB
                'allowed_mime'     => ['audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'audio/wav'],
                'max_duration_sec' => (int) env('MESSAGING_AUDIO_MAX_DURATION', 300), // 5 min
            ],
        ],
    ],
];
