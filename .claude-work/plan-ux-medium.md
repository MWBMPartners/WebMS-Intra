# Plan — portal-wide UX "Medium" items (#1263)

Planner: Opus, read-only, 21 Dec 2026, on `7707749`. Checks: Opus (D-186). Three rounds per package
(D-204); **PROTECTED** packages still fix every realistic loss/leak/wrong-access finding first.

## Questions for the owner (only these two; work carries on with the recommended answer)
1. **Room booking form (M16): what may a member see of other people's bookings that day?**
   Recommended: only the taken times ("10:00 to 11:30, taken"; "waiting for approval"), never who
   booked or what for (the "what for" box is the booker's own words, D-016). Other: show names too.
2. **Saved drafts (M27, D-273): which long forms keep a draft in the browser?** Recommended: the
   announcement editor, the signed-in prayer request form, and the Manage Events form. Recommended
   NOT: pastoral care visit notes and safeguarding pages (too sensitive to leave on any device, even
   locked), the expense claim (it already keeps a server-side draft), and anything a kiosk shows.

## Corrections found while checking (the brief or the review was wrong here)
- **M22**: the shared message box (`_core/templates/flash.php`) ALREADY says `role="status"` /
  `role="alert"`. The real gap is the **117 pages that print the message themselves** with no role
  (`grep -rl "unset(\$_SESSION\['flash_msg'\]" web/_apps | xargs grep -L 'role=' | wc -l` → 117 of
  140), and `Portal.toast()` in `portal.js`, which says `role="alert"` + `aria-live="assertive"` even
  for a success. So M22 = A11's conversion applied outside `admin/`, plus the toast.
- **M14 "event lists keep #1024 order"**: no event list cuts off silently; `calendar/index.php`
  already pages over `Events::startAsUtcMoment()`. Real silent cut-offs: prayer-requests (20, 25),
  praise (50), projects (60), recordings (200), service-plans (50), payments (50), tasks (100).
- **M19**: `Ical::ensureUserToken()` stores only a fingerprint and shows a link once; rota follows.
- **F14**: 50 of 51 files in `web/_core/apps/` already have a `description` (not `kids.php`), so
  F14 is "show it on the tile" plus a plain-English pass.
- **A13**: the error log's header claims a date range it lacks. Also: the single "resolve"
  `UPDATE tblErrors … WHERE errorID = ?` has **no organisation check** — one organisation's
  administrator can resolve another's error by number. Fix with one rule for single and bulk.
- **A12**: the export's 5,000 cap and its token in the address are confirmed; it also SPENDS the
  token (`verifyCsrf`), so the page's sign-out button fails after an export. Use
  `Auth::verifyCsrfWithoutSpending()` from a POSTed form (its docblock names exactly this case). Its
  WHERE (`l.siteID = ? OR l.siteID IS NULL`) must be the History page's own rule, asked from ONE place.
- **A19**: a setting's shipped value is recorded only in `full_schema.sql`'s seeds, so A19 needs a
  generated data file and a check — bigger than "Medium".
- **In-flight overlap (measured with `git status` at planning time):** an uncommitted small-items
  package is editing `header.php`, `footer.php`, `nav.php`, `portal.js`, `en.php`, `cy.php`,
  `dashboard/index.php`, `auth/account/index.php` and `auth/login/index.php`. **Batches 1 and 2
  start only after that package is committed**; batches 3, 4, 6, 7 do not touch those files.

## Rules for every builder
- Your file list is exclusive. Do not edit another batch's files. Run `git status` first; the small
  batches (F1-F12, M1-M12, A1-A10, A21) and the noticeboard work may have uncommitted files.
- **Never edit** `CHANGELOG.md`, `FEATURES.md`, `DEV_NOTES.md`, `RELEASE-NOTES.md`, workflows,
  `.claude/`, `.OpenAI/`: write entries, results and any new check's workflow line to
  `.claude-work/notes-ux-medium-<batch>.md`; the commissioning session applies them at commit.
- **`web/_lang/en.php` belongs to batch 1 only.** Others write English directly, as most pages do.
- A migration number is taken at commit time (newest is 493 today), never when building.
- Every new address: seeded in `full_schema.sql` AND a migration, built with `Site::url()`, no `.php`.
- `is_string()` before using any `$_GET`/`$_POST` value: `trim($_GET['x'] ?? '')` throws on
  `?x[]=1`, and several pages in scope do it today — fix those in your files.
- Converting a page's own flash: delete its read-and-print code so `header.php`'s box shows it
  (unless it sets `$portalLeaveSharedFlash` or uses the message for logic — say so).
- Each plant must turn its named check red and be reverted byte-identically. Run `php -l`, every
  `tools/audit-checks/check_*.py` and the tests named; say plainly which could not run and why.

## Batches and order

| # | Batch | Items | Arm | Tier | Starts |
|---|-------|-------|-----|------|--------|
| 1 | Member shell | F13 F14 F15 F16 F17 F18 F19 F20, M22 (toast) | ordinary | Sonnet | after small-items commit |
| 2 | Keep what was typed | M13 (prayer, suggestion), M27, A20, `FormKeep` | PROTECTED | Sonnet | after small-items commit |
| 3 | My duties and my data | M19, M21 | PROTECTED | Sonnet | wave 1 |
| 4 | Find things | M16, M17, M18 | PROTECTED (M18 writes files) | Sonnet | wave 1 |
| 5 | Lists and tasks | M14, M15, M13 (tasks) | ordinary | Sonnet | wave 2, after 2 |
| 6 | Admin lists | A12 A13 A14 A15 A16 A17 A18 | PROTECTED (A12, A13) | Sonnet | wave 2 |
| 7 | Settings editor | A19 | PROTECTED (writes settings) | Sonnet | wave 2 |
| 8 | Messages everywhere | A11, M22 (pages) | ordinary | Haiku edits, Sonnet check | wave 3, last |

At most six builders at once; batch 8 goes last to sweep what the others left.

### Batch 1 — Member shell (Sonnet)
Files: `web/public_html/assets/css/portal.css`, `web/public_html/assets/js/portal.js`,
`web/public_html/sw.js`, `web/public_html/assets/js/portal-tour.js`, `web/_core/templates/nav.php`,
`web/_core/templates/error-403.php`, `error-404.php`, `web/_apps/dashboard/index.php`,
`web/_core/apps/*.php` (description wording only), `web/_apps/auth/login/index.php` (F17 only),
`web/_apps/help/index.php`, `web/_apps/auth/account/index.php`, `web/_lang/en.php`, new test
`tools/member-shell-selftest.php`.
- F13: one `@media (prefers-reduced-motion: reduce)` block in portal.css (transitions/animations to
  near-zero, `scroll-behavior: auto`); `portal-tour.js` uses `behavior: 'auto'` when the query matches.
  Bump `CACHE_VERSION` in sw.js to `portal-v5` (portal.css and portal.js are pre-cached; never reuse
  v1/v2).
- F14: tiles show the registry `description` under the name (`$appRegistryEntries[$key]`). Welcome
  card for a member (not the admin first-run panel): shown for 30 days after their membership began,
  links to Getting started help, My account, Notification preferences; "Hide this" hides it in this
  browser only (`localStorage`, like the theme). No stored record, so nothing for an erasure to reach.
  Write `kids.php`'s description; reword any that is jargon.
- F15: when `$apps` is empty, a card: "No apps are switched on for you yet" + who to ask (the
  organisation's support address if set, via the existing settings read) + Help link.
- F16: 403 and 404 add: Help centre link, "Finding things" help, and a "Go back" button drawn hidden
  and shown by script (no `Referer`, no `javascript:`). 403 says who to ask. Keep `head-meta.php`'s
  error behaviour (no canonical).
- F17: "Trouble signing in?" → `help/signing-in` (readable signed out). F18: help index filter: `?q=` GET form, server-side match on title + summary across `$helpGroups`,
  "No help topics match" message; works with no script.
- F19: account toggle gets `aria-label` naming whose menu it is (from `t()`); add "Notification
  preferences" (`account/notifications`) to the menu.
- F20: "On this page" list of anchors to each card on the account page; each card gets an `id`.
- M22 (toast): `role="status"` + `aria-live="polite"` for success/info; `alert`/assertive for danger.
Tests: `tools/member-shell-selftest.php` over HTTP (tile description present; empty-apps message for a
member with no apps; 403/404 links; login link; help `?q=` narrows and `?q[]=x` does not 500; menu
aria-label and preferences link; every jump-list anchor has a matching `id`); also
`help-pages-selftest.php`, `page-head-selftest.php`, `page-scripts-selftest.php`,
`dashboard-coming-up-selftest.php`, `offline-page-selftest.mjs`.
Plants: delete the reduced-motion block (static clause in the test red); drop the description echo;
make `?q` ignored; remove one card `id`.

### Batch 2 — Keep what was typed (Sonnet; PROTECTED: prayer words, a visitor's contact details)
Files: new `web/_core/FormKeep.php`, `web/_apps/prayer-requests/submit.php`, `save.php`,
`web/_apps/calendar/submit.php`, `submit-save.php`, new `web/public_html/assets/js/portal-form-keep.js`,
`web/_core/templates/header.php`, `footer.php`, `web/_core/Auth.php` (sign-out page script only),
`web/_apps/announcements/manage.php`, `web/_apps/calendar/manage/index.php` (opt-in attributes only),
new tests `tools/form-keep-selftest.php`, `tools/form-keep-browser-selftest.mjs`.
- `FormKeep` (pattern of `ExpenseRules::claimDraftFrom()`/`draftForForm()`): one session key per form,
  holding organisation, account (0 for a visitor), a 15-minute use-by and the fields; `take()` returns
  it once and deletes it; refuses another organisation, another account, an expired one; length-caps
  each field. Removed on success. Never used by `prayer-requests/anonymous*.php` (it promises
  anonymity — a test pins that the file does not name `FormKeep`).
- M13 prayer + suggestion: every refusal (token, required, date, captcha, save failure) keeps the
  typed fields; the form prefills from `take()`. Never keep a password, a file or the captcha answer.
- M27 (D-273): drafts in `localStorage`, ENCRYPTED with a per-session key (WebCrypto AES-GCM) that
  `header.php` prints in `<meta name="portal-draft-key">` ONLY when signed in and no `kiosk_user_id`.
  Sign-in starts a new session (`Auth::beginSessionFor()`), so a new key, so an old draft cannot be
  read and is deleted. Sign-out: the form's `[data-sign-out]` submit and `Auth::logout()`'s page
  script both delete every `portal-draft:` key. Draft = forms marked `data-portal-draft` (question 2);
  skips hidden, password, file and `csrf_token` fields; expires after 7 days; deleted on submit.
  "Restored your unsaved text — Discard" line with `role="status"`.
- A20: the same script warns before leaving a form marked `data-portal-warn-unsaved` that was changed
  and not submitted (`beforeunload`). One script; tell the noticeboard builder (its M12) to use it.
Tests: `form-keep-selftest.php` (class, no database: once only, wrong org/account, expiry, caps) and
HTTP (prayer refused for missing field comes back with the words; success leaves nothing; visitor
suggestion with a bad date keeps name/e-mail; kiosk session prints no key; signed-out page prints no
key); `form-keep-browser-selftest.mjs` (real browser, pattern of `csrf-carriers-selftest.mjs`: draft
restored after reload; unreadable after a new session key; gone after sign-out; warning only after a
change). Also `two-step-selftest.php` part K, `page-scripts-selftest.php`, `csrf-carriers-selftest.mjs`.
Plants: `take()` not deleting; account check removed; key printed for a kiosk; sign-out not clearing.

### Batch 3 — My duties and my data (Sonnet; PROTECTED: secret link, personal data copy)
Files: `web/_apps/rota/index.php`, new `web/_apps/rota/feed.php`, new `web/_core/RotaFeed.php`,
`web/_sql/full_schema.sql` + one migration, `web/_core/personal-data-catalogue.php`,
`web/_core/AccountMerge.php` (`BY_TREATMENT` line), `web/_apps/auth/account/data-export.php`, new
`web/_core/templates/data-copy-print.php`, new tests `tools/rota-feed-selftest.php`.
- M19 weeks: a "Show 1-12 weeks" select (GET, existing 1-12 clamp, `is_string` first).
- M19 feed (D-272): table `tblRotaFeedToken(userID, siteID, tokenHash, createdAtUtc)`, unique
  (siteID, userID). `RotaFeed` is the ONE place a link is made (32 random bytes, only the SHA-256
  stored, shown once — `Ical::ensureUserToken()` precedent), replaced ("make a new link" cancels the
  old) and resolved. Address `rota.ics?token=…` (route seeded, sign-in not required; `token` is
  already in `Logger::TOKEN_PARAMETERS`, so logs drop it). Every fetch re-checks: account active, not
  erased (`GdprEraser::emptiedAccountSql()`), not merged away, still a member
  (`Site::isOwnOrganisation()`); otherwise the same "Invalid link" answer. Feed = that organisation's
  slots where `assignedToID` is the person, `Ical::emit()` with `DTSTART;TZID=` the organisation's
  zone (`Site::timezone()`), a slot with no time is all-day. A reading on a clock, never `strtotime()`.
  The card on the rota page offers make / make new / stop; no administrator page shows any link.
  Catalogue: erase by `userID`, `notInDataCopy` ("a fingerprint of a secret link; the link itself is
  shown only to you"). `AccountMerge`: delete the merged-away person's row.
- M21: `account/data-export?format=print` builds the SAME `$payload` and renders it as HTML instead of
  JSON (one builder, two outputs, branch only at the end), every heading from `DataKinds`, every value
  escaped, `Cache-Control: no-store`, `print.css`; activity record says "printable copy". A
  "Printable copy" link goes beside the existing download on `web/_apps/account/my-data.php` (also
  in this batch's file list). No new address: the same route with `format=print`.
Tests: `rota-feed-selftest.php` (HTTP + MySQL: old link 403 after renewal; erased, left, merged-away
person refused; another organisation's slots absent; clock-change day slot carries the typed time;
link not on any admin page); `data-copy-selftest.php` extended (every key in the JSON has a section in
the print copy, and the reverse); `gdpr-coverage-selftest.php` (27b, 28), `account-merge-selftest.php`,
`check_account_merge_columns.py`, `check_personal_data_coverage.py`, `e2e` migration harness.
Plants: skip the membership re-check; keep the old fingerprint on renewal; drop one kind from print.

### Batch 4 — Find things (Sonnet; PROTECTED for M18 uploads)
Files: `web/_apps/resources/book.php`, `web/_apps/small-groups/index.php`,
`web/_apps/documents/index.php`, `web/_apps/photos/view.php`, `upload.php`, `index.php`,
`web/_core/Photos.php` (neighbour helper only), new tests `tools/find-things-selftest.php`.
- M16: `?date=` (shape + `checkdate`), list that day's approved and waiting bookings as TEXT times:
  window `[date 00:00:00, next day 00:00:00)` compared as text against the wall-clock `startAt/endAt`
  (migration 252), shown with `I18n::formatClockDateTime()`; never `strtotime()`/`NOW()`. Times only
  (question 1). "Show this day" button so it works without script.
- M17: `?q=` on groups and documents: LIKE with `%`, `_`, `\` escaped, ANDed onto the page's OWN
  existing WHERE (directory-visibility rule for groups; published/not deleted for documents).
- M18: prev/next within the album, skipping any photo `Photos::canView()` refuses; upload accepts
  several files (`photo[]`, at most 20 per post), each through the existing checks, one result line
  per file; "My photos waiting for approval" on the photos page (own uploads, `pending_approval`).
Tests: HTTP — booking that spans midnight shows on both days; on 2026-03-29 Europe/London a 01:30
booking reads 01:30; no purpose or name in the answer; `q=%` matches only a real `%`; hidden group
still hidden when searched; prev/next never names a photo the viewer cannot see; one bad file in a
batch leaves the good ones stored; `clock-change-selftest.php`, `check_wall_clock_writes_not_moments.py`.
Plants: unescaped `%`; neighbour without `canView()`; `strtotime()` on the stored reading.

### Batch 5 — Lists and tasks (Sonnet; after batch 2 lands `FormKeep`)
Files: new `web/_core/templates/pagination.php`, `web/_apps/announcements/index.php`,
`prayer-requests/index.php`, `praise/index.php`, `projects/index.php`, `recordings/index.php`,
`service-plans/index.php`, `payments/index.php`, `web/_apps/tasks/index.php`, `tasks/save.php`,
`tools/audit-checks/check_pagination_one_ellipsis.py`, new `tools/lists-paging-selftest.php`.
- M14: one pagination template that KEEPS the page's other GET values (today's `?page=` drops them),
  one ellipsis; each page counts, then `LIMIT ? OFFSET ?`, same WHERE as today. Announcements switch
  to it. The check must read the template.
- M15: tasks filters combine (status, priority, assigned to me / created by me / all for an admin,
  text search, sort by due / priority / newest), all kept in links; paging via the template.
- M13 tasks: a refused save keeps the typed fields through `FormKeep`.
Tests: HTTP — page 2 keeps filters; 16th announcement on page 2; combined filters narrow;
`?status[]=x` does not 500; a refused task comes back with its words. Plants: template drops `q`;
assignee filter ignored.

### Batch 6 — Admin lists (Sonnet; PROTECTED for A12, A13)
Files: `web/_apps/admin/activity/index.php`, `activity/export.php`, `admin/audit/index.php`,
`admin/_history-tabs.php`, `admin/errors/index.php`, `admin/users/index.php`,
`admin/integrations/index.php`, `admin/index.php`, `admin/roles/index.php`, new
`tools/admin-lists-selftest.php`.
- A12: export is a POST form (token in the body, `verifyCsrfWithoutSpending()`), carrying the page's
  filters; the WHERE comes from one function both pages call; the page and the file say "at most
  5,000 rows" and the file says when it was cut.
- A13: date range (`from`/`to`, dates checked); bulk resolve of ticked rows, ONE statement with the
  organisation rule (`siteID = ?` unless umbrella), also applied to the existing single resolve.
- A14: date range, text search on the description, person picker = this organisation's members only.
- A15: users list adds role and sign-in-method filters and per-row links (roles, merge, activity).
- A16: hub links every page under `admin/integrations/` that has a route (11 missing today: api-keys,
  chat-alerts, email, email-templates, files, google-directory, mailercloud, monitoring, teams,
  whatsapp-public, zoom); the test compares the folder with the links, both ways.
- A17: admin index "Jump to" filter: GET `?find=`, plus a nonce'd page script that filters as you type.
- A18: roles page filter + per role "Opens: …" from the `Capabilities` registry (read only).
Convert each of these files' own flash to the shared box.
Tests: HTTP — export honours filters and its sign-out still works after; another organisation's error
cannot be resolved (single or bulk); picker lists no non-member; hub test both ways;
`roles-selftest.php`, `check_no_new_role_gates.py`. Plants: export ignoring a filter; bulk resolve
without the organisation clause; picker unscoped.

### Batch 7 — Settings editor (Sonnet; PROTECTED)
Files: `web/_apps/settings/index.php`, new generated `web/_core/data/settings-defaults.php`, new
`tools/settings-defaults-generate.py`, new `tools/audit-checks/check_settings_defaults_current.py`,
`tools/settings-locks-selftest.php` (new section).
- Generate shipped values from the seed `INSERT`s (reuse the parser in `check_settings_typed.py`; read
  a seed that a later `DELETE` removes as not seeded — #675). Secrets are left out.
- Show "Shipped value" and a "Changed" badge; never for a secret.
- "Go back": an organisation's own row → remove it (existing delete path and `SettingsRowRule`);
  an installation row → write the shipped value, global administrators only, refused for locked keys
  (`Maintenance::lockedInGeneralEditor()`, `MailRoutes::lockedInGeneralEditor()`), for secrets, and
  when the shipped value fails `SettingSchema` or a `SettingLimit` cap.
Check fails both ways (stale file, or a key missing). Tests: settings-locks section (badge, refusals,
secret never shown); `settings-row-rule-sql-selftest.php`, `settings-secrets-selftest.php`,
`install-wide-prefill-selftest.php`. Plants: secret shown; go-back offered on a locked key; stale file.

### Batch 8 — Messages everywhere (Haiku conversions, Sonnet check; last)
Files: every page under `web/_apps/` that unsets `flash_msg` itself and is in no other batch's list;
new `tools/audit-checks/check_shared_flash.py` (with `--self-test` and an on-purpose list that fails
both ways), `tools/flash-selftest.php`.
- A11 (admin, 72 files today) and M22 (other apps): remove each page's own copy so the shared box
  (with its role) shows it. A page that genuinely needs its own spot stays, with `role` added and a
  reason in the on-purpose list.
Tests: the new check; `flash-selftest.php` extended to fetch a sample of converted pages and find
exactly ONE message with a role. Plants: re-add one page's own print (check red); two messages shown.

Not covered: small items, noticeboard, F21-F23, M20, M23-M26, A21-A23. Found: photos keep EXIF location (raise an issue).
