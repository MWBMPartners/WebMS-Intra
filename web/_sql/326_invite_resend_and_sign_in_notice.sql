-- =============================================================================
-- @file       web/_sql/326_invite_resend_and_sign_in_notice.sql
-- @description Two things for the first pilot: the address behind "Send again"
--              on the Invitations page, and the setting that holds an
--              organisation's own notice for the sign-in page (empty means the
--              portal's usual sentence). Safe to run twice; a notice already
--              saved is never touched.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('invites/resend', 'invites/resend.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.signin.notice', '', '', 0)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('326_invite_resend_and_sign_in_notice.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
