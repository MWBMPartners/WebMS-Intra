# Plan v2: the Catholic liturgical calendar (D-294, plan-denominations A6 and package A-4)

Written 26 December 2026 against `9972de0d`. Replaces A6 and A-4 of `plan-denominations.md`. Nothing here is built.
(The decision that names this service is **D-294**. D-295 is Sabbath School classes.)
**Owner, 26 December 2026: build it for the five national calendars the service has.** Terms of the hosted service: none found. Not reopened here. Ships in 1.6.0.
Build order with the Adventist list, and the joint last package W: section 7 of `plan-orgmast-v2.md`.

## 1. What people will and will not get
**An administrator of a church-type organisation gets** a page, Admin, Calendar, "Catholic liturgical calendar". Off until they choose one of
**Canada, Italy, the Netherlands, the United States, or the Vatican**, look at the days, and press Switch on. The days are then checked and topped up by themselves.
**People who can see the calendar get** the main days as all-day entries in their own category: every Sunday by its name, the solemnities, feasts of the Lord, Holy Week, the Easter octave and
the holy days of obligation. About 80 a year. One tick adds other feasts and memorials (about 75 more in the US calendar).

**Nobody gets** (say this on the page and in the release note)
- **Anything for the UK or Ireland.** The service has no such calendar and refuses the request. We do not offer the worldwide calendar in its place.
- A diocese's or parish's own days. The page says: "Your diocese may keep some days differently. Check with it."
- Mass readings, colours, vigil Masses, optional memorials or ordinary weekdays.
- The names in a language of their choice. They come in the calendar's own language: **Vatican in Latin**, Italy in Italian, Netherlands in Dutch, United States in English, Canada in English or French. No Welsh.
- Answers to these days (no "I am going"), as with public holidays.

## 2. The old plan against the real answers
| Old plan | Real answer (all five asked, 26 December) | Now |
|---|---|---|
| Worldwide calendar for UK churches | Owner chose the five | Dropped, with its wording and its question |
| A year is a year | By default a "year" starts in **Advent of the year before** | Always ask `year_type=CIVIL` |
| "Ask for this year and next" | `/api/v5/calendar/nation/US/2027?year_type=CIVIL`: 1 January to 31 December, about 460 KB | Kept: one request a year |
| Not noticed | The civil answer also holds **31 December of the year before**: the vigil of 1 January | Drop vigils first, then judge the dates |
| Not noticed | About 60 vigil entries copy the main day onto the evening before, same rank | Drop `is_vigil_mass` |
| Ranks 5 to 7 | 79 to 83 days, 52 of them Sundays. The Netherlands has two main days on one date | Kept. More than one a day is allowed |
| All memorials with one tick | 2 to 4 is about 200 a year | The tick adds ranks 3 and 4 only |
| Languages by request | `?locale=fr_CA` works for Canada though the description does not list it; other countries have one language each | Offered for Canada only |
| A 429 "waits as told" | `SafeFetch` does not hand back `Retry-After` | Wait a full day instead |
| Limit unclear | README of the development version: **10 requests an hour for one server address**, 100 with a key; keep the answers. No limit header was seen | Shared answers, at most 6 an hour (section 3) |
| A new `holidaySource` value | Holiday code reads "has a holiday source" as "is a public holiday" | Columns of its own |

Fields used: `event_key`, `name`, `date` (`2027-03-28T00:00:00+00:00`), `grade` (0 to 7), `holy_day_of_obligation` (true, or null), `is_vigil_mass`; from `settings`: `year`, `year_type`, `national_calendar`, `locale`.
Names may start `[ US ]` or `[ USA ]`; strip it. `messages` holds HTML; never read. `event_key` was unique within each of the six answers.

## 3. Rules
1. **Who may use it:** a church-type organisation (`Denominations::isChurchOrganisation()`), not withheld (`ConnectionSwitch::isWithheld($db, 'litcal', 'catholic')`; unreadable counts as withheld). Asked on every page, press **and refresh**.
   Being on **is** the calendar row; there is no second on/off setting. The denomination "Catholic" is not required; that page only links here.
