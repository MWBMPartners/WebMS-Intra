# Gate 0, 25 December 2026 (#1272): what the real services answered

Facts only. No code and no `HANDMADE-` file was changed. Samples: `tools/fixtures/{ukgov,churchlist,litcal,holidays}/REAL-*.json`.
53 GET requests in all (more than the 30 planned), 2 seconds apart, User-Agent `Gate0-check`, nothing personal sent. No account, no key, no form filled in.

## GOV.UK
- Bank holidays: matches. 2021 to 2029, fields `title, date, notes, bunting`, no `divisions` wrapper. Both readers accept it (75/85/93 entries).
- Search: matches; 5 hits read, 0 dropped.
- Content, withdrawn page: matches (`withdrawn_notice` has `explanation`, `withdrawn_at`).
- **WRONG, live page:** `/api/content/bank-holidays` is read as `not-understood`. It nests to a depth of 15; `web/_core/connections/src/Reading.php` `MAX_DEPTH = 12` (comment there says "four or five levels"). This is also the library's own test page (`GovUkContent::EXAMPLE_PATH`).
- **WRONG, moved page:** a real redirect has `"title": null` and `"schema_name": "redirect"`. `web/_core/ukgov/src/GovUkContent.php` `parse()` requires a title before looking for `redirect`, so it answers `not-understood`; the state `moved` can never happen. `HANDMADE-content-redirect.json` wrongly has a title.
- "gone" page: NOT RUN.
- Terms: Open Government Licence v3.0. https://www.gov.uk/help/reuse-govuk-content : "To reuse content published on GOV.UK you must meet the conditions of the Open Government Licence." Also there, of search: "This is an unsupported API, which means the API may change without notice."
  https://www.nationalarchives.gov.uk/doc/open-government-licence/version/3/ : "You are free to: copy, publish, distribute and transmit the Information"; "You must ... acknowledge the source of the Information"; default words "Contains public sector information licensed under the Open Government Licence v3.0." (shown on the two admin pages). Not covered: personal data, logos.

