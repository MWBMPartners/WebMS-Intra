# Fixtures for the UK government services library (U1)

**Every file here is HAND-MADE.** Nothing in this folder is a saved answer from a real service: the machine these
were written on cannot reach `www.gov.uk` or `api.os.uk` (the plan, `.claude-work/plan-uk-gov-services.md`
section 0, says so). Each was written from what that service's own guide or source says its answer looks like,
and the file names begin `HANDMADE-` so nobody mistakes one for a real answer.

What this proves: that the library reads an answer of that SHAPE correctly and refuses damaged ones. What it
does NOT prove: that the real service answers in that shape. That is "Gate 0": somebody with access saves one
real answer per service (with its date and address) into this folder, reads the terms, and only then is
that service offered as working. Until then the page must say a service has not been tried against the real thing.

Least certain: the two Ordnance Survey answers (field names `GAZETTEER_ENTRY`, `COUNTRY`, `DPA`, `COUNTRY_CODE`
and the country letters are remembered from its documentation, not seen). The bank-holiday shape was read from
the program that makes it. The GOV.UK search and content shapes were read from their guides.

The hostile entries (a `<script>` title, a link leaving GOV.UK, a link with `..` and `?`) are deliberately
there: `HANDMADE-search.json` must come out with two hits and `dropped` of 2.

## Saved real answers (`REAL-*.json`)

All fetched on 25 December 2026 (UTC) with a plain GET, User-Agent "Gate0-check". Added at Gate 0 (#1272). The sentence at the top of this file ("every file here is HAND-MADE") is about the `HANDMADE-` files. Re-indented and cut down; nothing added.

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
