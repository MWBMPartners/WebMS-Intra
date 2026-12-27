# Package R-3 (attendance report page, spreadsheet) notes, 22 December 2026

Built: `web/_apps/attendance/report.php` (rewritten), `web/public_html/assets/js/attendance-report.js`,
`web/_apps/attendance/report/csv.php`, `AnonymousCheckins::summaryForRange()` (summaryForSite unchanged in behaviour,
both now share `summarise()`), `tools/attendance-report-selftest.php` (128 checks incl. 12 planted faults, real HTTP),
`tools/attendance-report-browser-selftest.mjs` (42 checks, real Chrome). Wired: run-all-selftests.sh, portal-selftests.yml, pr-security.yml.

Decisions within the brief:
- Links to PDF / CSV / formats are always drawn (routes are seeded; the three packages merge together). The PDF button reads
  "Print report" when `Pdf::isInstalled()` is false. Formats link only for `App::isAdmin()`.
- JS adds `chart=<type>` and `hide=<keys>` to links marked `data-chart-link` (the "As on screen" contract for R-4; R-4 may ignore them).
- Stacked is NOT offered when grouping by service type (the figures hold no per-type-by-part numbers); plan 3.1 said "when split".
- Colour = rank of the type in the administrator's order mod 8; "Other (n types)" and not-by-class are neutral grey.
- Class / age / who choices appear only where the organisation has them (a chosen one is always kept in the list).
- CSV: `Row kind` = "total with everything under it" for type rows, "directly" for the ", not by class" rows. A negative change
  becomes `'-3` through CsvExporter's formula guard (a text cell); accepted rather than weakening the guard.
- Anonymous section follows the chosen dates (range) and lists months only when more than one; never in chart/CSV.
Browser test drives a fixture built from the REAL script and REAL Chart.js (the signed-in page needs a database); S1-S3 pin that the
page writes the same data-block keys. Not run: migration harness / five engines (no docker). Another agent's uncommitted edit to
tools/chartjs-browser-selftest.mjs was left alone.
