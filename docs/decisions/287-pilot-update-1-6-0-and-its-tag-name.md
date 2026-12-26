# D-287 · The next pilot update is 1.6.0 and carries stay-signed-in

**Date:** 2026-12-22  
**Status:** in force

**Question:** the build made on 22 December 2026 was named v1.5.0-alpha.3, though it holds many new features. Should it have been 1.6.0?

**Answer:** yes. D-248 says new features take the middle number, and the number is raised in the pull request that completes the update; nobody raised it. The owner chose to raise it to **1.6.0** and rebuild, and to put stay-signed-in (D-286) into that same build before it is made. The owner named the build "1.6.0-alpha.4". The release workflow counts alpha builds per number, so by its own rule the tag would be v1.6.0-alpha.1; making it alpha.4 means changing that counter rule, which is a separate choice to put to the owner when the build is made. The wrongly numbered v1.5.0-alpha.3 stays on the Releases page (D-227).

**Rules out:** shipping the 1.5.0 build as the final pilot zip; pushing a tag by hand.

**Where:** `web/_core/version.php`, `.github/workflows/package.yml`. Supersedes nothing; applies D-248.
