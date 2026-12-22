-- =============================================================================
-- Migration 508: a short code on every attendance service type (D-296)
-- =============================================================================
-- Path:        web/_sql/508_attendance_service_type_short_code.sql
-- Description: `tblAttendanceServiceTypes`.`shortCode`: the short code an
--              administrator entered for a service type (for example SS for
--              Sabbath School). NULL means "none entered": the portal then
--              works a code out from the name's initials every time it is
--              asked and NEVER stores it, so renaming a type changes it.
--              Sabbath School, the seeded top-level type (slug
--              sabbath-school), gets SS where no code is entered yet.
--              Nothing else changes for anybody.
-- Safe to run twice: the column is added only if missing, and the seed only
-- touches a Sabbath School type whose code is still empty (one an
-- administrator has cleared on purpose would be given SS again if the whole
-- script were replayed by the installer; that is the accepted cost).
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

SET @sc_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceServiceTypes' AND COLUMN_NAME = 'shortCode'
);
SET @sc_sql := IF(@sc_has = 0,
    'ALTER TABLE `tblAttendanceServiceTypes` ADD COLUMN `shortCode` VARCHAR(8) DEFAULT NULL COMMENT ''Short code an administrator entered (D-296). NULL = none entered: the portal works one out from the name''''s initials and never stores it.'' AFTER `typeSlug`',
    'DO 0');
PREPARE sc_stmt FROM @sc_sql;
EXECUTE sc_stmt;
DEALLOCATE PREPARE sc_stmt;

UPDATE `tblAttendanceServiceTypes`
   SET `shortCode` = 'SS'
 WHERE `typeSlug` = 'sabbath-school'
   AND `parentID` IS NULL
   AND `shortCode` IS NULL;

INSERT INTO `tblMigrations` (`filename`) VALUES ('508_attendance_service_type_short_code.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
