# D-251 · An erased person stays remembered by a one-way fingerprint, with no account, so they are not created again

**Date:** 2026-12-17  
**Status:** in force

**Note on who decided:** made by Claude on the owner's brief of 17 December 2026 (directory user sync), for the owner to review. These are not the owner's words and the owner has not yet confirmed them.

**Question:** a person who asked to be forgotten may still be in the organisation's directory. If the portal forgets them completely, the next nightly sync would create their account again. What may it keep?

**Answer:** it keeps one row per person with a one-way fingerprint of the directory's own identifier for them. The fingerprint cannot be turned back into a name or an address. When the account is erased the row stays, its account number is emptied, and the plan treats such a row as "never create again". The personal-data catalogue records this table with the decision "unlink": erasure empties the account link and keeps the fingerprint. No name, e-mail address or message from the directory is ever stored, and the run record holds counts and one fixed word only.

**Rules out:** recreating an erased person on the next run; keeping a name or address of an erased person so the sync can recognise them; deleting the fingerprint row at erasure.

**Where:** `web/_sql/337_directory_sync.sql` (`tblDirectorySyncPerson`), `web/_core/personal-data-catalogue.php`, `web/_core/GdprEraser.php` rules via the catalogue.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*

## Known gap

The mark exists only for people the sync had already recorded. Somebody erased before the sync first saw them leaves no account, no address and no fingerprint to match, so if they are still in the directory the preview lists them as "would be created". An administrator sees this before anything happens, but it is not prevented. Closing it needs the erasure itself to keep a fingerprint, which belongs to the erasure code and was not changed here.
