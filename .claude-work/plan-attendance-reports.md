# Plan: attendance reports with graphs, PDF reports and nested service types (D-297)

**Status: plan only, nothing built.** Written 22 December 2026 against `3f233f9` on `feat/settings-delegation`.
Builds on D-295 (classes), D-296 (short codes) and D-106 (who may see the totals). Read with
`.claude-work/plan-denominations.md` part B, which this plan changes in the places listed in section 1.

**The shape in five lines.** One class works out every figure, once, for the page, the PDF and the spreadsheet. Chart.js draws on
the page from a copy inside the portal. In a PDF, a small drawing class makes the shapes and dompdf writes the words over them. No PDF
is stored. Administrators can add their own report formats with a small form, not with the existing report builder.

**What was tried for this plan, and what was not.** dompdf 3.1.5 was downloaded into a scratch folder and Chart.js 4.6.3 fetched from npm,
and both were run. That was on PHP 8.3.6 (`php -v`), while the portal needs 8.4. No page of the portal was run and no self-test was run.
The issue search was limited to a few words and found no existing issue for this work: raise one before building.

## 1. What is there today

| Fact | How it was established |
|---|---|
| The report takes `year` and `month` only; `month` is not checked beyond "more than 0" | read `web/_apps/attendance/report.php` |
| "By Service Type" groups by each session's own type, flat, no parent | same file, `GROUP BY st.serviceTypeID` |
| A type may already sit three levels deep: saving accepts any own type as parent; the form offers top-level ones only | `attendance/manage/save.php`, `manage/index.php` |
| `AttendanceRules::typeMap()`, `typeLabel()`, `typeFullPath()` walk ancestors safely, up to 6 levels, and stop at a loop | read `web/_core/AttendanceRules.php` |
| **Chart.js is already used, from an outside host** (4.4.4, jsdelivr, no copy of ours) by the report builder's run page | `Asset.php` `chartJs()`; `grep -rn -i chartjs web` |
| React and Swagger UI are committed under `public_html/assets/vendor/`; `web/_libraries/` (dompdf) is never committed | `ls`; `.gitignore` |
| A package may hold `.js` in the web folder, but a `.txt` only beside the noticeboard's fonts, and never a `.map` | `ALLOWED_KINDS` and the deny list in `tools/package/check-package.py` |
| `Pdf::renderBytes()` makes a PDF and stores nothing; the year planner and the notice PDF use it | `grep -rn "Pdf::renderBytes" web` |
| `gd` is **not** something the installer requires; it requires mysqli, sodium, json and mbstring | the checks list in `web/_install/index.php` |
| `export.php` carries Notes, and its comment promises its columns stay the same | read it |
| **`AttendanceRules::listingEvent()` returns the Notes** for the "Other" type | read it. This is the likeliest way for Notes to reach a PDF |
| The denominational and builder reports use each record's own type | `ReportRegistry.php`, `denominational.php` |

**Changes to the denominations plan, so nothing is built twice**
- Its `attendance/report/classes` page and `attendance/export/classes` are **dropped**. Classes, age groups and "who" become choices
  on this one report, with this one spreadsheet. M1 there loses those two routes; B-4 there keeps only the list filter in `attendance/index.php`.
- Its `judgeType()` rule "the parent must itself be top level" must go: D-296 and D-297 both speak of grandparents. Allow three
  levels. A "class" there must mean any type under the session's type, not only a direct child.
- It says saving does not check a parent's organisation. That was true when written; it is checked now (`manage/save.php`).
- Its rule "existing `report.php` cards do not change" is replaced by D-297. The **numbers** must still not change (test 1).
- Its rules for each line's class, the "recorded both ways" warning, averages per date and the "Without teachers and parents" note **stand**, and are used here.

**Order:** B-1 (data and `AttendanceClasses`) first, then this work. Building this first would mean writing the figures class twice.

## 2. The figures: `web/_core/AttendanceReport.php`

