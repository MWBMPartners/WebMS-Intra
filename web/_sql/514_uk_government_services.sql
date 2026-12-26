-- =============================================================================
-- Migration 514: UK government services, the switches and the page (D-291, D-292)
-- =============================================================================
-- Path:        web/_sql/514_uk_government_services.sql
-- Description: The installation-wide defaults for the five UK government
--              services that are built (everything OFF), the installation-only
--              switch for sharing the installation's Ordnance Survey key with
--              the paid OS Places service (OFF), and the three addresses of
--              the admin page. An organisation's own "enabled" row is written
--              by its administrator on the page, so none is seeded here. The
--              Ordnance Survey key itself is not seeded: it is created, sealed,
--              when somebody saves one (OsKey).
-- Safe to run twice: every row is written with ON DUPLICATE KEY UPDATE.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'ukgov.bankHolidays.withheld', '0', '0', 0),
    (NULL, 'ukgov.govUkSearch.withheld', '0', '0', 0),
    (NULL, 'ukgov.govUkContent.withheld', '0', '0', 0),
    (NULL, 'ukgov.osNames.withheld', '0', '0', 0),
    (NULL, 'ukgov.osPlaces.withheld', '0', '0', 0),
    (NULL, 'ukgov.bankHolidays.enabled', '0', '0', 0),
    (NULL, 'ukgov.govUkSearch.enabled', '0', '0', 0),
    (NULL, 'ukgov.govUkContent.enabled', '0', '0', 0),
    (NULL, 'ukgov.osNames.enabled', '0', '0', 0),
    (NULL, 'ukgov.osPlaces.enabled', '0', '0', 0),
    (NULL, 'ukgov.osPlaces.shareWithOrganisations', '0', '0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/uk-services',      'admin/integrations/uk-services/index.php', 1),
    ('admin/integrations/uk-services/save', 'admin/integrations/uk-services/save.php',  1),
    ('admin/integrations/uk-services/test', 'admin/integrations/uk-services/test.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('514_uk_government_services.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
