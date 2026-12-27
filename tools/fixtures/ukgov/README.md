# Fixtures for the UK government services library (U1)

**Every `HANDMADE-` file here is hand-made**, not a saved answer from a real service (saved real answers, `REAL-*.json`, are listed at the end): the machine these
were written on cannot reach `www.gov.uk` or `api.os.uk` (the plan, `.claude-work/plan-uk-gov-services.md`
section 0, says so). Each was written from what that service's own guide or source says its answer looks like,
and the file names begin `HANDMADE-` so nobody mistakes one for a real answer.

What a `HANDMADE-` file proves: that the library reads an answer of that SHAPE correctly and refuses damaged ones. It
does NOT prove that the real service answers in that shape. That is "Gate 0": somebody with access saves one real
answer per service into this folder and reads the terms. It was part done on 25 December 2026 (#1272): the GOV.UK
content answers (live, moved, withdrawn) are read by `tools/ukgov/tests/run.php`; bank holidays and search answers
were saved and read once. Still missing: any Ordnance Survey success answer and a GOV.UK "gone" page, and no
installation has made a live call, so the pages must go on saying so.

Least certain: the two Ordnance Survey answers (field names `GAZETTEER_ENTRY`, `COUNTRY`, `DPA`, `COUNTRY_CODE`
and the country letters are remembered from its documentation, not seen). The bank-holiday shape was read from
the program that makes it. The GOV.UK search and content shapes were read from their guides (the real ones are now saved below).

The hostile entries (a `<script>` title, a link leaving GOV.UK, a link with `..` and `?`) are deliberately
there: `HANDMADE-search.json` must come out with two hits and `dropped` of 2.

## Saved real answers (`REAL-*.json`)

All fetched on 25 December 2026 (UTC) with a plain GET, User-Agent "Gate0-check". Added at Gate 0 (#1272). Re-indented and cut down; nothing added.

| File | Address | What was cut |
|---|---|---|
| `REAL-bank-holidays.json` | https://www.gov.uk/bank-holidays.json | 2027 only |
| `REAL-search.json` | https://www.gov.uk/api/search.json?q=gift%20aid&count=5 | nested lists and objects emptied |
| `REAL-content-live.json` | https://www.gov.uk/api/content/bank-holidays | lists under `links` cut to one item; nesting depth kept |
| `REAL-content-redirect.json` | https://www.gov.uk/api/content/tax-disc | nothing |
| `REAL-content-withdrawn.json` | https://www.gov.uk/api/content/government/publications/covid-19-guidance-for-the-safe-use-of-places-of-worship-during-the-pandemic-from-4-july | `details` and `links` emptied |
| `REAL-os-names-401-no-key.json` | https://api.os.uk/search/names/v1/find?query=SW1A%202AA&maxresults=10 (no key; HTTP 401) | nothing |
| `REAL-os-places-401-wrong-key.json` | https://api.os.uk/search/places/v1/postcode?postcode=SW1A%202AA&key=Gate0InvalidKey000 (a made-up key; HTTP 401) | nothing |

There is still NO real Ordnance Survey success answer (no key). Contains public sector information licensed under the Open Government Licence v3.0.
