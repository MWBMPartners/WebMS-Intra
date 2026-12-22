-- =============================================================================
-- @file       web/_sql/494_rota_feed_token.sql
-- @description A member's secret calendar link for their own rota duties (D-272,
--              #1263 M19): the table that holds only a fingerprint of the link,
--              and the two addresses (the calendar file, which needs no sign-in
--              because the secret is the key, and the page that makes or stops a
--              link). Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblRotaFeedToken` (
    `tokenID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL COMMENT 'The organisation whose duties the link lists',
    `userID`       INT          NOT NULL COMMENT 'The person whose duties the link lists; a person has at most one link per organisation',
    `tokenHash`    CHAR(64)     NOT NULL COMMENT 'SHA-256 fingerprint of the secret link. The link itself is shown once, to the member, and never stored (D-272)',
    `createdAtUtc` DATETIME     NOT NULL COMMENT 'A moment, in UTC: written from UTC_TIMESTAMP() by RotaFeed',
    PRIMARY KEY (`tokenID`),
    UNIQUE KEY `uq_rft_site_user` (`siteID`, `userID`),
    UNIQUE KEY `uq_rft_hash` (`tokenHash`),
    KEY `idx_rft_user` (`userID`),
    CONSTRAINT `fk_rft_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_rft_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='A member''s secret link to a calendar of their own rota duties (D-272). Written only by Portal\\Core\\RotaFeed.';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('rota.ics',        'rota/feed.php',      0),
    ('rota/feed-save',  'rota/feed-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('494_rota_feed_token.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
