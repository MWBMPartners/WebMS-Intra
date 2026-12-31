# Handoff — 31 December 2026: column resizing is built; full tests done on PHP 8.4, 8.5 and 8.6

The one handoff for this project, for every AI tool and every person (D-302). Current state only: overwrite it, never append.
Start with `AGENTS.md`; goals, requirements and plans are in `docs/PROJECT.md`; what is and is not done is in GitHub issues.

## Where the work is
- Branch `wip/after-1.6.0`. Latest code commit `180c6ef3`: columns a person can widen or narrow (#1300, D-309).
- Version 1.7.0 (`d3caa1d7`). Pilot zip `webms-intra-1.7.0-live-d3caa1d7.zip` in
  `Build Infrastructure/Releases/LocalReview/WebMS-Intra-pilot/1.7.0-d3caa1d7/`. It does NOT have the column resizing.
  The version has not been raised since.
- Issues built here stay open until the work reaches `alpha`. Smaller points from the 1.7.0 checks: #1284 to #1298.
  Found since: #1299, #1301, #1302.

## What was checked
- 1.7.0: migration harness passed on MySQL 8.0.36, 8.4.11 and MariaDB 11.4.13; package self-test 382 of 382; upgrade
  rehearsal from the 1.6.3 zip passed; full suite on PHP 8.6.1.
- Full suite at `45269f4e`: PHP 8.4, 306 ran, 4 not green; PHP 8.5, 306 ran, 3 not green. The reds: `static-calls`
  (8.4 only: a test file needs 8.5, which is what GitHub uses for it), `noticeboard-originals` (needs Linux
  `chattr`), two `attendance-report-pdf` checks (cannot switch off `xml` on this Mac, #1299), and three
  `liturgical-calendar` checks that fail around the New Year on every PHP version (#1301).
- Column resizing: two checks by separate Claude (Opus) agents; its browser test 59 of 59; audit checks and audit
  self-tests green at push. NOT run for it: the PHP and database tests, the accessibility audit, Safari, Firefox, a
  screen reader, a real touch device.
- NOT run at all: GitHub checks (no pull request), Codex review, a real host.

## Running the tests on this Mac
- `SELFTEST_DB_IN_MEMORY=0 bash tools/run-all-selftests.sh` runs everything in one go.
- Installed with Homebrew: poppler, mysql-client, qrencode, php@8.4, php@8.5. Put
  `/opt/homebrew/opt/mysql-client/bin` on PATH (and `/opt/homebrew/opt/php@8.x/bin` to test another PHP).
- For `attendance-report-pdf`, fetch dompdf with `tools/download-dompdf.sh` and set `SELFTEST_DOMPDF_DIR`.

## Next
Nothing is in flight.

## Waiting on the owner
- Whether to build a new pilot zip so the column resizing can be tried.
- A pull request into `alpha` (only when the owner asks).
- Whether to remove the spare worktree `../WebMS-Intra-columns` (made for #1300; clean, its commit is on the branch).
- Docker has 106 unnamed leftover volumes. Some hold other projects' data. None has been removed.
