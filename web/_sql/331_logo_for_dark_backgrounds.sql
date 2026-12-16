-- =============================================================================
-- 331 - An organisation can upload a second logo for dark backgrounds
--
-- A logo with dark lettering cannot be read in dark mode. An organisation may
-- upload a version with light lettering; NULL means it has not, and the
-- ordinary logo is then shown on a light backing in dark mode.
--
-- Safe to run twice: the column is added only when it is not there.
-- =============================================================================

SET @col := (
    SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE()
      AND `TABLE_NAME` = 'tblSites'
      AND `COLUMN_NAME` = 'logoDarkPath'
);
SET @sql := IF(@col = 0,
    'ALTER TABLE `tblSites` ADD COLUMN `logoDarkPath` VARCHAR(500) NULL DEFAULT NULL COMMENT ''Optional uploaded logo for dark backgrounds. NULL = the ordinary logo is shown on a light backing in dark mode.'' AFTER `logoPath`',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
