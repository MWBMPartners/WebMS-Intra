-- =============================================================================
-- @file       web/_sql/462_directory_sync_grace.sql
-- @description Directory sync: a grace period before somebody is switched off, and the moment a person was first seen missing or switched off in the directory. Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDirectorySync' AND COLUMN_NAME = 'graceHours');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDirectorySync` ADD COLUMN `graceHours` INT NOT NULL DEFAULT 24 COMMENT ''Hours a person must have been missing or switched off in the directory, across runs, before the sync switches them off; 0 = at once (migration 462)''',
    'SELECT ''column graceHours already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDirectorySyncPerson' AND COLUMN_NAME = 'absentSince');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDirectorySyncPerson` ADD COLUMN `absentSince` DATETIME DEFAULT NULL COMMENT ''When a run in mode On first saw this person missing or switched off in the directory, on the database clock; empty while they are fine (migration 462)''',
    'SELECT ''column absentSince already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO `tblMigrations` (`filename`) VALUES ('462_directory_sync_grace.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
