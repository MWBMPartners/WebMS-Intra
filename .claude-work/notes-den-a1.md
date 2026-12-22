# Package A-1 notes (denomination choice and offers)
- Migration 511 (routes only; NO setting row seeded, so org.denomination / org.worshipDay are NOT in settings-schema/labels/defaults: those checks require a seeded key). Denominations.php added to check_settings_writers_validated.py EXEMPT.
- Church-type = portal.industry '' or 'church' (AiAssistant's default).
- Offers: worshipDay, attendanceClasses (via AttendanceClasses::addDefaults), attendanceTypes, eventTypes (top-level, matched by name or mark, switched-off ones counted as there). Worship day offer never overwrites an existing own row.
- Not built (A-2): service-plans/small-groups/attendance-manage listening; A-3 help page; A-4 Catholic calendar; the "class/group template" and "connection" offers.
- For the final-wiring person: CHANGELOG, FEATURES, DEV_NOTES, CLAUDE.md/.OpenAI mirror bullet (Denominations is the ONE place; selftest tools/denominations-selftest.php, 50 checks, plants proved).
- check_release_notes.py fails on an earlier commit (33c80b9), not this one.
