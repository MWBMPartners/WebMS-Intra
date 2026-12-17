-- =============================================================================
-- @file       web/_sql/519_upgrade_automatic.sql
-- @description The switch for "finish an update by itself" (#1248, D-303), on
--              by default. The portal treats a missing row as on, because this
--              file is itself applied BY an upgrade; the row is here so that a
--              fresh install and an upgraded one hold the same settings.
--              A choice already made is not touched. Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

INSERT IGNORE INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`)
VALUES (NULL, 'portal.upgrade.automatic', '1', '1', 0);

INSERT INTO `tblMigrations` (`filename`) VALUES ('519_upgrade_automatic.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
