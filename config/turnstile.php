<?php

declare(strict_types=1);

return [
    'enabled' => filter_var(env('TURNSTILE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'site_key' => (string) env('TURNSTILE_SITE_KEY', ''),
    'secret_key' => (string) env('TURNSTILE_SECRET_KEY', ''),
    'allowed_hostnames' => array_values(array_filter(array_map(
        static fn (string $host): string => strtolower(trim($host)),
        explode(',', (string) env('TURNSTILE_ALLOWED_HOSTNAMES', ''))
    ))),
    'verify_url' => (string) env('TURNSTILE_VERIFY_URL', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'),
    'timeout' => (int) env('TURNSTILE_TIMEOUT', 5),
    'connect_timeout' => (int) env('TURNSTILE_CONNECT_TIMEOUT', 3),
];

