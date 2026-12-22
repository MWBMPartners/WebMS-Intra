# Notes: UK government services, package U1 (the library and its words)

Built 22 December 2026 on `feat/settings-delegation`. Codex has not reviewed this. Plan: `plan-uk-gov-services.md`; D-290, D-291, D-292.

## What landed
- `web/_core/connections/` (namespace `MWBM\Connections`, the **generic fetching** the orgmast plan asked for, section 4 point 1): `Fetcher` (interface), `Answer`, `Outcome` (nine fixed words, no field that could hold an address), `Reading` (every failed fetch to one word; safe JSON and text reading; real-day test).
- `web/_core/ukgov/` (namespace `MWBM\UkServices`): `Catalogue` (17 services, 5 built), `BankHolidays`, `GovUkSearch`, `GovUkContent`, `OsNames`, `OsPlaces`, `Postcode`, `Nation`, `GovUkPath`, `OsKeyText`. Its loader also loads the connections classes from the neighbouring folder.
- Not done on purpose: OS Data Hub has no class of its own (plan 2a: it is the front door, the Ordnance Survey group explains it).
- `tools/stands-alone-reader.php`: the reading moved out of the mail library's check. The mail check (`tools/maillib/tests/stands-alone.php`) now holds only its own lists and calls it. **Proved no weaker:** old and new produce identical findings over all 44 planted files and the mail library (`diff` of both outputs, run before the old file was overwritten, from `git show HEAD:`), and mail's own `run.php --only=L18` passes.
- `tools/ukgov/tests/stands-alone.php` + 45 fixtures (copies of the mail ones with the namespace changed, plus a new `clean.php`), `check_ukgov_stands_alone.py`, `tools/ukgov/README.md`, `tools/ukgov/tests/run.php` (171 proofs + 27 planted faults, each caught by the proof meant to catch it; libraries hashed before/after, byte-identical).
- `tools/fixtures/ukgov/HANDMADE-*.json` + README: **every one hand-made. No real answer was saved: this box cannot reach www.gov.uk or api.os.uk.** Gate 0 is NOT done.
- `OutsideServices::USED_BY_ORGANISATION` gains `govUkInformation` (www.gov.uk) and `ordnanceSurvey` (api.os.uk); `check_outside_hosts_named.py` PER_FILE: www.gov.uk (+3 library files, OutsideServices 2), api.os.uk (3 lines). `tools/outside-services-selftest.php` pins the two entries by hand.
- Wiring: `pr-security.yml` step `ukgov_stands_alone` (+ summary line), `portal-selftests.yml` (php_only job, after the Markdown step), `tools/run-all-selftests.sh` row `ukgov-library`.

## Facts the library contains that nothing has seen (Gate 0)
OS Names field names (`GAZETTEER_ENTRY`, `NAME1`, `LOCAL_TYPE`, `COUNTRY`), OS Places (`DPA`, `COUNTRY_CODE` letters E W S N L M J; **J is a guess**), GOV.UK search (`results[].link`, `public_timestamp`), content (`base_path`, `schema_name`, `withdrawn_notice`, `public_updated_at`), the price (£0.0294) and the 600 a minute. An unknown letter or country is `not-understood`, never guessed.

## For U2
- The library takes the key as an argument; U2 passes `OsKey::keyFor()`. No second key store was made. `OsKeyText::check()` only checks the key's SHAPE.
- Fetcher: write one class wrapping `SafeFetch::get()` (https only; OS: 0 redirects, 8 s; GOV.UK: up to 2, 15 s; 1 MB). `SafeFetch::get()` cannot send a header, which is why the key is in the address.
- **The generic on/off rule and card (`ConnectionSwitch.php`, `connection-card.php`) are NOT built; left for U2** as the orgmast plan's request point 2 says. U2/U3 test names were not added to the runner: the files do not exist and the runner would fail on them.
- The page must show `Catalogue` words only. Catalogue's family for GOV.UK is written `GOV.UK website` because a bare `GOV.UK` string is read by `check_outside_hosts_named.py` as the host `gov.uk`.
- The Places daily limit (20) is U2's; the library only states it in words.

## Holidays coordination
`HolidaySources` (not touched) still has its own `UK_URL` and `parseUk()`. `BankHolidays::entriesFor($parsed, $region)` returns the same `date/title/notes` shape so it can call the library later. Differences to know: the library is STRICT (all three nations must be present with events; no `divisions` wrapper accepted, as the plan's correction 1 says; titles cut at 200 characters), where `parseUk` accepts the wrapper and one nation only. If the holidays package wants to move over, `HolidaySources` keeps `UK_URL` counted in `check_outside_hosts_named.py` until then (PER_FILE already holds it at 1).

## Found while building
- `$` in a PHP regex matches before a trailing newline: `Reading::isRealDay("2026-01-01\n")` was TRUE until the test caught it. The library uses `\z`. `HolidaySources::isRealDay()` and others still use `$` (not touched; worth a separate look).
- The shared reader's rule `name-in-a-string` reads `portal\'s` inside a single-quoted string as the text `Portal\`; words in the Catalogue avoid it.

## What was not run
- `tools/outside-services-selftest.php` on MariaDB here: 962 passed, 14 failed. All 14 are its section T (two saves racing), whose "premise" checks ask the database whether a tab is in a lock wait (the repository notes say MariaDB has no such instrument by default); I did not compare against a run at HEAD, so "unrelated to U1" is my reading, not a measurement. The V sections (privacy pages) were red for my two new entries until pinned, and pass now.
- Migration harness, MySQL, PHP 8.4/8.5: this box has PHP 8.3 only; no database change in U1.
- Nothing contacts a real service. No RELEASE-NOTES line: nothing a customer can switch on or see changes except two new entries on the privacy pages naming services that cannot be switched on until U2 (U4 writes the words).
