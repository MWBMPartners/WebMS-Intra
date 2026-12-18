-- =============================================================================
-- @file       web/_sql/336_first_run_choose_apps.sql
-- @description The "Choose the apps you use" step of the set-up checklist
--              (#1238): a mark that becomes '1' once an administrator saves an
--              app switch on Admin, Apps. Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
SELECT 'portal.first_run.steps.choose_apps', '0', 0, '0'
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `tblSettings` WHERE `settingKey` = 'portal.first_run.steps.choose_apps' AND `siteID` IS NULL
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('336_first_run_choose_apps.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
