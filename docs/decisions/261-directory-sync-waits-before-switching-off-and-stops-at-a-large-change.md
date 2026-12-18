# D-261 · The directory sync waits before switching somebody off, and stops at a large change

**Date:** 2026-12-18  
**Status:** in force

**Question:** The directory sync switches off people the company's list no longer shows, or shows as switched off. Should it do that the very first time it sees them gone, and should it do it however many people that is?

**Answer:** the owner asked for both safety brakes (they chose "Safety stop and grace period" when asked which extras to build on the existing sync).

1. **A waiting time (grace period).** A run in **On** mode that sees somebody gone for the first time only starts a clock for them. They are switched off only when a later run in On mode still sees them gone and at least the waiting time has passed. The default is 24 hours; each organisation can set 0 (switch off at once) to 720 hours. A person who comes back in the directory before the time is up has the clock stopped, and next time it starts again from nothing. **Preview never starts a clock** (it changes nothing and records only who was seen), so a person who has been gone a month still waits once On mode first sees them.
2. **A large change stops and asks.** If a run would switch off more than 3 people **and** more than 20 in every 100 of the people the sync looks after (accounts switched on here), it switches off **nobody** and shows the list with a "Run anyway" button. The confirmation carries the NUMBER of people the person was shown and allows a run of **no more than that many**; a longer list stops again (the people may differ if the directory changed in between). A **nightly run can never confirm**: nobody has seen its list. The existing hard limit (the "most people one run may switch off", 1 to 100) is still checked first and is not lifted by a confirmation.

**Rules out:** a nightly run switching off a large number of people by itself; a confirmation that covers a list the person did not see; starting the waiting clock in Preview; a waiting time above 720 hours.

**Where:** `DirectorySync::plan()` (the pure decision: `$absentHours`, `$graceHours`, `$confirmedUpTo`), `DirectorySync::run()` (the `$confirmedUpTo` argument, honoured only for a hand run), `saveGrace()`, `graceFrom()`, `tblDirectorySync.graceHours` and `tblDirectorySyncPerson.absentSince` (migration 462), the waiting card and "Run anyway" on `admin/integrations/directory-sync/run`, the waiting-time box on `.../index`, `tools/directory-sync-selftest.php` (F) and `tools/directory-sync-grace-selftest.php`.

**Supersedes:** nothing.

**Builds on:** the rule in the nightly-sync decision that a nightly run keeps every manual refusal.
