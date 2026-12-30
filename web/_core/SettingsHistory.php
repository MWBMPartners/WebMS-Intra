<?php
// Path: _core/SettingsHistory.php
/**
 * -----------------------------------------------------------------------------
 * SettingsHistory 🕰️  Who changed which setting, when, from what to what (#484)
 * -----------------------------------------------------------------------------
 * The ONE place a history of settings changes is made. Nothing else has to
 * remember to do anything: the portal's connection (Portal\Core\WatchedMysqli,
 * in DbServer.php) says when a statement is about to write tblSettings.
 *
 * HOW. At the first such statement of a signed-in web request the settings are
 * read as they are. When the request ends they are read again, and one row of
 * the change history (tblAuditTrail, tableName 'tblSettings') is written for
 * each setting that differs. Kept for ever, like the rest of that history
 * (D-116).
 *
 * BOTH READINGS USE A SECOND CONNECTION, for three reasons. The readings and
 * the history rows cannot disturb the page's own connection (insert_id, an
 * unread result); only the warning written when something FAILS goes on the
 * page's connection (tblErrors), and that can change insert_id. It sees only what
 * has been COMMITTED, so a refused or rolled-back save, or a page that dies
 * before its commit, records nothing. And the history rows are written
 * independently of any transaction the page left open.
 *
 * SECRET VALUES ARE NEVER WRITTEN. See isSecret(). Whatever makes a setting
 * look secret, before OR after, the row says only "Changed (secret)".
 *
 * WHAT IT CANNOT DO
 *   - It records the difference between two moments, so a change made and
 *     undone within one request is not recorded.
 *   - A change another request (or a scheduled job) commits between the two
 *     moments is recorded as this person's. Two signed-in people saving at
 *     once take turns, through a named lock held until the request ends; the
 *     wait is 3 seconds at most, after which the save goes ahead anyway.
 *   - Upgrades, the installer, scheduled jobs and API-key requests are not
 *     recorded.
 *   - What the portal writes on its own account (DbServer::portalWrite()) is
 *     not recorded.
 *   - It never stops a save. A failure is noted by fixed words only.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved
 * @version   See web/_core/version.php
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class SettingsHistory
{
    /** What the history says in place of a secret value. */
    public const SECRET_WORDS = 'Changed (secret)';

    /** More changes than this in one request (a restore) become one row. */
    public const MANY = 100;

    /** A longer value is cut, and says so. */
    public const LONGEST = 1000;

    /**
     * The portal's own bookkeeping: last-run times and recorded versions.
     * Nobody chose these, so a history of them is noise. THE ONE LIST.
     */
    public const NOT_RECORDED = [
        'portal.installed_version',
        'portal.schema_newest',
        'portal.version',
        'portal.upgrade.auto_state',
        'geo.nominatim.lastCallAt',
        'activityLog.cleanedThrough',
        'site.timezoneKeptAt',
        'mail.smtp.certCheckOffAt',
    ];

    /** Names that hold password RULES, not a password: their values are shown. */
    private const NOT_SECRET_NAMES = '~^auth\.password\.(?:minLength|maxLength|require[A-Za-z]+|selfAdd)$~i';

    private static ?\mysqli $second = null;

    /** @var array<string, array{id: int, siteID: ?int, key: string, value: ?string, mark: mixed}>|null */
    private static ?array $before = null;

    /** @var array<string, true> Settings the portal wrote itself in this request. */
    private static array $ownKeys = [];

    private static int $userId = 0;

    private static bool $started = false;

    /** Called once by bootstrap.php, for web requests only. */
    public static function watch(): void
    {
        WatchedMysqli::watchSettingsWrites(
            static function (string $method): void {
                self::beforeWrite($method);
            },
            static function (array $keys, ?int $siteId): void {
                self::portalWrote($keys, $siteId);
            }
        );
    }

    private static function beforeWrite(string $method): void
    {
        // 🧱 multi_query() is how the upgrade runner and the installer run a
        //    whole upgrade file, and nothing else under web/ uses it (the
        //    self-test checks). An upgrade's own seeds are not a person's
        //    change, including when an upgrade runs itself on somebody's visit.
        if (self::$started === true || $method === 'multi_query') {
            return;
        }
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return;
        }
        $path = Router::extractPath();
        if (preg_match('~^(?:cron/|admin/upgrade(?:/|$)|admin/migrations(?:/|$))~', $path) === 1) {
            return;
        }

        self::$started = true;
        self::$userId  = $userId;
        try {
            self::$second = DbServer::connectAgain(5);
            // One settings save at a time, so the two readings of one person
            // do not span another's save. The answer is not looked at: with
            // or without the lock the save goes ahead.
            self::$second->query(
                "SELECT GET_LOCK(CONCAT('wbms-sethist-', LEFT(SHA2(DATABASE(), 256), 40)), 3)"
            );
            self::$before = self::read(self::$second);
            register_shutdown_function([self::class, 'finish']);
        } catch (\Throwable $e) {
            self::$before = null;
            self::noteFailure($e);
        }
    }

    /**
     * The portal has just written these settings itself (DbServer::portalWrite()).
     * They are left out of this request's history altogether, whenever the
     * first reading was taken. Comparing before with after is not enough: a
     * restore that loses its connection never reopens the portal, and the
     * closing it began with would be credited to whoever pressed the button.
     * No page both closes the portal itself and takes a person's own change to
     * the same setting.
     *
     * @param list<string> $keys
     */
    private static function portalWrote(array $keys, ?int $siteId): void
    {
        foreach ($keys as $key) {
            self::$ownKeys[($siteId ?? -1) . '|' . strtolower($key)] = true;
        }
    }

    /** Registered at shutdown by beforeWrite(). Public only for that. */
    public static function finish(): void
    {
        $db     = self::$second;
        $before = self::$before;
        if ($db === null || $before === null) {
            return;
        }
        self::$before = null;
        try {
            $rows = self::differences($before, self::read($db));
            if (count($rows) > self::MANY) {
                $rows = [[
                    'siteID' => null, 'recordID' => 0, 'action' => 'update', 'field' => 'many settings',
                    'old'    => null,
                    'new'    => count($rows) . ' settings were changed at once (for example by restoring a '
                              . 'backup), so they are not listed one by one.',
                ]];
            }
            if ($rows !== []) {
                $stmt = $db->prepare(
                    'INSERT INTO `tblAuditTrail` (`siteID`, `userID`, `source`, `tableName`, `recordID`, '
                    . '`action`, `fieldName`, `oldValue`, `newValue`) '
                    . "VALUES (?, ?, 'session', 'tblSettings', ?, ?, ?, ?, ?)"
                );
                $userId = self::$userId;
                foreach ($rows as $r) {
                    $siteId = $r['siteID'];
                    $record = $r['recordID'];
                    $action = $r['action'];
                    $field  = mb_substr($r['field'], 0, 100);
                    $old    = $r['old'];
                    $new    = $r['new'];
                    $stmt->bind_param('iiissss', $siteId, $userId, $record, $action, $field, $old, $new);
                    $stmt->execute();
                }
                $stmt->close();
            }
        } catch (\Throwable $e) {
            self::noteFailure($e);
        }
        try {
            $db->close();   // also gives the named lock back
        } catch (\Throwable $e) {
            self::noteFailure($e);
        }
        self::$second = null;
    }

    /**
     * @return array<string, array{id: int, siteID: ?int, key: string, value: ?string, mark: mixed}>
     */
    private static function read(\mysqli $db): array
    {
        $out    = [];
        $result = $db->query('SELECT `settingID`, `siteID`, `settingKey`, `settingValue`, `isSensitive` FROM `tblSettings`');
        while (is_array($row = $result->fetch_assoc()) === true) {
            $siteId = $row['siteID'] === null ? null : (int) $row['siteID'];
            $key    = (string) $row['settingKey'];
            // Keyed by place and name, not by row number: a save that deletes
            // a row and writes it again is one change, not two.
            $out[($siteId ?? -1) . '|' . strtolower($key)] = [
                'id'     => (int) $row['settingID'],
                'siteID' => $siteId,
                'key'    => $key,
                'value'  => $row['settingValue'] === null ? null : (string) $row['settingValue'],
                'mark'   => $row['isSensitive'],
            ];
        }
        $result->free();
        return $out;
    }

    /**
     * @param array<string, array{id: int, siteID: ?int, key: string, value: ?string, mark: mixed}> $before
     * @param array<string, array{id: int, siteID: ?int, key: string, value: ?string, mark: mixed}> $after
     *
     * @return list<array{siteID: ?int, recordID: int, action: string, field: string, old: ?string, new: ?string}>
     */
    private static function differences(array $before, array $after): array
    {
        $skip = array_map('strtolower', self::NOT_RECORDED);
        $out  = [];
        foreach ($before + $after as $k => $any) {
            if (in_array(strtolower($any['key']), $skip, true) === true || isset(self::$ownKeys[$k]) === true) {
                continue;
            }
            $old = $before[$k] ?? null;
            $new = $after[$k] ?? null;

            // Compared DECRYPTED (in memory only): saving an unchanged secret
            // encrypts it afresh, which is not a change.
            $oldPlain = $old === null ? null : self::plain((string) $old['value']);
            $newPlain = $new === null ? null : self::plain((string) $new['value']);
            if ($old !== null && $new !== null && $oldPlain === $newPlain
                && SecretSettings::isMarked($old['mark']) === SecretSettings::isMarked($new['mark'])
            ) {
                continue;
            }

            $secret = self::isSecret($any['key'], $old, $new);
            $out[]  = [
                'siteID'   => $any['siteID'],
                'recordID' => ($new ?? $old)['id'],
                'action'   => $old === null ? 'create' : ($new === null ? 'delete' : 'update'),
                'field'    => $any['key'],
                'old'      => $secret === true || $old === null ? null : self::shown($old['value']),
                'new'      => $secret === true ? self::SECRET_WORDS : ($new === null ? null : self::shown($new['value'])),
            ];
        }
        return $out;
    }

    private static function plain(string $stored): string
    {
        return SecretSettings::open($stored) ?? $stored;
    }

    /**
     * 🔐 Is any of this a secret? Asked of the name, of the mark before AND
     * after (taking the mark off must not publish the value), and of each
     * stored value. It errs towards yes: a yes costs one line of history, a no
     * costs a secret kept for ever.
     *
     * @param array{value: ?string, mark: mixed}|null $old
     * @param array{value: ?string, mark: mixed}|null $new
     */
    private static function isSecret(string $name, ?array $old, ?array $new): bool
    {
        if (preg_match('~key|token|passw(?:or)?d|pwd|secret|credential|dsn~i', $name) === 1
            && preg_match(self::NOT_SECRET_NAMES, $name) !== 1
        ) {
            return true;
        }
        foreach ([$old, $new] as $row) {
            if ($row === null) {
                continue;
            }
            $value = (string) $row['value'];
            if (SecretSettings::isMarked($row['mark']) === true
                || SecretSettings::looksEncrypted($value) === true
                || SecretSettings::open($value) !== null
                // A private key, a name and password inside an address, a
                // token in an address's query, or one inside stored JSON.
                || preg_match('~-----BEGIN [A-Z ]*PRIVATE KEY'
                    . '|://[^/\s"\']+:[^/\s"\']*@'
                    . '|[?&#][A-Za-z_\-]*(?:key|token|secret|sig|signature|password|pwd|auth)='
                    . '|"[^"]*(?:key|token|secret|password)[^"]*"\s*:~i', $value) === 1
            ) {
                return true;
            }
        }
        return false;
    }

    /** A value as the history keeps it: no e-mail addresses, and not endless. */
    private static function shown(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value === '') {
            return '(empty)';
        }
        // Addresses first, then the cut: cutting first could leave half of one.
        $value  = Logger::withoutAddresses($value);
        $length = mb_strlen($value);
        if ($length > self::LONGEST) {
            $value = mb_substr($value, 0, self::LONGEST) . ' … (cut; ' . $length . ' characters in all)';
        }
        return $value;
    }

    /** Fixed words only: a fault's own words can quote the value being saved. */
    private static function noteFailure(\Throwable $e): void
    {
        error_log('[WebMS-Intra] The history of settings changes could not be recorded: ' . get_class($e));
        try {
            Logger::errorPlatform(
                'php',
                'Warning',
                'SETTINGS_HISTORY_FAILED',
                'The history of settings changes could not be recorded',
                'A settings save went ahead, but what changed was not written to the history.'
            );
        } catch (\Throwable $ignored) {
            // The line above is already in PHP's log.
        }
    }
}
