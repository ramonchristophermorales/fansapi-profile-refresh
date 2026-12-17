<?php

namespace App\Jobs;

use App\Models\Profile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/** BROKEN ON PURPOSE: reproduces the incident described in the brief. */
class RefreshProfile implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $profileId,
        public int $accountId,
        public string $username,
    ) {}

    public function handle(): void
    {
        $data = Http::get(config('refresh.sources.sim')."/profiles/{$this->username}")->json();

        Profile::whereKey($this->profileId)->update([
            'likes' => $data['likes'] ?? 0,
            'revision' => $data['revision'] ?? null,
            'last_attempted_at' => now(),
            'last_succeeded_at' => now(),
        ]);
    }
}
