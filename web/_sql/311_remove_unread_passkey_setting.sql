-- =============================================================================
-- Migration 311: remove a setting nothing reads (people sweep P10)
-- =============================================================================
-- WHAT IT DOES. Deletes `auth.passkeySupport`. It was seeded as 'false' and
-- read by nothing: passkeys work whatever it says, so on the Settings page it
-- was a switch that changed nothing and seemed to say passkeys were off.
--
-- SAFE TO RUN TWICE. The second run matches nothing.
--
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

DELETE FROM `tblSettings` WHERE `settingKey` = 'auth.passkeySupport';

INSERT INTO `tblMigrations` (`filename`) VALUES ('311_remove_unread_passkey_setting.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
