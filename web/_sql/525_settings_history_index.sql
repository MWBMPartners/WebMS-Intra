-- =============================================================================
-- 525: an index for the history of settings changes (#484, D-304)
-- =============================================================================
-- Lets the change-history page find one setting's history without reading the
-- whole table. Safe to run twice: added only if missing.
-- =============================================================================

SET @at_has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAuditTrail' AND INDEX_NAME = 'idx_audit_table_field');
SET @at_sql := IF(@at_has = 0,
    'ALTER TABLE `tblAuditTrail` ADD KEY `idx_audit_table_field` (`tableName`, `fieldName`)',
    'SELECT 1');
PREPARE at_stmt FROM @at_sql;
EXECUTE at_stmt;
DEALLOCATE PREPARE at_stmt;
