# D-278 · An event can be sent to a noticeboard

**Date:** 2026-12-21  
**Status:** in force

**Question:** can a calendar event be put on a noticeboard, with a generated card when it has no poster or video (#1257)?

**Answer:** yes, as "Send to noticeboard" on an event. The owner chose, in answer to questions put to them:
- Who may press it is configurable between three rules (an event manager who also manages the board; anyone who can edit the event; administrators only). The default is the first. An installation administrator may limit which rules an organisation may choose.
- The plain generated card (name, date, time, venue) is a setting, not fixed.
- The notice follows the event automatically: changed details update it, a cancelled event shows "Cancelled", and it ends when the event ends.
- A board may also be set to include events automatically, chosen by category. Administrators of the installation and of each organisation can limit what may be configured.

**Rules out:** a one-off copy that drifts from the event; sending events nobody chose, unless a board is deliberately set to.

**Where:** `.claude-work/design-noticeboards.md` section PE; issue #1257.
