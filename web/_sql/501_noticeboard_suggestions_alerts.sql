-- Path: _sql/501_noticeboard_suggestions_alerts.sql
-- Migration 501: members suggest noticeboard notices, and opt-in new-notice alerts (#1257, batch B4; D-274, D-275, D-281).
--
-- A suggestion is an ordinary notice row kept as a DRAFT (`isDraft` = 1) that also says who suggested it and where it
-- stands, so every surface that already hides a draft hides it with no change:
--   tblNoticeboardPosters.suggestedByID  the member who suggested it (cleared if that account is erased).
--   tblNoticeboardPosters.suggestState   'waiting' (a manager has not decided) or 'returned' (sent back to the member
--                                        with a note). NULL on every ordinary notice and on an approved one.
--   tblNoticeboardPosters.suggestNote    the manager's note to the member, at most 500 characters.
--   tblNoticeboardPosters.suggestMailedAt  a moment in UTC: when the board's managers were e-mailed about this
--                                        submission (so a suggestion is announced once; sending it back again resets it).
--   tblNoticeboardPosters.alertedAt      a moment in UTC: when the alert sweep first saw this notice live. Marked for
--                                        every notice, whether or not anybody opted in, so a late opt-in never receives
--                                        what was already up. The weekly round-up counts a notice as new after this.
--   tblNoticeboardPosters.pushedAt       a moment in UTC: when the push messages for this notice were sent (NULL = still to
--                                        send; a push is held overnight), so a push goes once per notice.
--   Every notice that is live when this migration first runs is marked as already alerted and pushed, so the first
--   sweep does not tell members about notices that were up before the feature existed.
--   tblNoticeboardUploads.isPending      1 while a member's picture or video belongs to a suggestion nobody has approved.
--                                        Such a file is served only to the member and the board's managers.
-- And one table, tblNoticeboardAlerts: a row IS the member's opt-in for one board (no row, nothing is sent).
-- Settings (installation-wide rows; an organisation's own row wins except where noted):
--   noticeboard.suggestRule         nobody (default) / permission / members: who may suggest a notice.
--   noticeboard.suggestRuleLimit    the LOOSEST rule the installation lets an organisation choose (installation row only).
--   noticeboard.alertMode           A, B or C: when alerts go out (see NoticeboardAlerts).
--   noticeboard.alertModeLocked     1 = the installation's mode is used and an organisation cannot choose its own.
-- Safe to run twice.

-- ── tblNoticeboardPosters: the five columns ──
SET @nb_has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'suggestedByID');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `suggestedByID` INT DEFAULT NULL COMMENT ''The member who suggested this notice (a suggestion is a draft until a manager approves it). NULL on an ordinary notice, and cleared if that account is erased (#1257, D-274).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'suggestState');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `suggestState` ENUM(''waiting'',''returned'') DEFAULT NULL COMMENT ''waiting = a manager has not decided; returned = sent back to the member with suggestNote. NULL on an ordinary or approved notice (#1257, D-281).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'suggestNote');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `suggestNote` VARCHAR(500) DEFAULT NULL COMMENT ''The manager''''s note to the member when a suggestion is sent back. Cleared when the suggestion is approved or sent again (#1257, D-281).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'suggestMailedAt');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `suggestMailedAt` DATETIME DEFAULT NULL COMMENT ''A MOMENT IN UTC (UTC_TIMESTAMP()): when the board''''s managers were e-mailed about this submission. NULL = not yet; cleared each time the member sends it again (#1257, D-281).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'alertedAt');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `alertedAt` DATETIME DEFAULT NULL COMMENT ''A MOMENT IN UTC (UTC_TIMESTAMP()): when the alert sweep first saw this notice live. Set for every notice, opted-in members or not (#1257, D-275).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'pushedAt');
SET @nb_first := IF(@nb_has = 0, 1, 0);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `pushedAt` DATETIME DEFAULT NULL COMMENT ''A MOMENT IN UTC (UTC_TIMESTAMP()): when the push messages for this notice were sent. NULL = still to send (a push is held overnight) (#1257, D-275).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

-- Notices already live before this feature existed are marked as done, once (only the run that adds the column).
SET @nb_sql := IF(@nb_first = 1,
    'UPDATE `tblNoticeboardPosters` SET `alertedAt` = UTC_TIMESTAMP(), `pushedAt` = UTC_TIMESTAMP() WHERE `isDraft` = 0 AND `isDeleted` = 0',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND INDEX_NAME = 'idx_poster_suggester');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD KEY `idx_poster_suggester` (`suggestedByID`, `suggestState`)',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND CONSTRAINT_NAME = 'fk_poster_suggester' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD CONSTRAINT `fk_poster_suggester` FOREIGN KEY (`suggestedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

-- ── tblNoticeboardUploads.isPending ──
SET @nb_has := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardUploads' AND COLUMN_NAME = 'isPending');
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardUploads` ADD COLUMN `isPending` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 while this file belongs to a member''''s suggestion nobody has approved: it is served only to that member and the board''''s managers, never publicly. Cleared on approval (#1257, D-281).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql; EXECUTE nb_stmt; DEALLOCATE PREPARE nb_stmt;

-- ── tblNoticeboardAlerts ──
CREATE TABLE IF NOT EXISTS `tblNoticeboardAlerts` (
    `alertID`         INT        NOT NULL AUTO_INCREMENT,
    `boardID`         INT        NOT NULL,
    `siteID`          INT        NOT NULL COMMENT 'The organisation of the board and of the member''s membership.',
    `userID`          INT        NOT NULL COMMENT 'The member who switched alerts on for this board. A row IS the opt-in: no row, nothing is ever sent.',
    `weeklyEmail`     TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = send this member the weekly round-up e-mail for this board.',
    `pushOnLive`      TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = send this member a push message as a notice on this board goes live.',
    `roundupDay`      TINYINT    DEFAULT NULL COMMENT 'Only where the organisation''s alert mode lets members choose: the weekday of their round-up, 1 = Monday to 7 = Sunday. NULL = the mode''s own day.',
    `lastDigestAtUtc` DATETIME   DEFAULT NULL COMMENT 'A MOMENT IN UTC (UTC_TIMESTAMP()): when this member was last sent the round-up for this board, so it goes at most once in seven days.',
    `createdAtUtc`    DATETIME   NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP().',
    PRIMARY KEY (`alertID`),
    UNIQUE KEY `uq_nbalert_board_user` (`boardID`, `userID`),
    KEY `idx_nbalert_user_site` (`userID`, `siteID`),
    CONSTRAINT `fk_nbalert_board`      FOREIGN KEY (`boardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbalert_user`       FOREIGN KEY (`userID`)            REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbalert_membership` FOREIGN KEY (`userID`, `siteID`)  REFERENCES `tblUserSites` (`userID`, `siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Members who asked to be told of new notices on one noticeboard (#1257, D-275). Opt-in: a row is the choice. Written only through Portal\\Core\\NoticeboardAlerts.';

-- ── addresses and settings ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/suggest',             'noticeboard/suggest.php',             1),
    ('noticeboard/manage/suggestions',  'noticeboard/manage/suggestions.php',  1),
    ('noticeboard/manage/rules',        'noticeboard/manage/rules.php',        1),
    ('noticeboard/alerts',              'noticeboard/alerts.php',              1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'noticeboard.suggestRule',      'nobody',  'nobody',  0),
    (NULL, 'noticeboard.suggestRuleLimit', 'members', 'members', 0),
    (NULL, 'noticeboard.alertMode',        'A',       'A',       0),
    (NULL, 'noticeboard.alertModeLocked',  '0',       '0',       0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('501_noticeboard_suggestions_alerts.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
