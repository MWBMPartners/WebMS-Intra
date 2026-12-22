# Notes from batch B1 (noticeboard: public surfaces, times, calendar, print, PDF)

## RELEASE-NOTES.md (under "## Unreleased")
- Notices now show times the way your organisation's time setting says (24-hour by default), on the noticeboard, public website and foyer screen.
- Public website and foyer screen list notices soonest date first (after deciding which are live).
- A notice can be added to a calendar (.ics) or downloaded as a one-page PDF, from its public page or, for members-only notices, from the members' noticeboard; notice pages print on one A4 page.
- Foyer screen: set seconds per slide (6-30), videos play to their end, optional corner QR code for notices already public, no fade for people who ask for less motion.
- A notice can carry a picture description (alt text) and a details paragraph; an http:// link is changed to https:// with a note.
- The website script accepts data-category to show one category.

## DEV_NOTES.md
- NoticeFiles is the ONE place a notice's .ics and PDF are made (members' routes noticeboard/ics and noticeboard/pdf; the door serves notice/{n}/calendar.ics and notice.pdf). Every failure is the identical 404. The door page has no script (CSP), so no Print button: browser Print uses the @media print rules in NOTICE_CSS; downloads open in a new tab (the page is sandboxed).
- NoticeboardSchedule::icsFor/sortByNext/useSiteTimeFormat/clockWords are the one rules for calendar entries, order and time style. "after N" repeats become UNTIL (skipped dates do not count toward N here).
- Pre-existing red check (not mine): tools/public-door-selftest.php N03 reads the old alert markup; commit 97e2acd changed it to the shared message box. Section V onwards needs PHP 8.4 (Dom\HTMLDocument).

## tools/run-all-selftests.sh and .github/workflows/portal-selftests.yml
- Add tools/noticeboard-ics-pdf-selftest.php (needs SELFTEST_DB_* and SELFTEST_DOMPDF_DIR from tools/download-dompdf.sh).

## Not done / left to B2, B3
- shape()/COLUMNS and save.php do not yet store/show altText, details or the judge's notes. Text-slide poster colour (item 6) is in the JS bundle. Foyer seconds/QR UI is only on the default board's link (other boards' links use 12 s, no QR). public-door-script-selftest.mjs not extended for data-category (cannot run here). PDF link is offered even where dompdf is missing (then 404). PDF omits non-JPEG/PNG pictures. Foyer QR-for-public-only is not driven by a test (no door switched on in that test copy).
