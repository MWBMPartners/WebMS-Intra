-- =============================================================================
-- Migration 513: public holidays as a kind of outside calendar (D-288, D-290)
-- =============================================================================
-- Path:        web/_sql/513_public_holidays.sql
-- Description: A public-holiday source is one more row in `tblExternalFeeds`,
--              so the outside-calendar importer (#514) keeps doing the
--              writing, removing, visibility, locking and history. Six columns
--              say what the row is:
--                holidaySource       NULL = an ordinary calendar. Otherwise
--                                    uk-official (the UK government's list),
--                                    official-address (an official .ics
--                                    address the administrator gave),
--                                    data-service (a data service the
--                                    administrator described) or
--                                    general-list (OpenHolidays).
--                holidayCountry      two capital letters, the country chosen
--                holidayRegion       the nation or region chosen (for example
--                                    scotland), or NULL
--                holidayMapping      for data-service only: where in the
--                                    answer the date and the name are (JSON)
--                holidayImportedFor  fingerprint of the choice at the last
--                                    complete import, so the importer knows
--                                    the place has changed
--                holidaySlot         worked out (1 for a holiday row, empty
--                                    otherwise) with a unique key together
--                                    with siteID: ONE holiday source per
--                                    organisation. VIRTUAL, never STORED
--                                    (MySQL refuses a STORED column on a
--                                    table carrying an ON DELETE CASCADE
--                                    link), and an empty value never clashes,
--                                    which is exactly what ordinary calendars
--                                    need (#487).
--              Also the two addresses of the administrator page. Nothing
--              changes for any existing calendar.
-- Safe to run twice: each column, the key and the routes are guarded.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

SET @ph_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'holidaySource');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `holidaySource` ENUM(''uk-official'',''official-address'',''data-service'',''general-list'') DEFAULT NULL COMMENT ''NULL = an ordinary calendar; otherwise this row is the organisation''''s public-holiday source (D-288)'' AFTER `updatedAt`',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

SET @ph_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'holidayCountry');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `holidayCountry` CHAR(2) DEFAULT NULL COMMENT ''Public holidays: the country chosen (two capital letters)'' AFTER `holidaySource`',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

SET @ph_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'holidayRegion');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `holidayRegion` VARCHAR(40) DEFAULT NULL COMMENT ''Public holidays: the nation or region chosen, or empty'' AFTER `holidayCountry`',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

SET @ph_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'holidayMapping');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `holidayMapping` TEXT DEFAULT NULL COMMENT ''Public holidays, described data service only: where in its answer the date and the name are (JSON)'' AFTER `holidayRegion`',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

SET @ph_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'holidayImportedFor');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `holidayImportedFor` CHAR(64) DEFAULT NULL COMMENT ''Public holidays: fingerprint of source, place and address at the last complete import'' AFTER `holidayMapping`',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

SET @ph_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'holidaySlot');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `holidaySlot` TINYINT GENERATED ALWAYS AS (IF(`holidaySource` IS NULL, NULL, 1)) VIRTUAL COMMENT ''Worked out: 1 for a holiday source, empty otherwise; with siteID it keeps ONE holiday source per organisation'' AFTER `holidayImportedFor`',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

SET @ph_has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND INDEX_NAME = 'uq_feed_holiday_slot');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD UNIQUE KEY `uq_feed_holiday_slot` (`siteID`, `holidaySlot`)',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/calendar/holidays',      'admin/calendar/holidays.php',      1),
    ('admin/calendar/holidays/save', 'admin/calendar/holidays-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('513_public_holidays.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