The ONE place an attendance report figure is worked out. It takes a checked request and returns plain arrays; it prints nothing,
reads no `$_GET`, and knows no Notes. **`notes` must not appear in any of its SQL.**

**2.1 Choices** (`AttendanceReport::choices(array $get, string $today)`, which returns choices and problems, as `YearPlanner::options()` does)
- `from`, `to`: real calendar days, checked as text with `checkdate()`. An array, a bad date, or `from` after `to` gives a message and this year.
- Shortcuts are links: this month, last month, this year, last year, last 12 months, and a year-and-month picker.
- **Old addresses keep working:** `?year=2026&month=5` becomes 1 to 31 May. `month=99` becomes the whole year, with no warning in the error log.
- `group`: `month`, `week` or `type`. `split`: none, service type, class, age group. `who`: everyone, or without teachers and parents.
- `compare`: none, the period before, the same dates last year, or two dates of their own.
- Class, age group and `who` are offered only where the organisation has classes, age groups or split lines.
- **Fixed ceilings, in code:** 10 years for a range; 106 weeks when grouping by week. Over that, refuse in words and suggest months. Never shorten silently.
- `sessionDate` is a plain day, so no time zone is applied to it. Only "today" uses one: `I18n::wallClockNow()` on `Site::timezone()`. Never `date('Y')`,
  as now. Day arithmetic is done in UTC. Print a day with `I18n::formatClockDateTime()`, not `formatDate()`, which goes through a moment.
- **A week is Monday to Sunday**, named by its Monday ("Week of 5 Jan 2026"), so a Sabbath and the Sunday after it stay together. There is no portal
  setting for this. A first or last week cut by the range is marked "part week"; likewise a part month.

**2.2 One read, then add up in PHP.** One statement returns each session in range with its count lines (`LEFT JOIN`, `siteID = ?`, `isDeleted = 0`): session
number, day, type, headcount, group label, class and who. Ten years at ten sessions a week is about 5,200 sessions, which is fine.

**2.3 How nothing is counted twice.** Two different things are being added, and they behave differently:
- **Headcount** is added **by line**. Each line belongs to exactly one place in the tree: its class if it has one, else the session's own type.
- **Records are counted as a set of session numbers, never by adding the rows below.** With "one session, a count for each class" (D-295) one record
  appears under ten classes. Adding ten rows would say ten records. A parent's figure is the number of *different* sessions beneath it.
- The same goes for dates: the number of *different* days.

**2.4 The tree** (`tree()`): each node has its own figures ("directly") and its total ("with everything under it").
- Children sit under their parent in the administrator's order; switched-off types show if they have figures.
- A parent with its own records *and* children gets one extra row, "Sabbath School, not by class", so the rows below always add up to the parent.
- A type whose parent is missing, in a loop, or belongs to another organisation is shown at the top level, never dropped.
  A session whose type cannot be read goes under "Type not found".
- **Self-check:** the top rows must add up to the plain total. If not, the page shows a warning instead of a wrong subtotal, and logs numbers only.
- Columns: type, records, dates, headcount, average per record, **average per date**. Per record is misleading for a parent (ten class records on
  one Sabbath), so say what each means under the table. The existing "Avg per Session" card keeps its present meaning.

**2.5 Comparing.** Periods line up by position (first month with first month), and both dates are printed. Change is shown as a number and a percentage;
where the earlier figure is 0 it says "no earlier figure", not a percentage. 29 February a year earlier is 28 February. If lengths differ, say so.

**2.6 "By Headcount Group"** stays, as a table. Its labels are typed words. Add one sentence: "Total" means the record had no breakdown, so it is not a group beside "Adults".

## 3. The page (`web/_apps/attendance/report.php`)

Top to bottom: title and buttons; one row of choices; cards; **one main chart with its own table under it**; the service type tree; headcount groups; the
anonymous section. The gate at the top (`mayViewTotals()`, else the same 404) is not touched.

