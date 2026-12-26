# Handoff — 26 December 2026, 10:00 (usage limit may stop the run; it resets at 15:00)

## Where the work is
- Working branch `feat/settings-delegation`, pushed at `e929d332` plus this handoff. No open pull request (#1244, #1253, #1266 are merged).
- Features (Adventist list D-298, Catholic calendar D-299): BUILT, branch `feat-26dec` (`23238ae5`, `d38847fc`), pushed to origin as a backup, worktree `.claude-work/worktrees/feat`. NOT merged. An Opus check is running; its findings are written as it goes to the session scratchpad `chk6/findings.md`. If lost, run a new check of `0cb0e158..d38847fc` using the briefs in `.claude-work/plan-orgmast-v2.md` and `plan-litcal-v2.md`.
- Other local worktrees used today: `.claude-work/worktrees/gate0` (holds the working branch tip), `sec` (merged), `resume-25dec` (test runs).

## Done since 23 December (each checked by a separate Opus agent, clean; no Codex review, as the owner chose)
- Gate 0: real answers from the outside services saved and terms read (`.claude-work/notes-gate0-25dec.md`); three reader faults fixed.
- Licence credit lines for imported public holidays (OpenHolidays ODbL, UK OGL). Judgements await the owner's confirmation on #1272.
- `public-door` self-test repaired (#1276).
- Upgrade over an older database failed on every engine (509's columns): fixed. All seven phases then passed on MySQL 8.0.36, 8.4.11, 9.7.4, MariaDB 11.4.13, 12.3.3.
- Attendance list 500 on an unknown type; stale tests; #1275 (now wired into pr-security.yml).
- #1269 remembered devices, #1268 calendar refresh race, #1264 photo location data (and uploaded photos could not be displayed at all), #1227 item 1.

## Next, in order
1. Finish the Opus check of the features; fix; merge `feat-26dec` into `feat/settings-delegation` (check `git grep -nE '^(<<<<<<<|>>>>>>>)'` before committing a merge).
2. Full test run on the new tip: `SELFTEST_DB_IN_MEMORY=0 tools/run-all-selftests.sh` (in-memory database fills up), and `tools/e2e-migrations/run.sh` with FULL versions (E2E_MYSQL_VERSION=8.4.11 etc.). This Mac lacks `mysql`/`mysqldump` (use shims through `docker run`), `pdftotext` and `chattr`; dompdf: `tools/download-dompdf.sh <dir>` then SELFTEST_DOMPDF_DIR.
3. Raise the version to 1.6.0 (D-287), change the release workflow's alpha counter so the build is `1.6.0-alpha.4` (D-300), one pull request into `alpha`, fix what its checks find, merge, confirm the pre-release zip is published. The owner approved opening and merging it on 26 December.
4. After the merge: close #1269, #1268, #1264, #1275, #1276 with `status: done`; comment on #1227.

## Owner's instruction
Proceed autonomously as far as possible before building and releasing 1.6.x. Keep this handoff current.

## Open, not blocking the release
#1277 (install script over an unfinished install from `main`), #1278 (photo follow-ups), #1279 (merge-marker check misses docs), #1241 (needs owner), #1243, #1224, #1194, #1230, #1195 (after pilot).
Unpushed work on this Mac: branch `feat/ux-update` (#1248, two commits plus uncommitted notes; its D-249 number clashes). Junk branches `mine`, `side`, `theirs`, `trunk`: deleting waits for the owner. No `release-candidate` branch exists.
