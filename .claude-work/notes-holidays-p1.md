# Public holidays P1+P2 — notes for P5 (document lines)

Built: migration 513 (+ full_schema), HolidaySources / HolidayPlace / HolidayCalendar, FeedImporter holiday path
(separate method; ordinary calendars unchanged), FeedAdmin refuses editing a holiday source,
admin/calendar/holidays + holidays-save, "Public holidays" card on feeds pages, OutsideServices `publicHolidays`
(hosts www.gov.uk, openholidaysapi.org; from server; set up by organisation), tools/holiday-sources-selftest.php
(127 checks; part B needs SELFTEST_DB_NAME), wired into run-all-selftests.sh and calendar-selftests.yml.

NOT TESTED: the real GOV.UK and OpenHolidays answers (no network). All fixtures in tools/fixtures/holidays are hand-made.
Help/privacy/pages must NOT claim they were tested against the real services.

For P5 documents:
- Privacy/help: the two hosts are server-contacted, nothing about a person is sent; general list request carries country + years.
- docs/INSTALL.md: outbound hosts www.gov.uk and openholidaysapi.org (only if public holidays switched on).
- Wording rules: never "worldwide", never a country count, GOV.UK says "UK government bank holidays"; OpenHolidays is a fall-back only
  where no official source is built in AND the administrator ticks "no official source". Source reach: UK list about 2021-2029, so
  "top-up" re-fetches; the page prints how far the list reaches.
- CLAUDE.md + .OpenAI/CONTEXT.md mirror: one bullet — HolidayCalendar::switchOn/change are the ONE writers of the choice;
  FeedImporter stays the ONE writer of imported events; holiday uid is `public-holiday:<date>:<n>` with no source in it;
  `holidaySlot` unique key = one source per organisation; removal only inside years the complete answer held.
- CHANGELOG / FEATURES / DEV_NOTES entries; RELEASE-NOTES line already added.
- Known test limits: the 20-second slow-answer path is not exercised; B7 race uses a real second PHP process.
- Found, not done: the ordinary calendar's address can be changed mid-refresh (same race the holiday path closes) — raise an issue.
- P3 leftovers: no OS key / osPlaces OutsideServices entry made here.
- outside-services-selftest.php: V06e (privacy page cookies sentence) and T01-T12 (lock-wait timing on MariaDB) were red in my run; I did
  not touch those pages; baseline on HEAD not measured.
