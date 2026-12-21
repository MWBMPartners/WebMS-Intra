-- Path: _sql/497_noticeboard_schedule_page.sql
-- Migration 497: the address of the full-schedule page for one noticeboard notice (#1257, PS).
--
-- /noticeboard/schedule?notice=<number> is where a notice's end time, "all day", repeats and
-- run of consecutive days are set (the board's own editor keeps its two simple choices). It is
-- protected (sign-in required); who may open it for a given notice is judged by the page itself.
-- The schedule's COLUMNS arrived in migration 496. Safe to run twice.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/schedule', 'noticeboard/schedule.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('497_noticeboard_schedule_page.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
