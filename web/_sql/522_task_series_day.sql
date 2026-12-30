-- =============================================================================
-- 522: a repeating task remembers its day of the month (#1061, D-307)
-- =============================================================================
-- Safe to run twice: the column is added only if missing.
-- =============================================================================

SET @td_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblTasks' AND COLUMN_NAME = 'recurrenceDay');
SET @td_sql := IF(@td_has = 0,
    'ALTER TABLE `tblTasks` ADD COLUMN `recurrenceDay` TINYINT UNSIGNED DEFAULT NULL COMMENT ''Day of the month a monthly or yearly series belongs to (31 stays 31 through short months, D-307). NULL = the due date''''s own day'' AFTER `recurrenceEndDate`',
    'SELECT 1');
PREPARE td_stmt FROM @td_sql;
EXECUTE td_stmt;
DEALLOCATE PREPARE td_stmt;
