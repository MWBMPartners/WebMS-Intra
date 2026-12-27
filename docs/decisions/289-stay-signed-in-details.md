# D-289 · Stay signed in: no group-role sign-ins, and sensitive pages ask everybody to sign in again

**Date:** 2026-12-22  
**Status:** in force

**Question:** the planner for D-286 raised two points: people whose roles come from a Microsoft or Google sign-in group, and the sensitive pages that today ask only that somebody is signed in.

**Answer:**
- Stay-signed-in is **refused for sign-ins where a Microsoft or Google group decides the person's roles**, so their roles are always current.
- The sensitive pages (adding a passkey, linking another sign-in account, setting up two-factor, changing the e-mail address, deleting the account, the backup pages) **ask EVERYBODY for a fresh sign-in now**, not only people who came back through stay-signed-in. The owner chose the wider change; it is a visible change for every member and part of this build.
- Organisations follow the installation's setting and may only shorten it (already D-286). E-mailing a member about a replayed token is left for later.

**Rules out:** letting a group-role sign-in stay signed in; limiting the fresh-sign-in demand to restored sessions only.

**Where:** `.claude-work/plan-stay-signed-in.md`. Amends D-286.
