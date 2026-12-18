<?php
// Path: web/_core/SsoGroupGate.php
/**
 * -----------------------------------------------------------------------------
 * "Only people in these Microsoft groups may sign in" 🚪
 * -----------------------------------------------------------------------------
 * A Microsoft 365 directory holds more than people who should use the portal:
 * shared mailboxes, service accounts, staff of other departments. Without
 * this, anyone in the directory whose e-mail address matches an account (or,
 * where new accounts are allowed, anyone at all) can sign in with Microsoft.
 * This is the ONE place that decides, at the Microsoft sign-in, whether the
 * person is on the organisation's list.
 *
 * HOW IT WORKS. Per organisation, an administrator lists directory groups
 * (their object IDs, read the same way `SsoGroupRoles` reads them) and
 * switches the list on. From then on a Microsoft sign-in is accepted only if
 * the verified ID token says the person is in at least one listed group.
 * `Auth::callbackMS365()` asks `decide()` straight after the token is
 * verified and BEFORE any account is looked up, created, linked or signed in,
 * so a refused person leaves no trace on any account.
 *
 * THE OPPOSITE OF THE ROLE RULES, ON PURPOSE: it FAILS CLOSED. Giving roles
 * from groups changes nothing when the groups are unknown (a missing list must
 * never take access away). This is an access gate, so when it is switched on
 * and the answer cannot be read — no groups claim, more than 200 groups
 * (Microsoft sends a pointer instead of the list), an unreadable list, a
 * different tenant, an empty list, a database fault — the person is REFUSED,
 * with the same words as for a person who is simply not in a group, so the
 * sign-in page reveals nothing more. The cost, stated: somebody in no groups
 * at all, for whom Entra may omit the claim, is refused, which is the right
 * answer. The administrator's log says which of the reasons it was (a code,
 * numbers only).
 *
 * WHAT IT DOES NOT COVER, and the page says so:
 *   - Google. Google's sign-in carries no groups. For Google, switch off
 *     "new accounts by sign-in" and invite only the people wanted.
 *   - A person already signed in. It judges a sign-in, not a session.
 *   - Local passwords and passkeys. Only the Microsoft route is judged; an
 *     administrator who locks Microsoft sign-in down still has the others.
 *
 * LOCK-OUT GUARDS: it cannot be switched on with an empty list, and the last
 * group cannot be removed while it is on (both refused, under a lock on the
 * organisation's row so two administrators cannot undo each other).
 *
 * The settings editor refuses the switch: `SsoGroupRoles::lockedInGeneralEditor()`
 * is the ONE method that names it (the settings pages ask only that one).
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

final class SsoGroupGate
{
    public const SETTING_ENABLED = 'auth.sso.groupGate.enabled';
    public const PROVIDER_MS365  = 'ms365';
    public const MAX_GROUPS      = 200;

    public const REASON_OFF            = 'off';
    public const REASON_MEMBER         = 'member';
    public const REASON_NOT_MEMBER     = 'not_member';
    public const REASON_NO_INFORMATION = 'no_information';
    public const REASON_EMPTY_LIST     = 'empty_list';
    public const REASON_UNREADABLE     = 'unreadable';

    /** What each answer means, for the administrator (never shown to the person refused). */
    public const REASON_WORDS = [
        self::REASON_OFF            => 'The list is switched off, so anybody the directory lets through is accepted.',
        self::REASON_MEMBER         => 'You are in at least one of the listed groups, so you would be let in.',
        self::REASON_NOT_MEMBER     => 'You are in none of the listed groups, so you would be refused.',
        self::REASON_NO_INFORMATION => 'Microsoft did not send a usable list of your groups (see the line above), so you would be refused. With the list switched on, no list means no entry.',
        self::REASON_EMPTY_LIST     => 'The list is on but holds no groups, so everybody would be refused.',
        self::REASON_UNREADABLE     => 'The portal could not read the list, so you would be refused.',
    ];

    /** What the general settings editor says when it refuses the switch. */
    public const LOCKED_MESSAGE = 'The sign-in group list is changed at Admin, Integrations, Who may sign in with Microsoft, '
        . 'which checks it cannot lock everybody out and records it. Nothing was changed.';

    /**
     * The listed groups of one organisation. Throws when it cannot read.
     *
     * @return list<array{allowID:int, groupKey:string, groupLabel:string}>
     */
    public static function allowedFor(mysqli $db, int $siteId): array
    {
        $stmt = $db->prepare('SELECT `allowID`, `groupKey`, COALESCE(`groupLabel`, \'\') FROM `tblSsoGroupAllow` WHERE `siteID` = ? AND `provider` = ? ORDER BY `allowID`');
        $provider = self::PROVIDER_MS365;
        $stmt->bind_param('is', $siteId, $provider);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while (($row = $res->fetch_row()) !== null) {
            $out[] = ['allowID' => (int) $row[0], 'groupKey' => (string) $row[1], 'groupLabel' => (string) $row[2]];
        }
        $stmt->close();

        return $out;
    }

    /**
     * May this verified Microsoft sign-in go on, for this organisation?
     * Never throws: anything it cannot read is a refusal.
     *
     * @param array<string,mixed> $payload The verified ID token's claims.
     *
     * @return array{allowed:bool, reason:string, claimState:string, siteID:int}
     */
    public static function decide(mysqli $db, int $siteId, array $payload, string $configuredTenant): array
    {
        try {
            if (self::settingIsOn($db, $siteId) === false) {
                return ['allowed' => true, 'reason' => self::REASON_OFF, 'claimState' => '', 'siteID' => $siteId];
            }
            $listed = [];
            foreach (self::allowedFor($db, $siteId) as $row) {
                $listed[$row['groupKey']] = true;
            }
            if ($listed === []) {
                return ['allowed' => false, 'reason' => self::REASON_EMPTY_LIST, 'claimState' => '', 'siteID' => $siteId];
            }
            $claim = self::readClaim($payload, $configuredTenant);
            if ($claim['state'] !== 'groups') {
                return ['allowed' => false, 'reason' => self::REASON_NO_INFORMATION, 'claimState' => $claim['state'], 'siteID' => $siteId];
            }
            foreach ($claim['groups'] as $group) {
                if (isset($listed[$group]) === true) {
                    return ['allowed' => true, 'reason' => self::REASON_MEMBER, 'claimState' => $claim['state'], 'siteID' => $siteId];
                }
            }

            return ['allowed' => false, 'reason' => self::REASON_NOT_MEMBER, 'claimState' => $claim['state'], 'siteID' => $siteId];
        } catch (\Throwable $e) {
            error_log('[WebMS-Intra] SsoGroupGate: could not decide for organisation ' . $siteId . ': ' . get_class($e));

            return ['allowed' => false, 'reason' => self::REASON_UNREADABLE, 'claimState' => '', 'siteID' => $siteId];
        }
    }

    /**
     * The sign-in as a whole. A Microsoft sign-in is not for one organisation: it
     * arrives signed out, where the portal can only say which organisation the
     * ADDRESS belongs to (organisation 1 on a several-organisations portal), and
     * afterwards the person works in every organisation they belong to. So it is
     * judged against every organisation the identified account is an active
     * member of (and the address's organisation only when no account is found,
     * or it has no membership), and refused if ANY of them has its list on and
     * says no. Only organisations with the list on can refuse.
     *
     * @param array<string,mixed> $payload
     *
     * @return array{allowed:bool, reason:string, claimState:string, siteID:int}
     */
    public static function decideForSignIn(mysqli $db, int $addressSiteId, int $candidateUserId, array $payload, string $configuredTenant): array
    {
        $sites = [];
        if ($candidateUserId > 0) {
            try {
                $stmt = $db->prepare(
                    'SELECT DISTINCT us.`siteID` FROM `tblUserSites` us JOIN `tblSites` s ON s.`siteID` = us.`siteID` '
                    . 'WHERE us.`userID` = ? AND us.`isActive` = 1 AND s.`isActive` = 1'
                );
                $stmt->bind_param('i', $candidateUserId);
                $stmt->execute();
                $res = $stmt->get_result();
                while (($row = $res->fetch_row()) !== null) {
                    $sites[(int) $row[0]] = true;
                }
                $stmt->close();
            } catch (\Throwable $e) {
                error_log('[WebMS-Intra] SsoGroupGate: could not read the account\'s organisations: ' . get_class($e));

                return ['allowed' => false, 'reason' => self::REASON_UNREADABLE, 'claimState' => '', 'siteID' => $addressSiteId];
            }
        }
        // 🏢 WHICH organisations. An existing account is judged by the organisations IT belongs to,
        //    and by no other: on a several-organisations portal a signed-out request carries
        //    organisation 1 as the address's, and one organisation's list must never lock out
        //    members who belong to somebody else. Only when no account is found (a newcomer, who
        //    is created in the address's organisation) or the account has no active membership
        //    does the address's organisation decide. Global administrators are judged by the
        //    memberships they hold, not by every organisation they can open: one organisation's
        //    list must not lock the installation's administrator out (proposed rule, see DEV_NOTES).
        if ($sites === []) {
            $sites[$addressSiteId] = true;
        }
        $first  = null;
        $member = null;
        foreach (array_keys($sites) as $siteId) {
            $verdict = self::decide($db, (int) $siteId, $payload, $configuredTenant);
            if ($verdict['allowed'] !== true) {
                return $verdict;
            }
            $first ??= $verdict;
            if ($verdict['reason'] === self::REASON_MEMBER) {
                $member ??= $verdict;   // the most telling "yes" for the test sign-in's words
            }
        }

        return $member ?? $first ?? ['allowed' => true, 'reason' => self::REASON_OFF, 'claimState' => '', 'siteID' => $addressSiteId];
    }

    /**
     * Write down a refusal: numbers and fixed words only, never the person,
     * the address or a group (nobody is identified at this point anyway).
     *
     * @param array{allowed:bool, reason:string, claimState:string, siteID:int} $verdict
     */
    public static function recordRefusal(array $verdict): void
    {
        try {
            Logger::activity(
                'SsoGroupGateRefused',
                // No organisation number: the refusing organisation may not be the one whose log this
                // lands in (a sign-in is judged in every organisation the account belongs to).
                'A Microsoft sign-in was refused by a sign-in group list: ' . $verdict['reason']
                . ($verdict['claimState'] !== '' ? ' (' . $verdict['claimState'] . ')' : ''),
                null
            );
        } catch (\Throwable $e) {
        }
    }

    /**
     * @return array{ok:bool, why:string}
     */
    public static function addGroup(mysqli $db, int $siteId, string $groupKey, string $label, int $actorId): array
    {
        $key = SsoGroupRoles::normaliseGroupId($groupKey);
        if ($key === '') {
            return ['ok' => false, 'why' => 'That is not a group ID. It looks like 0a1b2c3d-4e5f-6789-abcd-ef0123456789 (the "Object ID" in Microsoft Entra). Nothing was saved.'];
        }
        $label = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $label) ?? ''), 0, 100);

        $db->begin_transaction();
        try {
            self::lockOrganisation($db, $siteId);
            $count = self::count($db, $siteId);
            if ($count >= self::MAX_GROUPS) {
                $db->rollback();

                return ['ok' => false, 'why' => 'The list already holds ' . self::MAX_GROUPS . ' groups, which is the most it can hold. Nothing was saved.'];
            }
            $provider = self::PROVIDER_MS365;
            $stmt = $db->prepare('INSERT INTO `tblSsoGroupAllow` (`siteID`, `provider`, `groupKey`, `groupLabel`, `createdByID`) VALUES (?, ?, ?, ?, NULLIF(?, 0))');
            $stmt->bind_param('isssi', $siteId, $provider, $key, $label, $actorId);
            $stmt->execute();
            $stmt->close();
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
            }
            if ($e instanceof \mysqli_sql_exception && (int) $e->getCode() === 1062) {
                return ['ok' => false, 'why' => 'That group is already on the list. Nothing was saved.'];
            }
            error_log('[WebMS-Intra] SsoGroupGate::addGroup failed: ' . get_class($e));

            return ['ok' => false, 'why' => 'The group could not be saved. Nothing was changed.'];
        }
        Logger::activity('SsoGroupGateGroupAdded', 'A group was added to the sign-in group list in organisation #' . $siteId, $actorId);

        return ['ok' => true, 'why' => ''];
    }

    /**
     * The last group cannot go while the list is on: that would lock everybody out.
     *
     * @return array{ok:bool, why:string}
     */
    public static function removeGroup(mysqli $db, int $siteId, int $allowId, int $actorId): array
    {
        $db->begin_transaction();
        try {
            self::lockOrganisation($db, $siteId);
            if (self::settingIsOn($db, $siteId) === true && self::count($db, $siteId) <= 1) {
                $db->rollback();

                return ['ok' => false, 'why' => 'This is the last group on the list, and the list is switched on, so removing it would refuse everybody. Switch the list off first. Nothing was changed.'];
            }
            $stmt = $db->prepare('DELETE FROM `tblSsoGroupAllow` WHERE `allowID` = ? AND `siteID` = ?');
            $stmt->bind_param('ii', $allowId, $siteId);
            $stmt->execute();
            $gone = $stmt->affected_rows;
            $stmt->close();
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
            }
            error_log('[WebMS-Intra] SsoGroupGate::removeGroup failed: ' . get_class($e));

            return ['ok' => false, 'why' => 'The group could not be removed. Nothing was changed.'];
        }
        if ($gone < 1) {
            return ['ok' => false, 'why' => 'That group is not on this organisation\'s list. Nothing was changed.'];
        }
        Logger::activity('SsoGroupGateGroupRemoved', 'A group was removed from the sign-in group list in organisation #' . $siteId, $actorId);

        return ['ok' => true, 'why' => ''];
    }

    /**
     * @return array{ok:bool, why:string}
     */
    public static function setEnabled(mysqli $db, int $siteId, bool $on, int $actorId): array
    {
        $db->begin_transaction();
        try {
            self::lockOrganisation($db, $siteId);
            if ($on === true && self::count($db, $siteId) < 1) {
                $db->rollback();

                return ['ok' => false, 'why' => 'Add at least one group first. With the list on and no groups on it, nobody could sign in with Microsoft. Nothing was changed.'];
            }
            self::setSetting($db, $siteId, $on);
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
            }
            error_log('[WebMS-Intra] SsoGroupGate::setEnabled failed: ' . get_class($e));

            return ['ok' => false, 'why' => 'The change could not be saved. Nothing was changed.'];
        }
        Logger::activity(
            'SsoGroupGateSwitched',
            $on === true ? 'The sign-in group list was switched on in organisation #' . $siteId : 'The sign-in group list was switched off in organisation #' . $siteId,
            $actorId
        );

        return ['ok' => true, 'why' => ''];
    }

    /**
     * What the verified token says, read for an ACCESS decision (stricter than the role code's
     * reading): the tenant must be one configured directory (a GUID, never "common") and match the
     * token's `tid`; a missing, over-200, names-only or malformed group list is NOT a list.
     *
     * @param array<string,mixed> $payload
     *
     * @return array{state:string, groups:list<string>}   state 'groups' or why not
     */
    private static function readClaim(array $payload, string $configuredTenant): array
    {
        $tenant = SsoGroupRoles::normaliseGroupId($configuredTenant);
        $tid    = isset($payload['tid']) === true && is_string($payload['tid']) === true ? strtolower($payload['tid']) : '';
        if ($tenant === '' || $tid === '' || hash_equals($tenant, $tid) === false) {
            return ['state' => 'untrusted_tenant', 'groups' => []];
        }
        $names = $payload['_claim_names'] ?? null;
        if ((is_array($names) === true && array_key_exists('groups', $names) === true)
            || (isset($payload['hasgroups']) === true && $payload['hasgroups'] !== false)
        ) {
            // Over 200 groups: Microsoft sends a pointer, and a list beside it is not the whole list.
            return ['state' => 'overage', 'groups' => []];
        }
        $claims = SsoGroupRoles::groupsFromClaims($payload);
        if ($claims['status'] !== SsoGroupRoles::CLAIM_OK) {
            return ['state' => $claims['status'], 'groups' => []];
        }
        // A list holding anything that is not a group id is not trusted either.
        $raw = $payload['groups'] ?? null;
        if (is_array($raw) === true && count($raw) !== count($claims['groups'])) {
            $unique = [];
            foreach ($raw as $one) {
                if (is_string($one) === false || SsoGroupRoles::normaliseGroupId($one) === '') {
                    return ['state' => 'malformed', 'groups' => []];
                }
                $unique[SsoGroupRoles::normaliseGroupId($one)] = true;
            }
        }

        return ['state' => 'groups', 'groups' => $claims['groups']];
    }

    /** Is the list switched on for this organisation? (Its OWN row exactly '1'; anything else is off.) */
    public static function isOn(mysqli $db, int $siteId): bool
    {
        return self::settingIsOn($db, $siteId);
    }

    /** Is this organisation's OWN row for the switch exactly '1'? Missing or anything else = off. */
    private static function settingIsOn(mysqli $db, int $siteId): bool
    {
        $key  = self::SETTING_ENABLED;
        $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ? LIMIT 1');
        $stmt->bind_param('si', $key, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();

        return $row !== null && trim((string) $row[0]) === '1';
    }

    private static function setSetting(mysqli $db, int $siteId, bool $on): void
    {
        $key   = self::SETTING_ENABLED;
        $value = $on === true ? '1' : '0';
        $stmt  = $db->prepare(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, \'0\', 0) '
            . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
        );
        $stmt->bind_param('iss', $siteId, $key, $value);
        $stmt->execute();
        $stmt->close();
    }

    /** One administrator at a time per organisation, so "last group" and "switch on" cannot undo each other. */
    private static function lockOrganisation(mysqli $db, int $siteId): void
    {
        $stmt = $db->prepare('SELECT `siteID` FROM `tblSites` WHERE `siteID` = ? FOR UPDATE');
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $stmt->get_result();
        $stmt->close();
    }

    private static function count(mysqli $db, int $siteId): int
    {
        $provider = self::PROVIDER_MS365;
        $stmt = $db->prepare('SELECT COUNT(*) FROM `tblSsoGroupAllow` WHERE `siteID` = ? AND `provider` = ?');
        $stmt->bind_param('is', $siteId, $provider);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();

        return (int) ($row[0] ?? 0);
    }
}
