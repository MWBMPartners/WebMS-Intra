-- =============================================================================
-- 350 - Custom logos: three shapes, each in normal, dark, colour-blind-safe
--       and "still image" (reduced motion) versions
--
-- One row = one uploaded logo file for one organisation.
--   shape: square (emblem only) | wide (emblem + name, header) | signin (taller, sign-in pages)
--   mode : normal | dark | cb (colour-blind safe) | still (shown instead of an animated logo
--          when the visitor has asked their device for less motion)
-- `fileName` is the stored name in _uploads/brand (served only by brand/logo, never straight
-- from disk). `isAnimated` is 1 for an animated SVG or an APNG. `stillFileName` is, for an
-- APNG, the still picture the portal cut out of it at upload time (NULL otherwise).
--
-- The older single-logo columns on tblSites stay and are used for an organisation that has
-- no row here at all. Safe to run twice.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblSiteLogos` (
    `siteLogoID`    INT         NOT NULL AUTO_INCREMENT,
    `siteID`        INT         NOT NULL COMMENT 'FK → tblSites.siteID',
    `shape`         VARCHAR(10) NOT NULL COMMENT 'square | wide | signin',
    `mode`          VARCHAR(10) NOT NULL COMMENT 'normal | dark | cb | still',
    `fileName`      VARCHAR(64) NOT NULL COMMENT 'Stored name in _uploads/brand: 32 hex characters and an extension',
    `isAnimated`    TINYINT(1)  NOT NULL DEFAULT 0 COMMENT '1 = animated SVG or APNG',
    `stillFileName` VARCHAR(64) NULL DEFAULT NULL COMMENT 'For an APNG: the still picture made from it at upload. NULL otherwise',
    `updatedAt`     DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`siteLogoID`),
    UNIQUE KEY `uq_sitelogo` (`siteID`, `shape`, `mode`),
    KEY `idx_sitelogo_file` (`fileName`),
    CONSTRAINT `fk_sitelogo_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='An organisation''s uploaded logos, one row per shape and mode.';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/sites/logos',      'admin/sites/logos.php',      1),
    ('admin/sites/logos/save', 'admin/sites/logos-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('350_custom_logos.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
