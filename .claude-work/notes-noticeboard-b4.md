# Batch B4 notes (members suggest notices; opt-in alerts) — lines for files I was told not to edit

## RELEASE-NOTES.md, under "## Unreleased"
- Noticeboard: members can suggest a notice (if the organisation allows it); managers of that board approve it or send it back with a note. A picture sent with a suggestion stays private until approved.
- Noticeboard: members can opt in to a pop-up message for each new notice and a weekly e-mail round-up, per board. Administrators choose the timing (three options) under Manage, Suggestions and alerts.

## DEV_NOTES.md (new section "Members suggest notices; opt-in alerts (#1257, B4)")
- `NoticeboardSuggestions` is the ONE place that decides who may suggest (`whyNotPropose`), saves, approves, sends back, withdraws and erases a suggestion. A suggestion is a poster row with isDraft=1 and suggestState waiting/returned; `approve()` is the only way it becomes live, and `NoticeboardManage::saveNotice` / `setFlag('draft')` refuse it.
- Rule setting `noticeboard.suggestRule` (members / permission / nobody; default nobody) is capped by `noticeboard.suggestRuleLimit` (stricter wins). Capability `noticeboard.suggest` ships with NO role.
- Pending files: `tblNoticeboardUploads.isPending`. `media.php` serves a pending file only to the sender and the board's managers; `PublicDoor::media()` and the poster-media lookup add `isPending = 0`.
- `NoticeboardAlerts` owns `tblNoticeboardAlerts` (a row = an opt-in) and `sweep()`, run as a step of `cron/mail-queue`. `alertedAt` = first seen live (marked for every notice), `pushedAt` = push claimed. Quiet hours 21:00-08:00 on the organisation's clock in modes A and C; round-up moments A Monday 07:00, B Friday 15:00, C the member's day at 07:00. A round-up slot is claimed first with a null-safe conditional UPDATE, so it goes once.
- Erasure: `GdprEraser::eraseNoticeboardSuggestions` (before the walk) deletes unfinished suggestions and their files; approved notices only lose `suggestedByID`. `tblNoticeboardPosters.suggestedByID` moves on a merge (ownership group, D-201); `tblNoticeboardAlerts.userID` is KEEP_KEPT_ON_CLASH.
- Not covered by any test: the HTTP pages, the manager e-mail, real push/e-mail delivery. A redundant `isDraft = 0` in the alerts query is also enforced by `NoticeboardSchedule::liveRows()`, so removing only the SQL one changes nothing.

## tools/run-all-selftests.sh — add
tools/noticeboard-suggest-selftest.php
tools/noticeboard-alerts-selftest.php
(both need SELFTEST_DB_NAME=selftest_..., gd for the first)

## Workflow wiring — add both tests to the job that runs the other noticeboard self-tests (portal-selftests.yml); gd must be in the job's extensions.
