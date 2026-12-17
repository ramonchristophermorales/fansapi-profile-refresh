<?php

namespace App\Support;

use App\Jobs\RefreshProfile;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Redis;

/** Records when each refresh job leaves the queue for good (not when it is released). */
class WorkloadTracker
{
    public const KEY = 'workload:finished';

    public static function record(Job $job): void
    {
        if ($job->isReleased() || $job->resolveName() !== RefreshProfile::class) {
            return;
        }

        $command = unserialize($job->payload()['data']['command']);
        Redis::hset(self::KEY, $command->username, microtime(true));
    }
}
