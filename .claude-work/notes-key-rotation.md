# #582 item 3 — change the encryption key: notes for the coordinator

## RELEASE-NOTES.md line
- A global administrator can now change the portal's encryption key from Admin, Maintenance, Encryption key. It takes a database backup first, asks for a fresh sign-in and a typed phrase, keeps the old key in `_auth_keys/retired-keys.json` and re-seals every stored secret. Keep a fresh copy of `enc.key` AND `retired-keys.json` afterwards.

## What changed
- `SecretSettings` key ring (current key, then retired keys from `retired-keys.json`); `bootstrap.php` decrypt delegates to it; `AssetRegister` salt via `SecretSettings`; `Geocoder::forgetAllHomeEntries`.
- New `KeyRotation` class, page + handler under `admin/maintenance/`, Admin card, migration 491 (+ same rows appended at the end of `full_schema.sql`; Zoom column comments are in the CREATE TABLE because `check_backup_column_types.py` cannot read an ALTER).
- Health probe warns while values still need a retired key; backup-import tries retired keys; installer wording; package check refuses `retired-keys*`.
- Audit checks: `check_one_key_writer.py`, `check_one_key_reader.py`, `check_sealed_columns_listed.py` (all with --self-test, named in `pr-security.yml`); `check_activity_descriptions_personal.py` got one named pass-through entry (`KeyRotation::record`).
- Tests: `tools/encryption-key-selftest.php` (111 checks, 12 planted faults), `tools/encryption-key-pages-selftest.php` (38 checks, 3 plants); both in `run-all-selftests.sh` and `portal-selftests.yml`.
- Docs: runbook 2.2, 7.9, 8.6; help/disaster-recovery.php; help/admin.php. NOT edited (per rules): CHANGELOG, FEATURES, DEV_NOTES, RELEASE-NOTES, .claude/*, decisions.

## Verified
php -l on all changed PHP; every `tools/audit-checks/check_*.py` green after fixes; help-pages test and `check_help_page_references.py` green; both new tests green on local MariaDB 10.11.

## NOT verified
- MySQL 8.0/8.4/9.7 (only MariaDB here).
- `tools/settings-secrets-selftest.php`: passes every check up to its race section, which needs `performance_schema.data_lock_waits` (MySQL only; absent on MariaDB) — so not completed; no key-ring row added to it (the class test covers the ring).
- `tools/installer-selftest.php`: 34 of 198 fail here, IDENTICAL set at the untouched HEAD (measured in a worktree) — environment, not this change.
- `tools/package/package-selftest.sh`: run started, no failure lines seen, final exit status not read.
- Real crash/power cut mid-change, two simultaneous requests, a real large backup, mail-queue decrypt path through a real job.
- Gates are presence checks; they cannot see paths built from pieces.
- No hook needed in DbBackup/BackupArchive (not edited); the page uses `DbBackup::snapshot('pre-key-change')`.
