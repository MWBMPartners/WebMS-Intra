# D-300 · The next build is named 1.6.0-alpha.4

**Date:** 2026-12-26  
**Status:** in force

**Question:** D-287 named the next test build 1.6.0-alpha.4, but the release workflow counts alpha builds from 1 for each new version, so left alone it would be 1.6.0-alpha.1. Which name?

**Answer:** **1.6.0-alpha.4**. The release workflow's alpha counter rule therefore changes. The change is made later; it is not made yet.

**Rules out:** publishing it as 1.6.0-alpha.1; pushing a tag by hand.

**Where:** `.github/workflows/package.yml`, not changed yet. Settles the choice D-287 left open. Issue #1272.
