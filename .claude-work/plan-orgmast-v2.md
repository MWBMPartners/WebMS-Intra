# Plan v2: the Adventist church's organisation list (D-293)

Written 26 December 2026 against `9972de0d`. Replaces `plan-orgmast.md`. Nothing here is built.
**Owner, 26 December 2026: build it now, switched off by default, although the service returned no local churches and states
no terms of use.** Not reopened here. Ships in 1.6.0. Build order with the Catholic calendar: section 7.

## 1. What people will and will not get
**An administrator of a church-type organisation gets**
- A page, Admin, Integrations, "Adventist church organisation list". Off until they switch it on.
- A search of the 992 published bodies (General Conference, divisions, unions, conferences, missions, regions, field stations).
- The main choice: **"Our church is not listed. We belong to this one"**, for example South England Conference. For a conference,
  mission or union office there is also "This is us".
- An offer to accept a change (a renamed conference, a new parent). Nothing changes until they press Accept.

**Members get** one page, "Our place in the church": General Conference, Trans-European Division, British Union Conference, South England
Conference, then their own church by the name the portal already uses.

**Nobody gets** (say this on the page and in the release note)
- Their own local church found in the list, or its official number. The service gives none: asking for churches answers "0".
- Any address, telephone number, person, school or hospital. No address is in any answer. Schools are in the service but not used here.
- A change to the portal's own name, address, country or currency.
- A promise that the church allows this use. The admin page says: "We found no terms of use for this list. You decide whether to use it."

## 2. The old plan against the real answers
| Old plan | Real answer (saved 25 and 26 December) | Now |
|---|---|---|
| Parent may need a second list | `orgUnitTreePath`, e.g. `\|10010\|\|13018\|\|13031\|\|13037\|`, is on every body. It agreed with `parentStructureId` for all 992, no ancestor missing | **One request**, one address |
| Country, for telling bodies apart | Only in `period-structure/all-current` (`countryLocated`), empty for 208 of 992 | Dropped, with that 609 KB request. The parent's name tells two alike apart (only "Central Conference" repeats) |
| Address offered to the Organisation page | None exists | Dropped, with every change to that page |
| "This is us" first | No local church | "We belong to this one" first |
| Up to 12 levels, loops, 10 MB lists | 1 to 4 levels, 443 KB, about 3.3 MB of memory to read | Loop guard kept; size plans dropped |
| Closed bodies | Default answer is open ones only; closed appear only if asked for | A body that disappears is "no longer listed" |
| `connections/adventist/` | Libraries landed as sibling folders (`web/_core/connections`, `web/_core/ukgov`) | `web/_core/churchlist/` |
| `ConnectionSwitch`, service card, fetcher to be asked for | All landed | Reused |
| Migration "after 506" | Newest is 516 | **517** (Catholic calendar 518). Read `web/_sql/` again on the day |
| Schools (`E`), exchange rates, countries | Not needed | Dropped. Raise one issue for schools |

Address: `https://orgmast.adventist.info/api/orgmast/entity-lookup?EntityTypeFilter=A&IncludeAll=true`. No key. No rate limit, `ETag` or date header.
**Not known:** whether `orgMastCode` (`AY4R11`) stays the same for ever. `orgUnitId` was steady over five years, so keep both.

## 3. Rules
1. **Who may use it, asked every time:** `Denominations::isChurchOrganisation()`, and `ConnectionSwitch::whyNotAllowed(…, 'churchlist', 'adventist', true)`
   answers null. An unreadable switch counts as off. A denomination of "Adventist" is **not** required; that page only links here.
2. **What is kept, an allow-list:** `orgMastCode`, `orgUnitId`, `entityName`, `entityTypeCode`, the path. Every other field is dropped before storing or logging.
3. **A new list is believed only if it is whole:** HTTP 200, not cut, JSON; `totalCount` equals the number of `items` and is not 0; every item has
   all five fields, a code of 6 letters or digits, a positive unit number and a name of 1 to 200 characters; no code or unit number twice; the last number in each path is
   the body itself; every ancestor is present; exactly one top body, kind `AG`; and at least 80% as many as last time. Otherwise the old copy stays and the page says the last check did not work.
4. **When it asks.** At once when an administrator switches on and there is no copy; then every 30 days plus up to 2 random days; after a failure, one day later.
   "Check now" at most once an hour for the installation. Never while no church-type organisation has it on. One lease, so two runs cannot ask together.
