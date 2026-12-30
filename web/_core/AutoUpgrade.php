<?php
// Path: _core/AutoUpgrade.php
/**
 * -----------------------------------------------------------------------------
 * The upgrade the portal finishes by itself (#1248, D-303)
 * -----------------------------------------------------------------------------
 * Installing asks nobody to understand databases, and upgrading should not
 * either. So: somebody uploads the files of a newer package over the old ones,
 * and the next time anybody opens the portal it takes its safety copy, applies
 * the database changes, records the new version and opens again.
 *
 * This class is the ONE place that decides whether that may happen. The run
 * itself is Portal\Core\Upgrader's, the same run the Upgrade page's button
 * starts.
 *
 * IT STARTS ONLY WHEN ALL OF THESE ARE TRUE, and otherwise changes nothing and
 * leaves a button and a reason for a global administrator:
 *   - an upgrade step is owed, and the database is not ahead of the files;
 *   - automatic updates are not switched off (portal.upgrade.automatic);
 *   - nobody closed the portal by hand, or left it closed after a failure;
 *   - the package's list of files is there, is for this version, and every
 *     file on it is present with the listed contents (Portal\Core\PackageFiles).
 *     Without this, a version number could be recorded for half an upload;
 *   - every waiting database change is one of the package's own;
 *   - this target has not already failed, and has not twice been started
 *     without ever finishing. (One refusal, a database change the list did not
 *     name, stops counting when a different list arrives: see outcomeOf().)
 *
 * WHAT STARTS IT: a small script on the holding page (and, when a newer package
 * has no database change in it and so never closes the portal, on ordinary
 * pages) sends POST /upgrade/continue. See web/public_html/index.php. A request
 * that only LOOKS at a page never upgrades anything, and nor does a scheduled
 * job.
 *
 * WHAT IT REMEMBERS: one installation-wide setting, portal.upgrade.auto_state,
 * holding JSON: what it was upgrading to, how many times it started, when, and
 * how that ended. It is read straight from the installation's own row, never
 * from the merged settings, so no organisation's row can stand in for it.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1248
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class AutoUpgrade
{
    public const STATE_SETTING  = 'portal.upgrade.auto_state';
    public const SWITCH_SETTING = 'portal.upgrade.automatic';

    /** The address the page script posts to. */
    public const ADDRESS = 'upgrade/continue';

    /** How many attempts may be abandoned before it is left to a person. */
    private const MAX_ATTEMPTS = 2;

    /** While files are still arriving, how long one look at them stands before another is taken. */
    private const RECHECK_FILES_AFTER_SECONDS = 10;
    /** Once the number of files not ready has stood still this long... (#1282) */
    public const RECHECK_SLOWLY_AFTER_SECONDS = 600;
    /** ...the files are read again only this often: every read hashes all of them. */
    public const RECHECK_SLOWLY_SECONDS = 300;

    /**
     * May this key be touched by the general settings editor? No. The switch
     * has its own control on the Upgrade page; the state is the portal's own.
     */
    public static function owns(string $key): bool
    {
        return strcasecmp($key, self::STATE_SETTING) === 0 || strcasecmp($key, self::SWITCH_SETTING) === 0;
    }

    /** What is being upgraded to: the files' version and their newest database change. */
    private static function target(): string
    {
        return (string) PORTAL_VERSION . '|' . (string) Migrator::newestFile();
    }

    /**
     * The installation's own rows of the given settings, read now.
     *
     * @param list<string> $keys Constants of this portal, never anything typed.
     * @return array<string, string>|null null when the database would not answer.
     */
    private static function rows(\mysqli $db, array $keys): ?array
    {
        try {
            $stmt = $db->prepare(
                'SELECT `settingKey`, `settingValue` FROM `tblSettings` WHERE `siteID` IS NULL AND `settingKey` IN ('
                . implode(', ', array_fill(0, count($keys), '?')) . ')'
            );
            $stmt->bind_param(str_repeat('s', count($keys)), ...$keys);
            $stmt->execute();
            $result = $stmt->get_result();
            $found  = [];
            while (is_array($row = $result->fetch_assoc()) === true) {
                $found[strtolower((string) $row['settingKey'])] = (string) $row['settingValue'];
            }
            $stmt->close();
            return $found;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function write(\mysqli $db, string $key, string $value): bool
    {
        try {
            $store = static function () use ($db, $key, $value): void {
                $stmt = $db->prepare(
                    'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) '
                    . "VALUES (NULL, ?, ?, '', 0) ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)"
                );
                $stmt->bind_param('ss', $key, $value);
                $stmt->execute();
                $stmt->close();
            };
            // The state is the portal's own note about upgrading, so it is
            // nobody's change (#484). The switch is a person's choice.
            if ($key === self::STATE_SETTING) {
                DbServer::portalWrite([$key], $store);
            } else {
                $store();
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * What is remembered about the current target, or [] for nothing.
     *
     * @return array<string, mixed>
     */
    private static function stateFrom(?string $json): array
    {
        $state = $json === null ? null : json_decode($json, true);
        return is_array($state) === true ? $state : [];
    }

    /** @param array<string, mixed> $state */
    private static function saveState(\mysqli $db, array $state): bool
    {
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return is_string($json) === true && self::write($db, self::STATE_SETTING, $json);
    }

    /**
     * How the last attempt at the current target ended, or '' when there is
     * nothing to go by. A refusal because _sql held a change the package's list
     * did not name keeps that list's fingerprint, and stops counting once a
     * different list arrives: a package of the same version, uploaded `_sql`
     * folder first, would otherwise hold the portal closed until somebody
     * pressed "Try again" (#1282). The fingerprint is NOT part of target(),
     * which would release the hold after a restore.
     *
     * @param array<string, mixed> $state
     */
    private static function outcomeOf(array $state): string
    {
        if (($state['target'] ?? '') !== self::target()) {
            return '';
        }
        $how = (string) ($state['outcome'] ?? '');
        if ($how === 'failed' && (string) ($state['list'] ?? '') !== '' && $state['list'] !== PackageFiles::fingerprint()) {
            return '';
        }
        return $how;
    }

    /**
     * A whole restore has just put an older database back. Remember that, so
     * the portal does not at once upgrade it again and undo the restore: a
     * person presses the button, or puts the older files back. Called by
     * DbBackup inside the restore's own transaction. Does nothing when the
     * restored database is already at these files' version.
     *
     * IT THROWS, on purpose: some database errors undo the whole transaction,
     * and swallowing one would report a restore that did not happen.
     */
    public static function holdAfterRestore(\mysqli $db): void
    {
        $rows = [];
        $result = $db->query("SELECT `settingKey`, `settingValue` FROM `tblSettings` WHERE `siteID` IS NULL AND `settingKey` IN ('portal.installed_version', 'portal.schema_newest')");
        while (is_array($row = $result->fetch_assoc()) === true) {
            $rows[strtolower((string) $row['settingKey'])] = (string) $row['settingValue'];
        }
        $result->free();
        $version = $rows['portal.installed_version'] ?? '';
        $newest  = $rows['portal.schema_newest'] ?? '';
        if (($version === '' || $version === (string) PORTAL_VERSION) && ($newest === '' || $newest === (string) Migrator::newestFile())) {
            return;
        }
        $json = (string) json_encode(['target' => self::target(), 'outcome' => 'restored'], JSON_UNESCAPED_SLASHES);
        $stmt = $db->prepare(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) '
            . "VALUES (NULL, ?, ?, '', 0) ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)"
        );
        $key = self::STATE_SETTING;
        $stmt->bind_param('ss', $key, $json);
        $stmt->execute();
        $stmt->close();
    }

    /** A finished upgrade leaves no failure or hold behind it. */
    public static function forgetState(\mysqli $db): void
    {
        self::write($db, self::STATE_SETTING, '');
    }

    /** Are automatic updates on? A missing row is ON: the row arrives with a database change. */
    public static function isSwitchedOn(\mysqli $db): bool
    {
        $rows = self::rows($db, [self::SWITCH_SETTING]);
        return $rows !== null && ($rows[self::SWITCH_SETTING] ?? '1') !== '0';
    }

    /** Switch automatic updates on or off. For the Upgrade page. */
    public static function setSwitch(\mysqli $db, bool $on): bool
    {
        return self::write($db, self::SWITCH_SETTING, $on === true ? '1' : '0');
    }

    /**
     * Where the upgrade stands, for a page to draw. Changes nothing and opens
     * none of the package's files, so it is cheap enough for the holding page.
     *
     * `screen` is one of:
     *   none     nothing is owed.
     *   updating it is running, or will start when the page's script asks.
     *   files    the new files are not all there yet; `count` is how many, 0 if unknown.
     *   button   a person has to press the button; `reason` says why.
     *   failed   it was tried and stopped; `reason`, `snapshot`, `file` say how.
     *
     * @return array{screen: string, reason: string, count: int, snapshot: string, file: string}
     */
    public static function status(\mysqli $db): array
    {
        $answer = ['screen' => 'none', 'reason' => '', 'count' => 0, 'snapshot' => '', 'file' => ''];
        if (Maintenance::versionIsBehind() === false || Maintenance::databaseIsAhead() === true) {
            return $answer;
        }
        $rows = self::rows($db, [self::STATE_SETTING, self::SWITCH_SETTING, 'portal.maintenance.active', 'portal.maintenance.message']);
        if ($rows === null || Maintenance::whyUpgradeUnknown() !== '') {
            return array_replace($answer, ['screen' => 'button', 'reason' => 'The portal could not check what the database needs.']);
        }

        $state = self::stateFrom($rows[self::STATE_SETTING] ?? null);
        $how   = self::outcomeOf($state);
        if ($how === 'failed') {
            return array_replace($answer, [
                'screen'   => 'failed',
                'reason'   => (string) ($state['reason'] ?? ''),
                'snapshot' => (string) ($state['snapshot'] ?? ''),
                'file'     => (string) ($state['file'] ?? ''),
            ]);
        }
        if ($how === 'restored') {
            return array_replace($answer, [
                'screen' => 'button',
                'reason' => 'A backup was restored, so the portal does not upgrade it again by itself. To go back to the earlier version, follow "If the upgrade goes wrong" in INSTALL.md. To upgrade again, press the button.',
            ]);
        }
        if ($how === 'running') {
            // A run holds the lock for as long as it lives, so a free lock
            // means it was stopped (a host ending a long request).
            if (Upgrader::isRunning($db) === true) {
                return array_replace($answer, ['screen' => 'updating']);
            }
            if ((int) ($state['attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
                return array_replace($answer, [
                    'screen' => 'button',
                    'reason' => 'The portal started the update twice and neither attempt finished. The hosting may be stopping it before it is done.',
                ]);
            }
        }

        if (($rows[self::SWITCH_SETTING] ?? '1') === '0') {
            return array_replace($answer, ['screen' => 'button', 'reason' => 'Updating by itself is switched off for this portal.']);
        }
        if (($rows['portal.maintenance.active'] ?? '0') === '1'
            && ($rows['portal.maintenance.message'] ?? '') !== Upgrader::RUNNING_MESSAGE
        ) {
            return array_replace($answer, [
                'screen' => 'button',
                'reason' => 'The portal is closed for another reason as well (it was closed by hand, a backup was restored, or an earlier update stopped).',
            ]);
        }

        $list = PackageFiles::read();
        if ($list['state'] === 'none') {
            return array_replace($answer, [
                'screen' => 'button',
                'reason' => 'These files did not come with the list the portal uses to check that an upload is complete.',
            ]);
        }
        if ($list['state'] !== 'ok') {
            // The list itself is still on its way: it is for the old version, or cut short.
            return array_replace($answer, ['screen' => 'files']);
        }
        $missing = 0;
        foreach (array_keys($list['files']) as $listed) {
            if (is_file(PackageFiles::onDisk((string) $listed)) === false) {
                $missing++;
            }
        }
        if ($how === 'files') {
            return array_replace($answer, ['screen' => 'files', 'count' => max($missing, (int) ($state['count'] ?? 0))]);
        }
        if ($missing > 0) {
            return array_replace($answer, ['screen' => 'files', 'count' => $missing]);
        }

        return array_replace($answer, ['screen' => 'updating']);
    }

    /**
     * Do the next thing that may be done, and say in one word how it stands:
     * done, working, waiting or admin. This is the whole of what the address
     * /upgrade/continue answers, to anybody.
     */
    public static function continueRun(\mysqli $db): string
    {
        // ⚠️ NOTHING RUNS during an emergency shutdown (D-249). The portal was
        //    taken offline because something is wrong, and this address is
        //    answered before the maintenance gate and can be sent by anybody,
        //    so the refusal has to be HERE and not only on the holding page. A
        //    global administrator can still use the Upgrade page's button.
        if (Maintenance::isEmergency() === true) {
            return 'waiting';
        }
        // Before anything slow, and before anything is written down (#1282).
        self::letGoOfSession();
        $status = self::status($db);
        if ($status['screen'] === 'none') {
            return Maintenance::databaseIsAhead() === true ? 'admin' : 'done';
        }
        if ($status['screen'] === 'button' || $status['screen'] === 'failed') {
            return 'admin';
        }
        $rows  = self::rows($db, [self::STATE_SETTING]);
        $state = self::stateFrom($rows[self::STATE_SETTING] ?? null);
        if (($state['target'] ?? '') === self::target() && ($state['outcome'] ?? '') === 'files') {
            $every = time() - (int) ($state['since'] ?? time()) > self::RECHECK_SLOWLY_AFTER_SECONDS
                ? self::RECHECK_SLOWLY_SECONDS
                : self::RECHECK_FILES_AFTER_SECONDS;
            $checked = (int) ($state['checked'] ?? 0);
            $ago     = time() - $checked;
            // A file written since the last look began (the last one arriving,
            // say) ends the slow spell. Asking costs no hashing. It does not
            // bring the next look any closer than the quick pace: while files
            // are arriving one is always newer, and they would be read back to
            // back (#1282).
            if ($ago < self::RECHECK_FILES_AFTER_SECONDS
                || ($ago < $every && PackageFiles::changedSince((int) ($state['looked'] ?? $checked)) === false)
            ) {
                return 'waiting';
            }
        }

        if (Upgrader::lock($db) === false) {
            return 'working';
        }
        try {
            // Asked again now that nobody else can be running: the settings in
            // memory are from the start of this request, and another request
            // may have finished the whole thing since.
            $now = self::rows($db, ['portal.installed_version', 'portal.schema_newest', self::STATE_SETTING]);
            if ($now === null) {
                return 'admin';
            }
            if (($now['portal.installed_version'] ?? '') === (string) PORTAL_VERSION
                && ($now['portal.schema_newest'] ?? '') === (string) Migrator::newestFile()
            ) {
                return 'done';
            }
            $state = self::stateFrom($now[self::STATE_SETTING] ?? null);
            $mine  = ($state['target'] ?? '') === self::target();
            $how   = self::outcomeOf($state);
            if ($how === 'failed' || $how === 'restored') {
                return 'admin';
            }
            $attempts = $mine === true ? (int) ($state['attempts'] ?? 0) : 0;
            // This request holds the lock, so a "running" record belongs to a
            // run that was stopped. Start again, but not for ever.
            if ($how === 'running' && $attempts >= self::MAX_ATTEMPTS) {
                return 'admin';
            }

            $list = PackageFiles::read();
            if ($list['state'] === 'none') {
                return 'admin';
            }
            TimeLimit::atLeast(900);
            // Taken BEFORE the files are read: one that arrives during the
            // reading must still count as written since this look (#1282).
            $looked   = time();
            $notReady = $list['state'] === 'ok' ? PackageFiles::countNotReady($list['files']) : 0;
            if ($list['state'] !== 'ok' || $notReady > 0) {
                // `since` is when this count was first seen, so that looking
                // slows down only while nothing at all is arriving (#1282).
                $since = $how === 'files' && (int) ($state['count'] ?? -1) === $notReady ? (int) ($state['since'] ?? time()) : time();
                self::saveState($db, ['target' => self::target(), 'outcome' => 'files', 'attempts' => $attempts, 'count' => $notReady, 'since' => $since, 'checked' => time(), 'looked' => $looked]);
                return 'waiting';
            }

            $migrator = new Migrator($db);
            $pending  = $migrator->pending();
            $started  = time();
            if (PackageFiles::lists($list['files'], array_values($pending)) === false) {
                self::saveState($db, [
                    'target' => self::target(), 'outcome' => 'failed', 'attempts' => $attempts, 'snapshot' => '', 'file' => '',
                    'reason' => 'The folder _sql holds a database change that is not part of this update, so nothing was run.',
                    'list'   => PackageFiles::fingerprint(),
                ]);
                return 'admin';
            }

            $state = ['target' => self::target(), 'outcome' => 'running', 'attempts' => $attempts + 1, 'started' => $started];
            if (self::saveState($db, $state) === false) {
                // Without this record a run that dies could be started for ever.
                return 'admin';
            }

            // The browser that happened to ask may go away at any moment.
            ignore_user_abort(true);

            try {
                $run = Upgrader::run($db, $migrator, $pending, null, false);
            } catch (\Throwable $e) {
                self::saveState($db, array_replace($state, [
                    'outcome' => 'failed', 'snapshot' => '', 'file' => '',
                    'reason'  => 'The update stopped on an error: ' . rtrim(Logger::withoutAddresses($e->getMessage()), '. ') . '.',
                ]));
                return 'admin';
            }

            if ($run['status'] !== 'ran') {
                self::saveState($db, array_replace($state, ['outcome' => 'failed', 'snapshot' => '', 'file' => '', 'reason' => $run['message']]));
                return 'admin';
            }
            foreach ($run['results'] as $one) {
                if (($one['success'] ?? false) === false) {
                    self::saveState($db, array_replace($state, [
                        'outcome'  => 'failed',
                        'snapshot' => $run['snapshot'],
                        'file'     => (string) ($one['filename'] ?? ''),
                        'reason'   => (string) ($one['error'] ?? ''),
                    ]));
                    return 'admin';
                }
            }
            if ($run['versionRecorded'] !== true) {
                self::saveState($db, array_replace($state, [
                    'outcome' => 'failed', 'snapshot' => $run['snapshot'], 'file' => '',
                    'reason'  => 'The database changes ran, but the new version number could not be written to the database.',
                ]));
                return 'admin';
            }

            self::saveState($db, array_replace($state, ['outcome' => 'done', 'finished' => time(), 'snapshot' => $run['snapshot'], 'shown' => false]));
            return 'done';
        } catch (\Throwable $e) {
            // ⚠️ NOT LEFT TO THE ERROR PAGE. The session has been let go of
            //    above, so the error page would start a new one and sign out
            //    whoever's browser asked.
            error_log('[portal upgrade] ' . Logger::withoutAddresses($e->getMessage()));
            return 'waiting';
        } finally {
            Upgrader::unlock($db);
        }
    }

    /**
     * The request that asks for the upgrade may come from somebody signed in
     * (#1282). The run is the portal's own, not theirs, so: save and close
     * their session, so that their other clicks are not kept waiting, and
     * forget it for the rest of this request, so that no record of the run
     * names them. The record still holds the request's network address and
     * browser, which is true.
     */
    private static function letGoOfSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        // Only once it is closed: emptying an open session would sign the person out.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_id('');
        }
    }

    /**
     * The good news, once: what the Upgrade page says the first time it is
     * opened after the portal upgraded itself. Null when there is none, or it
     * has been shown.
     */
    public static function takeSuccessMessage(\mysqli $db): ?string
    {
        $rows  = self::rows($db, [self::STATE_SETTING]);
        $state = self::stateFrom($rows[self::STATE_SETTING] ?? null);
        if (($state['outcome'] ?? '') !== 'done' || ($state['shown'] ?? true) !== false
            || ($state['target'] ?? '') !== self::target()
        ) {
            return null;
        }
        self::saveState($db, array_replace($state, ['shown' => true]));
        $at = (new \DateTimeImmutable('@' . (int) ($state['finished'] ?? 0)))->setTimezone(new \DateTimeZone(Site::timezone()));
        return 'Updated to version ' . (string) PORTAL_VERSION . ' at ' . $at->format('H:i') . '.'
            . ((string) ($state['snapshot'] ?? '') !== '' ? ' A safety copy was saved first.' : '');
    }

    /**
     * The script that asks the portal to get on with it, for a page to print.
     *
     * @param bool $reload True on a page that is only waiting (the holding
     *                     page, the Upgrade page's waiting screens): it reloads
     *                     itself about every 15 seconds, and at once when the
     *                     upgrade is done. False on an ordinary page, which
     *                     asks once and never moves under whoever is reading it.
     */
    public static function script(bool $reload): string
    {
        $address = json_encode(Site::url(self::ADDRESS), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $after   = $reload === true
            ? 'var t=setTimeout(go,15000);'
              . 'function go(){clearTimeout(t);window.location.replace(window.location.href);}'
              . 'ask.then(function(a){return a.json();}).then(function(j){if(j&&j.status==="done"){go();}},function(){});'
            : 'ask.catch(function(){});';
        return '<script nonce="' . htmlspecialchars(App::cspNonce(), ENT_QUOTES, 'UTF-8') . '">(function(){'
            . 'if(!window.fetch){return;}'
            . 'var ask=fetch(' . $address . ',{method:"POST",credentials:"same-origin",cache:"no-store",headers:{"X-Portal-Upgrade":"1"}});'
            . $after
            . '})();</script>';
    }
}
