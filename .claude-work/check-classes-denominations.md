# Independent check, round 2: attendance classes and denominations (22 December 2026)

**Verdict: NOT READY.** One real data loss and one dead end, both on the record form. Both are small fixes.
Everything else in scope held: organisation separation, access, form tokens, totals, migrations, denomination offers.

Checked: `1471070..1f1507f`, from a clean copy of the commit (other people have uncommitted holiday work in the tree;
that work was not tested). Codex has not reviewed this. I changed no code and committed nothing.

## Must fix

**1. HIGH, data loss. Switching "Count by who" on or off for a class makes the next edit of an old record silently delete that class's count.**
Files: `web/_apps/attendance/record.php` (boxes drawn from the class's PRESENT split, `$c['split']`, and `$facts['own']`);
`web/_apps/attendance/record/save.php` (deletes and rewrites every line; asks nothing about lines that went missing).
Measured over HTTP, sending back exactly what the edit page drew plus a changed note:

| Case | Stored before | Stored after |
|---|---|---|
| Primary recorded as 11, split then switched ON | primary 11, and six others | **primary gone**, others kept |
| Kindergarten 4 / 5 / 6, split then switched OFF | the three lines | **all three gone** (15 people) |
| A class's own session 3 / 4 / 5 plus Visitors 2, split then OFF | four lines | **only Visitors 2** |

The boxes are drawn empty, an empty box means "not counted", and the page says "Attendance updated successfully".
Switching the split on is the first thing an administrator will do after a few weeks of recording one number.
It also makes these sentences untrue: Manage Types "Switching this off does not change counts already recorded" and
"Records already made open, edit and report as they were made"; help "Editing a record keeps every class and kind of person on it".
- The API does not lose data here, but refuses: sending a session's own stored lines back after the split is switched off
  gives 422 "is not counted by who", so that session's counts can no longer be corrected through it.
- No test covers it: sections B and D of the recording test change the class's name and on/off switch, never its split.

Fix: for a class (or own session) already on the record, draw the boxes in the shape it was RECORDED in, and let
`judgeLines()` accept a class's stored shape when it is already on the record, as it does for a switched-off class.
Backstop: the save should refuse (as the API's 409 does) when a class on the record is absent from the posted FIELDS,
as opposed to present and emptied. Test: round-trip the real edit page after switching the split each way, and for an own session.

**2. MEDIUM, dead end. "Record anyway" can go round for ever.**
File: `web/_apps/attendance/record/save.php`, the two warnings in the create branch. There is one `duplicateOf` field and two
different keys: `type|date|time` (same service already recorded) and `both|type|date` (a class and its service both recorded).
When both apply, confirming one un-confirms the other. Measured: a class session and a parent session on one date, then a
second session of the class with the same (or no) time. Seven presses of "Record anyway" gave the two warnings in turn and
nothing was ever saved. Help says "press Record anyway". The time box is optional, so two groups of one class with no
time typed is ordinary. Way round today: type a different time. The tests confirm each warning only by itself.
Fix: carry both confirmations, or make one key that covers both.

## Small, not blocking (raise as issues)

3. `api/create.php` and `api/update.php`: `classTypeID: 0` counts as "a class line", so the group name is not checked, and
   `judgeLines()` then treats it as a plain line. Measured: `{"classTypeID":0,"headcount":5}` answers 201 and stores a line with
   an EMPTY name; with a 150-letter `groupLabel` it answers 500 instead of 400.
4. The 409 guard covers only a list that names NO class. A list naming one class of three answers 200 and removes the other two
   (measured). That is what the plan says and `api-spec.json` says the list replaces the lot, but the help page's
   "refused if your list names none" is the only warning a developer reads there.
5. Creating a type with a name over 100 letters gives a 500: the page allows 150, the mark (`typeSlug`) column holds 100.
   Older than this work, but the new message now promises "up to 150 characters".
6. The mark never changes on a rename (right), so "Other" renamed to "Midweek Prayer" still demands Notes. Renaming is new, so
   this is newly reachable. Nothing is lost; one sentence on the edit form for that type would do.
7. "Copy from last" on a service whose last record held only class counts says "No previous session found to copy from",
   which is untrue (by reading, `record.php`).
8. **Test gap:** with the organisation filter taken out of `Denominations::existingTypes()`, `denominations-selftest` still
   passes 50 of 50. Harm if it broke: another organisation having "Vespers" would stop yours being offered it. The code is right today.

## Checked and found right

- **Edits keep class and who** when the split is unchanged; a switched-off or renamed class stays, with its words of the day.
- **Wrong class / other organisation:** refused on the page, API create and API update; the list filter shows nothing for
  another organisation's type and does not say whether it exists. Every type, offer and choice query is tied to one organisation.
- **Totals:** each line lands once, whether on the parent's session or the class's own. Recording a class AND its service on one
  day adds both, after a warning, as D-295 decided (the API does not warn).
- **Access:** Manage Types and the denomination page and their saves are administrators only, POST with a form token.
- **Types:** a used type cannot be moved, loops and "under itself" are refused, depth stops at 8.
- **"Other" needs Notes:** the API cannot get round it by changing the type or clearing the notes. An old "Other" session with
  empty notes may still have only its counts or date corrected (deliberate, stated in the code).
- **Escaping:** type names, short codes, descriptions and titles are escaped in the tree, filter, badges and boxes (by reading).
- **Denomination:** choosing stores one word; offers are unticked, previewed first, add only what is missing, and a second press
  adds nothing. Nothing is renamed, moved or switched on. An organisation that chose nothing gets the old New service plan page
  word for word. The general settings editor refuses both keys for change, add and delete.
- **Migrations 508 to 512** run twice on a database from before 508 with migration 009's types and 18 real records: second run
  changes nothing; columns, indexes, links, addresses, settings and marks equal a fresh install. MariaDB 10.11 only.
- **Erasure, backup, merge:** no new column holds a person's details; the catalogue test passes.
- **Round 1 findings** (PDF dates, format list, "As on screen", comparisons, label test, draft organisation): the fixes are in
  place by reading and their tests are green.

## Tests I ran (fresh database each, PHP 8.3, MariaDB 10.11)

Recording 102, list filter 44, types page 70, denominations 50, offers 36, record browser 20, record 88, classes 112,
short codes 45, report figures 129, report page 132, report formats 164, report PDF 151, label browser 19, report browser 46,
settings locks 369, help pages, erasure catalogue: **all green**, which is the point about findings 1 and 2.
All audit scripts pass on the commit. In the shared working tree `check_outside_hosts_named` and
`check_settings_writers_validated` failed because of the unfinished holiday / map-key work, not this work.

**My planted faults** (in scratch copies):

| Fault | Caught? |
|---|---|
| API update drops class and who on rewrite | yes (2 checks) |
| API create ignores the judge's refusal | yes (6) |
| API update defaults to replacing class lines | yes (5) |
| List filter accepts another organisation's type | yes (4) |
| Types edit skips the parent and loop rules | yes (15) |
| No worship day chosen reads as Sunday | yes (3) |
| Denomination save open to any member | yes (1) |
| Settings editor accepts `org.worshipDay` | yes (1) |
| Offers read every organisation's types | **NO** (finding 8) |

**Not checked:** MySQL (no Docker here), PHP 8.4 / 8.5, two people pressing Save at the same moment.
