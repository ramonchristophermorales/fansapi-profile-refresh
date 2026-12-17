# FansAPI test task: Laravel 13 profile-refresh service

Source of truth: `docs/BRIEF.md` (requirements) and `docs/PLAN.md` (order of work). If this file disagrees with the brief, the brief wins.

Grading: profile data retrieval 70%, queue recovery and isolation 15%, observability and explanation 15%. Budget is 6-7 hours. Keep the app small: no dashboard, no full API.

## Environment
- Windows host with no PHP or Composer. Run everything in Docker Compose: Horizon needs `pcntl`/`posix`, which Windows PHP lacks.
- PHP 8.3+, Laravel 13, Horizon 5, Scout 11 (database engine), Redis, PostgreSQL.
- The project path contains spaces and `@`. Quote it.

## Decisions (change them only with the user's agreement)
1. **Source boundary.** All upstream access goes through a `ProfileSource` interface returning a normalised, validated snapshot. The live source and the local incident simulator are two implementations. Jobs never parse raw JSON.
2. **Payload rules.** Accept `likes` at top level or in `profile.likes`. `likes` must be a JSON integer >= 0; missing, null, string, float and negative are invalid. If both locations exist and disagree, reject. The fixture format requires an integer `revision`.
3. **Ordering.** Compare revisions atomically in the database, never read-then-write in PHP.
   - Newer: store it, mark success.
   - Equal: leave data alone, mark success (the stored version was confirmed). If the contents differ, keep stored data and log an anomaly.
   - Older: ignore it, record outcome `stale`, do not move the success timestamp.
4. **Live data may have no `revision`.** Do not invent an upstream one or use response arrival time. If it is absent, allocate a per-profile sequence before sending the request, and never mix the two kinds on one profile. State this in the README.
5. **State.** Keep `last_attempted_at`, `last_succeeded_at` and failure details (`last_failed_at`, class, message) separate. One append-only row per HTTP attempt.
6. **Cadence.** `likes > 100000` is 24h; everything else, including exactly 100000, is 72h. Due time follows the last success; failures back off separately.
7. **Duplicates.** Unique job per profile whose lock outlives the whole retry window, plus a unique DB key. The lock only saves work; the database guard is what guarantees correctness.
8. **Timeouts.** HTTP timeout < job timeout < Redis `retry_after`, with margin. A job `$timeout` overrides the worker's `--timeout`. Set Horizon's supervisor timeout below `retry_after` too.
9. **Failures.** 429: per-account cooldown with randomised delay, honouring Retry-After when present. Timeout, 5xx, empty body: bounded exponential backoff with jitter. Malformed payload: fail visibly without a tight retry loop. Permanent 4xx: no retry.
10. **Isolation.** Per-account cooldown and concurrency cap in Redis. A cooling account's jobs are delayed without an HTTP call. `release()` consumes a queue attempt, so bound retries with a deadline and count HTTP attempts separately.

11. **Live route.** `browser` service only (logged out, no evasion, one fetch at a time). PHP workers never run a browser. No JSON captured means a typed failure; never store rounded values from page text.

## Rules
- Reproduce before fixing. Commit the broken handler, its failing output in `docs/evidence/`, then the fix.
- Evidence is real captured output. Never hand-write or tidy numbers. Report failures as failures.
- Verify Laravel and Horizon behaviour against the installed source in `vendor/`, not memory.
- Secrets live in `.env` only: never in logs, fixtures, evidence, commits or the zip. Redact captured fixtures.
- Automated tests never contact the live site. Live checks are one manual, low-volume command.
- Append to `docs/ai-log.md` whenever an AI suggestion proves wrong. `AI.md` is built from it, so record only things that happened.
- Prefer simple code: the user must explain every line in a 30-minute call.
