# Design: changing the encryption key (#582 item 3)

Planned by an Opus reviewer, 19 December 2026. Owner decisions already taken (do not reopen):
old key goes to a protected retired-keys file (kept so older backups stay readable; deletable later on purpose);
the portal makes the new random key and shows only a fingerprint; before starting: typed confirmation phrase
(checked on the server) + a fresh sign-in just before + an automatic database backup first (refuse if it fails);
home-position cache is EMPTIED as part of the change (fingerprints change); the change REFUSES while rows are
waiting in `tblRestoreHeldRows`; NO swap-back button (way back = the safety backup + the retired key).

## How the key works today
- libsodium `crypto_secretbox`; key = `sodium_hex2bin(hash('sha256', <whole enc.key file contents>))`; stored form
  `base64(24-byte nonce ‖ ciphertext+MAC)`. NO key id is stored; a wrong key fails the MAC and returns false, so
  "try the current key, then each retired key" is exact and a mixed state is readable.
- Key read in three places that must agree: `web/_core/bootstrap.php` (`portal_key_file_contents()` ~266,
  `encrypt_setting()` ~288, `decrypt_setting()`), `web/_core/SecretSettings.php` (`openOnce()` ~619, `key()` ~656 cached
  in `self::$key` for the request, `keyFilePath()` ~673, `keyFileContents()` ~718, `seal()` ~357, `open()` ~181).
  `Auth::encrypt()/decrypt()` (~4484-4525) and `MailQueue::seal()/unseal()` (~631-646) wrap those.
