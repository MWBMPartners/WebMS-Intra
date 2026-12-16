-- =============================================================================
-- Migration 315: who may change a service plan is a PERMISSION
-- =============================================================================
-- What this changes:
--
--   service_plan_editor   a standard role, "Service Plan Editor", for every
--                         organisation - the role the new permission
--                         `serviceplans.edit` (Portal\Core\Capabilities) ships
--                         pointing at. This migration grants it to NOBODY.
--
-- Until this change every page and handler that creates, edits or publishes a
-- service plan checked only that somebody was signed in, so any member could
-- rewrite any plan and put it on the public web. The handlers now ask for an
-- administrator or a holder of this permission.
--
-- A ROLE OF THIS KEY MADE BY HAND: the permission matches a role by its KEY, so
-- as in migration 271 such a role is marked standard only where nobody holds
-- it; one somebody does hold is left exactly as it is.
--
-- SAFE TO RUN TWICE: the role is added only where it is missing, the UPDATE
-- changes nothing the second time, and the migration's own row is written with
-- ON DUPLICATE KEY UPDATE. MySQL 8.0 and MariaDB alike.
-- =============================================================================

INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`, `description`, `isStandard`)
SELECT s.`siteID`, 'service_plan_editor', 'Service Plan Editor',
       'Holds "Edit and publish service plans": creates and changes the run sheet for a service, and can put it on the public web',
       1
FROM `tblSites` s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblRoles` r
    WHERE r.`siteID` = s.`siteID` AND r.`roleKey` = 'service_plan_editor'
);

UPDATE `tblRoles` r
   SET r.`isStandard` = 1
 WHERE r.`roleKey` = 'service_plan_editor' AND r.`isStandard` <> 1
   AND NOT EXISTS (SELECT 1 FROM `tblUserRoles` ur WHERE ur.`roleID` = r.`roleID`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('315_service_plan_editor_permission.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;
