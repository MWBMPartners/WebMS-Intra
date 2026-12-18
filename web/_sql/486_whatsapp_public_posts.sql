-- =============================================================================
-- @file       web/_sql/486_whatsapp_public_posts.sql
-- @description WhatsApp public messages: a message meant for a WhatsApp
--              community or channel is written here, waits for a person who
--              holds the whatsapp.approve permission, and only once approved
--              is shown ready to copy. The portal never sends it: WhatsApp
--              offers no way to post into a community or channel. The writer
--              may not approve their own message unless the organisation has
--              switched whatsapp.selfApprove on (ships OFF).
--              Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblWhatsAppPublicPost` (
    `postID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `bodyText`      VARCHAR(1000) NOT NULL COMMENT 'The organisation\'s own public message, as written for a WhatsApp community or channel; checked by a person before anybody may copy it',
    `status`        VARCHAR(12)  NOT NULL DEFAULT 'pending' COMMENT 'pending, approved, rejected or withdrawn',
    `requestedByID` INT          DEFAULT NULL,
    `decidedByID`   INT          DEFAULT NULL,
    `decidedAt`     DATETIME     DEFAULT NULL COMMENT 'A moment, in UTC',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`postID`),
    KEY `idx_wapp_site` (`siteID`, `status`),
    CONSTRAINT `fk_wapp_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_wapp_requester` FOREIGN KEY (`requestedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_wapp_decider` FOREIGN KEY (`decidedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/whatsapp-public',      'admin/integrations/whatsapp-public/index.php', 1),
    ('admin/integrations/whatsapp-public/save', 'admin/integrations/whatsapp-public/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'whatsapp.selfApprove', '0', '0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('486_whatsapp_public_posts.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
