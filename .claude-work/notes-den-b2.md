# Package B-2 (Manage Types page) notes, 22 December 2026

Built: `attendance/manage/index.php` (nested tree to any depth, edit/move/add-class controls, kept typing),
`manage/save.php` (create/edit/move/set-code/toggle/add-suggested; everything judged by AttendanceClasses::judgeType()),
`tools/attendance-types-page-selftest.php` (70 checks, 7 plants proved red then restored byte-identically), wired in run-all + portal-selftests.yml.

Decisions: ageGroup / split only stored on a type that has a parent (top-level ones are stored null/0); the recording choice is
offered on ANY type that has classes. A control the form did not send keeps the stored value (sortOrder, description, short code, age group,
split, mode). "Who" must be 0 or 1, else refused. Reorder = Up/Down buttons that renumber the siblings 1..n (neighbours at other levels untouched).
Activity log now holds IDs only (create/toggle used to log the type's name). Slug never changes on rename.
Page leaves `$offers = []` ready for the A-2 "add the missing classes" offer. "Add a class" link = ?parent=ID (only own types honoured).
Not done: delete of a type (none ever existed); the offer (A-2). Workflow harness on five engines not run (no docker); MariaDB 10.11 only.
