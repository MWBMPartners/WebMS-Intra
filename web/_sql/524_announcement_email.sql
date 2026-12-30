-- =============================================================================
-- 524: e-mailing an announcement when it goes live (#1224, D-304)
-- =============================================================================
-- Safe to run twice: each column and the key are added only if missing.
-- Existing announcements are not ticked, so upgrading sends nothing.
-- =============================================================================

SET @an_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAnnouncements' AND COLUMN_NAME = 'emailMembers');
SET @an_sql := IF(@an_has = 0,
    'ALTER TABLE `tblAnnouncements` ADD COLUMN `emailMembers` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''The author asked for it to be e-mailed to members when it goes live (#1224)'' AFTER `isDeleted`',
    'SELECT 1');
PREPARE an_stmt FROM @an_sql;
EXECUTE an_stmt;
DEALLOCATE PREPARE an_stmt;

SET @an_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAnnouncements' AND COLUMN_NAME = 'emailLiveAt');
SET @an_sql := IF(@an_has = 0,
    'ALTER TABLE `tblAnnouncements` ADD COLUMN `emailLiveAt` DATETIME DEFAULT NULL COMMENT ''UTC moment it went live while ticked, or was ticked while live; the e-mail window is measured from this or publishAt, never from updatedAt'' AFTER `emailMembers`',
    'SELECT 1');
PREPARE an_stmt FROM @an_sql;
EXECUTE an_stmt;
DEALLOCATE PREPARE an_stmt;

SET @an_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAnnouncements' AND COLUMN_NAME = 'emailedAt');
SET @an_sql := IF(@an_has = 0,
    'ALTER TABLE `tblAnnouncements` ADD COLUMN `emailedAt` DATETIME DEFAULT NULL COMMENT ''UTC moment the e-mails were put in the mail queue; filled once, never cleared by an edit'' AFTER `emailLiveAt`',
    'SELECT 1');
PREPARE an_stmt FROM @an_sql;
EXECUTE an_stmt;
DEALLOCATE PREPARE an_stmt;

SET @an_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAnnouncements' AND COLUMN_NAME = 'emailedCount');
SET @an_sql := IF(@an_has = 0,
    'ALTER TABLE `tblAnnouncements` ADD COLUMN `emailedCount` INT DEFAULT NULL COMMENT ''How many people it was queued for'' AFTER `emailedAt`',
    'SELECT 1');
PREPARE an_stmt FROM @an_sql;
EXECUTE an_stmt;
DEALLOCATE PREPARE an_stmt;

SET @an_has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAnnouncements' AND INDEX_NAME = 'idx_announcement_email');
SET @an_sql := IF(@an_has = 0,
    'ALTER TABLE `tblAnnouncements` ADD KEY `idx_announcement_email` (`emailMembers`, `emailedAt`)',
    'SELECT 1');
PREPARE an_stmt FROM @an_sql;
EXECUTE an_stmt;
DEALLOCATE PREPARE an_stmt;