5. **Where it runs:** `ChurchList::refreshIfDue()` at the end of `cron/import-feeds`, **after** `ScheduledJobs::finished()`, in its own `try`
   (the `ExchangeRates::refreshIfDue()` pattern in `cron/mail-queue`). It prints `church list: ran=… error=… skipped=…` before the summary line.
6. **One copy for the installation**, replaced in one transaction. Pages read only the copy, never the service.
7. **Corrections.** The accepted chain is compared with the copy: *same*, *changed*, *no longer listed*, or *number changed* (code gone, same unit number and kind present).
   Accept, or Keep ours, which stays quiet until the list changes again. Members see the last **accepted** version throughout.
8. **Members' page answers "not found"** unless rule 1 passes, a choice is accepted and the administrator ticked "Show members this page".
   An administrator who may set it up sees a sentence and a link instead. Never public, never in the API.
9. **Stopping.** Switching off, withholding, or the kind no longer being church stops the page, its menu line and all asking at once. The choice is kept until "Remove".
10. **Words.** Own words only, no church logo. Unknown kinds show the name with no label. Foot of the members' page: "From the Seventh-day Adventist Church's
    published list. We last checked it on 3 December 2026", in the organisation's zone, plus "This may be out of date" after 90 days without success.

**Kind words:** AG world church; AD division; ADB division office; AUC union conference; AUM union mission; AUOCC, AUOCM union of churches; ALC conference; ALM mission or field; ALR local region; ALF field station.

## 4. Data: migration 517, the same in `full_schema.sql`, safe to run twice
| Table | Columns |
|---|---|
| `tblChurchListEntry` | `listKey` VARCHAR(20), `entryCode` VARCHAR(20), `unitID` INT UNSIGNED, `parentUnitID` INT UNSIGNED NULL, `kindCode` VARCHAR(12), `entryName` VARCHAR(200), `treePath` VARCHAR(255). Primary key (`listKey`, `entryCode`); unique (`listKey`, `unitID`); index (`listKey`, `entryName`) |
| `tblChurchListFetch` | `listKey` primary key; `lastAttemptUtc`, `lastSuccessUtc`, `nextDueUtc`, `leaseUntilUtc`; `lastProblem` VARCHAR(30) (a fixed word); `entryCount` |
| `tblChurchListMatch` | `siteID` primary key, deleted with the organisation; `listKey`; `entryCode`; `unitID`; `matchKind` ENUM('belongs','self'); `showMembers` TINYINT default 0; `acceptedJson`; `keptOursHash` CHAR(64) NULL; `acceptedAtUtc` |

- `acceptedJson` is the whole chain, top first: `[{code, unit, name, kind}]`, described by `church-list-accepted.schema.json`. The members' page reads **only** this.
- Settings seeded `0`: `churchlist.adventist.withheld`, `churchlist.adventist.enabled` (installation rows; an installation-wide `enabled = 1` is ignored).
- `ourPlace.enabled` is seeded `1`, like other apps. It opens nothing alone (rule 8). It is not the off switch: the Apps page is for the **whole installation**, so it cannot serve one organisation.
- Routes: `admin/integrations/church-list`, `…/save`, `our-place`, `help/church-list`.
- Catalogue: three `not-personal` entries with reasons. Who accepted is in the activity log only, by `userID`; descriptions hold the code and a fixed word.
- Before 517 has run: feature off, no error page, calendar job still finishes.

## 5. Packages for a Sonnet builder
Commit O-1, O-2 and O-3 together: O-1's routes name pages the others make.

**O-1. Library, rules, storage** (alone)
- New: `web/_core/churchlist/autoload.php`; `web/_core/churchlist/src/{OrgList,Entry,Chain}.php` (namespace `MWBM\ChurchList`; `OrgList` holds the one address and `parse()`, uses `MWBM\Connections\Reading`);
  `web/_core/ChurchList.php`; `web/_core/data/church-list-accepted.schema.json`; `web/_sql/517_church_list.sql`; `tools/churchlist/tests/run.php`; `tools/fixtures/churchlist/REAL-entity-lookup-type-a.json`
