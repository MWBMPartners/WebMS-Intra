-- =============================================================================
-- Migration 310: the failed sign-ins allowed from one address (people sweep P8)
-- =============================================================================
-- WHAT IT DOES. Raises `auth.rateLimit.maxAttempts` from 5 to 25. Everybody on
-- one hall's or office's Wi-Fi is the same address to the portal, so five
-- mistyped passwords between them used to shut all of them out for 15 minutes.
-- The limit on tries at ONE sign-in name (10) is not changed.
--
-- WHAT IT LEAVES ALONE. A value an administrator has chosen: the row is
-- changed only while it still holds the old shipped value, 5. An installation
-- that deliberately typed 5 cannot be told apart from one that never looked,
-- and is raised too; it can be set back on the Settings page.
--
-- SAFE TO RUN TWICE. The second run matches nothing.
--
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

UPDATE `tblSettings`
SET `settingValue` = '25'
WHERE `settingKey` = 'auth.rateLimit.maxAttempts'
  AND `siteID` IS NULL
  AND `settingValue` = '5';

UPDATE `tblSettings`
SET `defaultValue` = '25'
WHERE `settingKey` = 'auth.rateLimit.maxAttempts'
  AND `siteID` IS NULL
  AND `defaultValue` = '5';

INSERT INTO `tblMigrations` (`filename`) VALUES ('310_sign_in_address_limit.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
