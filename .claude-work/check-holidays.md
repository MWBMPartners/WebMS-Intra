# Check of public holidays P1 to P4 (a2a6c3b, f5ab7a0), read at e62e9ea

22 December 2026. Fresh Opus checker, built none of it. Clean worktree, MariaDB 10.11, PHP 8.3.
Not run: MySQL, PHP 8.4/8.5, the migration harness, a real browser. No real holiday service was contacted.

## Verdict: NOT READY

One real fault stores holidays on the wrong day (F1, a small fix). One page describes a feature that does not
exist (F2). The rule most worth guarding is guarded by no test (F3). Fix these three, then a short re-check of
only those changes. Everything else I attacked held.

## Must fix

**F1 (HIGH) An official .ics whose holidays carry times is stored on the wrong day.**
`web/_core/HolidayCalendar.php:285`: `read()` expands the file in UTC, then `FeedImporter::writeOccurrences()`
stores those readings labelled with the ORGANISATION's zone. The ordinary importer passes the organisation's zone.
Measured with one file through both paths:

| Organisation | In the file | Holiday path stored | Ordinary path stored |
|---|---|---|---|
| Pacific/Auckland | 25 Dec 00:00 local | **24 Dec 11:00** to 25 Dec 11:00 | 25 Dec 00:00 |
| Pacific/Auckland | 4 Jul 09:00 to 17:00 | **3 Jul 21:00** to 4 Jul 05:00 | (outside its window) |
| America/New_York | 25 Dec 00:00 local | **25 Dec 05:00** to 26 Dec 05:00 | 25 Dec 00:00 |
- Date-only entries (`VALUE=DATE`, the usual form for holidays) are right, and so are the UK, general and described
  lists: they are stored as text, so clock changes cannot move them.
- By reading, not run: 1 January moved to 31 December also makes last year count as "held by the answer", so last
  year's stored holidays could then be removed.
- Fix: give `read()` the organisation's zone, from both the importer (line 756) and `preview()`. Add a test with a
  timed .ics in a zone ahead of UTC and one behind.

