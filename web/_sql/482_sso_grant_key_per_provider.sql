-- =============================================================================
-- @file       web/_sql/482_sso_grant_key_per_provider.sql
-- @description Sign-in group notes: the one-note-per-person-per-role key now includes the provider, so a Microsoft preview note and a Google one for the same role no longer collide. Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

-- Drop and add in ONE statement: the key's first column (siteID) also serves a
-- foreign key, and MySQL refuses to drop it on its own.
SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSsoGroupRoleGrant'
             AND INDEX_NAME = 'uq_ssograntstate' AND COLUMN_NAME = 'provider');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblSsoGroupRoleGrant` DROP INDEX `uq_ssograntstate`, ADD UNIQUE KEY `uq_ssograntstate` (`siteID`, `userID`, `roleID`, `provider`, `state`)',
    'SELECT ''key uq_ssograntstate already includes provider; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO `tblMigrations` (`filename`) VALUES ('482_sso_grant_key_per_provider.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
