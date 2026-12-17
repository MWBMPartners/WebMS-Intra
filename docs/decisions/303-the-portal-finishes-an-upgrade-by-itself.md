# D-303 · The portal finishes an upgrade by itself

**Date:** 2026-12-17  
**Status:** in force

**Question:** the owner asked, on 17 December 2026: "can the upgrade process not be as simple process as install, where it just does what it needs to do?" Upgrading meant uploading the new files, signing in as a global administrator, opening the Upgrade page, understanding a list of database changes and pressing its button.

**Answer:** yes. Once every file of the new installation package has arrived, the portal takes its safety copy of the database, applies the database changes, records the new version and opens again, without anybody pressing anything. A person is asked only when something stops it: the upload is incomplete, a change fails, no safety copy can be made, or two attempts started and never finished. Updating by itself can be switched off on the Upgrade page.

This changes a rule from #499 (13 October 2026), which was never a numbered decision: "the portal never records the version by itself; only the Upgrade page's button does". That rule existed because a request could record the new version while only half the files had been uploaded. The package now carries a list of its own files with their checksums, and nothing runs until every one is present and matches, so the reason for the rule is answered. Opening a page still records nothing.

**Rules out:** starting an upgrade when the list of files is missing, is for another version or does not match; retrying by itself after a failure; upgrading without a safety copy unless a person decides to; telling anybody but a global administrator why an upgrade stopped.

**Where:** `web/_core/AutoUpgrade.php` (whether it may start), `web/_core/PackageFiles.php` (the list), `web/_core/Upgrader.php` (the run, shared with the button), `web/public_html/index.php` (the address `/upgrade/continue`), `tools/package/build.sh` (writes the list). Test: section V of `tools/upgrade-pages-selftest.php`. #1248.

**Supersedes:** nothing numbered. It replaces the #499 rule quoted above.

**Note added 28 December 2026:** first written on 17 December as D-249 on a branch that was not merged; D-249 was then used for the emergency shutdown, so it is numbered D-303 here. During an emergency shutdown nothing upgrades by itself. The database change is `519_upgrade_automatic.sql`.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
