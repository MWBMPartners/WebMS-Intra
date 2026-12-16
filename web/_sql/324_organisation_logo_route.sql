-- =============================================================================
-- 324: the address an organisation's uploaded logo is served from
-- =============================================================================
-- Admin → Organisations takes a logo file now. The sign-in page shows it to
-- people who are not signed in, so the address is not protected. Safe to run
-- twice.
-- =============================================================================
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('brand/logo', 'brand/logo.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT IGNORE INTO `tblMigrations` (`filename`) VALUES ('324_organisation_logo_route.sql');
