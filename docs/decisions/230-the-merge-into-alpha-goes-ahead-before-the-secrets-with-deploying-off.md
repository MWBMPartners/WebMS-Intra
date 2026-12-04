# D-230 · The merge into `alpha` goes ahead now, with deploying switched off until the folder secrets exist

**Date:** 2026-12-04  
**Status:** in force

**Question:** D-226 said to merge into `alpha` once the missing deploy secrets were in place. The owner then asked: may the merge happen now?

**Answer:** the owner wrote: "can you merge into alpha? this gets my approval". Checked the same day: `SFTP_PATH_ALPHA_DIR`, `SFTP_PATH_BETA_DIR` and `SFTP_PATH_LIVE_DIR` were still not set. So the merge goes ahead, and the repository variable `SFTP_ENABLED` is set to `false` first, so that nothing is uploaded to any server.

**Rules out:** switching deploying back on before the three secrets exist and a dry run from `alpha` has been read; reading this as permission to merge into `beta`, `release-candidate` or `main`; claiming the code on `alpha` has had a Codex review.

**Where:** issue #1166; `.claude/HANDOFF.md`.

**Supersedes in part:** D-226

Only its condition that the secrets come first.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
