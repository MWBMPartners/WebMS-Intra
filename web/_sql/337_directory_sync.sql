-- =============================================================================
-- 337_directory_sync.sql
--
-- Directory user sync: add the people who join an organisation's Microsoft 365
-- or Google Workspace directory, and switch off (never delete) the people who
-- leave it. Nothing is automatic: the feature ships switched off, and an
-- administrator must see a preview before it can be turned on.
--
-- Two tables, the settings, two scheduled-job and admin addresses.
--
--   tblDirectorySyncPerson  One row per directory person whose account the
--                           sync manages. It holds a ONE-WAY FINGERPRINT of the
--                           directory's own identifier (never the identifier,
--                           and never a name or an e-mail address). When the
--                           account is erased the row stays and its account
--                           number is emptied: that is what stops a person who
--                           asked to be forgotten from being created again the
--                           next night while they are still in the directory.
--   tblDirectorySyncRun     One row per preview or run: counts and one word.
--                           Nothing about any person.
--
-- Safe to run more than once. Nothing is switched on by running it.
--
-- NOTE for editors: never put a literal "--" inside a COMMENT or string in this
-- file: check_schema_seed_parity.py strips from any "--" to end-of-line, even
-- inside quotes. Use an em dash instead.
--
-- @package    Portal
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblDirectorySyncPerson` (
    `personID`          INT          NOT NULL AUTO_INCREMENT,
    `siteID`            INT          NOT NULL COMMENT 'The organisation whose directory sync manages this person',
    `provider`          VARCHAR(20)  NOT NULL COMMENT 'ms365 or google',
    `directoryKey`      CHAR(64)     NOT NULL COMMENT 'SHA-256 of the provider and the directory''s own identifier for the person. A one-way fingerprint: it cannot be turned back into a name or an address, and it is all that is kept once the account is erased',
    `userID`            INT          DEFAULT NULL COMMENT 'The account. EMPTY means the account was erased or removed: the row is kept so the sync never creates that person again',
    `firstSeenAtUtc`    DATETIME     NOT NULL COMMENT 'A MOMENT IN UTC: when the sync first saw this person in the directory',
    `lastSeenAtUtc`     DATETIME     NOT NULL COMMENT 'A MOMENT IN UTC: the last complete directory read that listed this person as active',
    `goneSinceUtc`      DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC: when a complete directory read first found them missing or disabled. Empty while they are in the directory. The account is switched off only after the waiting period',
    `switchedOffBySync` TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 when THIS sync switched the account off. Only such an account is switched back on by the sync when the person returns; one an administrator switched off stays off',
    PRIMARY KEY (`personID`),
    UNIQUE KEY `uq_dirsyncperson_site_provider_key` (`siteID`, `provider`, `directoryKey`),
    KEY `idx_dirsyncperson_user` (`userID`),
    CONSTRAINT `fk_dirsyncperson_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_dirsyncperson_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='People whose accounts the directory sync manages (one-way fingerprints only). A row with no account is a standing "do not create again" mark.';

CREATE TABLE IF NOT EXISTS `tblDirectorySyncRun` (
    `runID`             INT          NOT NULL AUTO_INCREMENT,
    `siteID`            INT          NOT NULL,
    `provider`          VARCHAR(20)  NOT NULL DEFAULT '' COMMENT 'ms365 or google, as set when the run began',
    `startedAtUtc`      DATETIME     NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP()',
    `finishedAtUtc`     DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC. Empty means the run began and never finished',
    `kind`              ENUM('preview','scheduled','manual') NOT NULL COMMENT 'preview: looked and changed nothing. scheduled: the scheduled job. manual: an administrator pressed Run now',
    `outcome`           VARCHAR(20)  NOT NULL DEFAULT '' COMMENT 'ok, refused (it deliberately did nothing) or failed. One word, never the words of a fault',
    `reason`            VARCHAR(40)  NOT NULL DEFAULT '' COMMENT 'One fixed word saying why a run was refused or failed, from DirectorySync::REASONS. Never a message from the provider',
    `directoryCount`    INT          NOT NULL DEFAULT 0 COMMENT 'How many active people the directory listed',
    `createdCount`      INT          NOT NULL DEFAULT 0,
    `switchedOffCount`  INT          NOT NULL DEFAULT 0,
    `switchedOnCount`   INT          NOT NULL DEFAULT 0,
    `heldBackCount`     INT          NOT NULL DEFAULT 0 COMMENT 'People the sync saw and deliberately left alone',
    PRIMARY KEY (`runID`),
    KEY `idx_dirsyncrun_site_started` (`siteID`, `startedAtUtc`),
    CONSTRAINT `fk_dirsyncrun_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='One row per directory sync preview or run: counts and one word. Nothing about any person.';

-- Settings. Everything ships off and empty. The three secrets (the Microsoft
-- client secret, the Google service-account key and the scheduled job's token)
-- are seeded with the secret mark on.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'directorysync.enabled',                   'false', 'false', 0),
    (NULL, 'directorysync.provider',                  '',      '',      0),
    (NULL, 'directorysync.createAccounts',            'true',  'true',  0),
    (NULL, 'directorysync.switchOffLeavers',          'true',  'true',  0),
    (NULL, 'directorysync.graceHours',                '24',    '24',    0),
    (NULL, 'directorysync.maxSwitchOffPercent',       '20',    '20',    0),
    (NULL, 'directorysync.previewedAtUtc',            '',      '',      0),
    (NULL, 'directorysync.ms365.tenantID',            '',      '',      0),
    (NULL, 'directorysync.ms365.clientID',            '',      '',      0),
    (NULL, 'directorysync.ms365.clientSecret',        '',      '',      1),
    (NULL, 'directorysync.google.adminEmail',         '',      '',      0),
    (NULL, 'directorysync.google.serviceAccountJson', '',      '',      1),
    (NULL, 'directorysync.cron_token',                '',      '',      1)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- Addresses. The four admin pages check the signed-in administrator inside
-- themselves (isProtected = 1). The scheduled job checks its own token.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('cron/directory-sync',                       'cron/directory-sync.php',                       0),
    ('admin/integrations/directory-sync',         'admin/integrations/directory-sync/index.php',   1),
    ('admin/integrations/directory-sync/save',    'admin/integrations/directory-sync/save.php',    1),
    ('admin/integrations/directory-sync/preview', 'admin/integrations/directory-sync/preview.php', 1),
    ('admin/integrations/directory-sync/run',     'admin/integrations/directory-sync/run.php',     1),
    ('help/directory-sync',                       'help/directory-sync.php',                       0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('337_directory_sync.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
