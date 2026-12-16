-- =============================================================================
-- @file       web/_sql/321_giving_entry_refunded.sql
-- @description A gift paid online and later refunded is marked, and left out of
--              statements, the Gift Aid claim file and totals (money sweep P8).
--              Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

SET @c := (SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
           WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblGivingEntry' AND `COLUMN_NAME` = 'refundedAt');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblGivingEntry` ADD COLUMN `refundedAt` DATETIME DEFAULT NULL COMMENT ''When the online payment behind this gift was refunded in full. A refunded gift is kept, and left out of statements, the Gift Aid claim file and totals.'' AFTER `pledgeID`',
    'DO 0');
PREPARE st FROM @s;
EXECUTE st;
DEALLOCATE PREPARE st;

INSERT INTO `tblMigrations` (`filename`) VALUES ('321_giving_entry_refunded.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
