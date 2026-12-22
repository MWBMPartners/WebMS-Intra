# Notes — batch 6, Admin lists (A12-A18)

**Workflow line for the commissioner** (`portal-selftests.yml`, DB job): `php tools/admin-lists-selftest.php` (needs a database named `selftest_*`, port via `SELFTEST_WEB_PORT`, default 9947; 47 checks incl. 5 plants).

**New file:** `web/_apps/admin/_list-rules.php` (`Portal\Admin\ListRules`) = the ONE place for: the History filter's WHERE (page, count and CSV export all ask `activityWhere()`), the error log's organisation rule (`errorOrgRule()`, used by list, count, single resolve, un-resolve, ticked batch via `setResolved()`), real-day/text/number reading (`word()`, `day()`, `number()`; non-strings = "nothing typed").

**BREAKS ANOTHER TEST (not mine to edit; other builder has it uncommitted):** `tools/public-door-selftest.php` scenario Q14 (`$export`, ~line 1700) fetches the export as `GET /admin/activity/export?csrf_token=…`, and plant PQ16 (~line 5561) needs the literal `WHERE (l.siteID = ? OR l.siteID IS NULL)` in `export.php`. Both are gone by design (A12: export is a POST form; clause now comes from `ListRules::activityWhere`). Update `$export` to POST the page's `data-activity-export` form fields (see `$exportFields` in admin-lists-selftest.php), and re-aim PQ16 at `_apps/admin/_list-rules.php` replacing `if ($isUmbrella === false) {\n            $conditions[] = 'a.siteID = ?';` with `if (false) {…`.

**Behaviour changes worth a release-note line:**
- History: filters by day range, words in the description, and person (picker = this organisation's members only); CSV export is a button (POST), carries the filters, holds at most 5,000 rows and says so inside the file when cut. An ordinary administrator's export no longer includes records that belong to no organisation (it used to, the page never showed them). Export no longer spends the form token (sign-out after export works).
- Error log: date range; "Mark ticked as resolved"; the single resolve/un-resolve/batch only touch the viewer's own organisation's errors (single resolve had no organisation test: fault). `resolvedAt` now written with `UTC_TIMESTAMP()` (was `NOW()`).
- Users: role and sign-in-method filters (has a password / no password / has a passkey / two-step on — the portal keeps no stored Microsoft/Google link to filter on), per-row Activity and Merge links (`?duplicate=`).
- Integrations hub lists the 11 pages that had no link. Admin index "Jump to" (`?find=`, plus nonce'd script). Roles: filter box + "Opens: …" per role (read only; the filter narrows the list, never the capability tick-boxes).
- Own flash printing removed from users, integrations, roles pages (shared box in header.php prints it). `?x[]=` no longer throws on users/audit/activity/errors.

**Not done / limits:** `_history-tabs.php` and `audit/index.php` got only the `is_string` fix (A14's filters are on the activity page; audit has none added). Date filters read days on the organisation's calendar via its zone. Dom\HTMLDocument sections not run (not used). Tests run on MariaDB with PHP 8.3.
