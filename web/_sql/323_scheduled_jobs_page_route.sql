-- =============================================================================
-- @file        web/_sql/323_scheduled_jobs_page_route.sql
-- @description The addresses of Admin, Scheduled jobs and of its save handler.
--              Both ask for a sign-in; each page then admits a global
--              administrator only. Safe to run twice.
-- @package     Portal\Database
-- @author      MWBM Partners Ltd (t/a MWservices)
-- @copyright   2026-present MWBM Partners Ltd (t/a MWservices)
-- @license     All Rights Reserved
-- @version     1.0.0
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/scheduled-jobs',      'admin/scheduled-jobs/index.php', 1),
    ('admin/scheduled-jobs/save', 'admin/scheduled-jobs/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT IGNORE INTO `tblMigrations` (`filename`) VALUES ('323_scheduled_jobs_page_route.sql');
