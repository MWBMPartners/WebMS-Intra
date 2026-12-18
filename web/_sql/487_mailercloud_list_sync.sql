-- =============================================================================
-- @file       web/_sql/487_mailercloud_list_sync.sql
-- @description Mailercloud list syncing: members who ticked the newsletter
--              choice are added to ONE Mailercloud list, and removed again
--              when they untick it, leave, or are erased. Two tables:
--              tblMailercloudSetup (one row per organisation: switch, sealed
--              key, list) and tblMailercloudMember (who has been sent, and
--              the address sent, so the same person can be removed even
--              after changing their address). Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblMailercloudSetup` (
    `siteID`       INT          NOT NULL,
    `isActive`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = the portal may send opted-in members to Mailercloud. Ships 0.',
    `apiKeySealed` TEXT         DEFAULT NULL COMMENT 'The organisation\'s Mailercloud key, scrambled by SecretSettings; never shown back',
    `listId`       VARCHAR(60)  NOT NULL DEFAULT '' COMMENT 'The Mailercloud list opted-in members go to',
    `lastResult`   VARCHAR(20)  NOT NULL DEFAULT '' COMMENT 'One word from Mailercloud::RESULT_WORDS',
    `lastRunAt`    DATETIME     DEFAULT NULL COMMENT 'A moment, in UTC',
    `updatedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`siteID`),
    CONSTRAINT `fk_mcsetup_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblMailercloudMember` (
    `memberRowID`  INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL,
    `userID`       INT          NOT NULL,
    `emailSent`    VARCHAR(255) NOT NULL COMMENT 'The address that was sent to Mailercloud, kept so that exact contact can be removed',
    `sentAt`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'A moment, in UTC',
    PRIMARY KEY (`memberRowID`),
    UNIQUE KEY `uq_mcmember_site_user` (`siteID`, `userID`),
    CONSTRAINT `fk_mcmember_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_mcmember_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/mailercloud',      'admin/integrations/mailercloud/index.php', 1),
    ('admin/integrations/mailercloud/save', 'admin/integrations/mailercloud/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('487_mailercloud_list_sync.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
