<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Console\Command;

class ScheduleRefreshes extends Command
{
    protected $signature = 'profiles:schedule';

    protected $description = 'Queue every live profile that is due for a refresh';

    public function handle(): int
    {
        // The unique lock drops a dispatch while the profile is already pending.
        Profile::where('source', 'live')
            ->where(fn ($q) => $q->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', now()))
            ->lazyById(500)
            ->each(function (Profile $p): void {
                RefreshProfile::dispatch($p->id, $p->account_id, $p->username)->onQueue('live');
            });

        return self::SUCCESS;
    }
}
