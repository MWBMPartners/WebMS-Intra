-- =============================================================================
-- Migration 512: the Help Centre page about denominations (D-294, D-295)
-- =============================================================================
-- Path:        web/_sql/512_denomination_help.sql
-- Description: Registers the address of the help page that explains choosing a
--              denomination, what each choice offers, and the places that
--              listen to it. Routes only: nothing is added to anybody's data.
-- Safe to run twice: the route is written with ON DUPLICATE KEY UPDATE.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('help/denomination', 'help/denomination.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('512_denomination_help.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
