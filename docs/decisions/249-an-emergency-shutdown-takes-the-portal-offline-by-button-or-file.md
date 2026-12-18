# D-249 · An emergency shutdown takes the portal offline, by a button or by a file

**Date:** 2026-12-17  
**Status:** in force

**Question:** the owner asked for a quick "offline" switch like the one the upgrade uses, to turn the whole system off in an emergency or a security incident (as many organisations had to for the October 2026 PHP flaws). Asked: may administrators still sign in, how is it switched, and what else stops.

**Answer:** (1) Global administrators only can still sign in; everyone else is shut out. (2) Either of two switches is enough: a button on Admin, Maintenance, Emergency shutdown, or a file named `.offline` beside the `_core` folder (created or deleted over SFTP or the hosting panel). The button can first take a copy of the database and of the installation's files. (3) It also stops API keys, the public website's feeds, scheduled-job addresses, and every e-mail and text message, and the button ends every sign-in. The file cannot write to the database, so it does not end sign-ins. A page cannot undo the file switch; only deleting the file does.

**Rules out:** letting ordinary administrators in; a switch that works only through the database; a shutdown that still sends mail.

**Where:** `Portal\Core\Maintenance` (`emergencyState()`, `isEmergency()`), `web/_apps/admin/maintenance/emergency.php`, `Portal\Core\EmergencyFilesBackup`, guards in `Mailer::send()` and `Sms::send()`; migration 340. Test: `tools/emergency-offline-selftest.php`.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
