<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('TRANSACTIONAL_MAIL_ENABLED', false),
    'strict' => (bool) env('TRANSACTIONAL_MAIL_STRICT', true),
    'application_id' => env('TRANSACTIONAL_MAIL_APP_ID', 'application'),
    'default_purpose' => env('TRANSACTIONAL_MAIL_DEFAULT_PURPOSE', 'transactional'),
    'message_id_domain' => env('TRANSACTIONAL_MAIL_MESSAGE_ID_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost'),
    'recipient_hash_key' => env('TRANSACTIONAL_MAIL_RECIPIENT_HASH_KEY'),

    'redis' => [
        'driver' => env('TRANSACTIONAL_MAIL_QUOTA_DRIVER', 'redis'),
        'connection' => env('TRANSACTIONAL_MAIL_REDIS_CONNECTION', 'transactional_mail'),
        'namespace' => env('TRANSACTIONAL_MAIL_REDIS_PREFIX', 'transactional-mail'),
        'stream_max_length' => (int) env('TRANSACTIONAL_MAIL_STREAM_MAX_LENGTH', 10000),
    ],

    'ledger' => [
        'driver' => env('TRANSACTIONAL_MAIL_LEDGER', 'null'),
        'connection' => env('TRANSACTIONAL_MAIL_LEDGER_CONNECTION'),
        'attempts_table' => 'transactional_mail_attempts',
        'receipts_table' => 'transactional_mail_receipts',
    ],

    'credentials' => [
        'brevo' => [
            'api_key' => env('TRANSACTIONAL_MAIL_BREVO_API_KEY'),
        ],
        'resend' => [
            'api_key' => env('TRANSACTIONAL_MAIL_RESEND_API_KEY'),
        ],
        'mailjet' => [
            'api_key' => env('TRANSACTIONAL_MAIL_MAILJET_API_KEY'),
            'secret_key' => env('TRANSACTIONAL_MAIL_MAILJET_SECRET_KEY'),
        ],
        'ses' => [
            'access_key_id' => env('TRANSACTIONAL_MAIL_SES_ACCESS_KEY_ID'),
            'secret_access_key' => env('TRANSACTIONAL_MAIL_SES_SECRET_ACCESS_KEY'),
            'region' => env('TRANSACTIONAL_MAIL_SES_REGION'),
            'session_token' => env('TRANSACTIONAL_MAIL_SES_SESSION_TOKEN'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Provider free-tier metadata
    |--------------------------------------------------------------------------
    |
    | These limits reflect the documented plans when the package was created.
    | They are configuration, not promises. Confirm them with each provider.
    |
    */
    'profiles' => [
        'brevo' => [
            'driver' => 'brevo',
            'credentials' => 'brevo',
            'enabled' => (bool) env('TRANSACTIONAL_MAIL_BREVO_ENABLED', false),
            'routing_weight' => 1.0,
            'quota' => [
                'daily' => 300,
                'monthly' => null,
                'safety_margin_ratio' => 0.05,
                'safety_margin_minimum' => 5,
                'priority_reserve' => 30,
                'allow_borrowing' => true,
                'reset_timezone' => env('TRANSACTIONAL_MAIL_BREVO_TIMEZONE', 'UTC'),
            ],
            'capabilities' => [
                'native_idempotency' => true,
                'max_recipients' => 50,
                'max_attachment_bytes' => 10000000,
                'max_message_bytes' => 20000000,
            ],
            'circuit' => [
                'failure_threshold' => 3,
                'cooldown_seconds' => 300,
            ],
        ],
        'resend' => [
            'driver' => 'resend',
            'credentials' => 'resend',
            'enabled' => (bool) env('TRANSACTIONAL_MAIL_RESEND_ENABLED', false),
            'routing_weight' => 1.0,
            'quota' => [
                'daily' => 100,
                'monthly' => 3000,
                'safety_margin_ratio' => 0.05,
                'safety_margin_minimum' => 3,
                'priority_reserve' => 10,
                'allow_borrowing' => true,
                'reset_timezone' => 'UTC',
            ],
            'capabilities' => [
                'native_idempotency' => true,
                'max_recipients' => 50,
                'max_attachment_bytes' => 10000000,
                'max_message_bytes' => 20000000,
            ],
            'circuit' => [
                'failure_threshold' => 3,
                'cooldown_seconds' => 300,
            ],
        ],
        'mailjet' => [
            'driver' => 'mailjet',
            'credentials' => 'mailjet',
            'enabled' => (bool) env('TRANSACTIONAL_MAIL_MAILJET_ENABLED', false),
            'routing_weight' => 1.0,
            'quota' => [
                'daily' => 200,
                'monthly' => 6000,
                'safety_margin_ratio' => 0.05,
                'safety_margin_minimum' => 5,
                'priority_reserve' => 20,
                'allow_borrowing' => true,
                'reset_timezone' => 'UTC',
            ],
            'capabilities' => [
                'native_idempotency' => false,
                'max_recipients' => 50,
                'max_attachment_bytes' => 10000000,
                'max_message_bytes' => 20000000,
            ],
            'circuit' => [
                'failure_threshold' => 3,
                'cooldown_seconds' => 300,
            ],
        ],
        'ses' => [
            'driver' => 'ses',
            'credentials' => 'ses',
            'enabled' => (bool) env('TRANSACTIONAL_MAIL_SES_ENABLED', false),
            'routing_weight' => 1.0,
            'quota' => [
                // Production-access accounts have account-specific limits; set them
                // from the SES console (Account dashboard). Sandbox accounts send
                // 200 messages per 24 hours at 1 message per second.
                'daily' => 200,
                'monthly' => null,
                'safety_margin_ratio' => 0.05,
                'safety_margin_minimum' => 5,
                'priority_reserve' => 20,
                'allow_borrowing' => true,
                'reset_timezone' => 'UTC',
            ],
            'capabilities' => [
                'native_idempotency' => false,
                'max_recipients' => 50,
                'max_attachment_bytes' => 10000000,
                'max_message_bytes' => 10000000,
            ],
            'circuit' => [
                'failure_threshold' => 3,
                'cooldown_seconds' => 300,
            ],
        ],
    ],

    'canary' => [
        'from_address' => env('TRANSACTIONAL_MAIL_CANARY_FROM_ADDRESS', env('MAIL_FROM_ADDRESS')),
        'from_name' => env('TRANSACTIONAL_MAIL_CANARY_FROM_NAME', env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel'))),
        'allowlist' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TRANSACTIONAL_MAIL_CANARY_ALLOWLIST', '')),
        ))),
    ],
];
