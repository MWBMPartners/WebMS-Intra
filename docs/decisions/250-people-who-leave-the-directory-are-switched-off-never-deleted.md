# D-250 · People who leave the directory are switched off, never deleted, and only if the sync has seen them

**Date:** 2026-12-17  
**Status:** in force

**Note on who decided:** made by Claude on the owner's brief of 17 December 2026 (directory user sync), for the owner to review. These are not the owner's words and the owner has not yet confirmed them.

**Question:** what should happen to a portal account when its owner disappears from the organisation's Microsoft 365 or Google directory.

**Answer:** the account's membership of that one organisation is switched off, through `Portal\Core\Memberships` (the account itself too, when that was the person's last membership), and their signed-in browsers are ended. Nothing is deleted, and no role, group or leadership record is touched, so coming back needs nothing re-entered. Three protections go with it. (1) Only people the sync has itself seen in the directory are ever switched off; guests, contractors and people invited by hand are never switched off for being absent. (2) A waiting period first (24 hours unless changed), so a person who is missing from one reading is not switched off. (3) A safety stop: when more than three people and more than 20% of the people the sync manages would be switched off at once, none are, and an administrator has to look. Administrators, erased and merged-away accounts, and memberships of other organisations are never touched.

**Rules out:** deleting an account because the directory no longer lists the person; switching off somebody the sync never saw in the directory; a directory read that fails or comes back empty being treated as "everybody left".

**Where:** `web/_core/DirectorySyncPlan.php` (the rules), `web/_core/DirectorySync.php` (applying them), `Memberships::SWITCH_OFF_ONE_SQL`.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
