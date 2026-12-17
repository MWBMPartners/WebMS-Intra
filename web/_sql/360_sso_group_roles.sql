-- =============================================================================
-- @file       web/_sql/360_sso_group_roles.sql
-- @description Roles from Microsoft sign-in groups. Two tables (the mapping an
--              administrator writes, and the portal's memory of what it handed
--              out), four addresses and two settings, per organisation, OFF by
--              default. Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

-- 🔑 Sign-in groups → roles (migration 360). Microsoft group ids (carried in the
--    sign-in token) are mapped to portal roles, per organisation. OFF by default.
--    `tblSsoGroupRoleMap` is what an administrator wrote; `tblSsoGroupRoleGrant`
--    is the portal's own memory of which role holdings it handed out (state
--    'applied') or would hand out / take away in preview ('would_add',
--    'would_remove'), so a role an administrator gave by hand is never touched.
CREATE TABLE IF NOT EXISTS `tblSsoGroupRoleMap` (
    `mapID`       INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL,
    `provider`    VARCHAR(20)  NOT NULL DEFAULT 'ms365' COMMENT 'Which sign-in the group comes from: ms365 today (google is not built)',
    `groupRef`    VARCHAR(128) NOT NULL COMMENT 'The provider''s own id for the group (a Microsoft group object id), lower case',
    `groupLabel`  VARCHAR(150) DEFAULT NULL COMMENT 'A name the administrator typed to remember it by; never read by the sign-in',
    `roleKey`     VARCHAR(50)  NOT NULL COMMENT 'The role this group gives (tblRoles.roleKey in the same organisation)',
    `createdByID` INT          DEFAULT NULL,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`mapID`),
    UNIQUE KEY `uq_ssomap` (`siteID`, `provider`, `groupRef`, `roleKey`),
    KEY `idx_ssomap_creator` (`createdByID`),
    CONSTRAINT `fk_ssomap_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ssomap_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblSsoGroupRoleGrant` (
    `grantID`  INT         NOT NULL AUTO_INCREMENT,
    `siteID`   INT         NOT NULL,
    `userID`   INT         NOT NULL,
    `roleID`   INT         NOT NULL,
    `provider` VARCHAR(20) NOT NULL DEFAULT 'ms365',
    `state`    VARCHAR(12) NOT NULL DEFAULT 'applied' COMMENT 'applied | would_add | would_remove',
    `seenAt`   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the portal last saw this, on the database clock',
    PRIMARY KEY (`grantID`),
    UNIQUE KEY `uq_ssograntstate` (`siteID`, `userID`, `roleID`, `state`),
    KEY `idx_ssogrant_user` (`userID`),
    KEY `idx_ssogrant_role` (`roleID`),
    CONSTRAINT `fk_ssogrant_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ssogrant_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ssogrant_role` FOREIGN KEY (`roleID`) REFERENCES `tblRoles`(`roleID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/sso-groups',         'admin/integrations/sso-groups/index.php',    1),
    ('admin/integrations/sso-groups/save',    'admin/integrations/sso-groups/save.php',     1),
    ('admin/integrations/sso-guide/microsoft', 'admin/integrations/sso-guide/microsoft.php', 1),
    ('admin/integrations/sso-guide/google',   'admin/integrations/sso-guide/google.php',    1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'auth.ssoGroups.mode',             'off', 'off', 0),
    (NULL, 'auth.ssoGroups.absentMeansNone',  '0',   '0',   0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('360_sso_group_roles.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

