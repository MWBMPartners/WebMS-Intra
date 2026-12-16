# D-234 · Upgrading or reconnecting to an existing portal's data needs an administrator's sign-in

**Date:** 2026-12-15  
**Status:** in force

**Question:** When a fresh copy of the files is pointed at a database holding a working WebMS and the person chooses to keep its data, what must they prove, beyond the installation code and the database password?

**Answer:** the owner chose: also the e-mail address and password of an existing top-level administrator from that database.

**Rules out:** letting the installation code and database password alone attach new files to members' data. Does not apply to wiping (D-233).

**Where:** issue #1187; `web/_install/`.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
