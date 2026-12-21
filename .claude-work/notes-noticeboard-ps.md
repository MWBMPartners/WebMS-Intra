# Noticeboards #1257 — packages PS / PS-2 / PF (richer schedules, ended notices, fallback posters)

Not reviewed by Codex. Builder notes for the coordinator (do not paste prose over the shared documents without reading).

## What was built
- `web/_core/NoticeboardSchedule.php` — the ONE schedule class: `judge()` (validate a once / repeat / run-of-days form), `ruleFrom()`, `datesOf()`, `state()` (ended / next date), `whenLabel()`, and `liveRows()` — the ONE live/ended/fallback rule used by the board list, the foyer, the public door (feed, page, notice page) and the website page. Reuses `EventRecurrence::datesFor()` (weekly, fortnightly, monthly, yearly; daily is its own loop because datesFor has none), in UTC for dates only; every clock reading is handled with `I18n::wallClock*` (#777), never `strtotime()`/`date()`.
- Stored rule: `tblNoticeboardPosters.scheduleRule` (JSON, schema `web/_core/data/noticeboard-schedule.schema.json`), times in `eventTime` / `endTime` / `isAllDay`. `scheduleType` is `once` / `weekly` (old) or `rule` (repeat) / `range` (run of days). All columns already existed from migration 496.
- Migration **497** (`497_noticeboard_schedule_page.sql`, also in `full_schema.sql`): route `noticeboard/schedule` only.
- `web/_apps/noticeboard/schedule.php` — standalone full-schedule page `/noticeboard/schedule?notice=N` (preview + save, form token, row lock + revision check, editors only, 404 otherwise). The manage section (later package) links to it; the board editor already shows an "Edit schedule…" link (host function `scheduleUrl`).
- List API: reader view for readers, API keys and combined boards; managers also see drafts, out-of-window notices and fallbacks; `?ended=1` (managers) adds ended notices, marked `ended: true`. New response fields: `whenLabel`, `nextAt`, `ended`, `fallback`, `draft`, `endTime`, `allDay`, `pattern` (api-spec.json updated).
- Save API: a post carrying `schedule: 'rule'|'range'` keeps the stored schedule (the board posts the whole notice back); once/weekly clears the rich rule; a NEW notice cannot claim a rich schedule (422).
- Public door feed gets optional `whenLabel` (schema + `public-door.js` use it, text only); foyer and website page apply `liveRows`.
- PF: fallback notices show only while their board has no live ordinary notice; never "ended"; never offered to the combined board.

## Bundle hand-edits (for DEV_NOTES, after edit 21) — `web/public_html/assets/noticeboard/noticeboard.noeval.js`
- Edit 22: `scheduleMeta` uses the server's `whenLabel` and `nextAt` (label and sort) when sent.
- Edit 23: the notice form shows a `data-schedule-summary` box (instead of the simple date/time choices) for rule/range notices and a `data-schedule-link` "Edit schedule…" link for any saved notice when the host gives `scheduleUrl`. Line 1 of the file lists both; `check_noticeboard_bundle_hooks.py` extended (+6 plants, 19/19 behave).

## Decisions
- No schema change for the columns; fallback grouped by `boardID` in PHP.
- Org caps (lower than the hard ceilings) apply at SAVE time only; display uses hard ceilings so a running notice never looks ended. Unreadable rule / undated = never ended.
- Behaviour change for RELEASE-NOTES: "A one-off notice whose day has passed now drops off the board and the public website by itself; it stays in the manage list as ended." Also new: repeats, runs of days, end time, all-day.

## Tests (add to `tools/run-all-selftests.sh` and `portal-selftests.yml`)
- `tools/noticeboard-schedule-selftest.php` — pure, no database, 94 checks.
- `tools/noticeboard-schedule-pages-selftest.php` — real HTTP + MariaDB, 21 checks (list, save, schedule page incl. a plain-member 404, foyer). Run: `php tools/noticeboard-schedule-pages-selftest.php` with the usual SELFTEST_DB_* variables.
- Browser test section R added to `tools/noticeboard-board-browser-selftest.mjs`: NOT RUN (see below).
- Plants shown caught: ended filter dropped (A4), fallback rule dropped (A4, D1), keepSchedule dropped (B1), foyer live rule off (D1), schedule-page editor gate removed (C1c). Not plantable: revision check on the schedule page is doubled (lock compare + `WHERE revision = ?`), so removing one alone stays green by design.

## Could not run here
- `tools/noticeboard-board-browser-selftest.mjs` refuses on this machine even on the committed baseline (no network for the page's libraries: "no control reading + Add notice", A1/A3 red). Section R is therefore unrun. Bundle edits 22/23 were only syntax-checked (`new Function`) and covered by the bundle-hooks gate.
- Public-door sections needing `Dom\HTMLDocument` (PHP 8.4+) cannot run on this PHP 8.3.
