<?php

// Deterministic fake upstream, used only for the incident workload.
//  busy-*  : HTTP 429 (no Retry-After) until the time in sim:limit_until.
//  *-flaky : HTTP 500 with an empty body on the first request.
//  others  : the new response format.
// Every request takes SIM_LATENCY_MS and is counted, so attempts are measured upstream.

$redis = new Redis;
$redis->connect(getenv('REDIS_HOST') ?: 'redis', 6379);

if (! preg_match('#^/profiles/([a-z0-9_.-]+)$#', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), $match)) {
    http_response_code(404);

    return;
}

$username = $match[1];
$hit = $redis->hIncrBy('sim:hits', $username, 1);
usleep((int) (getenv('SIM_LATENCY_MS') ?: 200) * 1000);
header('Content-Type: application/json');

if (str_starts_with($username, 'busy-') && microtime(true) < (float) $redis->get('sim:limit_until')) {
    http_response_code(429);
    echo '{"error":"rate_limited"}';
} elseif (str_ends_with($username, '-flaky') && $hit === 1) {
    http_response_code(500);
} else {
    echo '{"profile":{"likes":121000},"revision":11}';
}
