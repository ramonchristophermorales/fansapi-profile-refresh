<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Services\Profiles\AccountThrottle;
use App\Services\Profiles\ProfileSnapshot;
use App\Services\Profiles\ProfileWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RefreshJobTest extends TestCase
{
    private function job(Profile $profile): RefreshProfile
    {
        return (new RefreshProfile($profile->id, $profile->account_id, $profile->username))->withFakeQueueInteractions();
    }

    private function runJob(RefreshProfile $job): RefreshProfile
    {
        app()->call([$job, 'handle']);

        return $job;
    }

    private function stored(): Profile
    {
        return $this->makeProfile(['likes' => 120000, 'revision' => 10, 'revision_source' => 'upstream', 'last_succeeded_at' => now()->subDay()]);
    }

    public static function failures(): array
    {
        // status, body, stored kind, whether the job is released for a retry
        return [
            '429' => [429, '{}', 'rate_limited', true],
            '500 empty' => [500, '', 'transient', true],
            '503' => [503, 'busy', 'transient', true],
            '403 block' => [403, '{}', 'rate_limited', true],
            '404' => [404, '{}', 'permanent', false],
            'malformed 200' => [200, '{"revision":11}', 'malformed', false],
        ];
    }

    #[DataProvider('failures')]
    public function test_each_failure_keeps_data_and_is_recorded(int $status, string $body, string $kind, bool $retries): void
    {
        $profile = $this->stored();
        Http::fake(['*' => Http::response($body, $status)]);

        $job = $this->runJob($this->job($profile));
        $profile->refresh();

        $this->assertSame([120000, 10, $kind], [$profile->likes, $profile->revision, $profile->last_failure_kind]);
        $this->assertNotNull($profile->last_attempted_at);
        $this->assertNotNull($profile->last_failed_at);
        $this->assertTrue($profile->last_succeeded_at->lt(now()->subHour()));
        $retries ? $job->assertReleased() : $job->assertFailed();
    }

    public function test_a_timeout_is_transient(): void
    {
        $profile = $this->stored();
        Http::fake(['*' => Http::failedConnection()]);

        $this->runJob($this->job($profile))->assertReleased();

        $this->assertSame('transient', $profile->refresh()->last_failure_kind);
        $this->assertSame(120000, $profile->likes);
    }

    public function test_retries_stop_at_the_attempt_limit(): void
    {
        config(['refresh.max_http_attempts' => 3]);
        $profile = $this->stored();
        Http::fake(['*' => Http::response('', 500)]);
        $job = new RefreshProfile($profile->id, $profile->account_id, $profile->username);

        foreach ([1, 2] as $i) {
            $this->runJob($job->withFakeQueueInteractions())->assertReleased();
        }
        $this->runJob($job->withFakeQueueInteractions())->assertFailed();
        Http::assertSentCount(3);
    }

    public function test_a_job_that_waited_in_a_backlog_still_runs(): void
    {
        $profile = $this->stored();
        Http::fake(['*' => Http::response($this->fixture('new-format.json'))]);
        RefreshProfile::dispatch($profile->id, $profile->account_id, $profile->username)->onQueue('refresh');

        $this->travel(20)->minutes();
        $this->artisan('queue:work', ['connection' => 'redis', '--queue' => 'refresh', '--once' => true]);

        $this->assertSame(121000, $profile->refresh()->likes);
    }

    public function test_retries_stop_after_the_window_that_starts_at_the_first_request(): void
    {
        $profile = $this->stored();
        Http::fake(['*' => Http::response('', 500)]);
        $job = new RefreshProfile($profile->id, $profile->account_id, $profile->username);

        $this->runJob($job->withFakeQueueInteractions())->assertReleased();
        DB::table('refresh_attempts')->update(['created_at' => now()->subMinutes(11)]);
        $this->runJob($job->withFakeQueueInteractions())->assertFailed();
    }

    public function test_a_permanent_failure_in_a_real_worker_is_recorded(): void
    {
        $profile = $this->stored();
        Http::fake(['*' => Http::response('{}', 404)]);
        RefreshProfile::dispatch($profile->id, $profile->account_id, $profile->username)->onQueue('refresh');

        $this->artisan('queue:work', ['connection' => 'redis', '--queue' => 'refresh', '--once' => true]);

        $this->assertSame('permanent', $profile->refresh()->last_failure_kind);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_a_cooling_account_makes_no_request_while_another_account_continues(): void
    {
        $limited = $this->stored();
        $healthy = $this->makeProfile(['username' => 'other', 'account_id' => Account::create(['name' => 'healthy'])->id]);
        app(AccountThrottle::class)->rateLimited($limited->account_id, 30);
        Http::fake(['*' => Http::response($this->fixture('new-format.json'))]);

        $this->runJob($this->job($limited))->assertReleased();
        Http::assertNothingSent();

        $this->runJob($this->job($healthy));
        $this->assertSame(121000, $healthy->refresh()->likes);
    }

    public function test_retry_after_is_honoured(): void
    {
        $profile = $this->stored();
        Http::fake(['*' => Http::response('{}', 429, ['Retry-After' => '45'])]);

        $this->runJob($this->job($profile));

        $this->assertEqualsWithDelta(45, app(AccountThrottle::class)->cooldownRemaining($profile->account_id), 2);
    }

    public function test_an_account_at_its_concurrency_limit_is_deferred(): void
    {
        config(['refresh.account_concurrency' => 1]);
        $profile = $this->stored();
        Http::fake(['*' => Http::response($this->fixture('new-format.json'))]);

        Redis::funnel("account:{$profile->account_id}:slots")->limit(1)->releaseAfter(10)->block(0)->then(function () use ($profile) {
            $this->runJob($this->job($profile))->assertReleased();
        });

        Http::assertNothingSent();
    }

    public function test_running_the_same_job_again_after_its_write_changes_nothing(): void
    {
        $profile = $this->stored();
        Http::fake(['*' => Http::response($this->fixture('new-format.json'))]);
        $job = new RefreshProfile($profile->id, $profile->account_id, $profile->username);

        $this->runJob($job->withFakeQueueInteractions());
        $first = $profile->refresh()->only(['likes', 'revision']);
        $this->runJob($job->withFakeQueueInteractions()); // as if the worker died before acknowledging

        $this->assertSame($first, $profile->refresh()->only(['likes', 'revision']));
        $this->assertSame(1, Profile::where('username', 'example')->count());
        $this->assertSame(['updated', 'unchanged'], DB::table('refresh_attempts')->orderBy('id')->pluck('outcome')->all());
    }

    public function test_a_duplicate_dispatch_is_not_queued_twice(): void
    {
        $profile = $this->stored();

        foreach ([1, 2] as $i) {
            RefreshProfile::dispatch($profile->id, $profile->account_id, $profile->username)->onQueue('refresh');
        }

        $this->assertSame(1, Queue::connection('redis')->size('refresh'));
    }

    public function test_an_older_response_arriving_last_is_ignored(): void
    {
        $profile = $this->stored();
        $writer = app(ProfileWriter::class);
        $writer->apply($profile->id, new ProfileSnapshot(likes: 121000, revision: 11), null);
        $succeededAt = $profile->refresh()->last_succeeded_at;
        $this->travel(5)->minutes();

        $outcome = $writer->apply($profile->id, new ProfileSnapshot(likes: 120000, revision: 10), null);

        $profile->refresh();
        $this->assertSame('stale', $outcome);
        $this->assertSame([121000, 11], [$profile->likes, $profile->revision]);
        $this->assertEquals($succeededAt, $profile->last_succeeded_at);
    }

    public function test_without_an_upstream_revision_request_order_decides(): void
    {
        $profile = $this->makeProfile(['source' => 'live']);
        $writer = app(ProfileWriter::class);
        $first = $writer->nextSequence($profile->id);
        $second = $writer->nextSequence($profile->id);

        $writer->apply($profile->id, new ProfileSnapshot(likes: 200), $second);
        $outcome = $writer->apply($profile->id, new ProfileSnapshot(likes: 100), $first);

        $this->assertSame(['stale', 200], [$outcome, $profile->refresh()->likes]);
    }

    public static function cadence(): array
    {
        return ['exactly 100000' => [100000, 72], '100001' => [100001, 24], 'zero' => [0, 72]];
    }

    #[DataProvider('cadence')]
    public function test_refresh_cadence(int $likes, int $hours): void
    {
        $this->freezeSecond();
        $profile = $this->makeProfile();

        app(ProfileWriter::class)->apply($profile->id, new ProfileSnapshot(likes: $likes, revision: 1), null);

        $this->assertEquals(now()->addHours($hours), $profile->refresh()->next_refresh_at);
    }

    public function test_the_scheduler_queues_due_live_profiles_once(): void
    {
        $this->makeProfile(['username' => 'due', 'source' => 'live', 'next_refresh_at' => now()->subMinute()]);
        $this->makeProfile(['username' => 'later', 'source' => 'live', 'next_refresh_at' => now()->addHour()]);

        $this->artisan('profiles:schedule');
        $this->artisan('profiles:schedule');

        $this->assertSame(1, Queue::connection('redis')->size('live'));
    }
}
