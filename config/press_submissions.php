<?php

return [
    'enabled' => (bool) env('PRESS_SUBMISSIONS_ENABLED', false),
    // Must refer to a bucket with r2.dev and custom-domain access disabled.
    'private_bucket_verified' => (bool) env('PRESS_SUBMISSIONS_PRIVATE_BUCKET_VERIFIED', false),
    'disk' => 'r2_private',
    'prefix' => 'prensa/envios',
    'notifications_enabled' => (bool) env('PRESS_SUBMISSIONS_NOTIFICATIONS_ENABLED', false),
];
