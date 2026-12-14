# D-232 · Code Security is the owner's to switch on, and later fixes get their own pull request per branch

**Date:** 2026-12-14  
**Status:** in force

**Question:** GitHub's paid Code Security feature is off for this private repository, so code-scan results cannot be shown in the Security tab and code-scanning alerts cannot be read. Also: after the three consolidated pull requests (1179, 1180, 1182) merged, later fixes needed new pull requests. And: may a real fault in the installation-zip build, found by the advisory PHP 8.6 test run, be fixed without asking?

**Answer:** the owner chose: (1) they will switch Code Security on themselves, under Settings, Code security; Claude then removes the two "ignore a refused upload" lines (`continue-on-error` on CodeQL's analyse step and on Psalm's upload step) and reviews every alert; (2) each later fix gets its own new pull request into the branch it targets, merged once its checks pass; (3) a real fault in the zip build is fixed without asking, then reported.

**Rules out:** switching Code Security on from Claude's side (the proxy refuses settings writes); leaving the two upload lines in place after Code Security is on; holding up fixes to ask before each new pull request.

**Where:** pull requests 1179, 1180, 1182, 1183, 1184; `.github/workflows/codeql.yml`, `.github/workflows/php-static-analysis.yml`.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
