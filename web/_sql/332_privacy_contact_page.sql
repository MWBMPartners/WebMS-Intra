-- =============================================================================
-- @file       web/_sql/332_privacy_contact_page.sql
-- @description The page "Who is responsible for personal data" (#1236): its two
--              addresses, and the setting that holds the chosen contact person
--              for the Privacy page (empty: nobody is named). Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/settings/privacy-contact',      'admin/settings/privacy-contact/index.php', 1),
    ('admin/settings/privacy-contact/save', 'admin/settings/privacy-contact/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
SELECT 'privacy.contactPerson', '', 0, ''
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `tblSettings` WHERE `settingKey` = 'privacy.contactPerson' AND `siteID` IS NULL
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('332_privacy_contact_page.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
