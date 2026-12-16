-- =============================================================================
-- @file       web/_sql/322_expense_dead_settings.sql
-- @description Removes eight Expenses settings that nothing has ever read, so
--              the Settings page stops offering switches that change nothing
--              (money sweep P9). Each was searched for in the code first.
--              Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

DELETE FROM `tblSettings` WHERE `settingKey` IN (
    'expenses.allowMultipleApprovers', 'expenses.autoGeneratePDF',
    'expenses.showInlineLogsInDashboard', 'expenses.reminder.throttleHours',
    'expenses.email.fromAddress', 'expenses.email.fromName',
    'expenses.email.replyTo', 'expenses.replyToEmail'
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('322_expense_dead_settings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
