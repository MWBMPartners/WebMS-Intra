# Suggest my nation (owner's decision 22 December 2026) and GOV.UK check limit

Built by a Sonnet builder, not yet independently checked. Codex has not reviewed this.

## Package 1: the button
- Design chosen: a plain form post, no new route or JSON endpoint. The button is a second submit button (`action=suggest-nation`,
  `formnovalidate`) inside the existing Public holidays form, so what the administrator already typed is posted with it and put
  back on the page. Fewest new surfaces: no new address, no `api.*` switch, no migration (nothing is stored), same form-token and
  administrator gates as the other buttons on that page, redirect-and-flash like "Show me the dates".
- One place: `UkGovServices::nationSuggestion()` (words) over `nationForPostcode()` (switches, key, limit) and
  `nationSuggestionRefusal()` (why it is unavailable, no outside request). No new caller of `OsKey::keyFor()` (check A08 stays true).
- Shown only while the UK list is the chosen source or none is chosen yet; the handler refuses a post for any other kind of source.
- The postcode is read in the handler, handed over and dropped: never in the session (only the nation word or one of our fixed
  sentences), never in the activity record (`NationSuggestionAsked`: "A nation suggestion was asked for"), never echoed.
- Nothing is chosen or saved: no setting, calendar, event, selected box. The confirm tick is never restored.
- Test: `tools/nation-button-selftest.php` (stand-in only; nine planted faults). Wired into run-all-selftests.sh and portal-selftests.yml.
- `public-holidays-selftest.php` J01 used to pin "the page never names Ordnance Survey"; that was true only because the button did not
  exist. It now allows the name inside the control (J01b).
- Words made true: help page `uk-services`, the two Ordnance Survey cards (`Catalogue`), RELEASE-NOTES, a sentence under the form.
  The price is written only as "a small charge from Ordnance Survey" on the page (the card still carries the figure it already had).

## Not run
Real Ordnance Survey (never called), MySQL 8.x, PHP 8.4/8.5, the migration harness, two presses at the same moment.

## Package 2: GOV.UK "Check for changes" limit
- `UkGovServices::takeGovUkRecheck()` (public), `GOVUK_RECHECKS_PER_DAY = 200`, bucket `ukgov:govukrecheck:<siteId>` in
  `tblApiRateLimits` (no new table); the Places count-and-record was lifted into one private `takeDailyLook()` used by both.
  Called by `GovUkDocuments::recheck()` after the on/off rule and just before asking GOV.UK; a failed ask still uses one.
- Old rows are not cleared by this code (at most 200 small rows a day for each organisation), the same as the Places count.
