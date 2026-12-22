# Plan: UK government services, one connection area (D-291, for 1.6.0)

Written 22 December 2026 on `feat/settings-delegation` at `9c81166`; the owner's answers and OS Data Hub added the same day. Nothing here is built.
**In one sentence:** a small library that can be lifted out (`web/_core/ukgov/`) knows how to ask each service and
read its answer; one portal class decides whether an organisation may use it and with which key; one page shows it all.

**The size recommended:** the three catalogue families list **17** services. Build **5**, list **12** with the plain
reason why not. The five are bank holidays, GOV.UK search, GOV.UK pages, OS Names and OS Places (paid, so off until chosen).
None of the five sends a member's details. The two that would (Notify, Pay) are for public bodies.

## 0. What was read, and what was not

| Read directly | How |
|---|---|
| The catalogue's own list, all 17 rows | `curl https://raw.githubusercontent.com/co-cddo/api-catalogue/main/data/catalogue.csv` (repository at `799a200`, 16 Dec 2026), filtered on the three providers |
| The program that answers `/bank-holidays.json`, and its data | clone of `github.com/alphagov/frontend` at `7d784c6`, 22 Dec 2026 |
| GOV.UK Content API guide, Search API guide, Notify guide, Pay guide | clones of `alphagov/govuk-content-api-docs` `1f5f249`, `search-api` `c71f8da`, `notifications-tech-docs` `bf56f89`, `pay-tech-docs` `c083c44` |
| Ordnance Survey's own Python and JavaScript clients | clones of `OrdnanceSurvey/osdatahub` `91e4fb2`, `osdatahub-js` `450aede` |

**Not reachable from here:** every live service (`www.gov.uk`, `api.os.uk` and `api.notifications.service.gov.uk` all gave
`CONNECT tunnel failed, response 403`), and `www.api.gov.uk` and `docs.os.uk`. Facts marked **(search)** come from a web search
quoting the named page, not from the page itself.

**Gate 0, before a builder starts on that service:** somebody with access saves one real answer per service, with
its date and address, to `tools/fixtures/ukgov/`, and reads the terms. A service whose Gate 0 is not done ships as
"not yet available". The page must never offer a switch that has not been tried once against the real thing.

