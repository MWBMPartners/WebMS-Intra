# D-265 · Backups: a typed name, a safety copy first, never delete the last copy, and the emergency file copy expires

**Date:** 2026-12-19  
**Status:** in force

**Question:** should backup download and restore be as careful as iHymns' and what should the emergency files copy do?

**Answer:** the owner chose, in answer to questions put to them: A whole restore and a delete each need the snapshot's own name typed and checked on the SERVER (iHymns checks only in the browser). A whole restore first takes a safety copy of what is there and is REFUSED if that copy cannot be made. The only finished backup cannot be deleted. The emergency shutdown's files copy (unencrypted, holds uploads) is listed on the Backup page, can be deleted with a typed name, and removes itself after 7 days. Logos are put into the backup (only `_uploads/brand`, never other uploads), each checked by a fingerprint, and a restore puts them back.

**Rules out:** warning-only safety copy; a typed word checked only in the browser; keeping the files copy for ever; putting any upload other than logos into the database backup.

**Where:** `backup.php`, `DbBackup::deleteSnapshot()` / `isTheOnlyFinishedSnapshot()`, `EmergencyFilesBackup`, `cron/backup-run.php`; issues #1252, #1226.
