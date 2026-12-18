-- =============================================================================
-- 488_sso_test_sign_in.sql
--
-- The address the "Test sign-in" button on the Microsoft 365 and Google guides
-- posts to (admin/integrations/sso-guide/test). No table or setting changes.
-- Safe to run more than once.
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/sso-guide/test', 'admin/integrations/sso-guide/test.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('488_sso_test_sign_in.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