**3.1 Chart types offered**, and why one may be greyed out (the reason is printed, not only greyed)
| | Bar | Line | Area | Stacked | Pie, doughnut |
|---|---|---|---|---|---|
| By month or week | yes | yes | yes | when split | when split: shares of the whole period |
| By service type | yes | no | no | when split | yes |
| Comparing | yes | yes (not by type) | no | no | no |

- A stacked, pie or doughnut chart only ever uses rows that sit **beside** each other, never a parent with its own children.
- Up to seven parts keep their own colour; the rest become "Other (n types)" in the chart only. The table always shows every one.
- A colour belongs to a type by the administrator's order, not by size, so changing the dates does not repaint it.
- Colours: `#257de0 #f47230 #00b894 #f2a600 #ee7fac #008a17 #6a4ce2 #ec4647`. All eight, and the dark set, were put through a colour-blindness checker and passed; four of
  the light ones are pale against white, so the figures must also be in words (the table) and slices need a gap between them. Dark mode has its own set:
  `#338ced #e76624 #00a888 #d28e05 #e24d8b #0aac23 #9887ef #eb6263`.

**3.2 Chart.js: exact copy**
- **4.6.3**, the current release (6 December 2026), MIT licence. File `dist/chart.umd.min.js`, 222,343 bytes, about 75 KB when compressed.
  SHA-256 `aa7281a46b2bee72d57d87f710ff7d4e085b6c44681b0eb79556dd2513c96ea8`. `npm audit` reported nothing.
- **Committed**, like React and Swagger UI, not fetched by a script: `assets/vendor/chartjs/chart-4.6.3.umd.min.js`, unchanged, plus `chartjs-LICENSE.txt`.
  The two addresses in it (`chartjs.org`, `github.com`) are in its header comment. It has no `eval`.
- **Tried in Chrome 158** with a strict page rule (scripts only from ourselves and with the nonce, no styles allowed): it drew. The browser's one complaint was
  about my test page's own `style=` attribute. So the page rule (CSP) needs **no** change.
- `Asset::chartJs()` changes to the local copy only, with a fingerprint on the tag, and **the report builder's run page moves to it too**. That removes one use of
  an outside host. The comment there saying no small build exists is out of date and goes. No other page changes.
- `check-package.py`: allow `.txt` at that one exact file, with the reason. `check_outside_hosts_named.py`: a `WHOLE_FILES` line for the script (and the licence
  if the check asks), and **one fewer** jsdelivr use in `Asset.php`'s count. The privacy pages still name jsdelivr, because Bootstrap uses it.
- Add the file's checksum to a test, so an edited copy fails. Write "how to update Chart.js" in `DEV_NOTES.md`, beside Swagger UI's.

**3.3 The script:** `assets/js/attendance-report.js`, its own file, loaded only here.
- Figures come from a `<script type="application/json">` block written by PHP with `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`; type names are typed by people.
  Labels, month names and number formats are made in PHP, so words live in one place. The script only ever uses `textContent`.
- Changing the **chart type**, or a series on or off, happens at once. Changing dates or grouping is an ordinary page load, so the address can be bookmarked.
- **Remembering:** the chart type only, in the browser's own storage, for this organisation, checked against the list when read. Dates are not remembered.
  Not FormKeep: that is for unsaved typing (`portal-form-keep.js`). Say "remembered on this device".
- Follows light and dark when the theme button is pressed.

**3.4 Everybody can read it**
- **The table is drawn by PHP, always**, under a heading, linked from the chart. With no JavaScript, or if Chart.js fails, the chart box shows one sentence and the table is all there.
- The canvas has `role="img"` and a one-sentence summary written by PHP (total, highest and lowest period).
- The legend is real buttons with `aria-pressed`, not Chart.js's drawn legend, which a keyboard cannot reach. Turning one off never changes the table or totals; say so.
- Left and right arrows on the chart move the marker, and the figure is read out through a polite live region. No animation when the person asks for less movement.
- Use `portal-data-list` for the tables, as the house rules say. The tree's level is in words for a screen reader ("inside Sabbath School"), not indent alone.

