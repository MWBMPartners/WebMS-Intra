# D-296 attendance short codes: notes
- Migration 508 + full_schema (column in CREATE TABLE and folded block). SS seeded where slug sabbath-school, top-level, code NULL; a replay re-seeds if an admin cleared it (accepted).
- AttendanceRules: cleanEnteredCode, workedOutCode, shortCodeFor, typeMap, typeLabel, typeFullPath.
- Changed: attendance list badge, Manage Types (code box on create + per-row set-code), save.php (parent same-organisation check, code clash refusal).
- Unchanged on purpose: report.php, export.php, calendar/event-attendance.php, attendance API list (plain type name).
- Test: tools/attendance-short-codes-selftest.php (45 checks, MariaDB 10.11, PHP 8.3); 3 plants proved red.
