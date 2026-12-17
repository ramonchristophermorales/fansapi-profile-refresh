<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Services\Profiles\AccountThrottle;
use App\Services\Profiles\FailureKind;
use App\Services\Profiles\ProfileSources;
use App\Services\Profiles\ProfileWriter;
use App\Services\Profiles\UpstreamException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Refresh one profile. A completed job does NOT mean a refreshed profile:
 * only last_succeeded_at and the "updated"/"unchanged" outcomes say that.
 */
class RefreshProfile implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Above the HTTP timeout (35s), below Redis retry_after (90s). */
    public int $timeout = 45;

    /** Limit for unexpected exceptions (database down, a bug). Upstream failures are counted below. */
    public int $maxExceptions = 3;

    /** Lock lifetime: longer than the job can live. */
    public int $uniqueFor;

    /** Stays the same across retries and redeliveries, so logs can follow one job. */
    public string $traceId;

    public function __construct(
        public int $profileId,
        public int $accountId,
        public string $username,
    ) {
        $this->traceId = (string) Str::uuid();
        $this->uniqueFor = config('refresh.max_queue_age') + 300;
    }

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    /**
     * Releases (cooldown, busy slot) use up queue attempts, so the job is bounded by time instead.
     * This is measured from dispatch, so it is deliberately long: waiting in a backlog is not failing.
     * The retry window for failures starts at the first request (see handleFailure).
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addSeconds(config('refresh.max_queue_age'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [1, 5, 15];
    }

    public function handle(ProfileSources $sources, ProfileWriter $writer, AccountThrottle $throttle): void
    {
        $profile = Profile::find($this->profileId);
        if (! $profile) {
            return;
        }

        $cooldown = $throttle->cooldownRemaining($this->accountId);
        if ($cooldown > 0) {
            // No HTTP call, no worker sleeping. Spread the return so they do not arrive together.
            $this->deferBy((int) ceil($cooldown) + random_int(0, 2), 'account_cooling_down');

            return;
        }

        $throttle->withSlot(
            $this->accountId,
            fn () => $this->attempt($profile, $sources, $writer, $throttle),
            fn () => $this->deferBy(1, 'account_at_concurrency_limit'),
        );
    }

    private function attempt(Profile $profile, ProfileSources $sources, ProfileWriter $writer, AccountThrottle $throttle): void
    {
        $source = $sources->for($profile->source);
        DB::table('profiles')->where('id', $profile->id)->update(['last_attempted_at' => now()]);
        $sequence = $source->hasUpstreamRevision() ? null : $writer->nextSequence($profile->id);
        $started = hrtime(true);

        try {
            $snapshot = $source->fetch($profile->username);
        } catch (UpstreamException $e) {
            $this->handleFailure($e, $throttle, $this->elapsedMs($started));

            return;
        }

        $outcome = $writer->apply($profile->id, $snapshot, $sequence);
        $throttle->recovered($this->accountId);
        $this->recordAttempt($outcome, $snapshot->httpStatus, $this->elapsedMs($started));
    }

    private function handleFailure(UpstreamException $e, AccountThrottle $throttle, int $durationMs): void
    {
        $this->recordFailure($e->kind->value, $e->getMessage());
        $this->recordAttempt($e->kind->value, $e->httpStatus, $durationMs, log: false);

        // Start the account cooldown even if this particular job is about to give up.
        $cooldown = $e->kind === FailureKind::RateLimited
            ? $throttle->rateLimited($this->accountId, $e->retryAfter)
            : null;

        $history = DB::table('refresh_attempts')->where('job_id', $this->traceId);
        $attempts = $history->count();
        $expired = now()->subSeconds(config('refresh.retry_window'))->gt($history->min('created_at'));
        $retryable = in_array($e->kind, [FailureKind::RateLimited, FailureKind::Transient], true);

        if (! $retryable || $expired || $attempts >= config('refresh.max_http_attempts')) {
            $this->log('refresh_failed', ['outcome' => $e->kind->value, 'http_status' => $e->httpStatus, 'duration_ms' => $durationMs, 'error' => $e->getMessage(), 'http_attempts' => $attempts]);
            $this->fail($e);

            return;
        }

        $delay = $cooldown !== null ? (int) ceil($cooldown) + random_int(0, 2) : $throttle->backoff($attempts);
        $this->log('refresh_retry', ['outcome' => $e->kind->value, 'http_status' => $e->httpStatus, 'duration_ms' => $durationMs, 'error' => $e->getMessage(), 'next_delay_s' => $delay]);
        $this->release($delay);
    }

    /** Called when the job gives up: permanent failure, attempt limit, deadline or repeated exceptions. */
    public function failed(?Throwable $e): void
    {
        $kind = $e instanceof UpstreamException ? $e->kind->value : 'gave_up';
        $message = $e instanceof UpstreamException ? $e->getMessage() : class_basename($e ?? 'unknown');
        $this->recordFailure($kind, $message);

        // Keep the scheduler from re-queuing it on the very next minute.
        $wait = $kind === FailureKind::Permanent->value
            ? config('refresh.default_interval_hours') * 3600
            : config('refresh.failure_retry_after');
        DB::table('profiles')->where('id', $this->profileId)->update(['next_refresh_at' => now()->addSeconds($wait)]);

        $this->log('job_gave_up', ['outcome' => $kind, 'error' => $message]);
    }

    private function recordFailure(string $kind, string $message): void
    {
        DB::table('profiles')->where('id', $this->profileId)->update([
            'last_failed_at' => now(),
            'last_failure_kind' => $kind,
            'last_failure_message' => Str::limit($message, 200),
        ]);
    }

    private function recordAttempt(string $outcome, ?int $httpStatus, int $durationMs, bool $log = true): void
    {
        DB::table('refresh_attempts')->insert([
            'profile_id' => $this->profileId,
            'account_id' => $this->accountId,
            'job_id' => $this->traceId,
            'queue_attempt' => $this->attempts(),
            'outcome' => $outcome,
            'http_status' => $httpStatus,
            'duration_ms' => $durationMs,
        ]);

        if ($log) {
            $this->log('refresh_done', ['outcome' => $outcome, 'http_status' => $httpStatus, 'duration_ms' => $durationMs]);
        }
    }

    private function deferBy(int $seconds, string $reason): void
    {
        $level = $reason === 'account_at_concurrency_limit' ? 'debug' : 'info';
        $this->log('refresh_deferred', ['reason' => $reason, 'next_delay_s' => $seconds], $level);
        $this->release($seconds);
    }

    /** @param array<string, mixed> $context */
    private function log(string $event, array $context, string $level = 'info'): void
    {
        Log::channel('refresh')->log($level, $event, [
            'account_id' => $this->accountId,
            'profile_id' => $this->profileId,
            'username' => $this->username,
            'job_id' => $this->traceId,
            'attempt' => $this->attempts(),
        ] + $context);
    }

    private function elapsedMs(int|float $started): int
    {
        return (int) ((hrtime(true) - $started) / 1e6);
    }
}
