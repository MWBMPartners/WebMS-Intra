# D-288 · Public holidays are imported from official sources, topped up every year

**Date:** 2026-12-22  
**Status:** in force

**Question:** the owner asked that the portal can connect to official sources of public holidays and import them into the Calendar for every year, based on where the organisation is. The UK example given was the government's bank holidays list on api.gov.uk.

**Answer:**
- **Sources:** the UK government's bank holidays list is built in first (its three lists: England and Wales, Scotland, Northern Ireland). For other places an administrator may give any official calendar web address or API. Where a country has no official address, a general worldwide list is the fall-back. **An official source always takes priority** for the country, state, city or other place in question; the worldwide list is used only where no official one is known for that place.
- **Import:** automatic yearly top-up. An administrator switches it on once and chooses the nation or region; the portal adds the years the source has published, the nightly job checks again so new years appear and changed or withdrawn dates are corrected.
- **Who sees them:** the same people as the organisation's own calendar entries, with the administrator able to choose members only or everyone.
- **Place:** the setting page suggests the country (and for the UK the nation) from the organisation's country and place, and the administrator confirms; nothing is chosen silently. For the UK the Ordnance Survey places service (api.gov.uk/os/os-places-api) is used as an aid to work out the place.

**Rules out:** choosing the nation silently; using the worldwide list where an official source exists; a country built into the code (D-133, #942); naming any outside host anywhere except `OutsideServices` (D-058, D-158).

**Where:** to be planned in `.claude-work/plan-public-holidays.md`; part of the 1.6.0 update (D-287). Builds on the outside-calendar feature (#514).
