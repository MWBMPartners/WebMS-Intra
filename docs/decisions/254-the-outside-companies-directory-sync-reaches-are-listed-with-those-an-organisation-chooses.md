# D-254 · Microsoft and Google, as used for directory sync, are listed with the companies an organisation chooses to use

**Date:** 2026-12-17  
**Status:** in force

**Note on who decided:** made by Claude on the owner's brief of 17 December 2026 (directory user sync), for the owner to review. These are not the owner's words and the owner has not yet confirmed them.

**Question:** directory sync sends a request to Microsoft or Google from the server. Is that a company a page reaches by itself (`OutsideServices::NAMED`, D-158) or one the organisation chooses (D-195)?

**Answer:** the organisation chooses it, so it is listed under `OutsideServices::USED_BY_ORGANISATION` with the key `directorySync`, in the second short list of the privacy pages ("only if this organisation uses it"). It is not in `NAMED`, which is for what a page reaches by itself. What each company receives is the sign-in details the administrator typed (a client secret or a key), which are held as secret settings, and a request for the list of people; no member's details are sent to them.

**Rules out:** listing it as something every organisation uses; leaving it off the privacy pages; putting the secrets in ordinary settings.

**Where:** `web/_core/OutsideServices.php`, `tools/audit-checks/check_outside_hosts_named.py`. Related: D-158, D-195.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
