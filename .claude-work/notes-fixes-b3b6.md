# Fixes to B3 and B6 after the independent check — lines for files I was told not to edit

## RELEASE-NOTES.md (under "## Unreleased")
- Noticeboard: a calendar file or PDF taken from a notice is now counted once, not twice; repeating the same look within a minute from one sign-in is not counted again; looks at a test copy of the portal are not added to the live totals.
- Noticeboard: a manager must now also tick before approving a member's video when the portal could not fully read it (it may hold a filming location), and the portal now reads the 3GPP place atom as well.

## DEV_NOTES.md
- Bundle hand-edit 44 (#1257): the portal's own calendar file and PDF are counted by the server (`ics.php`, `pdf.php`, the public door) and NOT by the board's beacon; only the file the page makes itself sends `count('ics')`. `check_noticeboard_bundle_hooks.py` pins all three handlers (89 self-test cases).
- `NoticeboardCountThrottle::allow()` (session only, once per notice and kind per 60 s) is deliberately a separate class: `check_noticeboard_counts_anonymous.py` forbids the counting files from reading the session at all. Not a guard against a fresh sign-in or a wait.
- `NoticeboardSuggestions::hiddenDetailsOf()` now returns `needsTick` (a place found OR the video could not be fully read); `approve()` judges it under the lock; `hasLocation` keeps its old meaning.
- `NoticeboardCounts::bumpLive()` deleted (nothing called it). The public door counts nothing on a test copy (`$testCopy`, from `testCopyDoorRule()`).

## api-spec.json (not mine): `counted` description could add "false also when the same session already counted this notice and kind in the last minute".

## Not done / for the owner
- Small-board inference: not implemented. The managers' "looked at" figures on a board with 1 or 2 members show that someone looked; hiding totals below 5 would need the board's audience size (roles/groups), which is not a simple read. Suggest: show "fewer than 5" for a board whose named audience is under 5 people.
- The PDF-carried QR (NoticeFiles) still has no `?via=qr`; unchanged.
- Test-copy count test (NTC08-NTC10) is in the live section of public-door-selftest.php and ran here; the T-section of that file cannot run on PHP 8.3 (Dom\HTMLDocument).
