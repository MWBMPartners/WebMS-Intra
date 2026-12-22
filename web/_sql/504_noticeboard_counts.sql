-- Path: _sql/504_noticeboard_counts.sql
-- Migration 504: daily totals of how often each notice is looked at (#1257, batch B3; D-279).
--   One row per notice, per day on the ORGANISATION'S own calendar, per kind of look:
--     open  the notice was opened on the members' board
--     page  its public page was viewed
--     scan  its public page was opened from a QR code (the address carries ?via=qr)
--     link  the event-page / "find out more" link was followed
--     ics   its calendar file or one-page PDF was downloaded
--   A row holds ONLY numbers. There is no person, no internet address, no browser description, no
--   referrer and no cookie value anywhere in it, by design (D-279: "daily totals per notice only,
--   nothing about who looked"). The rows are kept 13 months and then deleted by the nightly
--   retention sweep. Files reach a server before anybody presses "Run migrations": the readers and
--   writers (Portal\Core\NoticeboardCounts) ask whether the table exists first.
--   api.noticeboard.count.enabled switches the board's counting address on (default on).
-- Safe to run twice.

CREATE TABLE IF NOT EXISTS `tblNoticeboardCounts` (
    `siteID`   INT NOT NULL COMMENT 'The notice''s organisation.',
    `posterID` INT NOT NULL COMMENT 'The notice (tblNoticeboardPosters.posterID). The rows go with the notice.',
    `day`      DATE NOT NULL COMMENT 'A DAY ON THE ORGANISATION''S OWN CALENDAR (its time zone at the moment of the look), not a UTC day. Nothing finer than the day is kept.',
    `kind`     ENUM('open','page','scan','link','ics') NOT NULL COMMENT 'What kind of look: opened on the board, public page, QR scan, event link followed, calendar file or PDF downloaded.',
    `total`    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'How many times that day. A bare count: no person, internet address, browser, referrer or cookie is stored anywhere (D-279).',
    PRIMARY KEY (`posterID`, `day`, `kind`),
    KEY `idx_nbcount_site_day` (`siteID`, `day`),
    CONSTRAINT `fk_nbcount_site`   FOREIGN KEY (`siteID`)   REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbcount_poster` FOREIGN KEY (`posterID`) REFERENCES `tblNoticeboardPosters` (`posterID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Daily view totals per noticeboard notice (#1257, D-279). Numbers only, kept 13 months. Written only through Portal\\Core\\NoticeboardCounts.';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api.noticeboard.count.enabled', 'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('504_noticeboard_counts.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