## Ordnance Survey (documentation only; no success answer seen)
- Places (https://docs.os.uk/os-apis/accessing-os-apis/os-places-api/technical-specification/postcode): `results[].DPA.COUNTRY_CODE`, `header`: matches. A `DPA` entry also holds full address, organisation name, UPRN and position (the reader keeps only the letter).
- Names (https://docs.os.uk/os-apis/accessing-os-apis/os-names-api/technical-specification/find): `results[].GAZETTEER_ENTRY` with `NAME1, LOCAL_TYPE, COUNTRY`; `Postcode` is a listed `LOCAL_TYPE`. The exact `COUNTRY` words are not listed there: NOT VERIFIED.
- **WRONG, letter J** (https://docs.os.uk/os-apis/accessing-os-apis/os-places-api/code-lists): "J: This record is not assigned to a country as it falls outside of the land boundaries used". It is NOT Jersey. `web/_core/ukgov/src/Nation.php` maps `J` to `outside-uk` and its comment says "J (Jersey)". E, W, S, N, L (Channel Islands), M (Isle of Man) match.
- 401 bodies: no key `{"fault":{"faultstring":"Failed to resolve API Key variable request.queryparam.key",...}}`; wrong key `{"fault":{"faultstring":"Invalid ApiKey",...}}`. The reader goes by status only (401 and 403 = key refused): fine. A key without the service added, and 403: NOT RUN.
- Terms: the docs say the terms at https://www.ordnancesurvey.co.uk/legal apply; the API licence terms themselves (the Data Hub page needs JavaScript) were NOT READ. The Names page says: "Free for all to use for any purpose. The underlying data is sourced from OS Open Names which is available under the Open Government Licence".

## OpenHolidays
- Matches: list of `id, startDate, endDate, type, name[], regionalScope, temporalScope, nationwide`, sometimes `subdivisions[]`, `tags[]`. A three-year request (2027 to 2029, DE) worked: 61 entries. 36 countries. `parseGeneral` accepts it.
- Terms. https://www.openholidaysapi.org/en/faq/ : "Yes, the OpenHolidays API project is open data, its use is free of charge and also permitted in commercial projects." and "The processed data is licensed under the ODC Open Database Licence (ODbL)."
  Licence text (https://raw.githubusercontent.com/openpotato/openholidaysapi.data/main/LICENSE), 4.3: if you publicly use a produced work you "must include a notice ... reasonably calculated to make any Person that ... views ... the Produced Work aware that Content was obtained from the Database ... and that it is available under this License", for example "Contains information from DATABASE NAME, which is made available here under the Open Database License (ODbL)." 4.4: a derivative database that is publicly used must be offered under ODbL (share-alike).
- No rate limit or separate terms page found (`/en/terms/` is 404). The server program is AGPL; that is about the program, not the answers.
- **Gap in our pages:** no ODbL credit line was found in `web/` for members or the public; `web/_apps/admin/calendar/holidays.php` still says the terms "have not been confirmed yet".

## Adventist OrgMast (plan-orgmast.md section 1)
- `/swagger` redirects (301) to `/swagger/index.html`; description `/swagger/v1/swagger.json` (403,264 bytes). It declares OAuth2 on everything, yet the GETs below answered with no key. No `ETag`, `Last-Modified`, `Cache-Control` or rate-limit header.
- Sizes (bytes / entries): period-structure/all-current 608,862 / 1,139; period-structure?IncludeAll=true 530,875 / 992; entity-lookup type A 443,342 / 992; all 1,511,720 / 3,363; type E 670,434 / 1,473; lookups/countries 18,164 / 244; country-instances/current 51,243 / 243; lookups/entity-types 18,592; exchange-rates/current 102,964 / 236.
- Number: `orgMastCode`, 6 characters, no duplicates in 3,363 (`"orgMastCode":"AY4R11"` South England Conference). Name: `entityName`. Kind: `entityTypeCode` (`ALC`, `ALM`, `AUC`...; one entry has null).
- Parent: NOT in entity-lookup (only `orgUnitTreePath`, for example `|10010||13018||13031||13037|`); `parentStructureId` in period-structure. One parent per entry in a period (`structureId` unique, no orphans). An institution's `orgUnitId` is the unit it belongs to. One entity's unit is not in the structure; 147 structure units have no entity.
- Country: ISO two letters, `countryLocated` in period-structure only (empty on 205). None on entity-lookup entries, so none for schools.
- Address: none in any answer. (The description has `SunPlusEntityDto` with street and mail address, phone, email, member count, but no listed address refers to it.)
- Still open: `activeState`. The default list is all 1; `IncludeInactive=true` (asked with type A) adds 86 with `activeState` 0, names starting `~`, and 2 active but `visibleState` 0.
- **Local church: NOT in it.** `EntityTypeFilter=C` gives `{"totalCount":0,"items":[]}`, although `lookups/entity-types` counts 93,717 churches and the home page says the API includes "local churches". The conference of a British church is there (South England Conference, `AY4R11`, then British Union Conference, Trans-European Division, General Conference). No local school for it was looked for by name.
- Period: `periodId` 2026412 now; the description says 2024100 is the first quarter of 2024. Between 2021100 and now, 931 `structureId`s are shared with no `code` change (68 names and 39 parents changed, 4 gone). `orgMastCode` is not in period-structure and entity-lookup takes no period, so whether THE NUMBER stays the same is NOT VERIFIED.
- Name search: `SearchByText` and `EntityNameFilter` exist in the description; NOT RUN.
- Fields about a person: none in any answer fetched. In the description only: `OrgUnitActionDeltaCommitteeAction.actionBy` and `actionText`, `OrgUnitActionDeltaEto.completedByUserId`, the `SunPlus*` contact fields; `/api/deltas/snapshot` and `/changes` return free-form rows and were NOT RUN; `entities-public/pictures` NOT RUN. Some schools are named after people.
- **Terms: none found** (home page, `/swagger`). The home page has a "Please Register" form (name, email, client system, usage) "to receive updates and notifications". The plan's stop rule applies: ask the church for a written yes.

## Liturgical calendar (plan-denominations.md A6)
- National calendars on v5: VA, CA, IT, NL, US (plus some dioceses). None for the UK or Ireland: `GB` gives HTTP 400 naming the valid ones. Languages: en, fr, it, la, nl. No Welsh.
- JSON: `litcal[]` with `event_key, name, date` (`2026-11-28T00:00:00+00:00`), `grade` 0 to 7, `holy_day_of_obligation`, `is_vigil_mass`, and more. The default `year_type` is `LITURGICAL`: a request for 2027 starts in Advent 2026. About 500 KB a year. `messages` hold HTML.
- Sends `ETag`; no rate-limit header seen. The development README gives 10 requests an hour without a key, 100 with, and says to cache.
- Terms: source code Apache 2.0 (repository LICENSE and the description's `license`). No terms of use for the hosted service found (home, about, usage pages, description). Site footer: "Copyright © John D'Orazio 2020". Whether that permits keeping and showing the hosted answers is not stated.

## Not run
An OS success answer or OS licence terms; a GOV.UK "gone" page; orgmast name search, deltas, pictures; `.ics` form of litcal; any self-test other than calling the readers on the saved answers.
