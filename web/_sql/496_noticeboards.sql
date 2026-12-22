-- =============================================================================
-- Migration 496: noticeboards - several boards per organisation (#1257, D-268)
-- =============================================================================
-- Path:        web/_sql/496_noticeboards.sql
-- Description: The storage for several noticeboards per organisation, their
--              managers, categories, audiences and combined ("aggregate")
--              boards, plus every new column a notice will need in the later
--              packages (so none needs a second upgrade):
--                - tblNoticeboards, tblNoticeboardManagers,
--                  tblNoticeboardCategories, tblNoticeboardAudienceRoles,
--                  tblNoticeboardAggregateSources.
--                - tblNoticeboardPosters: boardID (NULL = the organisation's
--                  default board, on purpose), isPinned, showFrom, showUntil,
--                  sharedOut, isFallback, altText, details, isDraft and the
--                  schedule columns scheduleRule, endTime, isAllDay; the
--                  scheduleType list gains 'range' and 'rule'.
--                - tblNoticeboardFoyer: one link per BOARD, not per
--                  organisation (foyerID, boardID, boardKey). Old links keep
--                  working as the default board's link.
--                - One default board per organisation, with the categories
--                  the board has always offered plus any already in use.
--              Nothing about who sees or edits what changes for anybody: every
--              existing notice reads as being on the default board.
-- Safe to run twice: every column, key and table is added only if missing, and
-- the seeds add rows only where none exist.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- @link       https://github.com/MWBMPartners/WebMS-Intra/issues/1257
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblNoticeboards` (
    `boardID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL COMMENT 'The organisation the board belongs to. A board is never shared across organisations.',
    `name`         VARCHAR(80)  NOT NULL COMMENT 'The board''s name as members see it.',
    `kind`         ENUM('board','aggregate') NOT NULL DEFAULT 'board' COMMENT 'board holds notices of its own; aggregate holds none and shows the notices other boards of this organisation have shared out (#1257, D-268).',
    `isDefault`    TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'The organisation''s one default board: where a notice with no board number lives, and what an address with no board name opens.',
    `defaultSite`  INT AS (IF(`isDefault` = 1, `siteID`, NULL)) VIRTUAL COMMENT 'Worked out by the database: the organisation number on the default board and empty otherwise, so the unique key below allows only one default per organisation (a unique key ignores empty values). VIRTUAL, not STORED, as tblSettings.siteScope.',
    `audience`      ENUM('members','managers','roles') NOT NULL DEFAULT 'members' COMMENT 'Who may see the board: every member of the organisation, only its managers, or holders of the roles in tblNoticeboardAudienceRoles.',
    `onPublicDoor` TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'The board may be shown on the organisation''s public website and foyer screen. Narrows what the public door shows, never widens it.',
    `isArchived`   TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'An archived board is hidden everywhere and keeps its notices. The default board cannot be archived.',
    `sortOrder`    INT          NOT NULL DEFAULT 0,
    `autoEvents`   TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'The board automatically carries notices for upcoming calendar events of the categories in autoEventCategories (#1257, D-278). Only where the installation and organisation allow it (noticeboard.autoEventsAllowed).',
    `autoEventCategories` TEXT  DEFAULT NULL COMMENT 'Which event categories are carried automatically, as text (a JSON list of category numbers) read only by NoticeboardEvents. NULL = none.',
    `colourWall`    CHAR(7)     DEFAULT NULL COMMENT 'A colour as #rrggbb in lower case, or NULL for the board''s usual look. Re-checked on every read by NoticeboardColours.',
    `colourHeading` CHAR(7)     DEFAULT NULL COMMENT 'As colourWall.',
    `colourAccent`  CHAR(7)     DEFAULT NULL COMMENT 'As colourWall.',
    `colourText`    CHAR(7)     DEFAULT NULL COMMENT 'As colourWall.',
    `createdByID`  INT          DEFAULT NULL COMMENT 'Who made the board; empty where that account has since been erased.',
    `updatedByID`  INT          DEFAULT NULL COMMENT 'Who last changed the board; empty where that account has since been erased.',
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'A moment on the database server''s clock. Nothing compares it.',
    `updatedAtUtc` DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(), when the board was last changed.',
    PRIMARY KEY (`boardID`),
    UNIQUE KEY `uq_nboard_id_site` (`boardID`, `siteID`),
    UNIQUE KEY `uq_nboard_default_site` (`defaultSite`),
    KEY `idx_nboard_site` (`siteID`, `isArchived`, `sortOrder`),
    CONSTRAINT `fk_nboard_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nboard_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_nboard_updater` FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Noticeboards: several per organisation (#1257, D-268). Read and written only through Portal\\Core\\NoticeboardBoards.';

CREATE TABLE IF NOT EXISTS `tblNoticeboardManagers` (
    `managerID`    INT       NOT NULL AUTO_INCREMENT,
    `boardID`      INT       NOT NULL,
    `siteID`       INT       NOT NULL COMMENT 'The organisation of the board and of the person''s membership (the two must agree).',
    `userID`       INT       NOT NULL COMMENT 'The person named as a manager of this board.',
    `grantedByID`  INT       DEFAULT NULL COMMENT 'The administrator or noticeboard.manage holder who named them; empty where that account has since been erased.',
    `grantedAtUtc` DATETIME  NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP().',
    PRIMARY KEY (`managerID`),
    UNIQUE KEY `uq_nbmgr_board_user` (`boardID`, `userID`),
    KEY `idx_nbmgr_user_site` (`userID`, `siteID`),
    KEY `idx_nbmgr_granter` (`grantedByID`),
    CONSTRAINT `fk_nbmgr_board`      FOREIGN KEY (`boardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbmgr_user`       FOREIGN KEY (`userID`)            REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbmgr_membership` FOREIGN KEY (`userID`, `siteID`)  REFERENCES `tblUserSites` (`userID`, `siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbmgr_granter`    FOREIGN KEY (`grantedByID`)       REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='People named as managers of one noticeboard (#1257). Only administrators and noticeboard.manage holders add them.';

CREATE TABLE IF NOT EXISTS `tblNoticeboardCategories` (
    `categoryID` INT         NOT NULL AUTO_INCREMENT,
    `boardID`    INT         NOT NULL,
    `siteID`     INT         NOT NULL,
    `name`       VARCHAR(40) NOT NULL COMMENT 'The category as members see it. A notice stores this word in tblNoticeboardPosters.category.',
    `sortOrder`  INT         NOT NULL DEFAULT 0,
    `isArchived` TINYINT(1)  NOT NULL DEFAULT 0 COMMENT 'An archived category is no longer offered for new notices.',
    PRIMARY KEY (`categoryID`),
    UNIQUE KEY `uq_nbcat_board_name` (`boardID`, `name`),
    KEY `idx_nbcat_site` (`siteID`),
    CONSTRAINT `fk_nbcat_board` FOREIGN KEY (`boardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='The categories one noticeboard offers (#1257).';

CREATE TABLE IF NOT EXISTS `tblNoticeboardAudienceRoles` (
    `boardID` INT         NOT NULL,
    `siteID`  INT         NOT NULL,
    `roleKey` VARCHAR(50) NOT NULL COMMENT 'A role key in this organisation (tblRoles.roleKey). A board whose audience is roles is seen by holders of any of these.',
    PRIMARY KEY (`boardID`, `roleKey`),
    KEY `idx_nbaud_site` (`siteID`),
    CONSTRAINT `fk_nbaud_board` FOREIGN KEY (`boardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='The roles that may see a noticeboard whose audience is roles (#1257). Nothing here is about a person.';

CREATE TABLE IF NOT EXISTS `tblNoticeboardAggregateSources` (
    `aggregateBoardID` INT NOT NULL COMMENT 'The combined board.',
    `sourceBoardID`    INT NOT NULL COMMENT 'A board whose shared notices it may show.',
    `siteID`           INT NOT NULL COMMENT 'The organisation both boards belong to.',
    PRIMARY KEY (`aggregateBoardID`, `sourceBoardID`),
    KEY `idx_nbsrc_source` (`sourceBoardID`, `siteID`),
    CONSTRAINT `fk_nbsrc_aggregate` FOREIGN KEY (`aggregateBoardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbsrc_source`    FOREIGN KEY (`sourceBoardID`, `siteID`)    REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Which boards a combined noticeboard draws from; none listed means every eligible board of the organisation (#1257).';

-- ── The poster columns ───────────────────────────────────────────────────────
SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'boardID'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `boardID` INT DEFAULT NULL COMMENT ''The board this notice is on (tblNoticeboards.boardID). NULL means the organisation''''s DEFAULT board, on purpose: files arrive before Run migrations, old snapshots and old API callers carry no board, and every writer since writes a real number. Read only through NoticeboardBoards::boardWhere().''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'isPinned'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `isPinned` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''A pinned notice is listed first on its board (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'showFrom'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `showFrom` DATE DEFAULT NULL COMMENT ''The first DAY the notice is shown on its board, inclusive. A calendar date on the ORGANISATION''''s calendar. NULL = no limit. Managers still see it before then (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'showUntil'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `showUntil` DATE DEFAULT NULL COMMENT ''The last DAY the notice is shown on its board, inclusive. A calendar date on the ORGANISATION''''s calendar. NULL = no limit (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'sharedOut'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `sharedOut` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''The board''''s managers allow this notice to appear on a combined (aggregate) board. 0 = not shared (#1257, D-268).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'isFallback'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `isFallback` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''A fallback notice is shown only while the board has no live, in-date, non-fallback notice, so the board is never empty (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'altText'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `altText` VARCHAR(255) NOT NULL DEFAULT '''' COMMENT ''A description of the notice''''s picture, for people who cannot see it (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'details'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `details` TEXT DEFAULT NULL COMMENT ''Longer plain text about the notice, at most a few thousand characters (the limit is applied by NoticeboardPosters::judge). NULL = none (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'isDraft'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `isDraft` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''A draft is kept in the manage section and shown on no surface until it is published (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'scheduleRule'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `scheduleRule` LONGTEXT DEFAULT NULL COMMENT ''A repeat or day-range rule as JSON text, judged only by NoticeboardSchedule (#1257, D-269). NULL on every notice made before; never compared as text.''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'endTime'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `endTime` TIME DEFAULT NULL COMMENT ''WALL-CLOCK reading: when the notice''''s event ends, on the organisation''''s clock. NULL = no end time (#1257, D-269).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'eventID'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `eventID` INT DEFAULT NULL COMMENT ''The calendar event this notice was sent from, or NULL for an ordinary notice. A linked notice takes its title, time, place and cancelled or ended state from the event whenever it is read (#1257, D-278). ON DELETE SET NULL, not CASCADE: the notice row is a board record with its own picture and revision, so deleting an event row must never delete it behind the board''''s back; a code sweep removes notices whose event is gone.''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'isEventCard'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `isEventCard` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''The notice shows a generated card (name, date, time, place) because the event has no poster or video of its own (#1257, D-278).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'isAllDay'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `isAllDay` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''The notice is for the whole day, so it has no start or end time (#1257, D-269).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters'
      AND CONSTRAINT_NAME = 'fk_poster_event' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD KEY `idx_poster_event` (`eventID`), ADD CONSTRAINT `fk_poster_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents` (`eventID`) ON DELETE SET NULL',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

-- scheduleType gains 'range' and 'rule' (D-269); existing rows keep their values.
SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'scheduleType'
      AND COLUMN_TYPE LIKE '%''rule''%'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` MODIFY COLUMN `scheduleType` ENUM(''once'',''weekly'',''range'',''rule'') NOT NULL DEFAULT ''once''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND INDEX_NAME = 'idx_poster_board'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD KEY `idx_poster_board` (`siteID`, `boardID`, `isDeleted`)',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters'
      AND CONSTRAINT_NAME = 'fk_poster_board' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD KEY `idx_poster_board_site` (`boardID`, `siteID`), ADD CONSTRAINT `fk_poster_board` FOREIGN KEY (`boardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`)',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

-- ── The foyer link: one per board ────────────────────────────────────────────
-- Old rows keep their secret and become the default board's link (boardID empty).
SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardFoyer' AND COLUMN_NAME = 'boardID'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardFoyer` ADD COLUMN `boardID` INT DEFAULT NULL COMMENT ''The board this link shows. NULL = the organisation''''s default board, on purpose, so every link made before boards existed keeps working (#1257).'' AFTER `siteID`',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardFoyer' AND COLUMN_NAME = 'boardKey'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardFoyer` ADD COLUMN `boardKey` INT AS (COALESCE(`boardID`, 0)) VIRTUAL COMMENT ''Worked out by the database: the board number, or 0 for the default board, so the unique key below binds a link with no board number too (a unique key ignores empty values). VIRTUAL, not STORED.'' AFTER `boardID`',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardFoyer' AND INDEX_NAME = 'uq_foyer_site_board'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardFoyer` ADD UNIQUE KEY `uq_foyer_site_board` (`siteID`, `boardKey`)',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

-- The primary key moves from siteID to a number of its own. The foreign key on
-- siteID is already served by the unique key just above, so dropping the old
-- primary key is allowed.
SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardFoyer' AND COLUMN_NAME = 'foyerID'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardFoyer` DROP PRIMARY KEY, ADD COLUMN `foyerID` INT NOT NULL AUTO_INCREMENT FIRST, ADD PRIMARY KEY (`foyerID`)',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardFoyer'
      AND CONSTRAINT_NAME = 'fk_foyer_board' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardFoyer` ADD KEY `idx_foyer_board` (`boardID`, `siteID`), ADD CONSTRAINT `fk_foyer_board` FOREIGN KEY (`boardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

-- ── Seeds ────────────────────────────────────────────────────────────────────
-- One default board per organisation, open to every member and allowed on the
-- public door, so what the public website shows does not change.
INSERT INTO `tblNoticeboards` (`siteID`, `name`, `kind`, `isDefault`, `audience`, `onPublicDoor`, `updatedAtUtc`)
SELECT s.`siteID`, 'Noticeboard', 'board', 1, 'members', 1, UTC_TIMESTAMP()
FROM `tblSites` s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblNoticeboards` b WHERE b.`siteID` = s.`siteID` AND b.`isDefault` = 1
);

-- The default board's categories: the nine the board has always offered, plus any
-- other word a notice already uses. Only for a board that has none yet, so a
-- later change by a manager is never undone by running this again.
INSERT INTO `tblNoticeboardCategories` (`boardID`, `siteID`, `name`, `sortOrder`)
SELECT b.`boardID`, b.`siteID`, c.`name`, c.`sortOrder`
FROM `tblNoticeboards` b
JOIN (
              SELECT 'Music' AS `name`, 1 AS `sortOrder`
    UNION ALL SELECT 'Market', 2
    UNION ALL SELECT 'Workshop', 3
    UNION ALL SELECT 'Community', 4
    UNION ALL SELECT 'Family', 5
    UNION ALL SELECT 'Sport', 6
    UNION ALL SELECT 'Arts', 7
    UNION ALL SELECT 'Fundraiser', 8
    UNION ALL SELECT 'Other', 9
) c
WHERE b.`isDefault` = 1
  AND NOT EXISTS (SELECT 1 FROM `tblNoticeboardCategories` x WHERE x.`boardID` = b.`boardID`);

INSERT INTO `tblNoticeboardCategories` (`boardID`, `siteID`, `name`, `sortOrder`)
SELECT b.`boardID`, b.`siteID`, p.`category`, 100
FROM `tblNoticeboards` b
JOIN (SELECT DISTINCT `siteID`, `category` FROM `tblNoticeboardPosters` WHERE `category` <> '') p ON p.`siteID` = b.`siteID`
WHERE b.`isDefault` = 1
  AND p.`category` NOT IN ('Music','Market','Workshop','Community','Family','Sport','Arts','Fundraiser','Other')
  AND NOT EXISTS (SELECT 1 FROM `tblNoticeboardCategories` x WHERE x.`boardID` = b.`boardID` AND x.`name` = p.`category`);

-- Settings for sending a calendar event to a board (#1257, D-278). Installation-wide
-- values; an organisation may only choose the same or stricter (the stricter wins).
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'noticeboard.sendEventRule',     'manager-of-both', 'manager-of-both', 0),
    (NULL, 'noticeboard.eventCardMode',     'generated',       'generated',       0),
    (NULL, 'noticeboard.autoEventsAllowed', '1',               '1',               0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('496_noticeboards.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
