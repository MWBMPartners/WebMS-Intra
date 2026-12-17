-- =============================================================================
-- 337_chat_alerts.sql
-- Chat alerts: the queue behind `Portal\Core\ChatAlerts`
-- =============================================================================
-- An organisation's administrator can paste a Microsoft Teams (Workflows),
-- Slack or Google Chat incoming-webhook address, tick which kinds of event
-- post to it (announcements, urgent alerts, rota changes) and send a test
-- message. The portal queues each note here, sends it at once, and
-- `cron/webhook-retry.php` tries a failed one again (the same backoff as an
-- outgoing webhook: 60 seconds doubling, capped at six hours, dead after six
-- tries). Delivered and dead rows are deleted after 30 days.
--
-- WHAT IS DELIBERATELY NOT HERE. The channel's address is a SECRET and is
-- never kept in this table: it lives in the organisation's own `tblSettings`
-- row `chatAlerts.address` (secret mark set, encrypted by
-- `SecretSettings::seal()`), written only by Admin, Integrations, Chat alerts.
-- No settings row is seeded: a missing row IS "not set up". A retry reads the
-- organisation's CURRENT address, so a replaced address is used and a removed
-- one ends the queue. `reason` is one word from `SafeFetch::POST_REASONS` (or
-- `not-set-up`), never the other company's reply and never any part of the
-- address. The note itself is public words only: an announcement's title, a
-- rota role and day, an urgent broadcast's text; see ChatAlerts::KINDS.
--
-- Replays as a no-op: CREATE TABLE IF NOT EXISTS (standard on MySQL and
-- MariaDB) and the idempotent tblMigrations self-record.
--
-- @package   Portal\Database
-- @author    MWBM Partners Ltd (t/a MWservices)
-- @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
-- @license   All Rights Reserved
-- @version   1.0.0
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblChatAlerts` (
    `alertID`       BIGINT       NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL,
    `kind`          VARCHAR(30)  NOT NULL COMMENT 'One of ChatAlerts::KINDS: announcements, urgent_alerts, rota_changes',
    `title`         VARCHAR(200) NOT NULL,
    `body`          VARCHAR(1000) NOT NULL DEFAULT '',
    `linkUrl`       VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'The portal''s own address for the thing; empty when the portal has no address to give',
    `status`        ENUM('pending','delivered','failed','dead') NOT NULL DEFAULT 'pending',
    `attemptCount`  INT          NOT NULL DEFAULT 0,
    `lastAttemptAt` DATETIME     DEFAULT NULL,
    `nextRetryAt`   DATETIME     DEFAULT NULL COMMENT 'Earliest time the retry sweep may try again (exponential backoff)',
    `responseCode`  INT          DEFAULT NULL,
    `reason`        VARCHAR(30)  DEFAULT NULL COMMENT 'Why the last attempt failed: ONE word from SafeFetch::POST_REASONS, or not-set-up. NULL when delivered. Never the reply and never the address',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`alertID`),
    KEY `idx_ca_retry` (`status`, `nextRetryAt`),
    KEY `idx_ca_site`  (`siteID`, `createdAt`),
    CONSTRAINT `fk_ca_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 🗺️ Admin pages for chat alerts (protected: the pages check for an administrator themselves).
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/chat-alerts',      'admin/integrations/chat-alerts/index.php', 1),
    ('admin/integrations/chat-alerts/save', 'admin/integrations/chat-alerts/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 🗺️ The help page for chat alerts (public route, like the other help pages).
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('help/chat-alerts', 'help/chat-alerts.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('337_chat_alerts.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
