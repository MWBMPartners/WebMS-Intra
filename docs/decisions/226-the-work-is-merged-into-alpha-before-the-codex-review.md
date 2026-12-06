# D-226 · The work is merged into `alpha` once the missing deploy secrets are in place, ahead of the Codex review

**Date:** 2026-12-04  
**Status:** in force, in part superseded  
**Superseded in part by:** D-230

**Question:** automatic releases and the fixed deploy only work once the working branch is merged into `alpha`. D-007 says no merge request is raised until the one full Codex review is done, and the pilot comes first. Does that still stand?

**Answer:** the owner answered: "Merge into alpha after fixing the github secrets that ar missing". So the working branch is merged into `alpha` once the secrets the new deploy needs are set, without waiting for the Codex review.

**Rules out:** holding the `alpha` merge for the Codex review; merging before the secrets are in place; reading this as permission to merge into `beta`, `release-candidate` or `main`; claiming the code on `alpha` has had a second-system review.

**Where:** issue #1166; the secrets are named there (`SFTP_PATH_ALPHA_DIR`, `SFTP_PATH_BETA_DIR`, `SFTP_PATH_LIVE_DIR`, and `SFTP_PATH_ROOT_DIR`, the folder above them).

**Supersedes in part:** D-007

Only for the merge into `alpha`. This does not answer whether `alpha` pre-releases may be published before the Codex review; the publishing switch stays off until the owner says.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
