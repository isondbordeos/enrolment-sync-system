<?php

declare(strict_types=1);

return [

    'timezone' => env('SYNC_TIMEZONE', 'Pacific/Auckland'),

    'lock_wait_seconds' => (int) env('SYNC_LOCK_WAIT_SECONDS', 30),

    'preview_token_ttl_minutes' => (int) env('SYNC_PREVIEW_TOKEN_TTL_MINUTES', 60),

    'frontend_url' => env('FRONTEND_URL'),

];