- Change: `web/_sql/full_schema.sql`; `web/_core/UkGovFetcher.php` (optional second constructor argument, the purpose text; default unchanged; the Catholic calendar uses it too);
  `web/_core/data/settings-{schema,labels,defaults}.php`; `web/_core/personal-data-catalogue.php`; `web/_core/OutsideServices.php`; `web/_apps/cron/import-feeds.php`;
  `web/_apps/settings/save.php` and `index.php` (the lock, in the same places as `UkGovServices::lockedInGeneralEditor()`: two, and two);
  `tools/ukgov/tests/stands-alone.php` (add the folder, loader and namespace to its lists); `tools/audit-checks/check_outside_hosts_named.py`; `tools/outside-services-selftest.php` (its pinned lists of entries, `from`, `setUp` and words)
- `ChurchList` is the ONE deciding class: `whyNotAllowed`, `state`, `refreshIfDue`, `checkNow`, `search`, `chainFor`, `accept`, `keepOurs`, `remove`, `comparison`, `memberPage`, `setEnabled`, `setWithheld`, `lockedInGeneralEditor`, `forgetForTest`. Search escapes `%` and `_`, answers at most 30.
- Limits per request: 3 MB, 20 seconds, no redirect. A `selftest_` database never reaches the real service (already in the fetcher).
- `OutsideServices::USED_BY_ORGANISATION['churchList']`: `from` server, `setUp` organisation. Words: "Only if an administrator of this organisation has switched it on: about once a month, and when an administrator
  asks for a check." Sends: "Nothing about you or anybody else. Only the request for the published list, which carries this server's internet address and the product's name."
- Fixture: one GET of the address above, User-Agent `Gate0-check`, reduced to the five allowed fields. The older `REAL-entity-lookup.json` mixes in schools and closed bodies, so it must be **refused** by rule 3. Keep it as that test.

**O-2. Administrator's page** (beside O-3 and the Catholic L-2)
- New: `web/_apps/admin/integrations/church-list/index.php`, `save.php`. Change: `web/_apps/admin/integrations/index.php` (one card, like UK services)
- Gate: `EventVisibility::isAdminOfSite()` for this organisation; withholding needs `App::isRootAdmin()`. Opening the page asks nobody. Uses `templates/connection-card.php`, ordinary forms, form token, `Site::url()`, no script.
- Actions: `enable`, `disable`, `withhold`, `release`, `check-now`, `accept` (code and kind; the server builds the chain from its own copy, never from the form), `keep-ours`, `show-members`, `hide-members`, `remove`.

**O-3. Members' page** (beside O-2)
- New: `web/_core/apps/our-place.php` (`industries: ['church']`, `settingKey: ourPlace.enabled`; its description says an administrator must choose first); `web/_apps/our-place/index.php`
- Change: `web/_core/AppRegistry.php` (`mayOpen()`: ask `ChurchList::memberPage()` for `our-place`, **above** the early yes for administrators; remember the answer for the request); `web/_lang/en.php`; `web/_lang/cy.php`
- A real `<ol>`, top first; ours last, marked in words. Fits 320 pixels. Kinds and explanations through `t('ourplace.…')`; official names are never translated. Welsh needs a Welsh speaker's check.

**W. Tests over HTTP, wiring and words** (one builder, for both plans, last). Files in section 7.

## 6. Tests to drive (`tools/church-list-selftest.php`: real pages, real job, real database, stand-in server that logs each request)
| # | Do | Expect |
|---|---|---|
| 1 | Fresh install: open every page, run the job | off; **stand-in saw nothing** |
| 2 | Kind empty, `school`, `church`; post `enable` each time | refused, refused, works |
| 3 | `enabled = 1` put in for the whole installation by SQL | still off |
| 4 | Withheld after a choice was accepted; separately, kind changed | page, menu line and asking all stop; choice kept |
| 5 | Member; another organisation's administrator; no token; ordinary administrator posting `withhold` | refused, nothing written, nothing asked |
| 6 | Switch on, search "South England", "We belong to this one", show members | chain of 4 plus our portal name last, with no number |
| 7 | "This is us" for a union | the last line is the union |
| 8 | A posted code that is not in the copy; a posted chain | refused; ignored |
| 9 | Stand-in renames the conference; time moved on 32 days; job | members still see the old name; Accept changes it |
| 10 | Keep ours; job; then a second rename | quiet; then offered again |
| 11 | Our body removed; separately, same unit with a new code | "no longer listed", page still works; "number changed" |
| 12 | 500, 429, redirect, HTML, cut, empty `items`, wrong `totalCount`, repeated code, missing ancestor, two tops, 79% of last time, a loop in the path | old copy kept row for row, a true sentence, no second request within a day, **calendar job recorded as finished** |
| 13 | Job run 20 times; Check now twice | one request; second press refused politely |
| 14 | Two organisations, different choices | never crossed |
| 15 | A name `<script>`; an extra field `contactEmail` | shown as text; the value is nowhere in database, logs or pages |
| 16 | Files landed, 517 not run | off, no error page, job finishes |
| 17 | Read the stand-in's log | one fixed address; no cookie, no portal address, nothing about an organisation |
| 18 | Members' page in English and Welsh; look at 320 pixels in a browser | labels translated, names not; no sideways scroll |

