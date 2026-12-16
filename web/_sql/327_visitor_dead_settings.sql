-- =============================================================================
-- @file       web/_sql/327_visitor_dead_settings.sql
-- @description Removes three First-time Visitors settings that nothing reads,
--              so the Settings page stops offering boxes that change nothing
--              (#1221). Who follows up visitors is chosen on the Roles page
--              since #1151, and only `visitors.followup_initial_days` is used
--              to mark a follow-up as overdue. Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

DELETE FROM `tblSettings` WHERE `settingKey` IN (
    'visitors.coordinator_role',
    'visitors.followup_followup_days',
    'visitors.followup_final_days'
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('327_visitor_dead_settings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
