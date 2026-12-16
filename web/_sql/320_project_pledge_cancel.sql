-- =============================================================================
-- @file       web/_sql/320_project_pledge_cancel.sql
-- @description A project pledge can be cancelled by an administrator: the row
--              is kept and marked, and left out of totals and lists (money
--              sweep P5). Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

SET @c := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
           WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblProjectPledge' AND `COLUMN_NAME` = 'cancelledAt');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblProjectPledge` ADD COLUMN `cancelledAt` DATETIME DEFAULT NULL COMMENT ''When an administrator cancelled this pledge. NULL means it stands. A cancelled pledge is kept, and left out of totals and lists.'' AFTER `message`',
    'DO 0');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
           WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblProjectPledge' AND `COLUMN_NAME` = 'cancelledByID');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblProjectPledge` ADD COLUMN `cancelledByID` INT DEFAULT NULL COMMENT ''The administrator who cancelled it.'' AFTER `cancelledAt`',
    'DO 0');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM `information_schema`.`TABLE_CONSTRAINTS`
           WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblProjectPledge' AND `CONSTRAINT_NAME` = 'fk_pp_cancelled_by');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblProjectPledge` ADD CONSTRAINT `fk_pp_cancelled_by` FOREIGN KEY (`cancelledByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL',
    'DO 0');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;

INSERT INTO `tblMigrations` (`filename`) VALUES ('320_project_pledge_cancel.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
