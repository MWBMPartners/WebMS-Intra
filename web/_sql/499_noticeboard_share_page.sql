-- Path: _sql/499_noticeboard_share_page.sql
-- Migration 499: the address of a noticeboard's "put this board on a website or screen" page (#1257, package P5).
--
-- /noticeboard/manage/share?board=N shows, for one board, the line to paste into a website, the link for a
-- foyer screen and how to share a single notice. It is protected (sign-in required); who may open it is judged
-- by the page itself, through Portal\Core\NoticeboardBoards, and anybody else gets the same plain "not found".
-- No table changes: the colours, the combined board's sources and the per-board foyer links were stored by
-- migration 496. Safe to run twice.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/manage/share', 'noticeboard/manage/share.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('499_noticeboard_share_page.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
