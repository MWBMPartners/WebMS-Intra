# Fixes after the independent check of noticeboard batch B1 (#1257)

## RELEASE-NOTES.md (under "## Unreleased") -- needed or check_release_notes.py stays red
- A notice's calendar file now repeats on the right days (a fortnightly Saturday and Sunday notice no longer drifts) and ends on its real last date, however long it runs.
- Saving a notice can now keep its picture description and details, and tells you when a link was changed from http:// to https://; a very long link is judged after that change.
- The public notice page tells visitors how to print it, offers the PDF only where it can be made, and limits how many PDFs one visitor can ask for in ten minutes.

## DEV_NOTES.md
- Calendar-file repeat lines carry WKST=SU (the portal counts weeks from Sunday); the end of a repeat comes from NoticeboardSchedule::lastDayOf(), never from datesOf() (capped at 400). The test expands the file's rule independently (J22-J30).
- NoticeboardPosters::TEXT_COLUMNS (altText, details) are part of columnsFor(); shape() returns them when the row has them; api/save.php answers with `notes` (list of plain sentences).
- Pdf::isInstalled() is the quiet "is dompdf here" test, NoticeFiles::pdfAvailable() what pages ask. Door PDFs: 20 per visitor address per 10 minutes through RateLimiter (PublicDoor::PDF_LIMIT), 429 before the notice is looked up.
- PublicDoor::noticeAddressFor() is the one place that picks the public or name address for a notice (list.php, foyer.php, NoticeFiles::addressOf).

## Not done
- Foyer seconds/QR settings page still covers only the default board's link (foyer-setup.php reads tokenFor($siteId) once; per-board links need a board list on that page).
- The members' board's PDF link (in the B2 script) still needs to ask NoticeFiles::pdfAvailable(); members' /noticeboard/pdf answers 404 without dompdf.
- tools/public-door-selftest.php stops at its Dom sections on PHP 8.3 (Dom\HTMLDocument).
