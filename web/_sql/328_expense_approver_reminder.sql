-- =============================================================================
-- @file       web/_sql/328_expense_approver_reminder.sql
-- @description A reminder to the approvers of an expense claim nobody has
--              decided on (#1222). Adds the column that records when a claim
--              was last reminded about, and puts back the setting that says
--              how many hours to leave between reminders (migration 322
--              removed it while nothing read it; something does now).
--              0 switches the reminder off. Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

SET @col_exists = (
    SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblExpenseClaims' AND `COLUMN_NAME` = 'approverReminderAt'
);
SET @ddl = IF(@col_exists = 0,
    'ALTER TABLE `tblExpenseClaims` ADD COLUMN `approverReminderAt` DATETIME NULL DEFAULT NULL COMMENT ''When the approvers were last reminded that nobody has decided this claim, on the database clock (#1222)'' AFTER `updatedAt`',
    'DO 0'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
SELECT 'expenses.reminder.throttleHours', '48', 0, '48'
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `tblSettings` WHERE `settingKey` = 'expenses.reminder.throttleHours' AND `siteID` IS NULL
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('328_expense_approver_reminder.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
