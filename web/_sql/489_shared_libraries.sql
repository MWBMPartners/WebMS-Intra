-- =============================================================================
-- 489_shared_libraries.sql
--
-- Shared libraries (D-259, stage 1): the SharePoint site libraries and Google
-- shared drives an administrator names for linking files into Documents (and,
-- in later stages, backups and recordings). Stage 1 only RECORDS them; nothing
-- here contacts Microsoft or Google.
--
--   A. tblSharedLibrary - one row per named library, per organisation. Holds no
--      personal data (a library is the organisation's own); createdByID says who
--      added it and empties if that account is erased. `libraryName` is NOT NULL
--      (empty for Google) so the unique key is not powerless over an empty column.
--   B. Two addresses for its page (admin/integrations/shared-libraries and /save).
--
-- Safe to run more than once. No MariaDB-only DDL.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblSharedLibrary` (
    `libraryID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL COMMENT 'The organisation this library belongs to',
    `provider`    VARCHAR(10)  NOT NULL COMMENT 'microsoft (a SharePoint site library) or google (a shared drive)',
    `label`       VARCHAR(100) NOT NULL COMMENT 'The administrator''s own name for it, for reading only',
    `libraryRef`  VARCHAR(300) NOT NULL COMMENT 'Microsoft: the SharePoint site address. Google: the shared drive ID',
    `libraryName` VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'Microsoft: the document library on that site (empty for Google)',
    `signInMode`  VARCHAR(10)  NOT NULL DEFAULT 'service' COMMENT 'service (one service account, preferred) or admin (an administrator''s own connected account)',
    `access`      VARCHAR(10)  NOT NULL DEFAULT 'read' COMMENT 'read, or write (needed later for backups and recordings)',
    `createdByID` INT          DEFAULT NULL COMMENT 'The administrator who added it; empty once that account is erased',
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`libraryID`),
    UNIQUE KEY `uq_sharedlib_ref` (`siteID`, `provider`, `libraryRef`, `libraryName`),
    KEY `idx_sharedlib_creator` (`createdByID`),
    CONSTRAINT `fk_sharedlib_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_sharedlib_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='SharePoint libraries and Google shared drives an administrator has named, per organisation';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/shared-libraries',      'admin/integrations/shared-libraries/index.php', 1),
    ('admin/integrations/shared-libraries/save', 'admin/integrations/shared-libraries/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('489_shared_libraries.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
