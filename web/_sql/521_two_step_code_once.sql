-- =============================================================================
-- 521: an authenticator code works only once (#624, D-304)
-- =============================================================================
-- Safe to run twice: the column is added only if missing.
-- =============================================================================

SET @ts_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUsers' AND COLUMN_NAME = 'totpLastStep');
SET @ts_sql := IF(@ts_has = 0,
    'ALTER TABLE `tblUsers` ADD COLUMN `totpLastStep` BIGINT UNSIGNED DEFAULT NULL COMMENT ''The 30-second step of the last authenticator code accepted; a code of this step or earlier is refused, so one code works once (#624). NULL = none used yet'' AFTER `totpEnabled`',
    'SELECT 1');
PREPARE ts_stmt FROM @ts_sql;
EXECUTE ts_stmt;
DEALLOCATE PREPARE ts_stmt;
