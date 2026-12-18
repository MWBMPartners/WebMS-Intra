# D-260 · Roles from Google groups, a Google directory sync, and the directory sync also runs every night

**Date:** 2026-12-18  
**Status:** in force

**Question:** (1) Microsoft sign-in groups can already give people portal roles. Should the same be built for Google, which needs a Google "service account" (a robot login) that a Google administrator creates so the portal can read who is in which group? (2) Should the directory sync (copying people from the company's list) also work with Google? (3) The sync only ran when an administrator pressed "Run now": should it also run by itself on a schedule?

**Answer:** the owner said yes to all three.

1. **Google groups give roles** the same way Microsoft groups do, with the same rules and refusals (D-093's reserved roles, nothing that opens what a global administrator is kept out of, never a role given by hand, preview before on). A Google service account with domain-wide delegation reads a signing-in person's groups through Google's Admin SDK Directory service, read-only. Its key is pasted or uploaded once and is stored only as a secret setting (sealed by `SecretSettings`, never shown again, never logged). A group is named by its e-mail address. When Google cannot be asked, or does not know the person, no role is changed.
2. **The directory sync can compare with Google Workspace** using the same service account, with the same preview-then-apply flow and the same safety rules. An organisation chooses ONE directory (Microsoft or Google) at a time, never both, because a person in only one list would look as if they had left the other. Changing it clears what the sync remembers and puts an On sync back to Preview.
3. **The sync also runs every night** for whichever directory an organisation chose, as the scheduled job `cron/directory-sync` (per-organisation; skips organisations where the sync is Off; each organisation has a "run by itself every night" box, ticked by default, which only matters where a sync is already in Preview or On). A night-time run keeps every rule a hand run has (the removal limit, refusing an empty or much smaller list, protecting administrators) and adds three, because nobody is there to ask: it never uses details shared by the whole installation (a hand run needs a global administrator); in mode On it acts only after a person has pressed "Run now" at least once; and one organisation's fault never stops another's. A refusal is written on the page in plain words.

**Rules out:** reading Google groups without a service account; storing the Google key anywhere but as a sealed secret (a portal with no working encryption key refuses to store it); changing, adding or removing anybody in Google (read-only permissions only); comparing with both directories at once; a night-time run acting on shared installation details, or acting in mode On before anybody has seen a run; reading nested group membership (direct memberships only).

**Where:** `GoogleDirectory`, `SsoGroupRoles::reconcileGoogleAtSignIn()` (called from `Auth::callbackGoogle()`), `DirectorySync` (`runNightly()`, `whyNightlyRefused()`, `saveProvider()`, `settingsForSite()`), `web/_apps/cron/directory-sync.php`, the pages under `admin/integrations/google-directory`, `sso-groups` and `directory-sync`, `OutsideServices::NAMED['googleGroups']` and `['directorySync']`, migrations 460 and 461.

**Supersedes:** nothing.
