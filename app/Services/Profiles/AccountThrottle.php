<?php

namespace App\Services\Profiles;

use Closure;
use Illuminate\Support\Facades\Redis;

/** Per-account limits in Redis, so one account's failures stay its own. */
class AccountThrottle
{
    /** Seconds until this account may call the upstream again. */
    public function cooldownRemaining(int $accountId): float
    {
        return max(0, (float) Redis::get("account:{$accountId}:cooldown_until") - microtime(true));
    }

    /** Start or extend a cooldown after a 429. Returns its length in seconds. */
    public function rateLimited(int $accountId, ?int $retryAfter): float
    {
        $remaining = $this->cooldownRemaining($accountId);

        // Requests already in flight also return 429; they must not escalate the backoff again.
        if ($remaining > 0 && ($retryAfter === null || $retryAfter <= $remaining)) {
            return $remaining;
        }

        $strikes = (int) Redis::incr("account:{$accountId}:strikes");
        Redis::expire("account:{$accountId}:strikes", 3600);

        $seconds = $retryAfter ?? $this->backoff($strikes);
        Redis::setex("account:{$accountId}:cooldown_until", (int) ceil($seconds) + 1, microtime(true) + $seconds);

        return $seconds;
    }

    public function recovered(int $accountId): void
    {
        Redis::del("account:{$accountId}:strikes");
    }

    /** Exponential with jitter: a random value in the upper half of the step. */
    public function backoff(int $step): int
    {
        $ceiling = (int) ceil(min(config('refresh.backoff_cap'), config('refresh.backoff_base') * 2 ** min($step - 1, 16)));

        return random_int((int) ceil($ceiling / 2), max(1, $ceiling));
    }

    /** Run $work only if the account has a free fetch slot. */
    public function withSlot(int $accountId, Closure $work, Closure $busy): void
    {
        Redis::funnel("account:{$accountId}:slots")
            ->limit(config('refresh.account_concurrency'))
            ->releaseAfter(60) // longer than the job timeout, so a killed worker's slot frees itself
            ->block(0)
            ->then($work, $busy);
    }
}
