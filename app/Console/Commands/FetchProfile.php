<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Console\Command;

class FetchProfile extends Command
{
    protected $signature = 'profile:fetch {username} {--queue : Send to Horizon instead of running now} {--account=live}';

    protected $description = 'Fetch a public profile from the live site';

    public function handle(): int
    {
        $username = strtolower($this->argument('username'));
        if (! preg_match('/^[a-z0-9_.-]{1,64}$/', $username)) {
            $this->error('Invalid username.');

            return self::INVALID;
        }

        $account = Account::firstOrCreate(['name' => $this->option('account')]);
        $profile = Profile::createOrFirst(['username' => $username], ['account_id' => $account->id, 'source' => 'live']);
        $job = new RefreshProfile($profile->id, $profile->account_id, $username);

        if ($this->option('queue')) {
            dispatch($job)->onQueue('live');
            $this->info("Queued (job {$job->traceId}). Follow it in storage/logs/refresh.log.");

            return self::SUCCESS;
        }

        $before = $profile->fresh()->last_succeeded_at;
        dispatch_sync($job);
        $profile->refresh();

        if ($profile->last_succeeded_at == $before) {
            $this->error("Not refreshed: {$profile->last_failure_kind} - {$profile->last_failure_message}");

            return self::FAILURE;
        }

        $this->line(json_encode(
            $profile->makeHidden(['about'])->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
        $this->line('about: '.strlen((string) $profile->about).' characters stored');
        $this->line('PHP peak memory: '.round(memory_get_peak_usage(true) / 1048576, 1).' MB');

        return self::SUCCESS;
    }
}
