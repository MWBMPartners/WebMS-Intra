-- =============================================================================
-- Migration 338: who may link a file into Documents is a PERMISSION (D-254)
-- =============================================================================
-- What this changes:
--
--   document_linker   a standard role, "Document Linker", for every
--                     organisation - the role the new permission
--                     `documents.link` (Portal\Core\Capabilities) ships
--                     pointing at. This migration grants it to NOBODY, so out
--                     of the box only administrators link files.
--
-- A ROLE OF THIS KEY MADE BY HAND: marked standard only where nobody holds it
-- (as in migrations 271 and 315).
--
-- SAFE TO RUN TWICE: the role is added only where it is missing, the UPDATE
-- changes nothing the second time, and the migration's own row is written with
-- ON DUPLICATE KEY UPDATE. MySQL 8.0 and MariaDB alike.
-- =============================================================================

INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`, `description`, `isStandard`)
SELECT s.`siteID`, 'document_linker', 'Document Linker',
       'Holds "Link files into Documents": connects their own OneDrive or Google Drive and adds a link to one of their files to the Documents library',
       1
FROM `tblSites` s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblRoles` r
    WHERE r.`siteID` = s.`siteID` AND r.`roleKey` = 'document_linker'
);

UPDATE `tblRoles` r
   SET r.`isStandard` = 1
 WHERE r.`roleKey` = 'document_linker' AND r.`isStandard` <> 1
   AND NOT EXISTS (SELECT 1 FROM `tblUserRoles` ur WHERE ur.`roleID` = r.`roleID`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('338_document_link_permission.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;
