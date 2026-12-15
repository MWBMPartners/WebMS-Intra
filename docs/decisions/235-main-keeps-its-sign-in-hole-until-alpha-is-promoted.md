# D-235 · main keeps its sign-in hole until alpha is promoted to it

**Date:** 2026-12-15  
**Status:** in force

**Question:** an install rehearsal found that the version on `main` serves pages that should need a sign-in to somebody who is not signed in (issue #1191). `alpha` is already fixed. Should `main` be fixed now?

**Answer:** the owner chose to leave `main`: nobody uses it. The first install is from an alpha package, and `main` gets the fix when alpha is promoted to it.

**Rules out:** a separate pull request into `main` for this now; installing a portal with real data from `main` or v1.4.0 before that promotion.

**Where:** issue #1191.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
