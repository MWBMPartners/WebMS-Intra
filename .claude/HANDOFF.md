# Handoff — 23 December 2026

## Where things are
- Branch `feat/settings-delegation` (PR #1244 into `alpha`; `web/_core/version.php` still says 1.5.0 and must NOT be raised by hand — the update that carries this work is named 1.6.0, D-287). Tip before the docs sweep: `2f89f93`. Nothing on this branch has been through Codex, a real-browser run on the finished pages, or the five-engine migration harness.
- **Built for the 1.6.0 update:** stay signed in (D-286, D-289), public holidays (D-288, D-290) with Suggest my nation, UK government services and GOV.UK pages in Documents (D-291, D-292), denominations (D-294, D-295), attendance classes, short codes and reports (D-295 to D-297), linked files (D-253, D-254). `RELEASE-NOTES.md` "Unreleased" is one grouped update.
- **Waits on Gate 0 (network hosts for this session):** the Adventist organisation list (D-293) and the Catholic calendar are NOT built; nothing real from GOV.UK, Ordnance Survey or OpenHolidays was ever called, so every UK/holiday claim is "tested on hand-made answers". The OpenHolidays terms still have to be read before release.
- **Regression run of 22-23 December** (MariaDB 10.11, PHP 8.3, root): `.claude-work/regression-run-2026-12-22.md` — every red is explained there; no fault in our code was found by it.

## Next, in this order
1. Gate 0: when the hosts are allowed, build the two waiting features; somebody saves one real answer per UK service into `tools/fixtures/ukgov/` and reads the terms.
2. On a machine with MySQL 8.0/8.4, PHP 8.4+, Docker, rclone and php-cgi: run `tools/run-all-selftests.sh` and the `e2e-migrations` workflow (migrations 513 to 516 were not replayed there). The report lists which tests could only be judged there.
3. Name the new self-tests in a workflow (the report lists the ones no workflow names), then `gh pr ready 1244`, squash-merge with `--match-head-commit`; build the pilot zip as a **live**-channel package (`bash tools/package/build.sh <commit> live <empty-dir>`).
4. Open from earlier work: #1241, #1243, #1245, #1246 (high), #1195, #1194, #1224, #1226, #1227, deploy alignment #1230. Next free decision number: D-298.

## Worth knowing
- The zip's web folder is `public_html`, private folders beside it (D-244). Every update zip takes a new version number (D-248).
- A Codex catch-up review is owed for the whole branch.
