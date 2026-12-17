# Handoff — 17 December 2026

The owner has installed the pilot (DreamHost, one organisation) and is reporting bugs and UX points from using it.

## Where things are
- `alpha` is at `f9858d79`. It contains the **first update** (#1242): pilot bug fixes, time zone fix, new Settings area. Migrations 329-332 and 334 (333 was never used).
- The owner has been sent its zip, `webms-intra-1.4.1-live-f9858d79.zip` (live channel, built locally). Not yet confirmed as installed by them.
- **Second update** is PR #1244 (draft into `alpha`, branch `feat/settings-delegation`, head `6019afad`): Settings access for roles and named people (#1240 step 2, migration 335) and the UX update (#1238, migration 336, D-245 to D-247). Both Opus-reviewed clean; not Codex-reviewed. GitHub checks were running when this was written.

## Next, in this order
1. When every check on #1244 is green: `gh pr ready 1244`, squash-merge with `--match-head-commit`. Alpha PRs stay draft until green, because a bot auto-merges them. A failure to bind port 33306 or a Docker Hub 429 is infrastructure: re-run the job.
2. Build the zip from the merged commit: `bash tools/package/build.sh <commit> live <empty-dir>`. The pilot must get a **live** channel zip (an alpha-channel one locks members out). Send it with upgrade steps: back up, upload over the install, open `/admin/upgrade` (the version number does not change).
3. Close #1238 and #1240 (close + label `status: done`).
4. Deploy alignment, #1230.
5. Open from this work: #1241 settings nothing reads, #1243 day boundaries still on UTC, #1245 invite page Sign out link, #1246 sign-in lookup can pick the wrong account (priority high).
6. Older queue: #1195 coordinator event editing, #1194, #1224, #1226, #1227; local Semgrep/CodeQL checks.

## Worth knowing
- Times stored before the first update read 7-8 hours out on the pilot. Accepted; no migration.
- The zip's web folder is `public_html`, private folders beside it (D-244).
- Test copies keep version 1.4.1, so an upgrade needs `/admin/upgrade` opened by hand.

## Waiting on the owner (nothing blocks)
- Whether to delete the old draft release `pilot-alpha-b3cb83f2`, and finished worktrees and branches (incl. local `mine`, `side`, `theirs`, `trunk`). Nothing has been deleted.
- Whether to raise an issue on the iHymns repository for a deploy risk seen while comparing (its deploy uses `--delete` without a path check).
