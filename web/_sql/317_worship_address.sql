-- =============================================================================
-- 317: the address /worship
-- =============================================================================
-- Only /worship/plans was registered, so /worship answered "page not found".
-- It now opens the same list. Safe to run twice.
-- =============================================================================
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('worship', 'worship/plans.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT IGNORE INTO `tblMigrations` (`filename`) VALUES ('317_worship_address.sql');
