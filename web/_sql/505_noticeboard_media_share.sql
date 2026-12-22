-- Path: _sql/505_noticeboard_media_share.sql
-- Migration 505: an optional share link for one notice's picture or video (#1257, D-285).
--   tblNoticeboardPosters.mediaShareToken  48 lower-case hex characters, or NULL = no share link (the usual state).
--   While it is set, anybody holding it can see THAT notice's own picture or video, even outside the board's
--   audience; a manager switches it off by clearing it. Unique, so one token names one notice.
-- Stored in plain text on purpose (a manager must be able to copy the same link again; the foyer token is
-- stored the same way). Safe to run twice.

SET @nb_has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'mediaShareToken');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `mediaShareToken` CHAR(48) DEFAULT NULL COMMENT ''A secret link that lets anybody who holds it see THIS notice''''s own picture or video, even if they are not in the board''''s audience (D-285). NULL = no share link. Stored in plain text on purpose so a manager can copy the same link again. Cleared when the notice is removed.''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND INDEX_NAME = 'uq_poster_mediashare');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD UNIQUE KEY `uq_poster_mediashare` (`mediaShareToken`)',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

INSERT INTO `tblMigrations` (`filename`) VALUES ('505_noticeboard_media_share.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
