-- Path: _sql/500_noticeboard_events.sql
-- Migration 500: send an event to a noticeboard (#1257, package PE, D-278).
--
-- The storage for a notice that comes from an event (tblNoticeboardPosters.eventID and isEventCard) and for a
-- board that carries events by category (tblNoticeboards.autoEvents and autoEventCategories) arrived in
-- migration 496. This migration adds only:
--   * the two addresses: the "Send to noticeboard" page and the page where administrators choose the rules;
--   * the settings, as installation-wide rows (an organisation's own row, where it has one, wins over them
--     EXCEPT where noted):
--       noticeboard.sendEventRule        who may press "Send to noticeboard": manager-of-both (an event manager
--                                        who also manages the board), event-editor (anyone who can edit the
--                                        event) or administrator. An organisation chooses within the limit below.
--       noticeboard.sendEventRuleLimit   the LOOSEST rule the installation lets an organisation choose. Installation
--                                        row only; an organisation's own row of this key is never read.
--       noticeboard.eventCardMode        generated (an event with no picture or video gets a plain card of its
--                                        name, date, time and place) or needs-poster (no card is made).
--       noticeboard.autoEventsAllowed    1 or 0: whether boards may carry events by category. The installation's
--                                        0 beats an organisation's 1 (the stricter wins).
-- Safe to run twice.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/send-event',    'noticeboard/send-event.php',    1),
    ('noticeboard/manage/events', 'noticeboard/manage/events.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'noticeboard.sendEventRule',      'manager-of-both', 'manager-of-both', 0),
    (NULL, 'noticeboard.sendEventRuleLimit', 'event-editor',    'event-editor',    0),
    (NULL, 'noticeboard.eventCardMode',      'generated',       'generated',       0),
    (NULL, 'noticeboard.autoEventsAllowed',  '1',               '1',               0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('500_noticeboard_events.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
