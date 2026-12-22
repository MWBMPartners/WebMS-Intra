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
