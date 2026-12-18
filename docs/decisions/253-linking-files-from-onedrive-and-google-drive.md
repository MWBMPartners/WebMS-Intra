# D-253 · Linking files from OneDrive and Google Drive

**Date:** 2026-12-17  
**Status:** in force, in part superseded  
**Superseded in part by:** D-254 (the "Gate" bullet only); D-259 (members no longer connect their own account)

**Question:** how should the portal let an administrator add a file that lives in Microsoft OneDrive or Google Drive to Documents, without copying it and without widening who can open it?

**Answer:** the portal stores only the file's web address, its title and the name the company gives it, in an ordinary Documents entry with no stored file. An administrator connects their own account (Microsoft: `Files.Read offline_access`; Google: `drive.file`, the narrowest scope Google offers) and picks the file. Before the link is added the portal asks the company how the file is shared; anything other than "anybody with the link" shows a plain warning and needs a tick box. The portal never changes sharing: every request is a read, and a file's contents are never asked for. Microsoft files are browsed on the server; Google files are chosen with Google's own picker in the browser, because `drive.file` cannot list files from the server.

Decided with it, because the request left them open:
- **Gate:** administrators only, like uploading a document. A new capability (D-017) is a follow-up, not part of this change.
- **Outside-company list:** named in `OutsideServices::NAMED` as the request said, not in `USED_BY_ORGANISATION`.
- **Erasure:** a person's connection (tokens) is erased with them. A link they added stays, like a document they uploaded; its address can contain a business account name, so this is recorded as an owner decision to confirm.
- **Not reachable:** SharePoint libraries outside a person's own OneDrive, because `Files.Read` on the person's own drive is all that is asked for.

**Rules out:** copying the file; a scope that can write or share; a `HTTP_HOST`-built return address (the address comes from `PortalAddress`).

**Where:** `web/_core/LinkedFiles.php`, `web/_apps/documents/link/`, `web/_apps/account/integrations/files*.php`, `web/_apps/admin/integrations/files/`, migration 337. Test: `tools/linked-files-selftest.php` (stand-in servers only; nothing has been tried against the real companies).

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
