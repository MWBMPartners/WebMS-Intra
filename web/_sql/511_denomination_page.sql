-- =============================================================================
-- Migration 511: the Denomination settings page (D-294)
-- =============================================================================
-- Path:        web/_sql/511_denomination_page.sql
-- Description: Registers the two addresses of Admin, Settings, Denomination:
--              the page itself and its save handler. NO setting row is seeded
--              on purpose: an organisation's denomination (org.denomination)
--              and day of worship (org.worshipDay) live in the organisation's
--              OWN settings row, and "no row" means "not chosen, nothing
--              changes". An installation-wide row would be inherited by every
--              church on the installation.
-- Safe to run twice: the routes are written with ON DUPLICATE KEY UPDATE.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/settings/denomination',      'admin/settings/denomination/index.php', 1),
    ('admin/settings/denomination/save', 'admin/settings/denomination/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('511_denomination_page.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
