# AI use

## Tools
Claude Code (Claude Opus 5.5 and Sonnet 5.5) planned, wrote the code, tests and documents, and ran the commands. Four role definitions are in `.claude/agents/`; the main session did the build itself and did not run them as separate agents. `CLAUDE.md` and `docs/PLAN.md` hold the instructions and plan.

My choices: anonymous browser retrieval, Docker, and building straight through.

## What was checked by running it
- Live field mapping against a captured response and the figures on the page.
- Reproduction failing before the fix, the suite passing after.
- Tests failing when the revision guard is removed.
- Before and after workloads under the same worker settings.
- A real `SIGKILL` and Redis redelivery.

## Incorrect suggestions caught
1. The first plan fell back to page text if no JSON arrived. That would have stored the rounded 617.3K as exact likes. Removed on review.
2. The first isolation design (cap 2, default 3 s worker sleep) made the healthy account slower than the broken code: 14.8 s against 5.5 s. Fixed by measuring and changing both settings.
3. Workers appended to one log file without a lock, corrupting 9 of 170 lines. Fixed with file locking.
4. An "improvement" of 5.5 s to 3.5 s compared runs with different worker settings. Rerunning the baseline gave 3.0 s. The claim was replaced with the 200-job comparison.

## Not verified
- Sustained or high-volume live fetching, and fetching from another network.
- Response to a real bot challenge or a real upstream 429.
- Behaviour at anything near 50 million jobs a day; the scaling figures are estimates.
- Redis or PostgreSQL failure during a job.
- I have not yet reviewed every line myself. TODO_REVIEW
