-- =============================================================================
-- @file       web/_sql/463_directory_sync_create_accounts.sql
-- @description Directory sync: an opt-in switch that lets an administrator, by pressing a button on a run's report, make accounts for people the company list has and the portal has not. Off by default. Also the page's address. Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDirectorySync' AND COLUMN_NAME = 'createAccounts');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDirectorySync` ADD COLUMN `createAccounts` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = an administrator may press Create accounts on a hand run''''s report (migration 463)''',
    'SELECT ''column createAccounts already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/directory-sync/create', 'admin/integrations/directory-sync/create.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('463_directory_sync_create_accounts.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
