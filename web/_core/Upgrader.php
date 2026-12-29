<?php
// Path: _core/Upgrader.php
/**
 * -----------------------------------------------------------------------------
 * One run of the upgrade: safety copy, database changes, recording (#1248)
 * -----------------------------------------------------------------------------
 * Until #1248 this code stood inside web/_install/upgrade.php, in the answer
 * to the Upgrade page's button. It was moved here, unchanged in what it does,
 * so that the upgrade the portal starts by itself (Portal\Core\AutoUpgrade) and
 * the one a global administrator starts with a button are the SAME code. A
 * second copy would have to agree about the safety copy for ever.
 *
 * ONE ADDITION: a lock. Only one run may be going at a time, whoever started
 * it. It is a named lock in the database, asked for without waiting: a second
 * caller is told "busy" at once. The database lets go of it when the
 * connection ends, so a request the host kills cannot leave it held.
 *
 * WHAT IT CANNOT DO: undo anything. A database change that fails part-way is
 * left as it is, with the portal closed, and the safety copy is the way back.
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

final class Upgrader
{
    /** The words the portal is closed under while a run is going. */
    public const RUNNING_MESSAGE = 'Applying database migrations — please wait.';

    /**
     * The lock's name, made by the database from its own name, so that two
     * portals on one database server do not wait for each other. SHA2 and not
     * SHA1: MySQL 9.7 has no SHA1() (#887).
     */
    private const LOCK_NAME_SQL = "CONCAT('portal-upgrade-', LEFT(SHA2(DATABASE(), 256), 40))";

    /** Take the lock without waiting. False when somebody else has it, or the database would not say. */
    public static function lock(\mysqli $db): bool
    {
        try {
            $result = $db->query('SELECT GET_LOCK(' . self::LOCK_NAME_SQL . ', 0) AS `got`');
            $row    = $result->fetch_assoc();
            $result->free();
            return $row !== null && $row !== false && (int) ($row['got'] ?? 0) === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Is a run holding the lock now? True also when the database would not say. */
    public static function isRunning(\mysqli $db): bool
    {
        try {
            $result = $db->query('SELECT IS_FREE_LOCK(' . self::LOCK_NAME_SQL . ') AS `free`');
            $row    = $result->fetch_assoc();
            $result->free();
            return (int) ($row['free'] ?? 0) !== 1;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /** Let go of the lock. Never throws: the connection ending does the same. */
    public static function unlock(\mysqli $db): void
    {
        try {
            $result = $db->query('SELECT RELEASE_LOCK(' . self::LOCK_NAME_SQL . ')');
            $result->free();
        } catch (\Throwable $ignored) {
            unset($ignored);
        }
    }

    /**
     * One whole run. THE CALLER HOLDS THE LOCK (see lock()).
     *
     * The answer's `status` is one of:
     *   backup-failed  no safety copy could be taken; nothing was changed.
     *   no-way-back    a safety copy was taken but could not be restored whole,
     *                  and nobody said to go on; nothing was changed.
     *   ran            the waiting database changes were run (there may have
     *                  been none). `allOk` says whether every one succeeded;
     *                  only then was the version recorded and the portal opened.
     *
     * `message` is in words for a global administrator, for the first two.
     *
     * @param list<mixed>  $pending            What is waiting, from Migrator::pending().
     * @param int|null     $userId             Who pressed the button; null for the portal itself.
     * @param bool         $goOnWithoutWayBack A global administrator chose to go on without a way back.
     *
     * @return array{status: string, message: string, snapshot: string, allOk: bool, results: list<array<string, mixed>>, ranWithoutWayBack: string, secretRepair: ?array<string, mixed>, versionRecorded: bool}
     */
    public static function run(\mysqli $db, Migrator $migrator, array $pending, ?int $userId, bool $goOnWithoutWayBack): array
    {
        $answer = [
            'status' => 'ran', 'message' => '', 'snapshot' => '', 'allOk' => false, 'results' => [],
            'ranWithoutWayBack' => '', 'secretRepair' => null, 'versionRecorded' => false,
        ];

        // 🚧 Closed to everybody but a global administrator for the length of
        //    the run, on top of the closure a waiting upgrade causes anyway.
        Maintenance::setActive(true, self::RUNNING_MESSAGE);

        // 📦 A snapshot is taken before any migration runs, one file per table,
        //    in web/_backups/upgrade-YYYYMMDD-HHMMSS/. See DbBackup.php. It is
        //    taken unless the portal.upgrade.backup.enabled setting is 0
        //    (default: on), and not when nothing is waiting (#499).
        //
        //    IF THE SNAPSHOT FAILS, THE UPGRADE STOPS. Nothing is migrated and
        //    the portal's own switch is put back to off: an upgrade with no way
        //    back is the thing the snapshot exists to prevent.
        //
        //    ⏱️ A snapshot of a large database takes longer than PHP's ordinary
        //    limit of 30 seconds (#579). TimeLimit never lowers a limit. What
        //    it cannot do is stop the HOST ending the request; if that happens
        //    no migration has run, and the unfinished snapshot folder is
        //    removed by a later upgrade once it is a day old.
        $backupSetting = (string) (App::settings()['portal']['upgrade']['backup']['enabled'] ?? '1');
        if ($backupSetting === '1' && $pending !== []) {
            TimeLimit::atLeast(900);
            $backup       = new DbBackup($db);
            $backupResult = $backup->snapshot('pre-upgrade-' . PORTAL_VERSION);
            if ($backupResult['success'] === false) {
                // 💬 What went wrong, and what to do about the CAUSE. It does
                //    not name the setting that skips the backup. (The reason
                //    can name a folder on the server; only a global
                //    administrator is shown it.)
                $reason = rtrim((string) ($backupResult['error'] ?? 'The backup gave no reason.'));
                if (in_array(substr($reason, -1), ['.', '!', '?'], true) === false) {
                    $reason .= '.';
                }
                Maintenance::setActive(false, '');
                return array_replace($answer, [
                    'status'  => 'backup-failed',
                    'message' => 'Backup failed, so the upgrade was not started. Nothing has been changed. '
                        . 'The reason: ' . $reason . ' What to do: put that right, then press the '
                        . 'button again. If the reason names a folder, check that the folder exists, '
                        . 'that the portal is allowed to write to it, and that the disk is not full. '
                        . 'The recovery guide covers the other causes.',
                ]);
            }

            $answer['snapshot'] = basename((string) $backupResult['directory']);

            // 🚩 A SNAPSHOT THAT CANNOT BE PUT BACK WHOLE STOPS THE UPGRADE TOO.
            //    It holds a value a restore would refuse
            //    (DbBackup::unlistedWarning() explains), so if a migration went
            //    wrong there would be NO way back. A global administrator may
            //    go on all the same, deliberately; that is written to the
            //    activity log and said on the page. The portal never goes on
            //    by itself. A warning shown after the migrations had run would
            //    be too late to act on.
            //
            //    A LOGO THE COPY COULD NOT TAKE DOES NOT STOP IT (#1282): the
            //    upgrade does not touch the logos. It is written down instead.
            $logoWarnings = $backupResult['logo_warnings'] ?? [];
            $blocking     = array_values(array_diff($backupResult['warnings'], $logoWarnings));
            if ($blocking !== []) {
                $cannotGoBack = implode(' ', $blocking);
                if ($goOnWithoutWayBack === false) {
                    Maintenance::setActive(false, '');
                    return array_replace($answer, [
                        'status'  => 'no-way-back',
                        'message' => 'The upgrade was NOT started, and nothing has been changed. The snapshot taken '
                            . 'just now (' . $answer['snapshot'] . ') is meant to be the way back if the upgrade goes '
                            . 'wrong, and it could not be used for that. ' . $cannotGoBack
                            // With nobody there, there is no second button yet (#1282).
                            . ($userId === null
                                ? ' Once that is put right, press "Try again": it takes a new safety copy of its own. '
                                . 'If you have another backup of the database that you trust, you may go on without '
                                . 'this one: press "Try again", and a second button for that then appears under '
                                . '"Technical details".'
                                : ' Once the rows are mended, press the upgrade button again: it takes a new snapshot of its own. '
                                . 'If you have another backup of the database that you trust, you may go on '
                                . 'without this one: use the second button below.'),
                    ]);
                }
                // Going on, deliberately. Recorded first, so that the record
                // does not depend on how the migrations end.
                $answer['ranWithoutWayBack'] = 'This upgrade was run WITHOUT a way back, because a global administrator chose to go on. '
                    . 'Its snapshot (' . $answer['snapshot'] . ') was taken, but: ' . $cannotGoBack;
                try {
                    Logger::activity(
                        'UpgradeWithoutWayBack',
                        'The upgrade was run although its own snapshot (' . $answer['snapshot'] . ') cannot be put back whole. '
                        . $cannotGoBack,
                        $userId
                    );
                } catch (\Throwable $ignored) {
                    unset($ignored);
                }
            } else {
                if ($logoWarnings !== []) {
                    try {
                        Logger::activity(
                            'UpgradeSnapshotWithoutLogos',
                            'The safety copy taken before the upgrade does not hold every organisation logo. '
                            . 'The upgrade does not touch the logos themselves. ' . implode(' ', $logoWarnings),
                            $userId
                        );
                    } catch (\Throwable $ignored) {
                        unset($ignored);
                    }
                }
                // 🗄️ Keep the newest N FINISHED snapshots and remove older
                //    ones. Not done in the branch above: an older snapshot must
                //    never be removed to make room for one that is no use.
                $keepN = (int) (App::settings()['portal']['upgrade']['backup']['keep_last_n'] ?? 10);
                $backup->prune($keepN);
            }
        }

        // 🔐 #497: which settings are readable text because they are not marked
        //    as secrets at all? Taken BEFORE the migrations, because migration
        //    214 puts the mark back. See SecretSettings::readableBefore().
        $readableBefore = SecretSettings::readableBefore($db);

        $answer['results'] = $migrator->runAll($userId);
        // 🧹 What the gate found out at the START of this request is no longer true.
        Maintenance::forgetVersionState();

        // 🔐 #497: encrypt, in place, every secret still stored as readable
        //    text. AFTER the migrations, and whether or not every one
        //    succeeded. It never throws (see SecretSettings::repairStoredRows()).
        $repair = SecretSettings::repairStoredRows($db, $readableBefore);
        $answer['secretRepair'] = $repair;
        try {
            Logger::activity(
                'SecretSettingsRepaired',
                sprintf(
                    'Stored secrets after the upgrade: %d encrypted now (%s); %d already encrypted; %d left as readable text (%s); '
                    . '%d that cannot be read (%s); %d changed while the upgrade ran (%s)%s',
                    count($repair['encrypted']),
                    implode(', ', $repair['encrypted']),
                    $repair['alreadyProtected'],
                    count($repair['leftReadable']),
                    implode(', ', $repair['leftReadable']),
                    count($repair['cannotBeRead']),
                    implode(', ', $repair['cannotBeRead']),
                    count($repair['changedMeanwhile']),
                    implode(', ', $repair['changedMeanwhile']),
                    $repair['keyFileMissing'] === true ? '; the key file is missing, empty or unreadable, so nothing was encrypted' : ''
                ),
                $userId
            );
        } catch (\Throwable $ignored) {
            unset($ignored);
        }

        $answer['allOk'] = true;
        foreach ($answer['results'] as $r) {
            if (($r['success'] ?? false) === false) {
                $answer['allOk'] = false;
                break;
            }
        }

        if ($answer['allOk'] === true) {
            // ✍️ The statement that records the version is Maintenance's own.
            $answer['versionRecorded'] = Maintenance::recordVersion($userId);
            if ($answer['versionRecorded'] === true) {
                AutoUpgrade::forgetState($db);
            }
            // 🧽 The switch off, AND the words taken away.
            Maintenance::setActive(false, '');
        } else {
            // A migration failed: the portal stays closed, but no longer under
            // words that say something is being applied.
            Maintenance::setActive(true, '');
        }

        return $answer;
    }
}
