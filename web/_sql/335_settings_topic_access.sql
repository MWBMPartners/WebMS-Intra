-- =============================================================================
-- 335_settings_topic_access.sql
--
-- Handing a topic of the Settings area to roles and named people (#1240).
--
-- Roles need nothing new: they are stored in tblCapabilityMap (migration 243).
-- This adds the table for NAMED PEOPLE, and the one new address the "Who can
-- change these?" card saves through. Nobody is given anything by running it.
--
-- The link to tblUserSites is the same one tblUserRoles has: a person removed
-- from the organisation loses what they were handed there with the membership.
-- Every part of the unique key is NOT NULL (#487).
--
-- Safe to run more than once.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblCapabilityUserGrant` (
    `grantID`       INT         NOT NULL AUTO_INCREMENT,
    `siteID`        INT         NOT NULL COMMENT 'The organisation the person was given it in',
    `capabilityKey` VARCHAR(64) NOT NULL COMMENT 'A key from Capabilities::CAPABILITIES that declares userGrantable, e.g. settings.topic.church',
    `userID`        INT         NOT NULL COMMENT 'The person it was given to',
    `grantedByID`   INT         DEFAULT NULL COMMENT 'The administrator who gave it, or empty where that account has since been erased or removed',
    `grantedAtUtc`  DATETIME    NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP()',
    PRIMARY KEY (`grantID`),
    UNIQUE KEY `uq_capusergrant_site_cap_user` (`siteID`, `capabilityKey`, `userID`),
    KEY `idx_capusergrant_user_site` (`userID`, `siteID`),
    KEY `idx_capusergrant_granter` (`grantedByID`),
    CONSTRAINT `fk_capusergrant_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_capusergrant_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_capusergrant_membership` FOREIGN KEY (`userID`, `siteID`) REFERENCES `tblUserSites`(`userID`, `siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_capusergrant_granter` FOREIGN KEY (`grantedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='A capability given to one named person in one organisation. Today only the settings.topic.* capabilities can be (#1240)';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('settings/topic-access', 'settings/topic-access.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('335_settings_topic_access.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
