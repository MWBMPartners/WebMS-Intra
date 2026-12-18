-- =============================================================================
-- 340 - Emergency shutdown: its address and its switch
--
-- Admin, Maintenance, Emergency shutdown takes the whole portal offline at once.
-- The button's switch is the setting below, seeded OFF. (The other way to switch
-- it on is a file, which needs no database row.)
--
-- Safe to run twice: INSERT IGNORE / ON DUPLICATE KEY.
-- =============================================================================

INSERT IGNORE INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/maintenance/emergency', 'admin/maintenance/emergency.php', 1);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.emergency.active', '0', '0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);
