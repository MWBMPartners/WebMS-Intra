# Noticeboards P3 + P4 (manage section, boards and managers) — lines for the coordinator

## RELEASE-NOTES.md (under "## Unreleased")
- Noticeboard managers get a "Manage noticeboards" area: pin and reorder notices, set show-from and show-until days, mark notices shared out, fallback or draft, remove a notice (after a confirm page), edit a board's categories, and (for administrators) make, rename, archive and restore boards and choose their managers.
- The public website's picture list and "notices on the website today" count now use the same "still live" day rule as the website door itself.

## tools/run-all-selftests.sh
- tools/noticeboard-manage-pages-selftest.php (web + MariaDB/MySQL; needs the same SELFTEST_DB_* and port arguments as noticeboard-schedule-pages-selftest.php)

## portal-selftests.yml (copy the noticeboard-schedule-pages step, change the file name)
- name: Noticeboard manage pages (self-test) -> php tools/noticeboard-manage-pages-selftest.php

## DEV_NOTES.md
- `Portal\Core\NoticeboardManage` is the ONE writer for the manage pages. `inBoard()` is the chokepoint: begin, lock the board row FOR UPDATE, ask the right again on facts read inside (level `notices` = mayEditNotices, `boards` = mayManageBoards), work, commit. Notice rows are always read through `NoticeboardBoards::boardWhere()`.
- Known limit: `api/save.php` reads categories before its own transaction, so a save at the moment its category is archived can land in an archived category.
- Bundle hand-edits 24 (`cats()` reads `host.categories`) and 25 (pinned notices first, in `order`). `check_noticeboard_bundle_hooks.py` pins both (26 self-test plants).
- Leftover fix: `PublicDoor::media()` and `PublicWebsiteSetup::countsOnWebsiteToday()` use `NoticeboardSchedule::posterWhere(...,true)` / `liveRows` / `publicTodayIds`.
- Plants (all red then restored byte-identical): rights recheck, boardWhere in lockPoster, act.php CSRF, managers gate, rename rewrite, archive-in-use, website mayPublish, default-board archive. NINTH plant (remove's revision test) stays green: the UPDATE's own `AND revision = ?` is a second guard, so it is belt and braces, not covered by a check of its own.

## Not run
- Real browser test of the manage pages; the Dom sections of public-door-selftest.php (PHP 8.3 here; everything before section V passes).
