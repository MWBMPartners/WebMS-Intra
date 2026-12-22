# Noticeboard batch B5 — keyboard, screen reader, Welsh. Lines for the files I was told not to edit

## RELEASE-NOTES.md (under "## Unreleased")
- Noticeboard: the whole board can be used from the keyboard. Cards are one stop for Tab and the arrow keys move between them; Enter or Space opens a notice; the opened notice, the sign-in, the editor and the "Discard this notice?" question take focus in, keep Tab inside while open, close with Escape and give focus back to what opened them. Chips and colour choices say whether they are chosen, and removals, results and the number of notices a search finds are read out by screen readers.
- Noticeboard: the board's own words (buttons, labels, messages) now follow the reader's language, with a first Welsh translation. The Welsh has not yet been read by a Welsh speaker. Words a manager types, dates and the server's own error messages stay as they are.

## DEV_NOTES.md (technical lessons)
- Bundle hand-edits 45 and 46 (#1257, B5), listed on line 1 of the bundle. 45 = one `nbPass()` after every draw (names, tab stops, layers' focus in / trap / give back, live region), `nbBind()` (one capture keydown on the window: Tab keeper, Enter/Space on role=button, arrow keys between cards); template gained `data-nb-layer` + `role="dialog"` + `aria-modal` on the four layers, `role=button`/`aria-pressed` on category chips, named colour swatches, `aria-label`s on the date/time/day/category/shape/typeface fields (axe found those unlabelled), a labelled "Notices" region. 46 = `host.words` (English text -> translation; empty for English) applied by `tr()` / `translateDom()` to text nodes and aria-label/title/placeholder/alt of what the board drew, never inside `data-nb-user` (a notice's own words) except `data-nb-chrome` badges. `{n}` and `{x}` in a key stand for a number / some text.
- Words live in `web/_lang/en.php` + `cy.php` as `noticeboard.w.*` (English text IS the value in en.php; the key is only a handle). `Portal\Core\NoticeboardWords::forLocale()` is the ONE place the list is made; a missing or unchanged translation is left out so the board shows English. `tools/noticeboard-words-selftest.php` fails if the template prints a word that is not in the list, so a new word cannot be forgotten.
- The pass sets `role=button` + tabindex on any element whose inline style has `cursor:pointer` and that is not natively interactive and holds nothing interactive (cards get `tabindex=-1` and one is 0: roving). A new clickable div in the template therefore becomes keyboard-operable by itself, but still needs a NAME (text, or `aria-label`).
- Focus trap is a keydown on the window in the capture phase (`nbBind`), and the pass keeps a stack of open layers with the element that opened each. Discard is above auth above admin above detail (`nbTopLayer`).
- axe (tools/vendor/axe-core) is run by the browser test on the wall, an opened notice and the editor (colour contrast switched off: axe cannot see through a picture or the blur, and the colours are a manager's choice). It found six unlabelled form fields in the editor (fixed). `tools/a11y-audit.mjs` itself needs a signed-in portal and a database for its whole run; it was NOT run against the real `/noticeboard` page here, so `--report-only=/noticeboard` in its default should be dropped once someone has run it once (see below).
- check_noticeboard_bundle_hooks.py: `B5_NEEDLES` (29) + extra rules (the pass runs at the start and after every draw and not behind `false`; words are translated before controls are named; no markup in the new methods; the Tab keeper's conditions are live; toasts are translated). 125 self-test cases.

## tools/run-all-selftests.sh (add)
    tools/noticeboard-words-selftest.php       (no database)
Already present and extended: noticeboard-board-browser-selftest.mjs (section U, 20 checks).

## .github/workflows (add the words test beside the other noticeboard tests in portal-selftests.yml)
    - name: Noticeboard words selftest
      run: php tools/noticeboard-words-selftest.php

## tools/a11y-audit.mjs — decision for the owner / next person
`REPORT_ONLY` defaults to `/noticeboard,/noticeboard/foyer`. B5 plan says the noticeboard pages become gating. I did not change it: it can only be run against a portal with a signed-in session, which I could not set up here. When someone runs it once against `/noticeboard` and it is clean, change the default (line ~96) to `/noticeboard/foyer` only (the foyer is B1's, not this batch).

## What stays English (said plainly)
- Words the server sends in its answers: save / upload / count / restore refusals and errors, the "this page's security code was used up…" line and other messages in the host script of `index.php`, and the upload hint "Accepted: PNG, JPEG … up to 15 MB" (built by the server; only its "Accepted:" lead-in is translated).
- Everything a manager types (titles, sub-labels, places, categories, details, alt text) and dates and times (the server words them: `whenLabel`, day names in the schedule).
- The other noticeboard pages: manage, boards, foyer, website, schedule, suggest and alerts forms, approvals, the help page, the privacy sentences. These pages do not translate today (no `I18n::t` in them except for dates), so they were not touched. Only three words of `index.php` itself (the board list's label, "Suggest a notice", "Save my alert choices") go through `I18n::t` (`noticeboard.page.*`).
- Foyer screen and the public-door script (their own words are B1's and the door's).
- Category names given by the board's own list stay as typed; the usual nine (Music, Market …) that the bundle offers when a board sets none are NOT in the Welsh list (they are labels a manager normally replaces).

## Welsh needs a Welsh speaker
Every `noticeboard.w.*` and `noticeboard.page.*` value in `web/_lang/cy.php` was written by me (a machine) in plain Welsh for short interface words. Mutations (soft/aspirate) after words like "Rhowch", "Dewch" and the use of the curly apostrophe ’ should be read by a Welsh speaker before this is relied on. A missing or wrong Welsh word does not break anything: delete the line and the board shows the English. Decision for the owner: ship the unreviewed Welsh (it only shows to people who chose Welsh) or hold `cy.php` until read.

## Not run
- `tools/a11y-audit.mjs` against the real page (needs a signed-in portal).
- A real screen reader (VoiceOver, NVDA, JAWS): only that the roles, names, states and live-region text are in the page, which the browser test checks. Announcement timing and wording as spoken were not heard.
- Safari / Firefox (Chromium only, as for the rest of the browser test).
- Colour contrast of the board's existing dark theme (axe's rule switched off for the board, see above); the only new colour is the focus ring gold #e8c98a on the dark brown wall.
- `tools/erasure-pages-selftest.php`, `noticeboard-ics-pdf-selftest.php` (need Dom\HTMLDocument / dompdf not on this machine; unrelated to B5).

## Design choices to confirm
1. DOM-pass design for words: the board's words are translated by looking at what React drew (text nodes and four attributes), not by rewriting 140 places in the template. It is one small hand-edit and survives a regenerate only if the two hand-edits are carried across (listed on line 1; guarded by the bundle check). Cost: a word is matched by its exact English text, so a word shown to people must be in `en.php` or the selftest fails.
2. Cards are ONE tab stop (arrow keys inside the wall), not one stop per card. A screen-reader user's virtual cursor still reaches all of them.
3. Layers are modal (aria-modal, Tab kept inside) for: opened notice, sign-in, editor drawer, discard question. The page behind is not made `inert`; Tab and the screen reader's modal handling do that.
