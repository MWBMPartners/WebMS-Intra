# Plan: a denomination choice for churches (D-294) and Sabbath School classes in Attendance (D-295)

**Status: plan only, nothing built.** Written 22 December 2026 by reading branch `feat/settings-delegation` at `edc6436`.
Built last in 1.6.0 (D-294): after stay-signed-in (migration 506), public holidays, UK services and the Adventist list.
**Shape:** two parts that hardly touch. Part B (attendance) needs nothing from outside and can be built first. Part A
(denomination) then offers B's ready-made classes. The Catholic calendar is last, and the only piece that waits for Gate 0.

**What was not verified.** No outside service was opened: litcal.johnromanodorazio.com, churchofengland.org,
lectionary.library.vanderbilt.edu, orthocal.info and others were refused by this session's network settings (403). Facts about
the Catholic service come from its published source code, others from web search results; each is marked. No test was run:
this machine has PHP 8.3.6 (`php -v`), the portal needs 8.4, and there is no Docker here.

# PART B: Attendance classes (D-295)

## B1. What is already there
| Fact | Where |
|---|---|
| The ten Sabbath School sub-types, "Baptismal Class" included, are **seeded by migration 009** with marks `ss-babies` ... `ss-baptismal`, so the pilot's were most likely not typed by hand. New installations get **none** (`full_schema.sql` only marks 009 as run) | `web/_sql/009_attendance_schema.sql:95-127` |
| A session (one record) points at one service type; its counts are lines of typed text plus a number. No line knows its class or who was counted | `tblAttendanceSessions`, `tblAttendanceCounts`, `full_schema.sql:858-945` |
| The manage page and the record form draw exactly **two** levels. A third (classes under a "Children" type) would vanish from both | `attendance/manage/index.php`, `record.php` |
| A type can be created or switched on and off, but **not renamed, re-ordered or edited** | `manage/save.php` |
| "Add suggested" already adds only what is missing, comparing name and mark, switched-off ones included. Reuse that pattern | `manage/save.php`, action `add-suggested` |
| Group push and anonymous check-ins find "their" line by its text alone, so a class line called "Primary" could be overwritten by a group called "Primary" | `SmallGroups.php:958`, `AnonymousCheckins.php:1454,1629` |

**What rolls up today, exactly:**
| Place | Today |
|---|---|
| `report.php`, monthly totals; `admin/reports/data.php` and `index.php` | Every record is added, so class records **already count** in whole-organisation totals |
| `report.php`, "By Service Type" | Sabbath School and each class are separate lines. **No Sabbath School total** |
| `report.php`, "By Headcount Group" | Adds by typed text across every service type |
| `index.php` filter | Lists top-level types only and matches exactly, so choosing "Sabbath School" **hides every class record** and a class cannot be chosen. A fault today |
| `export.php` (CSV) | One line per record with its own type name; the parent is not shown |
| `api/list.php` | Own type name only; never returns headcounts |
| `admin/reports/denominational.php`, `ReportRegistry.php` | By own type; no roll-up |
| `export-anonymous.php` | Reads anonymous check-ins only, never service types: **not affected** |

## B2. What stays exactly as it is
Existing types, sessions and counts are not changed, moved, renamed or converted. Every type starts as "a session per class",
which is what the portal does now. Old typed lines ("Adults", "Children") stay typed text and are **not** guessed into classes:
"Children" typed on a Sabbath School record could be any of six classes. Reports show them as "Not recorded by class".

## B3. What is new
1. **Recording choice on a parent type** (D-295): "A session per class" (default) or "One session, with a count for each class".
   Changing it alters only what the form offers next time. Old records open, edit and report in the shape they were made in.
