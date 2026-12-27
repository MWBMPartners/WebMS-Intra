# Package R-1 (attendance report figures and storage), 22 December 2026

Built: migration 510 (+ full_schema.sql tail block), `web/_core/AttendanceReport.php` (choices(), figures(), change()),
`web/_core/AttendanceReportFormats.php` (six ready-made formats + headcount list + "as on screen" off by default;
validate / saveOwn with row lock and version check / useVersionAgain / limits 50 formats, 20 versions),
`web/_core/data/attendance-report-format.schema.json`, catalogue / GdprEraser / AccountMerge / DataKinds entries (only `updatedByID`),
`tools/attendance-report-figures-selftest.php` (129 checks, 18 plants), wired in run-all + portal-selftests.yml.

Decisions within the brief:
- Group `year` exists in the class for the "Several years" format only; the page need not offer it.
- "Without teachers and parents" leaves those LINES out but the record still counts (it happened).
- Parent rows: "X, not by class" row appears only when X has its own figures AND children are shown.
- Self-check compares headcount only (records legitimately may not add: one session under two roots in bad data).
- Over-range requests fall back to this year / months with a message and `refused` = true (never silent).
- Headcount-list section exists as a format section only; its 600-line ceiling belongs to the PDF package.

Not done (other packages): report.php, Chart.js, PDF classes, csv/pdf/formats pages. The five routes are seeded but their target
files do not exist yet (check_route_targets.py reports them, exit 0): merge R-3/R-4/R-5 before release.
Limits: gdpr-eraser self-test cannot run on this MariaDB (performance_schema.data_lock_waits); gdpr-coverage, account-merge, data-copy pass.
Migration harness on five engines not run (no docker); migration replay tested twice on MariaDB 10.11 only (F03).
