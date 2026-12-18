# D-254 · Linking files into Documents is a capability

**Date:** 2026-12-17  
**Status:** in force, in part superseded  
**Superseded in part by:** D-255 (each person no longer connects their own account)

**Question:** who may connect their own OneDrive or Google Drive and add a link to one of their files in Documents? D-253 said administrators only, with a capability as a follow-up.

**Answer:** a capability, as D-017 requires for any new gate. `documents.link` ("Link files into Documents") ships pointing at a new standard role, `document_linker` (migration 338), which is granted to nobody. Out of the box nothing changes: only administrators link files, as before. An organisation may give the role to others or point the permission at a different role. An administrator always passes. Each person still connects their own account.

**What stays administrator-only:** the installation's Microsoft and Google settings (global administrator), editing and deleting documents, and uploading.

**Rules out:** a hard-coded role check for linking.

**Where:** `web/_core/Capabilities.php` (`DOCUMENTS_LINK`), `web/_core/Roles.php`, migration 338, `web/_apps/documents/link/_gate.php`, `web/_apps/account/integrations/files*.php`, `web/_apps/documents/index.php`. Tests: `tools/capabilities-selftest.php`, `tools/roles-selftest.php`, B03a-B03d of `tools/linked-files-selftest.php`.

**Supersedes:** the "Gate" bullet of D-253.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