2. **Age group on a class**: Children, Youth, Adult or none. An extra label, not a third level, so no row moves.
3. **"Who" split, switched on per class**: *members* (shown as "Children" for a children's class, otherwise "Class members"),
   *teachers or leaders*, *parents or helpers*. A class total is all three. With the split off there is one number, as now.
4. **Class report** (`attendance/report/classes`) and its CSV.
5. **Edit a type**: name, description, order, age group, split, recording choice. The internal mark never changes.
6. **Fix the list filter**: "Sabbath School (all classes)", then each class.

## B4. Data (one migration, next free number)
`tblAttendanceServiceTypes`, three columns:
- `recordingMode` ENUM('per-class','one-session') NOT NULL DEFAULT 'per-class'. Means something only on a type with no parent.
- `ageGroup` ENUM('children','youth','adult') NULL. Means something only on a class.
- `splitWho` TINYINT(1) NOT NULL DEFAULT 0.

`tblAttendanceCounts`, two columns and one link:
- `classTypeID` INT NULL, to `tblAttendanceServiceTypes(serviceTypeID)` ON DELETE RESTRICT (nothing in `web/` deletes a type).
  **Filled only when the session is for the parent.** On a class's own session it stays empty: the session already says which class,
  and two places could disagree.
- `who` ENUM('members','leaders','helpers') NULL. Empty means "not split".

`groupLabel` stays required and is still written, by one method (`AttendanceClasses::lineLabel()`), so every existing reader and export
still shows sensible words. A renamed class shows its present name in class reports; the typed line keeps the name of the day.

**No unique key on the counts**: both new columns can be empty, so a key would stand aside silently (#487). The writer refuses a
repeated class-and-who pair instead. **The migration also sets** `ageGroup` on the seeded `ss-*` classes, only where it is empty:
the six from Babies to Real-Time Faith are children, Cornerstone and Youth / Young Adult are youth, Adult and Baptismal are adult.
This moves nothing and the administrator can change it; without it the pilot's first report would read "no age group" throughout.
Run-twice trap: a second run must not re-fill a class an administrator cleared, so this UPDATE is guarded by the migration's own mark.
Use the `information_schema` check for columns and key, as neighbouring migrations do (never `IF NOT EXISTS` on a column).
`personal-data-catalogue.php` (lines 447 and 2803): both tables stay "not personal"; reword the first to mention class and who.

## B5. One place for the rules: `web/_core/AttendanceClasses.php`
- `classOfLineSql()` / `parentOfLineSql()`: the class is the line's `classTypeID`, else the session's type if that has a parent, else none.
  The parent is that class's parent, else the session's own type. **Each line lands in exactly one class or "not recorded by class"**,
  so a roll-up can never add one line twice.
- `judgeLines()`: a posted class must be this organisation's, a child of the session's type, active (or already on this record),
  not repeated; `who` only from the list and only where that class has the split. Asked by the form **and** the API.
- `judgeType()`: the parent must be this organisation's and itself top level. **Today `manage/save.php` does not check this**: a posted
  `parentID` can name another organisation's type. A type that has classes cannot itself become a class.
- `sameClass()`: compares ignoring capitals, spaces and hyphens, so "RealTime Faith" equals "Real-Time Faith"; also the mark with and without `ss-`.
- `missingDefaults()` / `addDefaults()`: see A5.
- A class cannot be moved to another parent once any record uses it: that would rewrite past Sabbath School totals. Refuse, saying why.

## B6. Recording
- **A session per class:** unchanged. If that class has the split on, the form shows two or three named boxes instead of free groups.
- **One session:** choosing Sabbath School lists its active classes under their age groups, each with one box or the split boxes, plus
  the existing "Add Group" for visitors and the like. The form no longer offers the single classes for *new* records; old ones still open.
  An empty box means "not counted", and no line is stored; a typed 0 is stored as 0.
- **Changing the type of an existing record** that holds class lines is refused unless every class belongs to the new type.
- **Editing deletes and re-inserts every line** (`record/save.php`, `api/update.php`), so both must carry the two new columns through, or one
  small correction would silently strip classes from a record. **This is the most likely way to lose data here.**
- "Copy from last" copies names and boxes as now, and looks only at records of the same shape.
- **Counted twice?** Class records plus a Sabbath School record for the same day may be the same people. The portal cannot know, so it adds
  what was recorded and **says so**: the form warns before saving, and the report marks the date "recorded both ways; check it". Never deduct.
- Refuse a `groupLabel` over 100 letters with words on the form, as the API does (the form does not check today).

## B7. The class report and other readers
One parent, a date range, then: a **total**, by **age group** (Children, Youth, Adult, no age group, not recorded by class) and by **class**; a
line for each date; and a choice, "Everyone" or "Without teachers and parents".
- "Without" can only take out what was split. The page must say how many were counted without a split, so the figure is not over-believed.
- Averages are **per date**, not per record: ten class records on one Sabbath are one Sabbath. Say so beside the number.
- Same permission as other totals: `AttendanceAccess::mayViewTotals()`, else the same 404 (D-106). Same for its CSV.
- Existing `report.php` cards and `export.php` columns do not change (its own comment promises its columns). `report.php` gains one link.
- Small groups and anonymous check-ins still write plain lines under their session's type. Their three look-ups gain
  `AND classTypeID IS NULL AND who IS NULL`, so they can never overwrite a class line.
- **Not included:** the saved-report builder and the quarterly denominational report keep reporting by each record's own type. Raise an issue.

## B8. API (additions only)
- Create and update: each `counts` item may carry `classTypeID` and `who`, judged by `judgeLines()`. Leaving both out works exactly as today.
- **Update replaces every line** (already documented). An older integration that sends plain lines would wipe the classes, so: if the record
  holds class lines and the new list names none, answer 409 with the reason unless `replaceClassLines: true` is sent.
  No existing record has class lines, so no integration changes on upgrade.
- List: add `parentTypeID` and `parentTypeName`. Headcounts are still never returned there.

# PART A: The denomination choice (D-294)

## A1. Where it is kept
`portal.industry` (church, school, charity) is one answer for the whole installation: `settings/save.php` refuses an organisation its own
row. Denomination cannot live there, because two churches on one installation may differ. So:
- **`org.denomination`, the organisation's own row only.** No row means "Not specified". No installation-wide row is seeded.
- **Shown only when `portal.industry` is `church`.** If that later changes, the stored value is kept but asked for nowhere.
- **`org.worshipDay`** (1 to 7, Monday first), the same way. No row means today's behaviour.
- `web/_core/Denominations.php` is the ONE place both are read, judged and written; both are locked in the general settings editor.
- No "GovMS" type here: the owner raised it as a "maybe", and it is a brand and type question of its own.

## A2. The page: Admin, Settings, Denomination
For the organisation's administrators. A list and a Save button, then **"What we can set up for you"**: each offer has its own tick box, all
**unticked**, and shows exactly what it would add. Nothing happens from choosing a denomination alone. Changing or clearing it later removes
nothing and says so. Every offer can be used again: it adds only what is missing.

## A3. The list
D-294 rules out a long list with nothing behind it, so the page shows **four** answers in this update: Not specified; Seventh-day Adventist;
Roman Catholic; Another church. "Another church" gives a worship day of Sunday (changeable) and the neutral suggested service types.
The rest are kept in the data file, marked "later", and appear when each has something real. Worship days are general knowledge unless linked.

| Denomination | Worship day | Calendar or directory found | Mark |
|---|---|---|---|
| Seventh-day Adventist | Saturday | The church's own list, orgmast.adventist.info (D-293, own plan) | **Build now** |
| Roman Catholic | Sunday, Saturday evening Mass | litcal.johnromanodorazio.com, see A6. England and Wales: yearly PDF only, [Liturgy Office](https://www.liturgyoffice.org.uk/Calendar/2026/Calendar-2026.pdf) | **Build now**, calendar after Gate 0 |
| Anglican / Church of England | Sunday | No official feed found; lectionary is web pages under [copyright](https://www.churchofengland.org/copyright). Third party: [Oremus Almanac](https://almanac.oremus.org/) calendar files, licence unverified | List only, later |
| Methodist | Sunday | [PDF lectionary](https://media.methodist.org.uk/media/documents/Lectionary_for_www_2024-25__C.pdf); follows the Revised Common Lectionary (note 1) | List only, later |
| Presbyterian / Reformed | Sunday | Revised Common Lectionary (note 1) | List only, later |
| Lutheran | Sunday | Revised Common Lectionary (note 1); nothing of its own found | List only, later |
| Eastern Orthodox | Sunday, Saturday evening | [orthocal.info](https://orthocal.info/api), third party, new and old calendar, `.ics` feeds; code [MIT](https://github.com/brianglass/orthocal-python) (`312e927`); terms of the hosted service unverified | List only, **best next candidate** |
| Oriental Orthodox | Sunday; Ethiopian churches also keep [Saturday](https://www.wikipedia.org/wiki/Sabbath_in_Christianity) | None found | No service known |
| Baptist | Sunday (Seventh Day Baptists: Saturday) | None found | No service known |
| Pentecostal / Assemblies of God | Sunday | None found | No service known |
| Salvation Army | Sunday | None found | No service known |
| Quaker | Sunday | None found | No service known |
| Latter-day Saints | Sunday | [Meeting-place map](https://churchofjesuschrist.org/locations) for people; no public API found | No service known |
| Jehovah's Witnesses | Weekend and midweek, varies | None found | No service known |
| Free / independent | Sunday, varies | None to expect | Covered by "Another church" |

**Note 1.** Vanderbilt University publishes free `.ics` feeds of that lectionary
([subscribe](https://lectionary.library.vanderbilt.edu/subscribe/)). The words are copyright, the site has terms of use, and use inside
a paid product is **unverified**. "None found" means searches found nothing, not that nothing exists.
**Already possible for all of them:** an administrator can subscribe to any `.ics` address through outside calendars (#514).

## A4. What each choice offers
| | Adventist | Catholic | Another church |
|---|---|---|---|
| Worship day | Saturday | Sunday | Sunday |
| Attendance types, only missing ones | Sabbath School and its ten classes, Family Worship, Afternoon Service, Prayer Meeting (the names migration 009 used, so the pilot gets no near-duplicates) | Sunday Mass, Vigil Mass, Weekday Mass, Holy Day Mass, Children's Liturgy | The existing suggested list |
| Event types, only missing ones | Sabbath School, Divine Service, Vespers | Mass, Confession, Adoration, Baptism | none |
| Class or group template | "Sabbath School class", fills the small-group form | "Sacramental preparation group" | none |
| Connection, linked not switched on | Adventist organisation list | Liturgical calendar | none |
| Quiet hours on the Sabbath | **A link and one sentence only** | not shown | not shown |

- **Quiet hours must not be switched on here.** That switch is one for the whole installation (`admin/settings/sabbath/index.php`, its header),
  so one church's choice would silence every organisation's messages from Friday to Saturday sunset.
- **Service plans are already Adventist for everybody:** a new plan starts on "next Saturday" with "Standard Sabbath service" chosen and
  "Sabbath Service — 12 July" as the example (`service-plans/new.php`). With a worship day chosen, use that day and the plain words
  "Standard service". **With none chosen, leave it exactly as it is**, because nothing may change for an organisation that has not chosen.
- The Adventist list's own page stays under `church`, as its plan says; denomination only decides whether we *suggest* it.
- The Sabbath School event type is already seeded for the first organisation (`full_schema.sql:2529-2565`), so there "add missing" adds nothing.

## A5. Adding the Adventist classes
Offered here, and on the Attendance types page when the organisation is Adventist. First press lists "already there" and "will be added";
second press adds. For each default: if `sameClass()` finds one, switched-off ones included, **leave it alone**. Never rename, re-order,
move or switch on. New ones get the `ss-` marks and the age groups in B4; the split stays off. Two administrators at once: lock the
organisation's `tblSites` row first; the key `uq_att_type_slug_site` is the backstop.
**No ages in the descriptions of new ones.** The church is replacing these courses with "Alive in Jesus" from 2025 to 2028, under different
names and ages ([North American Division](https://www.nadadventist.org/news/new-childrens-sabbath-school-curriculum-roll-out-january-2025)).
That is also why editing names (B3, item 5) is needed and not a nicety.

## A6. The Catholic liturgical calendar
**From its own source** ([repository](https://github.com/Liturgical-Calendar/LiturgicalCalendarAPI): branch `stable` `91d391f`, and development
`96703fe`). Address `https://litcal.johnromanodorazio.com/api/v5`; description at `/dist/`; run by a volunteer; Apache 2.0 for the code.
- **National calendars:** stable has Canada, Italy, Netherlands, USA; development adds Croatia, France, Poland. Some dioceses in those
  countries. **None for England and Wales, Scotland or Ireland.** A UK parish can have only the General Roman Calendar, which will differ
  on local saints and on which holy days are moved or kept. Languages include English but not Welsh.
- **Formats:** JSON, XML, YAML and `.ics`. The `.ics` form carries no rank field (`CalendarHandler.php:4853-4891`), so it could only be
  shown whole, a line for almost every day. **Use JSON**: each entry has a rank from 0 to 7 and a holy-day mark.
- **Limits:** stable has none in its code. The development README gives 10 requests an hour per server address without a key, 100 with a
  free one, and asks callers to keep a year's answer. Shared hosting shares one address, so expect refusals and wait politely.
- **Cost:** none found. **Hosted service's terms, answer size and present availability: unverified.** By D-294, if its terms forbid this
  use the offer is shown as "not available yet".

**How it feeds the calendar.** The same machinery as public holidays: a source on the outside-calendar table with its own kind and its own
"one for each organisation" key; preview, then "Switch on"; members can hide it; no RSVP; cannot be edited.
- **Shown:** ranks 5 to 7 (feasts of the Lord, solemnities) and holy days. Memorials and weekdays: off, one tick box to add them.
- **Not shown: Mass readings.** Bible text has its own copyright. The JSON carries only references; drop them.
- Ask once a month, for this year and next, with a random spread. A 429 waits as told. A missing, short or odd answer **removes nothing**
  (the holidays plan's rule for published years).
- In a UK organisation the page and the source's name must say "General Roman Calendar" and "may differ from your bishops' calendar".
- Name the host in `OutsideServices::USED_BY_ORGANISATION` and in `docs/INSTALL.md`: the server asks, and sends nobody's details.

**Gate 0** (one person, about six requests, once the host is allowed): `/calendars`, the general year in English, `/calendar/nation/US/2027`,
one wrong nation, the site's terms page, the response headers. Save them in `tools/fixtures/litcal/`. If a year is over 5 MB, stop and re-plan.

# BUILDING IT

## 1. Migrations
Next free numbers after holidays (507), the UK services two and the Adventist list's one; read the folder on the day.
- **M1** (B): the columns and link in B4, the guarded age-group fill, routes `attendance/report/classes` and `attendance/export/classes`.
- **M2** (A): routes `admin/settings/denomination` and `.../save`, and the help route. **No setting row is seeded** (A1).
- **M3** (A6): the source kind and its key, and page routes.

Each goes in `full_schema.sql` too: same columns in the same order, routes, and its `tblMigrations` mark. `full_schema.sql` still seeds no
attendance types, so new churches start empty (D-295). The migration harness must end with upgraded and fresh databases equal.

## 2. Packages (Sonnet builds; Opus checks)
Packages named as "beside" each other share no file. Routes and the pages they name merge together, or the route check fails.

**B-1, data and rules (first).** New: M1; `web/_core/AttendanceClasses.php`; `web/_core/data/attendance-class-defaults.php`.
Change: `full_schema.sql`; `personal-data-catalogue.php`; `SmallGroups.php`; `AnonymousCheckins.php`.
**B-2, types page** (beside B-3, B-4, B-5). `attendance/manage/index.php`, `manage/save.php`.
**B-3, recording** (beside). `attendance/record.php`, `record/save.php`.
**B-4, reports** (beside). New: `attendance/report/classes.php`, `attendance/export/classes.php`. Change: `attendance/index.php`, `report.php`.
**B-5, API** (beside). `attendance/api/create.php`, `update.php`, `list.php`; `web/_core/api-spec.json`.
**B-6, tests and words** (after B-2 to B-5). New: `tools/attendance-classes-selftest.php`; `help/attendance.php` (there is none today; route in M1).

**A-1, choice and offers** (after B-6; A-1 owns every shared file). New: M2; `web/_core/Denominations.php`; `web/_core/data/denominations.php`;
`admin/settings/denomination/index.php`, `save.php`. Change: `full_schema.sql`; `web/_core/data/settings-{schema,labels,defaults}.php`;
`settings/save.php` (the lock).
**A-2, places that listen** (beside A-3). `service-plans/new.php`; `small-groups/manage.php` (template); `attendance/manage/index.php`, `save.php` (offer).
**A-3, tests and words** (beside A-2). New: `tools/denominations-selftest.php`; `help/denomination.php`.
**A-4, Catholic calendar** (after Gate 0, holidays and A-1). New: M3; `web/_core/LiturgicalCalendar.php`; `admin/calendar/liturgical.php`, `liturgical-save.php`;
`tools/liturgical-calendar-selftest.php`; the fixtures and a `*.schema.json` for the answer. Change: `full_schema.sql`; `FeedImporter.php`; `FeedAdmin.php`;
`OutsideServices.php`; `check_outside_hosts_named.py`; `admin/calendar/feeds.php`.
**Last, one person:** wiring in `tools/run-all-selftests.sh` and `portal-selftests.yml` / `calendar-selftests.yml`; `RELEASE-NOTES.md`; `CHANGELOG.md`;
`FEATURES.md`; `DEV_NOTES.md`; `docs/INSTALL.md`; `help/reports.php`; `.claude/CLAUDE.md` with `.OpenAI/CONTEXT.md`; handoff. Builders leave notes for these.

**If time is short:** ship B, then A-1 to A-3. A-4 stands alone and can wait without leaving anything half-done.

## 3. Tests: driven over HTTP on a real database, then broken on purpose
**Attendance**
1. **Nothing changed on upgrade:** a database with migration 009's types and records in the old shape. Save the figures from `report.php`, `export.php`,
   `admin/reports` and the API list before M1; after it they must match exactly, apart from the two new API fields.
2. Record both ways, for the same numbers: the Sabbath School total, age groups and classes must agree. Use **different numbers for every class
   and every who**, so a swap cannot pass.
3. Edit a class record's note only: every class and who survives.
4. Refusals: another organisation's class or parent; a class of another service; the same class twice; `who` where the split is off; text too long.
5. A group called "Primary" pushes its headcount into a session that holds a "Primary" class line: both numbers stay.
6. Both ways on one date: the total adds both and the page shows the warning. "Without teachers" shows the unsplit number beside it.
7. The filter: parent finds class records; class finds both shapes.
8. Someone without the permission gets the same 404 from the report **and** the CSV.
9. API: old-style create and update behave as before; the 409; the flag that overrides it.

**Denomination**
10. Choose Adventist, tick nothing: no table but `tblSettings` changes. Organisation B is unchanged by A's choice.
11. Add classes on the seeded database: **zero added**. On an empty one: eleven, once, even when pressed twice. With "Real-Time Faith" typed by
    hand and switched off: not duplicated, still off.
12. No choice made: `service-plans/new` is the same page as before. Adventist chosen: `portal.sabbath.enabled` is untouched.
13. Not a church: the page explains and a posted save is refused.

**Catholic calendar** (stand-in server, saved answers): ranks filtered; second read changes nothing; a cut-off answer, a 429 and an empty year remove nothing;
UK wording present; hidden by one member stays for another.

**Planted faults, each caught by its named test:** drop `who` from the re-insert (3); roll up by session type only (2); remove the organisation test on a class (4);
remove `classTypeID IS NULL` from the group push (5); average by record (2, on a date with several classes); match by exact name (11);
tick the offers by default (10); make a missing choice mean Sunday (12); delete on a short answer (Catholic).
**Also run:** `attendance-access`, `attendance-record`, `attendance-walkins`, `report-builder`, `backup-restore`, `gdpr-coverage`, `account-merge`,
`service-plans-access`, `feed-importer`, `feed-admin`, every audit check, and the migration harness on all five engines.

## 4. Risks
- An edit stripping class lines (B6). Counting people twice where both ways are used (B6). Both have tests.
- A one-person volunteer service behind the Catholic calendar: it may stop. Stored days stay; the page says when it last answered.
- Adventist course names changing until 2028: editable, and no ages written.

## 5. Brief for the independent check (a fresh Opus agent that built none of it)
Protected arm: stored data and reported figures (D-051; three rounds until the first install, D-204). Do not read the builders' notes first.
1. On an old-shape database, do **any** existing figures, exports or API answers change after upgrade? Compare, do not reason.
2. Can any route lose or overwrite a class line: edit, API update, group push, anonymous add, type change, restore, or running M1 twice?
3. Can one line be counted twice, or in no group? Add up every breakdown and compare with the plain total.
4. Can an administrator of one organisation read, use or attach another's type, class or denomination?
5. Does choosing, changing or clearing a denomination alter anything not ticked, above all installation-wide quiet hours?
6. Is any figure or sentence on the report untrue: averages, "without teachers", the both-ways warning, "General Roman Calendar"?
7. Break each guard named above yourself. A test that stays green is a finding.

## 6. Question for the owner
**Catholic churches in the UK.** The service you named has no calendar for England and Wales, Scotland or Ireland, only the worldwide one and a few other
countries. Some feast days would differ from what UK bishops publish. (a) **Offer it, clearly labelled as the worldwide calendar, off until switched on**
(recommended); (b) offer it only to churches in countries it covers; (c) leave it out of 1.6.0.


## Amendments of 22 December 2026 (from the attendance reports plan, D-296, D-297)
- **Build B-1 first** (data and `AttendanceClasses`); the reports build (plan-attendance-reports.md, R-1) starts after it.
- **Drop B-4's separate class report page and class CSV** (`attendance/report/classes.php`, `attendance/export/classes.php`): the class and age-group split is a choice on the main attendance report (R-3). B-4 keeps only the list-filter fix in `attendance/index.php`.
- **Remove the rule that a parent must be top level** in `judgeType()`: types may nest to any depth (grand-parents), per D-296 and D-297.
- **`manage/save.php` now checks the posted parent's organisation** (D-296 build); the note that it does not is out of date.
