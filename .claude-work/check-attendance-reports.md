# Independent check: attendance work of 22 December 2026 (D-295 to D-297)

**Verdict: NOT READY.** The figures, access rules, organisation separation, Notes privacy and migrations are sound.
What fails is the PDF control and "As on screen", the comparison tables, and one browser test that is red.

Checked: `9896c8a` (reports code unchanged since `3564237`). While I worked, somebody had UNCOMMITTED fixes in the
working tree (`report.php`, `report/pdf.php`, `report/formats.php`, `attendance-report.js`, the help page). I tested a
copy of those too; each finding says which state it is in. Codex has not reviewed this. I changed no code.

## Real harm / broken feature

**1. The PDF button gives a report for the wrong dates. FIXED in the working tree, not committed.**
`web/_apps/attendance/report.php:204` (committed) links to `/attendance/report/pdf` with no `format`; `pdf.php:93`
then uses "Monthly summary", which always covers last month. Measured over HTTP: page showing 1 March to 31 May 2019,
button downloaded `attendance-report-2026-11-01-to-2026-11-30.pdf`. With "Monthly summary" switched off the button
gives 404. The uncommitted `useDates=1` cures it: the same request now prints 1 March to 31 May 2019.

**2. No page let anybody choose a report format. FIXED in the working tree, not committed.**
At `9896c8a` ready-made and own formats could be reached only by typing an address, although D-297 promises them. The
uncommitted list beside "Download PDF" and the "Try it" links cure it.

**3. "As on screen" is not what is on the screen. STILL BROKEN in the working tree.**
Asked with group=week, split=type, chart=stacked, compare=last-year, the PDF came back grouped by MONTH, not split, no
comparison, and said "Shown as bars because the figures are not split into parts" although the page was split. Causes:
- `web/_core/AttendanceReportPdf.php:112` `sectionChoices()` uses the format section's own group/split/compare and
  never the page's.
- Hidden parts: `attendance-report.js:245` sends KEYS (`type:12`), but `AttendanceReportPdf.php:460` compares NAMES.
  Sending the key of a type changed nothing in the PDF's words. The new `hide[]` form changes the spelling only.
- `attendance-report.js` legend click (line 226) calls `applyHidden()` but not `markType()`, so the link/form is not
  updated until the chart is next redrawn (by reading).
- The tests miss it: the PDF test sends `hide[]=Headcount` by hand (a name the page never sends) and the new browser
  check C7c only checks that NO hide field exists when nothing is hidden.
Fix: for this one format take group, split and compare from the page; match hidden parts by key; add a test that
takes the real form's fields to the real PDF address.

**4. Comparing two periods silently leaves out a type that only the EARLIER period had. STILL THERE.**
The page's by-type table and tree (`report.php`, loops over `$main['tree']`, lines 412 and 775 of the working copy) and
the spreadsheet (`report/csv.php:75`) list only types with records in the main period. Measured: a type with 500 people
in the 2018 period and none in 2019. The page card says "Earlier: 500", the chart shows it, but its name is nowhere in
the page's tables, nor in the CSV, whose "Earlier headcount" column adds up to 0. A service that stopped is
exactly what somebody comparing two years looks for. The PDF comparison section does include it. If the main period has
no records at all, the page says "No attendance records in these dates" beside "Earlier: 500".
Fix: loop over `comparison['tree']` when comparing. No test covers this.

**5. A committed browser test is red, and it is wired as a workflow step.**
`tools/attendance-label-browser-selftest.mjs`: 9 passed, 6 failed (A3, A5, A6, B1, C1, Z). The "Other needs Notes"
commit (`94f8eeb`) added `typeSelect.addEventListener` at `web/_apps/attendance/record.php:551`; the test's made-up page
has no service type box, so the whole script stops. The REAL page has the box, so people are not affected, but the
"Total" label has had no working test since, and `pr-security.yml:1747` runs it. Fix the fixture (add the type box, the
Notes box and the hint).

## Wording that is untrue

**6. Help page (uncommitted text), `web/_apps/help/attendance.php:155-157`:** the PDF "covers the dates, grouping and
comparison you have on the page, whichever format you pick". Only the DATES are true. Grouping is always the format's
own; "Two periods side by side" uses its own "previous period" unless the page's comparison is a custom one, so a page
comparing with last year gives a different comparison (by reading, `sectionChoices()`). Line 184 says "As on screen"
makes a PDF of the hidden series you have; see finding 3.

