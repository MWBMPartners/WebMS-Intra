<?php
// Path: _core/PrivacyContact.php
/**
 * -----------------------------------------------------------------------------
 * The contact person named on the Privacy page 🪪 (#1236)
 * -----------------------------------------------------------------------------
 * The Privacy page is public. It may name one contact for privacy questions,
 * chosen on Admin, Settings, Personal data contact and stored in the
 * installation-wide setting `privacy.contactPerson` as one of:
 *
 *   ''                    nobody is named
 *   role:<siteID>:<roleID> whoever holds that Leadership role TODAY, so the
 *                         page follows the role when it changes hands
 *   user:<siteID>:<userID> that member, while they are still a member there
 *   name:<text>           a name somebody typed
 *
 * WHY THE ACCOUNT NUMBER IS STORED AND THE NAME IS NOT. The name is looked up
 * every time the page is drawn, and only for an account that is switched on,
 * has not been erased, has not been merged into another account, and still
 * belongs to the organisation it was chosen from. So an erasure, an
 * offboarding, a merge or somebody leaving takes their name off the public
 * page by itself, with nothing to remember to clear. Anything that cannot be
 * read or does not pass is "nobody named": the page then shows the
 * organisation and the e-mail address only.
 *
 * WHAT THIS CANNOT DO: a TYPED name is words. Nothing ties it to an account,
 * so an erasure cannot find it; the form says so to whoever types one. The
 * same is true of a Leadership entry for somebody with no account, which the
 * Leadership pages already show by name.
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

final class PrivacyContact
{
    /** The setting the choice is kept in (installation-wide, like the two beside it). */
    public const SETTING = 'privacy.contactPerson';

    /**
     * 🔎 Read a stored choice apart. Anything not in one of the four shapes is "nobody".
     *
     * @return array{kind:string, siteID:int, id:int, name:string} kind is '', 'role', 'user' or 'name'
     */
    public static function parse(string $stored): array
    {
        $none = ['kind' => '', 'siteID' => 0, 'id' => 0, 'name' => ''];
        if (preg_match('/^(role|user):([1-9]\d{0,9}):([1-9]\d{0,9})\z/', $stored, $m) === 1) {
            return ['kind' => $m[1], 'siteID' => (int) $m[2], 'id' => (int) $m[3], 'name' => ''];
        }
        if (strncmp($stored, 'name:', 5) === 0) {
            $name = trim(substr($stored, 5));
            if ($name !== '') {
                return ['kind' => 'name', 'siteID' => 0, 'id' => 0, 'name' => $name];
            }
        }

        return $none;
    }

    /**
     * 📣 The words the Privacy page shows for a stored choice, or '' for nobody.
     *    Plain text: the caller escapes it. Never throws; a failed read is ''.
     */
    public static function publicWords(\mysqli $db, string $stored): string
    {
        $choice = self::parse($stored);
        if ($choice['kind'] === 'name') {
            return $choice['name'];
        }
        try {
            if ($choice['kind'] === 'user') {
                return self::memberName($db, $choice['id'], $choice['siteID']);
            }
            if ($choice['kind'] === 'role') {
                $holders = self::roleHolders($db, $choice['id'], $choice['siteID']);
                if ($holders === []) {
                    return '';
                }
                $names = array_column($holders, 'name');
                $last  = array_pop($names);
                $list  = $names === [] ? $last : implode(', ', $names) . ' and ' . $last;

                return $list . ' (' . $holders[0]['role'] . ')';
            }
        } catch (\Throwable $e) {
            return '';
        }

        return '';
    }

    /**
     * 👤 One member's name, or '' unless the account is switched on, not
     *    erased, not merged away and still belongs to the organisation.
     */
    public static function memberName(\mysqli $db, int $userID, int $siteID): string
    {
        $stmt = $db->prepare(
            'SELECT `u`.`fullName` FROM `tblUsers` `u` '
            . 'WHERE `u`.`userID` = ? AND `u`.`isActive` = 1 '
            . 'AND NOT ' . GdprEraser::emptiedAccountSql('u') . ' '
            . 'AND NOT ' . AccountMerge::mergedAwaySql('u') . ' '
            // Asked here as well as of Site below, so that a membership switched
            // off takes the name down on a one-organisation portal too.
            . 'AND NOT EXISTS (SELECT 1 FROM `tblUserSites` `us` WHERE `us`.`userID` = `u`.`userID` '
            . 'AND `us`.`siteID` = ? AND `us`.`isActive` = 0) LIMIT 1'
        );
        if ($stmt === false) {
            return '';
        }
        $stmt->bind_param('ii', $userID, $siteID);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null || Site::isOwnOrganisation($userID, $siteID, $db) === false) {
            return '';
        }

        return trim((string) $row['fullName']);
    }

    /**
     * 🎖️ Who holds a Leadership role today. A holder with an account passes the
     *    same tests as a chosen member; a holder with no account is shown by
     *    the name typed on the Leadership page. A role that is switched off,
     *    belongs to another organisation or is vacant gives [].
     *
     * @return list<array{name:string, role:string, email:string}>
     */
    public static function roleHolders(\mysqli $db, int $roleID, int $siteID): array
    {
        // "Today" is the portal's date, the same reading the Leadership page uses.
        $today = date('Y-m-d');
        $stmt  = $db->prepare(
            'SELECT `r`.`roleName`, `a`.`userID`, `a`.`personName`, `a`.`personEmail`, `u`.`emailAddress` '
            . 'FROM `tblLeadershipAssignments` `a` '
            . 'JOIN `tblLeadershipRoles` `r` ON `r`.`roleID` = `a`.`roleID` AND `r`.`siteID` = `a`.`siteID` AND `r`.`isActive` = 1 '
            . 'LEFT JOIN `tblUsers` `u` ON `u`.`userID` = `a`.`userID` '
            . 'WHERE `a`.`roleID` = ? AND `a`.`siteID` = ? AND `a`.`isActive` = 1 '
            . 'AND (`a`.`startDate` IS NULL OR `a`.`startDate` <= ?) '
            . 'AND (`a`.`endDate` IS NULL OR `a`.`endDate` >= ?) '
            . 'ORDER BY `a`.`assignmentID` ASC'
        );
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('iiss', $roleID, $siteID, $today, $today);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $holders = [];
        foreach ($rows as $row) {
            if ($row['userID'] !== null) {
                $name  = self::memberName($db, (int) $row['userID'], $siteID);
                $email = (string) ($row['emailAddress'] ?? '');
            } else {
                $name  = trim((string) ($row['personName'] ?? ''));
                $email = (string) ($row['personEmail'] ?? '');
                if ($name === GdprEraser::TOMBSTONE_NAME) {
                    $name = '';
                }
            }
            if ($name !== '') {
                $holders[] = ['name' => $name, 'role' => (string) $row['roleName'], 'email' => $email];
            }
        }

        return $holders;
    }

    /**
     * 📋 What the form offers for one organisation: its Leadership roles (with
     *    who holds each today) and its members. E-mail addresses are only ever
     *    offered as a suggestion for the box; nothing here is published.
     *
     * @return array{roles: list<array{id:int, label:string, email:string}>, users: list<array{id:int, label:string, email:string}>}
     */
    public static function choicesFor(\mysqli $db, int $siteID): array
    {
        $roles = [];
        $stmt  = $db->prepare('SELECT `roleID`, `roleName` FROM `tblLeadershipRoles` WHERE `siteID` = ? AND `isActive` = 1 ORDER BY `sortOrder`, `roleName`');
        $stmt->bind_param('i', $siteID);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as $row) {
            $holders = self::roleHolders($db, (int) $row['roleID'], $siteID);
            $names   = array_column($holders, 'name');
            $roles[] = [
                'id'    => (int) $row['roleID'],
                'label' => (string) $row['roleName'] . ($names === [] ? ' (nobody at present)' : ' (at present: ' . implode(', ', $names) . ')'),
                'email' => (string) ($holders[0]['email'] ?? ''),
            ];
        }

        $users  = [];
        $emails = [];
        $stmt   = $db->prepare('SELECT `userID`, `emailAddress` FROM `tblUsers` WHERE `isActive` = 1');
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $emails[(int) $row['userID']] = (string) $row['emailAddress'];
        }
        $stmt->close();
        foreach (Site::membersForPicker($siteID, $db) as $member) {
            if (self::memberName($db, $member['userID'], $siteID) === '') {
                continue;
            }
            $users[] = [
                'id'    => $member['userID'],
                'label' => $member['fullName'],
                'email' => $emails[$member['userID']] ?? '',
            ];
        }

        return ['roles' => $roles, 'users' => $users];
    }
}
