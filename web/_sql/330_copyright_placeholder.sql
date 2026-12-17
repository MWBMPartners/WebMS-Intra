-- =============================================================================
-- @file       web/_sql/330_copyright_placeholder.sql
-- @description The install script stored the word "Organisation" as the first
--              organisation's copyright name, and nothing ever replaced it, so
--              every page's footer read "Organisation" instead of the name
--              typed at installation (#1225). Empty means "use the
--              organisation's name". A name anybody typed is not touched.
--              Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

-- BINARY: the column ignores capitals, and only the exact seeded word is ours.
UPDATE `tblSites` SET `copyrightOrg` = NULL WHERE BINARY `copyrightOrg` = 'Organisation';

INSERT INTO `tblMigrations` (`filename`) VALUES ('330_copyright_placeholder.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
