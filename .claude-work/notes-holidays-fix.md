# Public holidays: fixes after the check (22 December 2026)

All of F1 to F10 from `.claude-work/check-holidays.md` are fixed, each with a check that fails on the old code.

## Still open (release-blocking)

- **The OpenHolidays terms of use have not been read** (D-290; no network on the machine that did the work). The page says only that
  the terms are "not confirmed yet". Someone must read them before release and confirm: the licence and any credit; that asking for
  three calendar years in one request is within their limit; the real number of countries. Then reword the sentence in
  `web/_apps/admin/calendar/holidays.php` (G10 of `tools/holiday-display-selftest.php` pins today's wording and must be updated with it).

## Not run here

MySQL (every run was on MariaDB 10.11), PHP 8.4 and 8.5, the migration harness, a browser, and any real holiday service.
