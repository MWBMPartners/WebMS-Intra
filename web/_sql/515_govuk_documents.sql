-- =============================================================================
-- Migration 515: a GOV.UK page in Documents (D-291, D-292; package U3)
-- =============================================================================
-- Path:        web/_sql/515_govuk_documents.sql
-- Description: A document can now be a link to a public page on the GOV.UK
--              website (its linkService is `govuk`). Three new, empty-able
--              columns on tblDocuments keep what GOV.UK last said about it:
--                sourceChangedAtUtc   when GOV.UK says it last changed the page (a real moment, UTC)
--                sourceCheckedAtUtc   when this portal last asked GOV.UK (UTC)
--                sourceState          live, changed, withdrawn, moved or gone
--              Every existing row keeps all three empty. Also the three
--              protected addresses of the "Add a GOV.UK page" screens.
-- Safe to run twice: each column is added only when missing; rows are written
-- with ON DUPLICATE KEY UPDATE.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDocuments' AND COLUMN_NAME = 'sourceChangedAtUtc');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDocuments` ADD COLUMN `sourceChangedAtUtc` DATETIME DEFAULT NULL COMMENT ''GOV.UK page: when GOV.UK says it last changed it (a real moment, UTC; migration 515)'' AFTER `linkService`',
    'SELECT ''column sourceChangedAtUtc already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDocuments' AND COLUMN_NAME = 'sourceCheckedAtUtc');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDocuments` ADD COLUMN `sourceCheckedAtUtc` DATETIME DEFAULT NULL COMMENT ''GOV.UK page: when this portal last asked GOV.UK about it (UTC)'' AFTER `sourceChangedAtUtc`',
    'SELECT ''column sourceCheckedAtUtc already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDocuments' AND COLUMN_NAME = 'sourceState');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDocuments` ADD COLUMN `sourceState` VARCHAR(20) DEFAULT NULL COMMENT ''GOV.UK page, as of the last check: live, changed, withdrawn, moved or gone'' AFTER `sourceCheckedAtUtc`',
    'SELECT ''column sourceState already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('documents/govuk',         'documents/govuk/index.php',   1),
    ('documents/govuk/save',    'documents/govuk/save.php',    1),
    ('documents/govuk/recheck', 'documents/govuk/recheck.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('515_govuk_documents.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
