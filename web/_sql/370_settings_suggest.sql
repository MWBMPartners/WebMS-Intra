-- =============================================================================
-- @file       web/_sql/370_settings_suggest.sql
-- @description The on/off switch for the lookup behind the auto-suggest boxes on
--              the Settings pages (`GET /api/users/suggest`, roles, people and
--              venues). Safe to run twice. Ships on, like the other read-only
--              administrator lookups; the endpoint itself only answers a signed-in
--              administrator.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api.users.suggest.enabled', 'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);