**F2 (MEDIUM) The Ordnance Survey key is used by nothing, and the page says it is.**
`OsKey::keyFor()` (`web/_core/OsKey.php:146`) has no caller: `grep -rn "OsKey::keyFor" web`. There is no button
that asks Ordnance Survey, on the holidays page or anywhere. Yet `admin/integrations/geocoding/index.php` says
"This organisation's own key is stored **and is the one used**" (line 180) and that the postcode is sent "only when
an administrator presses a button for it" (line 174). `RELEASE-NOTES.md` line 60 also offers the key. A customer
could pay for a key that does nothing (the #671 shape). Either build the button (D-288 asked for that aid) and name
the host in `OutsideServices`, or say plainly "not used yet", or hide the card for 1.6.0.

**F3 (MEDIUM, test gap) The "a cut-off .ics removes nothing" guard is pinned by nothing.**
The code is right (`HolidayCalendar.php:289`). With the guard switched off, `holiday-sources-selftest.php` still
gave **127 passed, 0 failed**: its cut-off case is JSON only. This is the #645 rule. Add an .ics cut inside an event.

## Should fix (issues, or alongside)

- **F4 (LOW) Untrue message when a wrong nation is corrected at once.** Switch on Scotland, then change to England
  and Wales within a minute: "Saved. **The dates are checked again now.** This calendar was refreshed a moment ago.
  Please wait a minute". The dates are not checked; Scotland's stay until the scheduled job runs (it is left due).
  `HolidayCalendar.php:512`, shown green by `holidays-save.php`. Driven over HTTP.
- **F5 (LOW) The per-calendar event limit is skipped.** `HolidayCalendar.php:295` passes no limit, so
  `feeds.maxEventsPerFeed` is ignored, and the described service has none: 15,000 entries on one day made 15,000
  events (4.6 s). An organisation's administrator can pass the installation's limit (#668). Refuse past the limit.
- **F6 (LOW) A list that holds only what is still to come removes this year's past holidays.** An answer with only
  26 December removed everything else this year. This is the planned rule ("a year with one entry is held"), but the
  page never warns that a source must list whole years. Say so, or never remove a date already past unless the place
  changed.
- **F7 (LOW) A described service giving moments, not dates, is a day out.** `2026-12-24T23:00:00Z` (25 December in
  Paris) is stored as 24 December, and `2026-12-25Tgarbage` is accepted (`HolidaySources::parseDescribed()`). The
  preview shows the dates and the page asks for plain dates. Refuse anything after the date except a zero time.
- **F8 (LOW) Duplicates after the recovery the portal itself advises.** When a restore loses the holiday columns, the
  message says to switch on again (`FeedImporter.php:420`). Doing so left two "Christmas Day" events: the old
  calendar keeps its own. The message should also say to remove the old calendar.
- **F9 (process) The OpenHolidays terms.** D-290 says they must be read before building. Nothing here records that
  they were (no network), yet the page states the licence as fact (`holidays.php:287`), and "about 36 countries" is
  second-hand too. Someone must read them before release. Not checkable here: whether three calendar years
  including a leap year fits their limit per request. If not, the general list fails safely and brings nothing.
- **F10 (test gap, expected in P5) No test drives the holidays page or its save handler.** With the save page's
  administrator check removed, or `FeedAdmin`'s refusal to edit a holiday row removed, the holiday tests stayed
  green. A changed address during a download (part of the race check) is also unpinned. The code is right in all
  three; I drove the first by hand (below).

## My planted faults (scratch copy, one at a time)

| Plant | Caught? |
|---|---|
| 1a. A cut-off .ics is accepted | **NO** (127 of 127) |
| 1b. A bad UK entry is skipped instead of refusing the list | Yes (A2, A2b, B5c) |
| 2a. The general list is allowed for GB on the form | Yes (A6e, A7g) |
| 2b. The importer asks the general list for GB | Yes (B8e) |
| 3. The key is printed in the page | Yes (B04, D03) |
| 4. RSVP to a holiday is allowed in the handler | Yes (B01, B03) |
| 5. The race check ignores a changed address | **NO** |
| 6. The ordinary form may edit a holiday row | **NO** (holiday tests; the feed-admin test never mentions it) |
| 7. The save page's administrator check is removed | **NO** (sources and display tests) |

## What held

- **Removal:** empty, HTML, cut-off JSON, one bad date and a 500 all removed nothing. Years the source does not hold
  stay. Hand-made and ordinary calendars' events are untouched. A renamed holiday keeps its event number. The choice
  is read again under the row lock.
- **Access, over HTTP:** a member gets 403, a visitor is sent to sign in, a bad form token changes nothing, and
  another organisation's administrator could not check, change, pause or remove organisation 1's holidays. Opening
  the page contacted nobody and chose no country.
- **Addresses:** every fetch goes through `SafeFetch`, https only. `127.0.0.1` and `169.254.169.254` were refused
  with a plain message. A built-in source never fetches the row's own address.
- **HTML in a holiday's name** is shown as text in the preview, on the event page and in all five calendar views.
- **RSVP and registration:** refused by form and by invitation link. A copied event is stored with registration off;
  the registration, attendance and invitation pages answered 404. I found no other writer of RSVPs.
- **The key:** sealed through `SecretSettings`; not in the page, messages or activity log; format refused properly;
  an unreadable own key is never replaced by the installation's; only a global administrator changes that one.
- **Postcode:** border areas TD, DG, CA and NE give no suggestion; only the organisation's own rows are read.
- **Migration 513:** upgraded from before it (run twice) and fresh install: `tblExternalFeeds` identical.
- **Personal data:** no new column holds a person; `createdByID` / `updatedByID` are already covered. No text claims the real services were tested.

## Runs

holiday-sources 127/0, holiday-display 35/0, integrations-os-key 58/0, feed-importer 143/0 (1 skipped),
feed-resolver 221/0, event-visibility 208/0, ics-reader 396/0 (4 skipped), every `tools/audit-checks/check_*.py`
passed. **feed-admin did not complete:** its part D stopped after D27 on a MySQL-only collation MariaDB lacks
(`utf8mb4_0900_ai_ci`), so D28 to D39 never ran; everything it ran before that and all 315 of part W passed. Run it on MySQL.
