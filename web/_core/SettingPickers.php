<?php
/**
 * web/_core/SettingPickers.php
 *
 * Settings that really point at other records (a role, a person, a venue)
 * and the ONE place that knows which ones, looks the suggestions up, and
 * refuses a value that points at nothing.
 *
 * Why this exists: "Which roles should get that list?" used to be a box of
 * free text. A role spelled slightly wrong matched nobody, nothing said so,
 * and the list was never sent. The browser now offers the real roles as you
 * type (assets/js/portal-suggest.js), but a browser control is only a
 * courtesy: anything can be posted. So whyRefused() is asked again by the
 * server whenever one of these settings is saved, and it is the rule that
 * counts.
 *
 * What this class does NOT do: decide who may change a setting (that is
 * SettingsRowRule and the lockedInGeneralEditor() rules), or how a value is
 * written (SettingSchema::check() still runs first). It also does not look
 * up ADDRESSES. The portal's look-up service (Geocoder) turns an address into
 * a map position and deliberately keeps none of the provider's wording
 * (#1037), so it cannot suggest addresses as somebody types; adding one would
 * be a new outside service and needs the owner's decision (see
 * OutsideServices). An address box stays a normal text box.
 *
 * What a suggestion may carry: a stored value (a role's short name, a venue's
 * or a person's number) and the words to show (a role's name, a venue's name,
 * a person's full name). Never an e-mail address, a telephone number or
 * anything else about a person.
 *
 * @package Portal
 * @author  MWBM Partners Ltd
 * @copyright All Rights Reserved
 */

declare(strict_types=1);

namespace Portal\Core;

final class SettingPickers
{
    /** The kinds of record a setting can point at. */
    public const KINDS = ['role', 'person', 'venue'];

    /** At most this many suggestions are ever returned for one look-up. */
    public const MAX_RESULTS = 10;

    /**
     * The settings that point at records. `multi` means the stored value is a
     * comma-separated list; otherwise it is exactly one value (or empty).
     * Keys are compared ignoring capitals, as the database compares them.
     *
     * Not listed on purpose: `portal.*AccessRoles` (portal-wide rows read for
     * a channel, where no one organisation's roles apply).
     *
     * @var array<string, array{kind: string, multi: bool}>
     */
    public const KEYS = [
        'milestones.digest_recipients'  => ['kind' => 'role',  'multi' => true],
        'venues.reminder_roles'         => ['kind' => 'role',  'multi' => true],
        'invites.default_role'          => ['kind' => 'role',  'multi' => false],
        'venues.calendar_default_venue' => ['kind' => 'venue', 'multi' => false],
    ];

    /**
     * Which kind of record a setting points at, or null when it is plain text.
     *
     * @return array{kind: string, multi: bool}|null
     */
    public static function forKey(string $key): ?array
    {
        $lower = strtolower(trim($key));
        foreach (self::KEYS as $known => $spec) {
            if (strtolower($known) === $lower) {
                return $spec;
            }
        }
        return null;
    }

    /** True for a kind this class knows. */
    public static function isKind(string $kind): bool
    {
        return in_array($kind, self::KINDS, true);
    }

