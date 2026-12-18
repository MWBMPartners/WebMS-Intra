# D-259 · Linked files come from shared libraries an administrator defines, not from personal accounts

**Date:** 2026-12-18  
**Status:** in force (the build is staged; see "Where")

**Question:** should the portal's SharePoint and Google Drive integration reach people's personal OneDrive, OneDrive for Business or Google Drive?

**Answer:** (the owner, 2026-12-18) No, not as the main purpose. The integration is for a few specific shared libraries (a SharePoint site library, a Google shared drive) that an administrator names. The portal uses them for linking material into Documents, system backups, recordings and other hosted material.

1. **Sign-in.** The preferred default is ONE service account: one app registered with Microsoft, or one service account with Google, given access to only the named library. An administrator may instead connect their own account, as a setting. A library records which of the two it uses.
2. **What the portal may do.** Read and write, inside the named library only, and nowhere else. Writing is what backups and recordings need.
3. **The personal-account feature already built (D-253).** Kept, for administrators only (a member can no longer connect a personal account). Links already made stay and still open.
4. **Who may link from a library.** The capability from D-254 (`documents.link`) now means "may link files from the organisation's shared libraries". Administrators always pass.

**Rules out:** a member connecting their own personal OneDrive or Google Drive; a service account with access to a whole tenant or all of a Google Workspace (the grant must be per site or per shared drive: Microsoft Graph `Sites.Selected`, a Google shared drive the account was added to).

**Where:** staged as packages on #1251: (1) library definitions and the admin page; (2) service-account sign-in for both companies, browse and link from a library, the personal feature limited to administrators; (3) writing: backups, then recordings. Nothing of this is built yet at the time of this decision.

**Supersedes in part:** D-253 (members connecting their own account; the "Each person signs in" parts) and D-254 (its sentence "Each person still connects their own account").

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