### Corrections this gives the public-holidays plan (tell its builders)
1. **UK list, exact shape, now known from its source.** An object keyed `england-and-wales`, `scotland`,
   `northern-ireland`; each holds `division` and `events` (`Calendar#as_json`, `Division#as_json`). There is no
   `divisions` wrapper in the answer (that is GOV.UK's internal file). The live answer still needs saving.
2. **It is not "a year or two ahead".** The data runs from **2021 to 2029** in all three nations. Its window rule
   (nothing removed outside published years) still holds.
3. **The `.ics` ids hold the date and the title, not a position** (`IcsRenderer#uid`). JSON is still the better
   choice, because a renamed holiday would get a new id.
4. **OS Places is not free** (section 2). **OS Names is**, and gives the country of a British postcode.

## 1. What is already there (each checked)

| Fact | Command |
|---|---|
| The mail library is the pattern: own namespace, own loader, an allow-list check that proves itself on planted files | `sed -n 1,140p tools/maillib/tests/stands-alone.php`; `web/_core/maillib/autoload.php` |
| `SafeFetch::get()` **cannot send a header**; `post()` can, but **throws the answer away** | `web/_core/SafeFetch.php`, `DEFAULT_OPTIONS` and the note above `post()` |
| An organisation's own settings row already wins over the installation's | `web/_core/bootstrap.php:592-634` |
| The installation's layer can be read apart | `InstallationSettings::value()` |
| The privacy pages print `OutsideServices::NAMED` and `USED_BY_ORGANISATION`; a gate fails on any unlisted host | `check_outside_hosts_named.py` |
| Documents already stores a link with its service name | `tblDocuments.kind`, `linkUrl`, `linkService`; `DocumentLinks::check()` |
| `Geocoder` sends homes and public places; its default is `home` | `web/_core/Geocoder.php:143` |
| `SafeFetch` ignores proxies, so `tools/https-standin.php` cannot stand in | note above `SafeFetch::get()` |

## 2. Every service in the three families

"Person's details" means what would leave the portal about somebody. All of these are asked by the portal's server.

### Build now
| Service | What it is for here | Sent | Key and cost | Limits and reliability | Effort |
|---|---|---|---|---|---|
| **Bank Holidays** (GDS) `www.gov.uk/bank-holidays.json` | The holidays feature's UK source | Nothing but the request. **No person's details** | None, free | GOV.UK lets others keep it an hour (`set_expiry 1.hour`); we ask daily | Small; the reader moves here from the holidays plan |
| **GOV.UK Search** `www.gov.uk/api/search.json` | "Add a GOV.UK page" in Documents: find the Gift Aid, DBS or safeguarding page | The words an administrator types. None intended; the box says "do not type anybody's name" | None, free | Rate limit not stated in its guide. Unknown parameters are refused with 422 | Small |
| **GOV.UK Content** `www.gov.uk/api/content/<path>` | The page's title, when GOV.UK last changed it, whether it was withdrawn | The path of a public page. None | None, free. "You do not need to authenticate" | 10 requests a second per client. The guide says some pages are not yet available through it | Small |
| **OS Names** `api.os.uk/search/names/v1` | Which nation a postcode is in, free. The first aid for "Suggest my nation" | **The organisation's postcode only** | A key. Free and unlimited on every plan (search: ordnancesurvey.co.uk/products/os-names-api). **Conflict:** OS's own Python guide says it needs a "premium" key. Gate 0 settles it | 600 a minute per project (search). **Great Britain only, no Northern Ireland** | Small |
| **OS Places** `api.os.uk/search/places/v1` | The aid the owner named (D-288, D-290) | **The organisation's postcode only** | A key. **£0.0294 per request plus VAT, and the £1,000 free allowance does not cover it**; part is invoiced ahead each quarter (search: osdatahub.os.uk/plans). Public-sector members: free | 600 a minute per project (search). OS itself says it may not suit Northern Ireland (search: docs.os.uk) | Small |

An organisation run from somebody's house has a home as its postcode. The page and the privacy words must say so.
**Never sent to Ordnance Survey: a member's address, a house number, a name.** The library accepts only a full UK
postcode for these two, so passing anything else is refused before a request is made.

### List with the reason, do not build
| Service | Words the page shows, in short | Why, for us |
|---|---|---|
| **GOV.UK Notify** (e-mail, texts, letters) | "Only for public bodies." | Charities and housing associations are not among those who may use it (search: notifications.service.gov.uk/features/who-can-use-notify). It would receive names, numbers and message text. Every message must fit a template made in Notify, so it could not simply replace our mail and text routes. Would need a signed header, which `SafeFetch::get()` cannot send. **If a public-body customer appears:** a new text-message provider inside `Sms`, never a second way of sending, with its own review |
| **GOV.UK Pay** | "Only for public bodies." | For the public sector; commercial use is barred (search: payments.service.gov.uk/using-govuk-pay). Would be a provider inside `Payments` |
| **GOV.UK Organisations** | "Lists government departments. Nothing in this portal uses it." | No use found |
| **Data.gov.uk** | "Finds published data sets. Nothing in this portal uses it." | No use found |
| **OS Maps**, **OS Vector Tile** | "Not available yet: a map drawn with it would show the key to everybody who looks." | The **browser** would fetch the squares, giving Ordnance Survey each viewer's internet address, with the key visible in the page. OS says to keep keys out of public pages and suggests going through your own server (search: docs.os.uk). Our maps already work without a key. If ever built, `OutsideServices::allowsEventPlaceMap()` and D-120/D-128 decide who sees one |
| **OS Features**, **OS Linked Identifiers** | "For map-making and data work. Nothing in this portal uses it." | No use found |
| **OS Download** | "Copies whole data sets. This portal asks for one place at a time instead." | See section 2a |
| **OS OAuth 2** | "A way of signing in to the other Ordnance Survey services, not a service of its own." | Only useful for OS Maps in a browser |
| **Statistics.gov.scot** | "Being replaced by data.gov.scot." | The Scottish Government says data.gov.scot will replace it; no end date found (search: data.gov.scot/help). Building on it now is work to throw away |
| **GeoNetwork (Scottish spatial data)** | "A catalogue of map data. Nothing in this portal uses it." | No use found. It holds descriptions of data sets, not places |

### 2a. OS Data Hub (https://osdatahub.os.uk/data), assessed as the owner asked
**It is not another source beside the Ordnance Survey rows above. It is the front door to all of them:** where an account and keys are
made, and where data sets are downloaded. So it gets no card of its own; the Ordnance Survey group explains it and links to it.
| Question | Answer |
|---|---|
| What it offers | The eight services above, newer ones (NGD: detailed buildings, roads, postcodes), and downloads. The free ones (OpenData, Open Government Licence) include Boundary-Line (council and ward edges), Code-Point Open (every British postcode, with a country code) and OS Open Names (search: docs.os.uk) |
| Plans | OpenData: free for anyone, any use. Premium: also free up to £1,000 of paid data a month, then charged; **OS Places never counts towards that**. Public Sector: free to members (search: osdatahub.os.uk/plans) |
| Limits | 600 requests a minute for each service in a live project, 50 in a development one, which may not be used live (search) |
| **One key for Places, Names and Maps?** | **Yes in principle:** a project has one key, and several services can be added to it (search: docs.os.uk, getting started with an API project). That these three can sit together is not stated in so many words: Gate 0. A key works only for services added to its project, so "key refused" must say "check this service is added to your project" |
| Terms; personal data | Credit OS conspicuously; do not pass access on to others, except open data (search: OS API terms). Only the postcode we ask with is sent |
| **Recommendation** | **Build now:** its OS Names and OS Places, through one key. **List, not built:** Maps, Features, the rest. **Downloads: not in this build.** Open data needs no key (`osdatahub/README.md`), but Code-Point Open is 153 MB of text, reissued four times a year (search), to answer a question one free request answers. Worth revisiting only if a customer must not send even a postcode out |

**Not in these three families** (checked in the CSV), so not on the page: GOV.UK One Login and GOV.UK Forms (absent
altogether); Companies House (listed under its own name); any charity register; postcodes.io. One Login's own pages limit it
to central government services (search: sign-in.service.gov.uk), so it is no route for members to sign in.
**There is no Scottish holiday or place service in the catalogue;** Scotland's bank holidays are in the GOV.UK list.

## 3. Design

### 3.1 The library, `web/_core/ukgov/`, namespace `MWBM\UkServices`
Not named `govuk`: it is ours, not the government's, and nothing on the page may look official or use a crown or GOV.UK logo.
- `autoload.php`, the same shape as the mail library's.
- `src/Fetcher.php`: an interface with one method, `get(address, maxBytes, seconds, redirects): Answer`. The
  application supplies it; the library opens no connection.
- `src/Answer.php` (`status`, `body`, `reason`) and `src/Outcome.php` (`ok`, `word`, `data`). **An Outcome never holds
  the address,** because Ordnance Survey's key travels in it. Words: `ok`, `no-key`, `key-refused`, `not-found`, `too-many`,
  `too-slow`, `unreachable`, `not-understood`, `not-valid`.
- `src/Catalogue.php`: the 17 services: key, name, family, `built` or a reason, whether a key is needed, cost, limits, what is
  sent. The page prints these words and writes none of its own.
- `src/BankHolidays.php`, `src/GovUkSearch.php`, `src/GovUkContent.php`, `src/OsNames.php`, `src/OsPlaces.php`. Each: a fixed
  https address as a constant, one method that asks, one `parse()` that can be tested alone, and `test()`.
- `src/Postcode.php`: "is this a full UK postcode", used by both OS classes.
- **It holds no setting, key, database, session, log, clock or portal class.** Keys arrive as a parameter marked
  `#[\SensitiveParameter]`.
- **What it returns about nations:** `england`, `wales`, `scotland`, `northern-ireland`, `outside-uk`, `mixed` or `none`. Turning
  that into one of the three holiday lists is the holidays feature's job.
- **Reading rules:** an answer that is cut, is not JSON, or lacks a field it needs is `not-understood`, never a
  half answer. `BankHolidays::parse()` keeps the holidays plan's section 2.6 rules: one bad entry refuses the whole.
- `GovUkContent` accepts only a path on `www.gov.uk`: starts with one `/`, no `..`, `//`, `?`, `#`, `\` or `%`.
  It takes plain text only, never the page's HTML.

**The stands-alone check.** Move the reader out of the mail library's test into `tools/stands-alone-reader.php`, which takes
a namespace, the allowed functions and classes, and a fixtures folder. The mail check then calls it with exactly
today's lists; its planted files prove nothing was lost. Copying its 561 lines would give two readers that drift apart.
The new list adds only what is needed (`json_decode`, `checkdate`, `http_build_query`, `mb_substr` and similar).

### 3.2 The portal's side, `web/_core/UkGovServices.php`: the ONE place that decides
| Setting | Level | Meaning |
|---|---|---|
| `ukgov.<service>.withheld` | installation only, global administrator | `1` = no organisation here may use it. Seeded `0` |
| `ukgov.<service>.enabled` | the organisation's own row only | Seeded `0`; `1` = on. **An installation-wide `1` is ignored**, so nobody can switch it on for everyone |
| `ukgov.os.apiKey` | organisation's own, else installation's (D-290) | Secret, sealed by `SecretSettings::seal()`. One key for both OS services |
| `ukgov.osPlaces.shareKey` | installation only | Seeded `0`: **the paid service uses the organisation's own key only.** `1` lets organisations spend on the installation's key |

- `whyNotAllowed($db, $siteId, $service)`: withheld beats enabled (the stricter level wins, as D-013); a service not
  marked `built` is always refused. A setting that cannot be read is a refusal. Missing rows mean off.
- `keyFor()` says whose key it is. **An organisation's own key that cannot be opened is a problem to report, never a quiet
  fall-back** to the installation's key: that would spend another party's money.
- For OS Names an organisation without a key reads "This installation's key will be used", never any part of it.
- Clearing: an empty box keeps the stored key; "Remove our key" **deletes** the row, so the fall-back works again.
- `fetcher()` wraps `SafeFetch::get()`: https only, 15 seconds (8 for OS), 1 MB, purpose `government service`. **No redirects for
  Ordnance Survey** (a redirect would carry the key); up to two for GOV.UK, which documents them.
- It refuses to reach a real service from a `selftest_` database unless a stand-in is set, as `ExchangeRates` does.
- `lockedInGeneralEditor()`: every `ukgov.*` name, so the rules cannot be gone round on the general Settings page.
- **OS Places costs money per press.** It is asked only by a button, and at most **20 times a day per organisation**
  (`RateLimiter`; owner, 22 December), about 60p at the price found. The page names the price, its date, and "check Ordnance Survey's own page". This
  is a count, not a priced spend, so `ProviderSpend` is not touched.

### 3.3 The page, `admin/integrations/uk-services`
Admission: `App::isAdmin()`, like the Mailercloud page beside it. No new capability: it holds a key and decides
what leaves the portal, which D-017 does not ask to be handed out. The installation parts need a global administrator.
- Three groups: Ordnance Survey, Scottish Government, GOV.UK. Each service is a card (no `<table>`): what it does **here**, who
  contacts it, what is sent, whether it is about a person, cost, limits, a link to its page in the government's catalogue, and
  its state in words: "Off", "On", "On, but there is no key", "Withheld by whoever runs this installation", "Not available: ...".
- Services not built have no switch. The page opens with: "We are not part of the government, and none of this is needed
  for the portal to work."
- **Test the connection** says first exactly what it sends: a fixed public example postcode, never the organisation's. OS Places' button
  adds "this costs about 3p" and counts towards the 20. The result is a sentence and is not kept. It works while the service is off,
  because the administrator pressed it; it is refused while withheld.
- Opening the page contacts nobody. Ordinary form posts with a form token; no new script. Shown whatever the organisation's country is, saying "UK organisations only"; never hidden silently, no country built in.

### 3.4 The features on top
1. **Public holidays** uses `bankHolidays`. **One press, not two:** its "Switch on" also turns this service on and says so.
   Switching the service off here pauses the UK list's checking; the dates stay, and both pages say why.
2. **"Suggest my nation"** (holidays page) asks **OS Names first**, then OS Places if that is on, has a key and Names found
   nothing. Both optional; postcode areas remain the starting guess. `BT` never needs asking.
3. **"Add a GOV.UK page"** in Documents: search, choose, save as an ordinary link document whose service is `govuk`. It keeps when
   GOV.UK last changed the page and when we looked; an administrator can press "Check for changes", which may answer "changed",
   "withdrawn by GOV.UK" or "no longer there". Members see the title, "GOV.UK", and the date. Nothing checks by itself in this
   version, and the page says so. Without this feature the two GOV.UK connections would be switches that do nothing.
   Not reused: the "you also need access there" note, which is untrue of a public page.

**Later, not now:** OS Names as a source for `Geocoder`, for venues only. `Geocoder` treats an unnamed address as a home, OS
Names answers in National Grid numbers that need converting, and OpenStreetMap already does this job.

### 3.5 Privacy, erasure, backup
- `USED_BY_ORGANISATION` gains two entries, both `from: server`, `setUp: both`:
  - `govUkInformation` (`www.gov.uk`): the published list of bank holidays, and the words an administrator searches for. Nothing
    about members.
  - `ordnanceSurvey` (`api.os.uk`): the organisation's postcode, when an administrator presses the button. "If the organisation
    is run from somebody's home, that is the postcode of that home."
  - `documentLinks` gains GOV.UK: a member's own browser goes there when they click.
- Credit lines: "Contains public sector information licensed under the Open Government Licence v3.0" and "Contains OS data © Crown
  copyright and database rights [year]" beside each result. Exact words: Gate 0. OS wants its credit in a conspicuous place (search).
- **Activity log:** service name, on/off, whose key, one outcome word. Never a postcode, search words, address or key.
- **Erasure, account merge:** no column naming a person is added. **Backup:** ordinary settings; a key follows the existing
  secret-setting rules. Key rotation covers it as a setting: prove it, do not assume it.

## 4. How this and the holidays plan fit, with no rework

Recommended order: finish stay-signed-in, then **U1, U2**, then holidays P1 to P5, with **U3** beside them and U4 last.
If holidays P1 has started, U1 still goes first (no migration). Holidays changes these lines of its own plan:
- P1's `HolidaySources` calls `UkGovServices::bankHolidays()` for `GB`: it adds no `www.gov.uk` address or reader. It
  keeps identity, window, removal, the general list, official addresses and described data services (D-290).
- `HolidayPlace` calls `UkGovServices::nationForPostcode()`; it holds no Ordnance Survey code.
- **P3 (the key on the Geocoding page) is dropped,** as is the setting `geo.osPlaces.apiKey` from its section 2.5.
- Its two `www.gov.uk` and `osPlaces` privacy entries are dropped (they are here); it adds only OpenHolidays.
- Its HTTPS stub is built once, in U2, as `tools/https-source-stub.php`.

## 5. Packages (no two share a file while running at the same time)

**U1, the library and its words**
- New: `web/_core/ukgov/**`; `tools/ukgov/README.md`, `tools/ukgov/tests/run.php`, `tools/ukgov/tests/stands-alone.php` and its fixtures;
  `tools/stands-alone-reader.php`; `tools/audit-checks/check_ukgov_stands_alone.py`; `tools/fixtures/ukgov/*` (Gate 0 answers)
- Change: `tools/maillib/tests/stands-alone.php` (calls the shared reader); `web/_core/OutsideServices.php`;
  `tools/audit-checks/check_outside_hosts_named.py` (its counts per file); `.github/workflows/pr-security.yml` and
  `.github/workflows/portal-selftests.yml`; `tools/run-all-selftests.sh` (also lists U2's and U3's tests' names when they exist)

**U2, the portal's class, the settings and the page** (after U1)
- New: `web/_core/UkGovServices.php`; `web/_apps/admin/integrations/uk-services/index.php`, `save.php`, `test.php`;
  `web/_sql/NNN_uk_government_services.sql`; `tools/https-source-stub.php`; `tools/ukgov-services-selftest.php`
- Change: `web/_sql/full_schema.sql`; `web/_core/data/settings-{schema,labels,defaults}.php`;
  `web/_apps/settings/save.php` and `web/_core/SettingsRowRule.php` only if the lock needs it; `web/_apps/admin/integrations/index.php`; `tools/settings-locks-selftest.php`
- **Migration number: the next free one when it lands** (507 is reserved for holidays; run `ls web/_sql | sort -V | tail`).
  Contents: 5 `withheld` and 5 `enabled` rows, `shareKey`, the empty secret key row, routes `admin/integrations/uk-services`, `/save`, `/test` (all
  protected), its own mark in `tblMigrations`. The same rows, routes and mark in `full_schema.sql`. Safe to run twice.

**U3, a GOV.UK page in Documents** (after U2; may run beside the holidays packages except holidays P1, which shares the schema and `OutsideServices`)
- New: `web/_apps/documents/govuk/index.php`, `save.php`, `recheck.php`; the next free migration (three empty-able columns on
  `tblDocuments`: `sourceChangedAtUtc`, `sourceCheckedAtUtc`, `sourceState`; three protected routes; its mark); `tools/govuk-documents-selftest.php`
- Change: `web/_sql/full_schema.sql`; `web/_core/DocumentLinks.php` (`www.gov.uk` matched whole); `web/_apps/documents/index.php`;
  `web/_apps/documents/api/list.php`; `web/_core/api-spec.json` (the new `govuk` value); the `documentLinks` words in `OutsideServices.php`
- Admission: `App::isAdmin()`, as `documents/upload.php`. `documents.link` is for a person's own account files: not widened.

**U4, words** (last)
- New `web/_apps/help/uk-services.php` (needs its route in U2's migration); change `help/admin-integrations.php`, `RELEASE-NOTES.md`,
  `CHANGELOG.md`, `FEATURES.md`, `DEV_NOTES.md`, `docs/INSTALL.md` (two hosts the server must reach), `.claude/CLAUDE.md` and
  `.OpenAI/CONTEXT.md` together, `.claude/HANDOFF.md`. U1 to U3 write their lines to `.claude-work/notes-ukgov-uN.md`.

## 6. Tests

**Without a web server** (`tools/ukgov/tests/run.php`, a pretend `Fetcher`): each saved real answer; cut, empty, HTML, wrong
type, deep nesting; 401, 403, 404, 429, 500, too slow; postcodes good, bad, lower case, a whole address (**refused, no request**);
nations E, W, S, N, L, M, J, mixed; hostile GOV.UK paths; the key never appears in an Outcome, a message or an exception.

**Over HTTP** (`tools/ukgov-services-selftest.php`, `tools/govuk-documents-selftest.php`): the real pages against
`tools/https-source-stub.php`, a real HTTPS server on 127.0.0.1 with a certificate signed by a throwaway authority; the
portal is pointed at it by `SafeFetch::$testResolverOverride`, with certificate checks on. It records each host, path and time.
**Prove the stub first:** nobody has combined these two here.

| # | Drive | Expect |
|---|---|---|
| 1 | Fresh install; open the page | everything off; **the stub saw nothing** |
| 2 | Member; another organisation's administrator; no token | refused, nothing written, nothing sent |
| 3 | Switch on; then the installation withholds it | works; then refused on the page **and** when the feature asks |
| 4 | An organisation's administrator posts `withheld`, or an installation-level `enabled` | refused with the reason, recorded |
| 5 | Installation-wide `enabled = 1` put in by SQL | still off for everyone |
| 6 | No key; installation key; own key; own key removed | right key at the stub each time |
| 7 | Own key damaged in the database | says so; **the installation's key is not used** |
| 8 | Two organisations with two keys; OS Places with only the installation's key, `shareKey` 0 then 1 | never crossed; refused, then works |
| 9 | Search pages, both logs, activity, error table, database for key, postcode and search words | key only sealed; others nowhere |
| 10 | Test button for each service: good, 401, 429, down, slow, redirect | right sentence; the key is not sent on after a redirect; only the example postcode is sent |
| 11 | 21st OS Places request in a day | refused, no request |
| 12 | A service marked not built, posted by hand | refused |
| 13 | General Settings page tries every `ukgov.*` name | refused |
| 14 | Settings rows missing (files landed, migration not run) | off, no error page |
| 15 | Search GOV.UK, add a page, change, withdraw, remove it at the stub, press Check | right words; a failed check keeps the old facts |
| 16 | A search result whose title holds `<script>` and whose link leaves `www.gov.uk` | shown as text; link refused |
| 17 | Rotate the installation's secret key | the OS key still opens |

**Planted faults, each to turn a named check red:** read the merged `enabled`; ignore `withheld`; fall back when the own key is
damaged; allow redirects for OS; put the address in the Outcome; accept any text as a postcode; test with the organisation's postcode;
drop the daily limit; drop the lock in the general editor; name a portal class in the library; call `getenv` in it; match
`www.gov.uk` by its ending (`evil-www.gov.uk`); print the title without escaping; a switch on a service not built.

**Also run:** the mail library's own tests (its check moved), holidays, outside-services, settings-locks, settings-schema, safefetch,
documents and linked-files, privacy-page, help-pages, key rotation, backup-restore, every script in `tools/audit-checks/`, and the migration
harness on all five engines. This container has PHP 8.3.6 and no Docker: PHP 8.4/8.5 and the harness need another machine.

## 7. Risks
1. **Second-hand facts about Ordnance Survey.** Gate 0 settles them.
2. **OS terms on sharing a key.** Search says the general terms bar passing access to third parties, with an exception for open data.
   A hosting company's one key serving many customers must be read against that before the installation key is offered for OS Places.
3. **Moving the mail library's check** could weaken it. Its planted files must give the same results before and after.
4. **Looking official.** No crown, no GOV.UK styling, and the sentence in 3.3.

## 8. Brief for the independent check (a fresh Opus agent that built none of it)
Protected arm, because keys and details can leave the portal: up to D-204's three rounds, real harm blocks.
1. Make anything but a postcode, search words or a GOV.UK path leave the portal. Read the stub's log, not the code.
2. Find a key anywhere: page, address, log, error table, activity, exception, redirect, backup's words, data copy.
3. Make one organisation use another's key, or the installation's when it should not.
4. Switch something on, or keep it on, against the installation's `withheld`; include direct posts and SQL-made rows.
5. Compare both privacy pages, and every sentence on the page, with what the stub received. **Print the real sentences.**
6. Try to get a harmful link or HTML from a hostile GOV.UK answer onto a member's screen.
7. Prove the library stands alone (copy it out, run its tests, plant five ways of reaching the portal) and the mail library's check still catches all its planted files.
8. Upgrade from 505 and install fresh, compare; then run with the migration not applied.
9. Plant the faults above again, and two of your own.

## 9. The owner's answers, 22 December 2026 (nothing is left to ask before building)
- **Ordnance Survey:** the free OS Names first; OS Places kept available, off, with the organisation's own key and 20 look-ups a day.
- **Notify and Pay:** no customer is a public body now. Both are listed with that reason; no code is built.
- **For later, not built: a "Government" kind of organisation, "GovMS",** beside ChurchMS and the other presets in
  `web/_core/brand-defaults.php`. A council, state school or NHS body could then use Notify (inside `Sms` and the mail routes) and Pay
  (inside `Payments`), each with its own privacy review. The kind chosen must never be the test of who qualifies: GOV.UK decides
  that by giving out a key. **Raise as its own issue;** `gh` could not sign in from here, so none was raised.

**Search pages relied on (not opened):** [OS plans](https://osdatahub.os.uk/plans), [OS project keys](https://docs.os.uk/os-apis/core-concepts/getting-started-with-an-api-project), [OS Names product](https://www.ordnancesurvey.co.uk/products/os-names-api), [Code-Point Open supply](https://docs.os.uk/os-downloads/products/areas-and-zones-portfolio/code-point-open/code-point-open-overview/product-supply), [OS rate limits](https://docs.os.uk/os-apis/core-concepts/rate-limiting-policy), [OS sign-in to services](https://docs.os.uk/os-apis/core-concepts/authentication), [OS Names, find](https://docs.os.uk/os-apis/accessing-os-apis/os-names-api/technical-specification/find), [which OS address product](https://docs.os.uk/more-than-maps/using-addressing/which-address-product-should-i-use), [OS terms](https://osdatahub.os.uk/legal/apiTermsConditions), [who can use Notify](https://notifications.service.gov.uk/features/who-can-use-notify), [using Pay](https://payments.service.gov.uk/using-govuk-pay/), [One Login](https://www.sign-in.service.gov.uk/getting-started/public-beta), [data.gov.scot change](https://data.gov.scot/help/getting-started/what-has-changed-from-statisticsgovscot), [reusing GOV.UK](https://gov.uk/help/reuse-govuk-content).
