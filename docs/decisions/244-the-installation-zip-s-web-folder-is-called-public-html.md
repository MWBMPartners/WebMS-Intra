# D-244 · The installation zip's web folder is called public_html

**Date:** 2026-12-16  
**Status:** in force

**Question:** the installation zip renamed the portal's public folder from `public_html` to `admin_html` (the answer of 12 October 2026, kept so that the public website, #493, could later take the name `public_html`). Should it keep doing that?

**Answer:** no. The zip contains the public folder as `public_html`, the name it has in the repository and the name the owner's hosting and their other projects use for a domain's public folder. The private folders (`_core`, `_sql`, `_libraries` and the rest) sit beside it, outside what the web can reach. The reason for the earlier name no longer holds: the public website was built to be served from this same folder and told apart by the address, so it needs no folder of its own. No customer installation existed when this was decided.

**Rules out:** a package whose public folder has any other name (`check-package.py` refuses one, whatever `build.sh` says); private folders inside the public folder; calling a beta or alpha package "the live portal" on the installer's pages because its folder is named `public_html`.

**Where:** `tools/package/build.sh` (`STAFF_WEB_FOLDER`), `tools/package/check-package.py` (`REQUIRED_WEB_FOLDER`), `tools/package/package-selftest.sh` (case C27), `web/_install/install_common.php` (`installChannelWordsForTestPackage()`), `docs/INSTALL.md`. Not changed: the name the SFTP deploy gives the folder on the server (`STAFF_WEB_DIR_DEFAULT` in `tools/deploy/resolve-settings.sh`).

**Supersedes:** the choice of 12 October 2026 (decision 3 of the roll-out plan) as far as it applied to the package. That choice has no file of its own in this register.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
