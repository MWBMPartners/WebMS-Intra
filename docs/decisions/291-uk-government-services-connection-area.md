# D-291 · A reusable UK government services connection area, with ready-made connections

**Date:** 2026-12-22  
**Status:** in force

**Question:** the owner asked that the portal (and other future WebMS products) can connect to the UK government's service families listed at api.gov.uk/os, api.gov.uk/scot and api.gov.uk/gds, beyond the single bank holidays list.

**Answer:**
- One admin page, "UK government services", lists each service with its own on/off switch, its key where one is needed (each organisation's own key, falling back to an installation key, as D-290 for Ordnance Survey), a connection test, and its limits in plain English.
- Built as a **standalone class set** that reaches for nothing of the portal's calendar or members (the way the mail library does), so another WebMS product can copy it. The portal's own pages sit on top.
- The owner chose to build **ready-made connections for the services a portal like this is likely to use**, not only those used today. Each one is only switched on by an administrator, and each must be reviewed for what personal data would leave the portal, before it is built. Every outside host is named in `OutsideServices` and on the privacy pages (D-158); a service whose terms or data use cannot be confirmed is listed as "not yet available", never guessed.

**Rules out:** switching any service on by default; sending a member's details to a service without the review; hard-coding any key or address; a connection that is not named on the privacy pages.

**Where:** to be planned in `.claude-work/plan-uk-gov-services.md`. Part of the 1.6.0 update (D-287). Builds on D-288 and D-290.
