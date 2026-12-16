-- =============================================================================
-- Migration 312: the setting that requires two-step sign-in for administrators
-- =============================================================================
-- WHAT IT DOES. Adds `auth.twoStep.requireAdmins`, installation-wide, set to
-- '0' (off), so that upgrading changes nothing for anybody. See D-241 and
-- web/_core/AdminTwoStep.php for what switching it on does.
--
-- SAFE TO RUN TWICE. An existing row is left as it is, whatever it holds.
--
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'auth.twoStep.requireAdmins', '0', '0', 0)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('312_admin_two_step_setting.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
