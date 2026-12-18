# D-252 · Custom logos may be animated, and every SVG is cleaned when it is uploaded

**Date:** 2026-12-17  
**Status:** in force

**Question:** may an organisation upload logos that move, and what happens to the security risk of SVG files?

**Answer:** the owner chose: yes, animated SVG and animated PNG (APNG) are allowed, but every uploaded SVG is security-checked and rebuilt from an allow-list at upload time, before anything is stored (and again when served). A file that fails is refused with a plain reason. Logos come in three shapes (square, wide, sign-in) and in normal, dark, colour-blind-safe and still (reduced motion) versions.

**Rules out:** storing an uploaded SVG as it arrived; serving SVG from a folder inside the web root; re-encoding APNG with an image library that would drop the animation.

**Where:** `SvgSanitiser`, `PngInspector`, `Site::logoFor()`, `web/_apps/brand/logo.php`, `web/_apps/admin/sites/logos/`; migration 350; test `tools/logo-svg-selftest.php`.

**Supersedes:** nothing. (Earlier rule: SVG logos were refused outright.)
