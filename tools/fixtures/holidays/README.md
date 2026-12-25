# Hand-made holiday fixtures

**These files were written by hand from the published descriptions of each answer. They are NOT saved answers
from the real services**: when they were made the machine had no outside network. They test the portal's readers
and writers, and prove nothing about what the real services send. Replace them with saved real answers (with the
date and address each came from) when somebody with access can fetch them.

* `uk-bank-holidays.json` - the shape of https://www.gov.uk/bank-holidays.json: three lists at the top level.
* `uk-bank-holidays-wrapped.json` - the same under a `divisions` wrapper (one search result suggested it exists).
* `openholidays-de.json` - the shape of OpenHolidays' public-holiday list (a list; names in several languages).
* `described-service.json` - an invented service, for the "describe a data service" kind.
* `official.ics` - a tiny calendar file of whole-day events.

## Saved real answers (`REAL-*.json`)

All fetched on 25 December 2026 (UTC) with a plain GET, User-Agent "Gate0-check". Re-indented. Holiday data from OpenHolidays API (https://openholidaysapi.org), made available under the Open Database License (ODbL), https://opendatacommons.org/licenses/odbl/1-0/.

| File | Address | What was cut |
|---|---|---|
| `REAL-openholidays-de.json` | https://openholidaysapi.org/PublicHolidays?countryIsoCode=DE&languageIsoCode=EN&validFrom=2027-01-01&validTo=2029-12-31 | 40 of 61 entries |
| `REAL-openholidays-countries.json` | https://openholidaysapi.org/Countries?languageIsoCode=EN | nothing (36 countries) |
