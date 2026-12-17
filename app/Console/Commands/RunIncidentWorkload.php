<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Support\WorkloadTracker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Two accounts, all jobs dispatched at once, busy first. Each profile starts at
 * 120,000 likes, revision 10. The simulator answers with 121,000, revision 11.
 */
class RunIncidentWorkload extends Command
{
    protected $signature = 'workload:incident
        {--busy=40 : Profiles in the rate-limited account}
        {--calm=10 : Profiles in the healthy account}
        {--limit-seconds=8 : How long the busy account gets 429}
        {--max-seconds=120 : Give up after this long}';

    protected $description = 'Run the repeatable two-account incident workload through Horizon';

    public function handle(): int
    {
        // Clean slate. This is a local test tool: it wipes the sim profiles, queues and locks.
        DB::table('refresh_attempts')->delete();
        Profile::where('source', 'sim')->delete();
        Redis::connection()->flushdb();
        Redis::connection('cache')->flushdb();

        $jobs = [];
        foreach (['busy' => (int) $this->option('busy'), 'calm' => (int) $this->option('calm')] as $name => $count) {
            $account = Account::firstOrCreate(['name' => $name]);
            for ($i = 1; $i <= $count; $i++) {
                // Every tenth profile gets one empty HTTP 500 first.
                $username = sprintf('%s-%03d%s', $name, $i, $i % 10 === 5 ? '-flaky' : '');
                $profile = Profile::create([
                    'account_id' => $account->id, 'username' => $username, 'source' => 'sim',
                    'likes' => 120000, 'revision' => 10, 'revision_source' => 'upstream',
                ]);
                $jobs[] = new RefreshProfile($profile->id, $account->id, $username);
            }
        }

        $start = microtime(true);
        // Redis::set would add the key prefix; the simulator reads the bare key.
        $this->rawRedis()->set('sim:limit_until', $start + (int) $this->option('limit-seconds'));
        foreach ($jobs as $job) {
            dispatch($job)->onQueue('refresh');
        }

        do {
            usleep(250_000);
            $finished = Redis::hgetall(WorkloadTracker::KEY);
        } while (count($finished) < count($jobs) && microtime(true) - $start < (int) $this->option('max-seconds'));

        $this->report($start, $finished, count($jobs));

        return self::SUCCESS;
    }

    private function report(float $start, array $finished, int $total): void
    {
        $hits = $this->rawRedis()->hGetAll('sim:hits');
        $now = microtime(true);
        $rows = [];

        foreach (['busy', 'calm', ''] as $prefix) {
            $profiles = Profile::where('source', 'sim')->where('username', 'like', "{$prefix}%")->get();
            $reported = $profiles->whereNotNull('last_succeeded_at')->count();
            $correct = $profiles->where('likes', 121000)->where('revision', 11)->whereNotNull('last_succeeded_at')->count();
            $attempts = array_sum(array_filter($hits, fn ($u) => str_starts_with($u, $prefix), ARRAY_FILTER_USE_KEY));
            // All jobs start together, so the oldest wait is the last one to leave the queue.
            $oldest = $profiles->max(fn ($p) => ($finished[$p->username] ?? $now) - $start);

            $rows[] = [
                $prefix ?: 'total',
                $profiles->count(),
                $reported,
                $correct,
                $attempts,
                $correct ? number_format($attempts / $correct, 2) : 'undefined (0 successes)',
                number_format($oldest, 1).'s',
                $profiles->where('likes', 0)->count(),
                $profiles->where('likes', 120000)->count(),
            ];
        }

        $this->line(sprintf(
            'busy=%s calm=%s limit=%ss finished=%d/%d',
            $this->option('busy'), $this->option('calm'), $this->option('limit-seconds'), count($finished), $total,
        ));
        $this->table(
            ['account', 'jobs', 'reported ok', 'correct', 'attempts', 'attempts/correct', 'oldest wait', 'stored 0', 'stored old'],
            $rows,
        );
    }

    private function rawRedis(): \Redis
    {
        $redis = new \Redis;
        $redis->connect(config('database.redis.default.host'), (int) config('database.redis.default.port'));

        return $redis;
    }
}
