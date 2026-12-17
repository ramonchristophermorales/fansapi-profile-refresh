# Profile refresh service

Laravel 13, Horizon, Scout (database engine), Redis, PostgreSQL, and a small Playwright service.

## Setup
Needs Docker only.

```bash
docker compose build
docker compose up -d                  # first run installs dependencies and creates .env
docker compose logs -f setup          # wait until it finishes
docker compose exec app php artisan migrate --force

docker compose exec app php artisan profile:fetch madison420ivy          # fetch now
docker compose exec app php artisan profile:fetch madison420ivy --queue  # through Horizon
docker compose exec app php artisan test
docker compose exec app php artisan workload:incident                    # deletes sim profiles and flushes Redis
bash tools/crash-test.sh                                                 # about 2 minutes
```
If the build stops with "additional privileges requested", run `BUILDX_BAKE_ENTITLEMENTS_FS=0 docker compose build`.

Search page: http://127.0.0.1:8080/?q=madison. Logs: `storage/logs/refresh.log`, one JSON object per line.

## How live retrieval works
The `browser` service opens the public page as a logged-out visitor and captures the profile JSON that the page itself requests. It then closes the page. Images, media, fonts, post feeds and view/visit tracking are blocked. There is no login, request signing, CAPTCHA solving or proxy rotation. A challenge page is treated as a rate limit, never as data.

PHP workers only make an HTTP call, so their memory stays small. One browser loads one page at a time.

Measured here: about 2 s per fetch, 36.5 MB PHP peak, 263 MB browser container peak, three fetches (one console, two through Horizon) all successful: `docs/evidence/live-fetch.txt`. Stored likes: 617,349; the public page showed 617.3K (`live-page-figures.txt`).

**What "full profile" covers:** the mapped columns (id, username, name, bio, avatar, header, verified, join date, location, website, price, counts, likes) plus the whole profile response (87 fields) in `raw_profile`. **Social links are not retrieved:** they come from a second request that fired about 12 s after load, and this profile reports `hasLinks: false`. Posts and media are not part of this task and are not fetched.

**Caveat:** automated access may breach OnlyFans' terms, and the page can change at any time. For production I would use a licensed data provider behind the same `ProfileSource` interface.

## The incident
| Symptom | Cause in the reproduction |
|---|---|
| Stale or empty data | `likes` moved under `profile`; the handler defaulted to 0. It also stored 429 and empty 500 responses as 0 |
| "Completed" jobs | Every response was marked successful, so the queue looked healthy |
| One account delays others | One FIFO queue, no per-account limit: the burst is served first |
| No deployment | The upstream changed, not the application |
| Oldest job age grows | Only partly reproduced: the broken handler never retries, so its queue drains quickly. A 200-job burst shows the healthy account waiting behind it (11.2 s) |

Reproduction before the fix: `docs/evidence/before-tests.txt` (3 failures), commit "Reproduce the incident" (the zip includes `.git`). To see it again:

```bash
git show 2f53520:app/Jobs/RefreshProfile.php > app/Jobs/RefreshProfile.php
docker compose exec app php artisan test --filter=IncidentReproduction   # 3 failures
git checkout app/Jobs/RefreshProfile.php
```

## The fix
- **Validation:** only a typed `ProfileSnapshot` can be written. `likes` must be a non-negative integer, at top level or in `profile`. Disagreeing values are rejected.
- **Atomic write:** `ProfileWriter` compares the revision inside the `UPDATE`. Older is `stale`, equal is `unchanged`.
- **Live ordering:** the live JSON has no revision, so a per-profile sequence is allocated before each request.
- **State:** `last_attempted_at`, `last_succeeded_at` and failure fields are separate. `refresh_attempts` has one row per HTTP attempt.
- **Cadence:** above 100,000 likes 24 h, otherwise 72 h. A unique job per profile avoids re-queuing pending work.

| Failure | Handling |
|---|---|
| 429, 401, 403 or bot challenge | Account-wide cooldown, randomised and exponential; `Retry-After` honoured |
| Timeout, connection error, 5xx | Exponential backoff with jitter |
| Malformed 200 | Fail at once, try again after 15 min via the scheduler |
| Other 4xx | Fail at once, wait 72 h |

A failing job stops after 6 HTTP attempts, or at the first failure more than 10 minutes after its first request. Time spent waiting in the queue does not count; a job may wait up to 24 h.

**Timeouts:** HTTP 35 s < job 45 s < Redis `retry_after` 90 s, with the Horizon supervisor at 60 s. A slow request ends as a handled failure before the job is killed, and the job is killed before Redis could hand it to a second worker. Detail: `docs/evidence/timeouts.md`.

**Isolation:** a cooling account's jobs are released without an HTTP call, and one account may have at most 3 requests in flight on 4 workers.

## Results
Simulator latency 200 ms, 4 workers, busy account gets 429 for 8 s, every tenth profile gets one empty 500, backoff base 1 s, cap 4 s. Each profile starts at 120,000 / revision 10; the correct result is 121,000 / 11. "Oldest wait" is from dispatch until the job leaves the queue for good, including delays.

**40 busy + 10 healthy**

