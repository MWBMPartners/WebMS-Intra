-- =============================================================================
-- 334_settings_topic_pages.sql
--
-- The Settings area's plain-English topic pages (#1240) save through one new
-- address, settings/topic-save. The pages themselves are drawn at the existing
-- /settings address, so nothing else is needed.
--
-- Safe to run more than once.
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('settings/topic-save', 'settings/topic-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('334_settings_topic_pages.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
