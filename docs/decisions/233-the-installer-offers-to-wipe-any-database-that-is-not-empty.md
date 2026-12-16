# D-233 · The installer offers to wipe a database that is not empty, with a warning

**Date:** 2026-12-15  
**Status:** in force

**Question:** When the installer is pointed at a database that already holds a finished WebMS install, or `tbl` tables the portal does not recognise, it refuses outright. Should it offer to overwrite the database instead?

**Answer:** the owner: "the existing database isnt used, so happy for it to be overwritten. The installer shouold offer this (with warning of course) as well". Wiping is offered in those cases, behind the installation code and a typed confirmation, with a warning that says what will be deleted and what is kept. The installer also works out whether the database is a valid WebMS install and offers its upgrade path (owner, same day).

**Rules out:** refusing such a database with no way forward; wiping without a warning naming what goes, or without the typed confirmation.

**Where:** issue #1187; `web/_install/`.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
