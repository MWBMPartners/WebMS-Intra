-- =============================================================================
-- Migration 509: classes inside an attendance service type (D-295)
-- =============================================================================
-- Path:        web/_sql/509_attendance_classes.sql
-- Description: The data for "Sabbath School classes in Attendance" (D-295,
--              plan-denominations.md part B), and nothing that shows yet.
--
--              `tblAttendanceServiceTypes` gains three columns:
--                recordingMode  'per-class' (the default, and how the portal
--                               has always worked: a session for each class)
--                               or 'one-session' (one session with a count
--                               for each class). Means something only on a
--                               type that has classes under it.
--                ageGroup       'children', 'youth' or 'adult', or NULL for
--                               none. A label on a class, not a third level.
--                splitWho       1 = counts for this class may be split into
--                               members, teachers or leaders, parents or
--                               helpers. 0 (default) = one number, as now.
--
--              `tblAttendanceCounts` gains two columns and one link:
--                classTypeID    the class a line counts, filled ONLY when the
--                               session is for the parent type. On a class's
--                               own session it stays NULL (the session already
--                               says which class; two places could disagree).
--                who            'members', 'leaders' or 'helpers', or NULL for
--                               "not split".
--              There is deliberately NO unique key over the counts: both new
--              columns can be empty, and a key stands aside for an empty
--              column (#487). The writer refuses a repeated pair instead.
--
--              The ten Sabbath School classes migration 009 seeded get an age
--              group, only where none is set: Babies to RealTime Faith are
--              children, Cornerstone Connections and Youth / Young Adult are
--              youth, Adult and Baptismal Class are adult. This moves nothing
--              and an administrator can change it.
--
--              Existing types, sessions and counts are NOT changed: every type
--              stays "a session per class".
-- Safe to run twice: each column, the index and the link are added only if
-- missing, and the age-group fill runs only while this migration's own mark is
-- not yet in tblMigrations, so a class whose age group an administrator has
-- cleared is never filled again.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

-- ── tblAttendanceServiceTypes.recordingMode ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceServiceTypes' AND COLUMN_NAME = 'recordingMode'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceServiceTypes` ADD COLUMN `recordingMode` ENUM(''per-class'',''one-session'') NOT NULL DEFAULT ''per-class'' COMMENT ''How a type that has classes is recorded (D-295): a session per class, or one session with a count for each class.'' AFTER `sortOrder`',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── tblAttendanceServiceTypes.ageGroup ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceServiceTypes' AND COLUMN_NAME = 'ageGroup'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceServiceTypes` ADD COLUMN `ageGroup` ENUM(''children'',''youth'',''adult'') DEFAULT NULL COMMENT ''Age group label on a class (D-295). NULL = none.'' AFTER `recordingMode`',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── tblAttendanceServiceTypes.splitWho ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceServiceTypes' AND COLUMN_NAME = 'splitWho'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceServiceTypes` ADD COLUMN `splitWho` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = counts for this class may be split by who was counted (D-295).'' AFTER `ageGroup`',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── tblAttendanceCounts.classTypeID ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceCounts' AND COLUMN_NAME = 'classTypeID'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceCounts` ADD COLUMN `classTypeID` INT DEFAULT NULL COMMENT ''FK to tblAttendanceServiceTypes: the class this line counts. Filled only when the session is for the parent type (D-295).'' AFTER `sortOrder`',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── tblAttendanceCounts.who ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceCounts' AND COLUMN_NAME = 'who'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceCounts` ADD COLUMN `who` ENUM(''members'',''leaders'',''helpers'') DEFAULT NULL COMMENT ''Who was counted on a split class line (D-295). NULL = not split.'' AFTER `classTypeID`',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── the index the link needs, named so a fresh install and an upgrade agree ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceCounts' AND INDEX_NAME = 'idx_att_count_class'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceCounts` ADD KEY `idx_att_count_class` (`classTypeID`)',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── the link: a class with lines counted against it cannot be deleted ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceCounts'
      AND CONSTRAINT_NAME = 'fk_att_count_class' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceCounts` ADD CONSTRAINT `fk_att_count_class` FOREIGN KEY (`classTypeID`) REFERENCES `tblAttendanceServiceTypes` (`serviceTypeID`) ON DELETE RESTRICT',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── age groups for the classes migration 009 seeded (once only) ──
UPDATE `tblAttendanceServiceTypes`
   SET `ageGroup` = CASE `typeSlug`
        WHEN 'ss-babies' THEN 'children' WHEN 'ss-beginner' THEN 'children'
        WHEN 'ss-kindergarten' THEN 'children' WHEN 'ss-primary' THEN 'children'
        WHEN 'ss-powerpoints' THEN 'children' WHEN 'ss-realtime-faith' THEN 'children'
        WHEN 'ss-cornerstone' THEN 'youth' WHEN 'ss-youth' THEN 'youth'
        WHEN 'ss-adult' THEN 'adult' WHEN 'ss-baptismal' THEN 'adult'
        ELSE `ageGroup` END
 WHERE `parentID` IS NOT NULL
   AND `ageGroup` IS NULL
   AND `typeSlug` IN ('ss-babies','ss-beginner','ss-kindergarten','ss-primary','ss-powerpoints',
                      'ss-realtime-faith','ss-cornerstone','ss-youth','ss-adult','ss-baptismal')
   AND NOT EXISTS (SELECT 1 FROM `tblMigrations` m WHERE m.`filename` = '509_attendance_classes.sql');

INSERT INTO `tblMigrations` (`filename`) VALUES ('509_attendance_classes.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
