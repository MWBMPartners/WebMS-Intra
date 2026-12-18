-- =============================================================================
-- @file       web/_sql/400_directory_sync.sql
-- @description Directory user sync from Microsoft Entra ID. Two tables (one row
--              of choices and last-run counts per organisation, and the
--              portal's memory about each person it has matched), three
--              addresses. OFF by default per organisation. Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

-- 🗂️ Directory sync (migration 400). `tblDirectorySync` is one row per
--    organisation: whether the sync is off, preview only or on, the most
--    switch-offs one run may make, and COUNTS from the last run (never a name
--    or an e-mail address). A missing row means off.
CREATE TABLE IF NOT EXISTS `tblDirectorySync` (
    `siteID`          INT         NOT NULL,
    `syncMode`        VARCHAR(8)  NOT NULL DEFAULT 'off' COMMENT 'off | preview | on',
    `switchOffCap`    INT         NOT NULL DEFAULT 20 COMMENT 'The most people one run may switch off; past it the run switches off nobody. 1 to 100',
    `lastSeenCount`   INT         DEFAULT NULL COMMENT 'How many directory people the last good read returned; a read under half of it is refused',
    `lastRunAt`       DATETIME    DEFAULT NULL COMMENT 'When the last run finished, on the database clock',
    `lastOutcome`     VARCHAR(20) DEFAULT NULL COMMENT 'A fixed word: done, preview, empty, shrunk, over_cap, no_token, no_permission, unreachable, bad_answer, not_set_up, could_not_read',
    `lastSwitchedOff` INT         NOT NULL DEFAULT 0,
    `lastWouldSwitchOff` INT      NOT NULL DEFAULT 0,
    `lastHeldBack`    INT         NOT NULL DEFAULT 0 COMMENT 'Administrators and kept-on people listed for a human instead',
    `runningSince`    DATETIME    DEFAULT NULL COMMENT 'Set while a run is going, so two cannot overlap; a claim older than ten minutes is ignored',
    PRIMARY KEY (`siteID`),
    CONSTRAINT `fk_dirsync_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 🧠 The portal's memory about one person it has matched to the directory:
--    `seen` (found switched on there), `switched_off` (the sync switched their
--    membership off, because of `cause`) or `kept_on` (an administrator
--    switched them back on, so the sync leaves them alone until the
--    directory's answer for them changes).
CREATE TABLE IF NOT EXISTS `tblDirectorySyncPerson` (
    `personID` INT         NOT NULL AUTO_INCREMENT,
    `siteID`   INT         NOT NULL,
    `userID`   INT         NOT NULL,
    `syncState` VARCHAR(12) NOT NULL DEFAULT 'seen' COMMENT 'seen | switched_off | kept_on',
    `cause`    VARCHAR(10) DEFAULT NULL COMMENT 'disabled | missing; empty for seen',
    `changedAt` DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the portal last changed this note, on the database clock',
    PRIMARY KEY (`personID`),
    UNIQUE KEY `uq_dirsyncperson` (`siteID`, `userID`),
    KEY `idx_dirsyncperson_user` (`userID`),
    CONSTRAINT `fk_dirsyncperson_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_dirsyncperson_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/directory-sync',      'admin/integrations/directory-sync/index.php', 1),
    ('admin/integrations/directory-sync/save', 'admin/integrations/directory-sync/save.php',  1),
    ('admin/integrations/directory-sync/run',  'admin/integrations/directory-sync/run.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('400_directory_sync.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
