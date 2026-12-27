# Independent check, round 2 (narrow): the fixes in 1e162a9 and 342e181

Fresh Opus checker, built none of it. 22 December 2026. PHP 8.3, MariaDB 10.11.14. Codex has not reviewed this.
## Verdict: READY
No data loss, doubled or hidden holidays, key leak, wrong charge or wrongful access found. Nothing below blocks this
round. F1 must be settled before 1.6.0 is released: the customer help names a button that does not exist.
## Findings (none blocking)
- **F1, MEDIUM, before release; older than these fixes (82e6907).** `web/_apps/help/uk-services.php:131` says both Ordnance Survey services
  "are used by the *Suggest my nation* button on the public holidays page". There is no such button, and nothing under `web/` calls
  `UkGovServices::nationForPostcode()`. The cards ("Suggesting which nation…", `Catalogue.php`) say the same. Today the two switches
  only make "Try it" work, and Places costs about 3p a press. Build the button or change the words.
- **F2, LOW. While the installation withholds the service, an organisation on the UK list cannot change who sees its holidays.**
  Driven: a change of audience only is refused whole, with "…so the UK list was not asked", which never says nothing was saved. Deleting the
  calendar still works. Suggest: refuse only a change of list or nation, or at least say "Nothing was saved".
- **F3, LOW. A refused press can still switch the service on.** `readyUkService()` runs before the transaction. Driven: with holidays already on
  and the service deliberately off, a stale "Switch on" answers "already switched on" and the service is now on, unmentioned (the activity log has
  it). An error later in the save does the same under "nothing was changed". Right organisation, by its own administrator, never when withheld.
- **F4, LOW. Two of my three faults were not caught** (table below): test gaps, not faults in the code.
- **F5, LOW. A key already stored with a full stop (or too short) stays "stored" and the page does not say it is unusable.** Driven: nothing is
  sent; "Try it" says "The service refused the key", though nobody was asked, and a Places press uses one of the 20. The service answered
  the same before this fix. Unreleased, and the builder says real keys are 32 characters.
- **F6, trivial.** The old count cleared its own old rows; the new one never does (at most 20 small rows a day for each organisation).
  "The holidays already listed stay as they are" is also shown to an organisation that has none.
## What I drove (real classes, real database, a stand-in list) and found right
- **The pause.** A off, B on: A's rows identical, B refreshed, one request made. No failure counted, claim released, calendar still active.
  Withheld after holidays exist: every row identical, not removed or hidden. Released or switched on again: same event numbers, only the new date
  added, none doubled. Nation changed after a pause: the old nation's days went, none doubled.
- **One press.** Withheld: refused, no service row, no calendar. On: only that organisation's row. Not an administrator there: refused, and the
  service stays off. Administrator and form-token tests on the save page come before any of it (the suite plants both).
- **The development database case.** No service row: paused, dates untouched. Save switched the service on, said so, and kept the same event numbers.
- **The daily count.** 15 used, 24 separate processes at once, three times: exactly 5 allowed each time, 20 rows, no deadlock. Count and record are
  committed before the request: with a stand-in taking 4 seconds, the organisation's row was free to lock during the call.
  It begins its own transaction, so a future caller must not already be inside one (none is).
- **Failed key read.** It answers "cannot be read" and the installation's key is not used (read in the code; F05 and F06 in the suite pass).
- **Wording.** Apart from F1, F2 and F5, the messages on the pages, help and release note match what I saw.
## My planted faults (separate copies)
| Fault | Caught? |
|---|---|
| Importer treats off as a failure and removes the dates | yes: `public-holidays` G10 and two L checks |
| One-press choice ignores "withheld" (a calendar is made) | **no**: `public-holidays` 128 of 128, `holiday-sources` 185 of 185 |
| Organisation's row locked until after the Places request | **no**: `ukgov-services` 112 of 112; my own lock test did see it |

Suggested checks: a withheld switch-on makes no calendar and no service row; another connection can lock the row while the stand-in is slow.
## Runs (fresh databases, clean copy of 342e181)
ukgov-services 112/0; integrations-os-key 80/0; settings-locks 429/0; public-holidays 128/0; holiday-sources 185/0; holiday-display 59/0;
feed-resolver 221/0; feed-importer all passed (the builder had not run it); ukgov library all passed; all 112 audit scripts passed.
## Not run
Real services, MySQL, PHP 8.4/8.5, the migration harness, outside-services and feed-admin tests, a switch-off in the middle of a download.
