# Notes for the parent session: roles from Microsoft sign-in groups + SSO guides

Migration 360 (`web/_sql/360_sso_group_roles.sql`, also in `full_schema.sql`).

## For CLAUDE.md / .OpenAI/CONTEXT.md (one bullet)
**Roles from Microsoft sign-in groups.** `Portal\Core\SsoGroupRoles` is the ONE place that decides what a person's
Microsoft groups mean for their roles. Mapping table `tblSsoGroupRoleMap` (organisation, provider, group id, role key),
the portal's own memory `tblSsoGroupRoleGrant` (state `applied`, `would_add`, `would_remove`). Off by default, per
organisation, from the organisation's OWN row of `auth.ssoGroups.mode` (`off` / `preview` / `on`; never the merged
settings). Called from `Auth::callbackMS365()` after the session starts; never throws into a sign-in. It removes ONLY
a holding the portal itself noted, never a hand-given one (limit: if an administrator also hands out, by hand, a role
the sign-in already gave, the two cannot be told apart and a later group change removes it). It never gives a role that
opens `website.setup` (D-093), accounts merge, or any capability with `globalAdminFallsOpen === false`, nor
`data_controller`; re-asked at every sign-in (`reservedKeysFor()`), so a role that becomes reserved is taken away.
"Too many groups" (`_claim_names`/`hasgroups`) changes NOTHING for that person. A token with no group list changes
nothing unless the administrator ticked `auth.ssoGroups.absentMeansNone` (Microsoft omits the claim for a person in no
group, so absence is ambiguous). Google groups are NOT built (Google's token has no group list; it would need the
Admin SDK Directory API with domain-wide delegation, untestable here). Test: `tools/sso-group-roles-selftest.php`
(46 checks, pure). Not covered by any test: the database half (`reconcileOne`, the page, the save handler).
Registered for merge/erasure/data copy: `tblSsoGroupRoleGrant.userID` (KEEP_KEPT_ON_CLASH, erase, data-export
`signInGroupRoles`), `tblSsoGroupRoleMap.createdByID` (KEEP, anonymise, catalogue `unlink`).

## For DEV_NOTES / CHANGELOG / FEATURES
- Pages: Admin, Integrations, Sign-in groups (`admin/integrations/sso-groups`, `/save`), guides
  `admin/integrations/sso-guide/microsoft` and `/google`, linked from the existing Microsoft and Google cards.
- The guides show `PortalAddress::absolute('login/ms365/callback')` and `('login/google/callback')`, never a typed domain.
- FEATURES.md: add under Integrations. CHANGELOG: one entry.

## Decisions the owner must make
1. Google groups: build the Directory API path (needs a service account with domain-wide delegation and a Google admin
   to approve scope `admin.directory.group.readonly`)? Not built because it cannot be tested here.
2. Should an installation administrator be able to forbid group-given roles for all organisations? Today each
   organisation's own row decides (off unless it says otherwise); no installation-level lock.
3. Should a role given by a group be visibly marked on the Users page ("from sign-in group")? Not built; the portal
   keeps the record in `tblSsoGroupRoleGrant` only.
