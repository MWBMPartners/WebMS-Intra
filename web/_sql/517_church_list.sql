-- =============================================================================
-- Migration 517: the Adventist church's organisation list (D-293, D-298)
-- =============================================================================
-- Path:        web/_sql/517_church_list.sql
-- Description: The one copy of the published list (bodies of the church: name,
--              kind, code, unit number, path), when it was asked for, and what
--              each organisation accepted. Off everywhere until an
--              administrator switches it on for their own organisation. Also
--              the members' app switch and the pages' addresses. No column
--              names a person.
-- Safe to run twice: CREATE IF NOT EXISTS; settings are never overwritten.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblChurchListEntry` (
    `listKey`      VARCHAR(20)  NOT NULL COMMENT 'Which published list (adventist)',
    `entryCode`    VARCHAR(20)  NOT NULL COMMENT 'The church''s own code for the body',
    `unitID`       INT UNSIGNED NOT NULL COMMENT 'The body''s unit number',
    `parentUnitID` INT UNSIGNED DEFAULT NULL COMMENT 'The unit number directly above; empty for the top',
    `kindCode`     VARCHAR(12)  NOT NULL COMMENT 'Kind code (AG, AD, AUC, ALC and so on)',
    `entryName`    VARCHAR(200) NOT NULL COMMENT 'Official name, as published',
    `treePath`     VARCHAR(255) NOT NULL COMMENT 'Unit numbers from the top down, |1||2|',
    PRIMARY KEY (`listKey`, `entryCode`),
    UNIQUE KEY `uq_churchlist_unit` (`listKey`, `unitID`),
    KEY `idx_churchlist_name` (`listKey`, `entryName`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='The one copy of the Adventist church''s published organisation list (D-298). Replaced whole.';

CREATE TABLE IF NOT EXISTS `tblChurchListFetch` (
    `listKey`        VARCHAR(20) NOT NULL,
    `lastAttemptUtc` DATETIME    DEFAULT NULL COMMENT 'A real moment, UTC',
    `lastSuccessUtc` DATETIME    DEFAULT NULL COMMENT 'A real moment, UTC',
    `nextDueUtc`     DATETIME    DEFAULT NULL COMMENT 'A real moment, UTC',
    `leaseUntilUtc`  DATETIME    DEFAULT NULL COMMENT 'A real moment, UTC: one run asks at a time',
    `lastProblem`    VARCHAR(30) NOT NULL DEFAULT '' COMMENT 'A fixed word, never the reply',
    `entryCount`     INT         NOT NULL DEFAULT 0,
    PRIMARY KEY (`listKey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='When the church organisation list was last asked for (D-298).';

CREATE TABLE IF NOT EXISTS `tblChurchListMatch` (
    `siteID`        INT          NOT NULL,
    `listKey`       VARCHAR(20)  NOT NULL,
    `entryCode`     VARCHAR(20)  NOT NULL,
    `unitID`        INT UNSIGNED NOT NULL,
    `matchKind`     ENUM('belongs','self') NOT NULL,
    `showMembers`   TINYINT      NOT NULL DEFAULT 0,
    `acceptedJson`  MEDIUMTEXT   NOT NULL COMMENT 'The accepted chain, top first (church-list-accepted.schema.json)',
    `keptOursHash`  CHAR(64)     DEFAULT NULL COMMENT 'The difference the administrator chose to keep theirs over',
    `acceptedAtUtc` DATETIME     NOT NULL COMMENT 'A real moment, UTC',
    PRIMARY KEY (`siteID`),
    CONSTRAINT `fk_churchlistmatch_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='What each organisation accepted from the church organisation list (D-298).';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'churchlist.adventist.withheld', '0', '0', 0),
    (NULL, 'churchlist.adventist.enabled', '0', '0', 0),
    (NULL, 'our-place.enabled', '1', '1', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/church-list',      'admin/integrations/church-list/index.php', 1),
    ('admin/integrations/church-list/save', 'admin/integrations/church-list/save.php',  1),
    ('our-place',                           'our-place/index.php',                      1),
    ('help/church-list',                    'help/church-list.php',                     1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('517_church_list.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
