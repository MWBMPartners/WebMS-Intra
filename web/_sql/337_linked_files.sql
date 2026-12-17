-- =============================================================================
-- @file       web/_sql/337_linked_files.sql
-- @description Linking a file kept at Microsoft (OneDrive, SharePoint) or Google
--              (Drive) into the Documents library, without copying it:
--                - tblFileLinkAccount: a person's own connection to one of the
--                  two companies, holding the sign-in keys the company gave the
--                  portal for them, encrypted;
--                - tblDocumentLinks: for a document that is a link, the address
--                  of the file and what was found out about who can open it;
--                - the thirteen addresses of the new pages (twelve, and the help page);
--                - the installation-wide settings that switch it on and hold
--                  the two companies' app details (all off / empty).
--              Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

-- 🔑 A person's own connection. One row per person, per organisation, per company
--    (UNIQUE below), so connecting again replaces the keys rather than adding a
--    second row. The keys are encrypted with the same routine as every other
--    secret in the portal (encrypt_setting). Deleting the person deletes the row
--    (fk_fla_user), and so does the erasure routine (GdprEraser::catalogue()).
CREATE TABLE IF NOT EXISTS `tblFileLinkAccount` (
    `accountID`               INT          NOT NULL AUTO_INCREMENT,
    `siteID`                  INT          NOT NULL COMMENT 'The organisation the person connected it in',
    `userID`                  INT          NOT NULL COMMENT 'The person whose own account this is',
    `provider`                VARCHAR(20)  NOT NULL COMMENT 'microsoft or google',
    `providerAccountID`       VARCHAR(190) NOT NULL DEFAULT '' COMMENT 'The company''s own number for the account (Microsoft: the drive; Google: the permission id)',
    `accountLabel`            VARCHAR(255) DEFAULT NULL COMMENT 'What the person is shown to know which account it is: the name or e-mail address the company gave',
    `refreshTokenEnc`         TEXT         NOT NULL COMMENT 'Encrypted. Lets the portal ask for a new short-lived key without the person present',
    `accessTokenEnc`          TEXT         DEFAULT NULL COMMENT 'Encrypted. The short-lived key itself',
    `accessTokenExpiresAtUtc` DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with gmdate()',
    `scopes`                  VARCHAR(500) DEFAULT NULL COMMENT 'What the company says the person agreed to',
    `createdAt`               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`accountID`),
    UNIQUE KEY `uq_fla_site_user_provider` (`siteID`, `userID`, `provider`),
    KEY `idx_fla_user` (`userID`),
    CONSTRAINT `fk_fla_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_fla_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='A person''s own connection to Microsoft or Google, so they can pick a file to link into Documents';

-- 🔗 A document that is a link. The file itself is never copied: only its address
--    is kept, here, beside the ordinary tblDocuments row that holds the title,
--    the category and who added it. Deleting the document deletes this row.
CREATE TABLE IF NOT EXISTS `tblDocumentLinks` (
    `linkID`              INT           NOT NULL AUTO_INCREMENT,
    `documentID`          INT           NOT NULL,
    `siteID`              INT           NOT NULL,
    `provider`            VARCHAR(20)   NOT NULL COMMENT 'microsoft or google',
    `webUrl`              VARCHAR(2000) NOT NULL COMMENT 'The address the company gave for opening the file',
    `providerItemID`      VARCHAR(255)  NOT NULL COMMENT 'The company''s own number for the file, kept so the sharing check can be run again',
    `sharingVerdict`      VARCHAR(20)   NOT NULL DEFAULT 'unknown' COMMENT 'anyone, organisation, people or unknown: who could open it when it was last checked',
    `sharingCheckedAtUtc` DATETIME      NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP()',
    `createdAt`           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`linkID`),
    UNIQUE KEY `uq_doclink_document` (`documentID`),
    KEY `idx_doclink_site` (`siteID`),
    CONSTRAINT `fk_doclink_document` FOREIGN KEY (`documentID`) REFERENCES `tblDocuments`(`documentID`) ON DELETE CASCADE,
    CONSTRAINT `fk_doclink_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='For a document that is a link to a file at Microsoft or Google: where it is, and who could open it when checked';

-- 🛣️ The pages. Clean addresses; the files they point at are under web/_apps/.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('documents/link',                   'documents/link/index.php',               1),
    ('documents/link/microsoft',         'documents/link/microsoft.php',           1),
    ('documents/link/google',            'documents/link/google.php',              1),
    ('documents/link/select',            'documents/link/select.php',              1),
    ('documents/link/confirm',           'documents/link/confirm.php',             1),
    ('documents/link/recheck',           'documents/link/recheck.php',             1),
    ('account/integrations/files',            'account/integrations/files.php',            1),
    ('account/integrations/files/connect',    'account/integrations/files-connect.php',    1),
    ('account/integrations/files/callback',   'account/integrations/files-callback.php',   1),
    ('account/integrations/files/disconnect', 'account/integrations/files-disconnect.php', 1),
    ('admin/integrations/files',         'admin/integrations/files/index.php',     1),
    ('admin/integrations/files/save',    'admin/integrations/files/save.php',      1),
    ('help/linked-files',                'help/linked-files.php',                  0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ⚙️ The installation-wide settings. Linking is OFF until a global administrator
--    switches it on and types in each company's app details. The two secrets are
--    marked sensitive so they are stored encrypted and never shown back.
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
SELECT s.`k`, s.`v`, s.`sens`, s.`v`
FROM (
    SELECT 'fileLinks.enabled'                AS `k`, '0'      AS `v`, 0 AS `sens`
    UNION ALL SELECT 'fileLinks.microsoft.clientID',     '',       0
    UNION ALL SELECT 'fileLinks.microsoft.clientSecret', '',       1
    UNION ALL SELECT 'fileLinks.microsoft.tenant',       'common', 0
    UNION ALL SELECT 'fileLinks.google.clientID',        '',       0
    UNION ALL SELECT 'fileLinks.google.clientSecret',    '',       1
    UNION ALL SELECT 'fileLinks.google.apiKey',          '',       0
    UNION ALL SELECT 'fileLinks.google.appID',           '',       0
) AS s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblSettings` t WHERE t.`settingKey` = s.`k` AND t.`siteID` IS NULL
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('337_linked_files.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
