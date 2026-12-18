# D-248 · Every update given to an installation takes a new semantic version number

**Date:** 2026-12-17  
**Status:** in force

**Question:** the owner asked why test updates sent to the pilot do not get a new version number, for consistent version numbering (semver). The first pilot update carried database changes and still went out as 1.4.1.

**Answer:** they do. Each update zip given to an installation takes a new number, chosen by semantic versioning: the last number for fixes only (1.5.0 to 1.5.1), the middle number when there are new features (1.4.1 to 1.5.0), the first for a breaking change. The number is raised in the pull request that completes the update, before the zip is built.

**Rules out:** two different update zips carrying the same version number; raising the number on every push or every merge (the decision of 4 November 2026 to set the number at release time still rules that out). D-218 covered only zips with a database change, and always raised the last number.

**Where:** `web/_core/version.php`. The second pilot update is 1.5.0.

**Supersedes:** D-218.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
