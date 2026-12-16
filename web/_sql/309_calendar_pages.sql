-- =============================================================================
-- Migration 309: calendar page addresses
--
-- Path: web/_sql/309_calendar_pages.sql
--
-- WHY. The "override or cancel one date" form saved into
-- `tblEventOccurrenceOverrides`, and nothing ever read that table: a date
-- "cancelled" there stayed on everybody's calendar. Each date in a series is
-- its own event, so the form and its save handler are removed. This takes
-- away the address of the handler. The page's own address stays, as a short
-- page that says where to edit the date, and THE TABLE STAYS with any rows an
-- installation holds.
--
-- It also adds one address: `calendar/year-planner`, the printed and PDF year
-- planner, for signed-in members only (isProtected = 1).
--
-- SAFE TO RUN TWICE. Deleting a row that is already gone changes nothing, and
-- the added address is written with ON DUPLICATE KEY UPDATE.
--
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- =============================================================================

DELETE FROM `tblRoutes` WHERE `routeKey` = 'calendar/event/overrides/save';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/year-planner', 'calendar/year-planner.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = 1;

INSERT INTO `tblMigrations` (`filename`) VALUES ('309_calendar_pages.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
