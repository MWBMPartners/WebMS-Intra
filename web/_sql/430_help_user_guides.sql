-- =============================================================================
-- Migration 430: ten in-app help guides for everyday users
-- =============================================================================
-- What this adds: the addresses of ten new Help Centre pages written for members,
-- volunteers and staff (not administrators): signing in, My account, phone and
-- offline use, finding your way around, news and live streams, people and
-- community, serving and planning, files and media, giving and pledges, and
-- children / visitors / pastoral care. Like the other help pages they are open
-- (isProtected = 0): they hold no personal data, and each section of a page is
-- left out while the app it describes is switched off.
--
-- SAFE TO RUN TWICE: ON DUPLICATE KEY UPDATE only restates the target file.
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('help/signing-in',                'help/signing-in.php',                0),
    ('help/my-account',                'help/my-account.php',                0),
    ('help/phone-and-offline',         'help/phone-and-offline.php',         0),
    ('help/finding-things',            'help/finding-things.php',            0),
    ('help/news-and-updates',          'help/news-and-updates.php',          0),
    ('help/people-and-community',      'help/people-and-community.php',      0),
    ('help/serving-and-planning',      'help/serving-and-planning.php',      0),
    ('help/files-and-media',           'help/files-and-media.php',           0),
    ('help/giving-and-pledges',        'help/giving-and-pledges.php',        0),
    ('help/children-visitors-and-care','help/children-visitors-and-care.php',0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('430_help_user_guides.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;
