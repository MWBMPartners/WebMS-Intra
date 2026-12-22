-- =============================================================================
-- Migration 516: the Help Centre guide to UK government services (D-291, D-292; package U4)
-- =============================================================================
-- Path:        web/_sql/516_help_uk_services.sql
-- Description: Adds the address of the new administrators' guide `help/uk-services`.
--              Like the other administrator guides (migration 440) it is protected
--              (sign-in needed) and the page itself tells a member that it is for
--              administrators.
-- Safe to run twice: ON DUPLICATE KEY UPDATE only restates the target file.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('help/uk-services', 'help/uk-services.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('516_help_uk_services.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
