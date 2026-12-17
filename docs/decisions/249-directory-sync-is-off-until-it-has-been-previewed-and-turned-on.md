# D-249 · Directory sync is off until an administrator has seen a preview and turned it on

**Date:** 2026-12-17  
**Status:** in force

**Note on who decided:** made by Claude on the owner's brief of 17 December 2026 (directory user sync), for the owner to review. These are not the owner's words and the owner has not yet confirmed them.

**Question:** whether the portal should add and switch off accounts automatically from an organisation's Microsoft 365 or Google Workspace directory, and from when.

**Answer:** nothing happens by itself. Directory sync ships switched off. An administrator connects the directory, presses Preview and reads who would be created, switched off, brought back or left alone (the preview changes nothing). Only then can they turn it on, and turning it on needs a preview of the *current* set-up: changing the provider or any key empties the "previewed" mark, so a new set-up must be previewed again. A run is refused while the mark is empty, even if someone switched the setting on by hand in the settings editor. The daily job then does what the preview showed.

**Rules out:** turning it on without seeing a preview; a set-up that was previewed once and then changed carrying on unseen; the sync starting by itself when the portal is installed or updated.

**Where:** `web/_core/DirectorySync.php` (`directorysync.enabled` ships `false`; `directorysync.previewedAtUtc`), `web/_sql/337_directory_sync.sql`.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
