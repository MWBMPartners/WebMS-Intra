-- Path: _sql/498_noticeboard_manage_pages.sql
-- Migration 498: the addresses of the noticeboard manage section (#1257, packages P3 and P4).
--
-- /noticeboard/manage is where a board's notices, categories, settings and managers are looked
-- after. Every address is protected (sign-in required); who may open each is judged by the page
-- itself, through Portal\Core\NoticeboardBoards, and anybody else gets the same plain "not found".
-- No table changes: the storage arrived in migration 496. Safe to run twice.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/manage',            'noticeboard/manage/index.php',      1),
    ('noticeboard/manage/board',      'noticeboard/manage/board.php',      1),
    ('noticeboard/manage/act',        'noticeboard/manage/act.php',        1),
    ('noticeboard/manage/notice',     'noticeboard/manage/notice.php',     1),
    ('noticeboard/manage/remove',     'noticeboard/manage/remove.php',     1),
    ('noticeboard/manage/categories', 'noticeboard/manage/categories.php', 1),
    ('noticeboard/manage/new',        'noticeboard/manage/new.php',        1),
    ('noticeboard/manage/archive',    'noticeboard/manage/archive.php',    1),
    ('noticeboard/manage/settings',   'noticeboard/manage/settings.php',   1),
    ('noticeboard/manage/managers',   'noticeboard/manage/managers.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('498_noticeboard_manage_pages.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