- The key file is also a SALT (not encryption) in `AssetRegister::saltedHash()` (~1066, own copy of the file read) and
  `AddressFingerprint::installationKey()` (~170) used by rate-limit fingerprints and Geocoder home cache keys
  (`homeCacheKey()`, `rememberedKeysFor()` used by the #1067 erasure step). Changing the key changes all of these.
- Installer: `web/_install/index.php` (`INSTALL_ENC_KEY_FILE`), guidance "copy enc.key" ~2306, ~4866-4879.

## Everything sealed with the key (SEALED_COLUMNS) — re-run `grep -rn "encrypt_setting\|decrypt_setting\|SecretSettings::seal\|Auth::encrypt" web` first and compare
| table | column(s) |
|---|---|
| tblSettings | settingValue where isSensitive = 1 |
| tblUsers | totpSecret |
| tblZoomAccount, tblTeamsAccount, tblFileLinkAccount | accessTokenEnc, refreshTokenEnc |
| tblChatAlertChannel | webhookSealed |
| tblMailercloudSetup | apiKeySealed |
| tblAssets | licenseKey |
| tblMailQueue | bodyHtml, bodyText (can be large; batch ~500 rows) |
| tblRestoreHeldRows | rowJson (REFUSE to start while any row waits; do not re-seal inside it) |
Also: BackupArchive downloads made in KEY_BOTH mode mix the key file into the archive key (BackupArchive.php ~123, 268,
541; backup-download.php ~181; backup-import.php ~325 reads the CURRENT file only).
NOT protected by this key (the page must say so): password hashes, two-factor backup codes, tblWebhooks.signingSecret
(plain), API keys (hashed), server snapshot files in _backups (carry ciphertext under the key of their day), the
off-site copy (own offsite.key), the database login (auth_creds.php), WebPush message encryption.

## Files (in `_auth_keys/`, mode 0600, each written as a temp file in the same folder, fclose checked, read back, then rename)
- `enc.key.new` — the new key while the change is made.
- `retired-keys.json` — `{"v":1,"keys":[{"fp":"<first 16 hex of sha256(contents)>","retiredAtUtc":..., "b64":"<base64 of old file contents>"}]}`.
New key = `bin2hex(random_bytes(32))` (64 chars = KEY_FILE_BYTES). Only its fingerprint (first 16 hex of the SHA-256 of
the file contents) is ever shown. `_auth_keys` is already excluded from the off-site script, the emergency zip and the
package; add a fixture for `_auth_keys/retired-keys.json` to `tools/package/package-selftest.sh`.

## Reader change (minimal)
`SecretSettings` gets a key ring: current key + retired keys. `openOnce()` tries current first, then each retired.
`decrypt_setting()` in bootstrap delegates to it (so Auth/MailQueue follow). Writing always uses the current key only.
Add `SecretSettings::sealedWithRetired(string): bool`, `fingerprintOf()`, `resetKeyCache()`, `retiredKeys()`,
`keyRingContents()`. `AssetRegister::saltedHash()` and `bootstrap.php` must ask `SecretSettings` for the key file.

## Class `Portal\Core\KeyRotation` (the ONE writer of enc.key / enc.key.new / retired-keys.json)
Steps for `begin()`:
0. Guards (below). `TimeLimit::atLeast(...)`; named lock `GET_LOCK(LEFT(SHA2('key-rotation',256),40), 0)` (SHA2 not SHA1:
   MySQL 9.7 has no SHA1) so two runs refuse each other. Refuse if tblRestoreHeldRows has any waiting row.
1. `DbBackup::snapshot('pre-key-change')`; refuse if not success.
2. Write `enc.key.new`, read back.
3. Append the CURRENT key to retired-keys.json (temp + rename), read back. Do not continue unless the old key is on disk twice.
4. `rename(enc.key.new, enc.key)` (atomic). From now every reader works (new key first, old through fallback). Call
   `SecretSettings::resetKeyCache()`.
5. Re-seal pass over `SEALED_COLUMNS`: per table/batch, in a transaction `SELECT pk, col ... FOR UPDATE`; skip values that
   open with the current key; for a value that opens only with a retired key, seal the opened value with the current key,
   check it opens, `UPDATE ... WHERE pk = ? AND col = <old value>`; commit.
6. Empty the home entries of `tblGeocodeCache` (Geocoder method; fingerprints changed). Count what still opens only with a
   retired key. Write the activity line.
`finish()`: step 5-6 alone, same gate minus phrase/proof/snapshot; running twice changes nothing the second time.
`deleteRetired($fp)`: phrase `DELETE THIS KEY <fp8>` + fresh proof; refused while stored values still open only with that
key unless a second tick "I accept N values become unreadable"; file rewritten temp + rename.
If the process dies: before step 3 nothing changed (leftover enc.key.new shown and removed by next run); after 3 before 4
the old key is listed as retired while current (harmless; next run sees fp(current) in retired and goes on); after 4 every
value is readable and the page + health say "N values still use a retired key. Press Finish."; a rolled-back batch is the
same state.

## The page
- Addresses `admin/maintenance/encryption-key` and `admin/maintenance/encryption-key/save` (all POST actions): routes in
  `full_schema.sql` AND migration **491**. Global administrator only (`App::isRootAdmin()`; follow `admin/maintenance/backup.php`
  patterns), POST + `Auth::verifyCsrf()`, refused during an emergency shutdown (`Maintenance::emergencyState()`).
- Shows: current key fingerprint (first 16 hex), whether `.new` or unfinished state exists, per-table counts of values on
  the current key / a retired key / unreadable, the NOT-protected list, retired keys list (fingerprint, retired date, how many
  stored values still need it).
- Start requires ALL, in this order: typed phrase exactly `CHANGE THE ENCRYPTION KEY` (trim, case kept); a fresh sign-in
  proof `SelfServicePassword` style (see `account/merge-save.php` ~82-99 and `account/merge.php` for how methods are offered
  because /login bounces a signed-in person; spend the proof only after step 4 succeeds); the snapshot.
- Activity log, fixed words and numbers only: `EncryptionKeyChanged` (new fp8, old fp8, N re-sealed, M left),
  `EncryptionKeyFinish`, `RetiredKeyDeleted` (fp8 + count), `EncryptionKeyChangeRefused` (reason word). Never a key and
  never more than 8 hex of a fingerprint.
- The success message and the runbook say: take a fresh copy of BOTH `enc.key` and `retired-keys.json` straight after, and
  that deleting the retired key is what completes a response to a LEAK (a leak also needs every outside secret re-issued).
- Health (`web/_apps/cron/_health-probes.php` ~615-640): a third state, a WARNING, "N values are still sealed with a retired
  key" (not "unreadable").
- `backup-import.php` ~321-359: for KEY_BOTH archives try the current key file, then each retired key's contents.
- Installer wording (~2306, ~4866-4879): also "and retired-keys.json if there is one"; its "cannot open" count uses the ring.
- Runbook `docs/disaster-recovery-runbook.md` §7.9 (currently says no tool exists), §2.2 and §8.6; `help/disaster-recovery.php`;
  `help/admin.php` ~282.

## Hard gates to add (each named in `.github/workflows/pr-security.yml`; there is no folder glob; each with a self-test/plants)
- `check_one_key_writer.py`: nothing under web/ except KeyRotation.php and the installer writes enc.key, enc.key.new or
  retired-keys.json (file_put_contents/fopen/rename/unlink/copy near those names). Fails both ways on its exception list.
- `check_one_key_reader.py`: no `_auth_keys' . DIRECTORY_SEPARATOR . 'enc.key'` path outside SecretSettings, KeyRotation and the installer.
- `check_sealed_columns_listed.py`: every schema column whose comment says Encrypted/Sealed/SecretSettings (plus the known
  uncommented ones — add comments to tblAssets.licenseKey and tblZoomAccount via the migration) is in
  `KeyRotation::SEALED_COLUMNS`, and the reverse.

## Tests: `tools/encryption-key-selftest.php` (real MySQL, throwaway PORTAL_ROOT copy of `_auth_keys`)
A key ring (value sealed with A opens after change to B; wrong key -> null never rubbish; current first). B full change (every
SEALED_COLUMNS table seeded under old key; afterwards opens with new key alone with retired file moved aside; enc.key 0600).
C crash at each step (before 3, before 4, before 5, mid-5 exception) -> everything readable and Finish completes.
D guards, each planted red: wrong phrase; no proof; stale proof; proof for another user; not a root admin; GET not POST; no
CSRF; snapshot failure leaves enc.key byte-identical; held rows waiting refuse; two runs at once. E retired key delete refused
while needed, with tick the values show unreadable on health. F restore of an old snapshot after the change: readable, health
shows the retired warning, Finish clears it. G a KEY_BOTH archive made before the change imports after. H activity lines hold no
64-hex run and <= 8 hex of a fingerprint; retired file never in the package or emergency zip. Add a key-ring row to
`tools/settings-secrets-selftest.php`.
