<?php
// Path: _core/ScheduledJobTokens.php
/**
 * -----------------------------------------------------------------------------
 * Scheduled job tokens 🔑 — making them, and saying whether they are set
 * -----------------------------------------------------------------------------
 * Each scheduled job refuses to run until the setting holding its token has a
 * value (see ScheduledJobs::JOBS for which job uses which setting). Until this
 * class, a customer had to invent a long random value, find the right setting
 * among hundreds and work out the scheduler line by hand.
 *
 * This is used by Admin → Scheduled jobs and by the dashboard's set-up
 * checklist. It reads and writes the INSTALLATION's own rows only (siteID
 * empty): one run of a job serves every organisation.
 *
 * A TOKEN IS A PASSWORD. Nothing here logs one, stores one anywhere except
 * the encrypted setting, or puts one in the session. make() hands the new
 * values back to its caller so they can be printed in the answer to that one
 * request, and that is the only time anybody sees them.
 *
 * WHAT IT CANNOT SEE: a row for one of these settings belonging to a single
 * organisation, which would take precedence over the installation's when a
 * job runs under that organisation. No page creates such a row.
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

use mysqli;
use Throwable;

final class ScheduledJobTokens
{
    public const SET        = 'set';
    public const MISSING    = 'missing';
    /** Something is stored, but this portal cannot decrypt it (a lost or changed key file). */
    public const UNREADABLE = 'unreadable';

    /**
     * The distinct settings that hold a job token, in the order the jobs are listed.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        $keys = [];
        foreach (ScheduledJobs::JOBS as $facts) {
            if (in_array($facts['token'], $keys, true) === false) {
                $keys[] = $facts['token'];
            }
        }

        return $keys;
    }

    /**
     * Whether each token is set. Read from the database, not from $SETTINGS:
     * $SETTINGS was built before this request could have changed anything.
     *
     * @return array<string, string> setting name => SET, MISSING or UNREADABLE
     */
    public static function states(mysqli $db, bool $lock = false): array
    {
        $out = [];
        foreach (self::keys() as $key) {
            $stmt = $db->prepare(
                'SELECT `settingValue` FROM `tblSettings` '
                . 'WHERE `settingKey` = ? AND `siteID` IS NULL LIMIT 1'
                . ($lock === true ? ' FOR UPDATE' : '')
            );
            $stmt->bind_param('s', $key);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            $stored = $row === null ? '' : (string) ($row['settingValue'] ?? '');
            if (trim($stored) === '') {
                $out[$key] = self::MISSING;
            // cannotBeRead(), not open() === null: a token stored as plain
            // text opens as null too, and the jobs accept it, so calling it
            // unreadable told an administrator a working token was broken.
            } elseif (SecretSettings::cannotBeRead($stored) === true) {
                $out[$key] = self::UNREADABLE;
            } else {
                $out[$key] = self::SET;
            }
        }

        return $out;
    }

    /**
     * 🔑 Make and store new tokens.
     *
     * The decision "is this one already set?" is taken inside the transaction
     * that writes, on rows read with a lock: two presses at once must not both
     * believe a token was missing, or the first person would be shown a value
     * that the second press had already replaced.
     *
     * @param list<string>|null $keys    Which tokens, or null for every MISSING one
     * @param bool              $replace Whether the person ticked "I will update my scheduler";
     *                                   without it, a token that is already set is never touched
     *
     * @return array{ok: bool, why: string, made: array<string, string>, replaced: list<string>}
     *         `made` maps setting name => the new plain value. `why` is
     *         'needs-confirm', 'cannot-encrypt' or 'failed' when ok is false.
     */
    public static function make(mysqli $db, ?array $keys, bool $replace): array
    {
        $refuse = static fn (string $why): array => ['ok' => false, 'why' => $why, 'made' => [], 'replaced' => []];

        $db->begin_transaction();
        try {
            $states = self::states($db, true);
            if ($keys === null) {
                $keys = array_keys(array_filter($states, static fn (string $s): bool => $s === self::MISSING));
            }

            $made     = [];
            $replaced = [];
            foreach ($keys as $key) {
                if (array_key_exists($key, $states) === false) {
                    $db->rollback();

                    return $refuse('failed');
                }
                if ($states[$key] !== self::MISSING) {
                    if ($replace !== true) {
                        $db->rollback();

                        return $refuse('needs-confirm');
                    }
                    $replaced[] = $key;
                }

                // Letters and digits only (hex), so the value needs no escaping
                // in an address, a shell line or a crontab, where "%" is special.
                $plain  = bin2hex(random_bytes(24));
                $sealed = SecretSettings::seal($plain);
                if ($sealed === null || $sealed === '') {
                    $db->rollback();

                    return $refuse('cannot-encrypt');
                }

                $stmt = $db->prepare(
                    'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `isSensitive`, `updatedAt`) '
                    . 'VALUES (NULL, ?, ?, 1, NOW()) '
                    . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`), `isSensitive` = 1, `updatedAt` = NOW()'
                );
                $stmt->bind_param('ss', $key, $sealed);
                $stmt->execute();
                $stmt->close();
                $made[$key] = $plain;
            }

            $db->commit();
        } catch (Throwable $e) {
            // Never the fault's own words: a database message can quote a value.
            try {
                $db->rollback();
            } catch (Throwable $ignored) {
            }

            return $refuse('failed');
        }

        return ['ok' => true, 'why' => '', 'made' => $made, 'replaced' => $replaced];
    }

    /**
     * The ready-to-paste scheduler lines for every job that uses one of the
     * given tokens, in the order the jobs are listed.
     *
     * @param array<string, string> $made    setting name => plain token
     * @param string                $address The portal's own address, with no trailing slash
     *
     * @return list<string>
     */
    public static function schedulerLines(array $made, string $address): array
    {
        $lines = [];
        foreach (ScheduledJobs::JOBS as $jobKey => $facts) {
            if (array_key_exists($facts['token'], $made) === false) {
                continue;
            }
            $how     = ScheduledJobs::CALLING[$jobKey];
            $lines[] = $how['cron'] . ' curl -fsS "' . rtrim($address, '/') . '/' . $jobKey
                . '?' . $how['param'] . '=' . $made[$facts['token']] . '" > /dev/null';
        }

        return $lines;
    }

    /**
     * Whether the scheduled jobs are set up, for the dashboard's checklist:
     * every token a needed job uses is set, AND the mail queue job (the one
     * called most often) has finished a run inside its own allowance. Tokens
     * alone would tick the step before anybody had touched their scheduler.
     */
    public static function areSetUp(mysqli $db): bool
    {
        try {
            $states    = self::states($db);
            $notNeeded = PortalCheck::jobsNotNeeded($db);
            foreach (ScheduledJobs::JOBS as $jobKey => $facts) {
                if (in_array($jobKey, $notNeeded, true) === true) {
                    continue;
                }
                if ($states[$facts['token']] !== self::SET) {
                    return false;
                }
            }
            $mail = ScheduledJobs::state($db)['cron/mail-queue'];

            return $mail['status'] === ScheduledJobs::RECENT;
        } catch (Throwable $e) {
            return false;
        }
    }
}
