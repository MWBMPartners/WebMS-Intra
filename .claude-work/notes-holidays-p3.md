# Notes: public holidays packages P3 (Ordnance Survey key) and P4 (calendar display)

Built on feat/settings-delegation, 22 December 2026. Codex has not reviewed this.

## What landed
- `web/_core/OsKey.php`: the ONE place the key is judged, sealed, stored, removed and read (setting `ukgov.os.apiKey`,
  one row per level: an organisation's own `siteID`, or the installation's with none). `status()` says which key is in
  force; an own key that cannot be opened is `own-unreadable` and is never replaced by the installation's.
- Geocoding page (`admin/integrations/geocoding/index.php`, `save.php`): a card with the own-key form (organisation
  administrator) and the installation-key form (global administrator only). No box is ever filled in; a blank box keeps
  the stored key; Remove deletes the row. Refusals: over 100 characters, any space or hidden character, anything other
  than letters, digits and `_ - .`. Log lines carry words and numbers only. No "Check" button exists on purpose.
- Integrations index card (`admin/integrations/index.php`): one badge from the same helper.
- `web/_core/HolidayEventFacts.php`: asks whether an event's calendar has `tblExternalFeeds.holidaySource`; looks for
  the column once per request and answers "not a holiday" without it.
- `calendar/event.php`: badge, note (source words only when full details are allowed), no RSVP box, no registration.
  `calendar/rsvp.php`: refuses every response for a holiday AFTER the visibility lookup. `calendar/rsvp-by-link.php`:
  a holiday invitation shows a plain page (200) and a post is 409, recorded nowhere.
- Tests: `tools/holiday-harness.php` (shared), `tools/holiday-display-selftest.php` (see the test; 5 plants),
  `tools/integrations-os-key-selftest.php` (58 checks, 7 plants). Wired in `tools/run-all-selftests.sh`,
  `calendar-selftests.yml` (display) and `portal-selftests.yml` (key); both add a database name to the long list line.

## Decisions to be aware of
- Plan conflict: `.claude-work/plan-uk-gov-services.md` section 4 says "P3 is dropped" and names the setting
  `ukgov.os.apiKey`; the task asked for P3, so P3 is built and uses THAT name so the later UK services page can read the
  same key. `geo.osPlaces.apiKey` (the holidays plan's first name) is not used. If the UK services plan goes ahead, its
  page should call `OsKey` and not make a second store.
- Per D-290 the key is per organisation with an installation fallback (the holidays plan section 2.5 said installation only).
- P1 had already added `holidaySource` (values include `data-service`), so the display words handle that value too.
- Nothing seeds `ukgov.os.apiKey`: rows are created on first save. If P1/U2 seed an empty installation row, `OsKey`
  treats empty as "not set" and its upsert overwrites it.
- Not done: the general Settings editor is not told to lock `ukgov.os.apiKey`; settings-schema files belong to P1.
  Unless it is locked there, an administrator could in principle add the row on the general page; `save.php` there
  already refuses an organisation row for a key the installation holds. Check when P1 lands.

## Not run
No workflow has run on GitHub (#754). Not run on MySQL: only MariaDB 10.11 here, PHP 8.3.
