# Handoff — 29 December 2026: 1.6.3 pilot zip built, waiting on the owner's install

The one handoff for this project, for every AI tool and every person (D-302). Current state only: overwrite it, never append.
Start with `AGENTS.md`; goals, requirements and plans are in `docs/PROJECT.md`; what is and is not done is in GitHub issues.

## Where the work is
- **1.6.3 pilot zip is built** from `4c1bc276` (branch `wip/after-1.6.0`, pushed, no PR): `Build Infrastructure/Releases/LocalReview/WebMS-Intra-pilot/1.6.3-4c1bc276/webms-intra-1.6.3-live-4c1bc276.zip` (with `.sha256`). Not published on GitHub. It replaces the 1.6.2 zip.
- It is 1.6.2 plus: #1277 ("carry on" over an older database), the remaining upgrade findings (#1282) and about twenty small fixes (`2881f768`, `2451c60c`, `78ee9403`, `bd74b548`, `95012390`). Each issue has a note.
- Tested: the whole self-test suite (262), in batches; package self-test 382/382; a 1.6.2 site upgrading itself to 1.6.3 on MySQL 8.0.36; the installer upgrade harness on MySQL 8.0.36, 8.4.11, 9.7.4 and MariaDB 11.4 (before the last two #1277 commits). Independent Opus checks of the fixes; `95012390`, `0c592be6`'s test and `576556e7` have only their own tests.
- NOT run: GitHub checks (no PR), the real host, Apache, PHP 8.4 or 8.5, Codex; self-tests needing `pdftotext`, dompdf or Linux `chattr` (attendance-report-pdf, noticeboard-ics-pdf, noticeboard-originals).
- `alpha` has 1.6.0 (`7a87eae5`, pre-release `v1.6.0-alpha.4`).

## Running the whole suite on this Mac
- All at once it fills the in-memory database ("table is full"): run it in batches of about 40.
- No `mysql` or `mysqldump` client is installed, so five tests refuse or fail. A stand-in on PATH that runs the client inside the test's container (with `--default-character-set=utf8mb4`) makes them pass.

## Next, in this order
1. The owner installs the zip on the pilot and reports.
2. A pull request from `wip/after-1.6.0` into `alpha` when the owner asks for it.
3. Issues fixed here stay open until the work reaches `alpha`.

## Waiting on the owner
- #1283: rehiring someone gives back their portal-wide administrator ticks. Keep and say so (recommended), or clear them.
- What to delete to free disk space. Docker also has unnamed leftover volumes (92 now, 86 at the start of the suite run; not shown to be ours, none removed).

## Open, not blocking
#1277 limit: a database with accounts where "carry on" already failed under an older installer stays stuck (nothing lost). #1252 (the 7-day removal runs only with scheduled backups), #1273 and #614 part done. #1241 (needs owner), #1243, #1224, #1194, #1230, #1195 (after pilot). Licence credit wording on #1272 awaits the owner.
Old branches and worktrees: deleting waits for the owner. No `release-candidate` branch exists.
