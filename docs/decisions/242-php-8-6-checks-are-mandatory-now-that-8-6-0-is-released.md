# D-242 · PHP 8.6 checks are mandatory now that 8.6.0 is released

**Date:** 2026-12-16  
**Status:** in force

**Question:** PHP 8.6.0 was released on 19 November 2026. Can the PHP 8.6 checks, which until now ran as previews that could fail without stopping anything, be made mandatory?

**Answer:** yes. The strict 8.6 lint blocks in the pull-request check, the deploy and the package build, and the whole self-test suite on 8.6 is a blocking job. A PHP 8.6 that cannot be set up fails them too.

**Rules out:** leaving the 8.6 checks advisory; skipping a suite on 8.6 to make the job green.

**Where:** `.github/workflows/php-static-analysis.yml`, `.github/workflows/deploy.yml`, `.github/workflows/package.yml`, `.github/workflows/portal-selftests.yml`. No ruleset was changed by this: the required check `PHP -l lint` keeps its name and now includes 8.6.

**Supersedes in part:** D-225 (only the arrangement, recorded in the workflow headers as part of that work, that the PHP 8.6 steps and job were previews that never blocked).

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
