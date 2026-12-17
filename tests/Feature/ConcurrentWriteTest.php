<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Profile;
use App\Services\Profiles\ProfileSnapshot;
use App\Services\Profiles\ProfileWriter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

/**
 * Separate processes with their own PostgreSQL connections write revisions at once.
 * No transaction wrapper here: the children must see each other's commits.
 */
class ConcurrentWriteTest extends TestCase
{
    use DatabaseMigrations;

    public function test_parallel_writers_never_move_a_profile_backwards(): void
    {
        $account = Account::create(['name' => 'concurrency']);

        for ($round = 1; $round <= 10; $round++) {
            $profile = Profile::create(['account_id' => $account->id, 'username' => "race{$round}", 'source' => 'sim']);
            $revisions = range(1, 8);
            shuffle($revisions);
            $startAt = microtime(true) + 0.2;
            DB::disconnect();

            $children = [];
            foreach ($revisions as $revision) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    time_sleep_until($startAt);
                    app(ProfileWriter::class)->apply($profile->id, new ProfileSnapshot(likes: $revision * 1000, revision: $revision), null);
                    DB::disconnect();
                    posix_kill(getmypid(), SIGKILL); // skip PHPUnit's shutdown in the child
                }
                $children[] = $pid;
            }
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
            }

            $profile->refresh();
            $this->assertSame([8, 8000], [$profile->revision, $profile->likes], "round {$round}");
        }
    }
}
