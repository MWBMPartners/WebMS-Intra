# Check of UK government services U3 (commit f487b81), round 1

**Verdict: READY.** No real harm found. Checked by a fresh Claude (Opus) agent that did not build it, standing in for Codex.
Codex has not reviewed this. Nothing here contacted the real GOV.UK; every answer came from the stand-in.

## What was checked, and what happened
- **Who may use it.** Visitors go to sign-in; members and another organisation's administrator are refused; a wrong token or a GET
  gets 400. All three pages ask `App::isAdmin()`; `documents.link` is not widened.
- **Adding.** The form carries only a path and a category. Title, description and date come from GOV.UK's answer. A full address, `//`,
  `..`, `%`, `?`, `#`, backslash, space, newline or empty is refused before anything is sent. The host is fixed, and an answer about
  a different page is refused, so a redirect cannot bring in an unrelated page.
- **Hostile titles.** Added a real row whose title and description held a right-to-left mark, `<img onerror>`, quotes, `<script>`, a
  NUL and 400 emoji. Stored cut to 255 characters; no raw tag on the library page for an administrator or a member. The API gives JSON.
- **Checking again.** Wrong page, unreadable, missing title, redirect elsewhere: old facts kept. An impossible or year-1 date keeps
  the old date. "Gone" only on 404, 410 or GOV.UK's own "gone" answer. Both the read and the write name the organisation.
- **Look-alike addresses.** Refused: `evilgov.uk`, `www.gov.uk.evil.com`, `www.gov.uk@evil.com`, `evil.com\@www.gov.uk`, `evil.com#@`,
  `%2e`, trailing dot, port 8080, http. Accepted and tidied: capitals and `:443`.
- **Migration 515.** Dropped the columns, ran it twice: no error, and table and routes identical to `full_schema.sql`.
- **Database without 515.** `/api/documents/list` and `/documents` answer 503 (closed for upgrade), not 500.
- **Wording.** Nothing claims the real service was tried; the release notes (UK services line) say it was not.

## Tests run (MariaDB 10.11, PHP 8.3.6, fresh databases)
govuk-documents 90/90 · document-links 94/94 · linked-files 80/80 · ukgov-services 88/88 · outside-services, ukgov library,
stands-alone, API description checks and self-test: pass · all 112 audit scripts: pass.
Not run: MySQL, PHP 8.4/8.5, the full migration harness, a real HTTPS connection, Apache.

## My planted faults (private copies)
| Fault | Caught? |
|---|---|
| Add stores a title posted by the form | yes: D01, D05, D06, E02 |
| Host matched by its ending | yes: G01 to G04 |
| Add does not check the form token | yes: B03 and others |
| Organisation test removed from the re-check's read | yes: E08 to E10 |
| Organisation test removed from the re-check's write only | no, but harmless: the read before it already refuses |
| **Escaping of the title removed on the library page** | **no: 64 of 64 still pass** |

## Not blocking
1. **The library page's escaping is not guarded.** The code is right today, but the test proves a hostile title only on the search page.
   Easy fix: add a page with a `<script>` title and check `/documents` as administrator and member.
2. **No limit on "Check for changes".** 15 presses made 15 requests. Administrators only, one small request per press, and the plan
   set no limit for GOV.UK (only for Ordnance Survey Places).
3. **A pasted GOV.UK address with `?` in it** shows the check button, but pressing it says "That is not a GOV.UK page in this
   library", which is not true. Better words: "This address has extra parts, so it cannot be checked."
4. **"Moved" may not appear in practice.** The reader needs a title; if real redirect answers carry none, a moved page reads "not in
   a form this portal can safely read" and the old facts stay. Safe; settle it when real answers are saved (Gate 0).
5. **A 401 or 403 from GOV.UK** would say "The service refused the key", though GOV.UK uses no key (U1's shared words).
