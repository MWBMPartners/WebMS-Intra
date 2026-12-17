-- =============================================================================
-- @file       web/_sql/344_teams_meetings.sql
-- @description Microsoft Teams online meetings for calendar events. Each person
--              connects their OWN Microsoft account (the owner's choice:
--              meetings belong to whoever presses the button), so
--              `tblTeamsAccount.userID` is never empty. A meeting is linked to
--              one event in `tblTeamsMeeting`. Teams reuses the Microsoft app
--              registered for "Sign in with Microsoft", so it has no keys of
--              its own: only an on/off switch and the app's name and icon.
--              Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblTeamsAccount` (
    `accountID`            INT          NOT NULL AUTO_INCREMENT,
    `siteID`               INT          NOT NULL DEFAULT 1,
    `userID`               INT          NOT NULL COMMENT 'The person whose Microsoft account this is; there is no organisation-wide Teams account',
    `teamsUserId`          VARCHAR(100) NOT NULL COMMENT 'Microsoft''s own identifier for the account',
    `teamsAccountEmail`    VARCHAR(255) DEFAULT NULL COMMENT 'The Microsoft account''s e-mail or sign-in name',
    `refreshTokenEnc`      TEXT         NOT NULL COMMENT 'Sealed with SecretSettings::seal()',
    `accessTokenEnc`       TEXT         DEFAULT NULL COMMENT 'Sealed with SecretSettings::seal()',
    `accessTokenExpiresAt` DATETIME     DEFAULT NULL COMMENT 'A moment, in UTC',
    `scopes`               VARCHAR(500) DEFAULT NULL,
    `createdAt`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`accountID`),
    UNIQUE KEY `uq_ta_site_user` (`siteID`, `userID`),
    KEY `idx_ta_user` (`userID`),
    CONSTRAINT `fk_ta_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_ta_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblTeamsMeeting` (
    `meetingID`      INT           NOT NULL AUTO_INCREMENT,
    `siteID`         INT           NOT NULL DEFAULT 1,
    `eventID`        INT           DEFAULT NULL,
    `accountID`      INT           NOT NULL,
    `teamsMeetingId` VARCHAR(255)  NOT NULL COMMENT 'Microsoft Graph''s identifier for the meeting',
    `joinUrl`        VARCHAR(1000) NOT NULL,
    `subject`        VARCHAR(255)  DEFAULT NULL,
    `createdByID`    INT           DEFAULT NULL,
    `createdAt`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`meetingID`),
    UNIQUE KEY `uq_tm_event` (`eventID`),
    KEY `idx_tm_account` (`accountID`),
    CONSTRAINT `fk_tm_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_tm_account` FOREIGN KEY (`accountID`)   REFERENCES `tblTeamsAccount`(`accountID`) ON DELETE CASCADE,
    CONSTRAINT `fk_tm_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)          ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/teams',              'admin/integrations/teams/index.php',      1),
    ('account/integrations/teams',            'account/integrations/teams/index.php',    1),
    ('account/integrations/teams/connect',    'account/integrations/teams/connect.php',  1),
    ('account/integrations/teams/callback',   'account/integrations/teams/callback.php', 1),
    ('account/integrations/teams/disconnect', 'account/integrations/teams/disconnect.php', 1),
    ('calendar/teams-create',                 'calendar/teams-create.php',               1),
    ('calendar/teams-remove',                 'calendar/teams-remove.php',               1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'teams.enabled',     '0', '0', 0),
    (NULL, 'teams.displayName', 'Microsoft Teams', 'Microsoft Teams', 0),
    (NULL, 'teams.displayIcon', 'fa-brands fa-microsoft', 'fa-brands fa-microsoft', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('344_teams_meetings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
