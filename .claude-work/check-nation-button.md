# Independent check, round 1: Suggest my nation (4a1afde), the GOV.UK check limit (439b910), U4's help words (82e6907)

Fresh Opus checker, built none of it. 22 December 2026. PHP 8.3, MariaDB 10.11.14, clean copy of 439b910. Codex has not reviewed this.
## Verdict: READY
No leak of the postcode or key, no unasked saving, no wrongful access, no charge an organisation had not allowed. Nothing below blocks.
F1 is untrue customer wording and a small fix: do it before 1.6.0 is released.
## Findings (none blocking)
- **F1, MEDIUM. The help says "a Northern Ireland postcode is never sent" to Ordnance Survey Names. It is.** Driven: `BT1 5GS` went to Names
  (`uk-services.php:128`; the library's own note says "the caller should not ask", and the caller does). With only the free service on, a Northern
  Ireland organisation is then told "Ordnance Survey does not know that postcode". With Places on it can pay for an answer the letters BT already
  give. Suggest: in `nationForPostcode()`, answer Northern Ireland for a BT postcode without asking anybody.
- **F2, LOW. With both services on and today's 20 used, the page says "Ordnance Survey does not know that postcode", not that the limit is
  reached.** Driven. The help and release note say the button gives that reason. Same cause: Places on with no key it may use.
- **F3, LOW. The paid service is also asked when the free one FAILS** (key refused, no answer), not "only if the free one found nothing".
  Driven with a 401 from Names: Places was asked and counted. Only ever when the organisation switched Places on, and within its 20. Change the words or the rule.
- **F4, LOW. The help still says "a few more than 20 can get through"** (`uk-services.php`, Cost and limit; also the class header). Untrue since the
  count is locked; the release note says the opposite.
- **F5, LOW. The Enter key.** The new button is the first submit button in that form, so by the HTML standard Enter in any text box (the calendar
  address, the region code) now presses it instead of "Show me the dates". It saves nothing and usually asks nobody. Read, not driven in a browser.
- **F6, LOW. Two test gaps** (plants 2 and 3 below). The code itself is right; I drove both.
- **Found, OLDER (a2a6c3b), not part of this: the Public holidays form never shows the saved choice.** `$val` in `holidays.php` is a short function
  made before `$typed` is filled, so it keeps the empty copy. Driven: with Scotland, "everyone" saved, the form shows no country, source or nation, and "Members only".
  Changing the nation can therefore quietly change who sees the dates. Fix: make `$val` after that block. It needs its own issue.
## What I drove or read and found right
- **The postcode.** Not on the page, the next page, the redirect, session files, server log, activity, error records or a database dump. It travels in a
  form post, not an address. The page is sent `no-store`. A GET with the postcode in the address asks nobody. A failed look-up logs host and status only.
- **What is sent.** One request per service: the postcode in standard form, `maxresults` (and `dataset`), and the key. No cookie, no referer; redirects are
  not followed, and the key is in no log or page.
- **Saving.** A COMPLETE valid form (country, confirm tick, Scotland, everyone, website) sent with this button: every setting, calendar and event row
  identical, with holidays off and on. A post missing every other field: identical too. The confirm tick is never put back.
- **Access.** Visitor, member, wrong or missing token, and another organisation's administrator: nothing asked. Any source but the UK list: refused.
- **Service rules.** Off, withheld, no key, damaged key, limit used: the plain reason, no request, no slot used. Places off: never asked, even when Names finds nothing.
- **The 200 limit.** 190 used, 24 separate processes at once, three times: exactly 10 allowed each time, 200 rows, and organisation 2 still allowed.
  An unknown organisation is refused. The count is saved before GOV.UK is asked; a failed ask counts. "200 a day" is a rolling day, and the help's "until the count has room again" is true.
- **Places after the shared method.** Same key, same 20, same lock and same statements; its tests pass.
- **Wording.** Nothing claims the real services were tested. The price (about 3p, with its date) is in the help and the card only; the page says "a small charge".
## My planted faults (separate copies)
| Fault | Caught? |
|---|---|
| 1. Postcode written to an activity record, from the class | yes: nation-button D01 |
| 2. The button also switches holidays on when the form is complete | **no**: nation-button 48 of 48. No test posts a complete form with it |
| 3. Every organisation shares organisation 1's count of 200 | **no**: E11 to E13 pass, since they press only as organisation 1. (The suite's own plant uses 0, which is caught) |
| 4. The limit asked after GOV.UK is asked | yes: govuk-documents E12 |

Suggested checks: a suggest press with a complete valid form leaves every row identical; organisation 2's press adds a row under its own number.
## Runs (fresh databases)
nation-button 48/0; integrations-os-key 80/0; ukgov-services 112/0; govuk-documents 110/0; public-holidays 129/0; holiday-display 59/0; settings-locks 429/0;
help-pages reached the end, all passed; ukgov library all passed (27 of 27 plants caught); all 112 audit scripts passed.
Not run: real Ordnance Survey or GOV.UK, MySQL, PHP 8.4/8.5, the migration harness, a real browser.
