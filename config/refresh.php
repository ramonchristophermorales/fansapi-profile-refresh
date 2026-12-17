<?php

return [
    'sources' => [
        'live' => env('LIVE_SOURCE_URL', 'http://browser:3000'),
        'sim' => env('SIMULATOR_URL', 'http://simulator:8000'),
    ],

    // Seconds. Must stay below the job timeout (see docs/evidence/timeouts.md).
    'http_timeout' => (int) env('REFRESH_HTTP_TIMEOUT', 35),
    'connect_timeout' => (int) env('REFRESH_CONNECT_TIMEOUT', 3),
    'max_response_bytes' => 1_000_000,

    // A job stops retrying at whichever limit it reaches first.
    'retry_window' => (int) env('REFRESH_RETRY_WINDOW', 600),
    'max_http_attempts' => (int) env('REFRESH_MAX_HTTP_ATTEMPTS', 6),

    // Exponential backoff with jitter.
    'backoff_base' => (float) env('REFRESH_BACKOFF_BASE', 5),
    'backoff_cap' => (float) env('REFRESH_BACKOFF_CAP', 120),

    // In-flight fetches per account. One less than the 4 refresh workers, so one stays free.
    'account_concurrency' => (int) env('REFRESH_ACCOUNT_CONCURRENCY', 3),

    // How long the scheduler leaves a profile alone after a job gives up.
    'failure_retry_after' => (int) env('REFRESH_FAILURE_RETRY_AFTER', 900),

    'popular_likes_threshold' => 100_000,
    'popular_interval_hours' => 24,
    'default_interval_hours' => 72,
];
