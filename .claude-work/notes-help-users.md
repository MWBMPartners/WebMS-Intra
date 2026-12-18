# Notes for the documentation sweep: everyday-user help (migration 430)

Add to CHANGELOG.md / FEATURES.md / DEV_NOTES.md / CLAUDE.md mirror, as the owner's pass sees fit.

- Ten new help pages under web/_apps/help/ (open routes, migration 430_help_user_guides.sql + full_schema.sql):
  signing-in, my-account, phone-and-offline, finding-things, news-and-updates, people-and-community,
  serving-and-planning, files-and-media, giving-and-pledges, children-visitors-and-care.
- Pages are GENERATED once from a Python script (not committed); the PHP is the source of truth now. Edit the PHP.
- Each section of a page is drawn only while its app is on: `$on = AppRegistry::isEnabled(slug)`; a `$show` array at
  the top of each page decides it. help/index.php now groups cards under headings and hides a card when none of
  its apps (`$helpGroups`, 6th element) is on. Empty list = always shown. The "Outside Calendars" title is kept
  because feed-admin-selftest W50 looks for it.
- Claims were read from the pages' code. Not verified by running: password reset link lifetime wording, push
  opt-in per device, whether praise reports are moderated (page says nothing about it), worship console access.
- Admin-only guides (admin, admin-first-steps, disaster-recovery, calendar-imports) are listed under
  "For administrators" on the index but are not hidden from members (as before).
- Pages are 150-335 lines of markup (generated boilerplate), above the 80-200 aim for my-account/serving-and-planning.
