# D-246 · The activity log and the audit trail share one History page

**Date:** 2026-12-16  
**Status:** in force

**Question:** the portal had an Activity log and an Audit trail, which look like the same thing to an administrator. Keep two pages?

**Answer:** one page called History with two tabs: who did what, and what was changed. Chosen by the owner after the first pilot install (#1238).

**Rules out:** two separate menu entries for the two records. It does not merge what is recorded or who may read it.

**Where:** `web/_apps/admin/activity/`, `web/_apps/admin/audit/`, `web/_apps/admin/_history-tabs.php`.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
