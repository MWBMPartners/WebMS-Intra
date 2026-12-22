# Public holidays P5 notes (22 December 2026)

- New: tools/public-holidays-selftest.php, tools/holiday-source-stub.php (plain http; SafeFetch ignores proxies, so the https stand-in cannot be used).
- Driven: pages over real HTTP, importer, job page, isolation, OS key box, words, planted faults (six).
- NOT driven: real GOV.UK / OpenHolidays answers, certificate check and https-only rule, 20-second slow answer, an Ordnance Survey look-up (none built), two administrators racing (holiday-sources-selftest B7).
- Harness: router includes prepend.php itself (php -S with a router ignores auto_prepend_file).
- outside-services-selftest: V06e fixed (page right, test sentence was old). T01-T12 fail on 94f8eeb too with an empty database password; pass with one.
- feed-admin-selftest: W50 passes; parts D28+ stop on this MariaDB (utf8mb4_0900_ai_ci unknown), a machine fault; part W needs a server holding no other database.
- check_event_visibility: one wording comment added at HolidayCalendar::lostHolidayFeed (count only).
- Found, not done: an ordinary calendar's address can change mid-download; the OS aid in the plan was not built.
