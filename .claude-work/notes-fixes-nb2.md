# Notes for the shared documents (fixes round nb2)
RELEASE-NOTES.md (under "## Unreleased"), plain English, for the caller to add:
- Noticeboard, Manage: "Save these" on a notice row now changes only what you changed, so a page left open can no longer undo a colleague's change (a notice they made a draft, or its dates).
- Noticeboard: the Up and Down buttons now count only the notices listed under "Pinned"; a pinned notice that has ended or is a fallback offers just "Unpin".
- Noticeboard pictures: very large photos are stored as sent (with the reason) instead of risking the server running out of memory; when someone who uploaded a picture is erased, their private original (which may hold where the photo was taken) is deleted and the cleaned poster stays; an original that cannot be deleted no longer gets forgotten.
- Colour-blind mode: warning text on light pages is now clearly different from error text.
Both commits say Codex has not reviewed them; the first one has no release-note line yet (check_release_notes.py reports it until the line is added).

DEV_NOTES.md lines:
- #1257 manage: `NoticeboardManage::setFlag()` takes `?bool $was` and `setDates()` takes `?array $rawWas` (what the page SHOWED); the row form sends `wasDrawn=1` and `was[...]`. Judged on the row read under the lock: a day changed meanwhile is refused, a flag already as wanted is a no-op. A post with no `wasDrawn` is applied as drawn (older forms). `NoticeboardManage::isVisiblyPinned()` is the ONE test of the page's "Pinned" group, asked by board.php and move().
- ImageClean: MAX_PIXELS 16,000,000; `neededBytes()` (5 bytes a pixel, x2 when a turn is needed) and `memoryAllows()` (half of memory_limit minus use). Measured: a 6000x6600 JPEG took 198 MB real memory under a 128 MB limit (GD memory is outside PHP's limit).
- D-282: `GdprEraser::eraseNoticeboardOriginals()` runs BEFORE the walk (the walk empties `createdByID`), throws on failure, audit table word `NoticeboardPictureOriginals`, names no file. Test: tools/noticeboard-originals-selftest.php (needs a DB and `chattr +i`; wire it in portal-selftests.yml and run-all-selftests.sh). gdpr-eraser-selftest stops early at section 15 on MariaDB (no performance_schema.data_lock_waits) both at HEAD and now: identical stop, no new failure before it.
- NoticeboardMedia::cleanupOrphans keeps the row when the private original cannot be deleted (log code CLEANUP_ORIGINAL_UNLINK_FAIL, no file name).
- portal.css: colour-blind mode, light theme: --portal-warning-text #715300 (7.1:1 on white, 6.7:1 on #f7f8fa; 1.85:1 against danger #d55e00, was 1.3:1 with #b45309).
