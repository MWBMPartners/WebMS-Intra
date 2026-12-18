# Handoff — 18 December 2026

The owner has installed the pilot (DreamHost, one organisation) and is reporting bugs and UX points from using it.

## Where things are
- `alpha` is at `f9858d79`. It contains the **first update** (#1242): pilot bug fixes, time zone fix, new Settings area. Migrations 329-332 and 334 (333 was never used).
- The owner has been sent its zip, `webms-intra-1.4.1-live-f9858d79.zip` (live channel, built locally). Not yet confirmed as installed by them.
- **Second update, version 1.5.0**, is PR #1244 (draft into `alpha`, branch `feat/settings-delegation`): Settings access for roles and named people (#1240 step 2, migration 335) and the UX update (#1238, migration 336, D-245 to D-247). Both Opus-reviewed clean; not Codex-reviewed. This handoff is part of the same PR.
- Every update zip given to an installation takes a new semantic version number (D-248).
- **Linked files (D-253, D-254; gate is the `documents.link` capability, migration 338)** is built and committed locally on `feat/settings-delegation`, NOT pushed: link a OneDrive/Google Drive file in Documents. Migration 337, `tools/linked-files-selftest.php` (64 checks, stand-ins only). Not tried against the real Microsoft or Google; Google's Picker never run in a browser. Owner to confirm: admin-only gate (a capability is a follow-up), and a link outliving its adder's erasure.

## One branch now (18 December 2026)
All work for the second update lives on `feat/settings-delegation` (PR #1244). The chat-alerts branch `claude/eager-brahmagupta-lbdwmk` (urgent text, rota changes, retry queue, WhatsApp, Mailercloud) was MERGED in; its migrations were renumbered 485-487 (chat alert retry, WhatsApp public posts, Mailercloud list sync). The other side branch, `claude/inspiring-fermi-jxyz47` (directory groups to roles, sign-in group list), had already been ported by hand and is NOT merged: delete it. Migrations in use above 450: 450 address suggest, 460-463 Google directory and sync, 481 sign-in groups allowed, 482 grant key per provider, 483 sign-in group gate, 485-487 above. Decisions D-255 to D-263. **No database, browser or Codex run has happened on any of it: run `tools/run-all-selftests.sh` and the `e2e-migrations` workflow with a database before building the zip.**

## Next, in this order
1. When every check on #1244 is green: `gh pr ready 1244`, squash-merge with `--match-head-commit`. Alpha PRs stay draft until green, because a bot auto-merges them. A failure to bind port 33306 or a Docker Hub 429 is infrastructure: re-run the job.
2. Build the zip from the merged commit: `bash tools/package/build.sh <commit> live <empty-dir>`. The pilot must get a **live** channel zip (an alpha-channel one locks members out). Send it with upgrade steps: back up, upload over the install, open `/admin/upgrade`.
3. Close #1238 and #1240 (close + label `status: done`).
4. Deploy alignment, #1230.
5. Open from this work: #1241 settings nothing reads, #1243 day boundaries still on UTC, #1245 invite page Sign out link, #1246 sign-in lookup can pick the wrong account (priority high).
6. Older queue: #1195 coordinator event editing, #1194, #1224, #1226, #1227; local Semgrep/CodeQL checks.

## Worth knowing
- Times stored before the first update read 7-8 hours out on the pilot. Accepted; no migration.
- The zip's web folder is `public_html`, private folders beside it (D-244).
- The first update went out as 1.4.1, the same number as the original install.

## Waiting on the owner (nothing blocks)
- Whether to delete the old draft release `pilot-alpha-b3cb83f2`.
