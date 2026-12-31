# WebMS Intra — Features

> 🏷️ **Product brand layer (#296)** — the same codebase ships under
> several sub-brands picked at install time: `WebMS Intra` (generic),
> `ChurchMS` (church / place of worship), and `SchoolMS` / `CharityMS` /
> `CommunityMS` / `BusinessMS` (functional starter artwork shipped #306 —
> see the dedicated section near the end of this document; wordmark is
> system-font pending a designer pass). Affects only display surfaces
> (name, tagline, PWA install prompt + shortcuts, X-Powered-By header,
> footer attribution). Tenant branding (per-site `siteName`, logo,
> colour) still beats the product layer. See DEV_NOTES "Two-layer brand
> model" for the resolution cascade.
>
> **Living working summary.** Kept current alongside the codebase. Refer to
> [CHANGELOG.md](CHANGELOG.md) for chronological history and to [README.md](README.md)
> for setup, deployment, and licence info.
>
> **Snapshot:** 2026-09-10 · **Version:** `main` and `beta` 1.4.1, `alpha` 1.4.0
>
> ⚠️ **Everything below this line, from "Phase 1 ships sitting on PR #358"
> onwards, is HISTORY.** It was written while those pull requests were still
> open and has not been rewritten since. Several things it calls "in flight"
> shipped months ago. Read it as a record of how the product got here, not as a
> statement of what is true today.
>
> **For what is actually true today, check the code.** The counts and the
> commands to re-derive them used to be in `.claude/CLAUDE.md`; since
> 5 October 2026 they are kept, as a dated record, in
> `.claude/history/claude-md-inventory-2026-10-04.md`. **No counts are kept here**, because the ones that
> were went stale: on 27 October 2026 the paragraph still said 81 framework classes (101), 196 database
> changes numbered 000-198 (219, the highest numbered 221) and 213 tables (228). Count from the code —
> `web/_apps/` for apps, `web/_core/apps/` for the switchable ones, `web/_core/` for classes,
> `web/_sql/` for database changes, `web/_apps/help/` for the guides.
>
> **Original snapshot line, kept for reference:** 2026-06-21 · Version on
> `main`: 1.2.1
>
> **Phase 1 ships sitting on PR #358 — Discipleship Pathway Tracker (#303) + COP Live Chat (#313).** The latter shipped with structural reworks the adversarial review caught (file relocation to ApiRouter's 3-segment convention; CSRF dropped on public /send replaced with sessionToken-exists guard; first-message-only captcha; rate-limit fail-CLOSED). **Discipleship Phase 2 (per-user progress + auto-completion, migration 153) has since landed** — see the dedicated section near the end of this document.
>
> **Already merged to main since the prior snapshot:** PR #355 worship engine (#308 full v1: schema + CRUD + live operator + projector + state polling + SortableJS drag-reorder + song verse auto-split + CCLI usage log + brand asset folder move to /brandkit/assets/). PR #356 Plus Jakarta Sans modular embed (self-hosted, single-source-of-truth via Asset::brandFontsCss + --portal-font-family — one-line swap for future brand-font changes). PR #357 #317 Virtual Host Console Phase 1 + #323 API key infrastructure Phase 1 (`Portal\Core\HostConsole` + `Portal\Core\ApiKey` + `ApiResponse::requireApiKey($scopes)`).
>
> **Original snapshot retained below for reference:** 2026-06-19 · **Version on `main`:** 1.3.0
> · **Major recent landings:** PR #340 (36 issues / 39 commits) —
> events platform overhaul (registration form builder, public landing
> page at `/e/<slug>`, embeddable widgets, ICS feed importer, per-occurrence
> overrides, faceted filter bar, multiple primary organisers,
> anonymous email-link RSVP, event lifecycle reminders, broadcast
> bulk-email), VBS bundle (coordinator role, volunteer resource portal,
> multi-day attendance grid, crew + job board, auto-build),
> COP recordkeeping (anonymous attendance, decision moments, salvation
> cards, livestream analytics), ChurchMS verticals (denominational
> reports, song library + CCLI, kids check-in/out with safeguarding
> badges), DBS safeguarding tracking.
> · **In-flight branches:** `chore/post-merge-cleanups` (composer fix +
> version bump + this snapshot update).

---

## How to read this document

- **Status legend**
  - ✅ **Shipped** — on `main`, available to users.
  - 🛠️ **In flight** — open PR; behaviour described is the proposed state.
  - 🟡 **Partial** — works in some flows but has known gaps.
  - 🔜 **Planned** — tracked by a GitHub issue but not started.
- Each section names the **routes**, **DB tables**, and **settings** involved
  so you can locate the implementation quickly.
- Anything marked 🛠️ here will move to ✅ when the named PR merges; the
  description should not need to change.

---

## Core framework (`web/_core/`)

- **Adjustable column widths:** lists and tables with column headings can be widened or narrowed by drag, keyboard or buttons, and keep those widths for the browser tab (`assets/js/portal-columns.js`, #1300).

Foundational classes loaded by every request via `bootstrap.php`. All ✅.

| Class | Purpose |
| --- | --- |
| `App` | Service registry — `db()`, `settings()`, `user()`, `isAdmin()`, `siteId()`, transaction helpers |
| `Capabilities` | **The one list of what a feature is gated on** (#727, #739). An organisation points a capability at roles of its own on the Roles page, without anybody editing PHP — and one that never opens that page is gated exactly as before, because every capability ships pointing at the role its hard-coded gate used. Hard-coded role gates are down to **two**, each with a stated reason — both take their role key from a row a customer filled in, so neither is a page gate. (It was three until #756; the third was the volunteer photo rung, which is a real gate now — see below.) An organisation's global administrator reaches everything and can re-assign later; the one deliberate exception is reviewing a member's own words (#724), because the installation's administrator and the organisation's may be different parties. |
| `Auth` | Sessions, CSRF, local + MS365 + Google OAuth + WebAuthn, password policy, 2FA TOTP, account linking. **The ONE place a password is hashed and stored** (`setPassword()`, `setUnusablePassword()`; #728) — eight places used to do it with their own SQL. It owns the storing, not who may set a password: each caller keeps its own gate. Taking a password away is the one stated exception, because it must reach every row of an account. |
| `Router`, `ApiRouter` | Front-controller URL dispatch + dedicated JSON API dispatch |
| `Site` | Multi-site context — detection, branding, per-site settings overrides; product-brand resolution helpers `productName()` / `productTagline()` / `productPublisher()` (#296) |
| `AppRegistry` | Single source of truth for installable apps; powers `/admin/apps` toggle + Router enablement gating + industry filter (#255). Since #478 a switched-off app's `/api/…` endpoints are refused too (`ApiRouter`, 403 "The <app> app is switched off for this organisation."; for an API key the key's own organisation's switch decides), and its pages under an address of their own (`/attend`, `/calendar.ics`, `/account/calendar-feed`, `/recordings.rss`, `/visit`) follow the switch. `/unsubscribe` deliberately does not. Two hand-written lists: `API_FOLDER_APPS`, `ROUTES_OUTSIDE_PREFIX` |
| `Captcha` | Provider-agnostic — Turnstile / reCAPTCHA v2+v3 / hCaptcha with admin-configurable priority |
| `Mailer`, `MailerGoogle`, `MailRoutes` | The one door for sending e-mail: Microsoft 365 (direct or shared mailbox, #234), Google Workspace, or an SMTP mailbox through the portal's own mail library (#592). `MailRoutes` is the one place that reads the SMTP settings and the installation's choice of route, and decrypts the mailbox's password. Every attempt is logged to `tblEmailLog`. A message that cannot be sent at once is kept in the mail queue (`MailQueue`, `tblMailQueue`) and sent by the scheduled job `/cron/mail-queue`; `MailRoutes` also keeps what is wrong with the mail route (a failed certificate, a refused sign-in) from one request to the next. |
| `ExpenseMailer`, `ExpensePdf`, `Pdf` | Expense email notifier, PDF generator, dompdf wrapper |
| `Logger` | Activity + error logging into `tblActivityLogs` / `tblErrors` |
| `Migrator` | Web-based SQL migration runner |
| `Validator` | Pipe-separated rule validator (`required|email|min:8|…`) |
| `Asset` | CDN-with-local-fallback loader with SRI |
| `EventVisibility` | The ONE rule that decides who may see an event, and in how much detail, for every page, download, feed, e-mail, push, widget and API (#514) |
| `SafeFetch`, `IcsReader`, `WindowsTimeZones`, `FeedImporter`, `FeedResolver`, `FeedAdmin`, `ExternalAudience`, `ImportNotifier` | Outside calendars (#514): fetch an address safely, read a calendar file, copy its events in, work out who may see each, the administrator pages' queries, the "selected groups and people" lists, and telling administrators that dates wait. See "Outside calendars" |
| `TimeLimit` | Asks PHP for more time safely: never lowers a limit, and copes with hosts that switch the function off (#563) |
| `Avatar` | Cascade: MS365 → local → Gravatar → generated SVG |
| `Gatekeeper` | Dev/beta channel access control |
| `RateLimiter` | IP-based login + form rate limiting |
| `I18n` | Translations, RTL, formatting helpers |
| `Totp` | TOTP 2FA RFC 6238 implementation |
| `WebAuthn` | Server-side WebAuthn / PassKeys helper |
| `Container` | Lightweight DI container |
| `CsvExporter` | Shared CSV export |
| `ApiResponse` | JSON API response builder |
| `Debug` | Debug panel — refuses in prod since #54 |

---

## Apps

### 🚪 Who may sign in with Microsoft — `/admin/integrations/sso-gate` ✅
An optional per-organisation list of Microsoft groups; when on, only their members may sign in with Microsoft (shared and service accounts in the directory are refused). Fails closed; Microsoft only; passwords and passkeys unaffected. See `docs/sso-sign-in-group-list.md`.

### 📊 Dashboard — `/dashboard/` ✅

Portal home with brand banner, hero, app card grid.

- Per-site brand colour + favicon drive the visual identity. Any colour stays readable in light and dark mode: the words on it, its hover shades and the colour used as words are worked out from it (`Portal\Core\BrandColour`, D-091).
- App cards link out to every enabled app on the site.

---

### 🛡️ Admin — `/admin/` ✅

Central operations hub for admins / site admins.

| Route | What it does |
| --- | --- |
| `/admin` | Dashboard with summary cards (errors, users, activity, pending migrations) |
| `/admin/users` + `/users/import` + `/users/export` | User CRUD + CSV bulk import + export |
| ↳ Editing an account can give a password to one that never had one (#586, 3 November 2026): the sign-in is created using the account's e-mail address as its sign-in name, and the page says so. Since #728 the write goes through `Auth::setPassword()`, so the page can no longer create a SECOND set of sign-in details for one account, and what it tells the administrator follows what happened rather than what was asked for. **It used to report success and store nothing.** An account that signs in only with Microsoft, Google or a passkey is refused with the reason, because adding a password to it would be a second way in rather than a correction; the person doing it for their own account is #731. Adding a user with a password typed and no sign-in name is refused too, instead of discarding it silently. |
| `/admin/roles` | **Roles per organisation (#516)** — rename any of the standard roles (count them with `count(Roles::STANDARD)`; it was fourteen until #724 added the Data Controller) or add roles of your own; grant or remove a role for somebody from the "Roles" button on the Users page; the internal key a role is looked up by never changes, only the label |
| ↳ **Who can open what (#727, 3 November 2026)** — below the role list, each gated capability can be pointed at any of this organisation's roles, **its own ones included**. Holding **any one** of the ticked roles opens the door. **The doors live today** (count them from `web/_core/Capabilities.php`, never from here — it said "thirteen" while there were fourteen, before #493 added the fifteenth): the erasure review, the asset register, the pastoral care register, children's check-in, the expenses treasury, the livestream chat, approving expense claims, the giving records, managing groups, moderating prayer requests, managing venue bookings, the two photo tiers, checking this portal, and choosing what appears on the public website (#493). Each shows the roles that open it, whether the organisation has chosen or is following the portal, and what an empty set would cost. **Ticking none is allowed and needs its own confirmation.** Every one but the erasure review also lets an administrator of the organisation in whatever is chosen; **the erasure review does not**, which is #724's deliberate exception. A global administrator also sees which capabilities the installation reserves to itself. The owner's rule of 3 November 2026: this is the mechanism for all new features — a new gate declares a capability rather than naming a role in code (phase two is #739). | #727 | 243 | ✅ |
| `/admin/groups` | **User groups per organisation (#517)** — committees and working groups: add, rename, retire, reinstate, delete (only while unused); each group's Members page adds and removes people. A group can be a workflow step's approver (by its number) and an asset owner. A retired group counts for nothing anywhere. Not the Small Groups app |
| `/admin/departments` | **Departments per organisation (#517)** — what expense claims are charged to: add, rename, retire, reinstate, delete (only while unused); each department's Members page adds people and sets their lead / required approver / approver / assistant / secretary flags, which decide who approves its claims. A retired department takes no new claims; claims already submitted are finished by its own approvers |
| `/admin/errors` | Error log viewer (`tblErrors`) |
| `/admin/activity` + `/activity/export` | Activity log viewer + CSV export |
| `/admin/audit` | Before/after change tracking (#91) |
| `/admin/migrations` | Web-based migration runner |
| `/admin/integrations` | Live integration diagnostics (MS365 OAuth/Graph, Google OAuth/Gmail) |
| `/admin/sites` | Umbrella admin: site CRUD + per-site user management |
| ↳ **Transcript retention, per organisation (#722)** — `/admin/settings/transcription`. An organisation's own administrator sets how long that organisation keeps the written-out words of a recording, up to what the installation allows; an empty box follows the installation. The installation's own figure stays on Admin, Transcription, where only a global administrator may change it. | #722 | 244 | ✅ |
| ↳ **Emergency shutdown (D-249)** — Admin, Maintenance, Emergency shutdown (global administrators) takes the whole portal offline at once; a `.offline` file on the server does the same without the database. Only global administrators can sign in; no e-mail or text is sent; API keys, public feeds and scheduled-job addresses are turned away. The button can first copy the database and the files and ends every sign-in. | D-249 | 340 | ✅ |
| ↳ **Attendance detail retention is now HELD to the installation's figure (#685)** — unchanged as a feature, but an organisation that had already stored more than the installation allows is no longer obeyed: the nightly clear-out, the "In force now" card and the maintenance page all read the capped figure, and each says when a figure is being held down. **A save-time cap was not a cap** — a row written by SQL, predating the check or restored from a backup was still obeyed. It shortens retention of data already held, which is the safe direction and still a change. | #685 | — | ✅ |
| ↳ **The activity log and the error log are cleared PER ORGANISATION now** (#491, 3 November 2026). Both clear-outs used to read **one** organisation's figure and then delete rows for **every** organisation, so an administrator choosing "keep seven days" shortened every other organisation's history too — including one that had deliberately chosen a year — and run from the scheduled job, which has no current organisation, whichever figure happened to resolve decided for everybody. Each organisation's rows now follow its own figure, held to the installation's ceiling, and **records belonging to no organisation follow the installation's own** rather than being kept for ever. For the activity log those ownerless rows hold the sender's address, the browser description and the session facts. **For the error log, 0 is not "for ever"** — written down beside the code, because reading it that way would mean a log was never cleared. **For the activity log, 0 means "never delete" since #932 (D-117)**: an organisation may choose it only where the installation has chosen it too, its own administrator sets it on Admin → Maintenance → Retention (D-118), and the installation cannot be lowered below a figure an organisation has chosen (D-119). **What members read about it is the real figure (#940):** the privacy page and notice print this organisation's period, or say who chose "kept for ever"; every erasure sentence says the log may be kept for ever by choice, and that an organisation's administrator sets its period. | #491 | — | ✅ |
| ↳ **Three migrations no longer switch an app back on when replayed** (#481). `008` forced `calendar.enabled` **and** the calendar icon, `009` forced `attendance.enabled`, `017` forced `leadership.enabled` — **four statements, not the three the issue named** — so an administrator who had switched the calendar off found it back on after an upgrade retry, with nothing saying why. All four now leave an existing row alone, as #466 did for 012 and 021. Measured both ways on a real database: with the fix every chosen value survives a replay, with the old statements all three apps come back on and the icon resets. **Nothing can be done for an installation where the value was already forced** — the old statement left no record of what it overwrote, so a chosen value and a forced one are indistinguishable, and the migration says so. | #481 | — | ✅ |
| `/admin/workflows` | Configurable workflow definition CRUD (#94) — step delete/isActive/autoAction (#443); the running engine is the `/approvals` app below |
| `/admin/reports` | Reporting / analytics dashboard (#93) + custom report builder (#156, see subsection below) |
| `/admin/captcha` | **Multi-provider captcha config — drag-and-drop priority + per-provider keys (#130)** |
| `/admin/system-info` (+ `/phpinfo`) | **Server Information — what this install is actually running on, and whether the database and PHP versions are still supported and carry their security fixes (#489, #640, see subsection below)** |
| `/settings` | Generic dot-notation settings editor |

---

### 📊🔒 Reports Builder — `/admin/reports/builder/` ✅ (#156)

Custom report builder alongside the fixed #93 dashboards, built around an
**injection-safe whitelist architecture** — a saved report is a
**definition** (registry keys + literal filter values), never SQL, never a
stored siteID. See DEV_NOTES.md → "Report registry — adding a data source
safely" for the extension guide.

- **Six v1 data sources**, each a PHP-code registry entry
  (`Portal\Core\ReportRegistry`) with a curated table/alias/tenant-scope
  expression/JOINs and a closed per-column whitelist: **Members**,
  **Events**, **Attendance**, **Expense claims**, **Giving**, **Tasks**.
  Care, kids, safeguarding, prayer requests, auth/credentials, settings,
  and API keys are **structurally absent** — not hidden, not gated, simply
  not in the registry — and `ReportRegistry::assertSelfConsistent()`
  hard-fails if a future edit ever sneaks one of those domains in.
- **Closed, keyed vocabularies** for operators (`= != < > <= >= IN BETWEEN
  LIKE NOT LIKE` plus `IS [NOT] NULL`), aggregations (count/distinct
  count/sum/avg/min/max), and date-bucket transforms (day/month/year) —
  nothing outside these sets can ever reach a SQL string.
- **Role-gated columns** — financial totals (expense/giving amounts)
  require Treasurer or Site Admin; donor identity on Giving reports
  requires Treasurer strictly; member email requires Site Admin. Gates
  apply identically in SELECT and WHERE, so filtering on a column you
  can't see is refused exactly like selecting it (blocks the
  filter-as-oracle leak).
- **`Portal\Core\ReportBuilder::compile()`** is the ONE place report SQL
  is assembled — every identifier reaches the SQL string only via strict
  key lookup against the registry; every value is bound via
  `bind_param()` with a lockstep types string; `siteID = ?` is
  force-injected first, outside the user-filter parentheses, so an `OR`
  filter can never bypass tenancy. A saved definition is re-validated
  against the registry on every run — a hand-edited DB row fails closed.
- **Builder UI** — column checkboxes + a drag-reorderable chip row
  (`Asset::sortableJs()`), repeatable filter rows with a single AND/OR
  toggle (nested groups deferred), optional group-by + aggregates, an
  AJAX preview (first 25 rows), and a bar/line chart on grouped results
  (`Asset::chartJs()`, the portal's own committed Chart.js 4.6.3, fingerprint-pinned).
- **Saved reports** — name/description, an `isShared` flag (visible to
  this site's admins; still never member-visible), run count/last-run
  tracking, CSV export (`CsvExporter`, CWE-1236 formula-cell guard
  already handled there).
- Scheduling/emailed reports are explicitly OUT of scope for #156.

**Tables:** `tblReportDefinitions`
**Settings:** `reports.enabled`, `reports.builder.maxRows`, `reports.builder.pageSize`
**AppRegistry slug:** `reports` (folds the pre-existing #93 dashboards under the same toggle, seeded ON)

---

### 🖥️ Server Information — `/admin/system-info` ✅ (#489)

Answers, in one place, "what is this portal actually running on, and is
the database a version we still support?" Most installs sit on shared
hosting where the owner has no command line and cannot check the server
directly — before this, the answer was scattered across three admin
screens and didn't say what it meant.

- **New `Portal\Core\DbServer`** asks the database its product and version
  and judges it **ok** (fully supported), **warn** (works fine, but worth
  knowing about — usually that the MySQL 8.0 line stopped getting
  security fixes in April 2026), or **crit** (too old for this portal's
  own database changes to run on). Written to the same **bootstrap-free**
  contract as `version.php` and `brand-defaults.php` — it depends on
  nothing but the database connection handed to it — so the installation
  wizard, which runs before the rest of the portal exists, can use the
  exact same judgement.
- **The installer checks it the moment it first connects** to the
  database (step 2 — the earliest point it can, since nobody has typed
  database details in before that) and refuses to continue only when the
  verdict is `crit`. Anything else is shown and never blocks, because on
  shared hosting the customer usually cannot change the database version.
- **Admin → Public website** (`/admin/public-website`, #493 P3): the organisation's main website, an optional
  public address for the portal's own public pages (one organisation each, D-095), which outside websites may
  frame its public pages (D-082), the installation's framing switch (D-094), and "Check my set-up". Gate:
  `website.setup` (D-085), held out of the box by global administrators only; only a global administrator may
  hand it out (D-093). An organisation's public address does nothing until the installation's global administrator approves it on the same page, which lists every organisation's address with Approve and Withdraw approval (D-101, #493 P4a). Several organisations may ask for the same address; the list shows the clash, only one can be approved, and the others are then shown it as taken (D-121, #895). The organisation's card says Waiting (and whether another organisation asked too), Taken, Approved, Approved but not in use (members sign in at it), or Approved but not checked.
- **Approving a public event suggestion e-mails its suggester** once, at the address they gave (#859, D-134); rejection sends nothing and a deleted suggestion cannot be approved. The moderation page says what became of the e-mail.
- **Moderators' notes** (#968, D-136): the events detail API sends `moderationNote` and the who-did-what numbers only to an administrator signed in to the portal, never to an API key; the public event page and calendar downloads read only their own columns.
- **Pilot-ready fixes (17 November 2026):** first-time visitors are limited to the Visitor Coordinator role (#1151); a member who has come back is never erased and offboarding ends their sessions (#1152, #1155); API keys work on Apache hosting where PHP runs as a module (#1153); every scheduled-job token is stored as a secret (#1154); a giving statement names the organisation that issued it (#1156); noticeboard changes in one visit are all stored (#1141).
- **A visitor's event suggestion** (#963, D-134): their name and e-mail address are kept only on the event, for the approval e-mail, and shown only on the moderation page; the events API's detail answer, the suggestion's activity record and the `calendar.event.submitted` webhook no longer carry them.
- **Events with no end time** stay on the public door's list until the end of their own day, or for a fixed time the organisation chooses on Admin → Public website (#882, D-129); the feed's `listedUntil` says when each leaves the list, and the list is in real-moment order across time zones (#898).
- **The public door** (#493 P4a; D-056, D-097, D-098): a card at the top of Admin → Public website turns an
  organisation's door on, replaces its name and switches it off (each recorded; every door starts off). Once
  on, the organisation's own website can read `events.json` (published, Public, ticked for the website,
  inside its website dates, not finished on its own clock — an all-day event lasts its whole day; full
  details only where the copied-in rule and the calendar allow) and `posters.json` (ticked, in-date,
  undeleted posters; their uploads served through the door only while a ticked poster uses them), at
  `/w/{name}/…` on the portal's address or at `/…` on the organisation's approved public address, which
  answers nothing else. Replacing the name does not affect the public address. Every refusal is one
  identical "not found"; no cookie, no session. On a test copy the door answers signed-in testers only
  (D-087; its card is P4d). **The script (#493 P4b; D-084):** once the door is on, the card shows three
  one-line scripts to paste into the organisation's website — its events, its posters, or a countdown to
  its next event (`data-show="events|posters|next"`, with optional `data-limit`, `data-target`,
  `data-lang`, `data-refresh`). Served only through the door, at `/w/{name}/door.js` or `/door.js` on the
  approved public address. It draws plain text only, in a box of its own that the website's styles cannot
  reach, works under a strict content security policy, shows each event's time on that event's own clock,
  and draws nothing while the door is off. Its own few words are English (#899); dates follow `data-lang`.
  **The old countdown widget is removed** (`/widget/countdown.js`, `/widget/countdown.json`,
  `/widget/countdown` and the old `/widget` page); the script's countdown mode replaces it. **A page for a
  frame (#493 P4c):** `page.html` — events, posters or both, drawn on the server with no script; framable
  only by the websites the organisation lists, and by none while the installation forbids framing (D-094);
  the card prints the frame to paste. **Test copies and the set-up check (#493 P4d):** on a test copy, who the
  door answers is a tiered setting (D-087: the installation's limit, the organisation's choice within it; testers
  only by default); "Check my set-up" confirms an approved public address really reaches this door.
- **Admin → Server Information** (`/admin/system-info`, any
  administrator): PHP version, the database verdict, connection facts
  asked of the live connection itself rather than read from the
  credentials file — the database password is never loaded into the page
  at all, not merely hidden — hosting limits (upload size, memory, etc.),
  and which optional parts of PHP are installed.
- **The full PHP report** (`/admin/system-info/phpinfo`, umbrella
  administrators only, since it describes the whole server rather than
  one organisation on a shared install) leaves out the server's
  environment variables and the current request, and also strips two
  tables PHP's own Apache integration prints regardless of what was
  asked for — one of them carries the reader's own session cookie.
  Settings whose name looks like a secret are hidden as a backstop, and a
  final check refuses to show the page at all if the reader's own
  session token turns up anywhere in the finished output.
- **The admin dashboard and the health page now read the same verdict**
  instead of disagreeing — one of them used to print the word "MySQL" in
  front of whatever the database reported, which was wrong on a MariaDB
  server. The health page's traffic light deliberately stays green on an
  ageing-but-working database, since that page is polled by uptime
  monitors and a permanently amber light is one everyone learns to
  ignore.
- **The PHP version is judged too, not just printed (#640).** A new
  `Portal\Core\PhpRuntime` — the same bootstrap-free shape as `DbServer`,
  needing nothing at all, not even a database — answers two separate
  questions: can this portal run on this PHP, and **is this PHP older than
  the release that fixed the October 2026 flaws** (CVE-2026-109618 and
  CVE-2026-109619, the pair reported as "PHP2Shell", fixed on 21 October 2026
  in PHP 8.5.12 and 8.4.27)? The installation wizard's checks screen, the
  admin dashboard, Server Information and the health page all ask that one
  class, so they cannot disagree.
  - **Before this, the installer accepted any PHP from 8.4.0 up — so 8.4.0
    passed with a tick** — and a running portal never looked at the version
    again.
  - **It warns and never blocks.** A version number cannot tell a
    vendor-patched build from an unpatched one: most hosts apply security
    fixes without changing the number PHP reports. So the wording is always
    "older than the release that fixed it — ask your hosting company", never
    "you are vulnerable", and the Server Information page shows the good news
    too, so an administrator asked about it can see the answer. Whether an
    install should instead be refused is one constant,
    `PhpRuntime::BLOCK_INSTALL_WHEN_UNPATCHED`.
  - **`tools/php-runtime-selftest.php`** — 96 checks, no database and no
    server needed (which also proves the class really has no dependencies).
    It checks both directions: that an unpatched version IS warned about, and
    that a future release line is NOT. Several checks exist purely to stop the
    wording being tightened into a claim the evidence does not support.
  - **`tools/audit-checks/check_php_version_one_place.py`** fails if any page
    under `web/` compares `PHP_VERSION` itself again.
  - **PHP 8.6 is supported (#705).** Measured against a real 8.6.0RC4: every
    PHP file in the repository parses on it, and nothing in the portal reaches
    an 8.6 deprecation. PHP 8.4 stays the minimum and 8.5 stays the version
    customers are pointed at. **Nothing falls due when 8.6.0 ships on
    19 November 2026**: the finished release already counts as supported and
    patched, and "tidying" the recorded fix number to `8.6.0` would wrongly
    warn everybody on 8.6.0RC4, which is the first build that carries the
    October 2026 fix. Section C4 of the self-test pins that, and says why at
    the point of failure.
- **A database word that MySQL reserves cannot be used by accident (#718).**
  MySQL treats some words as its own — `FULLTEXT`, `RANK`, `SYSTEM` and about
  260 others — and it ignores capitals, so a column called `fullText` really is
  the reserved word `FULLTEXT`. Using one without quoting it makes the query
  fail to run at all. **That happened here**: the statement that saves a
  finished transcript could never run, and it failed only after the outside
  transcription company had been called and charged. A check now refuses a new
  column named after a reserved word, and refuses an unquoted reference to the
  one column that is (`tblTranscript.fullText`).
  - Written because the hosting company is moving the database to MySQL 8.4 on
    9 November 2026, which reserves more words.
  - **Their notice named four new words and only two are real** — measured
    against a real MySQL 8.4. A check built from the notice would have refused
    a perfectly legal column called `manual`.
- **An outside address is never fetched with Brotli compression (#716,
  CVE-2026-111497).** The flaw called HTTP2Shell is an out-of-bounds write in
  Google's Brotli decoder — remote, unauthenticated, and on CISA's
  actively-exploited list since 27 October 2026. The portal has no Brotli code
  of its own, but when it fetched an outside calendar it told the network
  library "accept any compression you can", which includes Brotli, and that
  library then decodes the reply itself inside the web server. So a feed at an
  address somebody typed could have handed a crafted stream to the system
  decoder. **It now asks for no compression at all**, which switches that
  decoding off entirely — on every installation, whatever the hosting company
  has patched. The portal cannot know which compression library a host links,
  and a version number cannot prove a build is patched anyway.
  - **A first attempt asked for "gzip and deflate only" and did not work**, and
    the reason is worth knowing: asking for *anything* turns the decoding on,
    and the network library then decodes whatever the **reply** says it is. A
    hostile feed simply declares Brotli without being asked. Measured, caught
    by an independent check, and corrected.
  - **The cost:** a large calendar now downloads uncompressed. Accepted
    deliberately in exchange for a protection that is simple enough to be sure
    of.
  - The size limit on a download was **not** protection: it counted the bytes
    after decompression, so the decode had already happened.
  - Guarded two ways: a check that no code switches the decoding on, and a test
    that serves a reply falsely claiming to be Brotli and proves it comes back
    untouched.
- **The change history about an erased person is emptied (#707).** The history
  records *who* made a change and *what* was changed as a table name and a row
  number — there is no column saying who a row is **about**, so an entry
  reading "somebody edited this person's account" was reachable by nothing. It
  keeps the values, and a change to an account records the row as it was, so a
  name and an e-mail address sat there after an erasure. (Measured — not a
  telephone number or a postal address, which an earlier draft of this claimed.)
  The values are now emptied; who acted, when and which record are kept, so the
  history still shows the account was changed. **Anonymised rather than
  deleted**, your decision of 2 November 2026.
  - **The obvious shortcut would have emptied other people's records**, and a
    check exists purely to fail if anybody takes it: the table's ordinary
    instruction matches on who *made* a change, so using it would have emptied
    the before-and-after of every change this person made to somebody else's
    record, while still missing every entry about them.
  - **Not reached:** an entry about some other record whose text happens to
    mention them. Nothing on such a row says they are in it.
- **Every table now has a written decision about the personal information in
  it, and the check guarding that no longer relies on memory (#706).** The
  personal-data catalogue is the one list behind both of somebody's rights over
  their own information — a copy of it, and its deletion. Sixty-six tables were
  in it nowhere, and thirty-seven columns holding a person's details were named
  in no entry. All now carry a decision and a reason.
  - **Two different faults, and the difference matters.** For about a dozen of
    the thirty-seven the erasure was already clearing the column and only the
    written record was missing, so the portal was misdescribed to whoever
    answered a request. For the rest — a walk-in's name, a small group's street
    address, the adults authorised to collect a child — nothing reached them,
    and for several of those nothing does yet. Naming a column does not add it
    to the copy somebody can ask for: that copy reports each table's name, row
    count, action and reason, never a column's value.
  - **The check that should have caught it was green over all thirty-seven**,
    because its idea of a personal column was a list of names written out by
    hand: it knew `phone` but not `phoneNumber`, `address` but not
    `addressLine1`. It now also asks about the shape of a name — a contact word,
    or a `name` whose qualifier says whose — while the hand-written list stays
    beside it for account-number columns, which no shape can recognise.
  - **Deliberately narrow.** A first attempt flagged 283 columns, nearly all
    harmless classifications (`categoryName`, `deptName`, `tuneName`). A check
    that cries wolf gets switched off. As written it finds 37, all real.
  - **The judgement stays in the catalogue**, where a person reads it; the
    check only insists somebody has written one. Free-text columns are listed
    as an inventory rather than refused, and the check says plainly that a
    green run means every contact-shaped column is named, not every personal
    one.
  - Writing an honest reason for each is what exposed four real faults, now
    tracked as #712, #713 and #714 — personal data that nothing ever clears,
    and three places an erasure cannot reach.
- **A session id the portal never issued is refused (#705).** Up to and
  including PHP 8.5, PHP accepts any well-formed session id a request sends —
  even one naming no session — and starts a session under it. The portal now
  sets `session.use_strict_mode` itself, so the behaviour is the same on PHP
  8.4, 8.5 and 8.6 rather than changing under a customer whose host moves on.
  Proved by removing the setting: a session file really was written under the
  id the request chose. Section L of `tools/sign-in-limits-selftest.php`.
  - **What it does not fix.** Signing in has always given the session a new
    number first, so the familiar "plant an id and wait for them to sign in"
    attack did not work here, and this change does not replace that. What it
    closes is session state nothing renumbers — chiefly the asset kiosk, where
    a shared terminal identifies a real member and never renumbers the
    session.
- **A backup file that could not be closed is not kept (#705).** Closing a
  file can fail — a full disk, or over quota — and `BackupArchive` threw that
  answer away in two places: finishing an archive, and writing each file out
  of one during a restore. A truncated backup was left on disk looking like a
  good one, and a truncated restored file was counted as written. Both now
  refuse: the archive is deleted rather than kept, and a restore stops and
  names the file.
- **Database strictness (#593).** Every connection the portal opens asks the
  database to refuse a value that does not fit, instead of quietly changing
  it. The health page has a **Database strictness** check (green "Strict",
  amber "Needs a look", red "NOT strict"); the admin dashboard shows an
  alert, and Server Information a line, when the connection is not running
  under the setting the portal asks for. All three show the setting read
  back from the database. The installation wizard refuses, at step 2, a
  database it cannot make strict. Not run on MariaDB.
- **`tools/db-server-selftest.php`** — dependency-free, no database
  needed — checks 15 real version strings (including MariaDB's own
  "5.5.5-" prefix quirk) against the real class.

**Tables:** none. **Settings:** none.
**Schema:** migration 188 — two route seeds only (`admin/system-info`,
`admin/system-info/phpinfo`).

---

### 🔐 Auth — `/auth/` ✅

Local + SSO + multi-factor sign-in.

| Flow | Status |
| --- | --- |
| Local username + password login | ✅ |
| **Stay signed in** (D-286, D-289) — an optional tick at sign-in keeps one browser signed in for a rolling number of days (ships off; hard maximum 30; an organisation may shorten, never lengthen). Stored as a hash only, replaced on every use, a copied cookie raises an alarm that signs the member out everywhere; ends on sign-out (this browser), password change, "Sign out everywhere else", account switched off, a whole restore. Never skips the sign-in-again check for the important changes (email, passkeys, two-factor, erasure, backups). | ✅ |
| **Add a password to your own account** (#731) — for a member whose account signs in only through Microsoft, Google or a passkey, which until now had **no route to a password at all**: the administrator side refuses it (#586), "Forgot password" finds nothing because it needs a sign-in row, and there is no password to change. `/account/add-password`, offered from the Account page. They sign in again first by a method they really hold; that proof lasts five minutes and is used once. **Nothing is removed** — the identity-provider link and every passkey stay. The installation can switch it off for everybody (`auth.password.selfAdd`), and where the installation and an organisation disagree the **stricter** answer wins. **An organisation cannot yet express its own "no" through any page** — the rule is implemented, the control is #755. | ✅ |
| MS365 OAuth (PKCE + ID-token validation) | ✅ |
| Google OAuth | ✅ |
| WebAuthn / PassKey registration + login — works on a fresh installation with nothing set: a passkey is tied to the portal's own address (`Portal\Core\PasskeyAddress`, #903); the optional `auth.webauthn.rpID` (a bare host name, installation-wide only) is checked when saved | ✅ |
| Forgot password → email reset link — links last 60 minutes (a setting), are stored only as a fingerprint, work once, and are refused for a switched-off account; it stays open, under its own limit, to somebody blocked from signing in (#580) | ✅ |
| Send e-mail through an SMTP mailbox — settings, route choice and "Send test" at Admin, Integrations, Email (global administrator only, as are the Integrations page's own three tests); certificate always checked; optional hourly limit, over which mail waits (#592, parts 2 and 3) | ✅ |
| **Outside services (#778).** `Portal\Core\OutsideServices` decides whether the portal may use an outside service that learns something about a member: Gravatar, the sign-in provider's photo, and OpenStreetMap maps of a member's home. Strictest of installation, every organisation the member belongs to, and the member's own choice (D-058); for a map, both the member shown and the viewer (D-072). Pages: `/admin/settings/outside-services`, `/account/outside-services`. Ships off. | #778 | 255 | ✅ |
| Scheduled jobs record their own runs — all fifteen `cron/` addresses write one row (`tblScheduledJobRun`, `Portal\Core\ScheduledJobs`, #775, migration 253): when each last began, when it last finished, and whether it ended well, refused (switched off, locked, nothing due) or failed. The "Check this portal" page reads it and reports overdue, started-and-never-finished, failed, switched-off, and "nothing is known yet" separately. **How late is too late differs by job** (D-070): 15 minutes for the mail queue, 2 hours for event reminders, 6 for feed imports, 8 days for giving statements, 36 hours for the jobs that really run once a day, and for the frequent jobs an allowance from their own timing (D-076, #793: three times the longest gap each job's own page states, at least 30 minutes). A job with no record is NEVER a warning (D-071). Keyed by JOB, not by token — one token covers five jobs. A job whose runs keep dying is reported too, timed from the oldest unfinished run (#817, migration 287) | ✅ |
| Mail queue — mail that cannot be sent at once is kept, tried again for about a day, never sent twice or after its use-by moment; a failed certificate holds mail, a refused sign-in makes it wait, and a restored backup holds what was waiting; mailings go 25 at a time; needs the scheduled job `/cron/mail-queue`, and until that runs mail goes as it did before and the health page shows waiting mail in red; four numbers settable for the installation and per organisation (#592, part 3); the page that lists it is the next row | ✅ |
| **Mail queue page** (Admin, Integrations, Email): lists waiting and held mail, most urgent first, never its content. A global administrator can send one held message again (with a plain warning about a second copy), delete one, and "Send waiting mail now". An organisation's administrator sees their own organisation's messages only, with no button. | ✅ |
| **Ways past a failed certificate check** (SMTP only, global administrator only, each in the activity log): send one held message through the certificate shown; accept only this certificate; switch checking off (confirmed by typing the mail server's name). Checking switches itself back on when the certificate passes again. A standing warning shows on the e-mail page, the admin dashboard and the health page meanwhile, whatever mail route is in use. An SMTP mailbox can be tested, and its certificate accepted, before the portal is switched to it; a failed test holds no mail that goes by another route. | ✅ |
| **The e-mail page is the one place the mail server's name and the certificate setting are changed.** The general Settings page refuses them. | ✅ |
| Reset password (token verified, single-use) | ✅ |
| Account page (profile, change password, linked accounts, WebAuthn keys, unlink) | ✅ |
| 2FA TOTP setup / verify / disable | ✅ |
| 2FA backup codes: shown once at set-up; "Make New Backup Codes" on Account (#613) | ✅ |
| **Password policy** — min 12 chars (configurable), independent complexity flags, max length, **client-side strength meter** | ✅ (#132) |
| Sign-in limit — 5 failed tries from one address, or 10 for one account (by user name or e-mail address), in 15 minutes; the screen says how long is left; a completed password reset frees the account's name | ✅ (#52, #580) |

**Tables:** `tblUsers`, `tblLocalAccounts`, `tblPasswordResets`, `tblLinkedAccounts`, `tblWebAuthnCredentials`, `tblTotpBackupCodes`
*(There is no `tblUserTotp`: the authenticator secret and its on/off flag are the `totpSecret` and `totpEnabled` columns of `tblUsers`. Corrected 29 October 2026.)*
**Settings:** `auth.password.minLength`, `auth.password.maxLength`, `auth.password.requireUppercase`, `auth.password.requireLowercase`, `auth.password.requireNumber`, `auth.password.requireSpecial`, `auth.passwordReset.tokenExpiry`, `auth.ms365.*`, `auth.google.*`, `auth.turnstile.*`, `auth.recaptcha.*`, `auth.hcaptcha.*`, `auth.captcha.priority`

---

### 📅 Calendar — `/calendar/` ✅

Events, series, RSVP, exports, and seven view modes.

**Shipped:**
- Event CRUD with hero images, location, all-day support, public/featured flags.
- Every way of creating an event (the form, its repeating dates, the series pattern page, the public
  suggestion form, the events API and the calendar file import) gives it a web address of the name and the
  start date, with `-2`, `-3` … when that is taken — never refused for a repeated name (#877, #883).
- Changing a series' pattern from a given date leaves every date before that day in place.
- The import asks whether dates such as 03/04/2027 are written day first or month first (starting from the
  organisation's country) and shows each date in words before anything is saved.
- Cancelled and postponed events stay on every calendar view, struck through and labelled.
- **Calendar on a phone**: month dots with the selected day's events listed, day-by-day week, month-by-month year, labelled view menu.
- **Subscribe and find**: Subscribe menu on the calendar; suggestions-waiting badge; Manage Events sorted soonest first with search and a Past events switch.
- **Event registration switch**: on or off with opening and closing times, per event; Register button on the event page.
- **Year planner on paper** (`/calendar/year-planner`, members only): PDF or print page, the whole year on one sheet or spread over 2, 3, 4 or 6, on A4, A3, A2 or A1; optional public-noticeboard copy without members-only events.
- "Suggest an event": members only until an anti-robot check is set up, then open to the public.
- Bulk import of events from a spreadsheet file (CSV) on Manage Events: preview, then each row is imported
  on its own — the results list shows every row as imported (with its event number), not imported (with the
  reason), or, if the database connection was lost, not known; the activity log records the counts (#790,
  D-099).
  Imported events get a web address made from the name and the date, unique in the organisation, so the
  same event on many dates imports in one file; uploading a file again adds only what is missing — rows
  matching an event already in the calendar, or repeated within the file, are skipped unless "Import these
  anyway" is ticked (#877, D-100).
- **Show on the public website (#493, package P1; D-057, D-077, D-078).** The countdown that other
  websites can show and the sitemap list an organisation's own event only while somebody has ticked
  "Show on the public website", the event is marked Public, and today is inside its optional from/until
  dates (both inclusive, on the organisation's calendar). Every event starts unticked, and a new event
  also starts with "Public" unticked, members-only until somebody ticks it — an approved suggestion from
  the public too (D-079, D-092, migration 259). Who may tick it is
  the re-pointable permission `website.publish` (out of the box the organisation's administrators; the
  Website Editor role exists to give it to, though today only administrators can open the pages that
  change an event). Events copied in from outside calendars follow a rule — one
  box per calendar, or one tick per event — chosen by the installation and, no looser, by each
  organisation (D-080, D-081). The event's own page deliberately still follows "Public"; its search-engine markup needs
  the website box too (D-089, #850). `Portal\Core\PublicWebsite`, migration 258, test
  `tools/public-website-tick-selftest.php`.
- Event series with bulk edit (#75).
  - Cancelled or postponed events can carry a reason, set on the event form or for many dates at once on a
    series' bulk-edit page, and shown to members on the event's page (#998).
  - A hidden date of a series is changed only by bringing it back; its edit address explains this (#1000).
  - **Hidden dates** (#691; D-143 to D-147): the bulk edit page lists every hidden date of the series —
    including those deleted by hand — with a button to bring each back. It returns as a draft, or still
    cancelled / still postponed (with its reason, if it had one) if it was so before it was hidden. If the
    series already has a date on that day the first press is refused, and a separate "Bring it back anyway"
    button then brings it back, leaving two dates on that day. A pattern change confirmed while a date is
    being brought back is refused rather than leaving two dates on one day.
- Event categories + types (hierarchical, per-site).
- **Repeating events: weekly / fortnightly / monthly / quarterly / yearly**, created from the event form
  (#569). Pick how often, then stop after a number of dates or after a date. Weekly and fortnightly take
  any set of weekdays; monthly, quarterly and yearly go by the same date each time or the same weekday
  (the second Tuesday, the last Sunday). **Each date becomes its own ordinary event**, so one of them can
  be moved or cancelled afterwards without touching the rest, and the series is written to
  `tblRecurrenceRules` — which is what makes the calendar feed collapse the run into a single repeating
  entry for whoever subscribes to it — including a series that has already started, which begins at its
  own first date — but only while that pattern still produces exactly the dates in the diary, with the
  same finishing times and the same title, description, location, map position, status, time zone and
  all-day setting. The feed checks that every time by expanding the pattern
  and comparing, against the dates that reader is allowed to see. So a series can never publish a date
  it has not got, nor hide one it has, nor name one somebody may not see. **A single cancelled, moved or edited date is
  deliberately NOT published as a change to the pattern** (the owner decided this on 30 October 2026,
  closing #670): that whole series simply goes back to being listed one date at a time. Always
  accurate, just less tidy — the alternative was `EXDATE` and per-date overrides, which keeps the
  series as one tidy entry and costs a great deal more, including a way to know that an occurrence
  was edited, which nothing records today. The cost of the choice, said plainly: a year-long weekly
  service with one date cancelled becomes about fifty entries in a subscriber's calendar rather than
  one, until somebody edits the series back into shape.
  - **The time on the clock is what repeats.** "Every Sunday at 10:00" is 10:00 through both clock
    changes. A date landing in the hour that does not exist moves forward and keeps its length.
  - **The repeat chosen wins over the date typed**, and the first date moves onto the pattern if they
    disagree (tick Thursday above a Wednesday and you get four Thursdays). The person is told.
  - **A month without that date is skipped, never moved** — "the 31st" makes no date in February, and a
    yearly 29 February series makes dates only in leap years.
  - **How big a series may be is a setting**, per installation and per organisation
    (`/admin/settings/repeats`): a number of dates and how far ahead. Whichever is reached first stops it,
    and the person is told it was cut short so they can extend it later. **The installation's limit caps an
    organisation's** — an organisation may choose lower, never higher (#668).
  - **Changing the pattern of a series that already exists** (#669), at
    `/admin` → Calendar → Manage → Series → the repeat button, or
    `/calendar/manage/series-repattern`. Shift every future date half an hour later, go weekly to
    fortnightly, extend a run that stopped at the ceiling, or cut the rest of one short — all from the
    one rule that pairs an existing date with a new one **by the day**.
    - **Nothing is written until a preview has been confirmed.** The preview is four lists: re-timed,
      added, removed, and left exactly as they are with the reason for each. The confirmation carries
      a fingerprint of the preview it was given, so if anybody touches the series in between the
      change is refused and the new preview is shown instead.
    - **A future date with anything attached to it is never moved and never removed** — attendance,
      an open register, a registration, an invitation, a booked room, a child checked in, a service
      plan, a roster, a stream, a document, equipment booked out — and whether people have said they
      are coming. Thirty-four tables name an event, every one of them is on the list, and an
      automatic check keeps that list honest against the schema. Such a date is listed with what is
      attached to it and a link to change it by hand.
    - **A date the change ADDS arrives as a draft**, so members cannot see it until somebody
      publishes it from Manage Events (#692, the owner's decision of 31 October 2026). An added date
      is a copy of the series and nothing more — it has no registration window of its own and nothing
      beyond the series' description — and a draft is one step from right, whereas a date published
      too soon is already in front of members, so the recoverable mistake is the one the page makes. The preview says so before anything is
      written, and the message afterwards says how many arrived as drafts. **Publishing them all at
      once already works** on the page the change sends you to: the series' bulk edit page lists every
      date with a tick-box and a Status control. Until they are published, a subscriber sees each date
      on its own rather than one repeating entry, because the calendar file only collapses published
      dates — and the message says so.
    - **A date somebody moved by hand is left alone too.** Which dates those are is *worked out*
      rather than remembered: migration 232 records the moment the pattern produced each date, and
      anything that no longer sits there was moved by a person. Dates created before that migration
      are judged against the series' own stored pattern instead, so this works on an installation
      that already has series in it.
    - **A date that stays is re-timed in place** — only its start and finish change, so a
      hand-changed title, venue or description is never at risk. **A date that goes is hidden, not
      deleted**, so nothing cascades, and it can be brought back from the series' bulk edit page
      (#691) — as a draft (still cancelled or postponed, if it was), and onto a day the series has since
      been given another date on only after a second, deliberate press.
    - **A date the pattern adds starts clean.** It takes the series' name, venue, category and
      settings, and none of what belongs to one date's own history: it is never created already
      cancelled, and carries no cancellation reason, moderation note or submitter details.
    - Two dates of one series on the same day are both left alone: there is no honest way to say
      which one the pattern means. A pattern date in the past is never back-filled.
    - Afterwards the series keeps its published repeating rule **only if it now holds exactly the
      dates that pattern makes**. Otherwise the rule is withdrawn and subscribers see each date on
      its own — the #670 decision, and the usual outcome for any series that has already started.
  - **Not yet:** custom rules are storable but nothing generates dates from them.
- RSVP system (#88) — capacity, waitlist, confirmation emails.
- iCal export (`/calendar/export`). The feed people subscribe to and the download carry each event's own time
  zone and its stored time; a personal feed is on the holder's own organisation's clock (#604).
- An event's time zone is chosen from a list on the event form; a new event starts on the organisation's zone.
  The events API's create takes an optional `timezone`. Manage Events lists events with no usable zone, and
  older events marked "Europe/London" in an organisation on another clock, with one button to put those right
  (#604).
- An event's time is shown as stored, on the event's own clock, on every page — including the morning the clocks
  go forward, when an event at 01:30 used to be shown at 02:30 (#777 part two). Whether an event has begun, and
  the public countdown, follow the event's own zone. Room bookings' "still to come" follows the organisation's
  clock, not the database server's (#783).
- Public + admin-managed views.
- Registrations' personal details are deleted the set number of days after the event ends — counted on the event's own clock, and never sooner than that many whole 24-hour days (#810).
- Events copied in from somebody else's calendar, with their own audience, choices, rules and approvals: see "Outside calendars" below (#514).
- Crews (#343), volunteer job board (#344), multi-day attendance grid (#345), segment broadcast (#119), registrations (#347) — per-event coordinator tools at `/calendar/event/{crews,jobs,attendance,broadcast}` + `/admin/calendar/registrations`.
- **Event Team Hub (#386 Phase 1)** — per-event staff/volunteer/organiser landing page at `/calendar/event/hub`, gathering the above tools plus a Resources list and a YouTube/Vimeo/Cloudflare Stream video grid. See the dedicated section below.
- **Clock readings are not stored through a moment** (#785) —
  `check_wall_clock_writes_not_moments.py` follows a posted value through
  `strtotime()`, a DateTime constructor, `createFromFormat()`, `mktime()` or
  `setTime()` to the column it is stored in, and fails when that column holds a
  clock reading. Tested by `tools/wall-clock-writes-selftest.py` (98 checks:
  one generated case per entry of every list the probe uses; plants covering
  every construct it follows and every write shape it reads, each measured to
  go red when that construct's handling is switched off; must-stay-green
  cases, refusal cases and list pins).

**Shipped (PR #137, closed #136):**
- Seven view modes — `/calendar?view=day|week|weekdays|weekend|month|year|list`.
- Day / Week / Weekdays / Weekend share an hour-timeline renderer parametrised by column count.
- Month view as a 7-column grid with up to 3 event pills per cell + "+ N more".
- Year planner as a 12-month-column wall planner (24-column grid; day-number + content sub-columns; weekend tints; multi-day event bands).
- Date navigation, view-switcher buttons, filter row.
- Last-used view persists in `localStorage`; admin sets `calendar.defaultView` (default `month`).
- Events colour-coded by `tblEventCategories.color` (regex-validated server-side).

**Shipped (PR #138):**
- Per-month strap-line text under each month name on the year planner (`tblCalendarMonthThemes`).
- `tblEventCategories.displayStyle` — `'background'` (default — tinted band) vs `'text'` (coloured text, no band) — matches how traditional planners flag Bank Holidays / Notable Days.
- Admin pages: `/calendar/manage/types` (colour + style picker) and `/calendar/manage/month-themes`.

**🔜 Open issues:**
- #97–#103: BookIT calendar-provider abstraction (7-PR series).

**Tables:** `tblEvents`, `tblEventCategories`, `tblEventTypes`, `tblEventSeries`, `tblEventThemes`, `tblRecurrenceRules`, `tblEventRSVPs`, `tblCalendarMonthThemes`
*(Two names were wrong here: `tblEventRecurrence` is really `tblRecurrenceRules`, and `tblEventRsvps` is `tblEventRSVPs` — capitals matter on a case-sensitive server. Corrected 29 October 2026. `tblRecurrenceRules` had never been written by anything until the repeating-events work later the same day; `calendar/export.php` had been reading it all along, which is why writing it made the calendar feed start collapsing a series into one repeating entry without that code changing.)*
**Settings:** `calendar.enabled`, `calendar.displayName`, `calendar.displayIcon`, `calendar.brandColor`, `calendar.defaultView`
*(`calendar.enablePublicView` and `calendar.allowRecurringEvents` were listed here and exist NOWHERE — not seeded, not read by any code. Removed 29 October 2026 rather than invented, because a settings list is read by somebody looking for a switch to turn.)*

---

### 🗓️📥 Outside calendars — `/admin/calendar/feeds` ✅ (#514, parts 1 to 10)

An organisation subscribes the portal to a calendar somebody else publishes (Google, Microsoft 365, any calendar file at a
web address). The portal copies the events in, and an administrator decides who sees each one and how much of it. The
administrators' guide is `/help/calendar-imports`. The technical record is DEV_NOTES.md, "Outside calendars (#514)".
Reached from Admin menu → Outside calendars and from the Admin dashboard, for whoever the page lets in, while the Calendar
app is on (#619).

**Adding and running a calendar**
- Pages: the list `/admin/calendar/feeds`, add or change one `…/feeds/edit`, one calendar's own page `…/feeds/view`. There is no
  Admin menu entry: they are reached from the note on Calendar, Manage Events, from the guide and the API keys page, or by their address.
  Administrators of the organisation only (global administrators of any, one organisation at a time).
- An address starting `webcal://` works (fetched as `https://`). Addresses that point inside a private network, and names that
  do not exist, are refused with one message. The address is never written to a log or printed by the job.
- Pause (hides every event of the calendar at once, keeps them), resume, refresh now (not within a minute of the last), delete
  (removes the calendar, its events and the answers people gave to them). Each calendar's page lists its last 20 refreshes in plain words.
- One scheduled job, `/cron/import-feeds?key=…`, every 15 minutes. Key: the `feeds.cron_token` setting. A refresh keeps 30 days back and 12 months
  ahead, reads repeating events, cancelled and moved dates and time zones (including Microsoft's names), and never removes anything on the
  strength of an incomplete download. One setting, `feeds.maxEventsPerFeed` (default 2,000, at most 10,000), raises how many dates one
  calendar may contribute. Attachments and images are never copied in.

**Who sees what**
- Four levels: Everyone (including signed-out visitors), Members of this organisation, Selected groups and people, and Only administrators
  (choices and rules only). A calendar has the first three. A choice or rule says how much people outside the calendar's own audience see: "Title, date and time only" (where its form starts) or
  "Full details", which shows everything the calendar gave. API keys get exactly what a signed-out visitor gets, and each calendar,
  choice or rule has a "Don't show via API" box. "Also show on the public website" (off by default, for Everyone only) controls the public door (the feeds and the script an organisation pastes into its own website, #493), the sitemap and, where a signed-out visitor sees the event in full, the search-engine markup on the event's page — but a calendar's or a rule's box does so only while the organisation is held to "one box per subscribed calendar"; under "one tick per event" (the default) only a choice about that event counts (#493, D-080, D-081).
- **Six kinds of list.** "Selected groups and people" can name small groups, leadership roles, roles, user groups, departments and named people
  (up to 50). The form shows each kind as its own group of tick boxes, with a line under Roles, User groups and Departments saying what the thing
  is and where it is managed. A role, group or department of another organisation lets nobody in. A retired user group or switched-off
  department cannot be freshly added; one already on a list stays, lets nobody in, and shows under "No longer in effect". One that has been
  deleted reads "… that no longer exists" and is removed at the next save.
- **Choices** for one date or every date of a repeating event, and **rules** (categories, title words and location, with exceptions), each with an
  optional first and last day. The most specific wins; several rules combine to the narrowest. A rule has a preview that writes nothing.
  An event the outside calendar marks private stays with administrators until a choice (never a rule) shows it, after a warning.
- Category matching: the outside calendar's category words are matched to the organisation's own categories.
- Imported events are read-only everywhere else in the portal, and an automatic check (`check_event_visibility.py`) keeps it so.
  One rule, `EventVisibility`, decides who sees an event in every page, download, feed, e-mail, push, widget and API.

**Approvals.** Showing an event to more people than its calendar's own setting waits for an administrator's approval; narrowing never
waits. Waiting dates are listed in the Approvals inbox ("Imported events waiting for approval") and on each calendar's own page, which works
when the Approvals app is switched off. Approve or decline one at a time or ticked in bulk, with a preview of what people would see. A change to the
title or category (or, at Full details, the description, location or link) asks again; a change of date or time alone does not. Later dates
of a repeating event follow an identical decided date.

**Administrators are told** (part 9): a card on the dashboard with the number; one e-mail a day on a day when something is waiting, listing each
waiting event's title and time (up to 20), from the first run of the calendar job at or after 07:00 on the organisation's own clock; and a push
notification when something newer starts waiting (a number only). Administrators only; "Approval requests" and "Imported events waiting for
approval" on the Notification preferences page switch them off. Nothing is held for quiet hours. The e-mail and the push need the calendar job.

**Not proved:** a real Google or Microsoft 365 calendar (every test calendar is hand-written), MariaDB, Apache, and the pull-request checks on GitHub. Codex has not reviewed it.

**Tables:** `tblExternalFeeds`, `tblExternalAudienceMembers`, `tblExternalEventTags`, `tblExternalCategoryMap`, `tblExternalFeedRuns`, `tblExternalEventChoices`, `tblExternalFeedRules`, `tblExternalRuleConditions`, `tblExternalEventApprovals`, `tblExternalApprovalNotices`; `tblEvents` gains the `import*` and `external*` columns
**Settings:** `feeds.cron_token`, `feeds.maxEventsPerFeed`
**Migrations:** 129 (the older importer), 204, 205, 206, 207, 218

---

### 🙏 Prayer Requests — `/prayer-requests/` ✅ (#129, #311)

Per-site prayer-request submission with moderation and anonymous public submission.

- Logged-in submissions with per-request visibility (leadership-only / congregation feed).
- "Display as Anonymous" toggle (moderators still see who submitted).
- Public anonymous route at `/prayer-requests/anonymous` (no login) — CSRF + CAPTCHA + RateLimiter; always pending, leadership-only.
- The anonymous form never links a request to an account, even for a signed-in member, and its activity records name nobody (`Logger::activityNamingNobody()`); it tells a signed-in member so, that the network address it keeps could be matched with their sign-ins, and how to have the request erased (#988, #1009).
- Lifecycle: pending → active → answered (optional praise/testimony note) → archived.
- Moderation queue at `/prayer-requests/manage`, with a per-row prayer-chain
  partner assign dropdown; full assign UI + private-note admin panel on
  `/prayer-requests/view`.
- **Prayer-chain partner assignment (#311, migration 148):** eligible
  partner = an active site member holding the `prayer_team` role
  (`Portal\Core\PrayerChain`). Manual assign from `manage`/`view` shows each
  partner's current OPEN-assignment count as a load-balancing hint. Opt-in
  round-robin **auto-assign** on submission (`prayer-requests.autoAssign`)
  picks the least-loaded eligible partner (ties → lowest userID) across
  `save.php`, `anonymous-save.php`, and `api/create.php`. Assignment
  (manual or auto) emails + SMS-pings the partner (respecting their
  verified-number + `prayer_assignment` category opt-in), gated by
  `prayer-requests.notifyOnAssign`.
- **`/account/my-prayer-list`:** the assigned partner's own view of their
  OPEN assignments (pending/active), with a "mark prayed for" action and a
  **private note** (`partnerNote`) only they (or an admin) can read/write —
  cleared automatically on reassignment to a different partner.
- Help page at `/help/prayer-requests`.

**Tables:** `tblPrayerRequests` (+ `partnerNote`, `partnerLastPrayedAt` — migration 148)
**Settings:** `prayerRequests.enabled`, `prayerRequests.allowAnonymous`, `prayerRequests.allowCongregationFeed`, `prayerRequests.requireModeration`, `prayerRequests.allowTestimony`, `prayer-requests.autoAssign`, `prayer-requests.notifyOnAssign`

---

### 🧾 Forms Builder — `/forms/` ✅ (#153)

Generic form designer — "we need a quick form" without a code change.
Admins build a form's fields, publish it internally and/or publicly, and
review/export the responses. Built as a reusable engine
(`Portal\Core\FormEngine`) so a future app (e.g. #302 mission-trips) can
create/render/validate/persist a form programmatically without any HTTP
involvement.

- **Field types (12):** Short text, Long text, Email, Phone, Number, Date,
  Time, Dropdown, Choose one (radio), Choose many (checkboxes), Single
  tick/consent, and a display-only Section heading. The registry
  (`FormEngine::FIELD_TYPES`) is a PHP whitelist, not a SQL ENUM — adding a
  type is a code change, never a migration; a type is never removed once
  shipped (historic response snapshots still reference it).
- **Injection safety (the whole point of `FormEngine`):** field configuration
  (`configJson`) is DATA, whitelist-copied by `sanitiseConfig()` on both
  read and write; a choice field (`select`/`radio`/`checkboxes`) submits as
  a bounds-checked INTEGER INDEX into its own sanitised options array — the
  stored value is the server-side option string at that index, never raw
  client text; the form field's HTML `name` is always `f_{fieldID}`, a
  server-controlled integer. Every SQL statement is a MySQLi prepared
  statement; every rendered value is `htmlspecialchars(…, ENT_QUOTES,
  'UTF-8')`'d at the echo point.
- **Responses are an immutable snapshot** — `answersJson` captures
  `{fieldKey: {label, type, value}}` at submission time, so editing or
  deleting a field afterwards can never corrupt or orphan a historical
  answer. CSV export reflects current fields by position/label, with any
  orphaned (since-deleted) field's answers appended as trailing columns
  keyed by their original `fieldKey` — nothing is silently dropped.
- **Internal fill (`/forms`, `/forms/fill`):** signed-in members of the site
  see published `internal`/`both` forms currently within their open window;
  an `allowMultiple = 0` form shows a "Submitted" badge instead of the fill
  link once answered.
- **Public fill (`/f/{token}`):** a Router special route (cloned from
  service-plans' `/os/{token}`), six-gate uniform-404 (token exists /
  audience public|both / published / open window / site
  `forms.allowPublic` / site `forms.enabled` — all scoped to the FORM's own
  site, never the request's ambient site). **Default OFF**
  (`forms.allowPublic = 'false'`) — an admin must opt a site in before the
  public/both audience options unlock on the builder. Public POST layers
  honeypot → CSRF → `Captcha::verify()` → `RateLimiter::isBlocked()`
  (fake-success on trip) → a 5-per-15-minute per-IP bucket. QR code + link
  shown on `/forms/manage`; "Rotate link" mints a fresh token, invalidating
  the old one immediately.
- **Admin-only** for all build/publish/responses/export surfaces (v1 — no
  separate "forms manager" role yet).
- **Responses (`/forms/responses`):** new/reviewed tabs, expandable answer
  detail, mark reviewed/new, delete, CSV export (`/forms/export`).
- Help page at `/help/forms`.

**GDPR:** an internal response is erased (hard delete, `submitterID` match)
alongside the rest of a member's data via `GdprEraser`, and included in
their `/account/data-export`. A public (anonymous) response carries no
`submitterID` — only `submitterIP` for abuse-tracing — so it sits outside
subject-linked erasure by design (same reasoning as Salvation's decision
cards); an admin can still delete any individual response by hand. Public
responses are kept indefinitely in v1 (`forms.responseRetentionDays` is a
seeded `'0'` stub for a future auto-purge cron — see DEV_NOTES).

**Tables:** `tblForms`, `tblFormFields`, `tblFormResponses`
**Settings:** `forms.enabled`, `forms.allowPublic`, `forms.responseRetentionDays`

---

### 📋 Attendance — `/attendance/` ✅

**Who may record, see and delete (10 November 2026; D-106, D-109, D-114).** Any active member of the
organisation, or an administrator, may record a NEW session; nobody from another organisation may. The
totals (reports page, the attendance spreadsheet, the month's headcount card) and each past session's
figures are seen only by administrators and holders of **"See the attendance totals"**
(`attendance.reports`, Admin → Roles; ships as the standard role Attendance Coordinator, held by nobody),
who alone may correct a recorded session. A session may be deleted by an administrator, a permission holder,
or the member who recorded it. Anybody else gets the same "page not found" as an address that does not exist.

Service-type-aware headcount tracker.

- **Sabbath School classes and service types nested to any depth (D-295, D-296, D-297).** Manage Types shows
  the tree and lets an administrator add, rename, re-order, move and switch off a type or class at any level,
  with a short code, an age group, an optional "count by who" split (children or class members, teachers or
  leaders, parents or helpers) and a choice of recording one session with a count for each class or a separate
  session for each class. The Record page draws a box for every class, adds them up as you type, warns when a
  class and its service on the same date may count people twice, and keeps every class on edit. The attendance
  API takes `classTypeID`, `who` and `replaceClassLines`. The list's Service Type filter walks the tree. Help:
  `/help/attendance`. Real-browser test of the form: `tools/attendance-record-browser-selftest.php`.

- **Denomination (D-294, D-295).** Admin, Settings, Denomination: an organisation of a church portal chooses Not specified, Seventh-day Adventist, Roman Catholic or Another church; each offer has its own tick box, previews, adds only what is missing. Three places listen: the Attendance Manage Types page (add missing Sabbath School classes), Service plans New (starting day and words follow a day of worship; unchanged when none is set) and Small groups New group (a template link). Help: `help/denomination`.
- **Attendance reports (D-296, D-297).** Any dates, grouped by month, week or service type, broken down by
  class or age group, with a second period to compare; hoverable charts you can switch between (bar, line,
  area, stacked, pie, doughnut); service types as a tree with subtotals and short codes; a spreadsheet of
  totals; a PDF report with charts drawn by the server; and ready-made and own report formats designed by
  administrators. Notes typed with a session are never included. Help: `/help/attendance`.

- **One row per person per event per day is now actually enforced (29 October 2026, migration 224).** It was not
  before: the rule covered `(eventID, userID, walkinName, dayDate)` and no row ever fills in both the member number
  and the walk-in name, so an empty value made the rule stand aside and it refused nothing. The "mark present"
  button writes with `INSERT IGNORE`, which leans entirely on that rule, so **a double-click or two coordinators
  left a second record where one was intended.** No figure shown to anybody was wrong — the grid keys its display
  by person and day and lists walk-ins with `SELECT DISTINCT`, so the surplus record was invisible; what it cost
  was a duplicated "who marked this" trail and a table that would mislead the first reader to count records rather
  than people. Erased members are deliberately exempt: their rows
  keep the attendance and lose the name, and collapsing them would delete the counts erasure exists to preserve.
- **One row per walk-in, however it was spelt (#655).** The database decides which spellings are the same
  walk-in (capitals and trailing spaces ignored, as it compares them), every day attended shows ticked and can be
  un-ticked, and a press acts on the stored name exactly.
- **Taking a walk-in off the register works (29 October 2026).** It did not before, and the gap was
  invisible: the grid draws a walk-in's cell exactly like a member's, the page says "click a cell to
  toggle", and the form really posted the removal — the handler just had no branch for it and
  redirected as though it had worked. So a mistyped walk-in name could never be removed. Migration
  224 would have made that permanent, since re-adding the corrected spelling is now a no-op.
- Sessions with date / time / event linkage / notes.
- Counts split by service type (hierarchical: e.g. Worship → Sabbath School → Adult).
- Filters by service type, date range; CSV export; trend reports.
- Bulk session templates (#74).
- Anonymous check-in counts (#525) — every check-in submitted at
  `/attend`, the no-sign-in page used for kiosks and QR codes, is now
  actually visible instead of sitting unread: a per-day breakdown on the
  event's own attendance page and the event hub, organisation totals and
  a per-month line on the attendance reports page, an
  administrators-only spreadsheet download, and a door figure on the
  livestream dashboard. An administrator can also push an event's
  anonymous headcount into a real attendance session by hand (never
  automatic). Who may see the figures — administrators only (the
  default), administrators plus that event's coordinators, or whoever
  the page itself already lets in — is a setting for the whole
  installation, changeable per organisation at
  `/admin/settings/attendance`. What is recorded about a check-in is the
  count, the source (own phone / kiosk / QR code), the time, and a
  scrambled sender address cleared after the organisation's retention
  period; a "browser description" column that nothing ever read was
  dropped by migration 201 (#530).

**Tables:** `tblAttendanceSessions`, `tblAttendanceCounts`, `tblAttendanceServiceTypes`, `tblAnonymousCheckins`, `tblAnonymousCheckinDays`
**Settings:** `attend.anonCounts.visibleTo`, `attend.detailRetentionDays` (`attend.reports.visibleTo` was deleted by migration 271)

---

### 💷 Expenses — `/expenses/` ✅

Full claim lifecycle with multi-approver, treasury, PDF, CSV.

- Receipts on a claim can be opened by anybody who may open the claim (#867); the claim's generated PDF is still listed by name only (#954). Every look at expense records is in the activity log with who looked, as numbers only (D-130); a look that showed no claim is not recorded (D-132).

- Submit (`/expenses/submit`) — claim with line items, receipt uploads, auto-attached PDF. Receipts: JPG,
  PNG, GIF, HEIC/HEIF (D-096), PDF, Word, Excel or CSV, up to 10 MB each (or the server's lower limit). A
  file that cannot be attached is named to the claimant with the reason and what to change, and the claim is
  still saved; files past the server's per-submission count are reported, unnamed (#649). The rules and words
  are in `ExpenseRules` (`whyReceiptRefused()`, `submittedMessage()`). The file chooser offers exactly
  these kinds (#871). A refused claim comes back filled in, except its receipts, and only to the person who
  typed it; a submission bigger than the server accepts says so, with both sizes (#870). A claim that fails
  to save leaves no PDF behind (#869).
- Approve (`/expenses/approve`) — multi-approver workflow with comments.
- **Download claims as a spreadsheet** — an **Export** button on the approvals page hands back a CSV of the
  claims the person may see (claim number, claimant, department, title, date, amount, status): **every claim**
  for an administrator, a global administrator or a **treasurer** (D-040), and **only the claims of their own
  departments** for a holder of the organisation-wide Approver role (#648, D-103). `ExpenseRules::mayExportClaims()`
  decides who gets the button and the file; `ExpenseRules::reachToSee()` decides which rows, applied inside the
  query. A department `isApprover` flag on its own is **not** enough (widening it, scoped, is #681). The address
  is `expenses/api/export`, an ordinary page route despite the folder; `api/expenses/export` is deliberately shut.
- **Who may open a claim (#648):** the claimant; a lead, approver or required approver of its department; a
  treasurer; an administrator. Anybody else — and anybody guessing a claim number — gets the same "not found" on
  every expense page (open, edit, save, delete, decide), so no claim number can be confirmed by trying it.
- Treasury (`/expenses/treasury`) — record reimbursement, payment reference. **A claim cannot be paid
  twice (#647):** the page holds the claim still and looks again before writing, so two treasurers at
  once — or one person clicking Save twice — produce one payment, one status change and one e-mail.
  The loser is told plainly that their reference was not saved.
- **Change a claim (`/expenses/edit`) — the claimant only, and only while NOBODY has decided on it (#651).**
  A **Change Claim** button appears on your own claim. The title, the department and the lines can all
  change; the total is always worked out again from the lines, never taken from the form. The moment any
  approver records a decision the button disappears and the form refuses — which is stricter than "still
  waiting", because a claim in a department needing several approvals stays waiting after the first one,
  and editing it then would leave an approval sitting against numbers nobody approved. Not an
  administrator, for the same reason as #545. It does not touch receipts. The rule is
  `Portal\Core\ExpenseRules::whyNotEditable()`, asked by the page and the handler and asked again
  inside the handler's row lock.
- **Nobody approves, rejects or pays their own claim (#545)** — a lead, a treasurer and an administrator are all refused; a claim does not wait for its own claimant; a person's own claims are left out of both lists. The rule is `Portal\Core\ExpenseRules`.
- Withdraw — the claimant can take back their own claim while it is still pending (a button on the claim's
  page; final; the claim, its receipts and any approvals already given are kept). Statuses: Pending, Approved,
  Rejected, Reimbursed, Withdrawn. Did not work until migration 211 (#73, #587).
- View (`/expenses/view`) — claim detail + audit trail.
- API endpoints: `/expenses/api/list`, `/expenses/api/export`.

**🔜 Open issues:** #40 (Payment integration prep — design phase).

**Tables:** `tblExpenseClaims`, `tblExpenseClaimItems`, `tblExpenseClaimFiles`, `tblExpenseClaimApprovals`, `tblExpenseClaimPayments`

> Four of the five names in this list were wrong until 28 October 2026 (`tblExpenseLines`, `tblExpenseAttachments`, `tblExpenseApprovals`, `tblExpenseStatuses` — none of which exists), and there is no statuses table at all: the status is a column on `tblExpenseClaims`. Checked against `web/_sql/full_schema.sql`. A search for a wrong table name finds nothing, and "nothing found" reads exactly like "nothing to fix".

---

### 👥 Leadership — `/leadership/` ✅

Roles + assignments + history.

- Hierarchical roles per site.
- Assign / unassign users; history preserved (#70 fix: no CASCADE wipe).
- Leadership transition workflow (#76).
- CSV export.

**Tables:** `tblLeadershipRoles`, `tblLeadershipAssignments`

---

### 📣 Announcements — `/announcements/` ✅ (#89)

Per-site text announcements (short-form notices with visibility windows). Distinct from the visual poster wall in the Noticeboard app.

- Manage / view / save / delete.
- Visibility windows (start + end dates).

**Tables:** `tblAnnouncements`

---

### 📌 Noticeboard — `/noticeboard/` ✅ (#360, #363)

Visual poster wall — pinboard of event posters. Distinct from the text-based Announcements app.

**Features:**
- Poster cards (image / video / Canva embed / text-only) with colour, aspect, and serif toggles
- Scheduling: see Schedules below (the original one-off and weekly choices remain)
- Notices are shown in date order; there is no control for arranging them by hand
- Each notice is added, changed or removed on its own: a change somebody else made first is never overwritten (the save is refused and says so), and removing asks first
- QR share panel — links to poster's deep-link URL, server-encoded via `Portal\Core\Qr` and pinned to the current host
- Site-admin gated writes; any authenticated user can view
- Posters on the public website (#493 P2a): a per-poster "Show on the public website" switch with optional first/last day, set on `/noticeboard/website` by whoever holds `website.publish` (D-077). Every poster starts off (migration 260); the board's own editor never puts one on, and deleting a poster takes it off. One rule, `PublicWebsite::posterWhere()`, decides which posters are on the website
- Posters on the public website are also given to the organisation's own website through the public door's `posters.json` (#493 P4a), once the organisation has turned its door on (Admin → Public website)
- Foyer screen (#493 P2b, D-086): `/noticeboard/foyer?token=<secret>` plays the posters full-screen with no sign-in; the link (one per organisation, `tblNoticeboardFoyer`, migration 261) is made, replaced and shown with its QR code on `/noticeboard/foyer/setup`. Public posters only, unless the installation permits a choice (`noticeboard.foyer.permitted`) and the organisation's global administrator chose every poster (`noticeboard.foyer.shows`). `NoticeboardFoyer` is the one place for all of it
- **Separate manage section and several boards (#1257).** `/noticeboard/manage` (capability `noticeboard.manage`, shipped with no role, plus the board's own managers): pin and reorder, show-from and show-until days, shared out, fallback, draft, remove after a confirm page, categories, and for administrators make, rename, archive and restore boards and choose managers. An organisation has a default board; others may be members-only, for chosen roles, or on the public door. A combined board shows notices other boards chose to share.
- **Colours per board** (heading, text, accent), refused under 3:1 contrast and needing a tick between 3:1 and 4.5:1.
- **Share link and QR**: a public notice shares a public link and QR (a public notice page on the door, `notice/{n}`); a members-only notice shares its members' link. A board can be put on its own website or foyer screen (a share page gives the lines to paste and the board's own foyer link).
- **Schedules**: once, repeating (daily, weekly, fortnightly, monthly, yearly) or a run of days, with end time and all-day; a one-off whose day has passed ends by itself (kept in the manage list); fallback notices show only while a board has nothing else live; times follow the organisation's time setting; soonest date first. Full-schedule page `/noticeboard/schedule`.
- **Video links**: YouTube and Vimeo links (picture on the wall, privacy-enhanced or Vimeo player when opened, no autoplay; foyer and door show the picture only), alongside uploaded pictures and videos.
- **Send an event to a noticeboard** (D-278): the notice follows the event and cannot be edited on the board; who may send is a setting capped by the installation; a board can carry events of chosen categories by itself.
- **Members suggest notices** where the organisation allows it; managers approve or send back with a note; a picture stays private until approved. **Opt-in alerts**: a pop-up for each new notice and a weekly e-mail round-up, per board.
- **Counts**: daily totals of how often each notice is looked at (opened, public page, QR scan, event link, calendar file, PDF); no person is recorded; managers see rough figures; deleted after 13 months.
- **Undo, search and calendar**: "Removed. Undo" and a 30-day "Recently removed" list; search box and Today / This week chips with day badges; a details strip on the opened notice; "Add to calendar" (portal's own calendar file) and a one-page PDF for dated notices; notice pages print on one A4 page.
- **Draft, preview, picture description, details**: save as draft (managers only), live preview, "Describe the picture", longer details; "Discard this notice?" question; accepted types and sizes shown, with drop and paste.
- **Pictures cleaned**: uploaded pictures lose hidden details and are shrunk to 2000 pixels (a few kinds, such as animated GIFs or unreadable files, are stored as sent); the original is kept privately and deleted if the uploader is erased.
- **Keyboard and screen reader**: cards are one Tab stop with arrow keys; layers trap focus and give it back; states and results are announced. **Welsh** for the board's own words (first translation, not yet read by a Welsh speaker); a notice's own words, dates and the server's messages stay as written.
- **Video details for managers** (D-283, D-284): before approving a suggested video file, a manager sees where and when it was filmed, the phone and its length; a located (or unreadable) video needs a tick; a "View this place on a map" link (OpenStreetMap) loads nothing until clicked and is left out where maps are not allowed.
- **On the Dashboard**: "Coming up on the noticeboard" shows the next three dated notices.
- Real media upload pipeline (#363) — finfo-sniffed, size-capped (`noticeboard.upload.maxBytes`, default 15 MB), server-generated filename; served back through `/noticeboard/media?f=<file>` only to people the notice's board is shown to, judged on every fetch (`NoticeboardMedia::mayServe()`, D-285); a manager can switch on a share link for one notice's picture or video (`&token=`, a new link each time it is switched on, off at any time), and a foyer screen carries its own token. Every answer is `private, no-store`, so pictures are downloaded again on each visit. Limits: the link opens one notice's file only and is stored as plain text so it can be copied again; a restore brings back links switched off after the snapshot; a removed notice older than 30 days is 404 even to an administrator. Uploads never attached to a notice are cleared after 24 hours, and a removed notice's uploads after 30 days.

**Tables:** `tblNoticeboardPosters`, `tblNoticeboardUploads`, `tblNoticeboardFoyer`, `tblNoticeboards`, `tblNoticeboardManagers`, `tblNoticeboardCategories`, `tblNoticeboardAudienceRoles`, `tblNoticeboardAggregateSources`, `tblNoticeboardAlerts`, `tblNoticeboardCounts`

**Routes / API:**
- `GET  /noticeboard`             — board page (authed)
- `GET  /noticeboard/media`       — poster media bytes, by token (PUBLIC, no auth — #363)
- `GET/POST /noticeboard/website`  — which posters are on the public website (authed; changes need `website.publish`)
- `GET  /api/noticeboard/list`    — poster feed (authed)
- `POST /api/noticeboard/save`    — add, change or remove one notice (site-admin, CSRF, organisation-scoped, refused with 409 if it changed meanwhile)
- `POST /api/noticeboard/upload`  — media upload (site-admin, CSRF, finfo MIME allowlist — #363)
- `GET  /api/noticeboard/qr`      — QR PNG/SVG (authed, host-pinned)
- `GET  /noticeboard/manage`, `/noticeboard/schedule`, `/noticeboard/ics`, `/noticeboard/pdf` — manage section, full-schedule page, a notice's calendar file and PDF (authed); the door serves `notice/{n}`, `notice/{n}/calendar.ics` and `notice.pdf`
- `POST /api/noticeboard/count`   — anonymous daily view totals

**Phase 1 limitations:**
- Whole-set replace on save — last-writer-wins if two admins edit simultaneously
- Google Fonts blocked by CSP → typography degrades to system-font stack

---

### 📁 Documents — `/documents/` ✅ (#90)

File library with categories.

- Upload / download / delete; uploads land under `_uploads/`.
- **An upload is recorded only when every byte of it reached disk** (#720,
  3 November 2026). The API's base64 branch compared the wrong thing, so a part-written document got a
  row and was offered for download; a part-written file is now removed and nothing is recorded.
  Not covered: nothing exercises this endpoint over HTTP at all, so that is proved from the code and
  not by behaviour (#725), and whether `move_uploaded_file()` can report success after a partial write
  is not established either way (#726).
- Category management.
- **Linked files (D-253, D-254).** An administrator, or anybody holding the `documents.link` permission (Document Linker role, granted to nobody by default), connects their own OneDrive or Google Drive (Admin, Integrations, Linked
  files, switched off by default) and links a file instead of uploading one. Only the address and titles are kept; the
  portal asks the company how the file is shared and warns (with a tick box) unless anybody with the link can open it.
  Not tried against the real companies yet; SharePoint libraries outside a person's own OneDrive are not reachable.

**Tables:** `tblDocuments`, `tblDocCategories`, `tblDocumentLinks`, `tblFileLinkAccount`
*(Named `tblDocumentCategories` here until 29 October 2026; the table is `tblDocCategories`.)*

---

### ✅ Tasks — `/tasks/` ✅ (#96)

Reminder / task system.

- Per-user assigned tasks with due dates.
- Complete / dismiss actions.

**Tables:** `tblTasks`
*(There is no `tblTaskReminders`: a reminder is the `reminderDate` and `reminderSent` columns of `tblTasks`. Corrected 29 October 2026.)*

---

### 👥 Small Groups — `/small-groups/` ✅ (#150)

- Meeting places (#809): each place — the usual one, and the members' homes a group takes turns in — names its host, and its map is shown only with that host's own agreement (D-120, D-123, D-124); a place that is nobody's home may be marked so and then shows a map with no host (D-128); members may add their own home (D-125); a recorded meeting says where it was held; members see the next planned meeting (D-127). Only the named host can change who the host is.

Groups/classes register — Sabbath School classes, home groups, Bible
studies. New installable app, opt-in (`small-groups.enabled` defaults
`'0'`).

- Groups directory + per-group detail page; leader/co-leader/member roster
  with optional self-service join requests (pending → approve/decline) and
  a last-active-leader guard on remove/demote/leave.
- Per-meeting roll (`tblSmallGroupMeetingAttendance`, presence-row model
  mirroring `tblEventAttendance`) with an ADDITIVE headcount push into the
  existing Attendance app via a group's linked `tblAttendanceServiceTypes`
  row — several groups can share one service type/session, each
  contributing its own labelled headcount line; zero changes to
  Attendance's own schema/code.
- Meeting location reuses the #456 shared location partials
  (`portal_location_input`/`portal_location_display`) byte-identical to
  migration 180's `tblVenues` shape, plus a `locationVisibility` gate
  (leaders/members/site, default members — no public tier, since groups
  often meet in a member's home).
- `Portal\Core\SmallGroups` is the tenant-safety choke-point and the
  stable contract #304 (group messaging) and #321 (watch-party rooms) are
  expected to consume — `groupID` scope anchor, `status='active'`
  membership predicate, `isLeader()` leader gate. The denormalised
  `siteID` on member/meeting rows is written only after confirming an
  active `tblUserSites` row for the group's site — cross-site membership
  is structurally impossible.
- New `groups_coordinator` role — manages every group at a site without
  needing to be admin.
- Attendance report + CSV export (roster and per-member attendance %).
- **v1 is adults-only**: membership rows are portal users only, no named
  child rows anywhere — the Kids app's `tblKidProfiles` remains the sole
  place child identity lives.
- GDPR lockstep: `GdprEraser::catalogue()` (6 entries), `data-export.php`
  (4 blocks), and an `offboarding/do.php` step ending a leaver's
  memberships.

**Tables:** `tblSmallGroups`, `tblSmallGroupMembers`, `tblSmallGroupMeetings`, `tblSmallGroupMeetingAttendance` (migration 183)

---

### ✅🔏 Approvals — `/approvals/` ✅ (#443)

Generic inbox for the Workflow Execution Engine (`Portal\Core\Workflow`,
`web/_core/Workflow.php`) — migration 034 shipped four workflow tables +
an `/admin/workflows` definition CRUD, but nothing ran an instance until
this. See DEV_NOTES.md → "Workflow Execution Engine + Generic Approvals
Inbox (#443)" for the full state-machine writeup.

- **"Awaiting your decision"** — every active instance the viewer is
  eligible to act on (role/user/group match on the current step's
  assignee), admins see all + a Mine/All toggle. Approve / Reject /
  Comment-only, one CSRF'd POST per row — `Workflow::act()` re-checks
  authorisation independently of what the page shows.
- **History** — last 50 completed/cancelled instances with an expandable
  full decision timeline.
- **Atomic, authorised, tenant-scoped transitions** — `FOR UPDATE` row
  lock + `affected_rows === 1` guarded claim UPDATE; a foreign
  (cross-site) instanceID is indistinguishable from a missing one; a
  stale posted stepID is refused (`stale_step`).
- **Timeout escalation, never silent auto-act** — `cron/workflow-
  timeouts.php` (hourly, token-gated) escalates an overdue step (notify +
  keep waiting) unless that step explicitly sets `autoAction=approve|
  reject`.
- **Reference consumer wired:** Announcements publish approval, behind
  per-site `workflows.announcements.enabled` (default OFF — manual
  publish is byte-for-byte unchanged until a site opts in). Final
  approval flips `tblAnnouncements.isPublished` inside the SAME
  transaction as the approval claim.
- **Admin CRUD completion** at `/admin/workflows` — per-step delete
  (`admin/workflows/step-delete.php`), an `isActive` toggle, and an
  `autoAction` selector on the Add Step row (all missing from the
  original #94 CRUD).
- **Imported events waiting for approval (#514)** have their own section in the inbox, `#imports`, for administrators of the organisation
  only: dates copied in from an outside calendar that a rule or a choice would show to more people than the calendar's own setting. They
  are not workflow items; they are decided with Approve and Decline (one at a time or ticked in bulk) through `admin/calendar/feeds/approvals/act`,
  which still works when the Approvals app is switched off. See "Outside calendars".
- The seeded `expense_approval` definition (migration 034) stays
  intentionally dormant — Expenses has its own independent, department-
  scoped multi-approver system; the generic engine never drives it.

**Tables:** `tblWorkflows`, `tblWorkflowSteps`, `tblWorkflowInstances`,
`tblWorkflowActions` (all from migration 034; four additive columns + one
index + one enum value from migration 174)
**Settings:** `approvals.enabled`, `approvals.displayName`,
`approvals.displayIcon`, `workflows.enabled`, `workflows.notify_email`,
`workflows.admin_override`, `workflows.cron_token`,
`workflows.announcements.enabled`

---

### 🛰️ API — `/api/` 🟡

Read-only JSON list endpoints over `Portal\Core\ApiRouter`.

- `/api/attendance/list`
- `/api/announcements/list`
- `/api/users/list`
- `/api/events/list`, `/api/events/detail`
- `/api/calendar/hub-resources`, `/api/calendar/hub-videos` — Event Team Hub read endpoints, scope `eventhub:read` (#387). A signed-in person is answered only for an event they may see (#534) and only when they are on the event's own team (12 October 2026); they follow the Calendar app's switch (#478)

**Gaps:** #95 was closed as "REST API expansion — CRUD for all modules" but only list endpoints exist. Full CRUD would still be additional work.

**The description is now checked against the code (#641, 30 October 2026).** `tools/audit-checks/check_api_spec_matches_code.py` is a hard gate, with `tools/api-spec-check-selftest.py` as the test of that check. It found 17 reachable endpoints absent from `_core/api-spec.json` — the whole of live chat, the service-plan display and its controls, guided tours, livestream pings, venue availability, push sign-up, noticeboard uploads, hymn search and stocktake scanning — all now described, along with the two user write endpoints whose legacy address the file had denied. **Both now done (30 October 2026).** `web/_core/api-spec.schema.json` is executed by `tools/audit-checks/check_api_spec_schema.py` as a hard gate, with a dependency-free validator because no JSON Schema library exists on the development machine. The 286 properties and 42 query parameters that had no description now explain themselves (of 503 and 67 in all), written from the handlers — which is how the pence-versus-pounds split, the limits that quietly shorten rather than refuse, and the two whole-state fields got written down. `tools/api-spec-check-selftest.py` plants 26 faults across both checks.

---

### ⚙️ Settings — `/settings/` ✅

Generic admin settings editor.

- Auto-grouped by dot-notation prefix.
- Sensitive values encrypted at rest (libsodium XSalsa20+Poly1305).
- Site-scoped + global-default behaviour.
- A setting that has a page of its own shows where it is changed, instead of Edit/Delete buttons the save would refuse (#845).

**Tables:** `tblSettings`

---

### 📖 Help Centre — `/help/` ✅

In-app documentation per app.

| Page | Covers |
| --- | --- |
| `/help/getting-started` | Login, navigation, theme cycle, CB-safe palette, per-site branding |
| `/help/expenses` | Submit, statuses, receipts, withdrawal |
| `/help/approvals` | For approvers |
| `/help/treasury` | For treasury staff |
| `/help/admin` | Settings, user roles, site branding, captcha config |
| `/help/translations` | Language + i18n |
| `/help/prayer-requests` | Prayer requests lifecycle, anonymous route, moderation |
| `/help/forms` | Field types, building/publishing a form, the public link, responses/CSV export, privacy |
| `/help/faq` | Common questions |

---

### 🌐 Site switcher — `/site/` ✅

Multi-site handler. Switches `Site::id()` for the current session.

---

### ⛅ Offline — `/offline/` ✅

PWA offline fallback page.

---

### 🛠️ Installer ✅

Runs by itself the first time the portal's address is opened, when no database login exists yet. It loads none of
the portal. Made for somebody with only a hosting panel (#499, #500).

- **Installation package (#499):** built by `tools/package/build.sh`, guarded by `tools/package/check-package.py`.
  Installing and upgrading from the zip with only a hosting panel's file manager is written up in
  `docs/INSTALL.md` (shipped as `INSTALL.md`) and was proved by doing it on MySQL 8.0.36 and 8.4.11 (13 October
  2026), not yet on a real hosting panel or under Apache. A package carries no `.channel` file; the installer
  writes the installation's own. The portal closes for an upgrade only while a database upgrade is waiting, and
  finishes the upgrade by itself once every file in the package has arrived: safety copy, database changes, new
  version, open again. A global administrator gets a reason and one button if it cannot (#1248, D-303). The
  workflow that builds a package (`package.yml`) IS in the repository — see the deployment section below
  for what it does and for the `PACKAGE_PUBLISH_ENABLED` switch that decides whether anything is published.
  This sentence said it was "proposed only and is not in the repository" until 27 October 2026.
- **Ownership code first.** A code written into `_auth_keys/install-code.php`, which only somebody who can open the
  hosting's files can read. Nothing else is shown or acted on without it. Ten wrong tries write a new code. Asked
  for again at the finish.
- **Refuses on two signs that the website is pointed at the wrong folder:** opened directly, or reached at an
  address that has the web folder's name in it.
- **Checks**, each with what to do when it fails: PHP 8.4, the four PHP extensions, the database scripts, the
  private folders, the web folder's `.htaccess`. Says which copy of the portal this is and how that was decided.
- **Kind of organisation** (the product name), **database** (tested before any table is built; created if it is
  missing and the user may), **tables**.
- **A database that is not empty**: names it, says what it holds (an interrupted installation, a finished portal that is
  level with, behind or ahead of the files, or another program's tables), shows how many accounts it holds, and offers
  "wipe" behind a typed confirmation; "carry on" only for an interrupted installation; "connect these files and keep
  everything" for a finished portal, with a global administrator's password (#1187, D-234).
  The choice is held for that one database; the build page says in amber when a wipe is coming.
- **First administrator**, saved all or nothing — **the same 12-character password rules as the rest of the portal
  (#132)**, with the strength meter.
- **Web addresses**: the portal's own address and the support e-mail address.
- **Finish**: makes `_uploads` and `_backups`; writes the "refuse everything" file into the three private folders;
  writes the key file, or keeps the one that is there; saves the addresses; writes the database login; locks itself.
- **Last page, shown once**: the address used in e-mails, which copy this is, to back up the key file with the
  database, which private folders refuse requests, what to do next.
- A session lost part way asks for the code again; the database details are then typed again, and what was built
  is kept.
- Test: `tools/installer-selftest.php`.

### 🎨 UI / Design system ✅ (Phase 11)

- Linear-style indigo design tokens (`#5e6ad2`).
- `color-mix()` derivations with hex fallbacks (Chrome <111 / Safari <16.2 / Firefox <113).
- Three theme modes: light / dark / auto via `prefers-color-scheme`.
- CB-safe palette toggle (Wong, Nature Methods 2011).
- Dyslexia-friendly reading-mode toggle (#46) — British Dyslexia Association style guide: clean system sans-serif (no web font fetched, CSP-safe), wider letter/word spacing, taller line height, left-aligned body text. Opt-in, persisted per-browser (`portal-read`), applied pre-paint by the header FOUC script. Sits beside the theme + CB toggles in the nav.
- Per-site `Site::branding()` overrides `--portal-primary` and friends via inline style on `<html>`.
- "Powered by WebMS Intra" attribution rule (Site::usesCustomBranding).
- `<meta name="generator" content="WebMS Intra">` alongside footer attribution.
- **Anchor colour now bound to `--portal-link` → `--bs-link-color` in both themes (#135)** — fixes browser-default blue leaking through in dark mode.

### 🔒 Security

| Item | Status |
| --- | --- |
| MySQLi prepared statements throughout | ✅ |
| CSRF rotation after sensitive actions | ✅ |
| Sensitive settings encrypted at rest (libsodium) | ✅ |
| RS256 JWT verification with JWKS (MS365) | ✅ |
| Session cookies: `HttpOnly`, `Secure`, `SameSite=Lax` | ✅ |
| SRI integrity hashes on CDN resources (each compared with the real file by `tools/cdn-sri-selftest.php`) | ✅ |
| Security headers (CSP, X-Frame-Options, Referrer-Policy, Permissions-Policy, X-Content-Type-Options) | ✅ |
| Password policy hardened (min 12, independent complexity, max length, full-flow validation) | ✅ (#132) |
| Multi-provider Captcha with admin priority | ✅ (#130) |
| Debug mode refused in production (logged, exception traces don't leak) | ✅ (#54) |
| Sign-in limit: 5 failed tries from one address, or 10 for one account, in 15 minutes | ✅ (#52, #580) |
| Signed commits enforced | 🔜 (#106) |
| Prod secrets behind GitHub Environment + reviewer gate | 🔜 (#105) |
| Privacy / GDPR helpers | 🔜 (#47) |
| 2FA TOTP available | ✅ (#92) |

### 📍 Location & maps (#456) ✅ (foundation + PII/GDPR)

Full address + geocoordinates + what3words platform layer, shared as a
cross-repo data-format CONTRACT with ProjectBookIT/ProjectEPass (identical
column shapes, canonical `location` JSON wire object, what3words canonical
form) — but each repo is fully standalone: **no runtime dependency on
another repo, ever**.

- `Portal\Core\GeoLocation` — address normalise/format (mirrors
  `Venues::saveVenue()`'s rules exactly), DECIMAL(10,7) coordinate
  validation/coarsening, what3words canonicalisation (`word.word.word`,
  no leading `///`, Unicode-aware), map link-outs (Directions / OSM /
  `///w3w`), and the `toLocationObject()`/`fromLocationObject()` wire
  serializer. Pure value/service class — zero network.
- `Portal\Core\What3Words` — v3 API client (`convertTo3wa`,
  `convertToCoordinates`, server-proxied `autosuggest`, `testConnection`).
  Key passed as a query-string param, never logged. Default OFF
  (`w3w.enabled`) — the flag gates ONLY the API; the `///word.word.word`
  input field is always present as a manual-entry fallback.
- `Portal\Core\Geocoder` — Google primary → OpenStreetMap Nominatim
  fallback, forward + reverse. Nominatim policy compliance built in:
  descriptive User-Agent, ≤1 request/second throttle (persisted
  `geo.nominatim.lastCallAt`), and a `tblGeocodeCache` result cache (an
  address geocodes once, ever). `geo.autoGeocode` default OFF; a manual
  "Look up coordinates" action always works regardless.
- Interactive map: Leaflet 1.9.4 from `cdn.jsdelivr.net` with SRI (hashes
  independently re-derived from the npm registry tarball and matched
  exactly — see DEV_NOTES for the verification method + upgrade
  procedure). Inline SVG marker icon (no external icon assets needed —
  keeps `img-src` limited to the OSM tile host). Tiles via the existing
  per-page `$cspImgExtra` CSP hook, set only on pages that will render a
  map with coordinates present.
- Three new shared partials (`web/_core/partials/` — first in the
  codebase): `location-display.php` (label + address + link row + map),
  `location-input.php` (address/coords/W3W fields, configurable field
  names for legacy columns, optional lookup button + W3W autosuggest),
  `location-map-assets.php` (the Leaflet tags + one nonce'd init script,
  included once per map-bearing page).
- Admin pages: `/admin/integrations/what3words`,
  `/admin/integrations/geocoding` (both with a "Test connection" action),
  `/admin/settings/organisation` (the organisation's address, nine `org.*`
  settings — the `portal.sabbath.location_lat/lng` precedent). **Each
  organisation holds its own address, map position, what3words address and
  support e-mail (#677, migration 231), and any administrator of it may set
  them.** Until 30 October 2026 all ten were written installation-wide, so one
  organisation's address was every organisation's. The support e-mail falls back
  to the installation's where an organisation has set **no row of its own** —
  so clearing the box means "use the installation's", not "show none", and an
  e-mail carries a Support link whenever either level has one. (An e-mail sent
  by a scheduled job used to carry the wrong organisation's — fixed 1 November
  2026, #683: `Mailer::send()` and `sendTemplated()` take `options['siteId']`,
  and the only live instance was the **giving statement**, because a reminder
  body is already HTML and so never reaches the branded footer at all.) The one setting still shared is the portal's own web
  address (`site.url`), which decides where every e-mailed link points — a
  global administrator only, and a request that tries to set it without being
  one is refused with the reason.
- Two session-authed AJAX proxies (`/geo/w3w-suggest`, `/geo/lookup`) —
  deliberately outside `api/*` so the browser never sees either API key.
- **Wired into (Chunk A, non-PII):** Venues (structured address +
  coords/W3W + interactive map on the detail page), Events (existing
  `locationGeoLat/locationGeoLng/locationW3W` columns now validated on
  save with a W3W dual-mode verify/fill, JSON-LD `geo`, interactive map on
  the event page, canonical `location` object additively emitted by the
  events REST API's create/update/list/detail — kept alongside the legacy
  `locationName` field for backward compatibility), Event occurrence
  overrides (hand-entered `overrideGeoLat/overrideGeoLng/overrideW3W`,
  `NULL` = inherit the parent event), Resources, Asset Locations.
- **Chunk B — member PII + GDPR lockstep** (migration 181, `tblUsers`
  ONLY: `latitude`/`longitude`/`what3words` + a dedicated
  `visibilityCoords` ENUM tier, default `'private'`, INDEPENDENT of the
  existing `visibilityAddress` — sharing address text never implies
  consent to show a map pin). Deliberately NO `geocodedAt`/`geocodeSource`
  on `tblUsers` — a member's own coordinates are NEVER auto-geocoded, only
  hand-entered or set via their own explicit "Look up coordinates" click.
  Capture on the owner edit surface (`directory/me.php`); display
  (`directory/profile.php`) gates coords through a SEPARATE
  `$can($u['visibilityCoords'])` check stricter than the address text: the
  owner/admin sees full precision + the exact what3words, any other
  permitted viewer sees coordinates coarsened to 3dp (~110m) with an
  "Approximate location" badge and the what3words value suppressed
  entirely (a 3m-precise W3W square cannot be meaningfully coarsened). The
  pre-existing `$can()` "team tier behaves as private" quirk is inherited
  verbatim. GDPR lockstep shipped in the SAME PR as the schema: the export
  (`/account/data-export`) gained a `giftAidDeclarations` block (closed a
  pre-existing gap — Gift Aid address PII was never exported at all); the
  self-service delete path (`delete-confirm.php`) now also nulls
  `displayAddress`/`displayPhone` (a separate pre-existing miss) plus the
  four new columns; the admin erasure catalogue (`GdprEraser::
  catalogue()`) extended to null the three PII coordinate/W3W columns.
  GiftAid/Salvation reuse the shared input partial in TEXT-ONLY mode (no
  coordinates, no new columns, no new erasure surface). Kids/Care/
  Visitors remain permanently excluded (safeguarding apps, no consent
  mechanism) — verified by a diff-level grep, zero references.
- Migration 180 (Chunk A): `latitude/longitude/what3words/geocodedAt/
  geocodeSource` on `tblVenues`/`tblResource`/`tblAssetLocations`;
  `overrideGeoLat/overrideGeoLng/overrideW3W` on
  `tblEventOccurrenceOverrides`; new `tblGeocodeCache`; 14 settings seeds
  (all default OFF/empty); 10 route seeds. Migration 181 (Chunk B): four
  columns on `tblUsers` only, no settings/route seeds. A fresh upgrade is
  a full no-op until an admin opts in / a member sets their own coords.

### 🌍 Multi-site (Phase 10) ✅

- Umbrella → sites → users with 4-tier permission hierarchy (Umbrella / Site Root / Site Admin / Legacy).
- How organisations are told apart, set by a global administrator on Admin → Organisations (#502): by sign-in
  session, or by each organisation's own address. Both are built and tested. "First part of the address" exists
  but cannot be chosen yet (#536).
- A person with several organisations chooses one after signing in (`/site/choose`) and can switch later; a person
  with one is put straight into it.
- An organisation's time zone is set on Admin → Sites (Edit) and nowhere else (#604). Admin → Health has a
  "Time zones" line that says how many organisations and events have no zone the portal knows.
- **Links stay inside the organisation (#536, both parts).** Part 2 landed in commit `0a87383`: the app
  pages themselves were swept, and the list of places still to do
  (`tools/audit-checks/site_aware_addresses_pending.txt`) has held nothing since 13 October 2026. The
  first-part mode itself is still deliberately switched off (`Site::FIRST_PART_MODE_READY` is `false`).
  Part 1 was: Where organisations are told apart by the first
  part of the address, the menu, page header, footer, error pages, "closed for maintenance" page, sign-in
  redirects (Microsoft and Google included), sign-out page and the portal's own script files all keep that part.
  A "come back to" address after sign-in cannot lead to another organisation or another site. The app pages
  themselves are part 2; until then this way stays marked "not ready" on the set-up page.
- **Only an organisation's own members get in (#511):** one gate before every page refuses a signed-in person who
  is not a member of the organisation the address opens, in every way of telling organisations apart. A global
  administrator is let in everywhere. Still open in #511: coordinator grants across organisations, and the older
  portal-wide administrator flag.
- Erasure, giving records (#941, #927): a kept row cleared by an abandoned run is worked out again on the next run and tied to that run's request; Request erasure and My data say whether a record keeps your account number (My data as what WOULD happen); the Gift Aid claim file never names a donor "[Deleted User]".
- Currency: one per organisation (`org.currency`), suggested from the country, changeable; every money record
  keeps its own (`Currency::OWN_TABLES`, `CHILD_TABLES`); totals per currency; unrecorded amounts can be labelled.
- Expenses: a line may be quoted in another currency, with the converted amount from the claimant's statement.
- My data and Data Export: a "Records that carry your name as the person who
  made them" list (pastoral visits, care cases opened, DBS checks recorded,
  children checked in and out): kind, day and organisation only (#929, D-142).
  Records in organisations the member cannot open here are counted (D-151).
- Full data copy: includes the member's own DBS checks (`dbsChecksAboutYou`, #1012; never who recorded them,
  D-154); My data shows a kind of record that could not be read as "could not be read", never as none.
- Calendar list view: ordered by real start time across time zones, page by page (#1024).
- My volunteering: soonest thirty by real start time; a day of grace on each event's own clock (#1025).
- Rota reminders and the birthday digest follow each organisation's own date and hour (#1028).
- Send log: a Google send lost on the network, or one that could not start, now leaves its line (#1043).
- Expenses: amounts on a claim are figures only, at most two decimals and at most
  99,999,999.99; quantities are whole numbers; a refused figure is named with the line
  it is on (#1013).
- Giving: the HMRC claim file has one row per gift however many declarations cover it;
  statements show a Gift Aid eligible figure for gifts in pounds only (#999).
- Admin, Settings, Organisation: "The whole installation" card (global administrators) — the installation's country and
  currency, which organisations set to "Same as the installation" follow (#967, #991).
- My account, Outside services: a Save from a page opened before a change made elsewhere leaves that change in place
  and says so (#815).
- Roles: D-093 (only a global administrator hands out "Set up the public website") is judged again inside the save (#866).
- Event dates are limited to 1 January 1900 – 31 December of the later of 2200 and fifty years from now;
  every way of adding or changing an event says so plainly when a date falls outside (#1045).
- Expenses: "Open a claim's generated PDF from its page (newest version only; every look recorded) — #954".
- Backup and restore: "A restore keeps this month's translation figures at the higher of now and the
  snapshot, so a monthly translation limit cannot be spent twice — #801".
- An asset deleted by somebody else while a change to it was being saved is never changed; the
  change is refused as for any deleted asset (#1031, #1047). A loan of a deleted asset can be
  declined or cancelled, not approved or checked out, and the page says so.
- Tasks: reminder times are on the organisation's own clock; an impossible reminder date is refused
  with a message; the Tasks page shows its save/refusal messages; a recurring task's next reminder
  keeps the same time on the clock.
- Erasure request for an e-mail address (whether or not it also belongs to an account): the name and address on
  event suggestions made without signing in, every prayer request sent through the anonymous form with that address
  (name, address, network address, the sender's own words and any prayer partner's note emptied; the request kept),
  the pre-#963 activity records quoting the address (address replaced with "[erased]"; network address, browser,
  request and session details emptied), and the approval e-mail (one still waiting deleted; in the record of one sent,
  including one recorded under no organisation, the address replaced with "[erased]" and any error message emptied,
  the record kept), at the filing organisation only, after a required tick and note on how the person was checked
  (#964, #1009; D-140, D-148 to D-150, D-176). A member's own account erasure does not reach a request they sent
  through the anonymous form; only this request does.
- Erasure, accounts (#977): an account erased on request shows on Admin → Users as "Erased on request, cannot be changed" and cannot be edited, switched back on, placed into an organisation, added to one or offboarded.
- No country is built in (#942, D-133): the installer asks for the installation's country (suggested from the browser's time zone, sending nothing), and each organisation chooses its own on Admin, Settings, Organisation. Every installer answer sends a strict Content Security Policy.
- Duty Roster: upcoming duties are listed by the organisation's own date (#987). The assets API changes only the fields it was sent; a change made by somebody else at the same time is kept (#1001).
- Newsletter / notification preferences: "The newsletter choice is saved only from a form that showed
  it, for the same organisation (#875)."
- Calendar suggestions: "A visitor's event name and name are stored on one line, with
  order-reversing characters removed (#972, #1020)."
- Mail: "A plain message is told from HTML by real HTML elements only (`Mailer::looksLikeHtml()`,
  #971), and plain-text senders say so; event broadcasts carry the organisation's footer."
- Address look-ups: Fresh, cached and both providers' answers are built in one
place (`Geocoder::answer()`) and must be a real position; the cache is kept per country
(#1034, #1035). Test: `tools/geocoder-selftest.php`.
- Typed money boxes take figures only and are read exactly, never through a float (#1004, D-152). The bank-statement and
  asset imports read a file's own format: thousands commas, the code, and the organisation's own symbol sign (D-153,
  D-165, D-177).
- Poster videos and recordings stream with byte ranges (seekable, and playable in Safari).
- Settings: each row an administrator cannot change shows why (portal-wide, public website, or
  an unusual name) instead of an Edit button (#1021).
- Asset Tracker: updates refuse an asset deleted in the meantime — API 404, edit page message
  (#1031); the asset list shows confirmation and error messages.
- Discipleship Pathways — automatic step completion: only for people who still
  belong to the organisation (#824).
- Offline support — the offline page retries by itself every minute (#865).
- Admin pages that save for the whole installation show the installation's values, and say (by setting name only) when the organisation you are in uses its own (#943).
- Per-site `tblSites.primaryColor` + `tblSites.faviconPath` drive branding.

### 🚦 Release channels and hosting (#499, #500) ✅

- The channel (live, beta, alpha, dev) comes from the `PORTAL_ENV` setting, else a `.channel` file beside `_core`, else
  one of three known web folder names (`public_html`, `public_html_beta`, `public_html_dev`). An installation that says
  nothing is treated as live, with errors hidden. The admin dashboard tells an administrator when the channel was not
  written down.
- The web folder may have any name.
- Health check (`/health`): also answers while the portal is closed for an upgrade, and reports how the channel was
  decided (`channelSource`).
- API documentation (`/api-docs/`) is reachable (it was a fatal error on every installation); behind the staff gate on a
  pre-release copy. For signed-in administrators only, and its description `/openapi.json` for administrators and API key holders (D-215, #1131).

### 🔐 Secret settings (#597, #497) ✅

- Settings: secret settings are stored encrypted and never shown; the page
  says "Set", "Not set" or "Set, but needs entering again", and names every
  secret in that last state so it can be entered again (#597).
- Start-up decrypts secret settings for everything that uses them (#497).
- Upgrade encrypts secrets an older version stored as readable text, and says
  which, by name (#497).
- Bot check: when its keys cannot be read, sign-in and password reset go on
  without it and every other protected form is refused and says so, the
  visitor form and live chat included; administrators are told on Admin,
  Captcha, the health page, the Settings page and in the error log (#497).
- Health page: a "Stored secrets" check, which also names a key file that is
  missing, empty or short.
- Error log: a scheduled job's token is cut out of the address recorded with
  an error, and out of what is sent to the outside error service.

### 🔗 The portal's own web address (#500) ✅

- **The portal's own web address** (#500) — set at Admin → Settings → Organisation, "Web addresses" (global administrators), or in one press from the Admin dashboard's notice ("Use this address") while it is not set. Used for every link in an e-mail. The dashboard shows a notice while it is not set or not usable, and another when it is not the address the page was reached at. The same card holds the support e-mail address shown on Help → Getting Support.

### 🌐 Internationalisation (Phase 8) ✅

- `I18n` framework, translations under `web/_lang/{xx}.php`.
- RTL support.
- Per-user language preference.
- Date/time format settings (#69).

- Activity-log descriptions carry numbers and fixed words, not a person's name, e-mail address, network address or own
  words (#933). Kept readable on purpose: the name typed in a failed sign-in (D-137), the name of an adult refused
  when collecting a child, an organisation's own labels (D-138) and its support e-mail address.
- The activity log keeps a fingerprint, not the sign-in identifier (#622). A record used to store the session
  identifier — which IS the sign-in cookie, so anyone reading the table, a backup or a pre-upgrade snapshot held
  working sign-ins — beside a copy of everything in the session, which held two-step backup codes and some
  authenticator keys in readable text. A record now keeps a one-way fingerprint and six named facts about the
  session, and nothing else. Older records are cleaned in pieces from the Upgrade page; that clean-up is not part
  of the upgrade gate and never closes the portal. `tools/audit-checks/check_session_id_not_stored.py` fails if
  either thing starts coming back.
- Buttons and controls that did nothing, because the browser refused the script behind them (#625). Every page
  carries a rule saying which scripts may run, and 97 scripts and element handlers across 63 files did not carry
  the one-off number that rule requires — so the browser refused them silently, the page looked finished and the
  control did nothing. Element handlers (`onclick`, `onchange`) are replaced by two shared attributes read by
  `assets/js/portal-actions.js`. A page that writes more than once without reloading is also handed the
  replacement anti-forgery token, because accepting one replaces it — without that, such a page worked exactly
  once and was then silently refused.
- Erasure reaches every activity record a person has (#626). Each record names its person in its own column: the
  portal fills it from the session when the caller names nobody, so the one rule an erasure uses covers every record
  of somebody signed in as themselves. (Not a record made at a shared kiosk: see the note in DEV_NOTES.)
  The record of what happened, when and under which organisation is kept; the account number, the visitor's
  address, the browser's name, the request's headers, the session's fingerprint and the session details go.
  Records written before the fix are brought into line by the activity-log cleaner (migration 221), or cleared
  outright where the person has already been erased. A person's own data download and the "filter by person" list
  work properly for the first time as a result.

### 🚀 CI/CD ✅

- 3-branch SFTP deploy (alpha / beta / main) via `lftp`, SSH-key with password fallback.
- `--delete` mirror on shared dirs (`core/`, `vendor/`, `sql/`, …) — see [DEV_NOTES.md → Troubleshooting](DEV_NOTES.md#troubleshooting) for survival rules.
- `dry_run` `workflow_dispatch` input on `deploy.yml` for preview-mode deploys (#107 — mostly done; residual: server-side `--delete` deletion-log/audit monitor).
- `gitleaks` CLI for secret scanning (free MIT binary, not the licensed action).
- Repo config audit workflow (#108).
- `version-bump.yml`, `changelog.yml`, `auto-merge-alpha.yml`.
- Installation zips and releases made by themselves (#499, #1166; D-225):
  `package.yml` builds and checks one on every merge into `alpha`, `beta`,
  `release-candidate` or `main` and publishes it as a GitHub Release (a
  pre-release except on `main`) with plain-English notes from
  `RELEASE-NOTES.md`; one zip serves installing and upgrading. A tag pushed by
  hand publishes nothing. Publishing stays off until a repository variable
  switches it on, and none of this has yet run on GitHub. In the portal,
  Admin, Release Notes shows the same plain-English notes and the installed
  version, with the developer change log as a second view (#1168). Until `package.yml`
  is on `main`, an `alpha` pull request that GitHub auto-merges produces no
  build.
- Most self-tests run on every pull request (`portal-selftests.yml`,
  `mail-selftests.yml`, `calendar-selftests.yml`). `portal-selftests.yml` and
  `mail-selftests.yml` run their database checks against both MySQL 8.0.36 and
  8.4.11; **`calendar-selftests.yml` is pinned to 8.0.36 only, with no matrix**
  (this line claimed both for all three until 27 October 2026). Two run only when a pull request touches the files they
  are about: the backup tests (`backup-selftest.yml`) and the migration harness
  (`e2e-migrations.yml`). A few self-tests and seven of the checks in
  `tools/audit-checks/` still run nowhere automatically — tracked as #637, so this
  is "most", not "every".
- The Psalm job is gone: it analysed nothing and still reported success, which
  looks exactly like a pass. `php -l` on every file remains the hard gate.

### 🧱 Stack baseline

- PHP 8.5 (backward compatible with 8.4), MySQL 8 on DreamHost shared hosting
  (which MySQL 8 is unconfirmed — see #475), Apache + mod_rewrite.
- Bootstrap 5.3.3, Font Awesome 6.5.1.
- dompdf 3.1.5 (fetched at deploy time by `tools/download-dompdf.sh`).
- Microsoft Graph for email + OAuth (SendAs from a shared mailbox).
- Google Workspace ready (config slots present).
- CloudFlare Turnstile preferred for captcha.

---

## Migrations on disk

`web/_sql/` contains numbered migrations 000-043. `full_schema.sql` is kept in sync so fresh installs are wired up out of the box.

Latest additions:

| # | What |
| --- | --- |
| 039 | Prayer Requests (#129) |
| 040 | Multi-provider Captcha (#130) |
| 041 | Password policy hardening (#132) |
| 042 | Calendar `defaultView` setting (#137) |
| 043 | Calendar category colour + displayStyle, month themes (#138) |

---

## Added 17 December 2026

Microsoft Teams meetings on events; emergency shutdown (button or `.offline` file); "Coming soon" apps; padlocks on locked settings; animated and light/dark/colour-blind logos in three shapes; roles from Microsoft and Google sign-in groups with step-by-step guides; role and venue suggestion boxes and Advanced-settings tabs; chat alerts to Teams, Slack and Google Chat; document links to SharePoint, OneDrive and Google Drive; directory sync from Microsoft Entra or Google Workspace (by hand, and nightly as a scheduled job, with a waiting time before a switch-off and a stop at a large change); API documentation as its own app for designated people; ten everyday-user help guides and administrator guides. Chat alerts also post urgent texts and rota changes, and retry failed posts. A Mailercloud newsletter list can be kept in step with the members who ticked the newsletter choice (address only; off until switched on).


## In-flight PR stack

| PR | Title | Status |
| --- | --- | --- |
| #137 | Calendar seven view modes (closed #136) | ✅ Merged |
| #138 | Calendar month themes + category display-style (stacked on #137) | ✅ Merged |

When these merge, the 🛠️ markers above flip to ✅ without further edits to this file — language is already written in the past tense.

---

## Added in 1.7.0

- Expenses: add a forgotten receipt while the claim is undecided; "claim received" e-mail to the claimant (on by default, each member can switch it off).
- Events: the exact map pin is published only for places marked public (signed-in members still see it on the event page); events API field `locationNotAHome`.
- Equipment: one open loan per item; one-level kits enforced on every way of setting a parent.
- Two-step verification: each authenticator code works once; it can be switched off without a password (recent sign-in plus a current code).
- People who return come back without whole-portal administrator rights, whichever way they are switched back on.
- Small groups: a switched-off host's home is hidden, not deleted.
- Retention: saved translations of deleted or changed text are cleared nightly; stopped erasure runs are pointed out.
- Repeating tasks remember their day of the month; completion is safe to press twice.
- Web addresses card: shared support e-mail address (global administrators).
- Profile photos: a member's own, with a choice of who sees it.
- Announcements: optional "Also e-mail members when this goes live" (sent once; members can opt out).
- A whole repeating series can be put on the public website in one go.
- History of settings changes: filter by setting; a History link beside each setting; secrets never shown; installation-wide changes visible to global administrators only.
- Safeguarding pages name who opened a care case, recorded a DBS check and checked each child in and out; "Collected today" list.

## Tracked but not started

| Issue | Scope |
| --- | --- |
| #127 | WordPress Multisite integration — design + phased implementation (3–4 weeks) |
| #97–#103 | BookIT calendar-provider abstraction (7-PR series) |
| #47 | Privacy & GDPR compliance helpers |
| #40 | Payment integration prep |
| #106 | Enforce signed commits |
| #105 | Prod secrets behind GitHub Environment + reviewer gate |
| #107 | SFTP `--delete` operational documentation — mostly done (dry-run + docs shipped via PR #134); residual: server-side deletion-log/audit monitor |
| #299 | Giving polish — account-updater webhook for recurring giving (sub-features 1-3 — two-person offering count, pledge campaigns, bank reconciliation — all shipped, see "Giving" section above) |

---

## Waves 3 / 4 / 5 — install-on-demand apps (2026-06)

All apps default `enabled = 0` and toggle per-site via `/admin/apps`. Every app
ships with a `_core/apps/{slug}.php` config that AppRegistry auto-discovers,
a `_core/{Slug}.php` helper class, a numbered SQL migration, and route +
setting seeds.

### Wave 3 (#283) — PR landed 2026-06-02

| App | Issue | Migration | Status |
|---|---|---|---|
| Reading Plans (Bible-in-a-year, chronological, streak counter) — **the two seeded plans have NO DAYS, and there is no admin screen to add any:** nothing in `web/` ever writes `tblReadingPlanDay`, so every day shows "No reading content defined" and `plan.php` tells the member an admin can populate the table, which is only possible in raw SQL. The check-off and streak half does work. Ships switched off | #265 | 084 | 🟡 |
| What a shared link looks like: description, canonical address, Open Graph and Twitter tags on every page, written by the one shared `_core/templates/head-meta.php`; canonical and `og:url` deliberately omitted until an administrator sets the portal's address, because the fallback is a host name the visitor chose; `og:image` only where the brand has a raster picture (#656) | #569 | — | ✅ |
| Pre-push check: `.githooks/pre-push` runs `php -l` on the PHP being pushed and every `tools/audit-checks/` script (~8s), turned on per clone by `tools/install-git-hooks.sh`. Does NOT run the self-tests or the migration harness, and `--no-verify` skips it | #569 | — | ✅ |
| QR generator + CueRCode adapter slot (`Portal\Core\Qr` is the one place a picture is made; readable at every size 1-40 and level L/M/Q/H since #623, when the format marks were found written back to front and every picture the portal had drawn was unreadable) | #275, #623 | 085 | ✅ (CueRCode hash empty pending its public API) |
| Invite-based onboarding (SHA-256 hashed tokens, public acceptance route) | #239 | 086 | ✅ |
| One-click offboarding (7-step atomic revocation + 7-day rehire window). Switching an account off, offboarding it or erasing it ends its open sessions on the person's next request (12 October 2026). **Since #569 it really erases:** choosing "Erase their personal details" files an audited erasure request through `GdprEraser`, and `offboarding.erasureMode` decides whether it waits on Admin, Erasure requests (`on_request`, the default) or is carried out by the daily sweep once the undo window has passed (`after_undo_window`). Neither erases at the moment of offboarding, because a rehire would have nothing to restore; immediate erasure is #663. Bringing somebody back cancels a request still waiting. The form offers TWO options, not three: the portal performs one kind of erasure, so "anonymise" and "delete" could never have differed | #240, #569 | 087, 226 | ✅ |
| Global Model Number check character pair (GS1 General Specifications 7.9.5) on asset identifiers — was a stub that told the user so until #569; proved against the published examples including GS1's own `95212349521234` → `R9` by `tools/asset-identifier-selftest.php` | #569 | — | ✅ |
| Notification preferences: seven switches REMOVED in #569 because nothing that sends anything ever read them (weekly digest, new-device security alerts, RSVP confirmations, expense status updates, approver nudges, new announcements, prayer moderation) — each goes back WITH its sender, never before (#662). **"Event reminders" now stops the reminder e-mails (#666, 1 November 2026)** — the day-before and one-hour ones; the day-of summary goes to coordinators and administrators and is not filtered by it. It used to be saved and read by NOTHING at all; the companion push has always had its own separate switch, "Service reminders". The page carried a standing notice saying the e-mails were not filtered by it; both the notice and the fault are gone. Since #667 both this page and the `/account` card save through `NotifyPrefs::merge()`, which changes only the switches the submitting page shows and keeps every other choice | #569, #667 | — | 🟡 |
| Sermon notes shown on a recording, with an unpublished draft visible only to its author and administrators; the podcast feed's address shown on the recordings admin page (it was only ever created in code, so nobody could subscribe) | #569 | — | ✅ |

### Wave 4 (#284) — PR landed 2026-06-02

| App | Issue | Migration | Status |
|---|---|---|---|
| Resources (room/asset booking with overlap conflict detection) | #263 | 088 | ✅ |
| Service Plans (run-sheet builder, printable; live runtime + confidence monitor + operator→monitor messaging, #300) | #262 | 089 | ✅ |
| Livestream (YouTube/Vimeo/Twitch/Facebook embed + countdown; a schedule slot's time zone starts on the organisation's own and must be one the portal knows, #782) | #273, #782 | 090, 273 | ✅ |
| Recordings (RSS podcast feed + HTTP Range streaming + FULLTEXT search) | #264 | 091 | ✅ |
| Zoom (OAuth, webhook HMAC) — meetings are created and removed from the event page's "Online meeting" card (administrator or the event's coordinator), which also shows signed-in members who can see the event the join link | #274 | 092 | ✅ |
| Microsoft Teams meetings for events — each person connects their OWN Microsoft account (My Account, Microsoft Teams) and the meeting is made in it; reuses the "Sign in with Microsoft" app; admin page is a step-by-step Entra guide plus who has connected. Not tested against a real Microsoft tenant | — | 344 | 🟡 |
| Newsletter (composer with auto-pulled content blocks) | #269 | 093 | ✅ |
| ↳ **Click counting (#620, migration 268):** a counted link carries a random token for an address recorded with that newsletter when it is sent, and the counter forwards only to that address; anything else gets "this link is no longer valid". Links from newsletters sent before #620 stop working. Click counting ships switched off. | #620 | 268 | ✅ |
| ↳ **Only the portal's own mailer is implemented.** `newsletter.provider` accepts `mailermatt` and `mailchimp`, but there is no adapter behind either: both fall back to the internal mailer, so newsletters still go out. No admin page offers them — reaching that state means typing the value into the general Settings editor — and since 29 October 2026 the Newsletter page SAYS so when it happens. | #269 | 093 | ⚠️ slot empty |
| Giving (tithe log, Gift Aid digital declaration, HMRC schedule CSV, year-end PDF; online give-online checkout added later, see "PayPal payment adapter" section below; treasurer bulk year-end statements added later, see "Giving — Bulk year-end statements" section below) | #266 | 094 | ✅ |
| SMS (Twilio + MessageBird + SigV4-signed AWS SNS; verification + per-category opt-in + Sabbath quiet hours, on each organisation's own clock unless a zone is named (#782), with sunset at the typed place or each organisation's own map position, and the fixed times where neither is known or the sun does not set (#935): a text that is not a critical alert or an emergency notice is held and sent by `/cron/mail-queue` when they end, or recorded as not sent once its use-by moment has passed, #610) | #272, #610 | 095, 219 | ✅ |
| Projects (public fundraising page, pledge thermometer, captcha-gated anonymous pledges; member "Pay now" pledge checkout added later, see "PayPal payment adapter" section below) | #267 | 096 | ✅ |
| Payments (Stripe Checkout + PayPal Orders v2 + v1 HMAC/verified webhooks + refund; side-effects into Giving/Projects — PayPal + online checkout UI added later, see "PayPal payment adapter" section below) | #268 | 097 | ✅ |

### Wave 5 (#285) — PR landed 2026-06-03

| Item | Issue | Migration | Status |
|---|---|---|---|
| Transcription (Whisper / AssemblyAI / local; FULLTEXT search; click-to-timestamp). **Reachable since 29 October 2026 (#276, migration 229).** A Transcribe button on the recording's page queues it; an administrator presses "Process next" on Admin, Transcription to send it. Says on the button that the audio goes to an outside company that charges for it. The same recording cannot be sent twice while it is with them, a run the server cuts short can be sent again after two hours, and a monthly budget caps the spend — the installation's figure is the most any organisation may spend (#668). One organisation at a time throughout. **Nothing drains the queue on its own** (#672). **The local route runs only whisper.cpp's `whisper-cli` with a model file you name, leaves no temporary copy of a transcript behind, and is changed only on Admin, Transcription (#1172)** | #276 | 098, 229 | 🟢 |
| Translation of published content (Anthropic / OpenAI / Google / DeepL / LibreTranslate; cached per piece and language) | #278, #485 | 099, 248 | ✅ |
| ↳ **Reachable since 4 November 2026** (#485, the owner's decision D-049). A member who has switched it on for their own account gets a **Translate** button on an announcement, a project's description and an update posted against a project; the original stays on the page and the translation appears below it. Three things to know. **A prayer request is deliberately NOT translatable** — it is a member's own words and usually about a third person who cannot agree to them being sent to another company (D-049); `Portal\Core\ContentTranslation` holds that allow-list and the reason. **The words are read from the database**, never from the request: the old handler took them from `$_POST` and was rewritten rather than re-routed (#761). **It still ships switched off** (`translation.enabled` = `0`), and every first translation of a piece is paid for, with a monthly limit the installation caps (D-013). Interface translation (`I18n` / `t()`) is a separate system. | #485, #761 | 248 | ✅ |
| ↳ **Two monthly limits per organisation (#762, D-059, migration 254)**: money as each company reports it, and the NUMBER of requests sent (`translation.monthCallCap`, default 1,000) — so LibreTranslate, which reports no cost, is limited too. Both are counted in `tblTranslationUsage` at the moment a request is made; the installation's figure caps an organisation's (D-013); the admin page says which limit is stopping translation. | #762 | 254 | ✅ |
| ↳ **A translation is kept only while the original's words are unchanged (#799, migration 256)**: each cached copy carries a SHA-256 fingerprint of the words it was made from; an edited piece is translated again on the next request, counted against both monthly limits, and the new translation replaces the old one. At a limit an edited piece is refused rather than shown the old words. | #799 | 256 | ✅ |
| ↳ **Follows its own app switch (#792, D-075)**: switched off in Admin → Apps (or by an organisation's own `translation.enabled` row), the endpoint is refused by the router, the Translate button is not drawn, the Translation admin page shows "Translation is disabled", and the member's own Translation page stays open with a notice so permission can always be withdrawn. `ContentTranslation::isSwitchedOn()` is the one question. Ships off. | #792 | — | ✅ |
| **A member's chosen interface language** — **fixed 5 November 2026 (#763, migration 251).** A member could choose their language, the choice was stored, and nothing applied it: the portal worked out the language during start-up, before the member's session existed, so the two answers that live in the session were skipped on every request. The only way to choose one — `?lang=cy` on the end of an address — ran in the same place, so it stored nothing either, and was the only thing that had ever written `tblUsers.locale`. Every account therefore held the word "en" the database puts there when an account is made, not a choice; migration 251 empties those and the column now starts empty, so an account with nothing stored keeps following the browser's own language request (D-060). **The globe menu in the top bar starts working** — it has been on every page since March 2026 and had never done anything, because it stored its choice where no session existed; one click now sets a member's language for good, on every device. A language control is also on the account page, with a "Follow my browser" option so a choice can be undone (D-062). **And the Translate button starts really translating, and charging**, for a member whose browser asks for a language other than English, because it reads the same column and falls back to the browser when nothing is stored (D-063) — bounded, because translation ships off and each member must switch it on themselves. | #763 | 251 | ✅ |
| AI Assist (Anthropic / OpenAI / ollama; editable prompt templates; cap + daily limit + audit) — **NOT reachable. The same shape #485 used to have (now fixed), so #485's package is the worked example of how to close it — and its lesson applies here too: making such a handler reachable is the act that makes its faults live, so read it before re-routing anything.** The engine and the admin pages work, but its only caller sits at `_apps/api/ai-improve.php`, a path `ApiRouter` can never load, its old address was deleted as dead by migration 158, and no page or script calls it. There is no AI control on any form | #277 | 100 | 🔴 |
| GDPR Article 17 erasure engine (19-table catalogue, sealed audit chain, 1-month SLA queue) | #235 | 101 | ✅ |
| ↳ Since 11 October 2026 the engine reads the written list of personal data (count the tables from `web/_core/personal-data-catalogue.php`, not from this line). An erasure keeps other people's records and takes only the erased person's number off them: visitors, salvation cards, tasks, rota slots, follow-up notes, payments, files. **Since #703 (D-016, D-110 to D-113) the records a worker MADE keep their name and number**: pastoral visits, DBS checks recorded, care cases opened, children checked in or out. My data, Request erasure and Delete my account say plainly which records keep a person's name or number, on purpose or as a history, and work out each giver's gifts with the erasure's own rules. It clears the person's photo and biography. A request stuck at "processing" can be put back from Admin, Erasure requests. | #510, #535 | 208 | ✅ |
| ↳ "Delete my account" (`/account/delete`) files an erasure request for an administrator to carry out; typing the phrase is the confirmation, so no email is sent. It no longer empties the account on the spot. "Request data erasure" (`/account/erasure-request`) confirms by an emailed link, and an administrator can confirm on the person's behalf from Admin, Erasure requests when that email never arrived. | — | — | ✅ |
| ↳ Every "who did it" column the test can find is cleared, including a table's second one (#492) and three the database does not link to an account; so is the key to the person's private calendar feed. An accepted invitation is deleted with its person. Not reached: an approval step given to one named person (pinned in the test; needs a decision), names typed as free text, and an already-open session, which is not ended. | #492 | 208 | ⚠️ three gaps, named |
| ↳ **An erasure can reach a row through its PARENT table** (#709, 2 November 2026). A pastoral visit's note describes the person being cared for, but the only account numbers on the row are the two workers who dealt with it — so the note is emptied through `tblCareCase.personUserID` instead. It is the only instruction that works this way. **A visit on somebody else's case keeps its note**, even one the erased person made themselves and even on a case they opened: that note is the other person's record. The visit keeps its date, its kind, its follow-up and its case; only the note and the erased person's own name go. `GdprEraser::whyParentMatchUnusable()` refuses a parent column that says who ACTED rather than who the row is ABOUT, which is the one rule that stops real harm. The order is guarded twice, because the parent's own step empties the column the look-up uses and running it afterwards would find nothing and say "nothing held for this person". The run-time guard tells "changed earlier in this run" (an ordering mistake) from "changed by an earlier run" (the link is gone for good); in the second case it allows the step only where it had already answered while the link was intact, and otherwise **fails and says the rows must be checked by hand**, because running the request again will not reach them. Not covered: the live path through the step with a real refusal — the audit line it writes, and what an administrator sees afterwards (a request in that state can now be FINISHED, though: see #710 below). | #709 | — | ✅ |
| ↳ **A request whose only remaining work is work done by hand can be finished** (#710, 3 November 2026). The refusal above is permanent and correct, but `closeRequest()` ran only when nothing failed, so such a request could never be closed and could not be cancelled either. **Dealt with by hand**, on Admin, Erasure requests, runs the request one final time and closes it ONLY IF every failure of that run is one no further run can fix; anything else is refused with the numbers and nothing is recorded. It cannot close a request nobody has acted on, there is no force-close, and there is no free-text box — a description of what somebody did to a safeguarding note would put that note's content into the audit trail, which is never erased. The trail records who and when by account number, and leaves the number out when the request is the administrator's own. Cancelling is still refused, because earlier steps have already changed records. | #710 | — | ✅ |
| ↳ **A person's own words about themselves are emptied** (#715, migration 240, the owner's decision of 3 November 2026). A prayer request's subject and body, a prayer partner's note about them, and a pastoral case's summary — which is somebody else's description of the person's circumstances, and sat beside visit notes #709 already emptied. The rows stay: the request still shows one was made and answered, the case still shows who opened it and when. Three columns had to be made nullable, because a `NOT NULL` column cannot be emptied and the failure is quiet — the request would still have closed as completed with the words in place. **Kept on purpose**, because the words are about the organisation rather than the person: a presenter's name typed in by hand, a licence seat's device name and label, a small group's meeting notes, and the fault log (which expires on its own timer). **Not reached:** a salvation card's prayer request (nothing on the card says whose it is) and a room booking's purpose and decline reason (the booking names the person as somebody who ACTED, and emptying text on that basis would wipe a third party's record — #723). A case-by-case review step for a data-controller role is #724. | #715 | 240 | ✅ |
| ↳ **A room booking's stated reason is emptied too** (#723, 3 November 2026). The booker's stated reason for wanting the room goes on erasure; the booker's own `notes` are KEPT by the owner's decision of 3 November, and `declineReason` is named by the instruction but nothing writes it, so what actually goes is `purpose`; the booking keeps its times, resource and status, because the room's history belongs to the organisation. The classification was the fault, not the guard: `bookedByID` was in both `LINK_COLUMNS` and `ACTOR_COLUMNS`, and a booking is made BY the person it is about. **`approvedByID` stays an actor column** — emptying text on an approver's number would wipe the purpose of every booking they ever approved. | #723 | — | ✅ |
| ↳ **Three more erasure decisions, all the owner's of 3 November 2026** (#492). **An equipment loan:** the item, the dates and the organisation's note are kept; the borrower's account link, the name recorded for them and the contact details typed on to the loan are all removed — because the borrower is who the record is about, the same reasoning as the room booking above. A loan somebody **else** borrowed, which the erased person only approved or asked for, **keeps that borrower's details**. **An event registration** is deleted when it is the person's own and kept when they only typed it in for somebody else, so erasing a volunteer no longer removes a child's registration; the form now asks a signed-in person which it is, with neither answer pre-selected. **An expense claim** keeps its claimant **deliberately**, because HMRC requires the financial record for six years — the erasure still tries and the database refuses, and what stops the claim naming anybody is that the account itself is emptied. | #492 | 246 | ✅ |
| ↳ **A snapshot is taken at one moment, and the page says when it was not** (#581, #472). The tables used to be read one after another, so a snapshot could hold one row from before a change and another from after it — a database that never existed, which restores without complaint until a row points at a parent the snapshot does not contain. The read is now one consistent transaction, and `DbBackup::consistentReadVerdict()` records **yes, no, or cannot tell** in the manifest and on the page: three answers, because "the server said nothing" and "we could not find out" are different facts. **Nothing is refused over it** — the fault already shows itself when a restore refuses a row, and refusing in advance would turn "may not go back" into "cannot be tried" at the one moment somebody is recovering. **And a schedule nobody set up no longer looks like one that is running:** the frequency ships as "daily", so every new installation showed "Every day" while nothing called the job. Actual calls are recorded in a **file, not a settings row**, because a settings row travels backwards on a restore and would claim the scheduler works on a server where it has stopped. | #581, #472 | — | ✅ |
| ↳ **A part-written statement an interrupted run left behind is reached, and swept** (#721, 3 November 2026). Since #711 a PDF is written under a temporary name and renamed, so a killed process can leave `statement-7-2026.pdf.part-…` — holding the donor's name, home address and every gift. The eraser's glob now reaches it the moment a request runs, and the nightly job removes strays older than an hour. The glob is the half with a privacy consequence; the sweep only stops them accumulating. | #721 | — | ✅ |
| ↳ **Free text an automatic rule cannot decide about now gets a human decision** (#724, 3 November 2026). Seven columns hold text whose answer depends on the request in front of you — "Jane's laptop" on a licence seat is somebody's name, "spare projector" on the next row is not. A person holding the new **Data Controller** role opens `/admin/erasure-requests/review` and chooses, line by line: empty it, or keep it. **A request cannot be completed while one is undecided**, and pressing Execute then changes nothing at all. The decisions table holds no text — which row, which answer, who and when — and the decider's own number is left out when they are the person being erased. The page says how many lines are held and how many it is showing; it shows one organisation's rows and labels the lines whose table records no organisation, so a request for somebody in more than one organisation needs each organisation's own Data Controller. `Portal\Core\ErasureReview` is the one place the list and the decisions live, read from the personal-data catalogue rather than a second list. | #724 | 241, 242 | ✅ |
| ↳ **An optional ceiling on giving-record retention** (#687): an installation's global administrator, or an organisation for itself, may cap how many years a donor's name is kept — **opt-in and off by default**, because the figure is a statutory retention period and forcing it DOWN could make a customer destroy records their own law requires them to keep. `GivingRetention::capInForce()` asks `SettingLimit`, and **0 means no ceiling, which makes 0 the LARGEST value** (#668's zero trap). A figure above the ceiling is refused with the reason, and a ceiling below a figure an organisation has already chosen is refused **naming the organisations** — the two gates that make it a real cap rather than #668's "a save-time cap is not a cap". A figure already above it is KEPT, not shortened, and the page says so. Set on the giving-records page, never the general settings editor | #687 | 234 | ✅ |
| ↳ **Giving records keep a donor's name for a set time** (roll-out package A2b). On erasure, gifts with a tax declaration, receipt or statement (or every gift, if the organisation chooses) keep the donor's name and home address, held in `tblGivingKeptDonors`; every other gift and counted envelope loses the name at once (an envelope in a count not yet closed, whose gift will be a kept one, keeps its giver). Each organisation sets its country, the number of years, its financial year end and a hold at Admin, Giving records (`/admin/settings/giving-records`). The portal suggests a figure from researched data for 211 countries, never fewer than 6 years, and 10 as a flagged placeholder where it has none; every figure is a suggestion, not legal advice. Nothing is cleared before an administrator confirms the figure, while a hold is on, or before the donor's account has been emptied; a request whose run has already removed or changed anything cannot be cancelled, only run again. Every `giving.retention.` setting is changed only on that page; the general settings editor refuses them all. When the keep-until date has passed, the retention job removes the name, address, link and kept statement files together and adds a line to the erasure's audit trail. Not reached: a gift that names its donor only by a typed name; and nothing is cleared while the scheduled job is switched off and nobody runs it by hand. | #574 | 209 | ✅ |
| Photos (4-tier visibility, moderation queue, EXIF-aware GD re-encode for non-privileged downloads) | #236 | 102 | ✅ |
| ↳ **Albums shared with volunteers are for volunteers now (#756, 4 November 2026)** — **this changes who can see existing photos.** The volunteer tier was a gate that decided nothing: it checked for the `volunteer` role and then gave every signed-in member the same tier anyway, which had been true since `8625b9e`, under a code comment claiming the opposite. Asked which was intended, the owner chose the gate. So a signed-in member who holds neither tier now sees exactly what a visitor sees — **everything shared with everybody is unaffected**, because a public photo is let through before any tier is considered. Which roles open it is now an organisation's own choice on the Roles page (`photos.volunteer`), shipping pointed at `volunteer`, so an organisation that never opens that page gets the gate as written. | #756 | — | ✅ |
| Database snapshots (before every upgrade, and on demand): one file per table, a row per line; a WHOLE-snapshot restore is all or nothing and is the supported route; ONE table can also be put back on its own, **except `tblMigrations`, `tblTotpBackupCodes`, `tblSettings` and `tblRestoreHeldRows`, which the page refuses** because a one-table restore of any of those moves a "this ran once" mark and can lose data (`DbBackup::WHOLE_DATABASE_ONLY`); "Check this snapshot" rehearses a restore and changes nothing; a snapshot that cannot be put back whole says so when it is taken, and stops an upgrade | #472 #577 #578 #579 #622 | — | ✅ |
| **Rows a restore could not put back are KEPT, not lost**: a snapshot taken before 27 October 2026 does not say it covers the whole database, so a full restore leaves `tblSettings` and `tblTotpBackupCodes` alone — but it replaces `tblSites` and `tblUsers`, and the database's own `ON DELETE CASCADE` rules then delete **every** per-organisation settings row — not only the address ones, so an organisation's own retention periods and mail-queue limits go too — and every two-factor backup code, including the record of which have already been spent. Those rows are now read before anything is emptied and kept in `tblRestoreHeldRows`; the Backup page names what is being kept and offers one button to put it back and one to discard it. **Nothing removes them on a timer** — a waiting row waits until an administrator puts it back or discards it, and once it is back only the record remains, with the copy of the data emptied (nothing ever deletes a marked row, so keeping the copy would leave a code hash in every later snapshot). The warning names the rows and the link that took them, as well as the older count per table, and the page names the settings KEYS that went — never a stored value. It covers a snapshot that HOLDS the table back and one that simply does not contain it. Only two tables are ever kept, by an allow-list; over 20,000 rows and none is kept, with the count said out loud. A person's kept rows go when they are erased. **Putting another backup back does not lose the waiting rows** (#697): they are read before anything is emptied and written again at the end, and the result says how many were carried through. A row already PUT BACK is deliberately not carried — it is history, and a restore is supposed to put history back. A one-table restore of the holding table is refused by name (`WHOLE_DATABASE_ONLY`). The carry is what protects a WHOLE restore: a snapshot that does not contain the holding table — which includes every snapshot in the old form, because that form predates the table — cannot write over the kept rows in the first place. Past 20,000 waiting rows the holding table is simply not put back, so nothing is lost there either; and no table-keyed lookup now has one side folded by the server and the other not — which on a server with `lower_case_table_names = 1` used to answer false — which silently broke this, #694's rescue, the holding of restored mail and the recording of restored held texts, and which then turned into every restore being REFUSED while a row was waiting when only half of it was fixed (`check_table_name_comparisons.py` is the gate, since every self-test here runs one server set to 0) | #694 #697 | 233 | ✅ |
| **Backups taken on a schedule**: every day, every week or every four weeks, keeping as many as you choose; set on the Backup page. Needs the hosting company's scheduler to call `/cron/backup-run` **once a day** whatever the setting — how often one is actually taken is decided in the portal. Whether one is due is read from the snapshots themselves rather than a remembered "last run", so a backup taken by hand counts and a failed run cannot push the next one away; an **imported** snapshot deliberately does not count, and is never tidied away | #569 | 228 | ✅ |
| **Download a snapshot as one encrypted file**, to keep off the server. **Always encrypted with a key you choose, and the key is not stored** — lose it and nobody can open the file. Optionally also requires the installation's own key file (useless to a thief, and useless to you if the server is gone, so it is offered rather than recommended). Built on libsodium's `secretstream`, streamed, nothing held in memory. Global administrators only, and recorded | #569 | 228 | ✅ |
| **Import a backup file**: from `_backups/incoming` (no size limit — the route for a real database) or by upload (the page reads this server's own limits and says what it will take). **Importing unpacks and does NOT restore**: the snapshot joins the list so you can rehearse a restore first, keeping one tested restore path. Named for the import, so the original is untouched. Global administrators only, and recorded | #569 | 228 | ✅ |
| Off-site backup (weekly AES-256-CBC to rclone/S3/SFTP). **Needs a command line on the server and a sending program, so it does nothing on shared hosting without one — the page now says so.** It sends the newest snapshot that exists; it does not make one (#581). The example script was corrected on 12 October 2026 (#488): until then it had never found a snapshot. On 30 October 2026 (#671) the six settings on the page became real — until then NOTHING read them, so saving a destination or alert address changed nothing anywhere; and a run is now recorded whatever the portal's folder is called (it used to need the name `web`, so no real installation ever recorded one). The S3 and SFTP addresses are still not on the page (#688) | #249 | 103 | ✅ |
| Disaster-recovery runbook + `/help/disaster-recovery`. The runbook was rewritten and every command in it run on 12 October 2026 (#488). The in-app help page still gives the old advice (#583). The three backup faults it found (#577, #578, #579) were fixed the same day | #250 | 104 | ⚠️ |
| CDN SRI audit script + Asset helpers for Sortable + Swagger UI | #161 | — | ✅ (4 hashes empty pending curl-and-fill) |
| End-to-end MySQL migration test harness (docker-compose 8.0.36 + 3-phase script) | #248 | — | ✅ (Docker required to actually run) |
| Static mobile readiness audit + worksheet (29 fix targets surfaced) | #225 | — | ✅ (device walk-through still needs hardware) |

### Post-wave-5 hardening (PRs #286-#293, 2026-06-03)

| Item | Issue | PR | Status |
|---|---|---|---|
| Rename-aftermath doc sweep (README, CLAUDE.md, DEV_NOTES, full_schema header) | #189, #182, #183, #194, #190, #191, #192, #193 | #286 | ✅ |
| `auto-merge-alpha.yml` verification (0 runs — workflow correct, awaiting first alpha PR) | #147 | #287 | ✅ |
| App controllers moved from `public_html/` into `_apps/` outside the webroot | #159 | #288 | ✅ |
| Nonce-based CSP `script-src` tightening + `App::cspNonce()` | #144 | #289 | ✅ |
| External error monitor — `Portal\Core\ErrorMonitor` adapter for Sentry / GlitchTip | #143 | #290 | ✅ |
| REST API write-side CRUD: Announcements / Tasks / Prayer Requests / Leadership (10 new endpoints) | #157 | #291 | ✅ (remaining Documents / Attendance / Expenses CRUD landed via #323 Phase 2, below) |
| PWA offline write queue + sync-on-reconnect (`Portal.OfflineQueue` IndexedDB module + `/account/offline-queue`) — **captures nothing:** `portal-offline.js` only queues a form carrying `data-offline-queueable`, and no form in `web/` carries it. `/account/offline-queue` has an address but no link to it | #233 | #292 | 🟡 |
| Codebase audit sweep — duplicate cookie banner removed; missing `Auth` import fixed; 6 SQL int-concat queries → prepared statements | — | #293 | ✅ |

### REST API v1 write surface (PR #372, 2026-07-22)

| Item | Issue | PR | Status |
|---|---|---|---|
| Dual-mode `ApiAuth` (bearer API key OR session) + `/api/v1/{resource}[/{id}]` RESTful facade over the existing `{app}/{action}` handlers; per-key rate limiting; tenant pinning via `Site::forceContext` | #323 Phase 2 | #372 | ✅ |
| New write endpoints: Attendance + Documents (create/update/delete), Expenses (create/delete), Users (create/update, admin-gated + default-off flags) | #323 Phase 2 (#157 remnant) | #372 | ✅ (Expenses status-transition update deferred to Phase 3) |
| Canonical `ApiKey::SCOPES` vocabulary + rotation grace windows; admin API-keys UI scope checkbox multi-select (server-validated) + grace selector + "rotated" badge; audit viewer source (session/apikey) badge + key-prefix | #323 Phase 2 | #372 | ✅ |
| OpenAPI spec (`api-spec.json`) documents every `/api/v1/*` path + `bearerAuth` scheme alongside the existing legacy aliases | #323 Phase 2 | #372 | ✅ |
| Outbound webhooks admin CRUD UI — targets are checked when saved and again at every delivery (`SafeFetch`, #615): ordinary public http/https addresses only, on ports 443/80 unless the installation's global administrator allows other ports (D-102, `WebhookPorts`); a failed delivery shows its reason in words and the receiver's reply is not kept | #324 | #372 | ✅ |

---

### Giving — two-person offering count session (#299 sub-feature 1, 2026-07-22)

Extension to the existing `giving` app (#266). #299 bundles four "Giving polish"
sub-features (offering counting, pledge campaigns, bank reconciliation,
account-updater) — only sub-feature 1 is built; the other three remain
tracked-but-not-started.

| Item | Issue | Migration | Status |
|---|---|---|---|
| `tblCountSessions` — per-service-date session; two counters independently key cash/cheque/envelope totals, auto-compared, `status` ENUM('open','counting','discrepancy','closed') | #299 | 150 | ✅ |
| Discrepancy flagging — any mismatch between the two independent counts blocks close until a counter re-enters matching totals or an admin (`App::isAdmin()`) resolves with agreed totals | #299 | 150 | ✅ |
| `tblCountEnvelopes` — named/numbered giving-envelope breakdown of the agreed envelope total | #299 | 150 | ✅ |
| Close (`/giving/count/close`) — validates named envelopes reconcile to the agreed envelope total, then writes the gift log to `tblGivingEntry` in one transaction: one row per named envelope + aggregate "loose cash"/"loose cheque" rows for anything not itemised | #299 | 150 | ✅ |
| UI: `/giving/count` (list + start), `/giving/count/session` (counter entry, comparison, resolve, envelopes, close) — gated by `Portal\Core\Giving::canManage()` | #299 | 150 | ✅ |

---

### Giving — pledge campaigns (#299 sub-feature 2, 2026-07-22)

Extension to the existing `giving` app (#266). Bank reconciliation and the
account-updater webhook remain the two not-started #299 sub-features.

| Item | Issue | Migration | Status |
|---|---|---|---|
| `tblPledgeCampaigns` — goal amount, currency, date window, active flag | #299 | 151 | ✅ |
| `tblPledges` — one row per member per campaign, `UNIQUE (campaignID, userID)` upsert (re-pledging, including after cancellation, updates the same row) | #299 | 151 | ✅ |
| Auto-attribution — `tblGivingEntry.campaignID`/`pledgeID` (nullable, `ON DELETE SET NULL`) instead of a link table; `Portal\Core\Giving::attributeGift()` is the sole code path that sets them: explicit treasurer choice (honoured even outside the campaign window), or "Auto" only when the donor holds exactly ONE open pledge to a currently active, in-window campaign (2+ matches is left unattributed — never guessed) | #299 | 151 | ✅ |
| Hooked into both manual `tblGivingEntry` writers: `giving/entry-save.php` (new Campaign selector — Auto/None/explicit) and the offering-count close path (named-envelope rows only) | #299 | 151 | ✅ |
| `Giving::pledgeExpectedToDate()` — on-schedule progress math; one-off owes in full immediately, weekly/monthly owe their first instalment from the pledge's start, monthly uses calendar-month arithmetic | #299 | 151 | ✅ |
| UI: `/giving/campaigns` (card grid + thermometers + canManage new-campaign form), `/giving/campaign` (detail: thermometer, stats, member pledge/cancel form, canManage pledger list + attributed gifts + edit form) | #299 | 151 | ✅ |
| `Projects.php`/`Payments.php` online/project-pledge giving now also auto-attributed — `Giving::attributeGift()` (Auto) called before each automatic `tblGivingEntry` INSERT, using the same siteID + gift date the row is stamped with; anonymous/no-user donor (`<= 0`) passed as `null`, never `0` | #299 follow-up | 151 | ✅ |

---

### Giving — bank reconciliation (#299 sub-feature 3, 2026-07-22)

Extension to the existing `giving` app (#266). Only the account-updater
webhook for recurring giving remains a not-started #299 sub-feature.

| Item | Issue | Migration | Status |
|---|---|---|---|
| `tblBankImports` + `tblBankTxns` — one row per uploaded statement CSV batch, one row per imported CREDIT line (debits never stored); `matchedCount` deliberately not a stored column (derived via aggregate join) | #299 | 152 | ✅ |
| CSV import (`/giving/reconcile/import`) — header-NAME column mapping (never positional) against a UK-bank alias table, with a manual mapping screen when auto-detection can't resolve every required column; SHA-256 `fileHash` + `UNIQUE(siteID, fileHash)` blocks duplicate imports; a non-empty credit that fails amount/date parsing fails the WHOLE upload (no partial imports) | #299 | 152 | ✅ |
| Matching — exact-amount, window-based (`giving.reconcile.toleranceDays`, default 5 days) with two nullable FKs on `tblBankTxns`: `matchedEntryID` (1:1 gift match) or `matchedCountSessionID` (whole offering-count deposit); 2+ equal-amount in-window candidates is always left unmatched, never guessed; count-close's gift-log rows (`reference LIKE 'Count #%'`) excluded from entry-matching to avoid double-counting against their deposit | #299 | 152 | ✅ |
| UI: `/giving/reconcile` (imports dashboard + site-wide unmatched summary), `/giving/reconcile/view` (matched/unmatched/ignored lists, inline match-suggestion mini-forms, two-way "gift log not in this statement" gap panel with in-transit-vs-missing badges), `/giving/reconcile/match` (manual match/unmatch/ignore/rematch/delete-import) — gated by `Portal\Core\Giving::canManage()`; "Count"/"Reconcile" nav buttons added to `giving/manage.php` | #299 | 152 | ✅ |

---

### Giving — Bulk year-end statements (gap #4, #440, 2026-08-28)

Treasurer-only batch generate + email of year-end giving statements at
`/giving/statements`, reusing (and hardening) the self-service PDF
renderer so both paths emit byte-identical output — see DEV_NOTES.md
"Giving — Bulk year-end statements" for the full design rationale.

| Item | Issue | Migration | Status |
|---|---|---|---|
| `Giving::renderStatementPdf()` generalised to `(siteId, donorId, from, to, label)` — site-scoped donor lookup (active membership OR giving history at the site, closing a latent cross-tenant render hole), Gift-Aid-eligible column + summary (EXISTS, never a JOIN — no double-count), output path namespaced by `{siteID}/{periodKey}` (fixes a cross-site filename overwrite); `giving/my-statement.php` is the only other caller and now maps its `?year=` into the same call | #440 | 172 | ✅ |
| `tblGivingStatementLog` — one row per `(siteID, donorID, periodKey)`, `UNIQUE`-keyed dedupe/audit log (`pdfPath`/`queuedAt`/`emailedAt`/`emailedTo`/`errorMsg`) | #440 | 172 | ✅ |
| Batch generate (`/giving/statements-generate`, POST) + batch email (`/giving/statements-email`, POST) — capped at `giving.statements.batchPerRun` (default 25) per invocation, Newsletter-dispatch pattern, re-trigger to continue; explicit audit-logged "resend to already-emailed donors" override; per-row manual-only "retry" clears a stuck `errorMsg` | #440 | 172 | ✅ |
| ZIP download (`/giving/statements-download`, GET) — `ZipArchive` bundle of the period's generated PDFs (never a combined PDF), degrades to per-row PDF links when `ZipArchive` is unavailable; per-donor single-PDF download also served from this route | #440 | 172 | ✅ |
| Optional token-gated sweeper `cron/giving-statements.php` (`giving.cron_token`, empty ⇒ 403 fail-closed) — sweeps queued-but-unsent rows across every site for a larger donor list that would otherwise need many manual re-triggers | #440 | 172 | ✅ |
| `givingStatements` notifyPrefs opt-out (default on) — enforced at both queue and live send time. On erasure, a statement the organisation issued for gifts that keep the donor's name is KEPT with them until the keep-until date (since roll-out package A2b; it used to be deleted), and every other rendered statement file of the donor's is deleted (`GdprEraser::eraseGivingStatementFiles()`). An erased donor is left out of the bulk list and is never rendered for again | #440, #574 | 172, 209 | ✅ |

---

### Discipleship Pathway Tracker Phase 2 — per-user progress + auto-completion (#303 Phase 2, 2026-07-22)

Extension to Phase 1 (migration 142, admin CRUD only, app OFF by default via `discipleship.enabled`). Adopted the three recommended resolutions from issue #303's blocker comment: (1) auto-complete ONLY from per-user evidence tables — `tblSalvationCards`/`tblDecisionMoments` structurally excluded; (2) pastor surface stays a flat roster list, never a members×steps `<table>` matrix; (3) mentor relationships deferred to a later phase.

| Item | Issue | Migration | Status |
|---|---|---|---|
| `tblPathwayEnrolments` — who is assigned to which pathway (`status` active/completed/withdrawn); an explicit table rather than inferred from progress rows, so a member with ZERO completed steps still shows up | #303 Phase 2 | 153 | ✅ |
| `tblPathwayProgress` — one row per (step, member); `UNIQUE(stepID, userID)`; unmark = `revokedAt` set, NEVER a DELETE (a deleted row would let the auto-sweep resurrect a step a coordinator deliberately unmarked) | #303 Phase 2 | 153 | ✅ |
| `tblPathwaySteps.autoRule`/`autoRefID` (guarded ADD COLUMN) — optional per-step rule: `attended_event`, `attended_category`, or `rsvpd_event` (an RSVP only counts once the event has started) | #303 Phase 2 | 153 | ✅ |
| `Portal\Core\Discipleship::autoSweep()` — three set-based `INSERT IGNORE … SELECT` statements (one per rule), idempotent via the unique key, then `refreshEnrolmentStatuses()` flips `active ⇄ completed` from the current progress state; lazily invoked on every discipleship page view (no scheduler dependency), plus an optional `cron/discipleship-sweep.php` (token-gated like `reminders.cron_token`) for freshness without page views | #303 Phase 2 | 153 | ✅ |
| Member routes fixing the Phase 1 dead dashboard link: `/discipleship` ("My pathways" + progress bars) and `/discipleship/view` (step list, auto/manual badges) — every query scoped to `Site::id()` AND `$_SESSION['user_id']`; parameter-tampered `?id=` 404s rather than leaking another member's progress | #303 Phase 2 | 153 | ✅ |
| Admin/pastor routes: `/admin/discipleship/progress` (pathway list + enrolment counts), `/admin/discipleship/progress/pathway` (roster list + enrol/withdraw), `/admin/discipleship/progress/member` (per-member mark-complete/unmark + notes, auto-evidence, revocation state) | #303 Phase 2 | 153 | ✅ |
| The scheduled sweep (`cron/discipleship-sweep`) honours each organisation's OWN Discipleship switch (`AppRegistry::isEnabledForSite()`), skips inactive organisations, and rule 3 counts only events belonging to the pathway's own organisation — before 7 November 2026 an attended event in ANOTHER organisation could complete a step | #812, #819 | — | ✅ |
| `pathway-form.php`/`step-save.php` extended with the `autoRule` select + site-scoped event/category ref picker; `step-save.php` validates the ref resolves at THIS site before saving; a stale ref (event/category later deleted — deliberately no FK) renders a "(missing)" warning | #303 Phase 2 | 153 | ✅ |
| `GdprEraser` catalogue registration for both new per-user tables (hard delete; `markedByID`/`enrolledByID`/`revokedByID` attributions self-heal via `ON DELETE SET NULL`) | #303 Phase 2 | 153 | ✅ |
| Mentor relationships — deferred (no `tblPathwayMentor` schema, no UI) | #303 | — | 🔜 (Phase 3) |

---

### Service Plans — operator → confidence-monitor messaging (#300 v2, 2026-07-23)

Closes the last open piece of #300. v1 (migration 110) shipped `/service-plans/live` (operator clock + start/close) and `/service-plans/confidence` (full-screen speaker-facing clock) with the message channel deferred. Issue #300 explicitly blessed a polling fallback ("fall back to polling if it doesn't play nice with DreamHost") — v2 uses plain JSON polling, no SSE, no new dependencies.

| Item | Issue | Migration | Status |
|---|---|---|---|
| `tblServicePlanMessages` — one row per operator message; `isCleared`/`clearedAt` rather than DELETE, so the live view stays the full audit record of how the service ran; indexed `(planID, isCleared, messageID)` for an O(1) poll | #300 v2 | 154 | ✅ |
| `/service-plans/live-message` — admin-only POST (CSRF-checked), `action=send` (rejected once the plan is closed) / `action=clear` (allowed even after close); plain form + 303 redirect back to `/service-plans/live`, matching the app's only existing submit idiom (`live-toggle.php`) | #300 v2 | 154 | ✅ |
| `/service-plans/message-poll` — GET-only JSON poll, any logged-in user (same gate as `confidence.php`), `Cache-Control: no-store`, `ApiResponse::success()` envelope; `sinceID`/`lastID` dedup short-circuits to `changed:false` so an unchanged poll re-sends no payload | #300 v2 | 154 | ✅ |
| `live.php` operator panel — current active message + "Clear from monitor" form + send form (`maxlength=255`, `mb_substr` server-side cap); send form hidden once the plan is closed | #300 v2 | 154 | ✅ |
| `confidence.php` banner — polled every 4s (matching the `livechat-widget.js` house cadence), high-contrast themed banner with a reduced-motion-guarded pulse; message body injected via `textContent` only, NEVER `innerHTML` — the client-side XSS line of defence alongside the server's `htmlspecialchars()` escaping on `live.php` | #300 v2 | 154 | ✅ |
| Every query siteID-scoped (`Site::id()`); a plan at another site polling the same `planID` gets `message: null`, never another site's data | #300 v2 | 154 | ✅ |
| No new `tblSettings` — plain `service-plans/*` page routes (not under `api/*`), inheriting the existing `service_plans.enabled` app gate | #300 v2 | 154 | ✅ |

---

### Event Team Hub Phase 1 — per-event staff/volunteer/organiser portal (#386, 2026-08-11)

Extends the calendar app (Calendar/Events/Preaching Plan is ONE app per `.claude/CLAUDE.md`) — not a new top-level app — with a "Team Hub" landing page at `/calendar/event/hub?eventID=N` that gathers a Resources list, a video grid, the viewer's own crew/job/role roster context, and (for coordinators/admins) a tool strip linking the previously-unlinked crews/jobs/attendance/broadcast/registrations pages. Phase 1 video handling is external references only (paste a YouTube/Vimeo URL or a Cloudflare Stream UID) with signed-URL playback; the Cloudflare *management* API (direct uploads, `CloudflareStream` class) is a Phase 1.5 follow-up — `tblEventHubVideos` already ships its final shape so no future ALTER is needed.

| Item | Issue | Migration | Status |
|---|---|---|---|
| `tblEventHubResources` — links/notes grouped by a free-text `section`; notes rendered via `Portal\Core\Markdown::render()` (escaped-first) | #386 | 155 | ✅ |
| `tblEventHubVideos` — final shape from day one, incl. Phase-1.5 upload-lifecycle columns (`uploadStatus` default `'external'`, `errorDetail`, `uploadedAt`, `lastCheckedAt`, `allowedOrigins`) so Phase 1.5 needs no ALTER | #386 | 155 | ✅ |
| `Portal\Core\VideoEmbed` — allowlist `parse()` (YouTube/Vimeo/Cloudflare URL or bare ID → provider+ref, never an arbitrary raw URL), `embedUrl()`, `frameSrcOrigins()` for the page-scoped `$cspFrameExtra`, and `signedToken()` — hand-built RS256 JWT via `openssl_sign()` (the vendored `simplejwt` is verify-only) for Cloudflare Stream signed-URL playback | #386 | — | ✅ |
| `Auth::isEventTeamMember()` — coordinator OR crew leader/participant OR job assignee OR `tblEventPeople` row; broader than `isCoordinatorOf()` (view vs. manage) | #386 | — | ✅ |
| `/calendar/event/hub` (view, any team member) + `/calendar/event/hub/save` (POST, coordinator/admin only — `addResource`/`editResource`/`removeResource`/`addVideo`/`removeVideo`/`reorder`) | #386 | 155 | ✅ |
| Admin `admin/integrations/cloudflare-stream` — full `cfstream.*` field list (incl. `apiToken`, reserved for Phase 1.5) seeded now so the Phase 1.5 upload build needs no follow-up migration; two-credential model (signing key vs. API token) explained on the page; secrets never re-displayed, blank input preserves the existing value | #386 | 155 | ✅ |
| Entry points: "Team Hub" button on `my-events.php` rows and on the event page (`event.php`) for any viewer passing `canView` | #386 | — | ✅ |
| CF videos whose signing key is unconfigured render an "unavailable — check Stream settings" tile, never a broken iframe | #386 | — | ✅ |
| `Portal\Core\CloudflareStream` — management-API client (`createDirectUpload`/`getVideo`/`updateVideo`/`deleteVideo`); Bearer `cfstream.apiToken`, TLS at cURL defaults, token never logged | #386 | 156 | ✅ (Phase 1.5) |
| Direct browser→Cloudflare upload — `calendar/event/hub/upload-url` mints a one-time URL (per-user hourly rate limit via `tblActivityLogs`), `/video-status` polls readiness, `/video-settings` edits Require-Signed-URLs/Allowed-Origins **CF-first**; basic ≤200 MB (tus deferred), file never touches the server; `event-hub-upload.js` enforces the size cap + host allowlist + CSRF-rotation tracking | #386 | 156 | ✅ (Phase 1.5) |
| Core `$cspConnectExtra` — page-scoped `connect-src` widening (identical pattern to `$cspFrameExtra`); the hub adds Cloudflare's upload hosts only for a manager on a configured install, every other page byte-identical | #386 | — | ✅ (Phase 1.5) |

**Tables:** `tblEventHubResources`, `tblEventHubVideos`
**Settings:** `cfstream.enabled`, `cfstream.accountID`, `cfstream.customerCode`, `cfstream.apiToken`, `cfstream.signingKeyID`, `cfstream.signingKeyPem`, `cfstream.tokenTtlSeconds`, `cfstream.maxUploadDurationSeconds`, `cfstream.uploadMintPerHour`, `cfstream.defaultRequireSignedUrls`, `cfstream.allowedOrigins`

---

### Live chat and the viewer count: who is answered (#548, 12 October 2026)

- The chat box works on the portal's own `/live` page. A public event's chat needs no sign-in.
- An internal event's chat is for signed-in people who may see the event, and only when the request comes from one of the
  portal's own pages. A page on another website, or on another address of the same site, can no longer read, join or post
  through a signed-in member who happens to open it.
- The chat box does NOT work on another website: there it asks that website, not the portal.
- A public event's chat can still be read and posted to by a program that calls the portal's chat addresses directly.
- A chat name is kept to 40 characters.

### Event Team Hub REST API read endpoints — projectBookIT Phase 3 integration (#387, 2026-08-12)

Exposes the Event Team Hub tables shipped in #386 (migration 155) to external integrations, built for the projectBookIT Event Team Hub Phase 3 consumer (projectbookit#347). Read-only; no schema changes.

| Item | Issue | Migration | Status |
|---|---|---|---|
| `_apps/calendar/api/hub-resources.php` — `GET /api/calendar/hub-resources?eventID=`, returns that event's `tblEventHubResources` rows (`resourceID, section, resourceType, title, url, body, sortOrder`), ordered `section, sortOrder, resourceID` | #387 | 157 | ✅ |
| `_apps/calendar/api/hub-videos.php` — `GET /api/calendar/hub-videos?eventID=`, returns that event's `tblEventHubVideos` rows (`videoID, provider, videoRef, title, requiresSignedUrl, allowedOrigins, uploadStatus, sortOrder`), ordered `sortOrder, videoID`. Never emits a signing key, playback token, or any `cfstream.*` credential — `videoRef` is the public provider ID/UID a player embeds against | #387 | 157 | ✅ |
| Both mirror the `events/list.php`/`detail.php` dual-mode-auth pattern (`ApiAuth::requireRead('eventhub:read')`) with an explicit tenant guard — the requested event must belong to `Site::id()` or the endpoint 404s, never leaking another tenant's event | #387 | — | ✅ |
| Who is answered (#534): the event lookup carries the shared rule (`EventVisibility::where()`), as `events/api/detail.php` does. A signed-in person is answered only for a public event or an internal one of an organisation they are an active member of or administer; anything else is the same 404 as a missing event. An API key is answered as before. Until #534 any signed-in account from any organisation was answered. Since 12 October 2026 a signed-in person must also be on the event's own team (an administrator, a coordinator of the event, a crew member, somebody with a job on it, or somebody named on the event), as the Team Hub page always required | #534 | — | ✅ |
| New bearer scope `eventhub:read` added to `ApiKey::SCOPES` — mintable immediately, surfaces in the Admin → Integrations → API Keys checkbox grid with no other UI changes needed | #387 | — | ✅ |
| Settings-only migration — `api.calendar.hub-resources.enabled` / `api.calendar.hub-videos.enabled` seeded `'true'`; NO `tblRoutes` rows (`api/*` paths are dispatched directly by `ApiRouter`, never via `tblRoutes` — see .claude/CLAUDE.md → "ApiRouter routing trap") | #387 | 157 | ✅ |
| OpenAPI — new `Event Team Hub` tag, `EventHubResource`/`EventHubVideo` schemas, both `GET /api/calendar/hub-*` paths documented in `_core/api-spec.json` | #387 | — | ✅ |

---

### Discovery-pass fold-in batch — ApiRouter fix, worship live-sync, AppRegistry completion (#373, #339, #308, #255, #386, 2026-08-14)

A reviewed batch of correctness fixes + small enhancements surfaced by a discovery pass over `claude/alpha-enhancements`. All grouped into one migration (158) + one `full_schema.sql` fold.

| Item | Issue | Migration | Status |
|---|---|---|---|
| `ApiRouter::dispatch()`/`dispatchV1()` now import `global $mysqli, $SETTINGS;` immediately before including a handler — mirrors the `Router::dispatch()` fix for #373, which `ApiRouter` never got. Unbreaks 6 live handlers that fatally errored on bare `$mysqli`: `livechat/api/{send,list,moderate,prompts,prompt-publish}.php` + `livestream/api/ping.php` | #373 | — | ✅ |
| `calendar/manage/save.php` create-flow slug-uniqueness probe now scopes `AND siteID = ?` — closes the #339 residual (schema half shipped in migration 112) | #339 | — | ✅ |
| Worship live-sync relocated: `/api/worship/state` + `/api/worship/advance` moved from the unreachable legacy `_apps/api/worship-{state,advance}.php` (dead `tblRoutes` rows, no enable flags) to the ApiRouter convention path `_apps/worship/api/{state,advance}.php` — the operator console ↔ projector display sync (#308) was unreachable before this fix | #308 | 158 | ✅ |
| AppRegistry entries added: `_core/apps/{noticeboard,worship,salvation,kids}.php` — all four now surface in `/admin/apps` (37 → 41 registered apps). `worship.enabled` / `salvation.enabled` / `kids.enabled` seeded `'true'` (previously no enable flag at all — always-on by virtue of not being registered; registering without seeding would have silently 403'd all three) | #255 | 158 | ✅ |
| Dead `api/*` `tblRoutes` cleanup — 19 rows across migrations 035(→056)/082/099/100/106/111/133/138 that `ApiRouter` can never reach via `tblRoutes` removed (`DELETE ... WHERE routeKey IN (...)`, idempotent); matching rows pruned from `full_schema.sql`'s seed blocks. No `api.*.enabled` settings touched; orphaned `_apps/api/{tours,push,translate,ai-improve}.php` handlers left parked (no live caller) | — | 158 | ✅ |
| `Portal\Core\CloudflareStream::testConnection()` — minimal `GET /accounts/{acct}/stream?per_page=1`, machine-safe `{success,message}` only (never Cloudflare's raw error text) — plus a "Test connection" button on `/admin/integrations/cloudflare-stream` (new `test.php` handler, admin+CSRF gated) | #386 | 158 | ✅ |

---

### Asset Tracker — physical & digital asset register, Phase 1 complete (#393-#403, 2026-08-16)

New top-level app at `/assets`, slug `assets` — a register of physical and digital assets (equipment, furniture, vehicles, software licences, subscriptions) with ownership, lending, maintenance, identifiers, licence seats, printable QR labels, and a public lost-and-found page. 13-table schema (`tblAsset*`) shipped whole in one foundation migration (159); every subsequent sub-issue built CRUD/UI on top of it without further schema churn, closing out with docs/help/CSV export.

| Item | Issue | Migration | Status |
|---|---|---|---|
| Foundation — 13-table schema, `AppRegistry` entry, route/setting seeds (with documented stub handlers for not-yet-built sub-issues), `AssetRegister::audit()` choke-point every mutation writes through (redacts `licenseKey`/`publicToken` from change-sets) | #393 / #395 | 159 | ✅ |
| Register CRUD — list/create/edit/soft-delete, categories, locations, file/link resources, `_uploads/assets/` uploads | #394 | 159 | ✅ |
| Co-ownership — owner/custodian parties (user, department, group, OR an external organisation via `tblAssetOrgs`), fractional share, per-owner lending/maintenance authority flags, and the confidential "Ownership & legal documents" vault (agreement/insurance/legal resources, visible only to managers + responsible owner-parties) | #396 | 159 | ✅ |
| Identifiers — GS1 key family (GIAI/GRAI/GTIN/GLN/SSCC/…), retail barcodes (EAN/UPC/ITF-14), RFID/EPC carrier codes; format/check-digit validation is a non-blocking warning, never a hard reject | #397 | 159 | ✅ |
| Loan register — lend (out) and borrow (in) directions, request → approve/decline → check-out → check-in lifecycle, condition captured at both check-out and check-in, swap-chain support via `parentLoanID` | #398 | 159 | ✅ |
| Maintenance log — service/repair/inspection/calibration/upgrade history, cost + next-due tracking, plus a display-only straight-line depreciation estimate on the asset page (never persisted, never invented when the inputs are incomplete) | #399 | 159 | ✅ |
| Software licences & seats — encrypted licence key (manager-only reveal), per-device/per-user/free-text seat assignment ledger with active/released history, seat-usage summary (used/free/over-allocated) | #400 | 159 | ✅ |
| Public lost-and-found — `/a/{token}` public page (`Router` special-case, not a `tblRoutes` row) with a uniform-404 access model so confidential/disabled/unknown tokens are indistinguishable from the outside; anonymous "I found this" submissions (CSRF + Captcha + honeypot + rate-limited) land in a manager triage queue | #401 | 159 | ✅ |
| QR asset-tag labels — GET-only live-preview label designer (size preset, field selection, QR/barcode symbology, sheet start-offset, copies) plus a PDF generator sharing the exact same layout engine as the preview | #402 | 159 | ✅ |
| In-app Help guide at `/help/assets` (plain-English, no jargon) + a Help Centre index card; register CSV export (`?export=csv` on the existing index page — no new route) honouring the same manager-gated confidential filter as the HTML view, excluding `licenseKey`/`publicToken`/every other secret column, logged via the activity trail | #403 | 159 (route seed appended) | ✅ |

**Tables:** `tblAssetCategories`, `tblAssetLocations`, `tblAssetOrgs`, `tblAssets`, `tblAssetOwners`, `tblAssetLoans`, `tblAssetMaintenance`, `tblAssetResources`, `tblAssetFoundReports`, `tblAssetIdentifierTypes`, `tblAssetIdentifiers`, `tblAssetLicenseAssignments`, `tblAssetAudit`
**Settings:** `assets.enabled`, `assets.maxFileSize`, `assets.public_page_enabled`, `assets.found_report_retention_days`, `assets.license_seat_block`, `api.assets.qr.enabled`

Phase 2 (#404-#410, migration 160) followed on directly: label-PDF polish, scan-log + "my assets" + reminder-log foundation, the reminder sweep + value dashboard cron, asset ↔ event assignments, and insurance fields — see `AssetRegister.php`'s class header points 8-13 for the full breakdown. Phase 3 below closes out the two Phase 1 limitations (stocktake and kiosk mode) and adds depreciation history, kits, and the GS1 Digital Link/GEPIR resolver.

### Asset Tracker Phase 3 — stocktake, kits, depreciation history, kiosk mode, GS1 Digital Link/GEPIR (#411-#415, 2026-08-17)

| Item | Issue | Migration | Status |
|---|---|---|---|
| Depreciation value history — `tblAssetValueHistory` snapshot table; `AssetRegister::computeReducingBalanceValue()` (constant-percentage reducing-balance, no `depreciationRate` column — the fixed percentage is derived from cost/salvage/useful-life) alongside the existing straight-line method; item.php's read-only Value History panel is populated by the `#405` cron's write-on-change-only snapshot | #412 | 161 | ✅ |
| Parent/child kits — `tblAssets.parentAssetID` (already existed, migration 159) now UI-wired: one-level-deep kit hierarchy (a component cannot itself have components), `AssetRegister::attachToKit()`/`detachFromKit()`/`kitChildren()`/`eligibleKitChildCandidates()`, and kit-aware loans (`cascadeKitCheckout()`/`cascadeKitCheckin()`) that hand a top-level asset's WHOLE kit out/back together, with a per-component return condition captured at check-in | #413 | 161 | ✅ |
| Stocktake / scan-to-verify — `tblAssetStocktakes` + `tblAssetStocktakeItems`; a manager opens a run (optionally scoped to one location/category), scans assets against the expected set, and `verifyStatus` tracks pending/present/missing/moved/unexpected per asset until the run is closed | #411 | 161 | ✅ |
| Kiosk self check-in/out — unattended, PUBLIC shared-terminal mode (`tblAssetKioskTokens` per-device credential + `tblAssetKioskPins` per-user PIN); `/assets/kiosk`/`kiosk-action` carry NO login session of their own — identity lives in separate `kiosk_*` session keys, idle-timeout auto-checkout, and every action audits with `actorType: 'kiosk'` attributed to the PIN-resolved user | #414 | 161, 162 | ✅ |
| GS1 Digital Link resolver + GEPIR verify — public `01/{gtin}`, `8003/{grai}`, `8004/{giai}` short URLs (a `Router::handleSpecialRoutes()` block, NOT a `tblRoutes` row) resolve straight to the matching asset's existing `/a/{token}` public page, globally/cross-site, NEVER matching a confidential asset (excluded in the SQL itself — no oracle); a manager-only "Verify" button on item.php's Identifiers panel runs the local GS1 mod-10 check-digit always, plus an optional GEPIR registry lookup when `assets.gepir_verify_enabled`/`assets.gepir_endpoint` are configured (off by default), caching the outcome in `verifiedAt`/`verifyNote` | #415 | 161 | ✅ |

**Phase 3 tables:** `tblAssetStocktakes`, `tblAssetStocktakeItems`, `tblAssetValueHistory`, `tblAssetKioskTokens`, `tblAssetKioskPins`
**Phase 3 settings:** `assets.kiosk_enabled`, `assets.kiosk_idle_timeout_seconds`, `assets.kiosk_auto_checkout`, `assets.digital_link_enabled`, `assets.gepir_verify_enabled`, `assets.gepir_endpoint`, `api.assets.stocktake-scan.enabled`

**Phase 3 note:** identifier-scheme vocabulary management still has no admin screen (the 21 seeded types from migration 159 remain fixed) — the one Phase 1 limitation Phase 3 does NOT close.

---

### Webhook async retry, RSVP waitlist promotion-on-cancel, public podcast feed (#324 v1.1 / #334 v1.1 / #264 v1.1, 2026-08-27)

Three small, independent feature completions, each closing out a v1.1 follow-up its own parent feature's docs had reserved.

| Item | Issue | Migration | Status |
|---|---|---|---|
| Outbound webhook async retry cron — new `WebhookDispatcher::retryDue()` sweeps `tblWebhookDeliveries` rows still `status='failed'`, re-delivering through the SAME `attemptDelivery()` private method `emit()`'s own first attempt uses; exponential backoff (base 60s × 2^attempts, capped ~6h) stamped into a new `nextRetryAt` column, dead-lettered (`status='dead'`) once `attemptCount` reaches `MAX_ATTEMPTS` (6). New `cron/webhook-retry.php`, token-gated exactly like every other `cron/*` endpoint (`webhooks.cron_token`, seeded empty) | #324 v1.1 | 166 | ✅ |
| RSVP waitlist promotion-on-cancel — new `Portal\Core\Events::promoteFromWaitlist()` (transactional, row-locked, never throws); `calendar/rsvp.php` calls it after every write that frees a confirmed seat (switching to maybe/not_going, cancelling outright, or reducing `guestCount`), promoting the earliest-waitlisted RSVP(s) that now fit the freed capacity and emailing each promoted user. No schema change | #334 v1.1 | — | ✅ |
| Public podcast feed — new `recordings/podcast.php`, no login required (unlike the existing session-gated `recordings/feed.php`), gated by a per-site unguessable `recordings.podcast_token` (lazily generated + encrypted in `tblSettings` via `Recordings::podcastToken()`, deliberately never seeded by a migration). RSS 2.0 + `xmlns:itunes` feed listing only `isPublished=1` recordings. Both `externalUrl`-backed AND self-hosted (`filePath`) episodes are podcast-app-reachable: self-hosted enclosures point at a new public `recordings/podcast-media.php` (Range-aware, `isProtected=0`, re-authenticates via the same podcast token rather than a session) instead of the login-gated `recordings/stream` | #264 v1.1 | — (both route seeds folded straight into `full_schema.sql`) | ✅ |

**New files:** `web/_core/Events.php`, `web/_apps/recordings/podcast-media.php`. **New seeded setting:** `webhooks.cron_token` (migration 166, empty by default — admin must set a real value). **New runtime-only setting (never seeded):** `recordings.podcast_token`.

---

### PayPal payment adapter + online giving/pledge checkout UI (gap #1, 2026-08-28)

The Payments app's `paypal` branch was previously stubbed ("not-implemented" — every checkout attempt failed visibly) and neither Giving nor Projects exposed any button that could reach `/payments/checkout` at all — even Stripe was unreachable by end users before this. Both gaps close together: PayPal Orders v2 is now fully wired, and the missing checkout UI ships alongside it.

| Item | Issue | Migration | Status |
|---|---|---|---|
| PayPal Orders v2 — `paypalCreateCheckout()` (create + approve-link redirect), `paypalCaptureOrder()`/`paypalFetchOrder()` (capture-on-return + 422 `ORDER_ALREADY_CAPTURED` reconcile), `paypalVerifyWebhook()` (PayPal's own verify-webhook-signature API, fail-closed on any missing input), `handlePayPalEvent()` (`CHECKOUT.ORDER.APPROVED` backstop capture for a payer who approves and never returns, `PAYMENT.CAPTURE.COMPLETED`, best-effort `PAYMENT.CAPTURE.REFUNDED`), `paypalRefund()` — all raw cURL, no SDK, 15s timeouts, same shape as the existing Stripe block | #268 | 167 | ✅ |
| ★ S1 integrity gate — `Payments::markPaymentSucceeded()` gained `?int $observedAmountPence, ?string $observedCurrency`; every PayPal success path (return capture, 422 reconcile, verified webhook) asserts the captured amount+currency EXACTLY against the pending row before any Giving/Projects fan-out — a mismatch marks the row `failed` (`errorMsg='amount-mismatch…'`) and logs `PaymentIntegrityFail`, never books the wrong amount. The status transition is now a single atomic `UPDATE … WHERE status='pending'` (`affected_rows === 1` gate), closing the return-path-vs-webhook race | #268 | 167 | ✅ |
| Checkout UI — new `giving/give.php` "Give online" page (active-category picker + amount, quick-amount buttons, TEST MODE badge) linked from `giving/index.php`; a "Pay now" form on `projects/my-pledges.php`'s unfulfilled pledges (hidden when the pledge's project currency ≠ `payments.currency` — no silent wrong-currency charge) | #268 | 167 | ✅ |
| `checkout.php` hardening completion — a ceiling on self-service online giving (fixed at 10,000.00 until #992; now `giving.online.maxGift`, set per organisation and per installation on Admin → Settings → Member limits; pledges exempt — their amount is always forced from the pledge row) and server-built order descriptions (`'Giving — {category}'` / `'Pledge — {project}'`, truncated + control-chars stripped); the POSTed `description` field is removed from the flow entirely, closing a provider-page text-injection vector. (Purpose/purposeRef validation, the pledge donor-ownership check, and the forced pledge amount were already shipped by #430 and are unchanged) | #268 | — | ✅ |
| Admin config — PayPal column on `/payments` gains Mode (sandbox/live) + Webhook ID fields and a live-mode-while-test-mode-on warning; Client ID becomes password-style keep-if-blank (matches Secret) now that it's encrypted at rest | #268 | 167 | ✅ |

**New settings:** `payments.paypal.webhookId`, `payments.paypal.mode` (`sandbox`\|`live`, default `sandbox`). **Changed:** `payments.paypal.clientId` isSensitive `0`→`1` (predicate-guarded flip on existing installs — only where still empty). **New route:** `giving/give`.
### Venue Bookings (`/venues`) (#429, migration 170)

**Time zone (#782).** A venue's time zone starts on the organisation's own (Admin → Organisations),
and left empty it is the organisation's. A zone the portal does not know is refused.

**Country (#935).** A new venue's country starts as the organisation's own; left empty it takes the
organisation's, and with none set there the save is refused with the reason.

Tenant-side register for congregations that RENT their building from another
organisation — the mirror-image of Resources (rooms you own) and Assets
(things you own). Records the agreed hire schedule so leaders never plan an
event into an unbooked or unavailable slot.

**Who may see it (12 October 2026).** The schedule, a venue, a booking, the
exports and the booked days on the calendar: members of the organisation and
venue managers. Nobody else, and nobody signed out. Costs: venue managers and
administrators only.

- The year schedule shows the message from the last save, delete or status change (#1014).
- **Year schedule** — one row per hire date (matches the source spreadsheet
  1:1), month-grouped, with status colours, "times needed" flags and a Today
  anchor; CSV + PDF exports (cost column manager-only).
- **Configurable vocabularies** — per-venue usage types ("Regular Hours",
  "Extended", "Closed - Not Needed", "Building Unavailable") with
  **effective-dated default time windows** (the hire hours can change per
  schedule year), and per-site booking statuses each carrying
  `countsAsConfirmed`/`isAvailable` flags that drive the calendar.
- **Recurring generator** — weekly/fortnightly/monthly/custom series with
  preview, duplicate-skip reporting, and per-date window resolution;
  multi-day runs (e.g. a VBS week) grouped for one-click status/delete.
- **XLSX/CSV import wizard** — native (no-Composer) parser with zip-bomb
  hardening, Excel-serial date conversion, vocab map-or-create step,
  BackingData year-window suggestions, and a CSV fallback path.
- **Calendar integration** — venue-layer strips on every calendar view
  (confirmed / proposed / closed / unavailable rendered distinctly) and an
  "is it booked?" warning on event save + a live event-form check
  (`/api/venues/check`), keyed off `venues.calendar_default_venue`.
- **Per-event venue/room links + room-aware coverage (#436, migration
  179)** — the calendar manage form's venue picker is a **persisted**
  link (not just an advisory check): an optional cascading room `<select>`
  sits beside it, and `tblEvents.venueID`/`roomID` (both nullable, FKs
  `ON DELETE SET NULL`) record which venue/room the event is actually
  held at, site+venue scoped so an event can never link a foreign
  tenant's venue/room. `classifyEventCoverage()` narrows to that room —
  a whole-venue booking still covers every room, but a booking scoped to
  a *different* room no longer does — and reports a new `room-not-covered`
  verdict when the room itself is uncovered but the venue has a confirmed
  hire elsewhere that day. Invalid/foreign posted links silently save as
  NULL (never block the event save); disabling the Venues app leaves
  existing links untouched and the calendar/form byte-identical to
  pre-#429 output. Also fixed: the live "is it booked?" check's field
  names had drifted from `check.php`'s contract, so it silently 400'd on
  every request — now aligned on `start`/`end`/`tz`.
- **Hire agreements** — standing/ad-hoc terms, rates (pence-integer), renewal
  + notice-period reminder sweep, document vault with gated downloads.
- **Payable invoice ledger** — money OUT to the landlord: invoices, per-booking
  allocation lines, partial payment records, machine-managed status
  (pending/part-paid/paid), invoice PDF. No card rails — pure tracking.
- **Reminders cron** — `cron/venue-reminders` (token-gated): un-agreed
  bookings, agreement renewals, invoices due; single-shot dedupe log.
- **Roles** — viewer (any logged-in user) vs `venue_manager`/admin (all
  management + costs); admin-only hard deletes + settings.

**New files:** `web/_core/Venues.php`, `web/_core/apps/venues.php`,
`web/_apps/venues/*`, `web/_apps/cron/venue-reminders.php`,
`web/_apps/help/venues.php`. **Schema:** migration 170, 15 new `tblVenue*`
tables, zero guarded ALTERs. **New seeded settings:** `venues.enabled`,
`venues.currency`, `venues.maxFileSize`, `venues.unagreed_lead_days`,
`venues.renewal_lead_days`, `venues.invoice_due_lead_days`,
`venues.reminders_enabled`, `venues.reminder_roles`, `venues.cron_token`,
`venues.calendar_default_venue`, `api.venues.check.enabled`,
`api.venues.availability.enabled`.

**#436 additions:** migration 179 — guarded, additive `tblEvents.venueID`/
`roomID` (nullable, FKs `ON DELETE SET NULL` → `tblVenues`/`tblVenueRooms`,
added on replay since `tblEvents` precedes those tables in
`full_schema.sql`). `Venues::classifyEventCoverage()` gained an optional
trailing `?int $roomId`; new `Venues::COVERAGE_ROOM_NOT_COVERED` constant
and public `Venues::getRoom()` accessor. Touched:
`web/_apps/calendar/manage/{index.php,save.php,_event_form.php}`,
`web/_apps/venues/api/check.php`. No new settings keys, no new routes.

### User reminders sweep — Tasks/Rota/Milestones (gap #439, migration 171)

Three reminder fields shipped by earlier migrations but never consumed by
any code: `tblTasks.reminderDate`/`reminderSent` (036), `tblRotaSlot.
reminderSentAt` + `rota.reminder_days_before` (074), and the milestones
"daily digest for designated roles" the app's own description promised
(076). All three now fire via one new cron endpoint.

- **`cron/user-reminders`** (token-gated, 15-minute cadence) — three
  families per active site: **task-reminder** (assignee-only email once a
  task's `reminderDate` arrives, capped by a first-activation lookback
  window so turning the sweep on doesn't blast years of backlog), **rota-
  slot** (one grouped email per assignee listing every duty due within
  `rota.reminder_days_before`), **milestone-digest** (once-daily 06:00-
  08:59 digest of today's birthdays/anniversaries to the roles listed in
  `milestones.digest_recipients` — an empty CSV skips the site entirely,
  explicit opt-in only for birthday data).
- **Dedupe** — tasks/rota reuse their existing sent-flag columns via an
  atomic claim UPDATE; milestone-digest uses a new generic
  `tblUserReminderLog` table (check-first + race-catch), reserved so a
  future single-shot family (e.g. DBS expiry) can reuse it with zero DDL.
- **Two new notification preferences** — `taskReminders` / `rotaReminders`
  on `/account/notifications` (default on), the first prefs this codebase
  actually honours when sending (every earlier switch on that page was
  captured but never read).
- **Write-path fixes** so the dedupe stamps stay correct when the
  underlying row changes: `tasks/save.php` re-arms `reminderSent` on a
  future reminder edit; `tasks/complete.php` carries the reminder forward
  (interval-shifted) into a recurring task's next occurrence instead of
  dropping it; `RotaSwaps::respond()` clears `reminderSentAt` on an
  accepted swap so the new assignee gets their own reminder.
- **Rota swap requests (#657, D-141):** ask a named member or anybody to take a duty; the person asked
  accepts or declines on the Duty Roster page; an open request is e-mailed to every member with the
  switch on; accepting moves the duty in one locked, all-or-nothing write; e-mails go through the
  "Rota swap requests" notification switch (`Portal\Core\RotaSwaps`).
- **Fixed in the same PR:** `cron/event-reminders.php` selected `u.email`
  from `tblUsers` — the real column is `emailAddress` — so under this
  app's strict mysqli reporting the event-reminder cron 500'd on every
  single invocation. Three other `u.email` sites found during this work
  are tracked separately (#438), not touched here.

**New files:** `web/_apps/cron/user-reminders.php`. **Schema:** migration
171, new `tblUserReminderLog` table, zero ALTERs. **New seeded settings:**
`user_reminders.cron_token`, `user_reminders.enabled`,
`tasks.reminders_enabled`, `tasks.reminder_lookback_days`,
`rota.reminders_enabled`, `milestones.digest_enabled`.

### Service-Plans ↔ Worship additive bridge (gap #6, #442, migration 173)

Two independent "service plan" data models have existed side-by-side since
migration 137 with neither aware of the other: the run-sheet builder
(`tblServicePlan` SINGULAR, #262/#300) and the worship presentation engine
(`tblServicePlans` PLURAL, #308/#355). Migration 154's own header calls the
two "unrelated" — this gap item adds an OPTIONAL, ADDITIVE cross-reference
so a worship presentation can declare which run-sheet it presents, with
zero merge, zero data migration, and zero change to either surface's
existing behaviour when unpaired.

- **New column** — `tblServicePlans.runSheetPlanID` (nullable, UNIQUE,
  `FOREIGN KEY … REFERENCES tblServicePlan(planID) ON DELETE SET NULL`).
  NULL = unpaired, the state of every pre-existing row.
- **`Portal\Core\ServicePlanLink`** — the only code in the codebase that
  knows about both models: resolves each side's paired counterpart summary
  (name/title, event or template badge, item/slide count, song titles) and
  implements `pair()`/`unpair()` with the hard invariants — same site
  (rows simply resolve to "not found" across tenants), same event when
  BOTH sides declare one (refused otherwise, either side NULL always
  proceeds), and 1:1 (a run-sheet already claimed by a different worship
  plan is refused; the UNIQUE key is the race backstop, caught as a
  friendly message, never a fatal 500).
- **eventID backfill (Q1, decided: yes)** — NULL-only, one-directional
  (worship → run-sheet): pairing a worship plan that already has an event
  wakes the run-sheet's dormant, write-dead `eventID` column ONLY when it
  is currently NULL. Never the reverse — the worship side's `eventID` is
  ACL-bearing (it decides who may edit the plan) and is only ever set
  through that app's own explicit, authorised binding flow.
- **`worship/plan/link`** — new CSRF'd POST handler
  (`worship/plan-link.php`) serving both editors' pair/unpair controls.
  Reuses the worship app's existing write gate verbatim (admin OR
  coordinator of the plan's bound event; template plans admin-only) —
  pairing mutates a `tblServicePlans` row, so that row's own rule governs.
  Re-pairing a worship plan's own existing link overwrites; claiming a
  run-sheet already linked elsewhere is refused (Q6, decided).
- **Read-only counterpart panels** on both editors
  (`service-plans/edit.php`, `worship/plan.php`) — each guarded by
  `AppRegistry::isEnabled()` + try/catch (venue-overlay resilience
  precedent), so a disabled counterpart app, a not-yet-migrated column, or
  any resolver exception leaves the panel empty rather than breaking the
  page. Pair/unpair controls: worship-side gated by the page's own
  `$canWrite`; run-sheet side is admin-only in v1 (Q2, decided — the
  run-sheet app itself has no coordinator concept to check per-candidate).
- **No field sync in v1 (Q4, decided)** — the two item representations are
  structurally incompatible (Model A: free-text `title` per section; Model
  B: canonical `songID` FK into `tblSongs`). Panels are read-only visibility
  only; a one-shot, user-triggered "copy sections → slides" action is a
  deliberate v2 candidate, not built here. List-page paired badges (Q3)
  are likewise deferred to v2.

**New files:** `web/_core/ServicePlanLink.php`,
`web/_apps/worship/plan-link.php`. **Schema:** migration 173 — guarded
MySQL-8-safe DDL (column + UNIQUE key + FK on `tblServicePlans`), one
route seed (`worship/plan/link`), no new settings keys (gating rides on
the existing `worship.enabled` / `service_plans.enabled`).

---

### Web Push notifications (#322, migration 177)

Migration 111 shipped `tblPushSubscriptions` + the four `push.vapid*`/
`push.contact`/`push.enabled` settings, but the subscribe/unsubscribe
handlers sat at the wrong path for ApiRouter to ever reach (same routing
trap #372/#373/#387 already fixed for worship/livestream) and NO sender
existed anywhere. This closes the whole loop: relocation, sender class,
client subscribe UI, and two notification channels.

| Item | Issue | Migration | Status |
|---|---|---|---|
| `Portal\Core\WebPush` — VAPID (RFC 8292) ES256 JWT signer with the mandatory DER→JOSE signature conversion (`openssl_sign()` yields DER; every real push service 401s on the raw bytes), RFC 8291 aes128gcm payload encryption (fresh ephemeral P-256 keypair per message, `openssl_pkey_derive()` ECDH, three `hash_hkdf()` derivations), RFC 8030 delivery POST with TTL/Urgency/Topic. Committed self-test (`tools/webpush-selftest.php`) exercises the real private methods via reflection — sign→verify + encrypt→decrypt round-trip, no DB/network needed | #322 | 177 | ✅ |
| Relocated `_apps/api/push/{subscribe,unsubscribe}.php` → `_apps/push/api/{subscribe,unsubscribe}.php` (the ApiRouter convention path) + seeded `api.push.{subscribe,unsubscribe}.enabled` flags — the original location was unreachable dead code from the day it shipped. Added rate limiting (`RateLimiter`, 30/hour/IP) and endpoint SSRF validation at subscribe time (`WebPush::validateEndpoint()` — https-only, no IP-literal/local host, admin-editable host-suffix allowlist) | #322 | 177 | ✅ |
| Client subscribe UI — `assets/js/push-subscribe.js` (vanilla, explicit-gesture `pushManager.subscribe`, never on page load) + `sw.js` `push`/`notificationclick` handlers (neither existed before). Rendered on `/account/notifications` (master prefs `pushLivestream`/`pushServiceReminders`, both default-on) and `/live` (a signed-in viewer's opt-in bell; since #612 only a signed-in person's device can subscribe) | #322 | — | ✅ |
| "We're live now" — manual button on `/admin/livestream` (an administrator) + Host Console (an administrator, or that event's coordinator since #612) (`Topic` header replaces, not stacks, a re-press; rate-limited 3/15min/site), plus default-OFF `cron/push-golive.php` auto-detect (`push.golive.auto`, dedupe once per channel per day via `tblUserReminderLog`) and a default-OFF "starting soon" broadcast to everyone who has reminders switched on (`push.reminders.broadcast`) | #322 | 177 | ✅ |
| Service reminders — `cron/event-reminders.php`'s 1h window now ALSO pushes to the same RSVP'd users, riding the existing `tblEventReminderLog` single-shot claim (no separate dedupe). 24h window stays email-only | #322 | — | ✅ |
| GdprEraser + offboarding coverage — `tblPushSubscriptions` hard-deleted on both right-to-erasure and offboarding revocation (endpoint + keys are device credentials, not history worth retaining) | #322 | — | ✅ |
| Admin config `/admin/integrations/push` — generate-or-paste VAPID keys (private key sodium-encrypted at rest, never re-displayed; only a public-key fingerprint shown), contact/enable/TTL/auto-toggle settings, per-channel subscription counts (no endpoint enumeration), "send test" to the admin's own devices | #322 | 177 | ✅ |

**INERT UNTIL CONFIGURED** — exactly like PayPal/Cloudflare Stream: with
`push.vapidPublicKey`/`push.vapidPrivateKey` empty (as migration 111 seeded
them), `WebPush::isConfigured()` is false and every send path, the client
bootstrap, and both cron jobs no-op silently. **New files:**
`web/_core/WebPush.php`, `web/_apps/admin/integrations/push/{index,save,test}.php`,
`web/_apps/cron/push-golive.php`, `web/public_html/assets/js/push-subscribe.js`,
`tools/webpush-selftest.php`. **Schema:** migration 177 — three additive
`tblPushSubscriptions` columns (`failCount`/`lastFailureAt`/`lastHttpStatus`,
dead-subscription pruning), settings seeds (TTLs, auto-notify toggles,
`push.cron_token` empty+sensitive, `push.endpointHostAllowlist`, the two
`api.push.*.enabled` flags), 4 route seeds. No new tables — reuses
`tblUserReminderLog` (go-live dedupe) and `tblEventReminderLog` (reminder
dedupe).
### Hymnal lookup + public Order of Service (gap #128 residual, migration 178) ✅

Re-scope of #128 ("Order of Service planner with iHymns integration") — a
2026-08-28 architecture pass found service-plans (#262/#300) + the Worship
Presentation Engine (#308/#355) already shipped ~90% of what the issue
asked for (item CRUD, reorder, presenters, durations, notes, templates,
event linking, song library + CCLI). This ships ONLY the residual, all
additive on the EXISTING `tblServicePlan`/`tblServicePlanItem`/`tblSongs`
tables — **no new app, no third service-plan data model.**

- **R1 — Local hymnal index (`/admin/hymns`).** New `tblHymnals` +
  `tblHymnalEntries` — one hymn book per site, multi-hymnal by design
  (SDA Hymnal, Mission Praise, … are just rows). Entries are METADATA
  ONLY — number, title, first line, author, tune, meter, CCLI number,
  copyright line — **never lyrics** (copyright risk; lyrics stay
  hand-entered in the Worship Song Library under the church's own CCLI
  licence, unchanged). Manual entry + CSV import
  (`number,title,firstLine,author,tuneName,meter,ccliNumber,copyrightLine`
  — only `number`/`title` required, upsert on hymn number so a re-import
  is idempotent). `Portal\Core\Hymnal::searchLocal()` — FULLTEXT + numeric
  hymn-number prefix matching.
- **R2 — Remote ("iHymns") lookup, Tier 2, default OFF.** No public
  iHymns API is documented (the issue's linked domain is unreachable from
  this build sandbox); repo docs (`deploy.yml`, `DEV_NOTES.md`) suggest
  iHymns is an in-house sibling deployment. Shipped as a **generic**
  HTTPS JSON client (`Hymnal::searchRemote()`) an owner can point at any
  endpoint speaking a documented `GET {baseUrl}/search?q=…` contract (see
  DEV_NOTES.md) — default OFF (`hymns.remote.enabled = 'false'`) until an
  admin supplies + confirms a host. SSRF-hardened: https-only + single-
  host allowlist (refused at both settings-save and request time),
  private/reserved-IP refusal (IP literal AND DNS-resolved), no redirect
  following, HTTPS-only curl protocols, 3s connect / 5s total timeout, a
  ~512 KB response cap, JSON-only parsing, and a 24h server-side cache
  (`tblHymnLookupCache`) so a repeat query never re-hits the remote host.
  ANY failure (disabled, misconfigured, timeout, malformed) degrades
  silently to local-only results — never blocking, never throwing. The
  API key is encrypted at rest and never logged or echoed to the client.
- **Picker endpoint.** New session-authenticated
  `service-plans/api/hymn-search.php` (ApiRouter convention path, gated
  by `api.service-plans.hymn-search.enabled` — NOT a tblRoutes row, per
  the standing ApiRouter trap) merges local-hymnal + song-library +
  (when enabled) remote results for a typeahead on the run-sheet editor's
  song rows. Progressive enhancement — with JS disabled the `title` field
  is a plain text input exactly as before.
- **R3 — Congregation-facing public Order of Service.** New
  `tblServicePlan.publicToken` (mirrors `tblAssets.publicToken`) +
  `isPublicShared`. A Router special route `/os/{token}` (cloned from
  `/a/{token}`) → `service-plans/public.php` renders order/titles/hymns/
  **presenter names** (decided default: yes) — internal AV/tech `notes`
  are NEVER queried, let alone rendered. Uniform 404 for an unknown
  token, an unshared/unpublished plan, the site-level switch off, or the
  app disabled — no oracle distinguishing any of those from each other.
  **OFF by default** at both the site level
  (`service_plans.public_share.enabled = 'false'`) and the plan level
  (`isPublicShared` defaults to 0 on every plan, existing and new). New
  CSRF'd `service-plans/share.php` (enable / disable / rotate the token)
  plus a QR code via the existing `/qr` address (answered by `qr.php`). `print.php` gains
  `?version=leader|congregation` (default `leader` — byte-identical to
  before #128) — the congregation variant additionally suppresses the
  internal sectionType tag, matching a normal printed bulletin.
- **R4 — Glue.** Nullable `tblServicePlanItem.songID` FK → `tblSongs`
  (`ON DELETE SET NULL`). Picking a hymnal/remote result auto-promotes it
  into `tblSongs` (default: yes — check-first upsert on
  `(siteID, hymnalCode, hymnNumber)`, metadata only) and links the item;
  picking an already-canonical song-library result links directly. Free-
  text `title` remains the universal, always-working fallback — every
  pre-existing item has `songID` NULL and renders unchanged. `tblSongs`
  gains `hymnalCode`/`hymnNumber`/`tuneName`, surfaced in
  `worship/song.php`/`songs.php` so "when did we last sing hymn X" works
  across BOTH the run-sheet and the Worship CCLI log.
- **Explicitly not built (per the plan's decided defaults):** no
  `sectionType` ENUM widen for benediction/children's-story (`other`/
  `prayer` + free title already covers it); no dompdf PDF export (print
  CSS covers both variants); no change to the run-sheet's existing
  any-logged-in-user write ACL (tracked separately).

**New files:** `web/_core/Hymnal.php`, `web/_apps/admin/hymns.php`,
`web/_apps/admin/hymns-save.php`,
`web/_apps/service-plans/api/hymn-search.php`,
`web/_apps/service-plans/share.php`, `web/_apps/service-plans/public.php`.
**Schema:** migration 178 — 3 new tables (`tblHymnals`,
`tblHymnalEntries`, `tblHymnLookupCache`), guarded ADD COLUMN on
`tblSongs` (×3), `tblServicePlanItem` (`songID` + key + FK), and
`tblServicePlan` (`publicToken` + `isPublicShared` + unique key); 3 route
seeds; 7 settings seeds (incl. the `api.service-plans.hymn-search.enabled`
ApiRouter flag). All 11 audit checks green, `php -l` clean.

---

### MS365 Graph email via a shared mailbox (gap #234, migration 176)

The portal already sent every email app-only through Microsoft Graph
(`POST /users/{mail.defaultFromAddress}/sendMail`) — this gap item
formalises and hardens that path rather than adding a new auth model: an
explicit, admin-configured shared-mailbox identity, an explicit `from`
object (with display name) in both modes, 401/429/403/404 error handling
with an optional Google fallback, and a `tblEmailLog` audit trail
(also closes the #230 dependency).

- **Model chosen: app-only, application permission `Mail.Send`**, via
  `POST /users/{sharedMailbox}/sendMail` — reuses `Mailer::accessToken()`
  verbatim, zero new secrets. The issue body's delegated
  `Mail.Send.Shared` refresh-token model is explicitly deferred (would add
  an OAuth authorize/refresh surface, a new encrypted secret lifecycle,
  and a dependency on a licensed "delegate" human account whose password/
  MFA/offboarding events would silently kill portal mail).
- **`Mailer::effectiveSender()`** — resolution order: (1) non-empty +
  valid `mail.ms365.sharedMailbox` → the shared mailbox is both the URL
  mailbox and the `from` address, display name from
  `mail.ms365.sharedMailboxName` falling back to `mail.defaultFromName`;
  (2) non-empty but invalid (hand-edited) → log once, fall through; (3)
  empty (seeded default) → `mail.defaultFromAddress` exactly as before.
  **Empty mailbox = feature off** — no separate enable toggle, so it's
  impossible to half-configure toggle-on-but-empty-mailbox.
- **Benign behaviour change:** the `from` object is now built in BOTH
  modes, so `mail.defaultFromName` finally takes effect on the MS365 path
  (previously unused there — only the Google path honoured it).
  `sender` is intentionally never set (that's the delegated
  send-on-behalf field, not app-only send-as).
- **Error matrix:** 401 → clear cached token, retry once; 429 → bounded
  single retry only when Graph's own `Retry-After` is ≤5s (never an
  unbounded sleep inside a web request on shared hosting); 403/404 →
  parse Graph's own `error.code` for a targeted admin hint instead of a
  bare HTTP code; optional `mail.fallbackProvider='google'` (default `''`
  = fail loudly) makes one fallback attempt via `MailerGoogle::send()`.
- **`tblEmailLog`** (migration 176) — per-send audit row from BOTH
  providers via the new `Mailer::logSend()` (public, called from
  `sendViaGraph()` and from `MailerGoogle::send()`'s own success/failure
  branches). Fail-soft (a logging exception never breaks a send).
  Opportunistic retention prune (`mail.log.retentionDays`, default 90) on
  ~1-in-50 writes — no new cron endpoint. `GdprEraser` gained a bespoke
  step (not a `catalogue()` entry — `toRecipients` is a comma-joined
  free-text list, not a single `userCol` FK) that scrubs an erased user's
  address out of it, captured before the catalogue's own `tblUsers` step
  nulls the address.
- **Admin UI** (`/admin/integrations`) — Shared-Mailbox Sending
  sub-section on the MS365 Graph API card (status, mode badge, last-send
  indicator, CSRF'd save form → new `admin/integrations/ms365-mail-save.php`);
  Send Test Email now calls the real `Mailer::send()` instead of
  duplicating the token+sendMail cURL flow inline, closing the
  test-vs-production drift risk permanently.
- **Fold-in fix** — `/admin/integrations/email` was reading a dead
  `email.provider`/`email.from` settings vocabulary (seeded, never
  written by any save handler) and always reported "smtp"; now reports
  the real `Mailer::provider()` + effective sender, plus a "Recent sends
  (last 10)" `portal-data-list` from `tblEmailLog`.
- **Security:** the shared mailbox is ADMIN-CONFIG ONLY — read
  exclusively from `tblSettings` via `effectiveSender()`, written only by
  the CSRF'd, admin-gated save handler; no request/user input reaches it.
  No secret is ever logged (`tblEmailLog.errorDetail` holds only Graph's
  own truncated `error.code`/`error.message`).

**New files:** `web/_apps/admin/integrations/ms365-mail-save.php`.
**Schema:** migration 176 — `tblEmailLog` (standard `CREATE TABLE IF NOT
EXISTS`, no guard idiom needed for a new table), 5 non-sensitive settings
seeds, 1 route seed, folded into `full_schema.sql`.

---

### PWA install prompt + manifest shortcuts (#141 residual) + sub-brand starter artwork (#306)

Two small, low-risk backlog finishers landed together — no migration in
either half. #141's push-notification half was already fully shipped as
#322 (VAPID, service worker `push`/`notificationclick`, `/admin/integrations/push`)
— only the install-prompt/manifest/iOS-meta pieces below were still open.

| Item | Issue | Status |
|---|---|---|
| Self-hosted `assets/js/pwa-install.js` — captures `beforeinstallprompt`, calls `event.preventDefault()` to suppress the browser's own mini-infobar, and reveals a dismissible bottom-sheet banner (`#portal-install-prompt` in footer.php — same visual pattern as the existing cookie-consent banner) with a brand-aware "Install {product name}" heading. No new CDN/external origin | #141 | ✅ |
| Dismissal remembered in `localStorage` for 30 days; a completed install is remembered permanently via the `appinstalled` event; both storage reads/writes are try/catched (private browsing degrades gracefully, never throws) | #141 | ✅ |
| `manifest.php` brand-aware `shortcuts[]` (Dashboard / Calendar / Giving / Prayer Requests) — each filtered through `AppRegistry::isEnabled()` so a disabled app's shortcut is silently dropped; any `AppRegistry` exception fails CLOSED (shortcut omitted) rather than breaking the manifest fetch | #141 | ✅ |
| `header.php` iOS/PWA meta gap-fill: brand-aware `apple-mobile-web-app-title` (was missing entirely — iOS would have captioned every install "Portal" regardless of brand) + the standard-track `mobile-web-app-capable` twin of the pre-existing `apple-mobile-web-app-capable` tag. `apple-touch-icon`, `apple-mobile-web-app-status-bar-style`, and the manifest `<link>` were already present from earlier PWA work | #141 | ✅ |
| Functional starter SVG brand kits for the four presets that previously fell back to generic WebMS-Intra assets — `assets/images/brandkit/assets/{schoolms,charityms,communityms,businessms}/`, each shipping `icon.svg` + `icon-192.svg` + `icon-512.svg` + `logo.svg`. Distinct geometric emblem per preset (mortarboard/school, heart/charity, interlocking rings/community, ascending bar chart/business) on the same rounded-indigo-tile + gradient-token structure as the WebMS/ChurchMS kits, so all six presets read as one family | #306 | ✅ |
| `brand-defaults.php`'s four stub presets now point `assetFolder` at their new kits instead of falling back to `webms-intra`; installer Step 1.5 copy + code comment updated to match | #306 | ✅ |

**Known design debt (documented in-repo, not fixed here):** each new
`logo.svg`'s wordmark line is set with a local system-font stack (`'Segoe
UI', Roboto, 'Helvetica Neue', Arial, sans-serif`) rather than the
outlined vector glyphs the WebMS/ChurchMS kits use (no font-outlining
tool available in this environment) — noted in each `logo.svg`'s own
`<desc>` and in `brand-defaults.php`'s comments. A designer pass to match
the outlined-vector treatment is recommended before any of the four
presets ships to a real customer; `icon.svg`/`icon-192.svg`/`icon-512.svg`
(the files PWA install actually surfaces) need no such caveat. The
installer's PNG/`.ico` favicon variants (`icon-32.png` etc.) are also not
provided for these four presets — those `<link>` tags 404 harmlessly in
browsers without SVG-favicon support (all evergreen browsers support SVG
favicons).

**New files:** `web/public_html/assets/js/pwa-install.js`;
`web/public_html/assets/images/brandkit/assets/{schoolms,charityms,communityms,businessms}/{icon,icon-192,icon-512,logo}.svg`
(16 files). **Schema:** none.

---

## Audit scripts (`tools/audit-checks/`)

Static audits that need no database and no network, so `.githooks/pre-push`
runs **every one of them** before every push, in about nine seconds, and
`pr-security.yml` runs them again as hard gates.

**The table below names only a handful of them and is not kept complete** —
there are far more now. List them from the code, which cannot go stale:

```bash
ls tools/audit-checks/check_*.py
for f in tools/audit-checks/check_*.py; do python3 -I "$f"; done
```

**Read that output rather than trusting the exit codes:** at least one script
reports a real finding while exiting 0, which is how a missing migration mark
nearly shipped unnoticed.

| Script | What it catches |
|---|---|
| `check_route_targets.py` | `tblRoutes.targetFile` pointing at a non-existent file |
| `check_sql_columns.py` | INSERT/UPDATE/SELECT referencing a column not in `full_schema.sql` |
| `check_no_native_confirm.py` | Inline `confirm()` calls bypassing `Portal.Confirm` modal |
| `check_settings_keys.py` | Code reading a setting key not seeded in any migration |
| `check_cdn_sri.py` | `<script>`/`<link>` to a known CDN host without `integrity=` |
| `check_migration_idempotency.py` | DDL without `IF NOT EXISTS` / inserts without `ON DUPLICATE KEY UPDATE` |
| `check_mobile_readiness.py` | Hard-coded widths > 320 px, bare `<table>`, missing `accept=`, modal without `modal-fullscreen-sm-down` |
| `check_reserved_site_keys.py` | An organisation's site key clashing with an address the portal already answers on (a route, a router special address, or a real file/folder in the web root) — seeded keys, the hand-typed router constant agreeing with the code, and `tblSites` having exactly one writer that still checks `ReservedKeys::` (#515) |

**A pass status used to be quoted here, as of 3 June 2026.** It has been removed
rather than updated: a tally of findings in a document is out of date the day
after it is written, and a stale "0 findings" is worse than none because it
reads as reassurance. Run the loop above — it takes seconds.

---

## Expense claims: a member's own list (#834)

| Feature | Issue | Status |
|---|---|---|
| **Your claims**, on the Expenses page (`/expenses/submit`): the claimant's own claims in this organisation, newest first, ten per page, each linking to the claim. Change and Withdraw stay on the claim's own page, which asks `ExpenseRules::whyNotEditable()`; the list asks nothing about editability. | #834 | ✅ |

## Event registrations: how long their details are kept (#816)

| Feature | Issue | Migration | Status |
|---|---|---|---|
| Kept N days after the event (installation default 90), set per organisation on Admin, Registration retention (`/admin/settings/registrations`) — an organisation could not set its own before. An OPTIONAL installation ceiling (D-074), off by default: a period above it is refused, and a ceiling below a period already held is refused and the holders named; removing the ceiling is always allowed. The nightly clear-out never caps a stored period (it keeps longer rather than deleting early), and nothing is deleted while its switch is off. | #816 | 257 | ✅ |

## Top navigation bar (#822)

| Feature | Issue | Status |
|---|---|---|
| Dashboard, an **Apps** menu holding every app the person may open (sorted by name, a grid on wide screens), the Admin menu for administrators, then language, display options and the account menu. Fits every width from 320px up, including a root administrator with every app switched on. The menus open on a click or a key press where Bootstrap's script works, and on hover and keyboard focus where it does not (scripts off, or both copies of Bootstrap failing). Guarded by `tools/top-bar-selftest.php` in a real browser. | #822 | ✅ |

## Infrastructure helpers (`tools/`)

| Path | Purpose |
|---|---|
| `tools/audit-checks/` | Static-analysis scripts (above) |
| `tools/e2e-migrations/` | `run.sh` plus a docker-compose file that starts a throwaway database in memory. **Seven phases and 42 checks, on FIVE engines** — MySQL 8.0.36, 8.4.11 and 9.7.4, and MariaDB 11.4.13 and 12.3.3 (#248, #487, #475). `E2E_DB_ENGINE` and `E2E_MYSQL_VERSION` choose; always an exact version, never a moving tag. `E2E_NAME_SUFFIX` and `E2E_HOST_PORT` let two runs share a machine; it refuses to start over an existing container of the chosen name (#923). (This line said "MySQL 8.0.36 + 3-phase smoke test" until 3 November 2026.) |
| `tools/check-end-of-life.py` | Warns before a PHP, MySQL or MariaDB version the portal says it supports stops being supported (#475). Reads the lists **out of** `DbServer` and `PhpRuntime`, never a copy, and compares them with endoflife.date. Deliberately **not** under `audit-checks/`: it needs the internet, and everything there must run offline. Run monthly by `end-of-life-watch.yml`, which keeps exactly one issue and comments only when the findings change |
| `tools/audit-required-checks.py` | A branch rule requiring a check by a name no workflow produces — which leaves every pull request waiting for ever. Run by `repo-config-audit.yml` |
| `tools/help-pages-selftest.php` | Fetches all twenty in-app help pages over HTTP, as an administrator and as a member, and requires a WHOLE page (a page that throws part-way still answers 200). 50 checks, three of them planted faults. **Until 4 November 2026 thirteen of the twenty help pages were loaded by nothing, and not one of the other seven was checked for FINISHING** (#744; established by `git grep -nE "(req|pw_req|[$]get)[(].*'/help" 55b0f78^ -- tools` — an earlier version of this row said "nothing loaded any help page", which was untrue) |
| `tools/offsite-backup/` | Reference `sync-offsite.sh`, `log-offsite-result.php` and `read-offsite-settings.php` (the bridge that hands the page's settings to the script, #671). An administrator copies all THREE to the server by hand, into `_backups/`, from one release; they are not deployed (#249) |
| `tools/package/` | Builds and guards the installation zip (#499): `build.sh`, `check-package.py`, a self-test, the settings for the search for secrets, and the file list of the PDF library. A package installs and upgrades (proved 13 October 2026, not on a real hosting panel); the workflow that would publish one is proposed only |
| `tools/deploy/` | `resolve-settings.sh` decides where a deploy puts files and which login it uses, and refuses when unsure (#500). No workflow uses it yet |

- Duty Roster: swap request limits (per member per day; one open request per duty), set on Admin → Settings → Member limits (#989).
- Giving: the online gift ceiling is configurable per organisation and per installation, and the give form says it (#992).
- Small groups: "When a host leaves the group, their home stops being a meeting place and the current leaders are
  e-mailed (D-168)."
- Calendar moderation: "A suggestion waiting for approval cannot be published, cancelled or postponed until it is
  approved (D-169)."
- Public website: "A series' website window is one fixed pair of dates for every date, judged against today
  (D-159; per-date window is #1016)."
---------------------------------------------------------------------------
- API page: the publisher's "Website" link comes from `product.publisherUrl`
  (asked by the installer, optional; no link when empty or unusable).
- Language switch (`?lang=`): returns to the same page, its query kept, after
  the address is judged like every other "come back to" address.
- Attendance API: members get no `updatedAt` on sessions (D-162).

---------------------------------------------------------------------------
- Privacy: error words are stored without e-mail addresses (D-174); every record of an anonymous prayer request
  names nobody; a member's full data copy covers every kind of record erased with them, or says why not, never hands
  over another person's details or a working secret, and says when a long list was cut.
- Calendar, series bulk edit, "Hidden dates": a suggestion still waiting to be approved comes
  back as a draft whatever it was (#1081, D-196).
- Admin, Calendar, Moderation: a suggestion cancelled or postponed earlier is marked with a
  warning naming which, and is approved only with a ticked confirmation box (#1081, D-197,
  D-198); its edit form shows the warning too.

- Privacy & Data Protection page and privacy policy: "Outside companies" section, worded only by
  `OutsideServices::SERVICES`, `::NAMED` and `::USED_BY_ORGANISATION` through
  `templates/outside-services-notice.php`.

- Merge two accounts: administrator preview and request; the person's confirmation (`/account/merge`, linked from
  the Account page while a request waits), from 7 days after the notice. Permission `accounts.merge` (Data
  Controller; never falls open, D-191). A merged-away account shows "Merged into another account, cannot be changed".

- Care register, "Open new case": required "Who is this case about?" list (`Site::membersForPicker()`); typed name only for people with no account (#1066).

- Events: the "a public place" mark decides whether the event page shows an OpenStreetMap map (`tblEvents.locationNotAHome`, #1088).

- Invitations: volunteer and staff roles really granted on acceptance (#539). Giving records: "We issue tax receipts" tick (#939). Admin home: Upgrade, Organisation settings and E-mail tiles (#606).

- Exchange rates: daily fetch from the European Central Bank (no key, no account), administrator-typed fallback at installation and organisation level, a page showing the rate each limit would use, Fetch now (#993).
- Spend in the company's own currency: each outside company's charge is shown in the currency it charges in; each limit is in the currency of the level that set it; the AI Assist, Translation, Transcription and text-message pages say what the month's spending counts as against each limit, and why spending is stopped (#993).

- Sign-in / linked accounts: linking a Microsoft or Google identity attaches only to the account you are signed in to; it never creates an account or switches the session (#1073, D-208).

- Erasure: remembered map positions of the person's own addresses are deleted (#1067, D-209).

- Privacy: consent records (privacy-notice and cookie choices) are cleared nightly by `Portal\Core\ConsentRetention` per D-166 and D-210; the period is set on Admin, Maintenance, Retention (#934).

- Privacy retention: a member who has left (Offboarding records when) has their privacy-notice and cookie-choice records deleted once the organisation's retention period has passed since they left; Remove and the Active tick do not count as leaving (#934, D-211 to D-213).

- Data copy: every record about you, kept or erased, in plain rows; every other kind My data lists, as counts in plain words (#1135).

- Admin, Erasure requests: reachable from the Admin menu and dashboard; administrators are e-mailed when a member's own request is waiting (#1136). Admin, Users: Offboard button (#1136). One-organisation portal: no Remove button (#1142).


## Sign-in and footer polish (#1263)
- Sign-in pages (sign-in, forgot password, reset password): translated, logo, dark mode, show-password button, language menu (sign-in).
- Footer links: Help, Privacy, Contact (support address); version for administrators only.
- Notification preferences label each choice's channel.

## Adventist church list and Catholic calendar (D-298, D-299)
- Both are off until an administrator of the organisation switches them on.
- Adventist churches: the church's own published list of its organisations, with a choice of where the church belongs, shown to members only when an administrator says so (Admin, Integrations, Church list). The published list held no local churches when we looked.
- Catholic feast days for Canada, Italy, the Netherlands, the United States and the Vatican (none for the United Kingdom or Ireland), from a volunteer-run service with no published terms of use.
- Tested against stand-ins and saved answers; no installation has made a live call.

## Public holidays (D-288, D-290)
- Admin, Calendar, Outside calendars, Public holidays: an administrator chooses the place (the portal suggests one from the organisation's country and postcode and chooses nothing for them), the source, and who sees the dates (members only, or everyone). "Show me the dates" reads the list and saves nothing; "Switch on" makes one holiday calendar for the organisation and checks at once; the daily outside-calendar job keeps it up to date. Check now, Change, Pause and Switch off and delete are on the page.
- Sources: the UK government's bank holidays list (England and Wales, Scotland or Northern Ireland) is built in and always chosen first for the UK; an official calendar (.ics) address or a data service an administrator describes; a general list (OpenHolidays, only the countries it names) only where no official source is built in and the administrator ticks "I know of none".
- A bad, cut, empty or failed answer removes nothing; a year the source does not hold keeps what it had. The event page of a holiday shows a "Public holiday" badge and takes no answers.
- Admin, Integrations, Geocoding keeps an optional Ordnance Survey key (own, or the installation's), sealed and never shown again. It is used by the Ordnance Survey look-ups below.
- Tested on hand-made examples of each list's published shape, and real UK and OpenHolidays answers saved on 25 December 2026 were read once; no installation has made a live call.
- The licence credit (Open Government Licence v3.0 for the UK list, Open Database License for OpenHolidays) is in each holiday's description and at the foot of pages, newsletters, year planner prints and API answers that list it. It is also shown where only the title and date are: the public website feed, page and countdown, the public event page, calendar files and feeds, and the single-event API answer.

## UK government services (D-291, D-292)
- Admin, Integrations, UK government services: one page for the bank holidays list, GOV.UK search, GOV.UK page details and the two Ordnance Survey postcode look-ups (place names free, addresses paid). Everything is off until an organisation's administrator switches it on; whoever runs the installation can withhold any service from every organisation (the stricter choice wins). The page lists the other services in the three families with the plain reason none is offered.
- None is sent a member's details. The two Ordnance Survey services are sent the organisation's postcode (a home's, if the organisation is run from one) and the key, only when somebody presses a button. The paid look-up uses only the organisation's own key unless the installation shares its key, and is asked at most 20 times a day for each organisation.
- Documents: "Add a GOV.UK page" searches GOV.UK and saves a page as a link that keeps when GOV.UK last changed it; "Check for changes" says if it changed, moved, was withdrawn or is gone. Nothing is checked by itself.
- Calendar, Public holidays: "Suggest my nation" turns the organisation's postcode into a suggested UK nation (a Northern Ireland postcode is known from its letters; otherwise the free Ordnance Survey service is asked, and the paid one only if that finds nothing). It suggests only, saves nothing and keeps no postcode.
- "Check for changes" on a GOV.UK page is limited to 200 a day for each organisation; the paid Ordnance Survey Places look-up to 20 a day.
- Help, UK Government Services explains all of it for administrators. Tested on hand-made answers, a stand-in server and real GOV.UK content answers saved on 25 December 2026. No installation has made a live call, no Ordnance Survey success answer has been seen, and no GOV.UK "no longer there" page has been seen.

## Whole-portal review features (#1263)
- Forms keep what was typed after a refusal (prayer, task, event suggestion); locked browser drafts on three forms; "unsaved changes" question.
- Page links, task filters and search on long lists; search on documents and groups; previous and next photo and multi-photo upload.
- Rota: weeks picker and a private calendar link; printable copy of "My data".
- Room booking form lists that day's bookings (times only unless the organisation chooses more).
- Admin: History filters and CSV export, error-log batch resolve, user filters, Jump to, role filter; backup dates on the organisation's clock; "Changed" mark and "Go back" in Settings, Advanced.
- Admin, Maintenance: sign everybody out, make everybody choose a new password, change the encryption key.
- Dashboard tile descriptions, welcome card, no-apps message; Help search; twenty Help guides; one shared message box on every page.

## Adventist church list and Catholic calendar (D-298, D-299)

- Admin, Integrations, Church list (Adventist churches): accept the published list, show "Our place in the church" to members. Off by default; nothing about members is sent.
- Admin, Calendar, Catholic liturgical calendar (churches): feast days for the United States, Canada, Italy, the Netherlands or the Vatican; preview first; weekly check; off by default. None for the United Kingdom or Ireland.

