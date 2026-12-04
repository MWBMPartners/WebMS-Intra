# D-228 · `alpha` pre-releases may be published before the Codex review

**Date:** 2026-12-04  
**Status:** in force

**Question:** may `alpha` test releases be published on GitHub before the Codex review (the second AI system's check)? The repository is public, and one switch (`PACKAGE_PUBLISH_ENABLED`) covers every branch.

**Answer:** the owner chose: yes, publish. They are marked as pre-releases.

**Rules out:** keeping the publishing switch off for the sake of the Codex review once the work is in `alpha`; claiming a published `alpha` build has had a second-system review; reading this as permission to merge into `beta`, `release-candidate` or `main`.

**Where:** issue #1166; the repository variable `PACKAGE_PUBLISH_ENABLED`.

**Supersedes:** nothing.

**Related:** D-225, D-226 (which left this unanswered), D-007, D-206.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
