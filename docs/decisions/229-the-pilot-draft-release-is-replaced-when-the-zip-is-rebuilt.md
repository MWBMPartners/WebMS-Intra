# D-229 · The pilot draft release is replaced when the pilot zip is rebuilt

**Date:** 2026-12-04  
**Status:** in force

**Question:** the private draft release on GitHub still holds the oldest pilot zip. What should happen when the new zip is built and tested?

**Answer:** the owner chose: replace it. Upload the new zip as a new draft, then delete the old draft after checking its zip is still kept on the build machine.

**Rules out:** publishing the draft; deleting the old draft before the new one is up and the old zip is confirmed kept.

**Where:** issue #1166; `.claude/HANDOFF.md`.

**Supersedes:** nothing.

**Related:** D-224, D-222.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
