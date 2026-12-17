# Plan

The main session leads: it makes decisions, reviews each result and commits. Agents run one at a time unless their files do not overlap.

## Live access route: anonymous browser (decided by the user)
A `browser` service loads the public page logged out and captures the profile JSON the page itself requests. No login, CAPTCHA solving, stealth plugins or proxy rotation. A challenge page is a typed failure. If blocked, keep the evidence and tell the user; do not change route alone. Automated access may breach the site terms: say so in the README and name a licensed provider as the production option.

## Steps
| # | Work | Owner | Done when |
|---|---|---|---|
| 0 | Start Docker, git init, Laravel 13 + Horizon + Scout + Redis + PostgreSQL in Compose | main | Horizon processes a test job |
| 1 | Live profile for madison420ivy through `ProfileSource` | upstream-integrator | Full profile stored, values checked against the page, peak memory recorded |
| 2 | Broken handler and simulator | incident-tester | Failing output saved and committed |
| 3 | Baseline workload on broken code | incident-tester | Before metrics saved |
| 4 | Both formats, validation, typed failures | upstream-integrator | Payload tests pass |
| 5 | Atomic writes, state fields, cadence, unique jobs | queue-engineer | Duplicate and stale tests pass |
| 6 | Retry policy, cooldown, account isolation, logs | queue-engineer | Healthy account keeps refreshing during the burst |
| 7 | Same workload again, crash replay | incident-tester | After metrics saved |
| 8 | README (incident, results, 15-minute plan, rollout, rollback, scaling), AI.md | main | Every number traces to evidence |
| 9 | Audit and fixes | submission-reviewer, then main | No missing requirements |
| 10 | Clean-folder setup test, build zip without `.env` or `vendor`; `.git` is included so the reproduction can be rerun | main | Works from the zip |

If step 1 is blocked, do not let it use up the budget: continue with step 2 and return to it. If time runs short, cut Scout polish first, then the real worker kill. Never cut steps 1, 2, 4, 5 or the README.

## Before the call
The user should be able to reproduce one failure live, walk through the fix, and explain the timeout relationships and the atomic write unaided.
