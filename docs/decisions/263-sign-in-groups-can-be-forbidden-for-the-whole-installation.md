# D-263 · Sign-in groups can be forbidden for the whole installation

**Date:** 2026-12-18  
**Status:** in force

**Question:** who may switch the automatic hand-out of roles from Microsoft or Google groups on for an organisation?

**Answer:** the owner chose both levels. A global administrator can forbid it for every organisation on the installation; where it is allowed, each organisation's own administrator chooses. Forbidding leaves roles already given as they are and keeps each organisation's own choice for if it is allowed again. A missing setting counts as allowed; an unreadable installation layer counts as forbidden. The Users list also marks a role that came from a sign-in group with a small icon (the owner chose a badge, not a block on removing it).

**Rules out:** an organisation overriding a forbid; removing roles when a forbid is switched on.

**Where:** `SsoGroupRoles::installationAllows()` / `modeFor()`, migration 481, the Sign-in groups page and save handler, `admin/users/index.php`.
