# AI log

Wrong AI suggestions and how they were caught. The summary is in `AI.md`.

- Plan: page-text fallback would have stored a rounded likes figure.
- Isolation v1 made the healthy account slower (14.8 s against 5.5 s).
- Unlocked shared log file corrupted lines.
- Before/after isolation claim compared different worker settings.
- Retry deadline from dispatch dropped backlogged jobs.
- 401/403 classed as permanent.
- `failed_jobs` table removed with the default migrations.
- Log evidence reformatted.
- Waiting for social links added about 3 s per fetch and captured nothing.
