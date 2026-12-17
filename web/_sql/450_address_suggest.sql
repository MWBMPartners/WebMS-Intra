-- =============================================================================
-- Migration 450: address suggestions while typing (switch, OFF) and its address
-- =============================================================================
-- Adds the installation-wide setting `geo.addressSuggest` (seeded 'false': it
-- sends half-typed addresses to an outside company, so nothing happens until a
-- global administrator ticks it on the Geocoding page) and the address
-- `geo/suggest`. SAFE TO RUN TWICE: a choice already made is not changed.
-- =============================================================================

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'geo.addressSuggest', 'false', 'false', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('geo/suggest', 'geo/suggest.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('450_address_suggest.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;
