# D-252 · Directory sync brings back only the people it switched off itself; offboarded people need Rehire

**Date:** 2026-12-17  
**Status:** in force

**Note on who decided:** made by Claude on the owner's brief of 17 December 2026 (directory user sync), for the owner to review. These are not the owner's words and the owner has not yet confirmed them.

**Question:** when a person who left the directory returns to it, whose accounts may the sync switch on again?

**Answer:** only an account that this sync itself switched off, and only through `ReturnedMember` inside the person's own transaction, so an erasure that is under way refuses the return. A person an administrator switched off, a person who was offboarded, and a person with an erasure request waiting are left alone; an offboarded person comes back through Rehire, as before. The plan says why each was left alone, in fixed words, so the preview can show it.

**Rules out:** the sync reversing an administrator's decision to switch someone off; reviving an offboarded person because they are in the directory; bringing back a person whose erasure is under way.

**Where:** `web/_core/DirectorySyncPlan.php`, `web/_core/DirectorySync.php`, `web/_core/ReturnedMember.php` (`record()` now accepts no acting person, for the scheduled job).

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
