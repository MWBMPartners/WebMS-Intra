-- =============================================================================
-- 518: the Catholic liturgical calendar (D-294, D-299)
-- =============================================================================
-- An organisation's liturgical calendar is one more row in tblExternalFeeds, as
-- its public holidays are, with columns of its own (NOT a holidaySource value:
-- holiday code reads "has a holiday source" as "is a public holiday").
-- tblLiturgicalAnswer keeps one stored answer of the Liturgical Calendar API for
-- the whole installation, by country, language and year.
-- Safe to run twice: each column and the key are added only if missing.
-- =============================================================================

SET @lc_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'litcalNation');
SET @lc_sql := IF(@lc_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `litcalNation` VARCHAR(2) DEFAULT NULL COMMENT ''NULL = not a liturgical calendar; otherwise the national calendar chosen (D-299)'' AFTER `holidaySlot`',
    'SELECT 1');
PREPARE lc_stmt FROM @lc_sql;
EXECUTE lc_stmt;
DEALLOCATE PREPARE lc_stmt;

SET @lc_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'litcalLocale');
SET @lc_sql := IF(@lc_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `litcalLocale` VARCHAR(10) DEFAULT NULL COMMENT ''Liturgical calendar: fr_CA, or empty for the calendar''''s own language'' AFTER `litcalNation`',
    'SELECT 1');
PREPARE lc_stmt FROM @lc_sql;
EXECUTE lc_stmt;
DEALLOCATE PREPARE lc_stmt;

SET @lc_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'litcalDetail');
SET @lc_sql := IF(@lc_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `litcalDetail` ENUM(''main'',''feasts'') DEFAULT NULL COMMENT ''Liturgical calendar: main days only, or feasts and memorials too'' AFTER `litcalLocale`',
    'SELECT 1');
PREPARE lc_stmt FROM @lc_sql;
EXECUTE lc_stmt;
DEALLOCATE PREPARE lc_stmt;

SET @lc_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'litcalImportedFor');
SET @lc_sql := IF(@lc_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `litcalImportedFor` CHAR(64) DEFAULT NULL COMMENT ''Liturgical calendar: fingerprint of the choice the last import was made for'' AFTER `litcalDetail`',
    'SELECT 1');
PREPARE lc_stmt FROM @lc_sql;
EXECUTE lc_stmt;
DEALLOCATE PREPARE lc_stmt;

SET @lc_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'litcalSlot');
SET @lc_sql := IF(@lc_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `litcalSlot` TINYINT GENERATED ALWAYS AS (IF(`litcalNation` IS NULL, NULL, 1)) VIRTUAL COMMENT ''Worked out: 1 for a liturgical calendar, empty otherwise; with siteID it keeps ONE per organisation'' AFTER `litcalImportedFor`',
    'SELECT 1');
PREPARE lc_stmt FROM @lc_sql;
EXECUTE lc_stmt;
DEALLOCATE PREPARE lc_stmt;

SET @lc_has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND INDEX_NAME = 'uq_feed_litcal_slot');
SET @lc_sql := IF(@lc_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD UNIQUE KEY `uq_feed_litcal_slot` (`siteID`, `litcalSlot`)',
    'SELECT 1');
PREPARE lc_stmt FROM @lc_sql;
EXECUTE lc_stmt;
DEALLOCATE PREPARE lc_stmt;

CREATE TABLE IF NOT EXISTS `tblLiturgicalAnswer` (
    `nation`         CHAR(2)      NOT NULL COMMENT 'CA, IT, NL, US or VA',
    `localeKey`      VARCHAR(10)  NOT NULL DEFAULT '' COMMENT 'fr_CA, or empty for the calendar''s own language',
    `yearNo`         SMALLINT     NOT NULL,
    `lastAttemptUtc` DATETIME     DEFAULT NULL COMMENT 'UTC moment the service was last asked',
    `lastSuccessUtc` DATETIME     DEFAULT NULL COMMENT 'UTC moment of the answer stored',
    `lastProblem`    VARCHAR(30)  DEFAULT NULL COMMENT 'One fixed word; never the address or the answer',
    `entriesJson`    MEDIUMTEXT   DEFAULT NULL COMMENT 'The days kept (web/_core/data/liturgical-answer.schema.json)',
    PRIMARY KEY (`nation`, `localeKey`, `yearNo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'litcal.catholic.withheld', '0', '0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/calendar/liturgical',      'admin/calendar/liturgical.php',      1),
    ('admin/calendar/liturgical/save', 'admin/calendar/liturgical-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('518_liturgical_calendar.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
