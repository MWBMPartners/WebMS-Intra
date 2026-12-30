# Handoff — 30 December 2026: version 1.7.0 is built, pilot zip ready

The one handoff for this project, for every AI tool and every person (D-302). Current state only: overwrite it, never append.
Start with `AGENTS.md`; goals, requirements and plans are in `docs/PROJECT.md`; what is and is not done is in GitHub issues.

## Where the work is
- Branch `wip/after-1.6.0`. Version 1.7.0 = twelve bundles (D-304 to D-308), plan `.claude/plans/1.7.0-build-plan.md`
  (its work has landed). All five batches built, checked by separate Claude (Opus) agents, committed and pushed.
- Version number commit `d3caa1d7`.
- Pilot zip: `webms-intra-1.7.0-live-d3caa1d7.zip` in
  `Build Infrastructure/Releases/LocalReview/WebMS-Intra-pilot/1.7.0-d3caa1d7/`.
- Issues built here stay open until the work reaches `alpha`. Smaller points from the checks: #1284 to #1298.

## What was checked
- Migration harness: all phases passed on MySQL 8.0.36, 8.4.11 and MariaDB 11.4.13.
- Self-test suite: 306 ran. Not green, and why: three need tools this Mac lacks (below); `noticeboard-board-browser`
  timed out in the full run and passed 145 of 145 on its own; `sign-in-limits` had a timing gap in the test, fixed in
  `3212a6c5`, 178 of 178 after.
- Package self-test: 382 of 382.
- Upgrade rehearsal from the 1.6.3 zip to the 1.7.0 zip: passed (automatic upgrade, backup made, no fatal errors).
- Local PHP is 8.6.1. NOT run: GitHub checks (no pull request), Codex review, PHP 8.4 and 8.5, a real host, a real
  browser on the new pages.

## Running the tests on this Mac
- `SELFTEST_DB_IN_MEMORY=0 bash tools/run-all-selftests.sh` runs everything in one go.
- No `mysql` client installed: put a stand-in on PATH that runs the client inside the test's container
  (`--default-character-set=utf8mb4`).
- Not run here: `noticeboard-originals` (needs `chattr`), `noticeboard-ics-pdf` and `attendance-report-pdf`
  (need `pdftotext`).

## Next
Nothing is in flight. The queue is finished.

## Waiting on the owner
- A pull request into `alpha` (only when the owner asks).
- Whether to install poppler, mysql-client, qrencode, PHP 8.4 and PHP 8.5 so the skipped checks can run.
- Docker has 97 unnamed leftover volumes. Three appeared during the last full run: two hold iHymns test databases,
  one holds no project data. None has been removed.
