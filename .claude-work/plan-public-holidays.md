# Plan: public holidays in the Calendar (D-288, for 1.6.0)

Written 22 December 2026 on `feat/settings-delegation` at `8526582`. Nothing here is built.
**In one sentence:** a public-holiday source is one more row in `tblExternalFeeds`, so the outside-calendar code
(#514) keeps doing the writing, removing, visibility, locking and history. New code only chooses the place, reads
the lists, and decides which years may be tidied.

## 0. Before anybody builds

**No source could be read from this session.** `curl` to www.gov.uk, www.api.gov.uk, date.nager.at,
openholidaysapi.org, docs.os.uk and api.os.uk all gave `CONNECT tunnel failed, response 403` ("this session's
network settings don't allow this host"). What follows about them comes from a web search (second-hand) or from
memory, and is marked. **Gate 0:** someone with access saves one real answer per source to
`tools/fixtures/holidays/` with its date and address, and reads the terms. A builder must not write a reader
from this page alone.

| Thing | What I believe | Basis |
|---|---|---|
| UK list | `https://www.gov.uk/bank-holidays.json`; keys `england-and-wales`, `scotland`, `northern-ireland`, each with `division` and `events` of `title`, `date`, `notes`, `bunting`; published only a year or two ahead | address, names and range: search. Exact nesting: memory (one search result speaks of a `divisions` wrapper: check) |
| UK `.ics` files | `www.gov.uk/bank-holidays/england-and-wales.ics` is named in `tools/safefetch-selftest.php:940`; event ids there may contain a position number, so they could shift when old years drop off | address: that test; ids: memory only, and the reason the JSON is preferred |
| OS Places | `https://api.os.uk/search/places/v1/postcode`, key as `key=` in the address, `dataset=DPA,LPI`; `COUNTRY_CODE` E, W, S, N, also L, M, J | search. **Whether Northern Ireland is really covered, the price, and a WGS84 option on `nearest` are not established** |
| Nager.Date | 100+ countries. **v3 ends 31 January 2027** (its own repository, as reported); v4 must be used. **Its hosted service needs a paid sponsorship for commercial use** (terms quoted by others) | search. Terms page: `nagerholidays.com/legal/termsofservice`, not read |
| OpenHolidays | About 36 countries (most of Europe, Brazil, Mexico, South Africa); ODbL licence, so a credit line; up to three years per request | search, third parties only |

### Questions for the owner (recommended answer first)
- **Q1, which general list?** *OpenHolidays first*, with its credit line. The product is sold, Nager.Date appears
  to charge for that use, and Nager's v3 stops in six weeks. The cost: about 36 countries is not "worldwide", and
  every page must say so. The alternative is Nager.Date v4 with a sponsorship. Both terms must be read first.
  Everything except the general list can ship without this answer.
- **Q2, "any official calendar web address/APIs":** *calendar (`.ics`) addresses only*, plus sources we build in.
  Each API has its own shape, so "any API" cannot be promised; adding a country's official API later is one
  entry and one reader.
- **Q3, which organisation pays for OS Places?** *One key for the installation*, entered by a global
  administrator, like the Google Maps key. It is optional: everything works without it.

## 1. What is already there (each checked)

| Fact | Command |
|---|---|
| Highest migration is 505; the stay-signed-in plan takes 506 | `ls web/_sql \| sort -V \| tail`; `grep -n 506 .claude-work/plan-stay-signed-in.md` |
| A refresh fetches, reads, locks, writes, removes, resolves, records, in one place | `sed -n 376,690p web/_core/FeedImporter.php` |
| It keeps 30 days back and 12 months on, and **soft-deletes everything older** (`startDateTime < windowStart`) | `sed -n 1223,1229p` and `1869,1895p` of the same file |
| A row is recognised by feed + UID hash + date key; an update keeps its number and address | `sed -n 1263,1500p` of the same file; key `uq_event_external_identity` |
| A whole-day event is stored 00:00:00 to 23:59:59 | `sed -n 5282,5289p web/_core/IcsReader.php` |
| The claim is per calendar, 24-hour checks are allowed (15 to 10080 minutes) | `FeedAdmin::validateCalendarForm()` |
| The job is `cron/import-feeds`: every 15 minutes, token `feeds.cron_token`, overdue after 6 hours | `docs/INSTALL.md:484`; `ScheduledJobs::JOBS` |
| `SafeFetch::get()` sends product name + purpose, no address and no e-mail; has size, time, https-only and redirect limits; its log names only the host | `sed -n 1454,1466p`, `1603,1620p web/_core/SafeFetch.php` |
| The country is `Countries::ofOrganisation($siteId)`; the postcode is `org.address.postcode`, **an organisation's own row** | `sed -n 526,531p web/_core/Countries.php`; `organisation/save.php:773` |
| The year planner already shows a category as coloured text, naming "Bank Holidays" as the example | `web/_apps/calendar/views/year.php:111` |
| ...and month and day views use the category colour too | `grep -n categoryColor -r web/_apps/calendar/views` |
| None of the outside hosts is in the code yet | `grep -rnwiE "nager(\.date)?\|openholidays\|api\.os\.uk\|bank-holidays" web tools`: only that one test line |
| The existing pages admit `EventVisibility::isAdminOfSite()` | `web/_apps/admin/calendar/feeds.php` |

## 2. Decisions in the design

**2.1 Same table, same job.** A separate job would need a new address, token, `ScheduledJobs` entry, an overdue
figure, a line in `INSTALL.md`, and *every existing customer adding a line to their scheduler*; until they did,
nothing would arrive. A step in the mail job (as `ExchangeRates` does) would put event writing outside
`FeedImporter`. A feed row costs nothing: `import-feeds` already picks up anything due. So **no new cron address,
token or overdue figure**. Holiday rows get `fetchEveryMins = 1440`: one request a day per organisation, at the
time of day it was switched on, so customers do not all ask at once.

**2.2 New columns on `tblExternalFeeds`** (migration 507, "next free" after stay-signed-in):
- `holidaySource ENUM('uk-official','official-address','general-list') NULL`: NULL means an ordinary calendar.
- `holidayCountry CHAR(2) NULL`, `holidayRegion VARCHAR(40) NULL` (`scotland`, or a code from the general list).
- `holidayImportedFor CHAR(64) NULL`: fingerprint of source + country + region (+ address, for the second kind)
  at the last complete import. It is how the importer knows the place has changed.
- `holidaySlot TINYINT GENERATED ALWAYS AS (IF(holidaySource IS NULL, NULL, 1)) VIRTUAL` with
  `UNIQUE (siteID, holidaySlot)`: one holiday source per organisation. Empty values do not clash, which is
  exactly what ordinary calendars need here (#487), and VIRTUAL not STORED because of the CASCADE link.

No column on `tblEvents`: an event is a public holiday when its calendar has `holidaySource`. No new account
column either, so `AccountMerge`, the personal-data catalogue and `DataKinds` need nothing.

**2.3 Which source, in order.** `HolidaySources` holds a small registry, one entry per country with a built-in
official source; today only `GB`.
1. The country has a built-in official source: that one, or an official address if the administrator prefers.
2. Otherwise an official `.ics` address, asked for **first** on the page.
3. The general list only when there is no built-in source **and** the administrator ticks "I know of no official
   address for this place". The handler refuses it for a country in the registry, whatever was posted.

If a later release adds a built-in source for a country using the general list, the next refresh **does not
switch silently** (D-288 says nothing is chosen silently, and a region may be needed): it stops asking the
general list, keeps what is there, and the page and run message say "an official list is now available; confirm it".
Isle of Man, Jersey and Guernsey are their own countries (`IM`, `JE`, `GG`), never "UK".

**2.4 The suggestion.** `HolidayPlace::suggest($siteId)` returns `{country, region|null, why}`. Never pre-ticked:
the page says "We think: Scotland, because the postcode begins EH", and the choice starts empty until confirmed.
- Country from `Countries::ofOrganisation()`. None known: ask, with a link to Admin, Settings, Organisation.
- UK nation, worked out with no outside request: a county/region box naming a nation; then postcode area
  (`BT` Northern Ireland; `AB DD EH FK G HS IV KA KW KY ML PA PH ZE` Scotland; border areas `TD DG CA NE` give
  **no** suggestion; every other known area England and Wales). An unreadable postcode gives none.
- Read the organisation's **own** address rows, not the merged settings, so one organisation is never placed by
  another's address.
- **OS Places is an aid on top**, used only when a key is stored and the administrator presses "Check with
  Ordnance Survey", never on page load. It sends **only the organisation's postcode**; without one, its map
  position (only if Gate 0 confirms WGS84). E and W give England and Wales, S Scotland, N Northern Ireland.
  Mixed codes (a border postcode), J, L, M, or nothing: no suggestion, said plainly.
- No key, refused key, unreachable, or slow (8 seconds): "Ordnance Survey could not be asked; please choose."
  The page always works.
- **No cache is needed:** the confirmed choice is the memory, and each press is one request.

**2.5 The key.** Setting `geo.osPlaces.apiKey`, installation-wide, seeded empty with `isSensitive = 1`, sealed by
`encrypt_setting()`, saved on the existing Admin, Integrations, Geocoding page by a global administrator only.
An empty box keeps the stored key; a separate "Remove the key" tick clears it. The key travels in the address, so
the full address is never logged or shown, `httpsOnly` is on and `maxRedirects` is 0 (a redirect would carry it).

**2.6 Reading a list.** `HolidaySources::fetch($feed, $deadline)` returns
`{ok, status, bytes, body, message}` and `parse()` returns `{complete, occurrences, years, warnings}` in the exact
shape `writeOccurrences()` takes. The fixed addresses are constants there; the row's `url` is only for show and is
never fetched for a built-in source. Fetch rules: https only, 1 MB, 15 seconds, purpose `public holidays`.
- **Complete** only if the JSON decodes, the chosen nation is present, its list is not empty, and *every* entry has
  a real calendar date (`checkdate`, text only) and a non-empty title. One bad entry: the whole answer is refused.
- **Identity:** `uid = public-holiday:<date>:<n>`, date key empty; `n` numbers holidays sharing a day, in
  title order. So a renamed holiday updates in place; one moved to another date is removed and added.
  Known limit: if two share a day and one is renamed or withdrawn they may swap numbers; the day stays right.
  The source is deliberately *not* in the uid: changing Scotland to England and Wales, or the general list to an
  official one, keeps the shared days (and their numbers) and changes only the rest.
- `notes` ("Substitute day") goes into the description; `bunting` is ignored.
- Times are text: `<date> 00:00:00` to `<date> 23:59:59`. No moment is built (#777).
- General list: this year and the next two, one bounded request; keep nationwide days plus those naming the chosen
  region; ordinary public holidays only (no school holidays or observances).
- An official `.ics` address goes through `IcsReader` unchanged, keeping its own uids, with a longer window.

**2.7 Removing: only years the source really published (#645).** For a holiday source:
- The window is 1 January of last year to 31 December two years ahead. **Nothing is removed for being old**, so
  last year's planner keeps its holidays; the existing "older than the window" clause must not run.
- Removal applies only to years with at least one entry in a complete, uncapped answer. A year the source has
  dropped, or has not published yet, is left alone. An empty, broken or cut answer removes nothing.
- When `holidayImportedFor` differs from the present choice, unseen rows **from 1 January this year on** go too,
  otherwise the old nation's or general list's days would sit beside the official ones for years not yet published.
- A new method `removeUnseenHolidays()` does this. `removeMissing()` is not edited.

**2.8 A race that must be closed.** `lockFeed()` re-reads only `feedID, siteID, isActive, fetchEveryMins`. If an
administrator changes the nation while a download is under way, the old nation's days would be written afterwards.
For a holiday row the importer re-reads the three choice columns and `url` under the lock; if they differ it writes
nothing, records no failure, and leaves the row due straight away. (The same gap exists for ordinary calendars
whose address is changed mid-refresh: see "Found".)

**2.9 Who sees them.** `audienceLevel` as for any calendar. The page offers **Members only** (the starting choice,
like a new event of the organisation's own, D-079) or **Everyone**; "groups" stays on the ordinary settings page.
"Also on the public website" shows only with Everyone, and says when the "one tick per event" rule makes it do
nothing (`FeedAdmin::audienceLabel()` already has those words). The portal's own `showOnWebsite` columns are
not used for copied events.

**2.10 How they look.** Switching on finds or makes the organisation's category "Public holidays" (slug
`public-holidays`, text style, one starting colour, changeable at event types) and sets it on the row, so year,
month and day views work unchanged. If the organisation later switches the category off, holidays simply lose
their colour. The event page shows a "Public holiday" badge and **no RSVP box**, and both RSVP handlers refuse a
holiday (a hidden box is not a rule). Hand-made events are never touched: every write and removal names
`externalFeedID`.

**2.11 Switching off** offers the two existing actions: pause (hidden, kept) and remove (deleted).

**2.12 Page.** `admin/calendar/holidays`, linked from Outside calendars; same admission
as those pages (`EventVisibility::isAdminOfSite()`), no new capability: it is another view of a thing those
administrators already control. Steps: place, source, who sees them, **"Show me the dates"** (fetches, writes
nothing), then **"Switch on"**. After: the source, place, last check in words, years held, "Check now", Change.
The general settings editor cannot reach any of it (these are columns, not settings).

**2.13 The rest**
- **Privacy pages:** in `OutsideServices::USED_BY_ORGANISATION`, `lookupsAboutNobody` gains `www.gov.uk` and the
  general list's host with words saying what is sent: nothing about anybody, only the request (for the general
  list, the country and years). A **separate** entry `osPlaces` (`setUp: installation`, `from: server`): the
  organisation's own postcode, which for a very small organisation may be somebody's home, only when an
  administrator presses the button.
- **Erasure:** public dates, nobody's details; `createdByID`/`updatedByID` are already handled (`AccountMerge.php:256`).
- **Backup and restore:** ordinary rows; a restore brings back the old state and the next check corrects it.
  An older snapshot has no new columns, so those come back empty and the source turns into an ordinary calendar
  whose `url` is a JSON file. **It must fail safely**, keeping events, with the message "switch public holidays on
  again". Test this.
- **Before the migration has run:** the importer must not name columns that do not exist. Ask once per run
  (`SHOW COLUMNS`), and treat "none" as an ordinary calendar. Pages answer "run the upgrade first".
- **Activity log:** calendar number, country and nation codes, counts. No postcode, no address, no key.
- **API:** nothing new. Keys receive holidays as they do any copied event; `apiOptOut` still works.
- **Failures:** existing back-off, up to a day; dates stay; the page says when it last worked.

## 3. Packages (files do not overlap)

**Start after stay-signed-in is committed:** its plan (its lines 202-214) edits the same schema, `web/_core/data/settings-*`,
workflow, privacy and document files. P1 lands first. Then P2, P3 and P4 may run side by side; P5 last.
Each writes its document lines to `.claude-work/notes-holidays-pN.md`.

**P1, core and database**
- New: `web/_sql/507_public_holidays.sql` (columns, key, the setting row, routes, its own mark, safe to run twice)
- New: `web/_core/HolidaySources.php`, `web/_core/HolidayPlace.php`, `web/_core/HolidayCalendar.php` (switch on,
  change, preview, status; the ONE place a holiday choice is stored; locks the feed row, and the organisation's row
  when creating)
- Change: `web/_sql/full_schema.sql` (same columns in the same order, setting, routes, mark);
  `web/_core/FeedImporter.php` (holiday branch in `afterClaim()`, `feedRow()`, `windowFor()`, the lock re-read,
  `removeUnseenHolidays()`); `web/_core/FeedAdmin.php` (rows carry `holidaySource`; the ordinary form may not
  change the address or kind of a holiday source, and refuses rather than ignoring);
  `web/_core/data/settings-{schema,labels,defaults}.php`; `web/_core/OutsideServices.php`
- New fixtures: `tools/fixtures/holidays/*`; new `tools/holiday-sources-selftest.php` (no web server needed)
- Routes, all protected: `admin/calendar/holidays`, `admin/calendar/holidays/save`. The two page files must be
  committed with P1's migration or `check_registered_addresses` / the route check goes red: merge P1 and P2 together.

**P2, administrator page**
- New: `web/_apps/admin/calendar/holidays.php`, `web/_apps/admin/calendar/holidays-save.php`
  (actions `preview`, `os-check`, `switch-on`, `change`, `check-now`; token, sign-in and admission on each)
- Change: `web/_apps/admin/calendar/feeds.php` (a "Public holidays" card and badge),
  `web/_apps/admin/calendar/feeds-edit.php`, `web/_apps/admin/calendar/feeds-view.php`

**P3, the Ordnance Survey key**
- Change: `web/_apps/admin/integrations/geocoding/index.php` and `save.php`, `web/_apps/admin/integrations/index.php`
  (the card's status). Prefill nothing; say only "a key is stored".

**P4, calendar display**
- Change: `web/_apps/calendar/event.php`, `web/_apps/calendar/rsvp.php`, `web/_apps/calendar/rsvp-by-link.php`.
  `views/year.php` needs no change: test it instead.

**P5, tests over HTTP, wiring, words**
- New `tools/public-holidays-selftest.php` and `tools/holiday-source-stub.php`; wire both new tests into `.github/workflows/calendar-selftests.yml` and
  `tools/run-all-selftests.sh`
- `web/_apps/help/calendar-imports.php`, `web/_apps/help/calendar.php`, `web/_apps/help/admin-settings.php`
  (check W50 of the feed-admin test pins the first); `web/_lang/{en,cy}.php` only if a menu word is added
- `RELEASE-NOTES.md`, `CHANGELOG.md`, `FEATURES.md`, `DEV_NOTES.md`, `docs/INSTALL.md` (hosts the server must
  reach), `.claude/CLAUDE.md` and `.OpenAI/CONTEXT.md` together, `.claude/HANDOFF.md`

## 4. Tests

**`holiday-sources-selftest.php`** (saved real answers, plus altered ones): three nations; missing nation; empty
list; `2026-02-31`; one bad entry; HTML instead of JSON; cut-off JSON; two holidays on one day; uid stable after a
rename; every postcode-area rule, border areas silent, lower case and no space; the registry refuses the general
list for `GB`; every fixed address is https.

**`public-holidays-selftest.php`** drives the real pages and the real job on a real database.
**`tools/https-standin.php` cannot be used:** it is a proxy, and `SafeFetch` switches proxies off on purpose
(`CURLOPT_PROXY => ''`, `CURLOPT_NOPROXY => '*'`). Write a small stub that *is* an HTTPS server on 127.0.0.1, with a
certificate for the real names signed by a throwaway authority; start the portal with `curl.cainfo` and
`openssl.cafile` pointing at that authority, and set `SafeFetch::$testResolverOverride` (names to 127.0.0.1 and the
stub's port) from a prepend file. `feed-importer-selftest.php:1910` and `feed-admin-selftest.php:2680` set it that
way. Certificate checks and `httpsOnly` then stay on. First thing to prove; nobody has combined the two here.
The stub writes each request's host and path, so "nothing was sent" can be checked.
Also copy `ExchangeRates`' guard that a `selftest_` database never reaches the real source.

| # | Drive | Expect |
|---|---|---|
| 1 | Member, other organisation's administrator, no token | refused, nothing written, no request sent |
| 2 | Open the page | suggestion with its reason, nothing pre-chosen, **no outside request** |
| 3 | Switch on Scotland; run `cron/import-feeds` | Scotland's days, whole-day, category set; year view shows them |
| 4 | Next year appears; one title changes; one date withdrawn | added; same event number; removed |
| 5 | A year missing from the answer; empty; broken; cut; 500; too slow | **nothing removed**, message says so |
| 6 | Scotland to England and Wales | shared days keep their numbers; others go; past years stay |
| 7 | Change of nation while a refresh is held at the download (second process) | old nation's days never written |
| 8 | Members only, then Everyone; signed-out visitor, public website, API key | exactly as an ordinary copied calendar |
| 9 | General list posted for `GB`; posted without the tick | refused |
| 10 | Hand-made event on Christmas Day; an ordinary calendar with its own 25 December | untouched in every step |
| 11 | Ordnance Survey: E, S, mixed, no key, 401, down | suggestion or plain sentence; page still works |
| 12 | Search the page, both logs, run history and database for the OS key and postcode | key never readable; postcode only in the address setting |
| 13 | RSVP to a holiday by form and by link | refused; no box shown |
| 14 | Two organisations, two nations; two "switch on" presses at once | separate; only one row |
| 15 | Organisation in `Pacific/Auckland` and one whose clocks change on a holiday | the day is the published day |
| 16 | Columns missing; columns emptied as after an old restore | no error page, events kept |

**Planted faults, each of which must turn a named check red:** remove in years not published; call `removeMissing()`
for holidays; put the source in the uid; accept a list with one bad entry; drop the lock re-read; drop the `GB`
refusal; drop the RSVP refusal in the handler only; fetch the row's `url` for a built-in source; log the whole
address; read merged settings for the postcode; pre-select the suggestion.

**Also run:** feed-importer, feed-admin, feed-resolver, event-visibility, import-notifier, ics-reader, safefetch,
time-zones, public-website-tick, outside-services, settings-locks, backup-restore, account-merge, gdpr-coverage,
privacy and help pages, every script in `tools/audit-checks/`, and the migration harness on all five engines.
This container has PHP 8.3.6, `mysqld` and `mariadbd`, and no Docker (`php -v`, `which`, `docker ps`): the harness
and PHP 8.4/8.5 need another machine.

## 5. Risks

1. **Building from second-hand facts.** Gate 0 is the answer. A wrong shape fails safely (nothing imported).
2. **The general list's terms.** Not read. Do not ship source 3 until they are.
3. **"Worldwide" that is not.** With OpenHolidays most countries get "no list; give an official address".
4. **Changing `FeedImporter`**, the class that deletes. All holiday paths branch; ordinary calendars must give
   byte-identical results in the existing importer test.
5. **Duplicate days** for customers who already added a holiday `.ics`. The page says so and links to it; it
   removes nothing by itself.
6. **Local extra holidays** (a city's own day) are not in the lists. The page says "add these yourself".
7. **Postcode areas are a rule of thumb**, which is why the administrator confirms.

**Found, not part of this:** an ordinary calendar's address can be changed while its refresh is downloading, and
the old address's events are then written (read in `lockFeed()`, not reproduced). Raise an issue.

## 6. Brief for the independent check (a fresh Opus agent that built none of it)

Arm: rounds until clean, up to D-204's three, because this removes stored data and holds a key. In order:
1. Try to make it **remove or change a hand-made event, another calendar's event or another organisation's event**.
2. Try to make a bad, short, old or hostile answer remove real holidays. Include a valid answer holding only one year.
3. Race a refresh against change of place, pause, remove and a second "switch on", with real processes.
4. Find any way the general list is used where an official source is known, or a nation is stored unconfirmed.
5. Find the key or postcode anywhere it should not be: logs, messages, addresses, history, the API, backups' words.
6. Compare both privacy pages with what is really sent (watch the stub's request log), and every sentence on
   the page with what the code does, printing the real sentences.
7. Prove ordinary calendars are unchanged: the importer test before and after, same rows.
8. Upgrade a database from 505, install fresh, and compare; then run with the migration not applied.
9. Plant the faults above again, and two of your own.

**Search results used (none opened):** [Nager.Date v3 end date](https://github.com/nager/Nager.Date/blob/main/doc/examples/rest-api.md), [its terms as quoted](https://github.com/TanerCRB/StafffingCalculator/issues/165), [OpenHolidays](https://packagist.org/packages/omnical/openholidays), [OS code lists](https://docs.os.uk/os-apis/accessing-os-apis/os-places-api/code-lists), [OS postcode search](https://docs.os.uk/os-apis/accessing-os-apis/os-places-api/technical-specification/postcode), [UK list](https://api.gov.uk/gds/bank-holidays/).
