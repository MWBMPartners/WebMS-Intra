# Handoff — 17 December 2026

The owner has installed the pilot (DreamHost, one organisation) and is reporting bugs and UX points from using it.

## Where things are
- `alpha` is at `f9858d79`. It contains the **first update** (#1242): pilot bug fixes, time zone fix, new Settings area. Migrations 329-332 and 334 (333 was never used).
- The owner has been sent its zip, `webms-intra-1.4.1-live-f9858d79.zip` (live channel, built locally). Not yet confirmed as installed by them.
- **Second update, version 1.5.0**, is PR #1244 (draft into `alpha`, branch `feat/settings-delegation`): Settings access for roles and named people (#1240 step 2, migration 335) and the UX update (#1238, migration 336, D-245 to D-247). Both Opus-reviewed clean; not Codex-reviewed. This handoff is part of the same PR.
- Every update zip given to an installation takes a new semantic version number (D-248).

- **Directory user sync** (D-249 to D-254, migration 337) is built on the same branch, uncommitted when this was written: Admin, Integrations, Directory sync (`/admin/integrations/directory-sync`), the daily job `/cron/directory-sync` (sixteen jobs now), `DirectorySync` / `DirectorySyncPlan` / `DirectoryFetch`, test `tools/directory-sync-selftest.php`. It ships switched off and needs a preview before it can be turned on. The decisions are written by Claude on the owner's brief, for the owner to review.
- The "map Microsoft/Google groups to portal roles" task does not exist in this repository, so directory sync ships without it: accounts it creates have no roles. That is future work.

## Next, in this order
1. When every check on #1244 is green: `gh pr ready 1244`, squash-merge with `--match-head-commit`. Alpha PRs stay draft until green, because a bot auto-merges them. A failure to bind port 33306 or a Docker Hub 429 is infrastructure: re-run the job.
2. Build the zip from the merged commit: `bash tools/package/build.sh <commit> live <empty-dir>`. The pilot must get a **live** channel zip (an alpha-channel one locks members out). Send it with upgrade steps: back up, upload over the install, open `/admin/upgrade`.
3. Close #1238 and #1240 (close + label `status: done`).
4. Deploy alignment, #1230.
5. Open from this work: #1241 settings nothing reads, #1243 day boundaries still on UTC, #1245 invite page Sign out link, #1246 sign-in lookup can pick the wrong account (priority high).
6. Older queue: #1195 coordinator event editing, #1194, #1224, #1226, #1227; local Semgrep/CodeQL checks.

## Directory sync still to do
- **Needs a real test by the owner** against a real Microsoft 365 tenant (app registration with `User.Read.All`, admin consent) and a real Google Workspace (service account, domain-wide delegation, read-only users scope). Everything so far was tested against a scripted stand-in for the internet.
- Groups-to-roles mapping (see above).
- Confirm the D-249 to D-254 wording with the owner.

## Worth knowing
- Times stored before the first update read 7-8 hours out on the pilot. Accepted; no migration.
- The zip's web folder is `public_html`, private folders beside it (D-244).
- The first update went out as 1.4.1, the same number as the original install.

## Waiting on the owner (nothing blocks)
- Whether to delete the old draft release `pilot-alpha-b3cb83f2`.
