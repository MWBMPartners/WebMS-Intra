<?php
// Path: web/_core/DirectorySync.php
/**
 * -----------------------------------------------------------------------------
 * DirectorySync: keep an organisation's accounts in step with its directory 🔄
 * -----------------------------------------------------------------------------
 * Adds the people who join an organisation's Microsoft 365 or Google Workspace
 * directory and SWITCHES OFF (never deletes) the people who leave it. The rules
 * are `DirectorySyncPlan`'s; reading the directory is `DirectoryFetch`'s. This
 * class holds the settings, builds what the plan needs from the database,
 * applies what the plan says, and records each run.
 *
 * NOTHING IS AUTOMATIC UNTIL AN ADMINISTRATOR TURNS IT ON, and not even then
 * until they have SEEN A PREVIEW of the current set-up:
 *   - `directorysync.enabled` ships `false`.
 *   - A preview reads the directory, plans, and CHANGES NOTHING except one
 *     setting, `directorysync.previewedAtUtc`. Saving any credential or the
 *     provider empties that setting, so a new set-up must be previewed again.
 *   - A scheduled or manual run is refused (`not_previewed`) while it is empty,
 *     whatever else says "on": a row written by hand in the settings editor
 *     cannot skip the preview.
 *
 * THE PROTECTED THINGS, and how each is kept
 *   - Accounts: a new account is made only as `Auth::createUser()` makes one
 *     (account row plus this organisation's membership, no password, no role),
 *     and only when `SsoNewAccounts` allows it. The person signs in with
 *     Microsoft or Google and is matched by e-mail address, exactly as an
 *     invited person is. `AccountGuard::facts()` is asked again, per person,
 *     inside the person's own transaction, so an erasure or merge that landed
 *     after the plan was made still stops the change.
 *   - Switching off: `Memberships::SWITCH_OFF_ONE_SQL`, the one place a
 *     membership is switched off (the leaver's OTHER organisations are left
 *     alone), plus the account itself when that was their last membership, and
 *     `Auth::endOtherSessionsOf()` so a signed-in browser ends. Nothing is
 *     deleted; no credential, role, group or leadership record is touched, so
 *     coming back needs nothing re-entered.
 *   - Coming back: only a person THIS sync switched off, through
 *     `ReturnedMember::record()` inside the transaction, so an erasure that is
 *     under way refuses the return.
 *   - Erasure and merge: an erased person is remembered by a one-way
 *     fingerprint with no account and is never created again; a merged-away
 *     account is never touched; a membership belonging to another organisation
 *     is never touched.
 *
 * ONE RUN AT A TIME PER ORGANISATION: a database lock (`GET_LOCK`), so the
 * scheduled job and an administrator's "Run now" cannot overlap.
 *
 * WHAT THE RUN RECORD HOLDS: counts and one fixed word. Never a name, an
 * address or a message from the provider. The activity log gets fixed words and
 * account NUMBERS only (#933).
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class DirectorySync
{
    public const PROVIDERS = ['ms365' => 'Microsoft 365', 'google' => 'Google Workspace'];

    /** The fixed words a run's `reason` can carry, and what each says. */
    public const REASONS = [
        'switched_off'     => 'Directory sync is switched off for this organisation.',
        'not_configured'   => 'The directory connection is not fully set up.',
        'not_previewed'    => 'This set-up has not been previewed yet. Run a preview first.',
        'sign_in_refused'  => 'The directory company refused the sign-in. Check the keys and that the app has been approved.',
        'not_allowed'      => 'The directory company refused to list people. Check the permission was granted and approved by an administrator.',
        'read_failed'      => 'The directory could not be read. Nothing was changed.',
        'too_many_pages'   => 'The directory is larger than this portal will read. Nothing was changed.',
        'empty_directory'  => 'The directory listed nobody, which is almost certainly a fault. Nothing was changed.',
        'busy'             => 'Another run for this organisation is already going.',
        'too_many_leavers' => 'Too many people would be switched off at once, so nobody was.',
        'database'         => 'A database problem stopped the run.',
    ];

    public const SETTING_KEYS = [
        'enabled', 'provider', 'createAccounts', 'switchOffLeavers', 'graceHours', 'maxSwitchOffPercent',
        'previewedAtUtc', 'ms365.tenantID', 'ms365.clientID', 'ms365.clientSecret', 'google.adminEmail',
        'google.serviceAccountJson',
    ];

    /** @var null|callable Replaced by tests: the transport DirectoryFetch uses. */
    public static $transport = null;

    // =========================================================================
    // ⚙️ Settings
    // =========================================================================

    /**
     * One organisation's settings: its own row, else the installation's. Secrets are opened.
     *
     * @return array<string,string>
     */
    public static function settings(\mysqli $db, int $siteId): array
    {
        $out  = array_fill_keys(self::SETTING_KEYS, '');
        $stmt = $db->prepare(
            'SELECT `settingKey`, `settingValue`, `isSensitive` FROM `tblSettings` '
            . "WHERE `settingKey` LIKE 'directorysync.%' AND (`siteID` = ? OR `siteID` IS NULL) "
            . 'ORDER BY (`siteID` IS NULL) DESC'   // installation rows first, the organisation's overwrite them
        );
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $result = $stmt->get_result();
        while (($row = $result->fetch_assoc()) !== null) {
            $key = substr((string) $row['settingKey'], strlen('directorysync.'));
            if (array_key_exists($key, $out) === false) {
                continue;
            }
            $value      = SecretSettings::forReader($row['isSensitive'], $row['settingValue'], (string) $row['settingKey']);
            $out[$key]  = is_string($value) === true ? $value : (string) $value;
        }
        $stmt->close();

        return $out;
    }

    /** Is this organisation's set-up complete for its chosen provider? */
    public static function isConfigured(array $settings): bool
    {
        if (($settings['provider'] ?? '') === 'ms365') {
            return $settings['ms365.tenantID'] !== '' && $settings['ms365.clientID'] !== '' && $settings['ms365.clientSecret'] !== '';
        }
        if (($settings['provider'] ?? '') === 'google') {
            return $settings['google.adminEmail'] !== '' && $settings['google.serviceAccountJson'] !== '';
        }

        return false;
    }

    /**
     * Write one organisation's setting (never the installation's). A blank secret keeps the stored one.
     *
     * @return bool False when a secret could not be sealed (nothing is written then).
     */
    public static function saveSetting(\mysqli $db, int $siteId, string $key, string $value): bool
    {
        $name      = 'directorysync.' . $key;
        $verdict   = SettingSchema::check($name, $value, true);
        if ($verdict['ok'] !== true) {
            return false;
        }
        $value     = $verdict['value'];
        $sensitive = in_array($key, ['ms365.clientSecret', 'google.serviceAccountJson'], true) ? 1 : 0;
        if ($sensitive === 1) {
            $value = (string) SecretSettings::seal($value);
            if ($value === '') {
                return false;
            }
        }
        $stmt = $db->prepare(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`, `updatedAt`) '
            . "VALUES (?, ?, ?, '', ?, NOW()) "
            . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`), `isSensitive` = VALUES(`isSensitive`), `updatedAt` = NOW()'
        );
        $stmt->bind_param('issi', $siteId, $name, $value, $sensitive);
        $stmt->execute();
        $stmt->close();

        return true;
    }

    /** Make the next run wait for a fresh preview (a credential or the provider changed). */
    public static function forgetPreview(\mysqli $db, int $siteId): void
    {
        self::saveSetting($db, $siteId, 'previewedAtUtc', '');
        self::saveSetting($db, $siteId, 'enabled', 'false');
    }

    // =========================================================================
    // 🏃 Running
    // =========================================================================

    /**
     * Preview, scheduled run or manual run for ONE organisation.
     *
     * @param string $kind 'preview' | 'scheduled' | 'manual'
     *
     * @return array{outcome:string,reason:string,plan:?array<string,mixed>,applied:array<string,int>,runID:int}
     */
    public static function run(\mysqli $db, int $siteId, string $kind, bool $confirmLarge = false, ?int $now = null): array
    {
        $now ??= time();
        $result = ['outcome' => 'refused', 'reason' => '', 'plan' => null, 'applied' => self::emptyApplied(), 'runID' => 0];
        $s      = self::settings($db, $siteId);
        $provider = isset(self::PROVIDERS[$s['provider']]) === true ? $s['provider'] : '';

        $lockName = 'directorysync_' . $siteId;
        $lock     = $db->query("SELECT GET_LOCK('" . $db->real_escape_string($lockName) . "', 0)")->fetch_row();
        if ((int) ($lock[0] ?? 0) !== 1) {
            return ['reason' => 'busy'] + $result;
        }

        try {
            $runId = self::beginRun($db, $siteId, $provider, $kind);
            $result['runID'] = $runId;

            if ($kind !== 'preview' && $s['enabled'] !== 'true') {
                return self::finish($db, $runId, $result, 'refused', 'switched_off');
            }
            if (self::isConfigured($s) === false) {
                return self::finish($db, $runId, $result, 'refused', 'not_configured');
            }
            if ($kind !== 'preview' && $s['previewedAtUtc'] === '') {
                return self::finish($db, $runId, $result, 'refused', 'not_previewed');
            }

            try {
                $directory = $provider === 'ms365'
                    ? DirectoryFetch::microsoft([
                        'tenantID' => $s['ms365.tenantID'], 'clientID' => $s['ms365.clientID'], 'clientSecret' => $s['ms365.clientSecret'],
                    ], self::$transport)
                    : DirectoryFetch::google([
                        'adminEmail' => $s['google.adminEmail'], 'serviceAccountJson' => $s['google.serviceAccountJson'],
                    ], self::$transport);
            } catch (DirectoryFetchException $e) {
                return self::finish($db, $runId, $result, 'failed', isset(self::REASONS[$e->reason()]) === true ? $e->reason() : 'read_failed');
            }

            $plan = self::plan($db, $siteId, $provider, $directory, $s, $now, $confirmLarge);
            $result['plan'] = $plan;
            $activeCount = count(array_filter($directory, static fn (array $p): bool => $p['active'] === true));

            if ($kind === 'preview') {
                self::saveSetting($db, $siteId, 'previewedAtUtc', gmdate('Y-m-d H:i:s', $now));
                $result['applied'] = self::emptyApplied();
                return self::finish($db, $runId, $result, 'ok', '', $activeCount, $plan['counts']);
            }

            $result['applied'] = self::apply($db, $siteId, $provider, $plan, $s);
            if ($plan['blocked'] !== null) {
                $result['reason'] = $plan['blocked'];
            }

            return self::finish($db, $runId, $result, 'ok', $plan['blocked'] ?? '', $activeCount, $result['applied'], true);
        } catch (\Throwable $e) {
            if (isset($runId) === true && $runId > 0) {
                return self::finish($db, $runId, $result, 'failed', 'database');
            }
            throw $e;
        } finally {
            $db->query("SELECT RELEASE_LOCK('" . $db->real_escape_string($lockName) . "')");
        }
    }

    /**
     * Read what the plan needs and build it. Read-only.
     *
     * @param list<array<string,mixed>> $directory
     * @param array<string,string>      $s
     *
     * @return array{actions:list<array<string,mixed>>,counts:array<string,int>,blocked:?string}
     */
    public static function plan(\mysqli $db, int $siteId, string $provider, array $directory, array $s, int $now, bool $confirmLarge = false): array
    {
        $rows = self::loadRows($db, $siteId, $provider);

        $emails = [];
        foreach ($directory as $p) {
            $emails[] = (string) $p['email'];
            if ((string) $p['altEmail'] !== '') {
                $emails[] = (string) $p['altEmail'];
            }
        }
        $ids = [];
        foreach ($rows as $r) {
            if ($r['userID'] !== null) {
                $ids[] = (int) $r['userID'];
            }
        }
        $accounts = self::loadAccounts($db, $siteId, array_values(array_unique($emails)), $ids);

        $merged = [];
        $mine   = self::ownRow($db, $siteId, SsoNewAccounts::SETTING_KEY);
        if ($mine !== null) {
            $merged = ['auth' => ['sso' => ['createAccounts' => $mine]]];
        }

        return DirectorySyncPlan::build($directory, $accounts, $rows, [
            'provider'            => $provider,
            'createAccounts'      => $s['createAccounts'] === 'true',
            'creationAllowed'     => SsoNewAccounts::allowedFrom($merged, InstallationSettings::layerOrNull()),
            'switchOffLeavers'    => $s['switchOffLeavers'] === 'true',
            'graceSeconds'        => max(0, (int) $s['graceHours']) * 3600,
            'nowUtc'              => $now,
            'maxSwitchOffPercent' => (int) ($s['maxSwitchOffPercent'] === '' ? 20 : $s['maxSwitchOffPercent']),
            'confirmLarge'        => $confirmLarge,
        ]);
    }

    /** The organisation's own row for a dotted key, or null. */
    private static function ownRow(\mysqli $db, int $siteId, string $key): mixed
    {
        $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ? LIMIT 1');
        $stmt->bind_param('si', $key, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();

        return $row === null ? null : $row[0];
    }

    /** @return array<string,array<string,mixed>> */
    private static function loadRows(\mysqli $db, int $siteId, string $provider): array
    {
        $stmt = $db->prepare(
            'SELECT `directoryKey`, `userID`, `switchedOffBySync`, '
            . "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', `goneSinceUtc`) AS goneAt "
            . 'FROM `tblDirectorySyncPerson` WHERE `siteID` = ? AND `provider` = ?'
        );
        $stmt->bind_param('is', $siteId, $provider);
        $stmt->execute();
        $result = $stmt->get_result();
        $rows   = [];
        while (($r = $result->fetch_assoc()) !== null) {
            $rows[(string) $r['directoryKey']] = [
                'userID'            => $r['userID'] === null ? null : (int) $r['userID'],
                'goneSinceUtc'      => $r['goneAt'] === null ? null : (int) $r['goneAt'],
                'switchedOffBySync' => (int) $r['switchedOffBySync'] === 1,
            ];
        }
        $stmt->close();

        return $rows;
    }

    /**
     * @param list<string> $emails
     * @param list<int>    $ids
     *
     * @return list<array<string,mixed>>
     */
    private static function loadAccounts(\mysqli $db, int $siteId, array $emails, array $ids): array
    {
        $out = [];
        $sel = 'SELECT `u`.`userID`, `u`.`fullName`, `u`.`emailAddress`, `u`.`isActive`, `u`.`isAdmin`, `u`.`isRootAdmin`, '
            . '(SELECT `us`.`isActive` FROM `tblUserSites` `us` WHERE `us`.`userID` = `u`.`userID` AND `us`.`siteID` = ? LIMIT 1) AS memberActive, '
            . '(SELECT (`us`.`isSiteAdmin` = 1 OR `us`.`isSiteRootAdmin` = 1) FROM `tblUserSites` `us` WHERE `us`.`userID` = `u`.`userID` AND `us`.`siteID` = ? LIMIT 1) AS siteAdmin, '
            . GdprEraser::emptiedAccountSql('u') . ' AS isErased, '
            . AccountMerge::mergedAwaySql('u') . ' AS isMerged, '
            . '(EXISTS (SELECT 1 FROM `tblOffboarding` `o` WHERE `o`.`userID` = `u`.`userID` AND `o`.`rehiredAt` IS NULL)) AS openOffboarding, '
            . "(EXISTS (SELECT 1 FROM `tblErasureRequest` `e` WHERE `e`.`userID` = `u`.`userID` AND `e`.`status` IN ('pending_confirmation','pending_review','processing'))) AS openErasure "
            . 'FROM `tblUsers` `u` WHERE ';
        $seen = [];
        $run  = function (string $where, string $types, array $params) use ($db, $sel, $siteId, &$out, &$seen): void {
            $stmt = $db->prepare($sel . $where);
            $stmt->bind_param('ii' . $types, $siteId, $siteId, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            while (($r = $result->fetch_assoc()) !== null) {
                $id = (int) $r['userID'];
                if (isset($seen[$id]) === true) {
                    continue;
                }
                $seen[$id] = true;
                $out[] = [
                    'userID'          => $id,
                    'name'            => (string) ($r['fullName'] ?? ''),
                    'email'           => (string) $r['emailAddress'],
                    'accountOn'       => (int) $r['isActive'] === 1,
                    'membership'      => $r['memberActive'] === null ? 'none' : ((int) $r['memberActive'] === 1 ? 'active' : 'off'),
                    'erased'          => (int) $r['isErased'] === 1,
                    'merged'          => (int) $r['isMerged'] === 1,
                    'admin'           => (int) $r['isAdmin'] === 1 || (int) $r['isRootAdmin'] === 1 || (int) ($r['siteAdmin'] ?? 0) === 1,
                    'openOffboarding' => (int) $r['openOffboarding'] === 1,
                    'openErasure'     => (int) $r['openErasure'] === 1,
                ];
            }
            $stmt->close();
        };
        foreach (array_chunk($emails, 200) as $chunk) {
            $run('`u`.`emailAddress` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', str_repeat('s', count($chunk)), $chunk);
        }
        foreach (array_chunk($ids, 200) as $chunk) {
            $run('`u`.`userID` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', str_repeat('i', count($chunk)), $chunk);
        }

        return $out;
    }

    // =========================================================================
    // ✍️ Applying a plan
    // =========================================================================

    /** @return array<string,int> */
    private static function emptyApplied(): array
    {
        return ['created' => 0, 'switchedOff' => 0, 'switchedOn' => 0, 'recorded' => 0, 'markedGone' => 0, 'heldBack' => 0, 'failed' => 0];
    }

    /**
     * Do exactly what the plan says, one person at a time, each in its own transaction.
     *
     * @param array{actions:list<array<string,mixed>>,counts:array<string,int>,blocked:?string} $plan
     * @param array<string,string> $s
     *
     * @return array<string,int>
     */
    public static function apply(\mysqli $db, int $siteId, string $provider, array $plan, array $s): array
    {
        $done   = self::emptyApplied();
        $unchanged = [];
        foreach ($plan['actions'] as $a) {
            $kind = (string) $a['kind'];
            if ($kind === 'hold') {
                $done['heldBack']++;
                continue;
            }
            if ($kind === 'unchanged') {
                $unchanged[] = (string) $a['key'];
                continue;
            }
            if ($kind === 'wait') {
                continue;
            }
            try {
                $db->begin_transaction();
                $outcome = self::applyOne($db, $siteId, $provider, $a);
                $db->commit();
                $done[$outcome]++;
            } catch (\Throwable $e) {
                try {
                    $db->rollback();
                } catch (\Throwable) {
                    // the connection may already have rolled it back
                }
                if ($e instanceof \mysqli_sql_exception && in_array($e->getCode(), [1213, 1205], true) === true) {
                    $done['failed']++;
                    continue;
                }
                $done['failed']++;
                Logger::activity('DirectorySyncPersonFailed', 'A directory sync change for one account could not be made and was skipped', $a['userID'] ?? null);
            }
        }
        foreach (array_chunk($unchanged, 200) as $chunk) {
            $stmt = $db->prepare(
                'UPDATE `tblDirectorySyncPerson` SET `lastSeenAtUtc` = UTC_TIMESTAMP() WHERE `siteID` = ? AND `provider` = ? AND `directoryKey` IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')'
            );
            $stmt->bind_param('is' . str_repeat('s', count($chunk)), $siteId, $provider, ...$chunk);
            $stmt->execute();
            $stmt->close();
        }

        return $done;
    }

    /**
     * One change, inside the caller's transaction. Asks the facts again first.
     *
     * @param array<string,mixed> $a
     *
     * @return string The key of the `applied` counter to raise.
     */
    private static function applyOne(\mysqli $db, int $siteId, string $provider, array $a): string
    {
        $kind = (string) $a['kind'];
        $key  = (string) $a['key'];

        if ($kind === 'create') {
            $email = strtolower((string) $a['email']);
            // The address may have been taken since the plan was made. Held, not an error.
            $stmt = $db->prepare('SELECT `userID` FROM `tblUsers` WHERE `emailAddress` = ? LIMIT 1 FOR UPDATE');
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $taken = $stmt->get_result()->fetch_row();
            $stmt->close();
            if ($taken !== null) {
                return 'heldBack';
            }
            $name = (string) $a['name'];
            $stmt = $db->prepare('INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`) VALUES (?, ?, 1)');
            $stmt->bind_param('ss', $name, $email);
            $stmt->execute();
            $userId = (int) $stmt->insert_id;
            $stmt->close();
            if ($userId <= 0) {
                throw new \RuntimeException('no account number');
            }
            $stmt = $db->prepare('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isSiteAdmin`, `isSiteRootAdmin`, `isActive`) VALUES (?, ?, 0, 0, 1)');
            $stmt->bind_param('ii', $userId, $siteId);
            $stmt->execute();
            $stmt->close();
            self::recordRow($db, $siteId, $provider, $key, $userId, false);
            Logger::activity('DirectorySyncCreated', 'An account was created because the person joined the directory', $userId);

            return 'created';
        }

        $userId = (int) ($a['userID'] ?? 0);
        // 🛡️ The facts again, now, under this transaction (an erasure or merge may have landed since the plan).
        $facts = AccountGuard::facts([$userId], $siteId);
        $f     = $facts[$userId] ?? null;
        if ($f === null || (int) $f['isErased'] === 1 || (int) $f['isMerged'] === 1 || $f['thisOrgActive'] === null) {
            return 'heldBack';
        }
        $db->query('SELECT `userID` FROM `tblUsers` WHERE `userID` = ' . $userId . ' FOR UPDATE');

        switch ($kind) {
            case 'record':
                self::recordRow($db, $siteId, $provider, $key, $userId, false);
                return 'recorded';

            case 'mark_gone':
                $stmt = $db->prepare('UPDATE `tblDirectorySyncPerson` SET `goneSinceUtc` = UTC_TIMESTAMP() WHERE `siteID` = ? AND `provider` = ? AND `directoryKey` = ? AND `goneSinceUtc` IS NULL');
                $stmt->bind_param('iss', $siteId, $provider, $key);
                $stmt->execute();
                $stmt->close();
                return 'markedGone';

            case 'switch_off':
                // An administrator is never switched off by the sync, even if made one since the plan.
                if ((int) $f['isAdmin'] === 1 || (int) $f['isRootAdmin'] === 1) {
                    return 'heldBack';
                }
                $stmt = $db->prepare(Memberships::SWITCH_OFF_ONE_SQL);
                $stmt->bind_param('ii', $userId, $siteId);
                $stmt->execute();
                $stmt->close();
                // The account itself goes off when that was its last membership (and on a one-organisation portal always).
                $stmt = $db->prepare(
                    'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userID` = ? AND `isRootAdmin` = 0 '
                    . 'AND NOT EXISTS (SELECT 1 FROM `tblUserSites` `o` WHERE `o`.`userID` = `tblUsers`.`userID` AND `o`.`isActive` = 1)'
                );
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $stmt->close();
                Auth::endOtherSessionsOf($db, $userId);
                $stmt = $db->prepare(
                    'UPDATE `tblDirectorySyncPerson` SET `switchedOffBySync` = 1, `goneSinceUtc` = COALESCE(`goneSinceUtc`, UTC_TIMESTAMP()) '
                    . 'WHERE `siteID` = ? AND `provider` = ? AND `directoryKey` = ?'
                );
                $stmt->bind_param('iss', $siteId, $provider, $key);
                $stmt->execute();
                $stmt->close();
                Logger::activity('DirectorySyncSwitchedOff', 'An account was switched off because the person left the directory', $userId);
                return 'switchedOff';

            case 'switch_on':
                ReturnedMember::record($db, $userId, null);   // throws while an erasure run is under way: rolled back, skipped
                $stmt = $db->prepare('UPDATE `tblUsers` SET `isActive` = 1 WHERE `userID` = ?');
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $stmt->close();
                $stmt = $db->prepare(Memberships::SWITCH_ON_ONE_SQL);
                $stmt->bind_param('ii', $userId, $siteId);
                $stmt->execute();
                $stmt->close();
                self::recordRow($db, $siteId, $provider, $key, $userId, false);
                Logger::activity('DirectorySyncSwitchedOn', 'An account the sync switched off was switched back on because the person is in the directory again', $userId);
                return 'switchedOn';
        }

        throw new \LogicException('unknown plan action');
    }

    /** Create or refresh the person's row: seen now, not gone, not switched off by the sync. */
    private static function recordRow(\mysqli $db, int $siteId, string $provider, string $key, int $userId, bool $switchedOff): void
    {
        $flag = $switchedOff ? 1 : 0;
        $stmt = $db->prepare(
            'INSERT INTO `tblDirectorySyncPerson` (`siteID`, `provider`, `directoryKey`, `userID`, `firstSeenAtUtc`, `lastSeenAtUtc`, `goneSinceUtc`, `switchedOffBySync`) '
            . 'VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), NULL, ?) '
            . 'ON DUPLICATE KEY UPDATE `lastSeenAtUtc` = UTC_TIMESTAMP(), `goneSinceUtc` = NULL, `switchedOffBySync` = VALUES(`switchedOffBySync`)'
        );
        $stmt->bind_param('issii', $siteId, $provider, $key, $userId, $flag);
        $stmt->execute();
        $stmt->close();
    }

    // =========================================================================
    // 🧾 The run record
    // =========================================================================

    private static function beginRun(\mysqli $db, int $siteId, string $provider, string $kind): int
    {
        $stmt = $db->prepare('INSERT INTO `tblDirectorySyncRun` (`siteID`, `provider`, `startedAtUtc`, `kind`) VALUES (?, ?, UTC_TIMESTAMP(), ?)');
        $stmt->bind_param('iss', $siteId, $provider, $kind);
        $stmt->execute();
        $id = (int) $stmt->insert_id;
        $stmt->close();

        return $id;
    }

    /**
     * @param array<string,mixed> $result
     * @param array<string,int>   $counts plan counts (preview) or applied counts (run)
     *
     * @return array<string,mixed>
     */
    private static function finish(\mysqli $db, int $runId, array $result, string $outcome, string $reason, int $directoryCount = 0, array $counts = [], bool $applied = false): array
    {
        $created = $applied ? ($counts['created'] ?? 0) : ($counts['create'] ?? 0);
        $off     = $applied ? ($counts['switchedOff'] ?? 0) : ($counts['switch_off'] ?? 0);
        $on      = $applied ? ($counts['switchedOn'] ?? 0) : ($counts['switch_on'] ?? 0);
        $held    = $applied ? ($counts['heldBack'] ?? 0) : ($counts['hold'] ?? 0);
        $stmt = $db->prepare(
            'UPDATE `tblDirectorySyncRun` SET `finishedAtUtc` = UTC_TIMESTAMP(), `outcome` = ?, `reason` = ?, `directoryCount` = ?, '
            . '`createdCount` = ?, `switchedOffCount` = ?, `switchedOnCount` = ?, `heldBackCount` = ? WHERE `runID` = ?'
        );
        $stmt->bind_param('ssiiiiii', $outcome, $reason, $directoryCount, $created, $off, $on, $held, $runId);
        $stmt->execute();
        $stmt->close();
        Logger::activity(
            'DirectorySyncRun',
            'Directory sync ' . ($outcome === 'ok' ? 'finished' : $outcome) . ': ' . $created . ' created, ' . $off . ' switched off, ' . $on . ' switched on, ' . $held . ' left alone'
        );

        return ['outcome' => $outcome, 'reason' => $reason] + $result;
    }

    /**
     * The newest run of each kind, for the admin page.
     *
     * @return list<array<string,mixed>>
     */
    public static function recentRuns(\mysqli $db, int $siteId, int $limit = 10): array
    {
        $stmt = $db->prepare(
            'SELECT `kind`, `outcome`, `reason`, `startedAtUtc`, `finishedAtUtc`, `directoryCount`, `createdCount`, `switchedOffCount`, `switchedOnCount`, `heldBackCount` '
            . 'FROM `tblDirectorySyncRun` WHERE `siteID` = ? ORDER BY `runID` DESC LIMIT ?'
        );
        $stmt->bind_param('ii', $siteId, $limit);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $rows;
    }
}
