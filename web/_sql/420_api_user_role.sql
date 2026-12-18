-- =============================================================================
-- Migration 420: the "API User" role, for people designated to read the API
--                documentation (D-250)
-- =============================================================================
-- What this changes:
--
--   api_user   a standard role, "API User", for every organisation - the role
--              the new permission `api.docs` (Portal\Core\Capabilities) ships
--              pointing at. This migration grants it to NOBODY: out of the box
--              only administrators (and holders of an API key, for the
--              description) read the API documentation, exactly as before.
--
-- A ROLE OF THIS KEY MADE BY HAND: the permission matches a role by its KEY, so
-- as in migrations 271 and 315 such a role is marked standard only where
-- nobody holds it; one somebody does hold is left exactly as it is.
--
-- SAFE TO RUN TWICE: the role is added only where it is missing, the UPDATE
-- changes nothing the second time, and the migration's own row is written with
-- ON DUPLICATE KEY UPDATE. MySQL 8.0 and MariaDB alike.
-- =============================================================================

INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`, `description`, `isStandard`)
SELECT s.`siteID`, 'api_user', 'API User',
       'Holds "Read the API documentation": can open the API documentation page and read how to use the API',
       1
FROM `tblSites` s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblRoles` r
    WHERE r.`siteID` = s.`siteID` AND r.`roleKey` = 'api_user'
);

UPDATE `tblRoles` r
   SET r.`isStandard` = 1
 WHERE r.`roleKey` = 'api_user' AND r.`isStandard` <> 1
   AND NOT EXISTS (SELECT 1 FROM `tblUserRoles` ur WHERE ur.`roleID` = r.`roleID`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('420_api_user_role.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;
