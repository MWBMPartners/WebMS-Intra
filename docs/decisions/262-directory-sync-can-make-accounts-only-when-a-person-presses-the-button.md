# D-262 · The directory sync can make accounts, but only when a person presses a button

**Date:** 2026-12-18  
**Status:** in force

**Question:** Should the directory sync also create portal accounts for people the company list has and the portal has not?

**Answer:** the owner chose to build it (when asked which extras to add to the sync). Built as follows, because an erased person's old address is not remembered anywhere, so the directory may list somebody who asked to be erased, and only a human looking at the list can catch that.

1. **Off by default**, per organisation ("Let me create accounts from a run's report").
2. **Never nightly, never automatic.** A hand run's report shows a "Create accounts" button (when ticked, when the list is no longer than 50 people). The press runs again, reads the directory afresh, and makes accounts only for addresses that were on the list shown: if anybody else has appeared, the whole press stops.
3. **Follows the sign-in rule:** nothing is made while new accounts by Microsoft or Google sign-in are switched off for the organisation or the installation (the stricter wins).
4. **Only an address no account anywhere holds.** An existing account (another organisation's, switched off, offboarded, merged away, erased) is never touched or joined here; those stay hand steps (returning people by Rehire or the Active tick). **Limit, plainly:** a merged-away or erased account no longer holds its old address, so if the directory still lists that address a new account would be offered for it; a person looking at the list is the only guard.
5. **One account per person:** only a person's main address is used (Microsoft: mail, else a sign-in name that is an address and not a guest's; Google: the primary address, never an alias).
6. **The new account** is an ordinary member of this organisation only: active, not an administrator, no role, no password. Its name is made from the part of the address before the `@`.
7. Refused on a read that looks failed (empty, or under half the last one).

**Rules out:** creating accounts in a nightly run; bringing back or joining an existing account by the sync; giving a role or administrator rights from the directory (roles come from sign-in groups, D-093's rules).

**Where:** `DirectorySync::createAccounts()`, `saveCreateAccounts()`, `nameFromAddress()`, `admin/integrations/directory-sync/create`, the tick-box on `.../index`, migration 463, `tools/directory-sync-grace-selftest.php` (D).

**Supersedes:** nothing.
