-- Path: _sql/502_noticeboard_event_synced.sql
-- Migration 502: when a notice built from an event was last brought in step with it (#1257, PE fix).
-- The mail job's sweep used to take the oldest 2,000 event notices by number, so once an organisation held more than
-- that, the long-ended ones were refreshed for ever and the newest never. This column lets the sweep take the
-- LEAST recently refreshed first and work through everything over several cycles.
--   tblNoticeboardPosters.eventSyncedAtUtc   a moment in UTC (UTC_TIMESTAMP()): when the sweep or an event save last
--                                            looked at this notice. NULL = never looked at (taken first).
-- Safe to run twice.

SET @nb_has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'eventSyncedAtUtc');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `eventSyncedAtUtc` DATETIME DEFAULT NULL COMMENT ''A MOMENT IN UTC (UTC_TIMESTAMP()): when a notice built from an event was last brought in step with it (by the event being saved or by the sweep). NULL = never. The sweep takes the least recently looked-at first (#1257, PE).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

INSERT INTO `tblMigrations` (`filename`) VALUES ('502_noticeboard_event_synced.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
