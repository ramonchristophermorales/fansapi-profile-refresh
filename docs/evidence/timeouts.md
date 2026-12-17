# Timeouts

| Setting | Value | Where |
|---|---|---|
| Browser wait for the profile JSON | 30 s | `browser/server.js` |
| HTTP client (connect / total) | 3 s / 35 s | `config/refresh.php` |
| Job `$timeout` | 45 s | `RefreshProfile` |
| Horizon supervisor `timeout` | 60 s | `config/horizon.php` |
| Account slot auto-release | 60 s | `AccountThrottle` |
| Redis `retry_after` | 90 s | `.env` |
| Retry window (`retryUntil`) | 600 s | `config/refresh.php` |
| Unique lock | 900 s | retry window + 300 |

- Each inner limit fires before the one around it, so a slow request ends as a handled, typed failure.
- The job `$timeout` overrides the supervisor timeout. When it fires, the worker process is killed.
- `retry_after` is when Redis assumes a reserved job was lost and hands it out again. It must exceed the job timeout, with margin, or a second worker starts an attempt that is still running.
- The HTTP timeout does not bound database time. If that could run long, the job timeout still ends it before `retry_after`.
- Two workers on one long attempt are prevented by `job timeout < retry_after`. The unique lock only stops a second job being dispatched. If both fail (for example a paused VM), the revision guard still protects the data.
- A job waiting in the queue longer than 900 s outlives its lock and may be dispatched twice. That costs a request, not correctness.
