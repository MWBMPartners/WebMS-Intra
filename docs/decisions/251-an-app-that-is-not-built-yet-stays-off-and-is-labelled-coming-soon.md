# D-251 · An app that is not built yet stays off and is labelled "Coming soon"

**Date:** 2026-12-17  
**Status:** in force

**Question:** what should Admin, Apps do with an app that is listed but does not work yet?

**Answer:** the owner chose: keep it switched off and mark it "Coming soon" on its card. It has no Enable button, cannot be switched on (the form is refused as well as hidden), and always reads as off even if a stored setting says otherwise. An app card marks itself with `'comingSoon' => true`.

**Rules out:** letting an unfinished app be switched on; hiding unfinished apps from the list.

**Where:** `AppRegistry::isEnabled()` / `isEnabledForSite()`, `web/_apps/admin/apps/index.php`, `web/_core/apps/google-meet.php` (the first card marked so).

**Supersedes:** nothing.
