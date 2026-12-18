-- =============================================================================
-- @file       web/_sql/485_chat_alert_retry.sql
-- @description Chat alerts: a notice that could not be delivered because the
--              chat service was unreachable or too slow is kept here and tried
--              again later (60 seconds, doubling, at most 6 hours apart, six
--              tries, then dropped). The row holds NO words: only which
--              channel, which notice key, a fixed "kind" word and a whole-number
--              count, from which the same fixed words are built again. It never
--              holds the channel's address (that is read from the channel when
--              the retry runs) and no person's details.
--              Swept by the existing webhook retry job; no new scheduled job.
--              Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblChatAlertRetry` (
    `retryID`       INT         NOT NULL AUTO_INCREMENT,
    `channelID`     INT         NOT NULL,
    `eventKey`      VARCHAR(40) NOT NULL COMMENT 'A key of ChatAlerts::EVENTS',
    `kindWord`      VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'One of the fixed kind words, or empty',
    `countValue`    INT         DEFAULT NULL COMMENT 'A whole number for notices that say how many',
    `attemptCount`  INT         NOT NULL DEFAULT 1 COMMENT 'Tries made so far',
    `nextRetryAt`   DATETIME    NOT NULL COMMENT 'A moment, in UTC',
    `createdAt`     DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'A moment, in UTC',
    PRIMARY KEY (`retryID`),
    KEY `idx_car_due` (`nextRetryAt`),
    KEY `idx_car_channel` (`channelID`),
    CONSTRAINT `fk_car_channel` FOREIGN KEY (`channelID`) REFERENCES `tblChatAlertChannel`(`channelID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblMigrations` (`filename`) VALUES ('485_chat_alert_retry.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
