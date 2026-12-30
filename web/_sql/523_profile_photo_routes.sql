-- =============================================================================
-- 523: a member's own profile photo (#798, D-304)
-- =============================================================================
-- Only two addresses. Safe to run twice.
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('account/photo',      'auth/account/photo.php',      1),
    ('account/photo/save', 'auth/account/photo-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);
