<?php
// Path: _core/NoticeboardFoyer.php
/**
 * -----------------------------------------------------------------------------
 * The noticeboard's foyer slideshow: its secret link and what it shows 📺
 * -----------------------------------------------------------------------------
 * A screen in the building plays the organisation's posters on a loop, opened
 * by a SECRET LINK with no sign-in (#493: "an auto-playing slideshow for a
 * foyer display, reached by a secret link or QR code with no login at all").
 * This class is the ONE place that:
 *
 *   1. makes, replaces and checks that link (`tokenFor()`, `replaceToken()`,
 *      `siteForToken()`) — one per organisation, in `tblNoticeboardFoyer`;
 *   2. decides what the slideshow shows (`showsFor()`): D-086's tiered setting,
 *      the installation permitting "public posters only" or "either" and an
 *      organisation choosing within it — the stricter wins, and anything that
 *      cannot be read counts as "public posters only";
 *   3. lists the posters it shows (`posters()`): when it shows public posters
 *      only, they come from `PublicWebsite::posterWhere()` and nothing else;
 *   4. keeps the two settings out of the general settings editor
 *      (`lockedInGeneralEditor()`), because only this page judges the tiers.
 *
 * WHAT THE LINK IS, AND IS NOT
 * ----------------------------
 * The link is a capability: anybody holding it sees the slideshow, which is
 * why it can be replaced (the old address stops at once) and why the setup
 * page draws its QR code into the page rather than fetching it from an address
 * (`Qr::dataUri()`, #623: an address ends up in logs). It names exactly ONE
 * organisation, and that organisation is taken from the link alone — never
 * from the address the request arrived at — so one organisation's screen can
 * never show another's posters.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardFoyer
{
    /** INSTALLATION ONLY: what the installation permits — 'public' or 'either'. */
    public const KEY_PERMITTED = 'noticeboard.foyer.permitted';

    /**
     * What the slideshow shows — 'public' or 'all'. An organisation's own row
     * chooses; with none, the installation's row is read, which is seeded
     * 'public' and is not offered on any page (the setup page sets only an
     * organisation's choice, and the general editor refuses the key), so in
     * practice an organisation that has not chosen shows public posters only.
     */
    public const KEY_SHOWS = 'noticeboard.foyer.shows';

    /** A token is exactly this: 48 lower-case hex characters (random_bytes(24)). Anything else is refused before the database is asked. */
    private const TOKEN_PATTERN = '/^[a-f0-9]{48}$/';

    /** What the general settings editor says when it refuses one of the two keys. */
    public const LOCKED_MESSAGE = 'What the noticeboard\'s foyer slideshow shows is changed only on Noticeboard, Foyer screen, '
        . 'which holds an organisation\'s choice to what the installation permits. Nothing was changed.';

    // =========================================================================
    // 1️⃣ The secret link
    // =========================================================================

    /**
     * Which link a board has, as the number stored in `boardKey` (#1257, P5): 0 for the organisation's
     * DEFAULT board — whose link keeps the row it always had, with no board number — and the board's own
     * number for any other. Before migration 496 there is only one link and no key: null.
     */
    private static function keyFor(\mysqli $db, int $siteId, ?int $boardId): ?int
    {
        if (NoticeboardBoards::ready($db) === false) {
            return null;
        }
        if ($boardId === null || $boardId <= 0 || $boardId === NoticeboardBoards::defaultBoardId($db, $siteId)) {
            return 0;
        }

        return $boardId;
    }

    /** The current token of the organisation's default board's link (or of `$boardId`'s), or null when it has none yet. */
    public static function tokenFor(\mysqli $db, int $siteId, ?int $boardId = null): ?string
    {
        $key = self::keyFor($db, $siteId, $boardId);
        if ($key === null) {
            $stmt = $db->prepare('SELECT `token` FROM `tblNoticeboardFoyer` WHERE `siteID` = ?');
            $stmt->bind_param('i', $siteId);
        } else {
            $stmt = $db->prepare('SELECT `token` FROM `tblNoticeboardFoyer` WHERE `siteID` = ? AND `boardKey` = ?');
            $stmt->bind_param('ii', $siteId, $key);
        }
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : (string) $row['token'];
    }

    /**
     * Make a new token for the organisation, replacing any old one — so the
     * old address stops working at once. Returns the new token.
     */
    public static function replaceToken(\mysqli $db, int $siteId, ?int $boardId = null): string
    {
        $token = bin2hex(random_bytes(24));
        $key   = self::keyFor($db, $siteId, $boardId);
        if ($key === null) {
            $stmt = $db->prepare(
                'INSERT INTO `tblNoticeboardFoyer` (`siteID`, `token`, `createdAt`) VALUES (?, ?, CURRENT_TIMESTAMP) '
                . 'ON DUPLICATE KEY UPDATE `token` = VALUES(`token`), `createdAt` = VALUES(`createdAt`)'
            );
            $stmt->bind_param('is', $siteId, $token);
        } else {
            // 📌 #1257: the default board's link has NO board number (so every link made before boards existed
            //    keeps working); another board's carries its own. The unique key on (siteID, boardKey) is what
            //    makes this a replace: `boardKey` is worked out by the database, 0 for no number.
            $own  = $key === 0 ? null : $key;
            $stmt = $db->prepare(
                'INSERT INTO `tblNoticeboardFoyer` (`siteID`, `boardID`, `token`, `createdAt`) VALUES (?, ?, ?, CURRENT_TIMESTAMP) '
                . 'ON DUPLICATE KEY UPDATE `token` = VALUES(`token`), `createdAt` = VALUES(`createdAt`)'
            );
            $stmt->bind_param('iis', $siteId, $own, $token);
        }
        $stmt->execute();
        $stmt->close();

        return $token;
    }

    /**
     * The organisation and BOARD one secret link names, or null (#1257, P5). The same shape test as
     * `siteForToken()`; then the board is the link's own — or the default board where it has none — and
     * must still be there: not archived, switched on for the door, and open to every member (a link for a
     * board whose audience was narrowed later answers nothing, like an unknown link). Before migration 496
     * the board is null and the organisation alone is answered, as it always was.
     *
     * @return array{siteId:int, board:?array<string,mixed>}|null
     */
    public static function boardForToken(\mysqli $db, mixed $token): ?array
    {
        $siteId = self::siteForToken($db, $token);
        if ($siteId === null) {
            return null;
        }
        if (NoticeboardBoards::ready($db) === false) {
            return ['siteId' => $siteId, 'board' => null];
        }
        $stmt = $db->prepare('SELECT `boardID` FROM `tblNoticeboardFoyer` WHERE `token` = ? AND `siteID` = ?');
        $stmt->bind_param('si', $token, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            return null;
        }
        $board = NoticeboardBoards::boardFor($db, $siteId, $row['boardID'] === null ? null : (string) (int) $row['boardID']);
        if ($board === null || (int) $board['onPublicDoor'] !== 1 || $board['audience'] !== 'members') {
            return null;
        }

        return ['siteId' => $siteId, 'board' => $board];
    }

    /**
     * The ONE organisation a token names, or null. A value that is not a
     * string or not exactly a token's shape is refused before the database is
     * asked; the row found is compared again with hash_equals().
     */
    public static function siteForToken(\mysqli $db, mixed $token): ?int
    {
        if (is_string($token) === false || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }
        $stmt = $db->prepare(
            'SELECT f.`siteID`, f.`token` FROM `tblNoticeboardFoyer` f JOIN `tblSites` s ON s.`siteID` = f.`siteID` '
            . 'WHERE f.`token` = ? AND s.`isActive` = 1'
        );
        $stmt->bind_param('s', $token);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null || hash_equals((string) $row['token'], $token) === false) {
            return null;
        }

        return (int) $row['siteID'];
    }

    // =========================================================================
    // 2️⃣ What it shows (D-086)
    // =========================================================================

    /** What the installation permits: 'public' or 'either'. Unreadable, missing or unknown counts as 'public'. */
    public static function permitted(\mysqli $db): string
    {
        $value = self::settingRow($db, null, self::KEY_PERMITTED);

        return $value === 'either' ? 'either' : 'public';
    }

    /**
     * What one organisation's slideshow shows: 'public' or 'all'. 'all' only
     * when the installation permits 'either' AND the organisation's choice
     * (its own row, else the installation's default row) is 'all'. Anything
     * that cannot be read counts as 'public' — the safe direction, since
     * anyone walking in can read the screen. Never throws.
     */
    public static function showsFor(\mysqli $db, int $siteId): string
    {
        try {
            if (self::permitted($db) !== 'either') {
                return 'public';
            }
            $own = self::settingRow($db, $siteId, self::KEY_SHOWS);
            $chosen = $own ?? self::settingRow($db, null, self::KEY_SHOWS);

            return $chosen === 'all' ? 'all' : 'public';
        } catch (\Throwable $e) {
            return 'public';
        }
    }

    /**
     * Save what the installation permits ('public' or 'either'). Only a
     * global administrator of the installation (`$isRootAdmin`).
     *
     * @return array{saved:bool, type:string, message:string}
     */
    public static function saveForInstallation(\mysqli $db, string $value, bool $isRootAdmin): array
    {
        if ($isRootAdmin === false) {
            return ['saved' => false, 'type' => 'danger', 'message' => 'Only a global administrator of the whole installation can change what it permits. Nothing was saved.'];
        }
        if (in_array($value, ['public', 'either'], true) === false) {
            return ['saved' => false, 'type' => 'danger', 'message' => 'That choice was not recognised. Nothing was saved.'];
        }
        // An upsert, not a plain UPDATE (round 1 of the check): with the row
        // missing (a hand edit, a partial restore) an UPDATE changes nothing
        // and the page would still say "Saved".
        $stmt = $db->prepare(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, ?, ?, ?, 0) '
            . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
        );
        $key = self::KEY_PERMITTED;
        $default = 'public';
        $stmt->bind_param('sss', $key, $value, $default);
        $stmt->execute();
        $stmt->close();

        return ['saved' => true, 'type' => 'success', 'message' => $value === 'either'
            ? 'Saved: each organisation may now choose whether its foyer screen shows public posters only or every poster.'
            : 'Saved: every organisation\'s foyer screen shows public posters only.'];
    }

    /**
     * Save one organisation's choice ('public' or 'all'). Only that
     * organisation's global administrator (`$isSiteRootAdmin`), and 'all' only
     * when the installation permits it — refused with the reason otherwise,
     * never quietly changed (#668).
     *
     * @return array{saved:bool, type:string, message:string}
     */
    public static function saveForOrganisation(\mysqli $db, int $siteId, string $value, bool $isSiteRootAdmin): array
    {
        if ($isSiteRootAdmin === false) {
            return ['saved' => false, 'type' => 'danger', 'message' => 'Only a global administrator of this organisation can choose what its foyer screen shows. Nothing was saved.'];
        }
        if (in_array($value, ['public', 'all'], true) === false) {
            return ['saved' => false, 'type' => 'danger', 'message' => 'That choice was not recognised. Nothing was saved.'];
        }
        if ($value === 'all' && self::permitted($db) !== 'either') {
            return ['saved' => false, 'type' => 'danger', 'message' => 'This installation permits the foyer screen to show public posters only, so it cannot be set to show every poster. Nothing was saved.'];
        }
        $key = self::KEY_SHOWS;
        $stmt = $db->prepare(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0) '
            . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
        );
        $default = 'public';
        $stmt->bind_param('isss', $siteId, $key, $value, $default);
        $stmt->execute();
        $stmt->close();

        return ['saved' => true, 'type' => 'success', 'message' => $value === 'all'
            ? 'Saved: the foyer screen shows every poster on the noticeboard, including ones not on the public website.'
            : 'Saved: the foyer screen shows only posters on the public website.'];
    }

    // =========================================================================
    // 3️⃣ The posters it shows
    // =========================================================================

    /**
     * The posters one organisation's slideshow shows, in the board's order.
     * 'public': exactly the posters `PublicWebsite::posterWhere()` lets
     * through, judged on THAT organisation's calendar date. 'all': every
     * poster that is not deleted.
     *
     * @return list<array<string,mixed>>
     */
    public static function posters(\mysqli $db, int $siteId, ?array $board = null): array
    {
        // 🕐 #1257 (B1, D-279): times on the screen follow THIS organisation's time style.
        NoticeboardSchedule::useSiteTimeFormat($siteId);
        $shows = self::showsFor($db, $siteId);
        $rich  = NoticeboardBoards::ready($db) === true;
        $sql   = 'SELECT p.`posterID`, p.`title`, p.`kicker`, p.`category`, p.`scheduleType`, p.`eventDate`, p.`weekday`, '
            . 'p.`eventTime`, p.`location`, p.`mediaType`, p.`mediaUrl`, p.`canvaUrl`, p.`thumbUrl`, p.`colorIndex`'
            // ⏰ #1257: the schedule and the live-rule columns, once migration 496 has run.
            . ($rich === true ? ', p.`boardID`, p.`isDraft`, p.`isFallback`, p.`showFrom`, p.`showUntil`, p.`endTime`, p.`isAllDay`, p.`scheduleRule`, p.`eventID`, p.`altText`, p.`details`' : '')
            . ' FROM `tblNoticeboardPosters` p WHERE p.`siteID` = ?';
        $types  = 'i';
        $params = [$siteId];
        // 📌 #1257 (P5): ONE board's notices. A combined board shows what other boards have shared out
        //    (each still has to pass the same website rule below when the screen shows public posters only).
        if ($rich === true && $board !== null) {
            $bPart = (string) $board['kind'] === 'aggregate'
                ? NoticeboardBoards::aggregateWhere('p', $board, $siteId, (new \DateTimeImmutable('now', new \DateTimeZone(Site::timezone($siteId))))->format('Y-m-d'))
                : NoticeboardBoards::boardWhere('p', $board);
            $sql    .= $bPart['sql'];
            $types  .= $bPart['types'];
            $params = array_merge($params, $bPart['params']);
        }
        $today = (new \DateTimeImmutable('now', new \DateTimeZone(Site::timezone($siteId))))->format('Y-m-d');
        if ($shows === 'all') {
            // Every notice on the board, except a one-off whose day has gone:
            // the same date condition `PublicWebsite::posterWhere()` carries.
            // One day back when the live rule follows (an overnight one-off is still on until morning).
            $dayFrom = $rich === true
                ? (new \DateTimeImmutable($today . ' 00:00:00', new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d')
                : $today;
            // 🔒 #1257: "every notice" still means every notice of a board open to every member.
            if ($rich === true) {
                $sql .= NoticeboardBoards::membersBoardSql('p', $board !== null && (string) $board['kind'] === 'aggregate');
            }
            $sql .= ' AND p.`isDeleted` = 0'
                . " AND (p.`scheduleType` <> 'once' OR p.`eventDate` IS NULL OR p.`eventDate` >= ?)";
            $types   .= 's';
            $params[] = $dayFrom;
        } else {
            $rule  = PublicWebsite::posterWhere('p', $today, $rich === true, $rich === true);
            $sql   .= $rule['sql'];
            $types .= $rule['types'];
            $params = array_merge($params, $rule['params']);
        }
        $sql .= ' ORDER BY p.`sortOrder` ASC, p.`eventDate` ASC, p.`posterID` ASC';
        $stmt = $db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        // ⏰ #1257: the ONE live rule (not a draft, inside its days, not ended, and a filler notice only
        //    while its own board has nothing live) is applied to what the SQL kept, for both choices.
        if ($rich === true) {
            $rows = NoticeboardSchedule::liveRows($rows, Site::timezone($siteId), NoticeboardSchedule::VIEW_READER, ', ', null, NoticeboardBoards::defaultBoardId($db, $siteId));
            // 📅 B1 (item 3): soonest next date first, after the live rule (the same ONE sort the public door uses).
            $rows = NoticeboardSchedule::sortByNext($rows);
            // 📺 #1257 PE: a foyer screen needs no sign-in, so a notice built from an event shows on it only when the
            //    event is open to a VISITOR (a public event), in every mode and on a combined board too. The event's
            //    number is then dropped: the screen has no use for it.
            $rows = NoticeboardEvents::forFoyer($db, $siteId, $rows);
            foreach ($rows as $i => $r) {
                unset($rows[$i]['eventID']);
            }
        }

        return $rows;
    }

    // =========================================================================
    // 🎞️ How one screen plays (#1257, B1; D-279 item 20)
    // =========================================================================

    /** Seconds each slide shows when none was chosen (what every screen did before the choice existed). */
    public const SLIDE_DEFAULT = 12;
    public const SLIDE_MIN     = 6;
    public const SLIDE_MAX     = 30;

    /**
     * How the screen with this secret link plays: seconds per slide (6 to 30, twelve when none was chosen)
     * and whether a notice's own QR code shows in the corner. Read from the link's own row; before migration 503
     * (or on any fault) it is the old behaviour: twelve seconds, no QR. A stored number outside 6 to 30 is read as twelve.
     *
     * @return array{seconds:int, qr:bool}
     */
    public static function screenSettings(\mysqli $db, mixed $token): array
    {
        $default = ['seconds' => self::SLIDE_DEFAULT, 'qr' => false];
        if (is_string($token) === false || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return $default;
        }
        try {
            $stmt = $db->prepare('SELECT `slideSeconds`, `showQr` FROM `tblNoticeboardFoyer` WHERE `token` = ? LIMIT 1');
            $stmt->bind_param('s', $token);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable) {
            return $default;
        }
        if ($row === null) {
            return $default;
        }
        $secs = $row['slideSeconds'] === null ? self::SLIDE_DEFAULT : (int) $row['slideSeconds'];

        return ['seconds' => $secs >= self::SLIDE_MIN && $secs <= self::SLIDE_MAX ? $secs : self::SLIDE_DEFAULT, 'qr' => (int) $row['showQr'] === 1];
    }

    /**
     * Judge what was typed for a screen's seconds per slide: a whole number from 6 to 30. Refused with the reason, never
     * quietly shortened (CLAUDE.md, limits).
     *
     * @return array{error:string}|array{seconds:int}
     */
    public static function judgeSeconds(mixed $raw): array
    {
        if (is_string($raw) === false || preg_match('/^[1-9][0-9]{0,2}$/D', trim($raw)) !== 1
            || (int) trim($raw) < self::SLIDE_MIN || (int) trim($raw) > self::SLIDE_MAX) {
            return ['error' => 'Seconds on each slide must be a whole number from ' . self::SLIDE_MIN . ' to ' . self::SLIDE_MAX . '. Nothing was changed.'];
        }

        return ['seconds' => (int) trim($raw)];
    }

    /** Save how the organisation's default-board screen plays. Only the link's own row. */
    public static function saveScreenSettings(\mysqli $db, int $siteId, ?int $boardId, int $seconds, bool $qr): bool
    {
        $key = self::keyFor($db, $siteId, $boardId);
        $qrN = $qr === true ? 1 : 0;
        if ($key === null) {
            $stmt = $db->prepare('UPDATE `tblNoticeboardFoyer` SET `slideSeconds` = ?, `showQr` = ? WHERE `siteID` = ?');
            $stmt->bind_param('iii', $seconds, $qrN, $siteId);
        } else {
            $stmt = $db->prepare('UPDATE `tblNoticeboardFoyer` SET `slideSeconds` = ?, `showQr` = ? WHERE `siteID` = ? AND `boardKey` = ?');
            $stmt->bind_param('iiii', $seconds, $qrN, $siteId, $key);
        }
        $stmt->execute();
        $found = $stmt->affected_rows >= 0;
        $stmt->close();

        return $found;
    }

    // =========================================================================
    // 4️⃣ The general settings editor
    // =========================================================================

    /** Is this key changed only on Noticeboard, Foyer screen (and refused by the general editor)? */
    public static function lockedInGeneralEditor(string $key): bool
    {
        return strcasecmp($key, self::KEY_PERMITTED) === 0 || strcasecmp($key, self::KEY_SHOWS) === 0;
    }

    /** One setting's stored value at one level (null = the installation), or null when there is no such row. */
    private static function settingRow(\mysqli $db, ?int $siteId, string $key): ?string
    {
        if ($siteId === null) {
            $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL');
            $stmt->bind_param('s', $key);
        } else {
            $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?');
            $stmt->bind_param('si', $key, $siteId);
        }
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : (string) $row['settingValue'];
    }
}