**7.** With `useDates`, "Monthly summary" over three months still prints the heading "The month in figures".

**8.** "Several years" offers up to 10 years, but over 8 years its section "By month, a line for each year" is ONE plain
line (`AttendanceReportPdf.php:454`; measured with 2010 to 2019).

**9.** `needsClasses` (`AttendanceReportFormats.php:119`) says "By class and age group" is offered only where there are
classes. It only prints a note on the formats page; the new list offers the format to everybody.

## Small

10. The unfinished-format draft in the session (`report/formats.php:110`) has no organisation in it, so a person who
    administers two organisations sees A's half-typed new format in B's "new format" form. Their own words; saves nothing.
11. The format editor has no logo tick box although the stored format has one.
12. "Headcount by group" now joins labels exactly as typed; the old page let the database join "Adults" and "adults".
    Totals are the same, there may just be two rows.
13. For the next package, not harm today: saving an edited record (`record/save.php:363`) and `api/update.php:230` delete
    and rewrite the count lines WITHOUT `classTypeID` or `who`. Nothing writes those yet; once something does, any edit
    loses them. Likewise `AttendanceClasses::judgeLines()/judgeType()` are not called by any page yet.

## What I tested and found right

- **Totals:** 129 checks of `attendance-report-figures`, plus my plants: nested types, class lines on one record, loops,
  a parent in another organisation, switched-off types, deleted records. No double count and no missed record found.
- **Access:** page, PDF and CSV give an ordinary member the ordinary 404; format pages are administrators only, POST with
  a form token. Another organisation's format, type or figure is not reachable.
- **Notes:** in no report, CSV or PDF; the PDF test's marker words catch it. Titles and labels escaped; CSV cells go
  through the shared formula guard. No outside address in the page or the PDF.
- **"Other" needs Notes:** enforced on the page, API create and API update.
- **Migrations 508, 509, 510:** ran twice on a database built from the install script before 508, with real records. Records,
  counts and types unchanged; second run identical; columns, addresses, settings and migration marks equal to a fresh
  install (MariaDB 10.11 only; MySQL not run here).
- **Erasure, merge, catalogue:** `gdpr-coverage` 118 passed, `account-merge` 303 passed.

## Test runs (fresh database each, PHP 8.3, MariaDB 10.11)

| Test | `3564237` | working tree copy |
|---|---|---|
| attendance-report-figures | 129 passed | same code |
| attendance-report (page) | 128 passed | 132 passed |
| attendance-report-pdf | 134 passed | 140 passed |
| attendance-report-formats | 152 passed | 154 passed |
| attendance-classes / short-codes / record | 112 / 45 / 88 passed | same code |
| attendance-report-browser / chartjs-browser | 42 / 7 passed | 44 / not run |
| **attendance-label-browser** | **6 of 15 FAILED** | same code |
| help-pages, capabilities, attendance-access | not run | passed (404 capabilities, 41 access) |
| cdn-sri | not run | could not download 13 files (no internet here): proves nothing |

All audit scripts exited 0 at `3564237`. `check_route_targets.py` then reported `help/attendance` pointing at a missing
file WHILE exiting 0; `9896c8a` added the file and it now reports none missing. Ten of the scripts were run again on the
working tree copy and passed.

## Faults I planted (scratch copy; every one undone)

| Planted fault | Caught by |
|---|---|
| Child counted twice in its parent | figures, 6 red |
| A record with ten lines counted ten times | figures, 3 red |
| Deleted records counted | figures, 18 red |
| Types read from every organisation | figures, 3 red |
| Format read without its organisation | figures 2, PDF 1, formats 5 red |
| Format VERSIONS read without the organisation | figures 1 red; the page test stayed GREEN |
| Notes put in the PDF headcount list | PDF, 7 red |
| PDF tree uses a type's own figures, not everything under it | PDF, 2 red |
| Form token check removed from formats-save | formats, 2 red |
| CSV access check switched off | page test, 5 red |
| Chart data written without safe escaping | page test, 8 red |
| API update no longer asks for Notes on "Other" | record, 2 red |
| 509 refills an age group somebody cleared | classes, 1 red |

Not caught by any test: findings 1 and 2 (before the uncommitted tests), 3 and 4, which exist in the real code.

## To be READY

Commit the PDF control fixes; fix 3, 4 and 5; correct sentence 6. The rest can be issues.