**3.5 The anonymous section** keeps its own permission and its warning that the two are counted differently. It must follow the new dates, so
`AnonymousCheckins::summaryForSite()` gains a from-and-to form and the year-and-month form calls it. **It is never in the chart, the PDF or the spreadsheet.**

**3.6 Wording.** Attendance pages do not use the translation system today (`grep -rn "I18n::t(" web/_apps/attendance` finds none). Do not start here; use
`I18n::formatNumber()` and keep every sentence for the chart in PHP.

## 4. PDF reports

**4.1 How the charts are drawn.** `web/_core/AttendanceCharts.php` draws the shapes as SVG (a text format for drawings) and gives the words separately, as
ordinary HTML placed over them. Each part of that was tried:
- Bars, lines and shaded areas drew correctly, as sharp shapes and not a photograph, and **with `gd` switched off**.
- **Curved arcs did not draw** (`A` in a path gave a faint line). Pie and doughnut slices must be many-sided polygons, a point every 2 degrees. Those drew correctly.
- **Words inside the drawing lose letters:** "Łódź" came out as "?ód?", because the drawing part only knows the three basic PDF fonts. As HTML
  on top, in DejaVu Sans (which comes with dompdf), it was right. **Never put a `<text>` in the drawing.**
- Five charts over two pages took 0.1 seconds and 19 MB.
- It needs PHP's `xml` extension; without it dompdf stops with an error. So catch every error, make the PDF again **without** charts, and print
  "The charts could not be drawn on this server; the figures are complete." Never a half-made file.
- A picture made by `gd` also worked, and was rejected: `gd` is not a requirement here, and it would need a font file and look blurred when printed.

The same drawing is used by the print page (4.4), so there is one drawing class and not two. The colours are the light set.

**4.2 Ready-made formats** (six, in code, `AttendanceReportFormats::BUILT_IN`)
| Name | Dates | Holds |
|---|---|---|
| Monthly summary | a month | cards; by week, bar; the tree; against the month before |
| Year at a glance | a year | by month, line; against last year; the tree |
| Several years | up to 10 years | one bar a year (this grouping is used here only); by month, a line for each year |
| By service type | any | bar; the tree with subtotals |
| By class and age group | any | doughnut by age group; bar by class; the "not split" note. Offered only where classes exist |
| Two periods side by side | two ranges | bar pairs; a table with the change |

Plus **Headcount list**: a line for each record: day, service type with its codes, headcount. It is a section that any format can use, not a chart report.
And **As on screen**: the page's present choices, chart type and hidden series, sent in the address. **It starts switched off**, and an administrator switches it on (D-297: "configurable").

