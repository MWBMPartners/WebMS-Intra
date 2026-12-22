# D-269 · Noticeboard notices get end times, repeats and multi-day runs

**Date:** 2026-12-21  
**Status:** in force

**Question:** a notice can only be a one-off date and start time or a weekly repeat, with no end time. How should it schedule (#1257)?

**Answer:** the owner chose, in answer to questions put to them:
- Notices can have an end time or be all day, repeat like the Events calendar and Outlook (daily, every few days, weekdays, weekly on chosen days, monthly by date or by "second Tuesday", yearly; ending never, on a date or after a number of times; with skipped dates), and run over consecutive days with a daily time window and days left out.
- Once a notice's last date has passed it drops off the board and the public website by itself, stays in the manage section as ended, and can be copied or re-dated. This changes today's behaviour, where a past one-off stays.
- The full schedule form is in the manage section; the board's own editor keeps its two simple choices and shows a plain-English summary with an "Edit schedule" link for anything richer.

**Rules out:** rebuilding the board's built-in editor; working out times with the server's own clock instead of the organisation's; ended notices staying on the public website.

**Where:** `.claude-work/design-noticeboards.md` section PS; issue #1257.
