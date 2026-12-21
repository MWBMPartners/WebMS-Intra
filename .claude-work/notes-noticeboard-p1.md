# Noticeboards P1 + P2 (#1257) — builder notes

Migration `496_noticeboards.sql` (re-check the number: 494 and 495 were other builders'). Also in `full_schema.sql` (poster base CREATE + appended section + `tblMigrations` mark).

## Built
- Tables: tblNoticeboards (default board per organisation via VIRTUAL `defaultSite` unique key), Managers, Categories, AudienceRoles, AggregateSources; foyer is per board (PK moves to `foyerID`).
- Poster columns: boardID, isPinned, showFrom, showUntil, sharedOut, isFallback, altText, details, isDraft, scheduleRule, endTime, eventID, isEventCard, isAllDay; scheduleType gains 'rule'.
- PE (D-278): eventID ON DELETE SET NULL (the notice has its own picture and revision and must never vanish when an event row is deleted; a code sweep removes notices whose event is gone), isEventCard, tblNoticeboards.autoEvents/autoEventCategories, settings noticeboard.sendEventRule / eventCardMode / autoEventsAllowed (+schema, labels).
- `Portal\Core\NoticeboardBoards` (the ONE place), capability `noticeboard.manage` (ships with NO role, like a Settings page; `check_capability_registry.py` now allows empty `standard` for it only).
- api list/save/upload and index.php take a board (`board` field / `?board=`); none = default board, so nothing changes for existing callers. NULL boardID on a notice means the default board ON PURPOSE; `boardWhere()` is the one place that reads it.
- People records: catalogue entries, GdprEraser (managers deleted, granter/creator detached), DataKinds, offboarding step, AccountMerge, data-export block, api-spec `board` params.
- Registry: SeriesRepattern::ATTACHMENTS gained tblNoticeboardPosters (eventID invisible to the check unless declared in the base CREATE TABLE, because single-quoted strings are blanked).

## Decisions / limits
- A reader (non-manager, API key) never sees drafts or notices outside showFrom/showUntil (`readerWhere`).
- Public website, public door, foyer are NOT board-aware yet (P5); the bundle's category list is not board-aware (P3).
- Role-gate check: `NoticeboardBoards::maySee()` asks `Roles::hasAnyOf` for a board's chosen audience roles — listed as a stated exception.
- `check_backup_column_types.py` now reads `DROP PRIMARY KEY` and `MODIFY … ENUM(` as harmless.

## Could not run / not done
- e2e migration harness (no docker/MySQL 8 here); migration replay + upgrade-vs-fresh column diff done on MariaDB 10.11 only.
- Backup-restore proof "pre-496 snapshot reads as default board" not written.
- gdpr-eraser-selftest and account-merge F5c/F5d/D1 fail on MariaDB for tables that are not mine (JSON constraint on tblFormResponses); D1 lists none of mine.
- HEAD's `full_schema.sql` ends with a truncated `COMMENT=` on tblRotaFeedToken (another builder's 494): it does not load until that is fixed; not mine.
- `check_release_notes.py` red until the coordinator adds RELEASE-NOTES lines; `check_session_id_not_stored.py` red on calendar files (another builder's).
