# D-237 · Installation zips are built on the owner's machine and handed to GitHub for the release

**Date:** 2026-12-16  
**Status:** in force

**Question:** when GitHub Actions was blocked by a billing problem, the owner was asked how finished work should reach them.

**Answer:** the owner fixed the billing, and added: "building ZIPs is really something that could be done on this device, and them 'handed back' to github for the releases. Similar to our previous discussions about minimising what is done on github, lets do whatever is possible to do localy and then send back to github". So the zip is built and checked locally and GitHub is given the finished file to publish; other work that can run locally is run locally.

**Rules out:** building the installation zip on a GitHub runner once the local route exists.

**Where:** to be built (its own issue); `tools/package/build.sh` already builds locally. Until then `package.yml` still builds on merge.

**Supersedes:** nothing in full.

Publishing from the release branches is unchanged; only where the zip is built changes (see D-225 for the earlier arrangement).

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
