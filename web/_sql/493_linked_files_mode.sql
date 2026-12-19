-- =============================================================================
-- @file       web/_sql/493_linked_files_mode.sql
-- @description How people may link files from company libraries (#1251, D-266):
--                - fileLinks.mode: the installation's choice, 'named' (the
--                  default: only what a person owns or an administrator named),
--                  'links' (pasted web addresses only, no connected account) or
--                  'wide' (a wider read permission: needs the acknowledgement);
--                - fileLinks.wideAcknowledged: '1' only after a global
--                  administrator ticked the warning box; 'wide' counts for
--                  nothing without it;
--                - fileLinks.orgMode: an organisation's own choice, which may
--                  only be the same or narrower than the installation's.
--              Safe to run twice.
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`)
SELECT NULL, s.`k`, s.`v`, s.`v`, 0
FROM (
              SELECT 'fileLinks.mode' AS `k`,             'named' AS `v`
    UNION ALL SELECT 'fileLinks.wideAcknowledged',        '0'
    UNION ALL SELECT 'fileLinks.orgMode',                 ''
) AS s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblSettings` t WHERE t.`settingKey` = s.`k` AND t.`siteID` IS NULL
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('493_linked_files_mode.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
