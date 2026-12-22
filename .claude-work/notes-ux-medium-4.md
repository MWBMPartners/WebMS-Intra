# Notes: UX medium batch 4 "Find things" (M16, M17, M18) — #1263

## What landed (uncommitted until commit step; files listed in the commit)
- **M16** `resources/book.php`: `?date=` (shape + `checkdate`, text only) lists that day's approved and waiting
  bookings of THAT resource, `[day 00:00, next day 00:00)` compared as text against the wall-clock `startAt/endAt`,
  shown with `I18n::formatClockDateTime()`; a "Show this day" GET form works with no script. Never `strtotime()`/`NOW()`.
  New `Portal\Core\BookingDayList` = the ONE place for the mode in force, the window, and the read. D-276: default
  `times`; `title` adds the booking's purpose; `who` adds the booker's `fullName`. Only the columns the mode allows are
  read by the query at all. Notes are never shown. Settings: `resources.dayList.mode` (installation = the widest any
  organisation may choose, default `times`) and `resources.dayList.orgMode` (an organisation's own choice, same or
  narrower, '' follows). Same shape as `fileLinks.mode/orgMode` (D-266). The organisation's row is read by
  `ownChoice()` from `tblSettings` directly, never from merged `$SETTINGS`; the installation's from
  `InstallationSettings::value()`. Card on `resources/manage` (POST `action=daylist`, no new address): a global
  administrator also sees the installation box; a refused wider choice is recorded (`BookingDayListRefused`).
  Migration **495** (re-check the free number at commit) + `full_schema.sql` seeds + settings schema/labels entries.
  The setting is NOT on the delegable list (it can show who booked).
- **M17** new `Portal\Core\ListSearch` (term from request, LIKE escaping, literal contains). Documents: `?q=` ANDed
  onto the existing published-and-not-deleted WHERE with `ESCAPE`; groups: narrows the list `SmallGroups::listGroups()`
  already returns for this viewer (so a hidden group can never be found), literal match. `?q[]`/`?cat[]` do not fail.
- **M18** `Photos::neighbours()` (+ `Photos::MAX_PER_POST = 20`): previous/next in the album in the album page's order,
  approved only, each passed through `canView()`; `photos/view.php` shows the buttons. `photos/upload.php` takes
  `photo[]` (old single `photo` still works), at most 20 per post (more = nothing stored), each file through the SAME
  checks (size, finfo sniff, allowlist); one result line per file shown after the redirect; a row that cannot be written
  removes its file (it used to leave it); album must be this organisation's; `is_string()` guards on caption and
  visibility. `photos/index.php`: "My photos waiting for approval" (own, this organisation, `pending_approval`).

## Test and plants
`tools/find-things-selftest.php` (52 checks, real HTTP, MariaDB 10.11, PHP 8.3). Run alone:
`/tmp/webrun.sh selftest_ft 9667 tools/find-things-selftest.php`. Plants (`FIND_THINGS_PLANT=`, scratch copy only), each
caught: `percent` (B02,B04), `neighbour` (C01,C02), `strtotime` (A07), `mode` (A03,A11,A14), `cap` (A14), `keep`
(11 checks). Also green: `clock-change-selftest.php` (214), `settings-schema-selftest.php` (65).
Workflow line wanted: add `find-things-selftest.php` to `portal-selftests.yml` (needs only MySQL + curl + proc_open;
runs alone on its port 9667).

## Could not run / not done
- `settings-delegation-selftest.php`: needs `Dom\HTMLDocument` (PHP 8.4+), local PHP is 8.3.
- Photos keep EXIF location (planning note says raise an issue; not mine to raise here).
- PHP drops files past `max_file_uploads` (default 20) before the page sees them, so on a stock server 20 is the real
  ceiling and the page's own 20-file refusal only matters where that setting is higher; test sets it to 100.
- Document search covers title and description only (not file names).
