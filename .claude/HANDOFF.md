# Handoff — 22 December 2026

## Where things are
- Branch `feat/settings-delegation` (PR #1244 into `alpha`, version 1.5.0). Nothing from this branch has been through Codex, a real-browser run on the finished pages, or the five-engine migration harness.
- **Attendance reports (D-296, D-297, issue #1270) are built in six packages R-1 to R-6** (figures and storage, local Chart.js, the page and spreadsheet, the PDF, the format designer, words and wiring). Record: DEV_NOTES.md, "Attendance reports: charts, PDF and report formats"; help page `/help/attendance`.
- **Stay signed in (D-286, D-289)** is built (P1-P4). **Linked files (D-253, D-254)** is built.

## Next, in this order
1. Follow-up for the reports (not yet an issue): the page's PDF button always makes the Monthly summary for last month, and nothing on the page chooses another format; the formats page has no "Try it". Decide: a format picker beside the button, and let the page's own dates win for formats set to "as asked".
2. Run `tools/run-all-selftests.sh` and the `e2e-migrations` workflow with a database on every engine before building the zip (migration 510 was only replayed on MariaDB 10.11).
3. When every check on #1244 is green: `gh pr ready 1244`, squash-merge with `--match-head-commit`. Alpha PRs stay draft until green. Build the pilot zip as a **live**-channel package (`bash tools/package/build.sh <commit> live <empty-dir>`).
4. Open from earlier work: #1241, #1243, #1245, #1246 (high), #1195, #1194, #1224, #1226, #1227, deploy alignment #1230.

## Worth knowing
- The zip's web folder is `public_html`, private folders beside it (D-244). Every update zip takes a new version number (D-248).
- A Codex catch-up review is owed for the whole branch.
