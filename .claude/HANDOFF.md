# Handoff — where the work is right now

*Overwritten, never appended. Current state only. 4 December 2026.*

**Starting a new session:** read this file, then `docs/PROJECT.md`, `.claude/CLAUDE.md` (standing rules) and
`docs/decisions/README.md`.

## Branch

`claude/alpha-wip`, pushed. The last change under `web/` or the guide is `b3cb83f2`. Not reviewed by Codex.
Migration numbers in use: 290, 292, 294-306. **After the pilot is installed, every schema change needs a numbered
migration again and the migration harness must upgrade from the installed commit (D-135 ends).**

## Automatic releases and the alpha deploy (#1166; D-225 to D-228)

Built and checked by independent Opus agents. Nothing from it has run on GitHub. #1167 closed (keep every release,
D-227); #1168 and #1169 built in `b3cb83f2`; their minor leftovers are #1170.

**Waiting on the owner:** the secrets `SFTP_PATH_ALPHA_DIR`, `SFTP_PATH_BETA_DIR`, `SFTP_PATH_LIVE_DIR` (one folder
name each, all different), not there on 4 December, and a check that `SFTP_PATH_ROOT_DIR` is the full path of the folder
above them. Each web address points at `<channel folder>/admin_html`.

**Then merge into `alpha` (D-226), in this order:** alpha's folder must be new and empty, never the folder live runs
from; set `SFTP_ENABLED` to `false`; open the pull request **as a draft** (otherwise it is auto-squash-merged); merge by
hand with a **merge commit** (a commit message in the range quotes `[skip ci]`); turn `PACKAGE_PUBLISH_ENABLED` on after
reading the first run's notes (D-228: `alpha` pre-releases may go before Codex); set `SFTP_ENABLED=true` and make a
**dry run** of the deploy from `alpha` before a real one. Alpha deploys fail until the merge (alpha's old `deploy.yml`
wants a secret that does not exist).

**Asked of the owner, not answered:** whether to set up local code analysis (Psalm taint mode and Semgrep; CodeQL
cannot read PHP, and its free terms do not cover this licence) and have Opus plan moving heavy test workflows to this Mac
(measure GitHub minutes first). Not to be started without a yes.

## Aim: the PILOT install (D-205)

A pilot for the owner's own organisation; D-055 (whole backlog) and the full Codex review (D-007) still apply before any
release to anybody else. No Codex before the pilot (D-206). It ships with AI, translation, transcription, text messages
and online payments switched OFF (D-207). Until the pilot: at most three Opus check rounds per package, only realistic
harm blocks, narrow findings become issues (D-204).

## The pilot zip

`webms-intra-1.4.1-live-b3cb83f2.zip` (live channel, no tag; D-222), SHA-256
`e809ffb8e0b1db6796bbc4b9404c3d9441e2a7585a19c7166e2489cbc73ce85f`, kept with its `.sha256` in
`Build Infrastructure/Releases/LocalReview/WebMS-Intra-pilot/` beside the two older zips (do not delete them). The only
GitHub release is the DRAFT `pilot-alpha-b3cb83f2` holding it (D-224, D-229); publishing it is the owner's decision.
**Rebuild it if any file under `web/`, `docs/INSTALL.md`, `RELEASE-NOTES.md` or `CHANGELOG.md` changes:**
`bash tools/package/build.sh <commit> live <empty folder>`.

Tested on `b3cb83f2`: build guards passed; package self-test 354 of 354; installed from the zip on this Mac (PHP's own
web server, MySQL 8.4), signed in, Admin → Release Notes showed the notes, Upgrade showed nothing waiting, no PHP
warnings logged. The earlier deeper rehearsals and the whole-suite run were on `a0ab6b67`, not on this commit.
**Never run on a real host** (PHP-FPM/CGI, https, a hosting panel's scheduler, MariaDB behind a real install).

## Waiting on the owner

- The three secrets above.
- The real-host rehearsal, which the owner runs as the customer would (a spare DreamHost subdomain, an empty database,
  `docs/INSTALL.md` from the zip), reporting what differs or breaks with secrets removed. Then the pilot install.
- #1140: may an API key holder open `/api-docs`? Built as No.

## Next

1. Merge into `alpha` once the secrets exist; real-host rehearsal; pilot install; record the installed commit and add it
   to the migration harness as an upgrade starting point. On such hosts the `Authorization` header may not reach PHP.
2. After the pilot: the backlog (D-055: #777 before 28 March 2027, #1077/#1078, #591, #1082), #754, the full Codex
   review (about 40 allowances for the branch, about 5 for the core), then the merge to main.
3. The tracker is the record: milestones 19 (Pilot install), 20 (Release), 21 (After release). Order within Release:
   rehearsal follow-ups (#1143-#1150, #1157-#1162), dated work, money and erasure limits (#1097-#1108, #1121-#1130),
   then the rest.

## In flight

Nothing.

## GitHub records

Plan board: <https://github.com/orgs/MWBMPartners/projects/16> (#1132 can be closed once the owner has seen it). Wiki
(Home, Roadmap): last pushed 17 November, commit `acdfb56`; it does not yet mention automatic releases.

## Housekeeping needing the owner's approval

Leftover builder branches and worktrees (39 worktrees listed on 4 December). On 17 November, 37 were kept because they
hold commits not found in `claude/alpha-wip`. Removal needs reviewed candidates and approval.

## Working pattern

Opus plans and checks, Sonnet/Haiku build (D-202). Run database self-tests one at a time, each on its own database and
port; re-run a red one alone before calling it a fault. Runner row format: `name|script|database|env` (leave env empty,
not `-`). `check_outside_hosts_named.py --self-test` takes about five minutes. Never wait with `pgrep -f`; use
`tools/watchdog.sh`.

## Standing facts

- A new script in `tools/audit-checks/` is not wired until `pr-security.yml` names it.
- Six workflows have never run on GitHub, and two cannot until the merge (#754); `pr-security.yml` is registered.
- A workflow script carrying a `${{ ... }}` is capped at 21,000 characters (#745).
- MySQL 8.0 and MariaDB 10.6 stay accepted with a warning (D-019, D-038).
- Do not turn `php-static-analysis.yml` into a matrix.
