# Notes for the parent session: Directory user sync from Microsoft Entra ID

Migration 400 (`web/_sql/400_directory_sync.sql`, also appended to `full_schema.sql`). Pages: Admin, Integrations,
Directory sync (`admin/integrations/directory-sync`, `/save`, `/run`). Linked from the Integrations index and the
Microsoft 365 sign-in guide.

## For CLAUDE.md / .OpenAI/CONTEXT.md (one bullet)
**Directory sync (D-proposed).** `Portal\Core\DirectorySync` is the ONE place that reads the company's Microsoft Entra
people list and decides what it means. Client-credentials flow with the sign-in app's own settings
(`Teams::appCredentials()`), application permission `User.Read.All`; only `mail`, `userPrincipalName` and
`accountEnabled` are asked for and nothing from the directory is stored or logged (the "not yet invited" addresses
exist only in the answer to the Run-now POST). `plan()` is pure: an empty read, or one under half the last good one,
is refused; a run that would switch off more than the organisation's cap (default 20, hard max 100, own row in
`tblDirectorySync.switchOffCap`, NOT a settings row) switches off NOBODY; administrators (global, portal-wide
`isAdmin`, organisation) are listed for a human; a person absent from the directory is switched off only if the portal
saw them there before (`tblDirectorySyncPerson`, state `seen`); a person we switched off and an administrator switched
back on becomes `kept_on` and is left alone until the directory's answer for them changes. Mode off/preview/on in
`tblDirectorySync.syncMode` (missing row = off; preview writes only `seen` notes and counts). Switch-off goes through
`Memberships::SWITCH_OFF_ONE_SQL` (new, pinned in `check_one_membership_switch.py`), plus `tblUsers.isActive = 0` on a
one-organisation portal (that is what its gate reads), `AccountGuard::check(REACH_THIS_ORG)` per person, and
`Auth::endOtherSessionsOf()`. Run by hand only (POST, form token, administrator); never deletes, never erases, never
creates an account (the Invite button posts to the ordinary `invites/save`; there is no invite-all). Registered:
`tblDirectorySyncPerson.userID` (merge KEEP_KEPT_ON_CLASH, erase, data copy `directorySyncNotes`, catalogue, DataKinds),
privacy-page entry `OutsideServices::USED_BY_ORGANISATION['directorySync']`. Test: `tools/directory-sync-selftest.php`
(67 checks, pure).

## Deviations and limits, said plainly
- NOT through `SafeFetch`: it cannot carry a bearer token and discards a POST's reply. The two hosts are Microsoft's, fixed
  in code, never typed by anybody; the same protections are applied by hand in `DirectorySync::request()` (https only,
  no redirects, no proxy, timeouts, reply size ceiling, next-page link must start with the Graph users address).
- No scheduled run. Follow-up: a `cron/directory-sync` job needs the whole scheduled-job pattern (token secret setting,
  route seeding, `ScheduledJobs` start after the token gate and finish on every path, `check_scheduled_jobs_recorded.py`).
- The database half (`run()`, accounts/marks reads, the switch-off transaction, the pages) and a real Entra tenant could
  not be tested here (no MySQL, no tenant). Only the pure parts are tested.
- The "Invite" button leaves the report page (the list is deliberately not kept), so inviting several people means
  running again or using the invitations page.
- A changed e-mail address in the directory looks like a leaver and is switched off (and can be switched back on by hand).
- Matches one address per person: the account's `emailAddress` against `mail` or `userPrincipalName`.
- Two simultaneous runs are stopped by a claim (`runningSince`, ignored after 10 minutes); not tested under concurrency.
- Removed an exact duplicate "Help Centre has ten new guides" line from RELEASE-NOTES.md (it was in the file twice).

## Proposed decision text (docs/decisions)
Date: 17 December 2026. Question: should the portal read the company's Microsoft Entra people list and switch off
leavers? Answer: yes, as "Directory sync": off by default per organisation, preview first, run by hand, application
permission User.Read.All, reads only e-mail address and on/off flag and stores nothing from the directory, never
switches off an administrator, refuses an empty or halved read, caps switch-offs per run (default 20), leaves alone a
person an administrator switched back on, never deletes or erases, invites through the ordinary invitation flow only.
Rules out: creating accounts automatically, bulk invite, reading names/phones, Google Workspace directory, direct LDAP.

## Owner decisions needed
1. A scheduled run (needs a job token and the scheduled-job pattern)? Recommended: yes, after preview has been used.
2. Should a person switched off by the sync be told (e-mail)? Not built.
3. Should "listed" people be invitable in bulk? Deliberately not.
4. Google Workspace equivalent (needs domain-wide delegation; untestable here)? Not built.
