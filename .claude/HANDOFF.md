# Handoff — 22 December 2026

## Where things are
- Branch `feat/settings-delegation` (PR #1244 into `alpha`, version 1.5.0). Nothing from this branch has been through Codex, a real-browser run on the finished pages, or the five-engine migration harness.
- **UK government services (D-291, D-292) are built in four packages U1 to U4** (library, class and page, a GOV.UK page in Documents, words). Guide: `/help/uk-services`; record: DEV_NOTES.md, "UK government services". **Never tried against the real services** (Gate 0 open); a check round on U1/U2 was fixing findings when U4 landed.
- **Attendance reports (D-296, D-297, #1270)** are built (R-1 to R-6); **Stay signed in (D-286, D-289)** and **Linked files (D-253, D-254)** are built.

## Next, in this order
1. Gate 0 for the UK services: somebody with network access saves one real answer per service into `tools/fixtures/ukgov/` and reads the terms.
2. Run `tools/run-all-selftests.sh` and the `e2e-migrations` workflow on every engine before building the zip (migrations 514 to 516 were not replayed there).
3. When every check on #1244 is green: `gh pr ready 1244`, squash-merge with `--match-head-commit`. Build the pilot zip as a **live**-channel package (`bash tools/package/build.sh <commit> live <empty-dir>`).
4. Open from earlier work: #1241, #1243, #1245, #1246 (high), #1195, #1194, #1224, #1226, #1227, deploy alignment #1230.

## Worth knowing
- The zip's web folder is `public_html`, private folders beside it (D-244). Every update zip takes a new version number (D-248).
- A Codex catch-up review is owed for the whole branch.
