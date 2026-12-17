-- =============================================================================
-- Migration 421: the API documentation is its own app, with its own switch
--                (D-250)
-- =============================================================================
-- What this adds: the setting `api-docs.enabled`, the on/off switch for the
-- "API documentation" app (the browsable Swagger UI page at /api-docs and the
-- signed-in way into /openapi.json). It ships ON ('1') so nothing changes for
-- an installation that already uses the page. Switched off, the page and the
-- signed-in way into the description answer the ordinary "page not found"; a
-- program sending an API key to /openapi.json is not affected.
--
-- SAFE TO RUN TWICE: ON DUPLICATE KEY UPDATE touches `defaultValue` only, so a
-- choice an administrator has made is never changed.
-- =============================================================================

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api-docs.enabled', '1', '1', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('421_api_docs_app.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;
