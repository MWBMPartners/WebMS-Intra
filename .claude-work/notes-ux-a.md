# UX batch A (admin pages), #1263 — notes for the release notes / changelog / dev notes

Done (A1-A8, A10, A21; A9 not built, see below):
- A1 Backup page: snapshot dates (list, download picker, Inspect) show on the organisation's clock ("2 Jul 2026, 00:00"), not as raw ISO text with an offset.
- A2 Aria: Settings delete/edit icons named/hidden from readers; Apps icons hidden. The History "Export CSV" button already has visible text, so nothing was needed.
- A3 Users list: Edit, Offboard, Activity, Merge buttons are named after the person. (There is no "Roles" button on that list.)
- A4 History (changes) and Error-log filter selects have hidden labels.
- A5 Destructive dialog added to 17 irreversible buttons (erasure run x2, empty a line, discard parked role key, delete channel/slot, delete pathway/step (already), delete department/group/role, delete report (already), delete calendar/rule (already), regenerate VAPID keys, delete recording, delete terminal (already), close stocktake (already), regenerate asset token (already)). Only the ones that were missing changed.
- A6 Migrations: a warning above the list and in both confirm texts: this page takes no backup first; link to Backups.
- A7 Apps: Open link where the app is on and the viewer may open it (AppRegistry::mayOpen); plain category names; "Change in Settings" instead of a raw path.
- A8 Sentence-case page titles and headings on about 40 admin pages; Erasure requests uses the eraser icon the menu uses. The top-bar menu label "User Management" lives in web/_lang/en.php (nav.user_management / admin.user_management_title), not changed here (another builder owns that file).
- A10 Integrations: a card that nobody has begun and the mail route is not using says a grey "Not set up"; a started or in-use card keeps the red "Incomplete". A fresh install names Microsoft 365 as its mail route, so the Microsoft Graph card is still red there (deliberate: that route really is in use and unfinished).
- A21 Organisations list: search (name, key, own address) and paging, shown only when there are more than 12 organisations.

Not built: A9. The header already draws "Help for this page" on admin pages from \Portal\Core\AdminHelp (committed), so a second link would have duplicated it. I built and then removed my own partial.

Tests: tools/admin-ux-a-selftest.php (33 checks, 5 plants). Updated pinned heading text in backup-page-selftest, upgrade-pages-selftest, db-strict-mode-selftest ("Backup management", "Admin dashboard").
Release-note line: "Admin pages: clearer headings and button names for screen readers, backup dates on your own clock, an Open link on the Apps page, search and pages on a long list of organisations, and a warning that the Migrations page takes no backup."
