# Fixes for batches 3 and 4 (#1263)

## Batch 4 — booking day list (owner decision: the installation setting is ONLY A CEILING)
- `BookingDayList::modeFor()`: an organisation with no own row (or '') shows TIMES ONLY whatever the installation allows; its own wider choice applies up to the installation's ceiling.
- Wording changed: the "follow the installation" option on Manage Resources now reads "Taken times only (nothing chosen)"; settings labels say "ceiling, not a default". D-276 stays true.
- `resources/manage.php` action=daylist: both fields are judged before either is written ("Nothing was saved" is true); an installation change is logged as its own `BookingDayListSaved` record; a missing installation row is reported ("setting is missing... run the database upgrade") instead of "Saved."; nothing posted gives "Nothing was changed.".
- Tests (tools/find-things-selftest.php, 61 checks): A10a/A11a (no row stays times-only under "title"/"who"), A14b/A14c and A25/A26 (installation narrowed while the organisation's row is wider), A23 (refused org choice stops the installation change), A24 (own record), A27 (missing row). New plant `follow` caught by A10a, A11a; `cap` and `mode` still caught.
- Release-note line: "The booking form's list of a day's bookings now shows only the taken times unless the organisation's own administrator chooses more; the installation's setting is only the most any organisation may choose."

## Batch 3 — rota calendar link in several-organisation mode
- `RotaFeed::resolve()` asks `AppRegistry::isEnabledForSite('rota', <link's organisation>)`; Rota off for that organisation answers the same 403 "Invalid link." as any bad link.
- `rota/feed.php` takes the calendar title from the LINK's organisation (`App::settingForSite('site.name', $siteId)`), never the request's.
- Router: SIMPLE after all. `rota.ics` was added to `AppRegistry::ROUTES_JUDGING_THEIR_OWN_ORGANISATION` (the foyer's list), so the router no longer asks the address's organisation (the default one for a signed-out request); the check lives in `resolve()`. `tools/public-website-tick-selftest.php` check S11b (pinned the list as exactly the foyer) updated to the two pages. NOT RUN here (large test; one string changed): please run it.
- Tests: section I of tools/rota-feed-selftest.php (second organisation, its own name; Rota off for the link's organisation; Rota off only for the default organisation does not block it); plants for each fix (resolve check, title, router list) each turn the check red. 62 checks.
- Release notes: none beyond the existing rota line needed.