2. **Nothing is chosen for them.** The country is suggested only if `Countries::ofOrganisation()` is one of the five. Any other choice needs a tick: "I know this is another country's calendar and may differ from ours." The server checks that tick.
3. **One stored answer for the whole installation**, by country, language and year. Organisations, previews and Check now share it.
4. **When the service is asked:** never if the stored answer succeeded under 30 days ago; never within a day of any attempt, whatever its result; never when 6 requests were made in the last hour. All three are decided and the attempt noted in **one short transaction before** the request
   (`INSERT IGNORE` the row, then lock all the table's rows, count, stamp, commit). No lock is held while waiting for the service.
   Check now: may ask if the last attempt is over a day old; otherwise it uses the stored answer and says when that was fetched.
   **When the calendar row is checked next:** both years held, in a week; a year missing because of our own hourly limit, in an hour, and that is a wait, never a failure; a year missing because the service failed, in a day.
   Only "the service failed and nothing at all is held" counts as a failure.
5. **An answer is stored only if it is whole:** HTTP 200, under 3 MB, JSON; country, year and `CIVIL` as asked, language beginning as expected (VA `la`, IT `it`, NL `nl`, US `en`, CA `en` or `fr`); every entry has a real date at `T00:00:00+00:00`, a whole-number grade 0 to 7, and a plain-text
   name of 1 to 200 characters; without vigils, no key twice, every date inside the year, **every day of the year present**, and at least 60 main days. Otherwise the earlier stored answer stays.
6. **What is stored:** only ranks 3 to 7 and holy days, as `{key, date, name, grade, holy}`. No readings, colours or messages.
7. **What removes a day:** only a whole stored answer for that same year. A failed, missing or odd answer removes nothing. If only one of the two years is held, only that year is touched.
   Changing country or language replaces this year's and later days. Earlier years stay.
8. **Dates are days, not moments:** take the first ten characters as text. Start `<date> 00:00:00`, end `<date> 23:59:59`, all day.
9. **Identity:** `liturgical:<country>:<year>:<event_key>`, so a corrected date or name updates the entry instead of making a second one.
10. **Cannot be edited** on the ordinary outside-calendar form. Pause, resume and "Switch off and delete" use the existing buttons, as holidays do.
11. **If withheld, or no longer a church:** a pause. Nothing is asked, nothing is removed, no failure is counted, and the page says why.
12. **Description of each day:** the kind in plain words (solemnity, feast, memorial), "Holy day of obligation in this calendar" where true, then "From the Liturgical Calendar API, a volunteer-run service. Calendar: United States." A courtesy, since no licence asks for it.

## 4. Data: migration 518 (after 517), the same in `full_schema.sql`, safe to run twice
- `tblExternalFeeds`, after `holidaySlot`: `litcalNation` CHAR(2) NULL; `litcalLocale` VARCHAR(10) NULL (`fr_CA`, or empty for the calendar's own); `litcalDetail` ENUM('main','feasts') NULL; `litcalImportedFor` CHAR(64) NULL;
  `litcalSlot` TINYINT, VIRTUAL, `IF(litcalNation IS NULL, NULL, 1)`; unique key `uq_feed_litcal_slot` (`siteID`, `litcalSlot`): one for each organisation. Copy 513's guarded `ALTER` pattern.
  `url` holds the plain address without a year; `fetchEveryMins` 10080 (weekly). The weekly run reads stored answers; rule 4 decides whether anybody outside is asked.
- `tblLiturgicalAnswer`: primary key (`nation` CHAR(2), `localeKey` VARCHAR(10) NOT NULL default '', `yearNo` SMALLINT); `lastAttemptUtc`, `lastSuccessUtc`; `lastProblem` VARCHAR(30); `entriesJson` MEDIUMTEXT NULL. Not personal. Rows for years before last year are deleted when a new one is stored.
- Setting seeded `0`: `litcal.catholic.withheld`. Routes: `admin/calendar/liturgical`, `admin/calendar/liturgical/save`.
- Before 518 has run: page says so, every other calendar still refreshes (columns read only once they exist).

## 5. Packages for a Sonnet builder
Commit L-1 and L-2 together.

**L-1. Source, importer, storage** (after O-1, because they share files; alone)
- New: `web/_core/LiturgicalSource.php` (the five countries, the one address, `parse()`, the stored answers and the limits; asks through `UkGovFetcher` with its own purpose text);
  `web/_core/LiturgicalCalendar.php` (`columnsExist`, `isLiturgicalFeed`, `feedIds`, `validate`, `preview`, `switchOn`, `change`, `status`, `whyNotAllowed`, `lockedInGeneralEditor`: modelled on `HolidayCalendar`);
  `web/_core/data/liturgical-answer.schema.json` (the stored shape); `web/_sql/518_liturgical_calendar.sql`; `tools/liturgical-source-selftest.php`; `tools/fixtures/litcal/REAL-civil-{US,CA,CA-fr,IT,NL,VA}-2027.json`
- Change: `web/_core/FeedImporter.php` (`feedRow()` columns; `afterClaim()` branch; a new `afterClaimLiturgical()` beside the holiday one, using the same lock, re-read of the choice, `writeOccurrences()`, `removeUnseenHolidays()`, resolver, stamp and history;
  and the "that choice was lost" refusal, which today knows only holiday addresses); `web/_core/FeedAdmin.php` (refuse the ordinary edit form);
  `web/_core/HolidayEventFacts.php` (below); `web/_sql/full_schema.sql`; `web/_core/data/settings-{schema,labels,defaults}.php`; `web/_core/personal-data-catalogue.php`; `web/_core/OutsideServices.php`;
  `web/_apps/settings/save.php`, `index.php` (the lock); `tools/audit-checks/check_outside_hosts_named.py`; `tools/outside-services-selftest.php`
- `HolidayEventFacts::forEvent()` also answers for these days, `source` = `liturgical`, and gains two keys for both kinds: `badge` ("Public holiday" / "Liturgical calendar") and `noAnswers` ("This is a public holiday, so it does not take answers." /
  "This day comes from the liturgical calendar, so it does not take answers."). It must work with either set of columns missing. `HolidaySources::creditFor('liturgical')` is already null, so no licence line appears.
- After a restore from an older backup that lost the new columns, switching on takes the old calendar back, found by its `liturgical:` identities, so no day is listed twice (copy `lostHolidayFeed()`).
- `OutsideServices::USED_BY_ORGANISATION['liturgicalCalendar']`: `from` server, `setUp` organisation. Sends: "Nothing about you or anybody else. Only the request for the published calendar: the country, the year and, for Canada, the language. It carries this
  server's internet address and the product's name."
- Fixtures: six GETs, a few seconds apart, User-Agent `Gate0-check`, **inside one hour's allowance of 10**. Keep every entry but only the fields in section 2.

**L-2. Pages** (beside O-2 and O-3)
- New: `web/_apps/admin/calendar/liturgical.php`, `liturgical-save.php` (model: `holidays.php`, `holidays-save.php`; actions `preview`, `switch-on`, `change`, `check-now`, and `withhold` / `release` for a global administrator)
- Change: `web/_apps/admin/calendar/feeds.php` (a card, for churches only, and a badge); `feeds-edit.php`, `feeds-view.php` (the notice, as for holidays);
  `web/_apps/calendar/event.php` (badge, note and "no answers" words from `forEvent()`; keep the `data-public-holiday` mark for real holidays only); `web/_apps/calendar/rsvp.php`; `web/_apps/calendar/rsvp-by-link.php` (its title and sentence)
- Same gate as holidays: `EventVisibility::isAdminOfSite()`. Members only is the first choice; Everyone and the public website are the same two choices holidays have.
- The page says, before Switch on: who runs the service (one volunteer project), that we found no terms of use, the language of the names, and that a diocese may differ. Preview shows counts and the first few days.

**Then package W** (joint, `plan-orgmast-v2.md` section 7): `tools/liturgical-calendar-selftest.php` and all wiring and words.

## 6. Tests to drive (real pages, real job, real database, stand-in server that logs each request)
| # | Do | Expect |
|---|---|---|
| 1 | Fresh install; run the job | off; **stand-in saw nothing** |
| 2 | Each of the six real answers through the reader | US 79 main days, CA 79 (both languages), IT 80, NL 83, VA 82; 365 days seen; no vigil; no `[ US ]` left |
| 3 | A default (Advent) year answer | refused; nothing stored |
| 4 | US, switch on | Easter on 28 March 2027, Ascension on Sunday 9 May; VA has it on Thursday 6 May; 31 December 2026 has no "Mary, Mother of God" |
| 5 | Run again with the same answers | same event numbers, none added or removed |
| 6 | Tick feasts; untick | about 75 added in the US; the same ones go; main days untouched |
| 7 | 500, 429, HTML, cut at half, one day missing, wrong country, wrong year, `LITURGICAL`, a key twice, empty list | nothing removed, earlier answer kept, true sentence |
| 8 | This year whole, next year fails | this year shown; next year's earlier days stay; next year asked again only after a day |
| 9 | 12 organisations on all five countries, job runs until all are served | **never more than 6 requests in an hour**; each country and year asked once; those kept waiting are due in an hour with no failure counted |
| 10 | Check now five times; preview five times | no new request within a day of the last |
| 11 | Two runs at once in two processes for one country and year | one request |
| 12 | Change US to Canada during a refresh | the old choice writes nothing; then Canada's days replace this year's and later |
| 13 | Organisation set to the UK, choose US without the tick; post `nation=GB`; post `locale=fr_CA` with Italy | refused three times, nothing asked |
| 14 | Withheld, and separately kind changed, after being on | paused with its reason; days stay; no failure counted; stand-in sees nothing |
| 15 | Member; another organisation's administrator; no token; ordinary administrator posting `withhold` | refused |
| 16 | Open a day; post an answer; use an invitation link | "Liturgical calendar" badge, its own words, answer refused; a public holiday still says "public holiday" |
| 17 | Public holidays on as well | both calendars keep their own days; removing one leaves the other |
| 18 | A name `<b>x</b>`; readings in the answer | shown as text; no reading stored anywhere |
| 19 | 518 not run | page says so; ordinary calendars and holidays still refresh |
| 20 | Restore a backup from before 518, switch on again | one calendar, no day twice |
| 21 | Organisation in Auckland, and one in Los Angeles | same dates in both |

**Plant each fault; the named test must go red:** leave out `year_type` (3, 4); keep vigils (2, 4); drop "every day present" (7); remove days for a year that failed (8); drop the hourly limit (9); store by organisation instead of country (9); note the attempt after the request instead of before (11);
drop the re-read of the choice (12); trust the page's tick (13); accept any country code (13); count a withheld run as a failure (14); drop the unique key (two switch-ons at once); use a `holidaySource` value instead (16, 17); build a moment from the date (21); drop the test-database guard (1).

**Also run:** `holiday-sources`, `public-holidays`, `holiday-display`, `nation-button`, `feed-importer`, `feed-admin`, `feed-resolver`, `event-visibility`, `public-door`, `year-planner`, `outside-services`, `settings-locks`, `backup-restore`, `time-zones`, `gdpr-coverage`, `ukgov-services`,
every script in `tools/audit-checks/`, and the migration harness on all five engines.

## 7. Brief for the independent check (a fresh Opus agent that built none of it)
Outside data is written into the calendar, and days can be removed. Up to three rounds (D-204); real harm blocks.
1. Lose or duplicate a day: bad answers, half a year, a change of country, the turn of the year, a restore, two runs at once.
2. Touch another calendar's or another organisation's events, or a public holiday, by any route.
3. Count the stand-in's requests with many organisations. Can any order of presses pass 6 in an hour, or ask twice in a day?
4. Compare each country's days with its saved answer, not with this plan. Check 31 December, 1 January and Advent.
5. Get a UK organisation a calendar without the tick, or any country outside the five.
6. Print the real sentences: privacy entry, page, event page, refusals. Is any untrue? Does any suggest the Church's approval, or that UK churches are covered?
7. Do public holidays behave exactly as before, including the badge and the "no answers" words?
8. Upgrade from 516 against a fresh install; and with 518 not run.
9. Plant section 6's faults again and two of your own.

## 8. Risks and limits
- **One volunteer runs the service.** If it stops, stored days stay, the page says when it last answered, and no later years arrive.
- **Shared hosting:** another customer on the same server address can use up the 10 an hour. We then wait a day; a first switch-on may show no days until then, and must say so.
- **The 10 an hour is from the development README**, not seen on the live service. We stay below it.
- **Terms:** none found. If any appear that forbid this, withhold it for the installation with one press (D-294).
- **Christmas and a few others appear twice** if public holidays are on too: once as a public holiday and once as a liturgical day, in different categories. Accepted.
