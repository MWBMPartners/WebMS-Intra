# Plan: the Adventist church's official organisation list (D-293)

Written 22 December 2026 on `feat/settings-delegation` at `3f0f827`. Nothing here is built.
**In one sentence:** a small reader fetches the church's published list of organisations, an administrator picks "this is
us", the portal keeps the official name, number and place in the church, and members can read "Our place in the church".

**Verdict: the design is ready, but the reader must not be built yet.** I could not open the service, so nobody here
knows its field names, its size, its terms, or **whether local churches are in it at all**. Gate 0 (section 1) settles that.
If Gate 0 is not passed in time, 1.6.0 ships without this; nothing else depends on it.

## 0. What was read, and what was not
| Tried | Result |
|---|---|
| `curl https://orgmast.adventist.info/swagger/v1/swagger.json` and `.../entity-lookup?EntityTypeFilter=A&IncludeAll=true` | `CONNECT tunnel failed, response 403`: this session's network settings do not allow the host |
| WebFetch on the same two addresses and on `/swagger` | `ENOTFOUND`, with the tool's note that the host must be allowed in the session's settings. I stopped there |
| Web search for the service, its number format and its terms (4 searches) | **Nothing describes orgmast.** No page found states its terms |

**So everything below about the service's answers is UNVERIFIED.** The six addresses and what each holds come from the
owner (recorded in D-293). `EntityTypeFilter=A` = divisions, unions and conferences, `E` = education: also the owner's words.

