-- =============================================================================
-- @file       web/_sql/460_google_directory.sql
-- @description Google groups -> roles and Google directory sync (D-260): the service account's two settings, two pages, and four columns added at the end of tblDirectorySync (which directory, nightly on/off, who ran last, last hand run). Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDirectorySync' AND COLUMN_NAME = 'syncProvider');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDirectorySync` ADD COLUMN `syncProvider` VARCHAR(10) NOT NULL DEFAULT ''ms365'' COMMENT ''Which company directory this organisation compares with: ms365 or google (D-260)''',
    'SELECT ''column syncProvider already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDirectorySync' AND COLUMN_NAME = 'nightly');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDirectorySync` ADD COLUMN `nightly` TINYINT(1) NOT NULL DEFAULT 1 COMMENT ''Also run by itself every night, while the sync is in Preview or On (D-260)''',
    'SELECT ''column nightly already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDirectorySync' AND COLUMN_NAME = 'lastRunBy');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDirectorySync` ADD COLUMN `lastRunBy` VARCHAR(8) DEFAULT NULL COMMENT ''hand or nightly: who started the last run''',
    'SELECT ''column lastRunBy already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDirectorySync' AND COLUMN_NAME = 'lastHandRunAt');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDirectorySync` ADD COLUMN `lastHandRunAt` DATETIME DEFAULT NULL COMMENT ''When a person last ran this sync by hand, on the database clock; a nightly run in mode on acts only once this is set''',
    'SELECT ''column lastHandRunAt already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 🔑 The Google service account (migration 460). The key file is a SECRET (isSensitive = 1,
--    sealed by SecretSettings, never shown again); the other is the Workspace administrator
--    the robot acts as. Both empty = not set up. An organisation may set its own.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'auth.google.directory.serviceKey', '', '', 1),
    (NULL, 'auth.google.directory.adminEmail', '', '', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/google-directory',      'admin/integrations/google-directory/index.php', 1),
    ('admin/integrations/google-directory/save', 'admin/integrations/google-directory/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('460_google_directory.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
