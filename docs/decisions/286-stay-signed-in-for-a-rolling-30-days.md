# D-286 · A member may stay signed in for a rolling 30 days, if an administrator allows it

**Date:** 2026-12-22  
**Status:** in force

**Question:** the owner asked that a person can choose to stay signed in, for a rolling 30 days: each visit starts the 30 days again, so somebody who visits at least once a month never has to sign in again.

**Answer:** yes, as an opt-in tick on the sign-in page. It is **off until an administrator switches it on** (the owner's choice). The stricter level wins: the installation may switch it off or shorten the period for everybody, and an organisation may shorten it further for its own members but never lengthen it (the rule for limits, "One install, many organisations"). Two-factor: the code is asked at the sign-in where the tick was ticked, not at each later visit. Anything the portal already treats as sensitive (changing a password, adding a sign-in method) still needs a fresh sign-in. Staying signed in ends at once when the password is changed, "sign everybody out" is used, the account is switched off, offboarded, merged away or erased, or a whole restore is made (it must use the same end-every-session path as #1137).

**Rules out:** staying signed in by default, or for everybody with no tick; skipping the fresh sign-in for sensitive changes; a token that is stored readable in the database (only a hash may be stored); a lifetime longer than the installation allows.

**Where:** planned in `.claude-work/plan-stay-signed-in.md`; issue to be opened. Builds on D-026 (stricter level wins) and #1137.
