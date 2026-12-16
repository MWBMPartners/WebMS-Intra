# D-241 · Requiring two-step sign-in for administrators is a setting, off at first

**Date:** 2026-12-16  
**Status:** in force

**Question:** should the first release require two-step sign-in for administrators, as the original brief says?

**Answer:** "Make it a setting, off at first".

**Rules out:** requiring it on a fresh install; leaving it unavailable.

**Where:** `web/_core/AdminTwoStep.php`, the setting `auth.twoStep.requireAdmins` (migration 312), test `tools/admin-two-step-selftest.php`.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
