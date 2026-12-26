# Saved real answers from orgmast.adventist.info

All fetched on 25 December 2026 (UTC) with a plain GET, User-Agent "Gate0-check". Base: https://orgmast.adventist.info/api/orgmast. No key was sent. Re-indented and cut down. No field about a person was in any of these answers.
No terms of use were found (#1272): these are test samples only, not permission to copy or show the list.

| File | Address after the base | Cut |
|---|---|---|
| `REAL-period-structure-all-current.json` | `/period-structure/all-current` | a few dozen of 1,139, each with its whole chain of parents |
| `REAL-entity-lookup.json` | `/entity-lookup?IncludeAll=true`, plus closed entries from `?IncludeInactive=true&EntityTypeFilter=A&IncludeAll=true`; `totalCount` rewritten to the number kept | about 40 |
| `REAL-entity-lookup-churches-empty.json` | `/entity-lookup?EntityTypeFilter=C&MaxResultCount=5` | nothing: no local church is given |
| `REAL-entity-types.json` | `/lookups/entity-types` | first 40 whose code starts A, C or E |
| `REAL-lookups-countries.json` | `/lookups/countries` | a few countries |
| `REAL-country-instances-current.json` | `/country-instances/current?IncludeAll=true` | five countries; `totalCount` rewritten |

`REAL-entity-lookup-type-a.json`: fetched 26 December 2026 with one GET of `/entity-lookup?EntityTypeFilter=A&IncludeAll=true` (User-Agent "Gate0-check"), reduced to entityName, entityTypeCode, orgMastCode, orgUnitId, orgUnitTreePath and totalCount (992). No person fields.
