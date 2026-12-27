# Check of the public-holidays fixes, round 2 (f5ab7a0..93ef5e3)

22 December 2026. Fresh Opus checker, built none of it. Clean worktree at 93ef5e3, MariaDB 10.11, PHP 8.3.
Codex has not reviewed this. Not run: MySQL, PHP 8.4/8.5, the migration harness, feed-admin (stops on this MariaDB,
as in round 1), any real holiday service.
## Verdict: NOT READY. One small fix (R1), then only R1 needs re-checking

The F7 fix cured one day-off error and made the opposite one. R2 to R7 can be fixed alongside or become issues.
## Must fix

**R1 (HIGH for the "data service that I describe" source; the UK, general and .ics sources are not affected) A holiday
written as midnight with a zone is stored the day BEFORE.**
`web/_core/HolidaySources.php`, `dayOf()` (line 440), last line. Many services write a plain date as midnight with `Z` or an offset. The
new code treats that as an instant and moves it to the organisation's clock. Measured by calling the real `parseDescribed()`:

| Organisation's zone | The service sends | Stored |
|---|---|---|
| America/New_York | `2026-12-25T00:00:00Z` (and `.000Z`) | **2026-12-24** |
| America/Manaus | `2026-12-25T00:00:00-03:00` (Brasilia time) | **2026-12-24** |
| Australia/Perth | `2026-12-25T00:00:00+11:00` (Sydney time) | **2026-12-24** |
| Europe/London | `2026-12-25T00:00:00+01:00` | **2026-12-24** |

- Every holiday from such a service is a day early for any organisation west of the zone written: all of the Americas for `Z`.
  The code before the fix (first ten characters) stored all five correctly, so this is new. The entry is accepted
  silently; only an administrator who presses "Show me the dates" and reads them closely would notice.
- Fix: when the time written is exactly midnight (`00:00`, `00:00:00`, `.000`), keep the date as written, whatever zone
  follows. Convert only other times. `2026-12-24T23:00:00Z` still becomes 25 December in Paris (check A11).
- Tests to add: midnight `Z` in New York, and midnight at another offset in Manaus or Perth. A11 to A11f miss this:
  the only midnight-with-offset case uses the organisation's own offset.
## Should fix (issues, or alongside)

- **R2 (LOW) Taking the old calendar back does not work for the .ics source, and a test says it does.**
  `HolidayCalendar.php:493`, `lostHolidayFeed()`. Holidays from an .ics file keep the file's own identifiers, never `public-holiday:`. Driven
  through the real importer: switch on an .ics source, empty the holiday columns, switch on again, check. Result: two calendars and
  **two live "Christmas Day" events**. Check B9e4 is labelled as covering a lost calendar "with an address of its own", but
  it hand-writes a `public-holiday:` identifier, which an .ics calendar never holds. Also match the address being switched on,
  or say in the message to remove the old calendar.
- **R3 (LOW) Taking it back for a DIFFERENT place leaves the old place's future days.** The take-back sets
  `holidayImportedFor` to NULL, so the importer does not know the place changed. Driven: Scotland to 2028, columns lost,
  switched on again with another country's service that lists only this year. The Scottish days for 2027 and 2028 stayed
  live beside the new list. Store any non-empty marker that cannot match a real fingerprint instead of NULL.
- **R4 (LOW, test gap) The organisation rule in the take-back is pinned by nothing.** The code is right: driven, another
  organisation's lost calendar was not taken. With the organisation test removed from both statements,
  holiday-sources (161), public-holidays (114) and holiday-display (58) all stayed green. The harm if it were
  lost is one organisation taking another's calendar, so add that check.
- **R5 (LOW, test gap) The preview's zone is pinned by nothing.** With `preview()` passing no zone, the same three tests stayed green.
- **R6 (LOW) The message for a paused calendar is untrue.** Change the place while paused: "They are checked again the next time the
  scheduled check runs". A paused calendar is never checked until it is resumed. `HolidayCalendar.php:604`, `afterSaveWords()`, the `skipped` branch.
- **R7 (wording) Whole-years paragraph.** "A year the source does not list at all is left exactly as it is" is not true just
  after a change of place: this year onwards is then cleared of the old place's days (rightly). Add "unless you change the place".
- **Still open, declared by the fixer:** somebody must read the OpenHolidays terms before release (D-290).
## My planted faults (scratch copy, one at a time)

| Plant | Caught? |
|---|---|
| Importer passes no zone | Yes (B8g) |
| Preview passes no zone | **NO** (R5) |
| Cut-off .ics guard removed | Yes (A9, A9b, B8i, B8j) |
| Take-back ignores the organisation, both statements | **NO** (R4) |
| Take-back takes any ordinary calendar | Yes (B9e5) |
## What held

- **F1, .ics times:** a stated zone, `Z` and no zone at all come out as the ordinary calendar gives them, ahead of and behind UTC. Date-only
  entries stay on their day (New Zealand and Samoa included; the end date is not counted as an extra day). A midnight that
  the clock change skips (Chile, 6 September) moves to 01:00 the same day. An entry that starts before the first year kept
  is left out, so it cannot make an older year count as "held". An .ics that writes whole days as midnight `Z` still shows 24 December
  19:00 in New York: that is what the calendar standard says and what an ordinary calendar here does.
- **F3 and F5, removal safety:** cut-off, partial and over-limit answers write nothing and remove nothing. The limit is 2,000 dates by
  default over four years, counted only within the years kept, so a real national list cannot reach it. If an administrator has set
  the setting very low, the list is refused with a plain sentence; nothing is wiped.
- **F8, take-back:** the rows are looked up and changed by organisation, under the organisation's lock. An ordinary calendar with neither
  holiday events nor a built-in address is left alone. Hand-made events are in no calendar, so they cannot be reached.
- **Words:** F4's message now follows what the check really did (except R6); F2's four places say nothing uses the key yet; F9's page
  says the terms "have not been confirmed yet".
- **Claims:** I found nothing claiming the real services were called; the release notes and help say hand-made examples were used.
- **New write paths:** none beyond the holidays save page, which checks sign-in, administrator, form token and organisation, in that order,
  before anything else. The pages can only reach their own organisation's holiday calendar.
## Runs (each on its own new database)

holiday-sources 161/0, holiday-display 58/0, integrations-os-key 69/0, public-holidays 114/0, feed-importer 143/0 (1 skipped),
feed-resolver 221/0, event-visibility 208/0, ics-reader 396/0 (4 skipped); every `tools/audit-checks/check_*.py` passed.
