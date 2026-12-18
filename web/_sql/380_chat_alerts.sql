-- =============================================================================
-- @file       web/_sql/380_chat_alerts.sql
-- @description Chat alerts: short notices posted into a team chat channel
--              (Microsoft Teams, Slack or Google Chat) through the channel's
--              incoming webhook address. One row per channel. The address is a
--              SECRET (anybody holding it can post into the channel) so it is
--              kept sealed with SecretSettings::seal(), never shown again.
--              `eventKeys` is a comma list of the notices the channel gets;
--              a new channel has none (everything is off until chosen).
--              `lastResult` is ONE fixed word from ChatAlerts::RESULT_WORDS,
--              never anything the chat service said. The table holds no
--              person's details and no account number.
--              The app itself ships OFF (chatAlerts.enabled = 0).
--              Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblChatAlertChannel` (
    `channelID`     INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `channelLabel`  VARCHAR(100) NOT NULL COMMENT 'What the administrator calls this channel, for the admin page only',
    `service`       VARCHAR(20)  NOT NULL COMMENT 'teams, slack or googlechat',
    `webhookSealed` TEXT         NOT NULL COMMENT 'The incoming webhook address, sealed with SecretSettings::seal(); a secret',
    `eventKeys`     VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'Comma list of ChatAlerts::EVENTS keys this channel is told about',
    `isActive`      TINYINT(1)   NOT NULL DEFAULT 1,
    `lastResult`    VARCHAR(20)  DEFAULT NULL COMMENT 'One word from ChatAlerts::RESULT_WORDS',
    `lastAttemptAt` DATETIME     DEFAULT NULL COMMENT 'A moment, in UTC',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`channelID`),
    KEY `idx_cac_site` (`siteID`, `isActive`),
    CONSTRAINT `fk_cac_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/chat-alerts',      'admin/integrations/chat-alerts/index.php', 1),
    ('admin/integrations/chat-alerts/save', 'admin/integrations/chat-alerts/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'chatAlerts.enabled',     '0', '0', 0),
    (NULL, 'chatAlerts.displayName', 'Chat alerts', 'Chat alerts', 0),
    (NULL, 'chatAlerts.displayIcon', 'fa-solid fa-comment-dots', 'fa-solid fa-comment-dots', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('380_chat_alerts.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
