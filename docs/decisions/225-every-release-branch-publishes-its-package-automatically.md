# D-225 · Every release branch publishes its package to GitHub Releases automatically

**Date:** 2026-12-04  
**Status:** in force, in part superseded  
**Superseded in part by:** D-242 (the PHP 8.6 previews only)

**Question:** the owner asked whether `alpha`, `beta`, `release-candidate` and `main` could each build a downloadable zip of what goes onto a host (for a new installation and for an upgrade) and publish it as a GitHub release, named by the application's version number, the first three as pre-releases, every release with user-friendly notes; and that this be a standing rule any assistant can read.

**Answer:** yes. A merge into one of those four branches that changes what goes into the zip builds it, checks it and publishes it: `v<n>` on `main` (the only release marked "Latest"); `v<n>-rc.N`, `v<n>-beta.N` and `v<n>-alpha.N` as pre-releases, with `<n>` read from `web/_core/version.php`. Every release carries plain-English notes taken from `RELEASE-NOTES.md`, which a change under `web/` adds a line to (or says `Release-note: none` in its commit). The notes also say whether a database upgrade is needed, how to install or upgrade, and the checksum.

**One zip:** asked on 4 December 2026 whether one zip or two, the owner chose one zip serving both a new installation and an upgrade.

**Rules out:** alpha and beta zips kept only as run downloads; release tags pushed by a person; release notes taken from the developer change log alone; raising the version number on `alpha` or `beta` (D-024).

**Where:** `.github/workflows/package.yml`, `.github/workflows/auto-merge-alpha.yml`, `tools/package/`, `RELEASE-NOTES.md`, `tools/audit-checks/check_release_notes.py`; issue #1166.

**What it does not do on its own:** nothing is published until the repository variable `PACKAGE_PUBLISH_ENABLED` is set to `true`, which is the owner's to do, and nothing happens on a branch until these files are on it. Also, a pull request into `alpha` that GitHub merges by itself (auto-merge) produces no build until `package.yml` is on `main`; until then only a merge made by a person, or a push, does.

**Supersedes:** the owner's choice of 13 October 2026, written only in the comments of `package.yml` and never registered, that `alpha` and `beta` packages were never published.

**Related:** D-024, D-218, D-222, D-224 (the pilot zip stays a private draft; D-218's "never uploaded as a release" was about the pilot).

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
