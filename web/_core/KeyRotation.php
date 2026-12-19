<?php
// Path: web/_core/KeyRotation.php
/**
 * -----------------------------------------------------------------------------
 * KeyRotation — changing the portal's encryption key 🔑 (#582 item 3)
 * -----------------------------------------------------------------------------
 * The ONE class that writes `_auth_keys/enc.key`, `enc.key.new` and
 * `retired-keys.json` (the installer writes the first key itself, because it
 * runs before any of this exists). `tools/audit-checks/check_one_key_writer.py`
 * fails the build when anything else under web/ does.
 *
 * WHAT THE KEY PROTECTS. Every stored secret the portal scrambles (provider
 * keys, sign-in tokens, authenticator secrets, queued e-mail bodies, a licence
 * key) is sealed with a key made from the contents of `enc.key`. A stored
 * value does NOT say which key sealed it; a wrong key simply fails the check
 * built into the value. That is what makes a change safe: after it, a value
 * is opened with the NEW key first and then each RETIRED key, so a value not
 * yet re-sealed, a row brought back by restoring an old backup, and a backup
 * file made before the change all stay readable. SecretSettings holds that key
 * ring (see keyRing()).
 *
 * THE OWNER'S DECISIONS (19 December 2026 — do not reopen):
 *   - the old key goes into `retired-keys.json` (kept so older backups stay
 *     readable; an administrator may delete an entry later, on purpose);
 *   - the portal makes the new key itself (64 random letters and digits, the
 *     same as the installer) and shows only a FINGERPRINT, never the key;
 *   - before it starts: a typed phrase (checked here, on the server), a
 *     sign-in made in the last five minutes, and an automatic database
 *     backup — and no backup, no change;
 *   - the remembered home map positions are EMPTIED (their fingerprints are
 *     made with this key, so they stop matching; left alone, an erasure
 *     request could no longer find a person's remembered home);
 *   - it REFUSES while rows a restore could not put back are waiting in
 *     `tblRestoreHeldRows` (they hold sealed settings, and are not re-sealed);
 *   - there is NO swap-back button: the way back is the backup taken first
 *     plus the retired key in the key file.
 *
 * ORDER OF begin(), and what a crash at each point leaves:
 *   0. gates, the named lock, held rows, the backup (nothing changed yet);
 *   1. `enc.key.new` written and read back          (a leftover file; harmless);
 *   2. the CURRENT key appended to `retired-keys.json`, read back — the old
 *      key is on disk twice before anything else moves (the old key is listed
 *      as retired while still current; harmless, the next run notices);
 *   3. `rename(enc.key.new, enc.key)` — one atomic step. From here every value
 *      is readable (new key first, old through the ring);
 *   4. re-seal every value under the new key, a batch at a time, each batch
 *      one transaction with the rows locked; a batch that fails is rolled
 *      back whole (the values stay on the old key, still readable);
 *   5. empty the remembered home positions; count what still needs a retired key.
 * finish() is steps 4 and 5 alone, safe to press any number of times.
 *
 * WHAT IT CANNOT DO, said on the page too: it does not touch password hashes,
 * two-factor backup codes, `tblWebhooks.signingSecret` (stored as typed), API
 * keys (stored as a hash), the files already in `_backups` (they carry values
 * under the key of their own day), the off-site copy (its own key) or the
 * database login. A change made because the key LEAKED is not complete until
 * the retired key is deleted AND every outside secret (provider keys, tokens,
 * webhook addresses) has been issued again, because the old values were
 * readable with the old key.
 *
 * LOGGING. Fixed words and numbers; never a key and never more than the first
 * 8 hex letters of a fingerprint.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class KeyRotation
{
    /** What must be typed to start a change. Compared exactly after trimming; capitals count. */
    public const PHRASE = 'CHANGE THE ENCRYPTION KEY';

    /** The start of the phrase that deletes one retired key; the key's first 8 letters follow. */
    public const DELETE_PHRASE_START = 'DELETE THIS KEY ';

    /** How many bytes of random the new key has before it is written as hex: 64 characters, as the installer writes. */
    private const NEW_KEY_BYTES = 32;

    /**
     * 🔐 EVERY stored column that holds a value sealed with the key, and the
     * rows of each that are. `tools/audit-checks/check_sealed_columns_listed.py`
     * compares this list with the install script's column comments, both ways,
     * so a column that is sealed but not here (and would be left on the old
     * key, then unreadable once the retired key is deleted) fails the build.
     *
     * One entry per table: the key column, the sealed columns, and an SQL test
     * for which rows hold a sealed value. `batch` is how many rows go in one
     * transaction (queued e-mail bodies can be large).
     */
    public const SEALED_COLUMNS = [
        'tblSettings'         => ['pk' => 'settingID', 'columns' => ['settingValue'], 'where' => '`isSensitive` = 1', 'batch' => 200],
        'tblUsers'            => ['pk' => 'userID', 'columns' => ['totpSecret'], 'where' => '', 'batch' => 200],
        'tblZoomAccount'      => ['pk' => 'accountID', 'columns' => ['accessTokenEnc', 'refreshTokenEnc'], 'where' => '', 'batch' => 200],
        'tblTeamsAccount'     => ['pk' => 'accountID', 'columns' => ['accessTokenEnc', 'refreshTokenEnc'], 'where' => '', 'batch' => 200],
        'tblFileLinkAccount'  => ['pk' => 'accountID', 'columns' => ['accessTokenEnc', 'refreshTokenEnc'], 'where' => '', 'batch' => 200],
        'tblChatAlertChannel' => ['pk' => 'channelID', 'columns' => ['webhookSealed'], 'where' => '', 'batch' => 200],
        'tblMailercloudSetup' => ['pk' => 'siteID', 'columns' => ['apiKeySealed'], 'where' => '', 'batch' => 200],
        'tblAssets'           => ['pk' => 'assetID', 'columns' => ['licenseKey'], 'where' => '', 'batch' => 200],
        'tblMailQueue'        => ['pk' => 'queueID', 'columns' => ['bodyHtml', 'bodyText'], 'where' => '', 'batch' => 100],
    ];

    /**
     * 🧊 Columns that hold sealed values but are deliberately NOT re-sealed.
     * `tblRestoreHeldRows.rowJson` copies whole rows (settings among them)
     * out of a restore; a change REFUSES while any row waits there, so there
     * is nothing in it to re-seal, and re-sealing inside a JSON copy would be
     * a second, untested writer. Named so the audit check can see the choice.
     */
    public const NOT_RESEALED = [
        'tblRestoreHeldRows' => ['rowJson'],
    ];

    /** What the page says the key does NOT protect (also the runbook's list). */
    public const NOT_PROTECTED_BY_THIS_KEY = [
        'Sign-in password hashes (they are one-way and use no key).',
        'Two-step sign-in backup codes (stored one-way).',
        'Webhook signing secrets (stored as typed).',
        'API keys (stored as a one-way hash).',
        'Backups already made in the _backups folder (they carry values under the key of their own day; the retired key opens them).',
        'The off-site copy (it has its own key file).',
        'The database login (auth_creds.php).',
        'Web push message encryption.',
    ];

    // =========================================================================
    // 🚪 The gates (they take FACTS, so the page and the class cannot disagree)
    // =========================================================================

    /**
     * Who may start a change, and with what? A refusal WORD, or '' for yes.
     * Asked by the page's save handler and again by begin(): never a second
     * copy of the rule anywhere else.
     *
     * @param array{isGlobalAdmin?: bool, emergency?: bool, typed?: string, provedRecently?: bool} $facts
     */
    public static function whyNotAllowedToStart(array $facts): string
    {
        $gate = self::commonGate($facts);
        if ($gate !== '') {
            return $gate;
        }
        if (trim((string) ($facts['typed'] ?? '')) !== self::PHRASE) {
            return 'wrong_phrase';
        }

        return ($facts['provedRecently'] ?? false) === true ? '' : 'no_proof';
    }

    /** Same, for finishing: global administrator and no emergency shutdown, nothing typed. */
    public static function whyNotAllowedToFinish(array $facts): string
    {
        return self::commonGate($facts);
    }

    /** Same, for deleting one retired key: the phrase names that key. */
    public static function whyNotAllowedToDelete(array $facts, string $fingerprint): string
    {
        $gate = self::commonGate($facts);
        if ($gate !== '') {
            return $gate;
        }
        if (trim((string) ($facts['typed'] ?? '')) !== self::deletePhraseFor($fingerprint)) {
            return 'wrong_phrase';
        }

        return ($facts['provedRecently'] ?? false) === true ? '' : 'no_proof';
    }

    /** What must be typed to delete the retired key with this fingerprint. */
    public static function deletePhraseFor(string $fingerprint): string
    {
        return self::DELETE_PHRASE_START . substr($fingerprint, 0, 8);
    }

    private static function commonGate(array $facts): string
    {
        if (($facts['isGlobalAdmin'] ?? false) !== true) {
            return 'not_global_admin';
        }

        return ($facts['emergency'] ?? false) === true ? 'emergency' : '';
    }

    /** A refusal word in plain English, for the page. Unknown words get a general sentence. */
    public static function refusalWords(string $word): string
    {
        return match ($word) {
            'not_global_admin'   => 'Only a global administrator can change the encryption key.',
            'emergency'          => 'The portal is in an emergency shutdown, so the key cannot be changed now.',
            'wrong_phrase'       => 'The words typed in the box do not match. Nothing was changed.',
            'no_proof'           => 'You need to have signed in within the last five minutes. Sign out, sign in again, then come straight back here. Nothing was changed.',
            'busy'               => 'A change to the key is already running (or has only just finished). Wait a minute and look at this page again. Nothing was changed.',
            'no_current_key'     => 'The portal has no working key file, so there is no key to change. Nothing was changed.',
            'held_rows_waiting'  => 'Some rows a restore could not put back are still waiting on the Backup page, and they hold copies of stored secrets. Put them back or clear them first. Nothing was changed.',
            'held_rows_unknown'  => 'The portal could not tell whether any restored rows are waiting, so it will not change the key. Nothing was changed.',
            'retired_file_unreadable' => 'The file of retired keys exists but cannot be read. It must be put right by hand first, or older backups could be lost. Nothing was changed.',
            'backup_failed'      => 'The safety backup could not be made, so the key was not changed. Nothing was changed.',
            'write_failed'       => 'The new key could not be saved safely on the server. Nothing was changed.',
            'swap_failed'        => 'The new key could not be put in place. The old key is still the one in use.',
            'not_found'          => 'There is no retired key with that fingerprint.',
            'is_current'         => 'That is the key in use now, not a retired one.',
            'needs_acceptance'   => 'Stored values still need that key. Tick the box to accept that they become unreadable, or press Finish first. Nothing was deleted.',
            default              => 'The request was refused. Nothing was changed.',
        };
    }

    // =========================================================================
    // 🔁 begin(): the change itself
    // =========================================================================

    /**
     * Change the key. See the top of this file for the order and what a stop
     * at each point leaves.
     *
     * @param array<string,mixed> $facts   As whyNotAllowedToStart(), plus `userId` (int).
     * @param array<string,mixed> $options Test seams, never set by the page:
     *        `snapshot` (callable(): array{success: bool}) the backup; `log`
     *        (callable(string,string,int): void) the activity record;
     *        `hook` (callable(string): void) called at each named step, and
     *        what it throws stands in for the process dying there.
     *
     * @return array{outcome: string, reason: string, switched: bool, newFp: string, oldFp: string,
     *               resealed: int, left: int, failedBatches: int, homeEmptied: int, warnings: list<string>}
     */
    public static function begin(\mysqli $db, array $facts, array $options = []): array
    {
        $result = self::blankResult();
        $userId = (int) ($facts['userId'] ?? 0);

        $why = self::whyNotAllowedToStart($facts);
        if ($why !== '') {
            return self::refused($result, $why, $userId, $options);
        }

        TimeLimit::atLeast(1800);

        if (self::takeLock($db) === false) {
            return self::refused($result, 'busy', $userId, $options);
        }
        $newPath = self::keyDirectory() . DIRECTORY_SEPARATOR . SecretSettings::NEW_KEY_FILE;
        try {
            $current = SecretSettings::keyFileContents();
            if ($current === null) {
                return self::refused($result, 'no_current_key', $userId, $options);
            }
            $raw = self::readRetiredRaw();
            if ($raw === null) {
                return self::refused($result, 'retired_file_unreadable', $userId, $options);
            }
            $waiting = self::waitingHeldRows($db);
            if ($waiting === null) {
                return self::refused($result, 'held_rows_unknown', $userId, $options);
            }
            if ($waiting > 0) {
                return self::refused($result, 'held_rows_waiting', $userId, $options);
            }

            // A leftover from an attempt that stopped early: say so, remove it.
            if (file_exists($newPath) === true) {
                @unlink($newPath);
                $result['warnings'][] = 'A leftover new key file from an earlier attempt was found and removed.';
            }

            // 🛟 The safety backup. No backup, no change.
            self::hook($options, 'before_backup');
            try {
                $snapshot = isset($options['snapshot']) && is_callable($options['snapshot'])
                    ? ($options['snapshot'])()
                    : (new DbBackup($db))->snapshot('pre-key-change');
                $backupOk = is_array($snapshot) && ($snapshot['success'] ?? false) === true;
            } catch (\Throwable) {
                $backupOk = false;
            }
            if ($backupOk === false) {
                return self::refused($result, 'backup_failed', $userId, $options);
            }

            // 1. The new key, written and read back.
            $new = bin2hex(random_bytes(self::NEW_KEY_BYTES));
            if (self::writeAtomic($newPath, $new) === false) {
                @unlink($newPath);
                return self::refused($result, 'write_failed', $userId, $options);
            }
            $result['newFp'] = SecretSettings::fingerprintOf($new);
            $result['oldFp'] = SecretSettings::fingerprintOf($current);
            self::hook($options, 'after_new_file');

            // 2. The current key into the retired file, read back. Do not go on
            //    unless the old key is on disk twice.
            $already = false;
            foreach ($raw as $entry) {
                if (($entry['fp'] ?? null) === $result['oldFp']) {
                    $already = true;
                }
            }
            if ($already === false) {
                $raw[] = [
                    'fp'           => $result['oldFp'],
                    'retiredAtUtc' => gmdate('Y-m-d H:i:s'),
                    'b64'          => base64_encode($current),
                ];
                if (self::writeRetiredRaw($raw) === false) {
                    @unlink($newPath);
                    return self::refused($result, 'write_failed', $userId, $options);
                }
            }
            if (self::retiredHolds($result['oldFp'], $current) === false) {
                @unlink($newPath);
                return self::refused($result, 'write_failed', $userId, $options);
            }
            self::hook($options, 'before_swap');

            // 3. The swap: one atomic step.
            if (@rename($newPath, self::keyPath()) === false) {
                @unlink($newPath);
                return self::refused($result, 'swap_failed', $userId, $options);
            }
            @chmod(self::keyPath(), 0600);
            SecretSettings::resetKeyCache();
            if (SecretSettings::keyFileContents() !== $new) {
                // Extremely unlikely: the file in place is not what was written.
                return self::refused($result, 'swap_failed', $userId, $options);
            }
            $result['switched'] = true;
            $result['outcome']  = 'switched';
            self::hook($options, 'after_swap');

            // 4 and 5. Re-seal, then tidy.
            $pass = self::runPass($db, $options);
            $result = array_merge($result, [
                'resealed' => $pass['resealed'], 'left' => $pass['left'],
                'failedBatches' => $pass['failedBatches'], 'homeEmptied' => $pass['homeEmptied'],
            ]);
            $result['warnings'] = array_merge($result['warnings'], $pass['warnings']);

            self::record(
                $options,
                'EncryptionKeyChanged',
                sprintf(
                    'The encryption key was changed (new %s, old %s). %d stored values were re-sealed, %d still need the old key, %d remembered home positions were emptied.',
                    substr($result['newFp'], 0, 8),
                    substr($result['oldFp'], 0, 8),
                    $result['resealed'],
                    $result['left'],
                    $result['homeEmptied']
                ),
                $userId
            );

            return $result;
        } finally {
            self::releaseLock($db);
        }
    }

    // =========================================================================
    // ✅ finish(): the re-seal on its own
    // =========================================================================

    /**
     * Steps 4 and 5 alone: for a change that stopped part way, for a database
     * brought back from a backup made before the change, or for values added
     * under a retired key since. Running it twice changes nothing the second time.
     *
     * @param array<string,mixed> $facts   As whyNotAllowedToFinish(), plus `userId`.
     * @param array<string,mixed> $options As begin().
     *
     * @return array{outcome: string, reason: string, switched: bool, newFp: string, oldFp: string,
     *               resealed: int, left: int, failedBatches: int, homeEmptied: int, warnings: list<string>}
     */
    public static function finish(\mysqli $db, array $facts, array $options = []): array
    {
        $result = self::blankResult();
        $userId = (int) ($facts['userId'] ?? 0);
        $why    = self::whyNotAllowedToFinish($facts);
        if ($why !== '') {
            return self::refused($result, $why, $userId, $options);
        }
        TimeLimit::atLeast(1800);
        if (self::takeLock($db) === false) {
            return self::refused($result, 'busy', $userId, $options);
        }
        try {
            if (SecretSettings::keyFileContents() === null) {
                return self::refused($result, 'no_current_key', $userId, $options);
            }
            $pass   = self::runPass($db, $options);
            $result = array_merge($result, [
                'outcome' => 'finished', 'resealed' => $pass['resealed'], 'left' => $pass['left'],
                'failedBatches' => $pass['failedBatches'], 'homeEmptied' => $pass['homeEmptied'],
            ]);
            $result['warnings'] = $pass['warnings'];
            self::record(
                $options,
                'EncryptionKeyFinish',
                sprintf('Finishing the key change: %d stored values were re-sealed and %d still need an old key.', $result['resealed'], $result['left']),
                $userId
            );

            return $result;
        } finally {
            self::releaseLock($db);
        }
    }

    // =========================================================================
    // 🗑️ deleteRetired()
    // =========================================================================

    /**
     * Delete one retired key from the file. Needs the phrase that names it and
     * a fresh sign-in. Refused while stored values still open ONLY with that
     * key, unless the person ticked that they accept those values becoming
     * unreadable (`acceptedCount` must equal the count found now).
     *
     * @param array<string,mixed> $facts As whyNotAllowedToDelete(), plus `userId`
     *        and `acceptedCount` (int|null).
     *
     * @return array{outcome: string, reason: string, needed: int}
     */
    public static function deleteRetired(\mysqli $db, string $fingerprint, array $facts, array $options = []): array
    {
        $userId = (int) ($facts['userId'] ?? 0);
        $out    = ['outcome' => 'refused', 'reason' => '', 'needed' => 0];
        $refuse = function (string $word) use (&$out, $userId, $options): array {
            $out['reason'] = $word;
            self::record($options, 'EncryptionKeyChangeRefused', 'Deleting a retired encryption key was refused: ' . $word . '.', $userId);

            return $out;
        };
        $why = self::whyNotAllowedToDelete($facts, $fingerprint);
        if ($why !== '') {
            return $refuse($why);
        }
        if (self::takeLock($db) === false) {
            return $refuse('busy');
        }
        try {
            if ($fingerprint === SecretSettings::currentFingerprint()) {
                return $refuse('is_current');
            }
            $raw = self::readRetiredRaw();
            if ($raw === null) {
                return $refuse('retired_file_unreadable');
            }
            $keep  = [];
            $found = false;
            foreach ($raw as $entry) {
                if (($entry['fp'] ?? null) === $fingerprint) {
                    $found = true;
                } else {
                    $keep[] = $entry;
                }
            }
            if ($found === false) {
                return $refuse('not_found');
            }
            $needed        = self::counts($db)['byKey'][$fingerprint] ?? 0;
            $out['needed'] = $needed;
            if ($needed > 0 && (int) ($facts['acceptedCount'] ?? -1) !== $needed) {
                return $refuse('needs_acceptance');
            }
            if (self::writeRetiredRaw($keep) === false) {
                return $refuse('write_failed');
            }
            SecretSettings::resetKeyCache();
            $out['outcome'] = 'deleted';
            self::record(
                $options,
                'RetiredKeyDeleted',
                sprintf('A retired encryption key (%s) was deleted. %d stored values needed it.', substr($fingerprint, 0, 8), $needed),
                $userId
            );

            return $out;
        } finally {
            self::releaseLock($db);
        }
    }

    // =========================================================================
    // 📊 What the page shows
    // =========================================================================

    /**
     * Everything the page (and the health check) says about the key.
     *
     * @return array{currentFp: ?string, leftoverNewFile: bool, retiredFileProblem: bool,
     *               retired: list<array{fp: string, retiredAtUtc: string, needed: int}>,
     *               perTable: array<string, array{current: int, retired: int, other: int, missing: bool}>,
     *               stillOnRetired: int, unreadable: int, heldWaiting: ?int}
     */
    public static function overview(\mysqli $db): array
    {
        $counts = self::counts($db);
        $retired = [];
        foreach (SecretSettings::retiredKeys() as $old) {
            $retired[] = [
                'fp' => $old['fp'], 'retiredAtUtc' => $old['retiredAtUtc'],
                'needed' => $counts['byKey'][$old['fp']] ?? 0,
            ];
        }

        return [
            'currentFp'          => SecretSettings::currentFingerprint(),
            'leftoverNewFile'    => file_exists(self::keyDirectory() . DIRECTORY_SEPARATOR . SecretSettings::NEW_KEY_FILE),
            'retiredFileProblem' => self::readRetiredRaw() === null,
            'retired'            => $retired,
            'perTable'           => $counts['perTable'],
            'stillOnRetired'     => $counts['retired'],
            'unreadable'         => $counts['other'],
            'heldWaiting'        => self::waitingHeldRows($db),
        ];
    }

    /**
     * How many stored values open ONLY with a retired key (for the health
     * check). 0 when there are no retired keys at all, without reading a row.
     */
    public static function stillOnRetiredKeys(\mysqli $db): int
    {
        if (SecretSettings::retiredKeys() === []) {
            return 0;
        }

        return self::counts($db)['retired'];
    }

    // =========================================================================
    // ⚙️ Inside
    // =========================================================================

    /** @return array{outcome: string, reason: string, switched: bool, newFp: string, oldFp: string, resealed: int, left: int, failedBatches: int, homeEmptied: int, warnings: list<string>} */
    private static function blankResult(): array
    {
        return [
            'outcome' => 'refused', 'reason' => '', 'switched' => false, 'newFp' => '', 'oldFp' => '',
            'resealed' => 0, 'left' => 0, 'failedBatches' => 0, 'homeEmptied' => 0, 'warnings' => [],
        ];
    }

    /**
     * @param array<string,mixed> $result
     * @param array<string,mixed> $options
     *
     * @return array<string,mixed>
     */
    private static function refused(array $result, string $word, int $userId, array $options): array
    {
        $result['outcome'] = 'refused';
        $result['reason']  = $word;
        self::record($options, 'EncryptionKeyChangeRefused', 'A change to the encryption key was refused: ' . $word . '.', $userId);

        return $result;
    }

    /** @param array<string,mixed> $options */
    private static function hook(array $options, string $step): void
    {
        if (isset($options['hook']) && is_callable($options['hook'])) {
            ($options['hook'])($step);
        }
    }

    /** @param array<string,mixed> $options */
    private static function record(array $options, string $type, string $words, int $userId): void
    {
        try {
            if (isset($options['log']) && is_callable($options['log'])) {
                ($options['log'])($type, $words, $userId);

                return;
            }
            Logger::activity($type, $words, $userId > 0 ? $userId : null);
        } catch (\Throwable) {
            // A record that cannot be written must never undo or hide a key change.
        }
    }

    private static function keyDirectory(): string
    {
        return PORTAL_ROOT . DIRECTORY_SEPARATOR . '_auth_keys';
    }

    private static function keyPath(): string
    {
        return self::keyDirectory() . DIRECTORY_SEPARATOR . SecretSettings::KEY_FILE;
    }

    private static function retiredPath(): string
    {
        return self::keyDirectory() . DIRECTORY_SEPARATOR . SecretSettings::RETIRED_FILE;
    }

    private static function lockName(): string
    {
        // SHA2, not SHA1: MySQL 9.7 has no SHA1() (#887). Computed here, so the database never needs the function.
        return substr(hash('sha256', 'key-rotation'), 0, 40);
    }

    private static function takeLock(\mysqli $db): bool
    {
        try {
            $name = self::lockName();
            $stmt = $db->prepare('SELECT GET_LOCK(?, 0)');
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('s', $name);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_row();
            $stmt->close();

            return $row !== null && (int) $row[0] === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function releaseLock(\mysqli $db): void
    {
        try {
            $name = self::lockName();
            $stmt = $db->prepare('SELECT RELEASE_LOCK(?)');
            if ($stmt !== false) {
                $stmt->bind_param('s', $name);
                $stmt->execute();
                $stmt->get_result();
                $stmt->close();
            }
        } catch (\Throwable) {
            // The lock goes when the connection does.
        }
    }

    /** How many rows a restore could not put back are waiting; null when it cannot be told. */
    private static function waitingHeldRows(\mysqli $db): ?int
    {
        try {
            $has = $db->query("SHOW TABLES LIKE 'tblRestoreHeldRows'");
            if ($has === false) {
                return null;
            }
            $exists = $has->num_rows > 0;
            $has->free();
            if ($exists === false) {
                return 0;
            }
            $res = $db->query('SELECT COUNT(*) FROM `tblRestoreHeldRows` WHERE `putBackAtUtc` IS NULL');
            if ($res === false) {
                return null;
            }
            $row = $res->fetch_row();
            $res->free();

            return $row === null ? null : (int) $row[0];
        } catch (\Throwable) {
            return null;
        }
    }

    // ----- files ----------------------------------------------------------

    /**
     * Write a file the safe way: a temporary file in the SAME folder (so the
     * rename is atomic), mode 0600 from the start, every write and the close
     * checked (a full disk fails at close), read back, then renamed over the
     * target. True only when the target now holds exactly `$data`.
     */
    private static function writeAtomic(string $path, string $data): bool
    {
        $temporary = $path . '.tmp-' . bin2hex(random_bytes(6));
        $old       = umask(0177);
        $handle    = @fopen($temporary, 'xb');
        umask($old);
        if ($handle === false) {
            return false;
        }
        $ok      = true;
        $written = 0;
        $length  = strlen($data);
        while ($written < $length) {
            $n = fwrite($handle, substr($data, $written));
            if ($n === false || $n === 0) {
                $ok = false;
                break;
            }
            $written += $n;
        }
        if ($ok === true && fflush($handle) === false) {
            $ok = false;
        }
        $closed = fclose($handle);
        $handle = null;
        if ($ok === false || $closed === false) {
            @unlink($temporary);

            return false;
        }
        @chmod($temporary, 0600);
        if (file_get_contents($temporary) !== $data) {
            @unlink($temporary);

            return false;
        }
        if (@rename($temporary, $path) === false) {
            @unlink($temporary);

            return false;
        }
        clearstatcache(true, $path);

        return file_get_contents($path) === $data;
    }

    /**
     * The retired file's entries exactly as stored (valid or not, so a rewrite
     * never drops one nobody could read), `[]` when there is no file, and null
     * when a file is there that cannot be understood (nothing is rewritten then).
     *
     * @return list<array<string,mixed>>|null
     */
    private static function readRetiredRaw(): ?array
    {
        $path = self::retiredPath();
        if (file_exists($path) === false) {
            return [];
        }
        $raw  = is_file($path) === true ? file_get_contents($path) : false;
        $data = $raw === false ? null : json_decode($raw, true);
        if (is_array($data) === false || ($data['v'] ?? null) !== 1 || is_array($data['keys'] ?? null) === false) {
            return null;
        }

        return array_values(array_filter($data['keys'], 'is_array'));
    }

    /** @param list<array<string,mixed>> $entries */
    private static function writeRetiredRaw(array $entries): bool
    {
        $json = json_encode(['v' => 1, 'keys' => array_values($entries)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false || self::writeAtomic(self::retiredPath(), $json . "\n") === false) {
            return false;
        }
        SecretSettings::resetKeyCache();

        return true;
    }

    /** Does the retired file, read back from disk, hold this key under this fingerprint? */
    private static function retiredHolds(string $fingerprint, string $contents): bool
    {
        SecretSettings::resetKeyCache();
        foreach (SecretSettings::retiredKeys() as $old) {
            if ($old['fp'] === $fingerprint && hash_equals($old['contents'], $contents) === true) {
                return true;
            }
        }

        return false;
    }

    // ----- the re-seal pass ----------------------------------------------

    /**
     * Steps 4 and 5. Never throws: a batch that fails is rolled back and
     * counted, a table that cannot be read is named in `warnings`.
     *
     * @param array<string,mixed> $options
     *
     * @return array{resealed: int, left: int, failedBatches: int, homeEmptied: int, warnings: list<string>}
     */
    private static function runPass(\mysqli $db, array $options): array
    {
        $resealed = 0;
        $failed   = 0;
        $warnings = [];
        foreach (self::SEALED_COLUMNS as $table => $def) {
            if (self::tableExists($db, $table) === false) {
                continue;
            }
            $last = 0;
            while (true) {
                try {
                    $db->begin_transaction();
                    $rows = self::lockedBatch($db, $table, $def, $last);
                    if ($rows === []) {
                        $db->commit();
                        break;
                    }
                    $n = 0;
                    foreach ($rows as $row) {
                        $last = max($last, (int) $row[$def['pk']]);
                        foreach ($def['columns'] as $column) {
                            $n += self::resealCell($db, $table, $def['pk'], (int) $row[$def['pk']], $column, $row[$column]);
                        }
                    }
                    self::hook($options, 'before_batch_commit');
                    $db->commit();
                    $resealed += $n;
                } catch (\Throwable) {
                    try {
                        $db->rollback();
                    } catch (\Throwable) {
                        // The connection is broken; the lock and the rows go with it.
                    }
                    $failed++;
                    $warnings[] = 'Some values in ' . $table . ' could not be re-sealed this time; they are still readable. Press Finish to try again.';
                    break;
                }
            }
        }

        // 5. Forget the remembered home positions (their fingerprints used the old key).
        $homeEmptied = 0;
        try {
            $homeEmptied = Geocoder::forgetAllHomeEntries($db);
        } catch (\Throwable) {
            $warnings[] = 'The remembered home map positions could not be emptied. Press Finish to try again.';
        }

        $counts = self::counts($db);

        return [
            'resealed' => $resealed, 'left' => $counts['retired'],
            'failedBatches' => $failed, 'homeEmptied' => $homeEmptied, 'warnings' => $warnings,
        ];
    }

    private static function tableExists(\mysqli $db, string $table): bool
    {
        try {
            $res = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($table) . "'");
            if ($res === false) {
                return false;
            }
            $has = $res->num_rows > 0;
            $res->free();

            return $has;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * One batch of rows past `$after`, locked FOR UPDATE inside the caller's
     * transaction (#697: a lock outside a transaction is decoration). Table
     * and column names come from SEALED_COLUMNS only, never from a request.
     *
     * @param array<string,mixed> $def
     *
     * @return list<array<string,mixed>>
     */
    private static function lockedBatch(\mysqli $db, string $table, array $def, int $after): array
    {
        $sql = self::batchSql($table, $def, true);
        $stmt = $db->prepare($sql);
        if ($stmt === false) {
            throw new \RuntimeException('batch could not be read');
        }
        $stmt->bind_param('i', $after);
        $stmt->execute();
        $res  = $stmt->get_result();
        $rows = [];
        while (($row = $res->fetch_assoc()) !== null) {
            $rows[] = $row;
        }
        $stmt->close();

        return $rows;
    }

    /** @param array<string,mixed> $def */
    private static function batchSql(string $table, array $def, bool $forUpdate): string
    {
        $cols = array_map(static fn (string $c): string => '`' . $c . '`', $def['columns']);
        $sql  = 'SELECT `' . $def['pk'] . '`, ' . implode(', ', $cols) . ' FROM `' . $table . '` WHERE `' . $def['pk'] . '` > ?';
        if ($def['where'] !== '') {
            $sql .= ' AND (' . $def['where'] . ')';
        }

        return $sql . ' ORDER BY `' . $def['pk'] . '` LIMIT ' . (int) $def['batch'] . ($forUpdate === true ? ' FOR UPDATE' : '');
    }

    /**
     * Re-seal one value if it opens only with a retired key. Returns 1 when it
     * was changed. The whole value is opened (a value sealed twice comes out
     * as one layer, which every reader already treats the same) and the new
     * one must open again before it is written; the update names the old text,
     * so a row changed by anything else is left alone.
     */
    private static function resealCell(\mysqli $db, string $table, string $pk, int $id, string $column, mixed $stored): int
    {
        if (is_string($stored) === false || $stored === '' || SecretSettings::sealedWithRetired($stored) === false) {
            return 0;
        }
        $plain = SecretSettings::open($stored);
        if ($plain === null) {
            return 0;
        }
        $sealed = SecretSettings::seal($plain);
        if ($sealed === null || $sealed === '' || SecretSettings::whichKeyOpens($sealed) === null
            || SecretSettings::whichKeyOpens($sealed)['retired'] === true) {
            return 0;
        }
        $stmt = $db->prepare('UPDATE `' . $table . '` SET `' . $column . '` = ? WHERE `' . $pk . '` = ? AND BINARY `' . $column . '` = BINARY ?');
        if ($stmt === false) {
            throw new \RuntimeException('update could not be prepared');
        }
        $stmt->bind_param('sis', $sealed, $id, $stored);
        $stmt->execute();
        $changed = $stmt->affected_rows === 1 ? 1 : 0;
        $stmt->close();

        return $changed;
    }

    /**
     * Read every sealed value and count which key opens it. No locks: a count.
     *
     * @return array{perTable: array<string, array{current: int, retired: int, other: int, missing: bool}>,
     *               byKey: array<string,int>, retired: int, other: int}
     */
    private static function counts(\mysqli $db): array
    {
        $perTable = [];
        $byKey    = [];
        $retired  = 0;
        $other    = 0;
        foreach (self::SEALED_COLUMNS as $table => $def) {
            $perTable[$table] = ['current' => 0, 'retired' => 0, 'other' => 0, 'missing' => false];
            if (self::tableExists($db, $table) === false) {
                $perTable[$table]['missing'] = true;
                continue;
            }
            $last = 0;
            try {
                while (true) {
                    $rows = self::readBatch($db, $table, $def, $last);
                    if ($rows === []) {
                        break;
                    }
                    foreach ($rows as $row) {
                        $last = max($last, (int) $row[$def['pk']]);
                        foreach ($def['columns'] as $column) {
                            $v = $row[$column];
                            if (is_string($v) === false || $v === '') {
                                continue;
                            }
                            $which = SecretSettings::whichKeyOpens($v);
                            if ($which === null) {
                                $perTable[$table]['other']++;
                                $other++;
                            } elseif ($which['retired'] === true) {
                                $perTable[$table]['retired']++;
                                $retired++;
                                $byKey[$which['fp']] = ($byKey[$which['fp']] ?? 0) + 1;
                            } else {
                                $perTable[$table]['current']++;
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                $perTable[$table]['missing'] = true;
            }
        }

        return ['perTable' => $perTable, 'byKey' => $byKey, 'retired' => $retired, 'other' => $other];
    }

    /**
     * @param array<string,mixed> $def
     *
     * @return list<array<string,mixed>>
     */
    private static function readBatch(\mysqli $db, string $table, array $def, int $after): array
    {
        $stmt = $db->prepare(self::batchSql($table, $def, false));
        if ($stmt === false) {
            throw new \RuntimeException('batch could not be read');
        }
        $stmt->bind_param('i', $after);
        $stmt->execute();
        $res  = $stmt->get_result();
        $rows = [];
        while (($row = $res->fetch_assoc()) !== null) {
            $rows[] = $row;
        }
        $stmt->close();

        return $rows;
    }
}
