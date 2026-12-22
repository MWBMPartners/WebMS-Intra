-- =============================================================================
-- Migration 495: what the room-booking form shows about a day (M16, D-276)
-- =============================================================================
-- Path:        web/_sql/495_booking_day_list.sql
-- Description: Two settings.
--                - resources.dayList.mode: the installation's choice, and the
--                  widest any organisation may choose. 'times' (the default:
--                  taken times only), 'title' (times and what each booking is
--                  for) or 'who' (times and who booked).
--                - resources.dayList.orgMode: an organisation's own choice,
--                  which may only be the same or narrower. Empty follows the
--                  installation.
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
              SELECT 'resources.dayList.mode' AS `k`,    'times' AS `v`
    UNION ALL SELECT 'resources.dayList.orgMode',        ''
) AS s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblSettings` t WHERE t.`settingKey` = s.`k` AND t.`siteID` IS NULL
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('495_booking_day_list.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
