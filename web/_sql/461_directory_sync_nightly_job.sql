-- =============================================================================
-- @file       web/_sql/461_directory_sync_nightly_job.sql
-- @description The nightly directory sync job (D-260): its job token (a secret, seeded empty so the address refuses everybody until a token is made) and its address cron/directory-sync. Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

-- ⏰ cron/directory-sync is called by the customer's scheduler once a night. An empty stored
--    token ALWAYS answers 403, so the address is inert until a token is made on
--    Admin, Scheduled jobs. Public (isProtected = 0) like every other cron address: the token is the gate.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'directorysync.cron_token', '', '', 1)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('cron/directory-sync', 'cron/directory-sync.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('461_directory_sync_nightly_job.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
