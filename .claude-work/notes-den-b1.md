# Package B-1 (data and rules) notes, 22 December 2026

Built: migration 509 (+ full_schema.sql), `web/_core/AttendanceClasses.php`, `web/_core/data/attendance-class-defaults.php`,
the three text look-ups (SmallGroups, AnonymousCheckins x2) now ignore class/who lines, catalogue wording,
`tools/attendance-classes-selftest.php` (112 checks, 10 plants, wired in run-all + portal-selftests.yml).

Decisions taken (all within the brief):
- A "class" is any type with a parent; `judgeLines()` accepts any DESCENDANT of the session's type (grandchildren too), never the type itself.
- `judgeType()`: no top-level rule and NO "a type with classes cannot become a class" rule (it contradicts nesting). Kept: parent is this
  organisation's, no loop, TREE_DEPTH = 8, and a type (or anything under it) that records use cannot be MOVED to another parent.
- A class is either one number or split by who within one record (both at once is refused).
- Defaults: classes carry no description with ages; slug collision with an unrelated type rolls the whole add back (nothing half-added).
- `recordingMode`/`ageGroup`/`splitWho` sit after `sortOrder` in both migration and schema (AFTER clauses) so fresh == upgraded (test B10).

Not done / for later packages: types page, recording, reports, API, denomination choice, calendars; help route; api-spec.json.
Limits: SmallGroups::pushHeadcountToAttendance() needs the whole portal started, so its look-up is pinned by source text (I07), the check-in look-ups are run.
Backup-restore self-test fails 5 checks on this MariaDB 10.11 box identically at HEAD (not caused by this work).
No docker here: harness on five engines not run; migration run twice and old-to-new compared on MariaDB 10.11 only.
