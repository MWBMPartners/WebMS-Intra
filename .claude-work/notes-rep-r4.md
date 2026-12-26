# Package R-4 (attendance report PDF), 22 December 2026

Built: `web/_core/AttendanceCharts.php` (bars, lines, areas, stacked, pie, doughnut as SVG shapes; words as HTML over them; `foldTail()`),
`web/_core/AttendanceReportPdf.php` (HTML for a format + `makeBytes()`: charts-off retry, no `Pdf::create`), `web/_apps/attendance/report/pdf.php`,
`tools/attendance-report-pdf-selftest.php` (134 checks; wired in run-all-selftests.sh (port 9151, also uses 9152) and portal-selftests.yml, which now also installs poppler-utils and adds `gd` to that job).

For R-3 (links): `attendance/report/pdf?format=<ready-made key | own number>` plus the page's own choices (from, to, group, split, who, compare, compareFrom, compareTo; old year/month works).
Only `format=as-screen` (off until switched on) reads `chart=<bar|line|area|stacked|pie|doughnut>` and `hide[]=<series name>`.
A bad choice is a 400 page in words, an unknown/off/other-organisation format a 404 page, no permission the plain 404.

Measured differences from the plan:
- Arcs DID draw in dompdf 3.1.5 here when the path was a filled wedge (1312 pixels vs 1256 expected); only an outline-only arc is a "faint line". Polygons are still used (no dependence on it). The test plants the outline form and a wedge-with-arc form (the second caught structurally: no `<path`).
- Words inside an SVG came out right in one chart context and as "?ód?" in another, so the "no words in the picture" guard is structural (no `<text`), not a rendered-letters check.
- `counter(pages)` is not supported: the footer says "Page N" only.
- pdftotext reads div-tables in a jumbled order unless `-layout` is used.

Decisions: "Last 12 months" = the calendar months from a year ago up to this one, ending today; a section chart kind that cannot be drawn (pie with a comparison, stacked with nothing split) is drawn as bars and says so;
several years + month = one line for each year (up to 8, else the plain series); a tree whose self-check fails shows each row's own figure and a warning; the headcount list ceiling 600 is checked before drawing.
Logo: only a PNG/JPEG under /assets/ read from disk (uploaded logos are not used; none of the ready-made formats switch it on).
Not run: real PDF in greyscale/paper by eye (looked at charts as pictures only); migration harness; the CI step is unproven on GitHub. Codex has not reviewed this.