**4.3 What a PDF holds.** Organisation name, title, dates in full, "Made on" (the organisation's clock), page numbers, each chart **with its table beneath**, and the notes the
page shows ("recorded both ways", "part month"). Logo if wanted: only a PNG or JPEG of the organisation's own, read from disk; if it cannot be used, leave it out.
- **Notes never appear.** The class that works out figures never reads them. The headcount list must not call `listingEvent()`: an "Other" record says "Other". It shows no event name either.
- The "By Headcount Group" section can show typed words, and an anonymous check-in line carries its event's name there (`AnonymousCheckins::labelFor()`). The page shows
  that already to the same people, but a file travels. So no ready-made format includes it, and the form says this beside the choice.
- **At most 600 lines in a headcount list.** Tried: 600 rows took 1 second and 60 MB, 1,500 took 5.4 seconds and 139 MB, more than some hosts allow. Over that, refuse
  before starting, with the number, and point to the spreadsheet. `TimeLimit::atLeast(60)` first.

**4.4 The address** `attendance/report/pdf`, by GET, same gate and same 404 as the page. It changes nothing, so it needs no form token.
- Sent straight to the browser with `Cache-Control: private, no-store`. **No file is stored**, so nothing new for an erasure, a backup, or the part-file sweep to know about.
  Do not use `Pdf::create()`, and do not add to `Pdf::PART_FOLDERS`.
- If dompdf is missing, show the same report as a page to print, saying why, as the year planner does. Offer the button only if `Pdf::isInstalled()`; otherwise call it "Print".

## 5. Formats an administrator defines

**Not an extension of the report builder.** That builder turns one list of rows into one list of columns (`ReportRegistry`), has no tree, no counting of different sessions and no compare,
is for administrators only, and shows one chart of what is on the screen. Bending it would put the counting rule in a second place. What is copied is its way of
working: a saved choice of known words, checked again on every run, never any SQL.

**The form** (`attendance/report/formats`): a list of ready-made formats (each may be switched off), then the organisation's own, with "Copy this one" as the usual way to start.
A format has a name, title, short introduction (plain text, 500 letters), paper (A4 or Letter), portrait or landscape, logo or not, usual dates, and up to 12 sections. A
section is one of: cards, chart over time, chart by type, tree, classes, age groups, comparison, headcount groups, headcount list; with its heading, chart type and split.
- Sections are added, moved and removed by **ordinary buttons that work without JavaScript**. No dragging.
- "Try it" makes the PDF for last month from what is stored.
- Administrators of the organisation make and change formats; anybody who passes `mayViewTotals()` may use them. No new permission is needed.

**Two tables** (one migration, the next free number after B-1's; 508 is the newest today. Holidays, UK services and the Adventist list also want numbers, so read the folder on the day)
- `tblAttendanceReportFormats`: `formatID`, `siteID`, `builtInKey` (empty for the organisation's own), `formatName`, `definition` JSON, `versionNo`, `isActive`, `updatedByID`, `createdAt`, `updatedAt`.
  Unique on (`siteID`, `builtInKey`). That key stands aside where `builtInKey` is empty, which is **right** here: an organisation may have many of its own.
  A ready-made format has a row only once somebody switched it on or off, and its `definition` stays empty. This is also the switch for "As on screen", so no setting is added.
- `tblAttendanceReportFormatVersions`: `versionID`, `formatID` (deleted with the format), `versionNo`, `formatName`, `definition`, `updatedByID`, `createdAt`; unique on (`formatID`, `versionNo`).

Saving locks the format's row, refuses if `versionNo` is not the one the form was opened with ("somebody else changed this"), files the old version, then writes the new one.
"Use this version again" saves an old one as the newest. Keep the last 20. At most 50 formats for an organisation.
- `web/_core/data/attendance-report-format.schema.json` describes the saved shape, with a `description` on every property; the test checks every ready-made and saved format
  against it. A saved format that can no longer be read says so and is not used; it never breaks the list.
- Another organisation's format gives the same answer as one that does not exist.
- **People's data:** only `updatedByID`, unlinked on erasure like `tblReportDefinitions`. Needed in: `personal-data-catalogue.php`, `GdprEraser`, `AccountMerge::BY_TREATMENT`,
  `DataKinds`. Let `check_personal_data_coverage.py`, `check_account_merge_columns.py` and `gdpr-coverage-selftest.php` say whether the data copy needs more.
- Backups pick both tables up by themselves; an old backup without them restores to "no own formats".

## 6. Spreadsheets
- `attendance/export` **does not change**: same rows, same columns, still with Notes. The report page does not link to it as "this report".
- New `attendance/report/csv`: the tree for the chosen dates, through `CsvExporter` (which makes formulas harmless). Columns: level, full path, short label, **row kind**
  ("total with everything under it" or "directly"), records, dates, headcount, and the comparison when chosen. The row kind is there because adding a column of totals and parts
  together counts people twice. No Notes.
- The portal makes no Excel file for attendance today, only CSV, which Excel opens. No change.

## 7. API
**No attendance report address is added**, so `api-spec.json` does not change. The page's figures are written into the page. If one is wanted later it needs its own decision about API keys.

## 8. Packages (Sonnet builds, Opus checks)
"Beside" means the packages share no file. `full_schema.sql` belongs to R-1 alone. Routes merge together with the pages they name.

**R-1, figures and storage** (after B-1). New: the migration (two tables, five routes: `report/pdf`, `report/csv`, `report/formats`, `report/formats/save`, `help/attendance`
if B-6 has not added it); `web/_core/AttendanceReport.php`; `web/_core/AttendanceReportFormats.php`; the schema file; `tools/attendance-report-figures-selftest.php`.
Change: `full_schema.sql`; `personal-data-catalogue.php`; `GdprEraser.php`; `AccountMerge.php`; `DataKinds.php`.
**R-2, Chart.js** (beside R-1). New: the vendor file and licence. Change: `Asset.php`; `check-package.py`; `package-selftest.sh` if needed; `check_outside_hosts_named.py`;
`cdn-sri-selftest.php` if needed; `admin/reports/builder/run.php` (its comment, and a look at its chart in a browser, as it moves from 4.4.4).
**R-3, the page** (after R-1 and R-2). New: `assets/js/attendance-report.js`; `attendance/report/csv.php`; `tools/attendance-report-selftest.php`;
`tools/attendance-report-browser-selftest.mjs`. Change: `attendance/report.php`; `AnonymousCheckins.php`.
**R-4, PDF** (after R-1, beside R-3). New: `web/_core/AttendanceCharts.php`; `web/_core/AttendanceReportPdf.php`; `attendance/report/pdf.php`; `tools/attendance-report-pdf-selftest.php`.
**R-5, format designer** (after R-1, beside R-3 and R-4). New: `attendance/report/formats.php`, `formats-save.php`; `tools/attendance-report-formats-selftest.php`.
R-3 owns the links to R-4 and R-5, so those two leave `report.php` alone. A link may only be drawn once its page is there: merge the three together.
**R-6, last, one person.** `Capabilities.php` (the permission's description must mention charts, PDFs and the spreadsheet of totals); help page (`help/attendance.php`),
`help/calendar.php` and `help/reports.php` where they describe the report; `run-all-selftests.sh`; `portal-selftests.yml` and `pr-security.yml`; `RELEASE-NOTES.md`; `CHANGELOG.md`; `FEATURES.md`; `DEV_NOTES.md`;
`.claude/CLAUDE.md` with `.OpenAI/CONTEXT.md`; handoff; the issue.

**If time is short:** R-1 to R-4 make a complete feature with the ready-made formats. R-5 can follow, but D-297 promises it for 1.6.0.

## 9. Tests: a real database, real pages, real PDFs, then broken on purpose

**Figures and page (HTTP)**
1. **Nothing changed:** before building, save the figures `report.php` shows for a made-up year (deleted sessions, sessions with no counts, switched-off types). After, `?year=` gives the same.
2. A three-level tree with **different numbers in every row**, both ways of recording. Every parent equals its rows below plus "not by class"; the top rows equal the plain total, for headcount.
   One record with ten classes counts as **one** record and one date at the parent.
3. A type in a loop, one with a missing parent, and one whose parent is another organisation's: figures still shown, total still right.
4. Dates: 29 February; the 31st compared with a 30-day month; 1 January in a week that began in December; `from[]=x`; 31 February; `month=99`; a range too long. None leaves an error in `tblErrors`.
5. "This year" at half past midnight on 1 January for an organisation in Auckland, by giving `choices()` its "today".
6. Access: administrator, holder of the permission, plain member, another organisation's administrator, signed out; for the page, **PDF, spreadsheet, formats page and save**.
   The refusals must be the same 404 as a made-up address.
7. A type called `</script><img src=x onerror=…>` appears as those words everywhere, and `=1+1` in the spreadsheet is harmless.

**PDF** (dompdf really runs, as `tools/year-planner-selftest.php` does, with `SELFTEST_DOMPDF_DIR`)
8. Every ready-made format, both ways round, makes a PDF of the expected number of pages. **`pdftotext` must find the figures and "Łódź"**, and must **not** find a unique word put in Notes,
   for an ordinary record and an "Other" one. `year-planner-selftest.php` says dompdf's words cannot be read back; `pdftotext` read them here, so require it and refuse if it is missing.
9. Turn pages into pictures and check a pie slice's colour at a known point: a missing arc leaves white.
10. With `xml` off: a PDF without charts and with the sentence. With dompdf away: the print page. 601 lines: refused in words.
11. No new file anywhere under `_uploads` afterwards.

**Formats:** save, change, two people at once (the second is refused), use an old version again, the 21st version, the 51st format, a made-up section word, another organisation's number, "As on screen" off
and asked for by address (refused).

**Real browser** (`CHROME_PATH=/usr/bin/google-chrome CHROME_NO_SANDBOX=1`, built like `tools/attendance-label-browser-selftest.mjs`)
12. The real script and the real Chart.js under the portal's own page rule: chart types switch; a legend button hides a series and the table does not change; the choice survives a reload; a made-up stored word is ignored;
    arrow keys announce the right figure; dark mode redraws; pie is off when comparing.
13. **Every address the browser asks for is our own.** Record them all, rather than searching the page's text. JavaScript off: the table is complete.
14. The report builder's chart still draws.

**Planted faults, each caught by the test named:** add up children's records instead of counting different sessions (2); give a parent's row its children's headcount twice (2); drop a type with a missing parent (3);
join the count lines before counting sessions (1, 2); remove the `siteID` test (6); remove the gate from `pdf.php` alone, then `csv.php` alone (6); use `listingEvent()` in the headcount list (8);
draw slices with arcs (9); put words inside the drawing (8, "Łódź"); point `chartJs()` back at jsdelivr (13); change one letter in the vendor file (checksum); use `Pdf::create()` (11).

**Also run:** `attendance-access`, `attendance-record`, `attendance-short-codes`, `attendance-walkins`, `anon-checkins`, `access-pages` (alone), `report-builder`, `backup-restore`, `gdpr-coverage`, `gdpr-eraser`,
`account-merge`, `capabilities`, `data-copy`, `cdn-sri`, `package-selftest.sh`, every audit check, and the migration harness on all five engines.

## 10. Risks
- **Records added instead of counted once** (2.3). It looks right until somebody uses "one session, a count for each class".
- **Notes reaching a file** through the "Other" type (1, 4.3).
- **A PDF that looks finished but is not:** missing arcs and lost letters gave no error at all. Only looking at the output found them.
- R-3 and B-4 both touch attendance reporting: B-4 must be cut down as section 1 says **before** either starts.

## 11. Brief for the independent check (a fresh Opus agent that built none of it)
Protected arm: reported totals, access and stored data (three rounds until the first install, D-204). Do not read the builders' notes first.
1. For the same dates, do the page, PDF, spreadsheet and a query you write yourself agree, to the last person? Try both ways of recording on one date.
2. Can one session or line be counted twice, or lost, in any row, chart, share or comparison?
3. Can anybody but an administrator or holder of the permission get any figure from any of the new addresses, or learn that they exist?
4. Can a note, an event name or an anonymous check-in figure reach a PDF or the new spreadsheet? Open the files; do not read the code only.
5. Can one organisation see, use, change or copy another's formats, types or figures?
6. Does the browser ask any outside host for chart code or a font on the report page?
7. Look at every ready-made PDF, on paper size and in greyscale. Is any sentence or label untrue: "part month", averages, "without teachers", percentages?
8. Break each guard in section 9 yourself. A test that stays green is a finding.

## 12. Questions for the owner
**None that stop the work.** Three choices made here that are easy to change: weeks run Monday to Sunday; "As on screen" starts switched off; the report builder's chart also moves to the portal's own copy of Chart.js.
