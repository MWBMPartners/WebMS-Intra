-- =============================================================================
-- 483_sso_group_gate.sql
--
-- "Only people in these Microsoft groups may sign in with Microsoft", per
-- organisation (see web/_core/SsoGroupGate.php).
--
--   A. tblSsoGroupAllow - the listed directory groups. Holds no personal data
--      (a group is the organisation's own object); createdByID says who added
--      it and empties if that account is erased.
--   B. Two addresses for its page (admin/integrations/sso-gate and /save).
--   C. The installation default for `auth.sso.groupGate.enabled`, '0' (off).
--      Nothing is switched on by running this.
--
-- Safe to run more than once. No MariaDB-only DDL.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblSsoGroupAllow` (
    `allowID`     INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL COMMENT 'The organisation this list belongs to',
    `provider`    VARCHAR(20)  NOT NULL DEFAULT 'ms365' COMMENT 'Which sign-in carries the group list. Only ms365 is supported',
    `groupKey`    VARCHAR(64)  NOT NULL COMMENT 'The directory group''s object ID (a GUID, lower case)',
    `groupLabel`  VARCHAR(100) DEFAULT NULL COMMENT 'The administrator''s own name for the group, for reading only',
    `createdByID` INT          DEFAULT NULL COMMENT 'The administrator who added it; empty once that account is erased',
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`allowID`),
    UNIQUE KEY `uq_ssoga_site_group` (`siteID`, `provider`, `groupKey`),
    KEY `idx_ssoga_creator` (`createdByID`),
    CONSTRAINT `fk_ssoga_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ssoga_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Directory groups whose members may sign in with Microsoft, per organisation';

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
SELECT 'auth.sso.groupGate.enabled', '0', 0, '0'
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `tblSettings` WHERE `settingKey` = 'auth.sso.groupGate.enabled' AND `siteID` IS NULL
);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/sso-gate',      'admin/integrations/sso-gate/index.php', 1),
    ('admin/integrations/sso-gate/save', 'admin/integrations/sso-gate/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('483_sso_group_gate.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
