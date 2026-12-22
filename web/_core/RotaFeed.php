<?php
// Path: web/_core/RotaFeed.php
/**
 * -----------------------------------------------------------------------------
 * RotaFeed — a member's secret calendar link for their own rota duties 🗓️🔑
 * -----------------------------------------------------------------------------
 * THE ONE PLACE a rota calendar link is made, replaced, stopped and resolved
 * (#1263 M19, the owner's decision D-272). A member can add their duties to
 * Google, Apple or Outlook Calendar by pasting an address. The address holds a
 * secret, so anybody who is given it can read that member's duties; that is
 * how every calendar subscription works, and the member can stop it at any time.
 *
 * HOW THE SECRET IS KEPT (copied from Ical::ensureUserToken(), the calendar
 * account feed): 32 random bytes written as 64 hex characters; only the SHA-256
 * fingerprint is stored, so nobody who reads the database (or a backup, or the
 * member's own data copy) can rebuild the link; the link is shown ONCE, in the
 * answer to the request that made it, and never kept in the session or logs.
 * `token` is already in Logger::TOKEN_PARAMETERS, so the address is dropped
 * from the access log.
 *
 * ONE LINK PER PERSON PER ORGANISATION. Making a new one REPLACES the old one in
 * a single statement (unique key on siteID + userID), so the old address stops
 * working at once. Stopping deletes the row.
 *
 * EVERY FETCH RE-CHECKS THE PERSON, because the link outlives their standing:
 * the account must be switched on, not emptied by an erasure
 * (GdprEraser::emptiedAccountSql()), not merged away (AccountMerge::
 * mergedAwaySql()), the organisation must be switched on, and the person must
 * still belong to it (Site::isOwnOrganisation()). Anything else answers the
 * SAME "Invalid link" as a made-up address, so the answer tells a stranger
 * nothing about which of those it was.
 *
 * WHAT IT CANNOT DO: stop a link in the hands of somebody the member gave it
 * to, other than by the member making a new one or stopping it.
 *
 * TIMES. A duty's date is a date on the organisation's own calendar and its
 * start and end are readings on that clock; they are handed to Ical::emit()
 * as text with the organisation's zone beside them and never turned into a
 * moment (#777, so the one morning a year the clocks go forward cannot move a
 * duty). A duty with no start time is an all-day entry.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1263
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class RotaFeed
{
    /** Days of past duties still listed (so a calendar keeps this week's). */
    public const DAYS_BACK = 30;

    /** Days ahead listed. */
    public const DAYS_AHEAD = 365;

    /**
     * Make a new link for this person in this organisation, replacing any
     * earlier one. Returns the plaintext secret (64 hex characters) — the ONLY
     * time it exists outside the person's own calendar program — or '' when it
     * could not be stored.
     */
    public static function make(\mysqli $db, int $siteId, int $userId): string
    {
        if ($siteId <= 0 || $userId <= 0) {
            return '';
        }
        $plain = bin2hex(random_bytes(32));
        $hash  = hash('sha256', $plain);
        try {
            // One statement: the old fingerprint is overwritten, so there is
            // never a moment with two working links.
            $stmt = $db->prepare(
                'INSERT INTO `tblRotaFeedToken` (`siteID`, `userID`, `tokenHash`, `createdAtUtc`) '
                . 'VALUES (?, ?, ?, UTC_TIMESTAMP()) '
                . 'ON DUPLICATE KEY UPDATE `tokenHash` = VALUES(`tokenHash`), `createdAtUtc` = VALUES(`createdAtUtc`)'
            );
            if ($stmt === false) {
                return '';
            }
            $stmt->bind_param('iis', $siteId, $userId, $hash);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            return '';
        }

        return $plain;
    }

    /** Stop the person's link. True when the statement ran (even if there was none). */
    public static function stop(\mysqli $db, int $siteId, int $userId): bool
    {
        try {
            $stmt = $db->prepare('DELETE FROM `tblRotaFeedToken` WHERE `siteID` = ? AND `userID` = ?');
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('ii', $siteId, $userId);
            $stmt->execute();
            $stmt->close();

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Does this person hold a link now? (Never says what it is.) */
    public static function exists(\mysqli $db, int $siteId, int $userId): bool
    {
        try {
            $stmt = $db->prepare('SELECT 1 FROM `tblRotaFeedToken` WHERE `siteID` = ? AND `userID` = ? LIMIT 1');
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('ii', $siteId, $userId);
            $stmt->execute();
            $found = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();

            return $found;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Who does this secret belong to, and may it be used right now?
     *
     * @return array{userID:int, siteID:int}|null null for anything wrong, with no reason given.
     */
    public static function resolve(\mysqli $db, string $plain): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $plain) !== 1) {
            return null;
        }
        $hash = hash('sha256', $plain);
        try {
            $stmt = $db->prepare('SELECT `userID`, `siteID` FROM `tblRotaFeedToken` WHERE `tokenHash` = ? LIMIT 1');
            if ($stmt === false) {
                return null;
            }
            $stmt->bind_param('s', $hash);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row === null) {
                return null;
            }
            $userId = (int) $row['userID'];
            $siteId = (int) $row['siteID'];

            // The account: on, not emptied by an erasure, not merged away; and
            // the organisation switched on.
            $stmt = $db->prepare(
                'SELECT 1 FROM `tblUsers` `u` JOIN `tblSites` `s` ON `s`.`siteID` = ? '
                . 'WHERE `u`.`userID` = ? AND `u`.`isActive` = 1 AND `s`.`isActive` = 1 '
                . 'AND NOT ' . GdprEraser::emptiedAccountSql('u') . ' '
                . 'AND NOT ' . AccountMerge::mergedAwaySql('u') . ' LIMIT 1'
            );
            if ($stmt === false) {
                return null;
            }
            $stmt->bind_param('ii', $siteId, $userId);
            $stmt->execute();
            $standing = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            if ($standing === false) {
                return null;
            }

            // Still a member of that organisation (the one membership test).
            if (Site::isOwnOrganisation($userId, $siteId, $db) === false) {
                return null;
            }

            // The Rota app must be switched ON for the LINK's organisation. The
            // router does not ask for this address (a signed-out request
            // resolves to the default organisation, which may be a different
            // one: AppRegistry::ROUTES_JUDGING_THEIR_OWN_ORGANISATION), so it
            // is asked here, and a refusal is the same "Invalid link" answer.
            if (AppRegistry::isEnabledForSite('rota', $siteId) === false) {
                return null;
            }

            return ['userID' => $userId, 'siteID' => $siteId];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The person's duties in this organisation, in the shape Ical::emit() takes.
     * Only duties assigned to THIS person in THIS organisation.
     *
     * @return list<array<string, mixed>>
     */
    public static function entries(\mysqli $db, int $siteId, int $userId): array
    {
        $today = RotaSwaps::today($siteId);
        $utc   = new \DateTimeZone('UTC');
        $from  = (new \DateTimeImmutable($today, $utc))->modify('-' . self::DAYS_BACK . ' days')->format('Y-m-d');
        $to    = (new \DateTimeImmutable($today, $utc))->modify('+' . self::DAYS_AHEAD . ' days')->format('Y-m-d');
        $zone  = Site::timezone($siteId);

        $entries = [];
        try {
            $stmt = $db->prepare(
                'SELECT `s`.`slotID`, `s`.`slotDate`, `s`.`startTime`, `s`.`endTime`, `r`.`name` AS `roleName` '
                . 'FROM `tblRotaSlot` `s` JOIN `tblRotaRoleType` `r` ON `r`.`roleTypeID` = `s`.`roleTypeID` '
                . 'WHERE `s`.`siteID` = ? AND `s`.`assignedToID` = ? AND `s`.`slotDate` >= ? AND `s`.`slotDate` <= ? '
                . 'ORDER BY `s`.`slotDate`, `s`.`startTime`'
            );
            if ($stmt === false) {
                return [];
            }
            $stmt->bind_param('iiss', $siteId, $userId, $from, $to);
            $stmt->execute();
            $rs = $stmt->get_result();
            while ($r = $rs->fetch_assoc()) {
                $allDay = $r['startTime'] === null;
                $day    = (string) $r['slotDate'];
                $start  = $allDay ? $day : $day . ' ' . substr((string) $r['startTime'], 0, 5) . ':00';
                $end    = '';
                // An end is sent only when it is later than the start on the
                // same clock (compared as text, both are readings); an
                // overnight or missing end is left out rather than guessed.
                if ($allDay === false && $r['endTime'] !== null) {
                    $candidate = $day . ' ' . substr((string) $r['endTime'], 0, 5) . ':00';
                    if (strcmp($candidate, $start) > 0) {
                        $end = $candidate;
                    }
                }
                $entries[] = [
                    'uid'      => 'rotaduty-' . (int) $r['slotID'] . '@portal.webms-intra',
                    'summary'  => 'Duty: ' . (string) $r['roleName'],
                    'startsAt' => $start,
                    'endsAt'   => $allDay ? $day : $end,
                    'allDay'   => $allDay,
                    'timezone' => $zone,
                ];
            }
            $stmt->close();
        } catch (\Throwable $e) {
            return [];
        }

        return $entries;
    }
}
