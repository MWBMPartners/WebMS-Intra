# Independent check, round 1: UK government services U1 (74625c8, a38c728) and U2 (241c392)

Fresh Opus checker, built none of it. 22 December 2026. PHP 8.3.6, MariaDB 10.11.14. Codex has not reviewed this.
## Verdict: READY
No data loss, key leak, wrong charge or wrongful access found. One MEDIUM item must be fixed before 1.6.0 is released (F1); it does not block the next package.
## Findings
- **F1, MEDIUM, fix before release. Switching off or withholding "Bank Holidays" does not stop the portal asking GOV.UK.**
`web/_core/HolidaySources.php:236` fetches `www.gov.uk/bank-holidays.json` itself and never asks `UkGovServices`. Driven: with
`ukgov.bankHolidays.withheld = 1`, `UkGovServices::bankHolidays()` answered null and sent nothing, but `HolidaySources::fetchFor()`
fetched the list (ok, 200, one request). So these are untrue: "The service is withheld: no organisation here can use it"
(`uk-services/save.php:95`), the card's "What it does here: The UK public holidays feature" beside "Off" (`Catalogue.php`), and
"can withhold any of them" in `RELEASE-NOTES.md`. No member's details are sent, which is why it does not block.
Fix: make the holidays feature ask `UkGovServices` (plan 3.4 and 4), or say plainly that this switch does not govern that feature.
- **F2, LOW, not blocking now; REQUIRED when a page first calls it.** `UkGovServices::nationForPostcode()` (postcode and paid look-up) has no
caller and no test. Two of my faults there passed 88 of 88: daily limit removed, and off/withheld ignored for OS Places. I drove the
real method by hand and it was right in all nine states (all off, no key, installation key, unshared, shared, own key, each withheld, 20 used).
- **F3, LOW, not blocking. The Geocoding page says "Nothing is sent to Ordnance Survey unless an administrator has switched one of those services
on"** (`geocoding/index.php`, also the two "whose key" sentences). "Try it" works while a service is off, so the key and the example postcode go then.
- **F4, LOW, not blocking. The GOV.UK search and pages cards describe "Add a GOV.UK page" in Documents**, which does not exist until U3 (`Catalogue.php:84,97`).
If U3 slips from 1.6.0, those are switches that do nothing but "Try it".
- **F5, LOW, not blocking. A key with a full stop, or under 8 characters, can be stored but is never sent.** `OsKey::whyRefused()` allows both; `OsKeyText::check()` does
not. The page then says "The service refused the key", though nothing was asked. An unusable key on OS Places still uses up a look-up.
- **F6, LOW, not blocking. Own-key read error.** `OsKey::row()` turns a database error into "no key", so if only that one read failed, the installation's key would be
used for OS Names (or for Places if shared). Needs a fault on one query and not the next.
- **F7, LOW, not blocking. Daily limit is "count, then record"** with no lock, as its comment says. With 19 used, 12 separate processes at once sent 1 request; the overshoot
was not reproduced but the gap is there (about 3p each). The notes' "fails open on a DB error" is too gloomy: under strict reporting the count throws and nothing is asked.
- **F8, LOW, test only.** From plant P8 on, the suite runs with `ukgov.osNames.withheld` deleted (the plant deletes it, `ukReset()` only updates), so B06 and G01 are red
by accident in P9 to P12 and four PHP warnings print (line 532). The named checks still go red for their own reasons.
## What I checked and found right
- **Key.** It travels in the address (`?key=`), because `SafeFetch::get()` cannot send a header. `SafeFetch` logs only host and status; no `Outcome` holds the address;
  key parameters are marked sensitive; exceptions are swallowed unread. No redirect is followed for Ordnance Survey. Stored sealed. Not on any page, log, error or activity
  record, nor in the dump in clear (F01, F02 re-run). The browser never sees that address. A proxy or firewall that opens HTTPS on the host's network could: unavoidable here.
- **Who may use it.** Withheld is read from the installation's row, enabled from the organisation's own row, both live; withheld wins. An installation-wide "on" is ignored.
  An organisation's administrator cannot withhold, release or share a key. The general editor refuses add, change and delete for every `ukgov.` name; the topic pages and
  group page only take their own fixed keys; there is no settings API. The installation's key is never used for Places unless shared.
- **Hosts.** Fixed https addresses, everything through `SafeFetch`. `//evil`, `/../`, `?`, `#`, `%2f`, `\` and a trailing newline are refused with no request; search words are
  encoded; a postcode with `&key=` or a street is refused. GOV.UK may redirect (at most 2, https, public addresses only); nothing secret is in those.
- **Hostile answers.** 15 kinds of body against all five readers: none threw, `javascript:` and `//evil` links were dropped, peak 64 MB at the 1 MB limit (passes at 128 MB).
  Markup in a title stays as text, so U3's page must escape it.
- **Try it.** Administrator and form token required, fixed example data only, prints one fixed sentence.
- **Migration 514.** An older schema plus 514 run twice equals a fresh install (settings, routes, mark); a second run kept a withheld row at 1.
- **Wording.** The page, notes and release note all say nothing was tried against the real services. True: nor was it here.
## My planted faults (separate copies, whole suite run on each)
| Fault | Caught? |
|---|---|
| Key written into the "tried" activity record | yes, F01 and F02 |
| Withheld ignored in `whyNotAllowed()` | yes, C07 |
| Installation's key always shared for Places | yes, D07 and D09 |
| Places look-ups never counted | yes, D10 (21 reached the stand-in) |
| Limit removed in `nationForPostcode()` only | **no** (F2) |
| Off/withheld ignored in `nationForPostcode()` only | **no** (F2) |

## Runs (fresh databases)
`tools/ukgov/tests/run.php` all passed, 27 of 27 plants caught; `ukgov-services-selftest` 88/0; `integrations-os-key-selftest` 69/0; `settings-locks-selftest` 429/0;
`outside-services-selftest` 976/0 (section T passed this time); all 112 audit scripts passed.
Command: `SELFTEST_DB_NAME=selftest_… TMPDIR=/var/tmp/chkuk php tools/ukgov-services-selftest.php` (it refuses when the copy is inside the temporary folder).

## Not run
Real services, MySQL, PHP 8.4/8.5, the migration harness, a real certificate check with this fetcher (the stand-in is plain HTTP), key rotation of the Ordnance Survey key.
