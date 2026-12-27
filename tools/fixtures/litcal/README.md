# Saved real answers from the Liturgical Calendar API

All fetched on 25 December 2026 (UTC) with a plain GET, User-Agent "Gate0-check". Base: https://litcal.johnromanodorazio.com/api/v5 (run by John R. D'Orazio; its source is Apache 2.0). No terms for the hosted service were found. Re-indented and cut down.

| File | Address after the base | Cut |
|---|---|---|
| `REAL-nation-US-2027.json` | `/calendar/nation/US/2027` (`Accept-Language: en`) | 40 of 568 celebrations, 2 messages, nested `metadata` removed |
| `REAL-calendars.json` | `/calendars` | only the national calendars, keys and languages |
| `REAL-nation-GB-400.json` | `/calendar/nation/GB/2027` (HTTP 400) | nothing |

`REAL-civil-{US,CA,CA-fr,IT,NL,VA}-2027.json`: fetched 26 December 2026 with a GET of `/api/v5/calendar/nation/{nation}/2027?year_type=CIVIL` (CA-fr adds `&locale=fr_CA`), User-Agent "Gate0-check", six requests a few seconds apart. Kept: event_key, name, date, grade, holy_day_of_obligation, is_vigil_mass, and the settings year, year_type, national_calendar, locale.
