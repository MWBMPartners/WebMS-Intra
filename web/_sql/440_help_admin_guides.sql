-- =============================================================================
-- Migration 440: ten in-app help guides for administrators
-- =============================================================================
-- What this adds: the addresses of ten new Help Centre pages written for
-- administrators, in plain words: people and roles, how Settings works, apps and
-- organisations, branding and logos, sign-in, connecting other services, the
-- API and notifications, keeping the portal safe (backups, upgrades, emergency
-- shutdown), privacy and erasure, and day-to-day running.
--
-- Like help/admin-first-steps they are protected (sign-in needed) and each page
-- also tells a member who opens it that it is for administrators.
--
-- SAFE TO RUN TWICE: ON DUPLICATE KEY UPDATE only restates the target file.
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('help/admin-people-and-roles',    'help/admin-people-and-roles.php',    1),
    ('help/admin-settings',            'help/admin-settings.php',            1),
    ('help/admin-apps',                'help/admin-apps.php',                1),
    ('help/admin-branding',            'help/admin-branding.php',            1),
    ('help/admin-sign-in',             'help/admin-sign-in.php',             1),
    ('help/admin-integrations',        'help/admin-integrations.php',        1),
    ('help/admin-api-and-alerts',      'help/admin-api-and-alerts.php',      1),
    ('help/admin-safety',              'help/admin-safety.php',              1),
    ('help/admin-privacy',             'help/admin-privacy.php',             1),
    ('help/admin-running-the-portal',  'help/admin-running-the-portal.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('440_help_admin_guides.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;
