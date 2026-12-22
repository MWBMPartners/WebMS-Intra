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
