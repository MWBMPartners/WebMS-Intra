-- Path: _sql/503_noticeboard_foyer_slides_notice_files.sql
-- Migration 503: how long each foyer screen shows a slide, whether it shows a QR code, and the two
-- notice-file addresses for signed-in members (#1257, batch B1; D-279, D-280).
--   tblNoticeboardFoyer.slideSeconds  seconds each slide shows, 6 to 30. NULL = the old twelve.
--   tblNoticeboardFoyer.showQr        1 = a small QR code in the corner of a slide, for a notice that is
--                                     ALREADY on the public website (its own public page). 0 = none.
--   Routes: `noticeboard/ics` (add-to-calendar file) and `noticeboard/pdf` (one-page PDF), both for a
--   signed-in person who may see the notice.
-- Safe to run twice.

SET @nb_has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardFoyer' AND COLUMN_NAME = 'slideSeconds');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardFoyer` ADD COLUMN `slideSeconds` TINYINT DEFAULT NULL COMMENT ''How many seconds this foyer screen shows each slide, 6 to 30. NULL = twelve, as every screen did before this column (#1257, B1).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardFoyer' AND COLUMN_NAME = 'showQr');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardFoyer` ADD COLUMN `showQr` TINYINT NOT NULL DEFAULT 0 COMMENT ''1 = a small QR code in the corner of a slide whose notice is already on the public website (never for any other notice). 0 = none (#1257, B1).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/ics', 'noticeboard/ics.php', 1),
    ('noticeboard/pdf', 'noticeboard/pdf.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('503_noticeboard_foyer_slides_notice_files.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