    /** Make a typed fragment safe to put inside a LIKE pattern. */
    private static function like(string $text): string
    {
        return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text) . '%';
    }

    /**
     * Suggestions for what somebody has typed so far.
     *
     * Everything is scoped to the organisation. A person is offered only when
     * they belong to it and have an account that is switched on, and only by
     * name; at least two letters are needed so the box cannot be used to list
     * everybody.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function suggest(\mysqli $db, string $kind, int $siteId, string $typed): array
    {
        $typed = trim(mb_substr($typed, 0, 60));
        $like  = self::like($typed);
        $limit = self::MAX_RESULTS;
        $out   = [];

        if ($kind === 'role') {
            $stmt = $db->prepare(
                'SELECT `roleKey`, `roleName` FROM `tblRoles` WHERE `siteID` = ? '
                . 'AND (`roleKey` LIKE ? OR `roleName` LIKE ?) ORDER BY `roleName` LIMIT ?'
            );
            $stmt->bind_param('issi', $siteId, $like, $like, $limit);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $out[] = ['value' => (string) $row['roleKey'], 'label' => (string) $row['roleName']];
            }
            $stmt->close();
        } elseif ($kind === 'venue') {
            $stmt = $db->prepare(
                'SELECT `venueID`, `venueName` FROM `tblVenues` WHERE `siteID` = ? AND `isActive` = 1 '
                . 'AND `venueName` LIKE ? ORDER BY `venueName` LIMIT ?'
            );
            $stmt->bind_param('isi', $siteId, $like, $limit);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $out[] = ['value' => (string) $row['venueID'], 'label' => (string) $row['venueName']];
            }
            $stmt->close();
        } elseif ($kind === 'person' && mb_strlen($typed) >= 2) {
            $stmt = $db->prepare(
                'SELECT u.`userID`, u.`fullName` FROM `tblUsers` u '
                . 'JOIN `tblUserSites` us ON us.`userID` = u.`userID` AND us.`siteID` = ? AND us.`isActive` = 1 '
                . "WHERE u.`isActive` = 1 AND u.`fullName` IS NOT NULL AND u.`fullName` <> '' AND u.`fullName` LIKE ? "
                . 'ORDER BY u.`fullName` LIMIT ?'
            );
            $stmt->bind_param('isi', $siteId, $like, $limit);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $out[] = ['value' => (string) $row['userID'], 'label' => (string) $row['fullName']];
            }
            $stmt->close();
        }
        return $out;
    }

    /**
     * Split a stored value into its parts (one part for a single-value setting).
     *
     * @return list<string>
     */
    public static function parts(string $value, bool $multi): array
    {
        $value = trim($value);
        if ($value === '') {
            return [];
        }
        if ($multi === false) {
            return [$value];
        }
        $parts = [];
        foreach (explode(',', $value) as $one) {
            $one = trim($one);
            if ($one !== '') {
                $parts[] = $one;
            }
        }
        return $parts;
    }

    /**
     * The words to show for each stored value, in the same order. A value that
     * points at nothing comes back with `known` false, so the page can show it
     * as "not found" instead of hiding that it is there.
     *
     * @param list<string> $values
     *
     * @return list<array{value: string, label: string, known: bool}>
     */
    public static function describe(\mysqli $db, string $kind, int $siteId, array $values): array
    {
        $names = self::knownNames($db, $kind, $siteId, $values);
        $out   = [];
        foreach ($values as $value) {
            $lower = strtolower($value);
            $out[] = isset($names[$lower]) === true
                ? ['value' => $value, 'label' => $names[$lower], 'known' => true]
                : ['value' => $value, 'label' => $value, 'known' => false];
        }
        return $out;
    }

    /**
     * The real records among these values: lower-cased value => words to show.
     *
     * @param list<string> $values
     *
     * @return array<string, string>
     */
    private static function knownNames(\mysqli $db, string $kind, int $siteId, array $values): array
    {
        $found = [];
        if ($values === []) {
            return $found;
        }
        if ($kind === 'role') {
            $stmt = $db->prepare('SELECT `roleKey`, `roleName` FROM `tblRoles` WHERE `siteID` = ?');
            $stmt->bind_param('i', $siteId);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $found[strtolower((string) $row['roleKey'])] = (string) $row['roleName'];
            }
            $stmt->close();
            return $found;
        }
        foreach ($values as $value) {
            if (preg_match('/^[1-9][0-9]{0,9}$/', $value) !== 1) {
                continue;
            }
            $id = (int) $value;
            if ($kind === 'venue') {
                $stmt = $db->prepare('SELECT `venueName` AS `n` FROM `tblVenues` WHERE `venueID` = ? AND `siteID` = ?');
            } else {
                $stmt = $db->prepare(
                    'SELECT u.`fullName` AS `n` FROM `tblUsers` u JOIN `tblUserSites` us ON us.`userID` = u.`userID` '
                    . 'AND us.`siteID` = ? WHERE u.`userID` = ?'
                );
            }
            if ($kind === 'venue') {
                $stmt->bind_param('ii', $id, $siteId);
            } else {
                $stmt->bind_param('ii', $siteId, $id);
            }
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (is_array($row) === true && trim((string) $row['n']) !== '') {
                $found[strtolower($value)] = (string) $row['n'];
            }
        }
        return $found;
    }

    /**
     * Why this value may not be stored for this setting, in plain words, or ''
     * when it may. A setting that is not a picker setting is never refused here.
     *
     * An empty value is allowed (it means "nobody" or "not chosen"); a venue
     * of 0 means "none". Everything else must name a real record of this
     * organisation.
     *
     * `$siteId` null means the row being written is INSTALLATION-WIDE
     * (`siteID IS NULL`). Such a row belongs to no one organisation, so it
     * cannot be judged against whichever organisation happens to be open
     * (that would refuse a valid choice, or accept one that exists only
     * there): it is judged for SHAPE only, a well-formed role key or a whole
     * number. Whether it names a real record is then each organisation's
     * business where it is read.
     */
    public static function whyRefused(\mysqli $db, string $key, string $value, ?int $siteId): string
    {
        $spec = self::forKey($key);
        if ($spec === null) {
            return '';
        }
        $parts = self::parts($value, $spec['multi']);
        if ($spec['kind'] === 'venue') {
            $parts = array_values(array_filter($parts, static fn (string $p): bool => $p !== '0'));
        }
        if ($parts === []) {
            return '';
        }
        if ($siteId === null) {
            foreach ($parts as $part) {
                $good = $spec['kind'] === 'role'
                    ? preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,63}\z/', $part) === 1
                    : preg_match('/\A[1-9][0-9]{0,9}\z/', $part) === 1;
                if ($good === false) {
                    return $spec['kind'] === 'role'
                        ? 'That is not a role key. Use the role\'s key, such as "treasurer".'
                        : 'That must be a whole number (the record\'s number).';
                }
            }

            return '';
        }
        $known   = self::knownNames($db, $spec['kind'], $siteId, $parts);
        $missing = [];
        foreach ($parts as $part) {
            if (isset($known[strtolower($part)]) === false) {
                $missing[] = $part;
            }
        }
        if ($missing === []) {
            return '';
        }
        $more = count($missing) > 3 ? ' and ' . (count($missing) - 3) . ' more' : '';
        $list = implode(', ', array_map(static fn (string $m): string => '"' . mb_substr($m, 0, 40) . '"', array_slice($missing, 0, 3)));
        return match ($spec['kind']) {
            'role'  => ($spec['multi'] === true ? 'These are not roles in this organisation: ' : 'That is not a role in this organisation: ')
                . $list . $more . '. Start typing and choose from the suggestions.',
            'venue' => 'That is not one of this organisation\'s venues. Start typing and choose one from the suggestions.',
            default => 'That is not a person in this organisation. Start typing a name and choose from the suggestions.',
        };
    }

    /**
     * The Advanced view's tabs. Settings are grouped by the first part of
     * their key (see SettingLabels::groupName()); this turns the list of group
     * names into a few tabs a person can read, so a page of dozens of groups
     * is not one long scroll. Pure: it only sorts names.
     *
     * A group with one of the named prefixes goes in that tab; every other
     * group goes in "Other". A tab with no groups is left out.
     *
     * @param list<string> $groupNames
     *
     * @return array<string, array{title: string, groups: list<string>}>
     */
    public static function advancedTabs(array $groupNames): array
    {
        $plan = [
            'portal' => ['Portal and sign-in', ['portal', 'site', 'auth', 'security', 'display', 'brand', 'i18n', 'multisite', 'capabilities', 'maintenance', 'privacy', 'org', 'backup', 'offboarding', 'activity', 'channel', 'api']],
            'messages' => ['E-mail, texts and alerts', ['mail', 'email', 'smtp', 'sms', 'push', 'notify', 'milestones', 'user_reminders', 'newsletter', 'workflows', 'alerts']],
            'money' => ['Money', ['giving', 'payments', 'expenses', 'currency', 'exchange', 'stripe', 'gocardless', 'assets', 'venues']],
            'calendar' => ['Calendar, people and groups', ['calendar', 'rota', 'events', 'attend', 'attendance', 'small-groups', 'resources', 'tasks', 'visitors', 'invites', 'directory', 'prayer-requests', 'care', 'kids', 'discipleship', 'projects', 'photos', 'documents', 'recordings', 'noticeboard', 'public_landing']],
            'connections' => ['Connections to outside services', ['zoom', 'teams', 'google', 'microsoft', 'geo', 'translation', 'transcription', 'ai_assist', 'hymns', 'worship', 'livestream', 'chat', 'ccli', 'what3words', 'recaptcha', 'captcha']],
        ];
        $placed = [];
        $tabs   = [];
        foreach ($plan as $slug => [$title, $prefixes]) {
            $mine = [];
            foreach ($groupNames as $name) {
                if (in_array(strtolower($name), $prefixes, true) === true) {
                    $mine[]   = $name;
                    $placed[] = $name;
                }
            }
            if ($mine !== []) {
                $tabs[$slug] = ['title' => $title, 'groups' => $mine];
            }
        }
        $rest = array_values(array_diff($groupNames, $placed));
        if ($rest !== []) {
            $tabs['other'] = ['title' => 'Everything else', 'groups' => $rest];
        }
        return $tabs;
    }
}