**Plant each fault; the named test must go red:** read the merged `enabled` (3); skip `withheld` (4); ask the kind only when saving (4); take the administrators' early yes first (4, menu line);
build the chain from the form (8); show the live copy to members (9); compare names only, not parents (9, with a moved parent); drop the 80% rule (12); drop the ancestor rule (12); drop the 30-day test (13);
drop `siteID` from the match read (14); store the whole entry (15); print without escaping (15); run before `finished()` (12); drop the test-database guard (17).

**Also run:** `tools/churchlist/tests/run.php`, `ukgov-library`, `ukgov-services`, `outside-services`, `settings-locks`, `access-pages` (alone), `feed-importer`, `scheduled-jobs`, `help-pages`, `gdpr-coverage`, `backup-restore`,
`denominations`, `top-bar`, every script in `tools/audit-checks/`, and the migration harness on all five engines.

## 7. Build order for both plans, and package W
`O-1` then `L-1` (they share the schema, settings files, `OutsideServices`, host check, catalogue, settings editor and the outside-services test), then `O-2`, `O-3` and `L-2` side by side, then `W`.
If the Catholic calendar slips, O-1 to O-3 and W's Adventist half stand alone.

**W files.** New: `tools/church-list-selftest.php`, `tools/liturgical-calendar-selftest.php`, `web/_apps/help/church-list.php`. Change:
`tools/run-all-selftests.sh`; `.github/workflows/portal-selftests.yml` (library and page test, and its database list); `.github/workflows/calendar-selftests.yml` (liturgical test, and its database list);
`web/_apps/admin/settings/denomination/index.php` (two links: `sda` to the church list, `catholic` to the liturgical calendar; links only, nothing switched on); `web/_apps/help/{admin,admin-integrations,index,calendar-imports,calendar,denomination}.php`;
`docs/INSTALL.md` (two hosts the server must reach); `RELEASE-NOTES.md`, `CHANGELOG.md`, `FEATURES.md`, `DEV_NOTES.md`; `.claude/CLAUDE.md` with `.OpenAI/CONTEXT.md`; `.claude/HANDOFF.md`.
Test servers can use the pattern of `tools/holiday-source-stub.php` and `tools/holiday-harness.php`. Take unused ports and database names.
**Decisions:** if the owner's two answers of 26 December are not already recorded in D-298 to D-300, record them from **D-301**, and on their issues.

## 8. Brief for the independent check (a fresh Opus agent that built none of it)
Outside data is written into the portal and shown to members. Up to three rounds (D-204); real harm blocks.
1. Get any outside value in front of a member without an administrator accepting it.
2. Use it while not a church, while withheld, while unreadable, or as another organisation: direct posts, and rows put in by SQL.
3. Read the stand-in's log and the privacy words side by side. Print the real sentences. Is any untrue?
4. Feed cut, looping, shrunken and hostile lists. Is the old copy the same row for row? Do calendar imports still finish?
5. Compare the reader with the saved real answer, not with this plan.
6. Does any page suggest that local churches are in the list, that the church approves, or that the portal speaks for it?
7. Fresh install against upgrade from 516; and with 517 not run.
8. Plant section 6's faults again and two of your own. A green test over a planted fault is a finding.

## 9. Risks
- **Terms:** none found. If any appear that forbid this, withhold it for the whole installation with one press, and ship it as "not available yet" (D-294).
- **The service may change shape without notice.** Rule 3 keeps the old copy, and the page says so.
- **Codes may be renumbered.** Rule 7 offers the new number and never applies it.
