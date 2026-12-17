<?php
// Path: web/_core/DirectorySyncPlan.php
/**
 * -----------------------------------------------------------------------------
 * DirectorySyncPlan: who would be created, switched off or brought back 📋
 * -----------------------------------------------------------------------------
 * A PURE function of what the directory said and what the portal already holds.
 * No database, no internet, no clock of its own. That is on purpose: it is the
 * ONE place the rules live, the preview shows exactly what it returns, and the
 * apply step does exactly what it returns and nothing else, so what an
 * administrator is shown and what happens cannot differ.
 *
 * THE RULES, in the order they bite
 *   1. A person already recorded with NO account (the account was erased or
 *      removed) is never created again: `hold: erased`.
 *   2. An erased account and a merged-away account are never touched at all
 *      (`erased`, `merged`). Their rows hold no account number any more or
 *      point at a closed account; either way nothing is planned for them.
 *   3. An account that has no membership in THIS organisation is never touched
 *      and never given one (`other_organisation`): it belongs to somebody
 *      else's organisation or is waiting to be placed by a global administrator.
 *   4. A new person is created only when the administrator allowed creation
 *      here AND the installation's rule for new Microsoft or Google accounts
 *      (`SsoNewAccounts`) allows it. Otherwise `creation_off` / `creation_refused`.
 *   5. Somebody who is switched off is brought back only when THIS sync switched
 *      them off (`switchedOffBySync`) and nobody has since offboarded them or
 *      asked to be erased. An administrator's decision to switch someone off, an
 *      offboarding and a waiting erasure request are all respected
 *      (`switched_off_by_administrator`, `offboarded`, `erasure_waiting`).
 *   6. Somebody who left the directory is switched off only when the sync has
 *      seen them in it before (a row exists), only after they have been missing
 *      or disabled for the waiting period, and never when they are an
 *      administrator (`administrator`). Accounts the sync never saw in the
 *      directory (guests, contractors, people invited by hand) are never
 *      switched off for being absent.
 *   7. SAFETY STOP: when more people would be switched off at once than the
 *      percentage allows (and more than three), NONE are, and the plan says so
 *      (`blocked = too_many_leavers`). A directory that suddenly lists nobody
 *      cannot reach this far: DirectoryFetch refuses an empty directory.
 *
 * INPUTS
 *   $directory  DirectoryFetch's list.
 *   $accounts   list of accounts that may matter, each: userID, name, email,
 *               accountOn, membership ('active'|'off'|'none'), erased, merged,
 *               admin (any administrator flag), openOffboarding, openErasure.
 *   $rows       directoryKey => [userID ?int, goneSinceUtc ?int (a timestamp),
 *               switchedOffBySync bool].
 *   $options    provider, createAccounts, creationAllowed, switchOffLeavers,
 *               graceSeconds, nowUtc (timestamp), maxSwitchOffPercent,
 *               confirmLarge (bool, an administrator accepted a large switch-off).
 *
 * OUTPUT
 *   ['actions' => list<action>, 'counts' => array<string,int>, 'blocked' => ?string]
 *   action: kind, key (directoryKey), userID (?int), email, name, reason
 *   (a fixed word, holds only), dueAtUtc (timestamp, waits only).
 *   kinds: create, switch_on, switch_off, record, mark_gone, wait, hold, unchanged.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class DirectorySyncPlan
{
    public const KINDS = ['create', 'switch_on', 'switch_off', 'record', 'mark_gone', 'wait', 'hold', 'unchanged'];

    /** The fixed words a hold carries, with what each says to an administrator. */
    public const HOLD_WORDS = [
        'erased'                        => 'Asked to be erased, so not created again',
        'merged'                        => 'Merged into another account, so not changed',
        'other_organisation'            => 'Has an account that does not belong to this organisation, so not changed',
        'administrator'                 => 'An administrator, so never switched off by the sync',
        'erasure_waiting'               => 'An erasure request is waiting, so not brought back',
        'offboarded'                    => 'Offboarded by an administrator: use Rehire to bring them back',
        'switched_off_by_administrator' => 'Switched off by an administrator, so left off',
        'creation_off'                  => 'New accounts are not being created by this sync',
        'creation_refused'              => 'New accounts by Microsoft or Google are switched off for this portal',
        'kept_on_by_administrator'      => 'Switched back on by an administrator, so left on',
        'leavers_off'                   => 'Switching people off is not turned on',
        'too_many_leavers'              => 'Held: too many people would be switched off at once',
    ];

    /** @return string The one-way fingerprint kept in place of the directory's own identifier. */
    public static function directoryKey(string $provider, string $directoryId): string
    {
        return hash('sha256', $provider . '|' . $directoryId);
    }

    /**
     * @param list<array<string,mixed>> $directory
     * @param list<array<string,mixed>> $accounts
     * @param array<string,array<string,mixed>> $rows
     * @param array<string,mixed> $options
     *
     * @return array{actions:list<array<string,mixed>>,counts:array<string,int>,blocked:?string}
     */
    public static function build(array $directory, array $accounts, array $rows, array $options): array
    {
        $provider = (string) ($options['provider'] ?? '');
        $now      = (int) ($options['nowUtc'] ?? 0);
        $grace    = max(0, (int) ($options['graceSeconds'] ?? 0));
        $create   = ($options['createAccounts'] ?? false) === true;
        $allowed  = ($options['creationAllowed'] ?? false) === true;
        $leavers  = ($options['switchOffLeavers'] ?? false) === true;
        $maxPct   = max(0, min(100, (int) ($options['maxSwitchOffPercent'] ?? 20)));
        $confirm  = ($options['confirmLarge'] ?? false) === true;

        $byId    = [];
        $byEmail = [];
        foreach ($accounts as $account) {
            $byId[(int) $account['userID']] = $account;
            $byEmail[strtolower((string) $account['email'])] = (int) $account['userID'];
        }

        $actions   = [];
        $presentOn = [];   // directoryKey => true for every ACTIVE directory person
        $seenKeys  = [];

        foreach ($directory as $person) {
            $key = self::directoryKey($provider, (string) $person['id']);
            if (isset($seenKeys[$key]) === true) {
                continue; // a directory that lists one person twice
            }
            $seenKeys[$key] = true;
            $row  = $rows[$key] ?? null;
            $base = ['key' => $key, 'email' => (string) $person['email'], 'name' => (string) $person['name'], 'userID' => null];

            if (($person['active'] ?? false) !== true) {
                continue; // handled below with the people who are not listed: a disabled account has left
            }
            $presentOn[$key] = true;

            // 1. Recorded with no account: erased or removed. Never again.
            if ($row !== null && ($row['userID'] ?? null) === null) {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'erased'];
                continue;
            }

            $account = null;
            if ($row !== null) {
                $account = $byId[(int) $row['userID']] ?? null;
                if ($account === null) {
                    $actions[] = $base + ['kind' => 'hold', 'reason' => 'erased'];
                    continue;
                }
            } else {
                $found = $byEmail[strtolower((string) $person['email'])] ?? null;
                if ($found === null && (string) ($person['altEmail'] ?? '') !== '') {
                    $found = $byEmail[strtolower((string) $person['altEmail'])] ?? null;
                }
                $account = $found !== null ? ($byId[$found] ?? null) : null;
            }

            if ($account === null) {
                if ($create === false) {
                    $actions[] = $base + ['kind' => 'hold', 'reason' => 'creation_off'];
                } elseif ($allowed === false) {
                    $actions[] = $base + ['kind' => 'hold', 'reason' => 'creation_refused'];
                } else {
                    $actions[] = $base + ['kind' => 'create'];
                }
                continue;
            }

            $base['userID'] = (int) $account['userID'];
            $base['name']   = (string) ($account['name'] !== '' ? $account['name'] : $person['name']);
            if (($account['erased'] ?? false) === true) {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'erased'];
                continue;
            }
            if (($account['merged'] ?? false) === true) {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'merged'];
                continue;
            }
            if (($account['membership'] ?? 'none') === 'none') {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'other_organisation'];
                continue;
            }

            $isOn = ($account['accountOn'] ?? false) === true && $account['membership'] === 'active';
            if ($isOn === true) {
                $needsRow = $row === null || ($row['goneSinceUtc'] ?? null) !== null || ($row['switchedOffBySync'] ?? false) === true;
                $actions[] = $base + ['kind' => $needsRow ? 'record' : 'unchanged'];
                continue;
            }

            // Switched off. Whose decision was it?
            if (($account['openErasure'] ?? false) === true) {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'erasure_waiting'];
            } elseif (($account['openOffboarding'] ?? false) === true) {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'offboarded'];
            } elseif ($row !== null && ($row['switchedOffBySync'] ?? false) === true) {
                $actions[] = $base + ['kind' => 'switch_on'];
            } else {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'switched_off_by_administrator'];
            }
        }

        // Leavers: managed people (a row with an account) not listed as active.
        $managed = 0;
        $due     = [];
        foreach ($rows as $key => $row) {
            if (($row['userID'] ?? null) === null) {
                continue;
            }
            $managed++;
            if (isset($presentOn[$key]) === true) {
                continue;
            }
            $account = $byId[(int) $row['userID']] ?? null;
            if ($account === null) {
                continue;
            }
            $base = ['key' => (string) $key, 'email' => (string) $account['email'], 'name' => (string) $account['name'], 'userID' => (int) $account['userID']];
            if (($account['erased'] ?? false) === true) {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'erased'];
                continue;
            }
            if (($account['merged'] ?? false) === true) {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'merged'];
                continue;
            }
            if (($account['membership'] ?? 'none') === 'none') {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'other_organisation'];
                continue;
            }
            $isOn = ($account['accountOn'] ?? false) === true && $account['membership'] === 'active';
            if ($isOn === false) {
                continue; // already off: nothing to switch, nothing to say
            }
            // An account this sync switched off that is ON again was switched back on by an administrator:
            // their decision stands, whatever the directory says.
            if (($row['switchedOffBySync'] ?? false) === true) {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'kept_on_by_administrator'];
                continue;
            }
            if ($leavers === false) {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'leavers_off'];
                continue;
            }
            if (($account['admin'] ?? false) === true) {
                $actions[] = $base + ['kind' => 'hold', 'reason' => 'administrator'];
                continue;
            }
            $since = $row['goneSinceUtc'] ?? null;
            if ($since === null) {
                if ($grace === 0) {
                    $due[] = count($actions);
                    $actions[] = $base + ['kind' => 'switch_off'];
                } else {
                    $actions[] = $base + ['kind' => 'mark_gone', 'dueAtUtc' => $now + $grace];
                }
            } elseif ($now - (int) $since >= $grace) {
                $due[] = count($actions);
                $actions[] = $base + ['kind' => 'switch_off'];
            } else {
                $actions[] = $base + ['kind' => 'wait', 'dueAtUtc' => (int) $since + $grace];
            }
        }

        // 7. The safety stop.
        $blocked = null;
        if ($confirm === false && count($due) > 3 && count($due) * 100 > $managed * $maxPct) {
            $blocked = 'too_many_leavers';
            foreach ($due as $index) {
                $actions[$index]['kind']   = 'hold';
                $actions[$index]['reason'] = 'too_many_leavers';
            }
        }

        $counts = array_fill_keys(self::KINDS, 0);
        foreach ($actions as $action) {
            $counts[(string) $action['kind']]++;
        }

        return ['actions' => $actions, 'counts' => $counts, 'blocked' => $blocked];
    }
}
