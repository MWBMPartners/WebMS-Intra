# Notes: settings pickers and Advanced tabs (for the parent session to merge)

## What was built
- `Portal\Core\SettingPickers` (web/_core/SettingPickers.php): the ONE place that knows which settings point at records
  (`KEYS`), looks suggestions up (`suggest()`), shows stored values by name (`describe()`), refuses a value that points
  at nothing (`whyRefused()`), and groups Advanced groups into tabs (`advancedTabs()`).
- Endpoint `GET /api/users/suggest?kind=role|person|venue&q=` (`_apps/users/api/suggest.php`). In the `users` folder
  on purpose: a new `settings` folder would be a fourth `null` entry and `app-switch-selftest.php` pins exactly three
  (push, tours, users). Admin session only; API keys refused; one organisation; max 10; a person comes back as number +
  full name only and needs 2 typed letters. Switch `api.users.suggest.enabled` seeded 'true' (full_schema.sql + migration
  370). Documented in api-spec.json.
- Control: `web/_core/templates/suggest-control.php` + `assets/js/portal-suggest.js` (ARIA combobox, chips for lists,
  nonce style, no inline handlers, plain text box without JS).
- Tabs: `assets/js/portal-settings-tabs.js` + small edits in `settings/index.php` (every group still written, tab row
  `hidden` until JS runs, `?tab=`, search shows all tabs).
- Server checks: `SettingPickers::whyRefused()` is asked by `settings/topic-save.php`, `SettingSchema::refusalForRow()`
  (general editor edit) and `settings/save.php` (add). An unchanged value is never re-judged (topic-save skips unchanged;
  refusalForRow returns early for an identical value).
- Test: `tools/settings-pickers-selftest.php`; wired into portal-selftests.yml and run-all-selftests.sh.

## Settings that point at records (found)
- Roles: `milestones.digest_recipients` (list, on a topic page), `venues.reminder_roles` (list, Advanced only),
  `invites.default_role` (one, Advanced only). Venue: `venues.calendar_default_venue` (id; 0 = none; Advanced only).
- Not pickers on purpose: `portal.alphaAccessRoles/betaAccessRoles/devAccessRoles` (portal-wide rows read per channel, no
  single organisation's roles apply). No setting stores a person's number today; the `person` kind is built and tested
  but used by no setting yet.
- Only `milestones.digest_recipients` is drawn by the topic page, so only it shows the box today; the others get the
  server-side refusal in the Advanced editor (its edit box stays plain text).

## Addresses: NOT built (needs an owner decision)
`Geocoder` only turns an address into a position and deliberately keeps none of the provider's wording (#1037), and no
provider setting supports a places/autocomplete search. Suggesting addresses as you type would be a new outside service
(sends half-typed addresses to a third party), so it needs OutsideServices naming + a switch. Address and venue-address
boxes stay plain text. Reusing the existing Google/Nominatim geocoder does not give suggestions.

## Could not run here
No MySQL and PHP 8.3 on this machine. Part A of the self-test (64 checks) passes; part B (database lookups and
validation) was written but NOT run (exits 2 until a database is given). Nothing was driven in a browser or over HTTP.
