# Package R-5 (attendance report format designer), 22 December 2026

Built: `web/_apps/attendance/report/formats.php` (list + editor, no JavaScript on it), `formats-save.php` (one POST address for
toggle-built-in, toggle-own, copy, edit/save with section buttons, restore, delete, discard-draft),
`tools/attendance-report-formats-selftest.php` (152 checks, real HTTP, 9 planted faults each proved red then restored byte for byte),
wired in `tools/run-all-selftests.sh` (port 9186) and `portal-selftests.yml`.

Decisions within the brief:
- Gate is `App::isAdmin()` (organisation's administrators), NOT `mayViewTotals()`; signed out goes to sign-in, everybody else gets 404 (same body as a made-up address, test A/H).
- Section add/move/remove are submit buttons (`op`) that keep the typed values as a draft in the person's SESSION (`attendance_format_draft`), redrawn by the page; nothing hits the database until Save.
  Save is the first button in the form so Enter saves.
- A stale save is refused with the typed values kept; the form then carries the stored version so a deliberate second save replaces theirs (theirs stays in history).
- Over-long name/title/heading refused in the handler (the class only cuts them); intro over 500 is refused by the class.
- Delete needs a "Really delete" tick (no JavaScript, so no confirm box).
- Logo: no checkbox (no safe helper confirmed); the stored `logo` value is carried through unchanged. R-4 decides what it does with it.
- Activity types: AttendanceReportFormatSwitched / Created / Saved / Restored / Deleted, description = numbers and fixed words only.
Not done: "Try it" (needs the PDF, R-4); links from report.php (R-3). Ran alone only on MariaDB 10.11.
