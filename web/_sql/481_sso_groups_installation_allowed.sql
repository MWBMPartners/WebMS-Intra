-- =============================================================================
-- Migration 481: the installation's own say on sign-in groups (D-263)
-- =============================================================================
-- Seeds `auth.ssoGroups.installationAllowed` ('true' = organisations may use
-- sign-in groups, the way the feature has always shipped). A global
-- administrator can change it on Admin, Integrations, Sign-in groups.
-- SAFE TO RUN TWICE: a choice already made is not changed.
-- =============================================================================

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'auth.ssoGroups.installationAllowed', 'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('481_sso_groups_installation_allowed.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;
