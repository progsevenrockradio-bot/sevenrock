<?php

return [
    'enabled' => (bool) env('PRESS_SUBMISSIONS_ENABLED', false),
    // Must refer to a bucket with r2.dev and custom-domain access disabled.
    'private_bucket_verified' => (bool) env('PRESS_SUBMISSIONS_PRIVATE_BUCKET_VERIFIED', false),
    'disk' => 'r2_private',
    'prefix' => 'prensa/envios',
    'notifications_enabled' => (bool) env('PRESS_SUBMISSIONS_NOTIFICATIONS_ENABLED', false),
    // Obligatorio en circuito real: fecha ISO 8601 completa con zona horaria (ej. 2026-12-11T14:00:00+01:00).
    'notifications_since' => env('PRESS_SUBMISSIONS_NOTIFICATIONS_SINCE'),
    'notifications_test_mode' => (bool) env('PRESS_SUBMISSIONS_NOTIFICATIONS_TEST_MODE', false),
    // Para activar el circuito real, elimina PRESS_SUBMISSIONS_NOTIFICATIONS_TEST_RECIPIENT de .env o déjalo como null sin comillas.
    'notifications_test_recipient' => env('PRESS_SUBMISSIONS_NOTIFICATIONS_TEST_RECIPIENT'),
    'mailer' => env('PRESS_SUBMISSIONS_MAILER'),
    'from_address' => env('PRESS_SUBMISSIONS_FROM_ADDRESS', 'press.sevenrockradio@gmail.com'),
    'smtp' => [
        'host' => env('PRESS_SUBMISSIONS_SMTP_HOST', 'smtp.gmail.com'),
        'port' => (int) env('PRESS_SUBMISSIONS_SMTP_PORT', 465),
        'username' => env('PRESS_SUBMISSIONS_SMTP_USERNAME'),
        'password' => env('PRESS_SUBMISSIONS_SMTP_PASSWORD'),
    ],
];