**Three things searching did show** (result summaries read, pages not opened):
- The church's other public reference, the Adventist Organizational Directory, is described as covering local churches and schools,
  while its Yearbook does not ([directory](https://adventist.org/?p=1885)). Which of the two orgmast resembles is unknown.
- eAdventist gives **North American** organisations a six-character code such as `ANIFK1`, in a separate system that needs an
  account ([org codes](https://eadventist.helpscoutdocs.com/article/197-find-your-churchs-org-code), [web services](https://eadventist.helpscoutdocs.com/article/16-web-services)).
  Never call orgmast's number an "eAdventist code", and never assume its shape.
- The church's name and logo are controlled trademarks ([usage](https://www.adventist.org/?p=5394)). The pages use words only, never the logo.

## 1. Gate 0: before anybody builds (one person, about ten requests)
1. Allow `orgmast.adventist.info` for the session, or have the owner open the addresses in a browser and send the saved files.
2. Save `/swagger`, the description file it loads, and the six answers. Record for each: size in bytes, number of entries,
   response headers (`ETag`, `Last-Modified`, `Cache-Control`, any rate limit), whether it redirects, whether it asks for a key.
3. Answer in writing, each with the line of the saved file that proves it:
   - Which field is the number, the name, the kind, the parent, the country, the address, "still open"?
   - **Is a local church in it?** Look for the pilot's own church. Its conference? Its school, if any?
   - Is the parent given in `entity-lookup`, or only in `period-structure`? Can one body have two parents?
   - Is the country an ISO two-letter code, or the service's own number (then `country-instances` is needed too)?
   - Does a number stay the same between periods? What does "period" mean (a year)? How is a closed body shown?
   - Can it search by name? If so, a search box need not download everything.
4. **List every field that is about a person** (section 5) in the answers **and** in the description.
5. **Terms.** Read any linked from `/swagger` or the site. If none are stated, being reachable is **not** permission to copy and
   re-show the list. Then ask the church's office for a yes in writing (question 2) and record it on the issue.
6. Cut the answers down to test files of about 40 entries with every personal field removed **before** they are committed.

**Stop rules:** personal details that cannot be avoided in an answer; terms that forbid keeping a copy; or no reply on terms.
In each case, do not build; report to the owner.

## 2. What is already there (each checked)
| Fact | Where |
|---|---|
| The kind of organisation is the setting `portal.industry`; a church is the value `church`, which also names the product ChurchMS | `web/_core/brand-defaults.php`; `web/_install/index.php:1735` |
| **It is one value for the whole installation in practice.** It is seeded with no organisation, and Settings refuses to add an organisation's own row for a name the installation already has | `full_schema.sql:3606`; `web/_apps/settings/save.php:1288-1330` |
| Empty means "not chosen", and is the seeded value | same line |
| An app can be marked for churches, but that only shapes the list on Admin, Apps; it stops nobody opening a page | `admin/apps/index.php:199`; nothing calls `AppRegistry::visibleForIndustry()` (`grep -rn visibleForIndustry web`) |
| `App::settingForSite()` reads an organisation's value, else the installation's | `web/_core/App.php:171` |
| The organisation's address is written by one page, with rules for country, map position and what3words | `web/_apps/admin/settings/organisation/save.php:745-810` |
| Only an umbrella administrator (one over all organisations) can change an organisation's name in the portal | `web/_apps/admin/sites/save.php:36` |
| That name is printed on giving statements when no charity name is typed | `web/_core/Giving.php:547,640` |
| `SafeFetch::get()` refuses private addresses, caps size and time, says only "product name + purpose" about itself | `web/_core/SafeFetch.php:289,555,1462` |
| `cron/import-feeds` runs every 15 minutes and records its finish at line 316 | `web/_apps/cron/import-feeds.php` |
| Exchange rates already come from the European Central Bank, with typed rates behind them (D-192) | `web/_core/ExchangeRates.php` |
| Members' words live in `_lang/en.php` and `_lang/cy.php`, read with `t()`. `NoticeboardWords` is only for the board's script; an ordinary page does not need it | `web/_core/NoticeboardWords.php`; `web/_apps/assets/index.php` |
| `web/_core/ukgov/` does not exist yet, so its plan can still be adjusted; the newest migration is 506 | `ls` of each |

## 3. Decisions in the design
- **3.1 Who may use it.** Three things must all be true, asked every time and not only when saving:
the organisation's `portal.industry` is exactly `church`; the installation has not withheld it; the organisation switched it on.
Off by default. Never judge by the product name, which a customer may change. If the kind is empty or something else, the page
says so and where to change it. **Limits to say plainly:** the kind is set for a whole installation, so an installation set up
as a school cannot use this (D-293 says church type only), and one set up as a church offers it to every organisation on it.
An existing installation may have an empty kind: check the pilot's.
- **3.2 "Our church is not in the list" is a normal answer, not an error.** The administrator chooses one of:
*this is us*, or *we are not listed; we belong to this conference (or mission, or union)*. The member page then shows our own
portal name at the bottom, without an official number. If Gate 0 finds no local churches, this is the main route.
- **3.3 The levels are never a fixed four.** The chain is whatever the list's parents say, walked upward, at most 12 steps, stopping at a loop or a
missing parent. Some churches sit under a mission, or straight under a union. An unknown kind shows the name with no
label: never a guess.
- **3.4 What is offered, and how it is accepted.**
  - *Name, number and place in the church*: one button, "Yes, this is us". They are kept as the **official** details, beside the portal's
    own name. **The portal's name is never changed**: it appears on giving statements, and this administrator may not be allowed to
    change it. If the two differ, the page says so and where the name is changed.
  - *Address*: "Put this address on the Organisation page". That page opens with the boxes filled and a notice, "Not saved yet. Check it, then press Save." So the address still has **one writer**, with its own country and map rules.
    The boxes are filled from what the server stored for this organisation, never from the web address.
    The old map position and what3words are emptied in the form when the address differs, with a sentence saying so.
  - Country and currency are never set from this list. A country that differs is mentioned.
- **3.5 Copy the list once per installation, not per organisation.** It is public and the same for everybody. Fetched only while at
least one organisation has it on. Members' and administrators' pages read only our copy, so they work when the service is down.
- **3.6 Refresh every 30 days**, at a random offset per installation so that customers do not all ask on one day. After a failure, wait one
day. "Check now" at most once an hour per installation. One request at a time, at least 2 seconds apart.
It runs at the end of `cron/import-feeds`, **after** that job has recorded its finish, in its own `try`. A step that dies then cannot make calendar
imports look broken. No new scheduled address, token or `ScheduledJobs` entry. Its result shows on its own page.
- **3.7 A new list is believed only if it is whole.** Refused, keeping the old copy, when it is cut off, is not JSON, lacks a needed field, has two entries with one
number, or holds under 80% of last time's entries. Then the page says "The last check did not work" with the date of the copy in use.
- **3.8 Corrections are offered, never applied.** After a refresh each organisation's accepted details are compared: *same*, *changed* (name, address or place), or
*no longer listed*. The admin page shows old and new side by side with **Accept** and **Keep ours**. "Keep ours" stays quiet until the list
changes again. **Members go on seeing the last accepted version.** A parent that was only renamed is a change like any other. No e-mail is sent: one line on the
Integrations page and on this page is enough.
- **3.9 If the organisation changes.** "Choose again" replaces the match. "Remove" deletes it and hides the member page. If the installation's kind
stops being `church`, both pages stop at once; the match is kept, and the admin page says how to remove it. Switching off keeps the match and stops fetching.
- **3.10 Exchange rates: ignored.** The portal has a daily source (D-192). A second source would give one amount two answers. If a currency
is missing there, an administrator types a rate, as now. The rates are not even read. The countries list is fetched only if Gate 0 shows
that entries use the service's own country numbers.
- **3.11 A key.** None is said to be needed. If Gate 0 finds one is, it is a secret setting sealed by `SecretSettings::seal()`, organisation's own first,
else the installation's, by the same rules as Ordnance Survey's in the UK plan. Do not build it otherwise.

## 4. Sharing with the UK services plan
U1 and U2 are not started, so ask for two small changes there instead of writing things twice:
1. **U1:** put `Fetcher`, `Answer`, `Outcome` and `autoload.php` in `web/_core/connections/` (namespace `MWBM\Connections`), with the UK readers in
   `connections/ukgov/`. Ours is `connections/adventist/`. One stands-alone check covers the folder.
2. **U2:** put the "withheld / on / locked in the general editor" rule in `web/_core/ConnectionSwitch.php`, taking the prefix (`ukgov.x`,
   `churchlist.adventist`). `UkGovServices` and our class both ask it. Put the service card in
   `web/_core/templates/connection-card.php`, used by both pages.
If either has landed in its old shape, move the pieces in a first commit of our own with the UK tests unchanged and green.
The two pages stay separate cards on Admin, Integrations. The test stub is U2's, `tools/https-source-stub.php`.

**The library, `connections/adventist/`:** `OrgList.php` (the address in **one** constant; asks; `parse()`), `Entry.php` (the allowed fields and nothing
else), `Chain.php` (walks upward). It holds no setting, database or portal class, so another product can copy it.
**The portal's side, `web/_core/ChurchList.php`:** the ONE place that decides who may use it, stores the copy, searches it, records a match, compares, and gives the member page its chain.
As `ExchangeRates` does, it refuses to reach the real service from a `selftest_` database.

## 5. Privacy
- **We send:** nothing but the request. If a name search on their side is ever used, the words typed would go too; this plan searches our copy instead.
- **We keep:** number, name, kind, parent, "still open", address, country. **An allow-list**: any other field is dropped before
  anything is stored or logged. A contact, officer, pastor, head teacher, telephone, e-mail or free-text note field is never kept.
- **Out of scope whatever `/swagger` offers:** anything about officers, staff, employees, credentials, contacts, membership or finance.
  Gate 0 lists the exact addresses found; the reader has no way to call an address that is not one of its own constants.
- A small church's official address can be somebody's home. So the address of **another** organisation is never shown to members, and in the
  administrator's search only the town is shown until one is chosen. If Gate 0 shows an address line that names a person ("c/o"), drop that line.
- `OutsideServices::USED_BY_ORGANISATION` gains `churchList`, `from: server`. Draft words: "Only if this organisation is a church that has switched it on. This portal's
  server asks the Seventh-day Adventist Church's public list of its organisations. It sends nothing about you or any member."
  Plus the counts in `check_outside_hosts_named.py`.
- The host is one constant. It is the service's own address, not a customer's, so the "no built-in address" rule is not broken.
- **Activity log:** switched on or off, matched, accepted, kept ours, removed, checked: with the official number and one outcome word. No address.
- **Erasure and account merge:** no column names a person. "Who accepted" is in the activity log only, which erasure already covers.
  The three tables still need an entry in `personal-data-catalogue.php` (`not-personal`, with the reason).

## 6. Data
**Migration: the next free number when it lands** (506 is stay-signed-in; holidays has 507; the UK services plan two more). Same in `full_schema.sql`; safe to run twice.

| Table | Holds |
|---|---|
| `tblChurchListEntry` | `listKey` (`adventist`), `entryNumber`, `parentNumber` (may be empty), `kind`, `entryName`, `addressJson`, `countryCode`, `isOpen`. Main key `(listKey, entryNumber)`, both required. Index on name |
| `tblChurchListFetch` | One row per list: last attempt, last success (UTC), one outcome word, entry count, next due |
| `tblChurchListMatch` | `siteID` (main key; goes with the organisation), `listKey`, `entryNumber`, `matchKind` (`self` or `belongs`), `acceptedJson` (our entry and the chain as accepted), `keptOursHash`, `acceptedAtUtc`, `checkedAtUtc` |

- **The match lives in its own table, not in `tblSites` or a setting.** The number, the accepted copy and "keep ours" must change together, and a
  setting could be edited alone on the general Settings page. Two organisations may choose the same entry (two portals for one church): allowed.
- The accepted copy is complete in itself, so the member page still works after the entry leaves the list. `acceptedJson` gets a schema file (house rule).
- Replacing the list: all in one transaction, old rows deleted and new ones added in batches. Readers see old or new, never half.
- **Size.** Start with `EntityTypeFilter=A`, the small list. Fetch "all institutions" only if Gate 0 shows it is needed to find local bodies. If it is over about 10 MB or 20,000
  entries, keep only the `A` list plus entries in the countries of the organisations here. Shared hosting's memory is the limit: measure `json_decode` at 128 MB.
- Settings, all seeded off or empty: `churchlist.adventist.withheld` (installation only), `churchlist.adventist.enabled` (organisation's own row only; an
  installation-wide `1` is ignored), `our-place.enabled` (the member page's switch). None seeded as `1`.
- Backup and restore: ordinary tables. An older restored copy is simply refreshed at the next check.

## 7. The pages
**Admin, `admin/integrations/church-list`** (`App::isAdmin()`, like Mailercloud beside it; no new capability, because it decides what the whole
organisation says it is). Opening it contacts nobody. In order: what this is and that it is optional; the switch; "Get the list" / "Check now" with date and result; a search by name, town or
number (at most 30 results, "type more to narrow it"); the chosen entry with its whole chain and **Yes, this is us** / **We are not listed, we belong here**; corrections; "Show members a page about
this"; Remove. The installation's "withhold" box needs a global administrator. Ordinary form posts with a form token, no new script.

**Members, `our-place`: "Our place in the church"** (signed-in members only; never on the public website or in the API).
- Heading, one sentence, then an ordered list from the world church down to us, each with its kind and a one-line explanation:
  "Conference: the local churches of one area, working together." Ours is last and marked "This is us" in words, not colour alone.
  A real `<ol>`, readable with a screen reader and at 320 pixels; no picture of a tree.
- Foot: "From the Seventh-day Adventist Church's official list. We last checked it on 3 December 2026." If the check has failed for over 90 days: "This may be out of date."
- Nothing accepted yet: a member gets the ordinary "not found" page; an administrator gets a sentence and a link.
- The explanations are our own words. The owner's church should read them before release.
- **Words:** keys `ourplace.*` in both language files, read with `t()`. Kinds are translated (division, union, conference, mission); official names never are.
  The Welsh needs a Welsh speaker; until then the page falls back to English word by word, as others do.
- An app entry `web/_core/apps/our-place.php` (`industries: ['church']`) gives it its menu item and switch. **The page must still ask `ChurchList` itself**, because the marking does not stop
  anybody (section 2). When refused for a reason in 3.1, the menu item must go too: `AppRegistry::mayOpen()`, which the menu and dashboard ask, needs a line for it, **above** its early yes for administrators.

## 8. Packages (no two share a file while running side by side)
**A0, Gate 0** (one person; no code). Output: small saved answers in `tools/fixtures/churchlist/`, notes in `.claude-work/notes-churchlist-a0.md`.

**A1, reader, storage and rules** (after A0, U1 and U2; not beside holidays P1, which shares the schema, settings and `OutsideServices`)
- New: `web/_core/connections/adventist/{OrgList,Entry,Chain}.php`; `web/_core/ChurchList.php`; `web/_core/data/church-list-accepted.schema.json`; the migration, with all routes; `tools/churchlist-reader-selftest.php`
- Change: `web/_sql/full_schema.sql`; `web/_core/data/settings-{schema,labels,defaults}.php`; `web/_core/personal-data-catalogue.php`; `web/_core/OutsideServices.php`;
  `tools/audit-checks/check_outside_hosts_named.py`; `web/_apps/cron/import-feeds.php`; `web/_apps/settings/save.php` only if the lock needs it

**A2, administrator's page** (after A1; may run beside A3)
- New: `web/_apps/admin/integrations/church-list/index.php`, `save.php`, `check.php`
- Change: `web/_apps/admin/integrations/index.php`; `web/_apps/admin/settings/organisation/index.php` (shows the offered address; `save.php` is **not** touched)

**A3, members' page** (after A1; may run beside A2)
- New: `web/_core/apps/our-place.php`; `web/_apps/our-place/index.php`. Change: `web/_core/AppRegistry.php`; `web/_lang/en.php`, `web/_lang/cy.php`

**A4, tests over HTTP, wiring and words** (last)
- New: `tools/church-list-selftest.php`; `web/_apps/help/church-list.php` (its route is in A1). Change: `tools/run-all-selftests.sh`; `.github/workflows/portal-selftests.yml`;
  `web/_apps/help/admin-integrations.php`; `docs/INSTALL.md` (one more host the server must reach); `RELEASE-NOTES.md`, `CHANGELOG.md`, `FEATURES.md`, `DEV_NOTES.md`;
  `.claude/CLAUDE.md` and `.OpenAI/CONTEXT.md` together; `.claude/HANDOFF.md`
- Merge A1, A2 and A3 together: A1's routes point at their pages, and the route check fails without them. A1 to A3 leave notes in `.claude-work/notes-churchlist-aN.md`.

## 9. Tests
**Reader, no web server:** the saved answers; cut, empty, HTML, wrong types; two entries with one number; a loop; a missing parent; 13 levels; a personal field planted in an entry (must appear in no stored value).

**Over HTTP,** real pages and the real `cron/import-feeds` on a real database, against the HTTPS stub reached through `SafeFetch::$testResolverOverride`. The stub logs every request.

| # | Drive | Expect |
|---|---|---|
| 1 | Fresh install; open both pages; run the job | all off; **the stub saw nothing** |
| 2 | Kind empty, `school`, then `church`; post the switch each time | refused, refused, works |
| 3 | On and matched, then the kind changes or the installation withholds | member page, menu item and fetching all stop |
| 4 | Installation-wide `enabled = 1` put in by SQL | still off for everyone |
| 5 | Member; another organisation's administrator; no form token | refused, nothing written, nothing sent |
| 6 | Get the list, search, choose, accept | official details stored; **portal name and address unchanged** |
| 7 | Put the address on the Organisation page; leave without saving; then save | unchanged; then changed, by that page |
| 8 | "Not listed, we belong here" | page ends with our portal name, no number |
| 9 | Stub renames our conference; time moved on; job runs | offered to the administrator; the member page still shows the old name; Accept changes it |
| 10 | "Keep ours"; run again; then change it again | quiet; then offered again |
| 11 | Our entry disappears | "no longer listed"; member page still works |
| 12 | Down, slow, 500, 429, a redirect elsewhere, a cut answer, half the entries gone | old copy kept, right sentence, no retry inside a day; **calendar imports still finish and are recorded** |
| 13 | Two organisations matched differently | never crossed |
| 14 | An entry named `<script>`, an entry with a "contact" field | shown as text; contact found nowhere: pages, logs, database |
| 15 | Job run 20 times in a day; "Check now" pressed twice | one fetch; second press refused politely |
| 16 | Files landed, migration not run | off, no error page, job still finishes |
| 17 | Both languages; page at 320 pixels | Welsh labels, official names unchanged |

**Planted faults, each to turn a named check red:** read the merged `enabled`; ignore `withheld`; ask the kind only when saving; trust the app list to stop a visitor; apply a correction
without Accept; write the address straight to settings; overwrite the portal name; store the whole entry; print without escaping; accept a shrunken list; drop the organisation from the match look-up;
drop the 30-day test; run the step before the job's finish; remove the loop guard.

**Also run:** the connections library's own tests, UK services, outside-services, settings-locks, settings-schema, access-pages, portal-address, feed-importer, first-pages, help-pages, privacy, backup-restore,
every script in `tools/audit-checks/`, and the migration harness on all five engines. This container has PHP 8.3.6; the portal needs 8.4 or newer, so tests need another machine.

## 10. Risks
1. **Local churches may not be in the list.** Then goal 1 becomes "find your conference". 3.2 makes that useful, not broken.
2. **Terms.** Easy to read is not the same as free to copy. Gate 0 decides.
3. **The service changes shape without notice** (no published promise found). 3.7 keeps the old copy; the page says so.
4. **Size on shared hosting.** Measured at Gate 0, with a smaller plan ready (section 6).
5. **Looking official.** No church logo; the page says where the facts come from and does not claim to speak for the church.

## 11. Brief for the independent check (a fresh Opus agent that built none of it)
Protected arm: outside data is written into the portal and shown to members. Up to D-204's three rounds; real harm blocks.
1. Get any outside value onto a member's page, or into a setting, without an administrator accepting it.
2. Find any person's detail from the list in the database, logs, pages or test files. Read Gate 0's field list against `Entry.php`.
3. Read the stub's log: prove that nothing about a member, an organisation or this portal's address is sent, and compare with the privacy words. **Print the real sentences.**
4. Use it while not a church, while withheld, or as another organisation; include direct posts and rows put in by SQL.
5. Feed it hostile, huge, looping and shrunken lists; the calendar job and mail must carry on.
6. Break the Organisation page: does the offer ever save by itself, or clear a map position without saying so?
7. Upgrade from 506 and install fresh, compare; run with the migration not applied.
8. Compare every reader rule with the saved real answer, not with this plan. Plant the faults again, and two of your own.

## 12. Questions for the owner (recommended answer first)
- **Q1. May the build session reach `orgmast.adventist.info`?** *Yes: allow that one address in the session's network settings.* Otherwise please open the six addresses and `/swagger` in a browser and
  send the saved files. Without one of these, this cannot be built.
- **Q2. If the site states no rules on reuse, will you ask the church's office for a written yes?** The wording: may a church's own private portal keep a copy of the list of organisations (no people), refresh it
  monthly, and show members the levels above their church? *Yes, please ask; we do not switch it on before a reply.*
