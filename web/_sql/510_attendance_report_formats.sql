-- =============================================================================
-- Migration 510: attendance report formats (D-297)
-- =============================================================================
-- Path:        web/_sql/510_attendance_report_formats.sql
-- Description: Storage for the formats an administrator can define for the
--              attendance report's PDF (plan-attendance-reports.md, section 5),
--              and the addresses the report's new pages will answer.
--
--              `tblAttendanceReportFormats`: one row for each format an
--              organisation made itself (`builtInKey` is NULL), and one row for
--              a ready-made format ONLY once somebody switched it on or off
--              (`builtInKey` names it and `definition` stays NULL: the design
--              is in code). `versionNo` goes up by one at every save and is how
--              two people saving at once are told apart.
--
--              `tblAttendanceReportFormatVersions`: the earlier versions of a
--              format, so one can be used again. Deleted with its format.
--
--              The unique key (`siteID`, `builtInKey`) stands aside for a row
--              whose `builtInKey` is NULL, and that is RIGHT here (#487): an
--              organisation may have many formats of its own, and only a
--              ready-made format must have one row at most.
--
--              The only link to a person is `updatedByID` in both tables. It is
--              emptied when the person is erased and the design stays.
--
--              Five addresses: the PDF, the spreadsheet of the figures, the
--              formats page, its save handler and the attendance help page. The
--              pages themselves arrive in later packages.
-- Safe to run twice: CREATE TABLE IF NOT EXISTS, and the routes are upserts.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblAttendanceReportFormats` (
    `formatID`    INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL COMMENT 'FK to tblSites.siteID: the owning organisation; a format never spans organisations',
    `builtInKey`  VARCHAR(40)  DEFAULT NULL COMMENT 'NULL = a format this organisation made. Otherwise the key of a ready-made format (D-297) whose on/off state this row records; its design is in code and `definition` stays NULL. Unique per organisation; the key stands aside for NULL, which is right here (#487).',
    `formatName`  VARCHAR(150) NOT NULL DEFAULT '' COMMENT 'The organisation''s own name for the format (empty on a ready-made format row)',
    `definition`  JSON         DEFAULT NULL COMMENT 'The design: known words and bounded numbers only, never SQL. Checked again on every use (AttendanceReportFormats::validate). NULL on a ready-made format row.',
    `versionNo`   INT          NOT NULL DEFAULT 1 COMMENT 'Goes up by one at each save; the form carries the number it was opened with, so two people saving at once are told apart',
    `isActive`    TINYINT(1)   NOT NULL DEFAULT 1 COMMENT '0 = switched off: not offered, and refused if asked for by address',
    `updatedByID` INT          DEFAULT NULL COMMENT 'FK to tblUsers; emptied when that person is erased',
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`formatID`),
    UNIQUE KEY `uq_attfmt_builtin` (`siteID`, `builtInKey`),
    KEY `idx_attfmt_updater` (`updatedByID`),
    CONSTRAINT `fk_attfmt_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_attfmt_updater` FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Attendance report formats an organisation made, and the on/off state of the ready-made ones (D-297).';

CREATE TABLE IF NOT EXISTS `tblAttendanceReportFormatVersions` (
    `versionID`   INT          NOT NULL AUTO_INCREMENT,
    `formatID`    INT          NOT NULL COMMENT 'FK to tblAttendanceReportFormats; deleted with the format',
    `versionNo`   INT          NOT NULL COMMENT 'The format''s versionNo at the time this copy was filed',
    `formatName`  VARCHAR(150) NOT NULL DEFAULT '',
    `definition`  JSON         DEFAULT NULL,
    `updatedByID` INT          DEFAULT NULL COMMENT 'FK to tblUsers: who saved this version; emptied when that person is erased',
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`versionID`),
    UNIQUE KEY `uq_attfmtver_format_no` (`formatID`, `versionNo`),
    KEY `idx_attfmtver_updater` (`updatedByID`),
    CONSTRAINT `fk_attfmtver_format` FOREIGN KEY (`formatID`) REFERENCES `tblAttendanceReportFormats` (`formatID`) ON DELETE CASCADE,
    CONSTRAINT `fk_attfmtver_updater` FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Earlier versions of an attendance report format, kept so one can be used again (D-297).';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('attendance/report/pdf',           'attendance/report/pdf.php',           1),
    ('attendance/report/csv',           'attendance/report/csv.php',           1),
    ('attendance/report/formats',       'attendance/report/formats.php',       1),
    ('attendance/report/formats/save',  'attendance/report/formats-save.php',  1),
    ('help/attendance',                 'help/attendance.php',                 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('510_attendance_report_formats.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
