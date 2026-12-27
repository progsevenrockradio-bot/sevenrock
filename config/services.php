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

    'discogs' => [
        'token' => env('DISCOGS_API_TOKEN', env('DISCOGS_TOKEN')),
    ],

    'lastfm' => [
        'key' => env('LASTFM_KEY'),
        'api_key' => env('LASTFM_API_KEY'),
        'secret' => env('LASTFM_API_SECRET'),
    ],

    'genius' => [
        'token' => env('GENIUS_API_TOKEN'),
    ],

    'musixmatch' => [
        'key' => env('MUSIXMATCH_API_KEY'),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-1.5-flash'),
    ],

    'google' => [
        'analytics_id' => env('GOOGLE_ANALYTICS_ID'),
    ],

    'cloudflare' => [
        'zone_id' => env('CLOUDFLARE_ZONE_ID'),
        'analytics_token' => env('CLOUDFLARE_ANALYTICS_TOKEN'),
    ],

    'openrouter' => [
        'api_key' => env('OPENROUTER_API_KEY'),
        'model' => env('OPENROUTER_MODEL', 'openrouter/free'),
        'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
    ],

    'groq' => [
        'api_key' => env('GROQ_API_KEY'),
        'free_plan_confirmed' => (bool) env('GROQ_FREE_PLAN_CONFIRMED', false),
        'model' => env('GROQ_MODEL', 'openai/gpt-oss-20b'),
    ],

    'ai' => [
        'free_only' => (bool) env('AI_FREE_ONLY', true),
        'provider_chain' => array_values(array_filter(explode(',', env('AI_PROVIDER_CHAIN', 'openrouter,groq')))),
        'timeout' => (int) env('AI_TIMEOUT', 60),
        'max_attempts' => (int) env('AI_MAX_ATTEMPTS', 3),
    ],

    'press_feeds' => [
        'blabbermouth.net' => 'https://blabbermouth.net/feed',
        'mariskalrock.com' => 'https://mariskalrock.com/feed/',
    ],

    'archive_org' => [
        'access_key' => env('ARCHIVE_ORG_ACCESS_KEY'),
        'secret_key' => env('ARCHIVE_ORG_SECRET_KEY'),
        'region' => env('ARCHIVE_REGION', 'us-east-1'),
        'bucket' => env('ARCHIVE_BUCKET'),
        'endpoint' => env('ARCHIVE_ENDPOINT', 'https://s3.us.archive.org'),
        'collection' => env('ARCHIVE_COLLECTION', 'opensource_audio'),
        'mediatype' => env('ARCHIVE_MEDIATYPE', 'audio'),
    ],

    'notifications' => [
        'mailer' => env('NOTIFICATION_MAILER'),
    ],

    'podcast_ingest' => [
        'enabled' => env('PODCAST_INGEST_ENABLED', true),
        'inbox_dir' => env('PODCAST_INGEST_INBOX_DIR', 'podcast-inbox'),
        'processing_dir' => env('PODCAST_INGEST_PROCESSING_DIR', 'podcast-inbox/processing'),
        'error_dir' => env('PODCAST_INGEST_ERROR_DIR', 'podcast-inbox/error'),
        'json_dir' => env('PODCAST_INGEST_JSON_DIR', 'podcast-inbox/generated-json'),
        'default_sync_archive_org' => env('PODCAST_INGEST_DEFAULT_SYNC_ARCHIVE_ORG', true),
    ],

    'imap' => [
        'host' => env('IMAP_HOST', 'imap.gmail.com'),
        'port' => env('IMAP_PORT', 993),
        'encryption' => env('IMAP_ENCRYPTION', 'ssl'),
        'username' => env('IMAP_USERNAME'),
        'password' => env('IMAP_PASSWORD'),
        'validate_cert' => env('IMAP_VALIDATE_CERT', false),
        'archive_bucket' => env('EMAIL_ARCHIVE_BUCKET'),
    ],

    'dedupe' => [
        'window_hours' => (int) env('DEDUPE_WINDOW_HOURS', 48),
        'entity_min_shared' => (int) env('DEDUPE_ENTITY_MIN_SHARED', 2),
    ],

    'radioboss' => [
        'archive_to_respaldo' => (bool) env('RADIOBOSS_ARCHIVE_TO_RESPALDO', true),
        'backup_root' => env('RADIOBOSS_BACKUP_ROOT', 'respaldos_programas'),
        'staging_root' => env('RADIOBOSS_STAGING_ROOT', 'staging_programas'),
        'default_folder' => env('RADIOBOSS_DEFAULT_FOLDER', 'Programas'),
        'preserve_unrotatable_legacy_files' => (bool) env('RADIOBOSS_PRESERVE_UNROTATABLE_LEGACY_FILES', true),
    ],

    'external_programs' => [
        'enabled' => (bool) env('EXTERNAL_PROGRAMS_ENABLED', false),
        'mailbox' => env('EXTERNAL_PROGRAMS_MAILBOX', env('EXTERNAL_PROGRAMS_IMAP_USERNAME', env('IMAP_USERNAME'))),
        'imap_host' => env('EXTERNAL_PROGRAMS_IMAP_HOST', env('IMAP_HOST', 'imap.gmail.com')),
        'imap_port' => (int) env('EXTERNAL_PROGRAMS_IMAP_PORT', env('IMAP_PORT', 993)),
        'imap_encryption' => env('EXTERNAL_PROGRAMS_IMAP_ENCRYPTION', env('IMAP_ENCRYPTION', 'ssl')),
        'imap_username' => env('EXTERNAL_PROGRAMS_IMAP_USERNAME'),
        'imap_password' => env('EXTERNAL_PROGRAMS_IMAP_PASSWORD'),
        'since_date' => env('EXTERNAL_PROGRAMS_SINCE_DATE'),
        'telegram_bot_token' => env('EXTERNAL_PROGRAMS_TELEGRAM_BOT_TOKEN', env('TELEGRAM_BOT_TOKEN')),
        'telegram_webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'telegram_chat_id' => env('EXTERNAL_PROGRAMS_TELEGRAM_CHAT_ID', env('TELEGRAM_ADMIN_CHAT_ID', env('TELEGRAM_CHAT_ID'))),
        'reminder_min_age_hours' => (int) env('EXTERNAL_PROGRAMS_REMINDER_MIN_AGE_HOURS', 20),
        'reminder_interval_hours' => (int) env('EXTERNAL_PROGRAMS_REMINDER_INTERVAL_HOURS', 23),
        'expiry_alert_hours' => (int) env('EXTERNAL_PROGRAMS_EXPIRY_ALERT_HOURS', 24),
    ],

    'radio_outreach' => [
        'enabled' => (bool) env('RADIO_OUTREACH_MISSING_ENABLED', false),
        'daily_limit' => (int) env('RADIO_OUTREACH_MISSING_DAILY_LIMIT', 2),
    ],

    'press_materials' => [
        'enabled' => (bool) env('PRESS_MATERIALS_DOWNLOAD_ENABLED', false),
        // Debe apuntar exclusivamente a un bucket R2 con r2.dev y dominios personalizados desactivados.
        'private_bucket_verified' => (bool) env(
            'PRESS_MATERIALS_PRIVATE_BUCKET_VERIFIED',
            env('PRESS_SUBMISSIONS_PRIVATE_BUCKET_VERIFIED', false)
        ),
        'storage_disk' => 'r2_private',
        'storage_prefix' => trim((string) env('PRESS_MATERIALS_STORAGE_PREFIX', 'prensa/materiales'), '/'),
        'batch_limit' => (int) env('PRESS_MATERIALS_BATCH_LIMIT', 10),
        'max_file_size_bytes' => (int) env('PRESS_MATERIALS_MAX_FILE_SIZE_BYTES', 62914520), // 60 MB
        'max_attempts' => (int) env('PRESS_MATERIALS_MAX_ATTEMPTS', 4),
        'max_redirects' => (int) env('PRESS_MATERIALS_MAX_REDIRECTS', 5),
        'timeout_seconds' => (int) env('PRESS_MATERIALS_TIMEOUT_SECONDS', 30),
        'telegram_alerts_enabled' => (bool) env('PRESS_MATERIALS_TELEGRAM_ALERTS_ENABLED', false),
    ],

    'editorial_supervisor' => [
        'enabled' => (bool) env('EDITORIAL_SUPERVISOR_ENABLED', false),
        'max_per_round' => (int) env('EDITORIAL_SUPERVISOR_MAX_PER_ROUND', 20),
        'daily_limit' => (int) env('EDITORIAL_SUPERVISOR_DAILY_LIMIT', 100),
        'max_seconds' => (int) env('EDITORIAL_SUPERVISOR_MAX_SECONDS', 60),
        'initial_window_hours' => (int) env('EDITORIAL_SUPERVISOR_INITIAL_WINDOW_HOURS', 48),
        'max_retries' => (int) env('EDITORIAL_SUPERVISOR_MAX_RETRIES', 3),
    ],

];
