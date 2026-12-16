-- =============================================================================
-- @file       web/_sql/329_header_logo_only.sql
-- @description An organisation can show its logo at the top of every page in
--              place of its name. 0, the default, is "Logo and name": how every
--              portal has always looked. Set at Admin, Organisations. Safe to
--              run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

SET @col_exists = (
    SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblSites' AND `COLUMN_NAME` = 'headerLogoOnly'
);
SET @ddl = IF(@col_exists = 0,
    'ALTER TABLE `tblSites` ADD COLUMN `headerLogoOnly` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = the top of every page shows the logo without the organisation name. Only while a logo of its own is set.'' AFTER `logoPath`',
    'DO 0'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT INTO `tblMigrations` (`filename`) VALUES ('329_header_logo_only.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