| | reported ok | correct | attempts per correct | oldest wait, busy | oldest wait, healthy |
|---|---|---|---|---|---|
| Before | 50 | 0 | undefined | 2.4 s | 3.0 s |
| After | 50 | 50 | 1.26 | 22.4 s | 3.3 s |

**200 busy + 10 healthy**

| | reported ok | correct | attempts per correct | oldest wait, busy | oldest wait, healthy |
|---|---|---|---|---|---|
| Before | 210 | 0 | undefined | 10.8 s | 11.2 s |
| After | 210 | 210 | 1.15 | 57.9 s | 3.1 s |

The broken handler is fast because it accepts failures as data. The point of the second table is that the healthy account's wait no longer grows with the other account's burst. These are single runs with random jitter. Raw output: `docs/evidence/`.

**Tests:** 42 pass (`after-tests.txt`), including parallel processes writing one row. Removing the revision guard makes 3 fail (`mutation-no-revision-guard.txt`); restoring a 10-minute deadline from dispatch makes the backlog test fail (`mutation-backlog-deadline.txt`). A raw log of one job being rate limited, deferred and succeeding is in `log-one-job.jsonl`.

## Worker crash
- The automated test runs the same job twice. It shows the write is idempotent. It does not involve a dead process or Redis redelivery.
- `tools/crash-test.sh` sends `SIGKILL` to a real worker after the data commit and before the acknowledgement. Redis redelivered after `retry_after`; the result was `unchanged` (`crash-test.txt`).
- Neither covers a host or Redis failure, a kill at other points, or a timeout-triggered kill. If Redis loses its data, queued jobs are lost and the scheduler must recreate them.

## Production plan
**First 15 minutes**
1. Stop the damage: `php artisan horizon:pause`. Stale data is better than zeroed data.
2. Measure: count profiles with `likes = 0` or a recent sharp drop; check failure kinds, queue depth, oldest job age and per-account volume.
3. Capture a raw upstream response and compare it with the expected format.
4. Snapshot the database before repairing anything.

**Rollout**
1. Replay captured responses through the tests.
2. Clear the refresh queue. Jobs queued by the old class do not have the new properties; the scheduler recreates them. The old jobs hold no unique locks. (Clearing the *new* jobs would also require deleting their locks, or those profiles wait up to 24 h.)
3. Deploy, then canary with one account and one worker. Then raise workers.
4. Repair damaged rows. Restore values from a backup where possible, then for affected rows set `revision` and `revision_source` to NULL and `next_refresh_at` to now. Without this, a row zeroed *with* the current revision is treated as confirmed and stays at 0.

**Roll back** if malformed or gave-up rates rise above the pre-incident level, likes drop sharply across many profiles, or healthy accounts' oldest wait grows. Pause workers first: never roll back to the handler that writes zeros while it is consuming jobs.

**Verify recovery:** stored values match spot-checked pages, `last_succeeded_at` advances, attempts per success returns near 1, oldest job age falls, and no `revision_conflict` log entries appear.

## Scaling to 50 million jobs a day
579 jobs/s on average. This says nothing about the peak, and nothing here has been load-tested at that scale.

**Likely bottleneck: live retrieval.** At about 2 s per page load, 579/s means about 1,160 pages in flight, if the upstream allowed it at all. One browser here does about 0.5 fetches/s. Rate limiting or blocking would arrive long before that.

**Measure next**
- Peak arrivals per second and per account, and the largest accounts' share.
- Job and fetch duration (p50/p95/p99) and concurrent work.
- Retry amplification: HTTP attempts and queue releases per success.
- PostgreSQL write rate, locks, connections and `refresh_attempts` growth.
- Redis memory, operations per second and delayed-set size.
- Upstream limits: 429 rate by concurrency and by source address.

**First change:** replace page loads with a licensed API behind `ProfileSource`. As a stop-gap, more browsers can be run with `--scale browser=N` and `LIVE_WORKERS=N` in `.env`; this has not been tested.

**Second ceiling, already visible:** over-limit jobs are released for 1 s and retried. A backlogged account gets about 3 fetches/s here, and the 40-job run logged several deferrals per success. This would need per-account queues or a token-bucket dispatcher that only queues what may run. Also partition or expire `refresh_attempts` (over 50 million rows a day).

## Remaining limits
- Social links are not retrieved.
- The workload exercises 429 and 500, not a slow or timing-out account.
- The attempt row is written after the data commit, so a crash in between loses it and attempts can be undercounted (`crash-test.txt`).
- A job lost from Redis keeps its unique lock for up to 24 h.
- One profile was fetched live, a handful of times, from one machine. Behaviour under volume or blocking is unknown.
- Challenge detection has not been triggered by a real challenge.
- The concurrency cap leaves a worker free against one bad account, not against several at once.
- A malformed live response is not saved for inspection.
- The browser service has no queue of its own beyond 5 waiting requests.
- Local development setup only: `artisan serve`, no authentication, a throwaway database password.

## Time spent
About 1 hour of AI-assisted working session, including planning, on 2026-12-18. TODO_REVIEW_TIME for my own review.

## Priorities
Live retrieval first, then reproduction, data safety, and queue behaviour. UI and search are deliberately minimal.
