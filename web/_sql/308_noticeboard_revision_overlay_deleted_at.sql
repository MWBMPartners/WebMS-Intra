-- =============================================================================
-- Migration 308: each notice has a version, keeps its overlay choice, and records
--                when it was removed (#1162)
--
-- Path: web/_sql/308_noticeboard_revision_overlay_deleted_at.sql
--
-- WHY. The noticeboard used to save by replacing the whole board, so a stale or
-- half-loaded browser could hide everybody else's notices. Saves now name one
-- notice and the version of it (`revision`) the person was looking at. The
-- "show the title over the picture" tick was never stored at all
-- (`showOverlay`), and a removed notice's picture was deleted half an hour after
-- the removal because nothing recorded WHEN it was removed (`deletedAt`).
--
-- WHAT IT DOES. Adds the three columns to tblNoticeboardPosters. Existing rows
-- are left alone: they start at revision 1, overlay off, and a row already
-- removed keeps deletedAt NULL, which the clean-up reads as "keep its picture".
--
-- SAFE TO RUN TWICE: each column is added only if it is not already there.
--
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- @link       https://github.com/MWBMPartners/WebMS-Intra/issues/1162
-- =============================================================================

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'revision'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `revision` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''Version of the notice: the board sends the number it last saw with a change or a removal, and every such write adds 1, so a stale tab is refused instead of overwriting somebody. The website tick does not move it (#1162, migration 308).'' AFTER `updatedAt`',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'showOverlay'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `showOverlay` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''Whether the board draws the title and date over the poster''''s picture, video or Canva design (#1162, migration 308).'' AFTER `revision`',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'deletedAt'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `deletedAt` DATETIME DEFAULT NULL COMMENT ''When the notice was taken off the board. A MOMENT IN UTC, written as UTC_TIMESTAMP(). Its picture is kept for 30 days from here. NULL on a notice that is live, or was removed before migration 308 (its picture is then kept).'' AFTER `showOverlay`',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

INSERT INTO `tblMigrations` (`filename`) VALUES ('308_noticeboard_revision_overlay_deleted_at.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
