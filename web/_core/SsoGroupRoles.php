<?php
// Path: web/_core/SsoGroupRoles.php
/**
 * -----------------------------------------------------------------------------
 * Roles from Microsoft sign-in groups 🔑👥
 * -----------------------------------------------------------------------------
 * The ONE place that decides what a person's Microsoft groups mean for their
 * roles in this portal. An administrator writes a list ("members of THIS Entra
 * group get THAT role", per organisation, on Admin, Integrations, Sign-in
 * groups), and every Microsoft sign-in then lines the person's roles up with it.
 *
 * WHERE THE GROUPS COME FROM. Microsoft can put the ids of a person's groups
 * into the sign-in token (the `groups` claim). It does so only when the app's
 * registration asks it to (`groupMembershipClaims`). Groups of a company's own
 * on-premises Active Directory reach the portal only after Entra Connect has
 * copied them into Entra; the portal never talks to Active Directory itself.
 * A person who is in too many groups (more than about 200) gets, instead of the
 * list, a marker saying "too many to list" (`_claim_names`): this class then
 * changes NOTHING for that person and says so, rather than reading a missing
 * list as "no groups" and taking their roles away.
 *
 * WHAT IT WILL NEVER DO (the rules the owner set, and why each exists):
 *   * It never touches a role an administrator gave by hand. Every holding it
 *     hands out is written down in `tblSsoGroupRoleGrant` (state 'applied'),
 *     and it removes only a holding it wrote down itself.
 *     LIMIT, said plainly: if an administrator ALSO hands out, by hand, a role
 *     the sign-in already gave, the portal cannot tell the two apart (one
 *     person holds a role once) and a later group change removes it.
 *   * It never gives a role that is not for handing out automatically:
 *     any role that opens "Set up the public website" (D-093: only a global
 *     administrator may hand that out), any role that opens something a
 *     global administrator is deliberately kept out of (the erasure
 *     review), merging accounts, and `data_controller`. "Global
 *     administrator" is not a role at all and cannot be reached from here.
 *     Asked again at EVERY sign-in, on the facts of that moment, so a role
 *     that later starts opening one of those is taken away, not kept.
 *   * It is OFF unless an organisation's administrator turns it on, and it can
 *     be put in "preview", where it writes down what it WOULD do and does
 *     nothing.
 *   * It never throws into a sign-in. A failure leaves the roles as they were.
 *
 * GOOGLE (D-260). Google's sign-in token has no group list, so when somebody
 * signs in with Google the portal asks Google's directory, with the service
 * account an administrator set up (`GoogleDirectory`), for the groups that
 * person is a direct member of, and then does exactly what it does for
 * Microsoft: the same rules, the same refusals, the same notes. Google has its
 * own mode (`auth.ssoGroups.google.mode`) and its own rules (provider
 * 'google', the group's e-mail address as its reference). If Google cannot be
 * asked, or does not know the person, NOTHING is changed for them, for the
 * same reason as Microsoft's "too many groups": a missing answer must never
 * read as "in no group".
 *
 * WHAT IT CANNOT DO. It sees the groups only at the moment somebody signs in,
 * so a change in Entra or Google reaches the portal at that person's next
 * sign-in, not at once. If the same role is given by BOTH a Microsoft group
 * and a Google group, the note of who gave it belongs to whichever sign-in
 * gave it first, so losing that one group takes the role away until the
 * person next signs in with the other provider.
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

final class SsoGroupRoles
{
    /** Microsoft: the groups arrive inside the sign-in token itself. */
    public const PROVIDER_MS = 'ms365';

    /**
     * Google: the sign-in token carries no groups, so they are read from
     * Google's directory with the service account (`GoogleDirectory`, D-260).
     */
    public const PROVIDER_GOOGLE = 'google';

    /** Google's own mode, separate from Microsoft's: an organisation may use one, the other or both. */
    public const KEY_MODE_GOOGLE = 'auth.ssoGroups.google.mode';

    /** The two settings, each read from the organisation's OWN row only. */
    public const KEY_MODE   = 'auth.ssoGroups.mode';

    /**
     * The installation's own say (D-263): 'false' means NO organisation here may
     * use sign-in groups, whatever its own mode says. Installation-wide row only,
     * written only by a global administrator on the Sign-in groups page. A
     * missing row means allowed (that is how the feature has always shipped);
     * a layer that cannot be read counts as NOT allowed, the safer direction
     * (roles already given stay as they are; nothing new is handed out).
     */
    public const KEY_ALLOWED = 'auth.ssoGroups.installationAllowed';
    public const KEY_ABSENT = 'auth.ssoGroups.absentMeansNone';

    public const MODE_OFF     = 'off';
    public const MODE_PREVIEW = 'preview';
    public const MODE_ON      = 'on';

    /** What a sign-in token said about groups. */
    public const CLAIM_OK      = 'ok';
    public const CLAIM_OVERAGE = 'overage';
    public const CLAIM_ABSENT  = 'absent';
    /** The token's group list is not empty but holds names, not group ids (the app is set to send names). */
    public const CLAIM_NAMES   = 'names';

    /** The most mappings an organisation may keep (a page nobody can read is not a feature). */
    public const MAX_MAPPINGS = 200;

    /** The most group ids read from one token. */
    public const MAX_GROUPS_READ = 1000;

    /**
     * Roles that are never handed out automatically, whatever the capability
     * mapping says today: `data_controller` answers for personal data (#724).
     */
    public const NEVER_AUTOMATIC_KEYS = ['data_controller'];

    // =========================================================================
    // 🧩 Pure parts (no database, no session)
    // =========================================================================

    /**
     * A group id as the portal keeps it: a lower-case GUID, or '' when what
     * was typed is not one. Microsoft's group ids are GUIDs; a name is not an
     * id and must never be matched in its place.
     */
    public static function normaliseGroupId(string $typed): string
    {
        $t = strtolower(trim($typed));
        // Entra shows ids without braces; some tools paste them with braces.
        $t = trim($t, '{}');
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $t) !== 1) {
            return '';
        }

        return $t;
    }

    /**
     * What Microsoft's verified sign-in token says about the person's groups.
     *
     * @param array<string,mixed> $payload The verified token's claims.
     *
     * @return array{status:string, groups:list<string>}
     *   status 'ok'      the token carried a group list (it may be empty);
     *   status 'overage' the person is in too many groups for the token to
     *                    list them, so the list is NOT known;
     *   status 'absent'  the token said nothing about groups (the app is not
     *                    asked to send them, or the person is in none);
     *   status 'names'   the token listed groups but none parses as a group id
     *                    (names or DOMAIN\\name were sent): the real list is
     *                    NOT known, so, like an overage, nothing may change.
     */
    public static function groupsFromClaims(array $payload): array
    {
        $claimNames = $payload['_claim_names'] ?? null;
        $overage    = false;
        if (is_array($claimNames) === true && array_key_exists('groups', $claimNames) === true) {
            $overage = true;
        }
        // The newer token form carries a plain marker instead.
        if (($payload['hasgroups'] ?? false) === true || ($payload['hasgroups'] ?? '') === 'true') {
            $overage = true;
        }

        $raw = $payload['groups'] ?? null;
        if (is_array($raw) === true) {
            $ids = [];
            foreach ($raw as $one) {
                if (is_string($one) === false) {
                    continue;
                }
                $id = self::normaliseGroupId($one);
                if ($id !== '') {
                    $ids[$id] = true;
                }
                if (count($ids) >= self::MAX_GROUPS_READ) {
                    break;
                }
            }

            // 🧱 A non-empty list where NOTHING parses as a group id is not "in no group":
            //    it is an app set to send names. Acting on it would strip every role the portal gave.
            if (count($ids) === 0 && count($raw) > 0) {
                return ['status' => self::CLAIM_NAMES, 'groups' => []];
            }

            return ['status' => self::CLAIM_OK, 'groups' => array_keys($ids)];
        }
        if ($overage === true) {
            return ['status' => self::CLAIM_OVERAGE, 'groups' => []];
        }

        return ['status' => self::CLAIM_ABSENT, 'groups' => []];
    }

    /**
     * The groups to act on, or null when nothing may be changed for this
     * person from this token.
     *
     * An overage token never lets anything change. An absent list changes
     * nothing UNLESS the administrator has said "this app sends groups, so a
     * token with none means the person is in none" (Microsoft leaves the claim
     * out entirely for a person in no group, so without that statement the
     * portal cannot tell "in none" from "the app was never set up to send them",
     * and guessing the second as the first would strip every person's roles).
     *
     * @param array{status:string, groups:list<string>} $claims
     *
     * @return list<string>|null
     */
    public static function groupsToActOn(array $claims, bool $absentMeansNone): ?array
    {
        if ($claims['status'] === self::CLAIM_OK) {
            return $claims['groups'];
        }
        if ($claims['status'] === self::CLAIM_ABSENT && $absentMeansNone === true) {
            return [];
        }

        return null;
    }

    /**
     * Is this role one an automatic hand-out may never give? Pure: the caller
     * supplies the keys of every role that today opens something reserved.
     *
     * @param list<string> $reservedKeys Role keys that open a reserved permission now.
     */
    public static function roleIsRefused(string $roleKey, array $reservedKeys): bool
    {
        $k = Roles::normaliseKey($roleKey);
        if ($k === '') {
            return true;
        }
        if (in_array($k, self::NEVER_AUTOMATIC_KEYS, true) === true) {
            return true;
        }
        foreach ($reservedKeys as $r) {
            if (Roles::normaliseKey((string) $r) === $k) {
                return true;
            }
        }

        return false;
    }

    /**
     * Work out what to do, from facts only.
     *
     * @param list<array{groupRef:string, roleKey:string}> $mappings   What the administrator wrote.
     * @param list<string> $presentGroups The person's groups now (lower-case ids).
     * @param list<string> $heldKeys      Role keys the person holds now (any way they got them).
     * @param list<string> $appliedKeys   Role keys the portal itself handed out earlier (its own record).
     * @param list<string> $reservedKeys  Role keys that are never handed out automatically.
     *
     * @return array{grant:list<string>, remove:list<string>, untag:list<string>, refused:list<string>}
     *   grant   keys to give (wanted, not held);
     *   remove  keys to take away: the portal gave them, held now, no longer wanted;
     *   untag   keys the portal gave but that are no longer held (forget its note);
     *   refused keys a mapping names but that may not be handed out (never given).
     */
    public static function plan(array $mappings, array $presentGroups, array $heldKeys, array $appliedKeys, array $reservedKeys): array
    {
        $present = [];
        foreach ($presentGroups as $g) {
            $present[strtolower((string) $g)] = true;
        }
        $held = [];
        foreach ($heldKeys as $k) {
            $held[Roles::normaliseKey((string) $k)] = true;
        }
        $applied = [];
        foreach ($appliedKeys as $k) {
            $applied[Roles::normaliseKey((string) $k)] = true;
        }

        $wanted  = [];
        $refused = [];
        foreach ($mappings as $m) {
            $ref = strtolower((string) ($m['groupRef'] ?? ''));
            $key = Roles::normaliseKey((string) ($m['roleKey'] ?? ''));
            if ($ref === '' || $key === '' || isset($present[$ref]) === false) {
                continue;
            }
            if (self::roleIsRefused($key, $reservedKeys) === true) {
                $refused[$key] = true;
                continue;
            }
            $wanted[$key] = true;
        }

        $grant = [];
        foreach (array_keys($wanted) as $key) {
            if (isset($held[$key]) === false) {
                $grant[] = $key;
            }
        }
        $remove = [];
        $untag  = [];
        foreach (array_keys($applied) as $key) {
            if (isset($wanted[$key]) === true) {
                // Still wanted. If an administrator took it away by hand it is in
                // $grant above and is given again (the mapping is the rule).
                continue;
            }
            if (isset($held[$key]) === true) {
                $remove[] = $key;
            } else {
                $untag[] = $key;
            }
        }
        sort($grant);
        sort($remove);
        sort($untag);
        $refusedList = array_keys($refused);
        sort($refusedList);

        return ['grant' => $grant, 'remove' => $remove, 'untag' => $untag, 'refused' => $refusedList];
    }

    // =========================================================================
    // 🗄️ Settings
    // =========================================================================

    /**
     * An organisation's OWN value of one of the two settings: its own row only,
     * never the installation's (turning this on is each organisation's own
     * decision; a missing row means off).
     */
    public static function ownSetting(mysqli $db, int $siteId, string $key): ?string
    {
        $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `siteID` = ? AND `settingKey` = ? LIMIT 1');
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('is', $siteId, $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : (string) $row['settingValue'];
    }

    /** What the general settings editor says when it refuses one of the two sign-in group settings. */
    public const LOCKED_MESSAGE = 'Sign-in groups are set at Admin, Integrations, Sign-in groups. Nothing was changed.';

    /**
     * Must the general settings editor refuse this key? The two sign-in group
     * settings are each organisation's OWN decision, read only from its own
     * row (`ownSetting()`), and are written only by that page, which judges the
     * values. An installation-wide row, or a row typed into the general editor,
     * would never be read and would look like a setting that works. Capitals
     * are ignored, as the database does.
     */
    public static function lockedInGeneralEditor(string $key): bool
    {
        return strcasecmp($key, self::KEY_MODE) === 0 || strcasecmp($key, self::KEY_ABSENT) === 0
            || strcasecmp($key, self::KEY_MODE_GOOGLE) === 0 || strcasecmp($key, self::KEY_ALLOWED) === 0
            || strcasecmp($key, SsoGroupGate::SETTING_ENABLED) === 0;
    }

    /** May organisations on this installation use sign-in groups at all? (D-263.) */
    public static function installationAllows(): bool
    {
        if (InstallationSettings::known() === false) {
            return false;
        }
        $v = InstallationSettings::value(self::KEY_ALLOWED);

        return !($v === 'false' || $v === '0' || $v === false || $v === 0);
    }

    /** Write the installation-wide choice (a global administrator's page only; the caller checks). */
    public static function saveInstallationAllowed(mysqli $db, bool $allowed): void
    {
        $v = $allowed === true ? 'true' : 'false';
        $key = self::KEY_ALLOWED;
        $stmt = $db->prepare(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, ?, ?, \'true\', 0) '
            . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
        );
        if ($stmt === false) {
            return;
        }
        $stmt->bind_param('ss', $key, $v);
        $stmt->execute();
        $stmt->close();
    }

    /** The organisation's mode: 'off' unless its own row says 'preview' or 'on', and always 'off' while the installation forbids it. */
    public static function modeFor(mysqli $db, int $siteId, string $provider = self::PROVIDER_MS): string
    {
        if (self::installationAllows() === false) {
            return self::MODE_OFF;
        }
        $v = self::ownSetting($db, $siteId, $provider === self::PROVIDER_GOOGLE ? self::KEY_MODE_GOOGLE : self::KEY_MODE);
        if ($v === self::MODE_ON || $v === self::MODE_PREVIEW) {
            return $v;
        }

        return self::MODE_OFF;
    }

    /** Has this organisation said "a token with no group list means the person is in no group"? */
    public static function absentMeansNone(mysqli $db, int $siteId): bool
    {
        return self::ownSetting($db, $siteId, self::KEY_ABSENT) === '1';
    }

    /** Write one of the two settings as the organisation's own row. */
    public static function saveOwnSetting(mysqli $db, int $siteId, string $key, string $value): void
    {
        // The class judges its own two settings: a key it does not own, or a
        // value outside the choices, is not written at all.
        if ($key === self::KEY_MODE || $key === self::KEY_MODE_GOOGLE) {
            if ($value !== self::MODE_OFF && $value !== self::MODE_PREVIEW && $value !== self::MODE_ON) {
                return;
            }
        } elseif ($key === self::KEY_ABSENT) {
            if ($value !== '0' && $value !== '1') {
                return;
            }
        } else {
            return;
        }
        $stmt = $db->prepare(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0) '
            . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
        );
        if ($stmt === false) {
            return;
        }
        $default = ($key === self::KEY_MODE || $key === self::KEY_MODE_GOOGLE) ? self::MODE_OFF : '0';
        $stmt->bind_param('isss', $siteId, $key, $value, $default);
        $stmt->execute();
        $stmt->close();
    }

    // =========================================================================
    // 🛡️ Which roles may never be handed out automatically (D-093 and friends)
    // =========================================================================

    /**
     * Every role key in this organisation that today opens a permission that
     * must not be handed out by a sign-in: "Set up the public website" (D-093),
     * every permission a global administrator is kept out of, and merging
     * accounts.
     *
     * @return list<string>
     */
    public static function reservedKeysFor(mysqli $db, int $siteId): array
    {
        $caps = [Capabilities::WEBSITE_SETUP, Capabilities::ACCOUNTS_MERGE];
        foreach (Capabilities::keys() as $c) {
            if (Capabilities::fallsOpenForGlobalAdmin($c) === false) {
                $caps[] = $c;
            }
        }
        $keys = [];
        foreach (array_unique($caps) as $c) {
            foreach (Capabilities::roleKeysInForce($db, $siteId, $c) as $k) {
                $keys[Roles::normaliseKey((string) $k)] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * Why may this role not be mapped, by this administrator — or '' when it
     * may. The role must exist in the organisation, must not be one of the
     * reserved ones, and the person adding the mapping must pass D-093's own
     * test for it too (belt and braces: the reserved list already covers it).
     */
    public static function whyRoleNotMappable(mysqli $db, int $actorId, int $siteId, string $roleKey): string
    {
        $k = Roles::normaliseKey($roleKey);
        if ($k === '') {
            return 'Choose a role from the list.';
        }
        $stmt = $db->prepare('SELECT 1 FROM `tblRoles` WHERE `siteID` = ? AND `roleKey` = ? LIMIT 1');
        if ($stmt === false) {
            return 'That role could not be checked just now. Try again shortly.';
        }
        $stmt->bind_param('is', $siteId, $k);
        $stmt->execute();
        $exists = $stmt->get_result()->fetch_assoc() !== null;
        $stmt->close();
        if ($exists === false) {
            return 'That role does not exist in this organisation.';
        }
        if (self::roleIsRefused($k, self::reservedKeysFor($db, $siteId)) === true) {
            return 'That role cannot be given by a sign-in group. It opens something only a person should hand out '
                . 'deliberately (for example setting up the public website, or deciding what an erasure keeps), so '
                . 'give it by hand on the Users page.';
        }
        if (PublicWebsiteSetup::whyRoleChangeRefused($db, $actorId, $siteId, [$k]) !== '') {
            return PublicWebsiteSetup::HAND_OUT_REFUSED;
        }

        return '';
    }

    // =========================================================================
    // ⚙️ Applying it at sign-in
    // =========================================================================

    /**
     * Line one person's roles up with their Microsoft groups, in every
     * organisation they belong to that has switched this on. Called once by
     * the Microsoft sign-in, after the session is started. NEVER throws.
     *
     * @param array<string,mixed> $payload The verified sign-in token's claims.
     */
    public static function reconcileAtSignIn(mysqli $db, int $userId, array $payload): void
    {
        try {
            $claims = self::groupsFromClaims($payload);
            $sites  = [];
            $stmt   = $db->prepare('SELECT `siteID` FROM `tblUserSites` WHERE `userID` = ? AND `isActive` = 1');
            if ($stmt === false) {
                return;
            }
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $rs = $stmt->get_result();
            while (($r = $rs->fetch_assoc()) !== null) {
                $sites[] = (int) $r['siteID'];
            }
            $stmt->close();

            foreach ($sites as $siteId) {
                $mode = self::modeFor($db, $siteId);
                if ($mode === self::MODE_OFF) {
                    continue;
                }
                $groups = self::groupsToActOn($claims, self::absentMeansNone($db, $siteId));
                if ($groups === null) {
                    // Fixed words and numbers only (never a name).
                    Logger::activity(
                        'SsoGroupRolesSkipped',
                        $claims['status'] === self::CLAIM_OVERAGE
                            ? 'Sign-in groups: left roles unchanged for account #' . $userId . ' in organisation #' . $siteId . ' because the person is in too many groups for the sign-in to list'
                            : ($claims['status'] === self::CLAIM_NAMES
                                ? 'Sign-in groups: left roles unchanged for account #' . $userId . ' in organisation #' . $siteId . ' because the token holds names, not group ids'
                                : 'Sign-in groups: left roles unchanged for account #' . $userId . ' in organisation #' . $siteId . ' because the sign-in sent no group list'),
                        $userId
                    );
                    continue;
                }
                self::reconcileOne($db, $userId, $siteId, $groups, $mode);
            }
        } catch (\Throwable $e) {
            // Never into a sign-in. Fixed words only: a fault's own words can
            // quote data.
            try {
                Logger::activity('SsoGroupRolesFailed', 'Sign-in groups: could not line up roles for account #' . $userId, $userId);
            } catch (\Throwable $ignored) {
                // Nothing more can be done.
            }
        }
    }

    /**
     * The same, for somebody who has just signed in with GOOGLE. Google's token
     * has no group list, so for each organisation of theirs that has switched
     * Google groups on, Google's directory is asked (`GoogleDirectory`) with
     * that organisation's service account. Called once by the Google sign-in
     * after the session is started. NEVER throws, and a sign-in is never held
     * up by more than the read's own short time limits.
     *
     * AN ANSWER THAT IS NOT A LIST CHANGES NOTHING: Google unreachable, the
     * robot refused, the person not in the Workspace (a personal Gmail
     * account), or a list too long to read. Each is written down in fixed
     * words, because reading any of them as "in no group" would strip a
     * person's roles because of a fault.
     *
     * @param string $email The signed-in person's verified e-mail address.
     */
    public static function reconcileGoogleAtSignIn(mysqli $db, int $userId, string $email): void
    {
        try {
            $sites = [];
            $stmt  = $db->prepare('SELECT `siteID` FROM `tblUserSites` WHERE `userID` = ? AND `isActive` = 1');
            if ($stmt === false) {
                return;
            }
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $rs = $stmt->get_result();
            while (($r = $rs->fetch_assoc()) !== null) {
                $sites[] = (int) $r['siteID'];
            }
            $stmt->close();

            foreach ($sites as $siteId) {
                $mode = self::modeFor($db, $siteId, self::PROVIDER_GOOGLE);
                if ($mode === self::MODE_OFF) {
                    continue;
                }
                $facts = DirectorySync::settingsForSite($db, $siteId);
                $creds = GoogleDirectory::credentials($facts['merged']);
                if ($creds === null) {
                    self::googleSkipped($userId, $siteId, 'the Google service account is not fully set up');
                    continue;
                }
                $read = GoogleDirectory::groupsOfPerson($creds, $email);
                if ($read['outcome'] !== GoogleDirectory::OUT_DONE) {
                    self::googleSkipped($userId, $siteId, self::googleWhy($read['outcome']));
                    continue;
                }
                self::reconcileOne($db, $userId, $siteId, $read['groups'], $mode, self::PROVIDER_GOOGLE);
            }
        } catch (\Throwable $e) {
            try {
                Logger::activity('SsoGroupRolesFailed', 'Sign-in groups (Google): could not line up roles for account #' . $userId, $userId);
            } catch (\Throwable $ignored) {
                // Nothing more can be done.
            }
        }
    }

    /** Fixed words for why Google's answer was not a list. Never a name, never a reply. */
    public static function googleWhy(string $outcome): string
    {
        switch ($outcome) {
            case GoogleDirectory::OUT_NOT_FOUND:
                return 'Google does not list this person in the Workspace';
            case GoogleDirectory::OUT_NO_PERMISSION:
                return 'Google refused to share group lists with the service account';
            case GoogleDirectory::OUT_NO_TOKEN:
                return 'Google would not accept the service account';
            case GoogleDirectory::OUT_UNREACHABLE:
                return 'Google could not be reached in time';
            case GoogleDirectory::OUT_BAD_ANSWER:
                return 'Google\'s answer was not a group list the portal could read';
        }

        return 'Google could not be asked';
    }

    private static function googleSkipped(int $userId, int $siteId, string $why): void
    {
        Logger::activity(
            'SsoGroupRolesSkipped',
            'Sign-in groups (Google): left roles unchanged for account #' . $userId . ' in organisation #' . $siteId . ' because ' . $why,
            $userId
        );
    }

    /**
     * One person in one organisation, from a known group list.
     *
     * @param list<string> $groups
     *
     * @return array{granted:int, removed:int, forgotten:int, refused:int, mode:string}
     */
    public static function reconcileOne(mysqli $db, int $userId, int $siteId, array $groups, string $mode, string $provider = self::PROVIDER_MS): array
    {
        $out = ['granted' => 0, 'removed' => 0, 'forgotten' => 0, 'refused' => 0, 'mode' => $mode];
        $db->begin_transaction();
        try {
            // One sign-in at a time per person and organisation.
            $lock = $db->prepare('SELECT 1 FROM `tblUserSites` WHERE `userID` = ? AND `siteID` = ? FOR UPDATE');
            $lock->bind_param('ii', $userId, $siteId);
            $lock->execute();
            $lock->get_result();
            $lock->close();

            $mappings = self::mappingsFor($db, $siteId, $provider);
            $roleIds  = self::roleIdsByKey($db, $siteId);
            // Held now, by ANY route. Read as role ids (not by key) so this class asks no role question of its own.
            $held = [];
            $byId = array_flip($roleIds);
            foreach (Roles::idsHeldBy($db, $userId, $siteId) as $rid) {
                if (isset($byId[$rid]) === true) {
                    $held[] = (string) $byId[$rid];
                }
            }
            $applied  = self::appliedKeys($db, $userId, $siteId, $roleIds, $provider);
            $plan     = self::plan($mappings, $groups, $held, $applied, self::reservedKeysFor($db, $siteId));
            $out['refused'] = count($plan['refused']);

            if ($mode === self::MODE_ON) {
                foreach ($plan['grant'] as $key) {
                    $roleId = $roleIds[$key] ?? 0;
                    if ($roleId === 0) {
                        continue;
                    }
                    $res = Roles::grant($db, $userId, $roleId, $siteId, null, true);
                    if ($res === 'ok') {
                        self::writeNote($db, $siteId, $userId, $roleId, 'applied', $provider);
                        $out['granted']++;
                    } elseif ($res === 'unchanged') {
                        // Held already after all (somebody else got there first): not ours to note.
                        continue;
                    }
                }
                foreach ($plan['remove'] as $key) {
                    $roleId = $roleIds[$key] ?? 0;
                    if ($roleId === 0) {
                        continue;
                    }
                    Roles::revoke($db, $userId, $roleId, $siteId, null, true);
                    self::deleteNote($db, $siteId, $userId, $roleId, 'applied', $provider);
                    $out['removed']++;
                }
                foreach ($plan['untag'] as $key) {
                    $roleId = $roleIds[$key] ?? 0;
                    if ($roleId !== 0) {
                        self::deleteNote($db, $siteId, $userId, $roleId, 'applied', $provider);
                        $out['forgotten']++;
                    }
                }
                self::clearPreview($db, $siteId, $userId, $provider);
                if ($out['granted'] > 0 || $out['removed'] > 0) {
                    Logger::activity(
                        'SsoGroupRolesApplied',
                        'Sign-in groups: gave ' . $out['granted'] . ' role(s) and removed ' . $out['removed']
                        . ' role(s) for account #' . $userId . ' in organisation #' . $siteId,
                        $userId
                    );
                }
            } else {
                // Preview: write down what WOULD happen, change no role.
                self::clearPreview($db, $siteId, $userId, $provider);
                foreach ($plan['grant'] as $key) {
                    if (isset($roleIds[$key]) === true) {
                        self::writeNote($db, $siteId, $userId, $roleIds[$key], 'would_add', $provider);
                    }
                }
                foreach ($plan['remove'] as $key) {
                    if (isset($roleIds[$key]) === true) {
                        self::writeNote($db, $siteId, $userId, $roleIds[$key], 'would_remove', $provider);
                    }
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
                // The connection is gone; nothing to undo.
            }
            throw $e;
        }

        return $out;
    }

    /**
     * @return list<array{groupRef:string, roleKey:string}>
     */
    public static function mappingsFor(mysqli $db, int $siteId, string $provider = self::PROVIDER_MS): array
    {
        $out  = [];
        $prov = $provider === self::PROVIDER_GOOGLE ? self::PROVIDER_GOOGLE : self::PROVIDER_MS;
        $stmt = $db->prepare('SELECT `groupRef`, `roleKey` FROM `tblSsoGroupRoleMap` WHERE `siteID` = ? AND `provider` = ?');
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('is', $siteId, $prov);
        $stmt->execute();
        $rs = $stmt->get_result();
        while (($r = $rs->fetch_assoc()) !== null) {
            $out[] = ['groupRef' => (string) $r['groupRef'], 'roleKey' => (string) $r['roleKey']];
        }
        $stmt->close();

        return $out;
    }

    /** @return array<string,int> role key (lower case) => role id, in this organisation */
    private static function roleIdsByKey(mysqli $db, int $siteId): array
    {
        $out  = [];
        $stmt = $db->prepare('SELECT `roleID`, `roleKey` FROM `tblRoles` WHERE `siteID` = ?');
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $rs = $stmt->get_result();
        while (($r = $rs->fetch_assoc()) !== null) {
            $out[Roles::normaliseKey((string) $r['roleKey'])] = (int) $r['roleID'];
        }
        $stmt->close();

        return $out;
    }

    /**
     * Role keys this portal handed out to this person earlier (its own notes).
     *
     * @param array<string,int> $roleIds
     *
     * @return list<string>
     */
    private static function appliedKeys(mysqli $db, int $userId, int $siteId, array $roleIds, string $provider = self::PROVIDER_MS): array
    {
        $byId = array_flip($roleIds);
        $out  = [];
        // Only what THIS provider's sign-in handed out: the other's notes are not ours to act on.
        $stmt = $db->prepare("SELECT `roleID` FROM `tblSsoGroupRoleGrant` WHERE `siteID` = ? AND `userID` = ? AND `state` = 'applied' AND `provider` = ?");
        $stmt->bind_param('iis', $siteId, $userId, $provider);
        $stmt->execute();
        $rs = $stmt->get_result();
        while (($r = $rs->fetch_assoc()) !== null) {
            if (isset($byId[(int) $r['roleID']]) === true) {
                $out[] = (string) $byId[(int) $r['roleID']];
            }
        }
        $stmt->close();

        return $out;
    }

    private static function writeNote(mysqli $db, int $siteId, int $userId, int $roleId, string $state, string $provider = self::PROVIDER_MS): void
    {
        $prov = $provider === self::PROVIDER_GOOGLE ? self::PROVIDER_GOOGLE : self::PROVIDER_MS;
        $stmt = $db->prepare(
            'INSERT INTO `tblSsoGroupRoleGrant` (`siteID`, `userID`, `roleID`, `provider`, `state`) VALUES (?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE `seenAt` = CURRENT_TIMESTAMP'
        );
        $stmt->bind_param('iiiss', $siteId, $userId, $roleId, $prov, $state);
        $stmt->execute();
        $stmt->close();
    }

    private static function deleteNote(mysqli $db, int $siteId, int $userId, int $roleId, string $state, string $provider = self::PROVIDER_MS): void
    {
        // Only THIS provider's note: the other provider's is not ours to remove.
        $stmt = $db->prepare('DELETE FROM `tblSsoGroupRoleGrant` WHERE `siteID` = ? AND `userID` = ? AND `roleID` = ? AND `state` = ? AND `provider` = ?');
        $stmt->bind_param('iiiss', $siteId, $userId, $roleId, $state, $provider);
        $stmt->execute();
        $stmt->close();
    }

    private static function clearPreview(mysqli $db, int $siteId, int $userId, string $provider = self::PROVIDER_MS): void
    {
        $stmt = $db->prepare("DELETE FROM `tblSsoGroupRoleGrant` WHERE `siteID` = ? AND `userID` = ? AND `state` IN ('would_add', 'would_remove') AND `provider` = ?");
        $stmt->bind_param('iis', $siteId, $userId, $provider);
        $stmt->execute();
        $stmt->close();
    }
}
