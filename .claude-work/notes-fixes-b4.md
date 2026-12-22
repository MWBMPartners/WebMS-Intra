# Noticeboard batch B4: fixes after the independent check (#1257) — lines for files I was told not to edit

## RELEASE-NOTES.md, under "## Unreleased" (add; replaces the picture-or-video wording of the B4 line)
- Noticeboard: a member's suggested notice can carry a picture or a YouTube/Vimeo link, but not a video file (a video file can carry where it was filmed). Suggestions no longer show on the "public website" page to people who may not manage that board.

## DEV_NOTES.md (add to the B4 section)
- The website page (`noticeboard/website.php`) is reached by any signed-in member, so the PAGE decides what a viewer sees: a notice of a board they manage; otherwise only a non-draft notice of an open-to-every-member, non-archived board; never an unfinished suggestion (the page and `NoticeboardManage::setWebsite` both refuse a tick on one). A tick on a notice the viewer cannot see answers "could not be found".
- Video FILES are refused on a suggestion (`NoticeboardSuggestions::acceptFile`): `ImageClean` keeps video as sent, so the place it was filmed would go public on approval. This NARROWS D-281 ("a picture or video"); the owner is to be told. Video links still work.
- `NoticeboardAlerts::liveNotices()` looks at what STILL NEEDS an alert first (newest first, bounded by `NoticeboardAlerts::$rowLimit`, 500), then at what is done (for the round-up's "coming up" list). Limit: a once-only notice more than a day over is left out of the first query; a repeating notice that has ended is not, so more than 500 ended-but-unmarked repeating notices on one board could still crowd the batch (very unlikely; they get marked when they were live).
- Migration 501 marked EVERY existing non-draft notice as alerted and pushed, including ones scheduled to show LATER. A notice cannot be marked before its show-from day, so `reopenBackfilled()` clears a mark whose local day is earlier than the notice's `showFrom` (conditional UPDATE) and the notice is announced when it appears. Known limit: a notice with no `showFrom` that the upgrade marked while it was not yet live for another reason (none exists: the sweep marks only what is live).
- More than five new notices at once: each person is counted ONLY the notices they may see (`NoticeboardEvents::visibleTo`); people with the same count share one message; someone who can see none gets none.
- The manager e-mail: `suggestMailedAt` is written BEFORE sending (leans to "never twice"); a failed send is not retried, the suggestion still shows on the Suggestions page.
- A suggestion a manager removed is still in the member's data copy (`noticesYouSuggested`, field `removedByManager` = 1) until an erasure.
- The suggest page asks `whyNotSendNow()` (rule and waiting limit) before any file is stored. Nothing outside can tell that from "stored then discarded" (the page discards on refusal), so the order is pinned as text in V5b.

## tools/run-all-selftests.sh — add
tools/noticeboard-b4-fixes-selftest.php   (HTTP; needs SELFTEST_DB_NAME=selftest_..., curl, proc_open, port 9750-9780)
tools/noticeboard-b4-alerts-fixes-selftest.php   (SELFTEST_DB_NAME=selftest_...)
Both belong in the workflow job that runs the other noticeboard self-tests (portal-selftests.yml).
