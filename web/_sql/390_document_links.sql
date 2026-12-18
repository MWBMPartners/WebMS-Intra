-- =============================================================================
-- @file       web/_sql/390_document_links.sql
-- @description Documents can now be a LINK to a file or folder that lives in
--              SharePoint, OneDrive or Google Drive, instead of an uploaded
--              copy. Three new columns on tblDocuments:
--                kind        'file' (every existing row) or 'link'
--                linkUrl     the share address (only for kind = 'link')
--                linkService sharepoint | onedrive | googledrive | googledocs
--              A link row has no file on disk: fileName and filePath hold the
--              empty string (they stay NOT NULL, so no existing reader changes)
--              and fileSize is 0. Existing rows are untouched ('file' default).
--              Safe to run twice (each column is added only when missing).
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDocuments' AND COLUMN_NAME = 'kind');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDocuments` ADD COLUMN `kind` ENUM(''file'',''link'') NOT NULL DEFAULT ''file'' COMMENT ''file = an uploaded copy; link = a share address in SharePoint, OneDrive or Google Drive (migration 390)'' AFTER `eventID`',
    'SELECT ''column kind already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDocuments' AND COLUMN_NAME = 'linkUrl');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDocuments` ADD COLUMN `linkUrl` VARCHAR(1000) DEFAULT NULL COMMENT ''Share address when kind = link; judged again by DocumentLinks::openAddress() every time it is shown'' AFTER `kind`',
    'SELECT ''column linkUrl already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDocuments' AND COLUMN_NAME = 'linkService');
SET @s := IF(@c = 0,
    'ALTER TABLE `tblDocuments` ADD COLUMN `linkService` VARCHAR(20) DEFAULT NULL COMMENT ''sharepoint, onedrive, googledrive or googledocs when kind = link'' AFTER `linkUrl`',
    'SELECT ''column linkService already exists; skipping'' AS info');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

INSERT INTO `tblMigrations` (`filename`) VALUES ('390_document_links.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
