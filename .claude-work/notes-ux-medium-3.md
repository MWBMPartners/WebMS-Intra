# Notes — batch 3 (M19 rota calendar link + weeks picker, M21 printable data copy)

Builder: Sonnet. Not reviewed by Codex. Migration **494_rota_feed_token.sql** (taken at commit time; 495/496 are other builders').

## What landed
- **M19 weeks picker**: `rota/index.php` shows a "Show 1–12 weeks" select (GET, `is_string` first; `?weeks[]=1` no longer a type error).
- **M19 feed (D-272)**: `Portal\Core\RotaFeed` is the ONE place a link is made/replaced/stopped/resolved. Table `tblRotaFeedToken(siteID,userID,tokenHash,createdAtUtc)`, unique (siteID,userID) and (tokenHash). Only the SHA-256 is stored; the link is shown once, in the answer to the POST that makes it (`rota/feed-save`), never in session/log. `rota.ics?token=…` (`rota/feed.php`, sign-in not required) re-checks every fetch: account active, not erased (`GdprEraser::emptiedAccountSql`), not merged away (`AccountMerge::mergedAwaySql`), organisation active, still a member (`Site::isOwnOrganisation`); else the same "Invalid link." 403.
  Times are text readings with `DTSTART;TZID=<organisation zone>`; no time = all-day. Window: 30 days back to 365 ahead on the organisation's date.
- **Files outside the plan's list that had to change** (each one line): `AppRegistry::ROUTES_OUTSIDE_PREFIX` (`rota.ics` → `rota`, so the Rota switch also covers the feed), `tools/app-switch-selftest.php` (expected list + `EXPECTED_WITHOUT_DB` 86→88), `DataKinds` (phrase for the new table; section 28 of the coverage test fails otherwise), a new data-copy block `rotaCalendarLink` (id, organisation, `createdAtUtc`; never the fingerprint) so no "left out of the data copy" pin had to change, and a new address `rota/feed-save`.
- **Catalogue**: `tblRotaFeedToken` erase by `userID`. **AccountMerge**: `tblRotaFeedToken.userID` in `SIGN_IN_DROPPED` (deleted with the duplicate, never moved); its words now also say "private rota calendar link".
- **M21**: `account/data-export?format=print` builds the SAME `$payload` and renders `templates/data-copy-print.php` instead of JSON (branch only after the payload is built), `Cache-Control: no-store`, every value escaped, no `<table>`, print button is a nonce'd listener. Activity record "User opened a printable copy of their data". "Printable copy" link added on `account/my-data`. Headings are the kind keys set out as words (not table names).

## Tests (local PHP 8.3, MariaDB)
- New `tools/rota-feed-selftest.php` — 50 checks over real HTTP, 4 plants, each caught and reverted (skip membership re-check, keep old fingerprint on renewal, skip merged-away check, drop one kind from print copy). Run with `/tmp/webrun.sh selftest_x 9181 tools/rota-feed-selftest.php`. **Add to `portal-selftests.yml` / `tools/run-all-selftests.sh`** (I may not edit workflows).
- `gdpr-coverage-selftest` 118/0; `app-switch-selftest` 98/0; `data-copy-selftest` judges the new block on its marker row (75 blocks) — its overall FAIL is the same MariaDB JSON-constraint failure it has at HEAD (74 blocks there); `account-merge-selftest` same 3 failures as HEAD (D1, F5c, F5d). Its extra E8 failure on the shared working tree is from another builder's uncommitted files (not present with only my files on HEAD).
- All `tools/audit-checks/check_*.py` pass for my files; the four failures on the shared tree (account_merge_columns, backup_column_types, no_new_role_gates, personal_data_coverage, session_id_not_stored) are the noticeboards/header work of other builders.

## Could not run
- `Dom\HTMLDocument` sections (PHP 8.3); the migration end-to-end harness (e2e) not run — `494` is a plain CREATE TABLE IF NOT EXISTS plus route inserts, mirrored in `full_schema.sql`.
- The shared `full_schema.sql` was mid-edit by another builder (parse error at the noticeboard table) while I tested; I tested against HEAD's schema plus my block, and committed `full_schema.sql` as HEAD + my block only.

## Limits stated
- Nothing tests two people making a link at the same instant (one-statement replace is the cover). No real calendar program was driven.
- Suggested release note: "Duty Roster: choose how many weeks to show, and get your own duties in Google, Apple or Outlook Calendar through a private link you can replace or stop. 'My data' now has a printable copy."
