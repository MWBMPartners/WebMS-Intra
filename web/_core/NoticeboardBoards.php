<?php
// Path: _core/NoticeboardBoards.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboards: which boards exist, who may see one and who may manage one 📌
 * -----------------------------------------------------------------------------
 * An organisation may have several noticeboards (#1257, D-268). This class is
 * the ONE place that answers:
 *
 *   1. Is the storage there yet? (`ready()`) Files reach a server before
 *      anybody presses "Run migrations", so every caller asks first and, when
 *      the answer is no, behaves exactly as the single board always did.
 *   2. Which board is this request about? (`boardFor()`, `defaultBoardId()`) A
 *      missing board name means the organisation's DEFAULT board, so every old
 *      caller, address and pasted snippet keeps working.
 *   3. Who may manage a board? (`mayManage()`, `mayManageBoards()`) An
 *      administrator of the organisation; anybody holding the capability
 *      `noticeboard.manage`; and, for ONE board only, the people named in
 *      `tblNoticeboardManagers`. Choosing managers and making boards is the
 *      first two only (`mayManageBoards()`): a board's own manager cannot
 *      choose managers (D-268).
 *   4. Who may see a board? (`maySee()`) Every member of the organisation, the
 *      board's managers only, or holders of chosen roles.
 *   5. Which notices belong to a board (`boardWhere()`) and which a combined
 *      board shows (`aggregateWhere()`). `boardWhere()` is the ONE place that
 *      reads the empty board number on a notice: empty means the default
 *      board, on purpose, because old rows, old snapshots and old API callers
 *      carry none (D-268). Never write `boardID = ?` against the posters table
 *      anywhere else.
 *
 * FACTS, NOT THE SESSION. Every method takes the account number and the
 * organisation as arguments, so a page, a handler and a test cannot disagree,
 * and an API key's request can be answered the same way as a person's. The
 * only exception is `sessionViewerId()`.
 *
 * WHAT IT DOES NOT DO. It never decides what a notice contains (that is
 * `NoticeboardPosters`), who may put a notice on the public website
 * (`PublicWebsite`) or what the public door and foyer show (P5): those read
 * `boardWhere()` and `onPublicDoor` when they are built. Until then a notice
 * on a second board is not ticked onto the website by anything.
 *
 * A manager cannot manage across organisations: every question here also
 * checks that the board belongs to the organisation asked about, so a board
 * number from another organisation is "no such board", not "not allowed".
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardBoards
{
    /** The columns of a board row every caller may read. */
    public const COLUMNS = '`boardID`, `siteID`, `name`, `kind`, `isDefault`, `audience`, `onPublicDoor`, `isArchived`, '
        . '`sortOrder`, `colourWall`, `colourHeading`, `colourAccent`, `colourText`';

    /** @var array<string, bool> Whether the storage is there, per connection, for this request. */
    private static array $readyCache = [];

    /** Forget what `ready()` learned. For tests that run the upgrade part way through. */
    public static function forgetCache(): void
    {
        self::$readyCache = [];
    }

    // =========================================================================
    // 1️⃣ Is the storage there?
    // =========================================================================

    /**
     * Has migration 496 run? The tables AND the poster column are asked, so a
     * half-applied upgrade reads as "not yet" and the board behaves as before.
     * A failed question is also "not yet": nothing here is opened on a doubt.
     */
    public static function ready(\mysqli $db): bool
    {
        $key = (string) spl_object_id($db);
        if (isset(self::$readyCache[$key]) === true) {
            return self::$readyCache[$key];
        }
        $ready = false;
        try {
            $t = $db->query("SHOW TABLES LIKE 'tblNoticeboards'");
            $c = $db->query("SHOW COLUMNS FROM `tblNoticeboardPosters` LIKE 'boardID'");
            $ready = $t !== false && $c !== false && $t->num_rows > 0 && $c->num_rows > 0;
        } catch (\Throwable $e) {
            $ready = false;
        }
        self::$readyCache[$key] = $ready;
        return $ready;
    }

    // =========================================================================
    // 2️⃣ Which board?
    // =========================================================================

    /**
     * The organisation's default board number, made on first use where it is
     * missing (an organisation created after the upgrade). One statement, and
     * the unique key on `defaultSite` is the backstop: two requests at once
     * cannot make two. Null when the storage is not there or the organisation
     * does not exist.
     */
    public static function defaultBoardId(\mysqli $db, int $siteId): ?int
    {
        if ($siteId <= 0 || self::ready($db) === false) {
            return null;
        }
        $id = self::readDefault($db, $siteId);
        if ($id !== null) {
            return $id;
        }
        try {
            $ins = $db->prepare(
                'INSERT INTO `tblNoticeboards` (`siteID`, `name`, `kind`, `isDefault`, `audience`, `onPublicDoor`, `updatedAtUtc`) '
                . "SELECT s.`siteID`, 'Noticeboard', 'board', 1, 'members', 1, UTC_TIMESTAMP() FROM `tblSites` s "
                . 'WHERE s.`siteID` = ? AND NOT EXISTS (SELECT 1 FROM `tblNoticeboards` b WHERE b.`siteID` = s.`siteID` AND b.`isDefault` = 1)'
            );
            $ins->bind_param('i', $siteId);
            $ins->execute();
            $ins->close();
        } catch (\mysqli_sql_exception $e) {
            // 1062: another request made it between our read and our insert. Anything else: give up.
            if ($e->getCode() !== 1062) {
                return null;
            }
        }
        $id = self::readDefault($db, $siteId);
        if ($id !== null) {
            self::seedCategories($db, $id, $siteId);
        }
        return $id;
    }

    private static function readDefault(\mysqli $db, int $siteId): ?int
    {
        $stmt = $db->prepare('SELECT `boardID` FROM `tblNoticeboards` WHERE `siteID` = ? AND `isDefault` = 1 LIMIT 1');
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row === null ? null : (int) $row['boardID'];
    }

    /** The nine words the board has always offered, for a board with no categories yet. */
    public static function seedCategories(\mysqli $db, int $boardId, int $siteId): void
    {
        $order = 0;
        foreach (NoticeboardPosters::CATEGORIES as $name) {
            $order++;
            $ins = $db->prepare(
                'INSERT INTO `tblNoticeboardCategories` (`boardID`, `siteID`, `name`, `sortOrder`) '
                . 'SELECT ?, ?, ?, ? FROM DUAL WHERE NOT EXISTS '
                . '(SELECT 1 FROM `tblNoticeboardCategories` x WHERE x.`boardID` = ? AND x.`name` = ?)'
            );
            $ins->bind_param('iisiis', $boardId, $siteId, $name, $order, $boardId, $name);
            try {
                $ins->execute();
            } catch (\mysqli_sql_exception $e) {
                // A second request seeded the same word first: nothing to do.
            }
            $ins->close();
        }
    }

    /**
     * The board a request is about, or null when there is none to answer.
     *
     * `$raw` is whatever the request carried: nothing or an empty string means
     * the organisation's default board; a whole number of one to nine digits
     * names a board OF THIS ORGANISATION that is not archived; anything else,
     * and a number from another organisation, is null — the same answer, so a
     * stranger learns nothing about which numbers exist.
     *
     * @return array{boardID:int, siteID:int, name:string, kind:string, isDefault:int, audience:string, onPublicDoor:int, isArchived:int, sortOrder:int, colourWall:?string, colourHeading:?string, colourAccent:?string, colourText:?string}|null
     */
    public static function boardFor(\mysqli $db, int $siteId, mixed $raw): ?array
    {
        if (self::ready($db) === false) {
            return null;
        }
        if ($raw === null || $raw === '' || $raw === false) {
            $id = self::defaultBoardId($db, $siteId);
        } elseif ((is_string($raw) === true || is_int($raw) === true) && preg_match('/^\d{1,9}$/', (string) $raw) === 1) {
            $id = (int) $raw;
        } else {
            return null;
        }
        if ($id === null || $id <= 0) {
            return null;
        }
        $stmt = $db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM `tblNoticeboards` WHERE `boardID` = ? AND `siteID` = ? AND `isArchived` = 0'
        );
        $stmt->bind_param('ii', $id, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            return null;
        }
        $row['boardID']      = (int) $row['boardID'];
        $row['siteID']       = (int) $row['siteID'];
        $row['isDefault']    = (int) $row['isDefault'];
        $row['onPublicDoor'] = (int) $row['onPublicDoor'];
        $row['isArchived']   = (int) $row['isArchived'];
        $row['sortOrder']    = (int) $row['sortOrder'];
        return $row;
    }

    /**
     * The members' page address (a route, not yet an absolute address) that opens ONE notice on ITS OWN board:
     * `noticeboard?notice=p12` on the default board, `noticeboard?board=3&notice=p12` on another. A notice
     * shared onto a combined board therefore opens on the board it came from, in that board's colours
     * (#1257, P7). `$boardId` null means the default board.
     */
    public static function noticeRoute(?int $boardId, ?int $defaultBoardId, int $posterId): string
    {
        $own = ($boardId === null || $boardId <= 0 || $boardId === $defaultBoardId) ? '' : 'board=' . $boardId . '&';

        return 'noticeboard?' . $own . 'notice=p' . $posterId;
    }

    /**
     * Which board the PUBLIC DOOR (or a foyer screen) is asked about (#1257, P5).
     *
     * `$raw` is the `board` the request carried. Nothing means the organisation's
     * default board, so a snippet pasted before boards existed keeps working.
     * The answer is `ok` false — one refusal, the door's one 404 — for a number
     * that names no board of THIS organisation, an archived board, a board not
     * switched on for the door, and a board that is not open to every member.
     * Before migration 496 there are no boards: `ok` true with no board, and the
     * request's `board` is ignored exactly as it was before it existed.
     *
     * @return array{ok:bool, board:?array<string,mixed>}
     */
    public static function forDoor(\mysqli $db, int $siteId, mixed $raw): array
    {
        if (self::ready($db) === false) {
            return ['ok' => true, 'board' => null];
        }
        $board = self::boardFor($db, $siteId, $raw);
        if ($board === null || (int) $board['onPublicDoor'] !== 1 || $board['audience'] !== 'members') {
            return ['ok' => false, 'board' => null];
        }

        return ['ok' => true, 'board' => $board];
    }

    /**
     * The board a notice belongs to, from the number on the notice: none means
     * the organisation's default board (the one place that rule lives). Null
     * when that board is archived or gone.
     *
     * @return array<string,mixed>|null
     */
    public static function boardOfNotice(\mysqli $db, int $siteId, mixed $boardId): ?array
    {
        return self::boardFor($db, $siteId, $boardId === null || $boardId === '' ? null : (string) (int) $boardId);
    }

    /**
     * The boards a combined board draws from, as numbers: the ones its managers
     * listed. An empty list means "every board that has allowed notices out".
     *
     * @return list<int>
     */
    public static function sourcesOf(\mysqli $db, int $siteId, int $aggregateId): array
    {
        $stmt = $db->prepare('SELECT `sourceBoardID` FROM `tblNoticeboardAggregateSources` WHERE `aggregateBoardID` = ? AND `siteID` = ? ORDER BY `sourceBoardID`');
        $stmt->bind_param('ii', $aggregateId, $siteId);
        $stmt->execute();
        $out = array_map(static fn (array $r): int => (int) $r['sourceBoardID'], $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        $stmt->close();

        return $out;
    }

    /**
     * The words a board offers as categories, in order: the ones not archived.
     * An empty list means "use the nine the board has always offered".
     *
     * @return list<string>
     */
    public static function categoryNames(\mysqli $db, int $boardId, int $siteId): array
    {
        $stmt = $db->prepare(
            'SELECT `name` FROM `tblNoticeboardCategories` WHERE `boardID` = ? AND `siteID` = ? AND `isArchived` = 0 '
            . 'ORDER BY `sortOrder` ASC, `categoryID` ASC'
        );
        $stmt->bind_param('ii', $boardId, $siteId);
        $stmt->execute();
        $names = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $names[] = (string) $row['name'];
        }
        $stmt->close();
        return $names;
    }

    // =========================================================================
    // 3️⃣ Who may manage
    // =========================================================================

    /**
     * May this person make boards and choose who manages them? An
     * administrator of the organisation, or a holder of `noticeboard.manage`.
     * A board's own named manager is NOT enough (D-268): they could otherwise
     * name themselves manager of every board.
     */
    public static function mayManageBoards(\mysqli $db, int $userId, int $siteId): bool
    {
        if ($userId <= 0 || $siteId <= 0) {
            return false;
        }
        if (EventVisibility::isAdminOfSite($db, $userId, $siteId) === true) {
            return true;
        }
        // `false` for the global-administrator flag: one was answered just above, from the database.
        return Capabilities::allows($db, $userId, $siteId, Capabilities::NOTICEBOARD_MANAGE, false);
    }

    /**
     * May this person manage THIS board — add, change, pin and remove its
     * notices? The two grounds of `mayManageBoards()`, or being named as a
     * manager of this board while their account and membership are switched
     * on and the board is this organisation's and not archived.
     *
     * @param array{boardID:int, siteID:int}|null $board From `boardFor()`.
     */
    public static function mayManage(\mysqli $db, int $userId, int $siteId, ?array $board): bool
    {
        if ($board === null || (int) $board['siteID'] !== $siteId) {
            return false;
        }
        if (self::mayManageBoards($db, $userId, $siteId) === true) {
            return true;
        }
        if ($userId <= 0) {
            return false;
        }
        $boardId = (int) $board['boardID'];
        $stmt = $db->prepare(
            'SELECT 1 FROM `tblNoticeboardManagers` m '
            . 'JOIN `tblNoticeboards` b ON b.`boardID` = m.`boardID` AND b.`siteID` = m.`siteID` '
            . 'JOIN `tblUserSites` us ON us.`userID` = m.`userID` AND us.`siteID` = m.`siteID` '
            . 'JOIN `tblUsers` u ON u.`userID` = m.`userID` '
            . 'WHERE m.`boardID` = ? AND m.`siteID` = ? AND m.`userID` = ? '
            . 'AND us.`isActive` = 1 AND u.`isActive` = 1 AND b.`isArchived` = 0'
        );
        $stmt->bind_param('iii', $boardId, $siteId, $userId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row();
        $stmt->close();
        return $found !== null;
    }

    /**
     * May this person add and change notices ON this board? A manager of it,
     * and the board holds notices of its own — a combined board does not.
     *
     * @param array{boardID:int, siteID:int, kind:string}|null $board
     */
    public static function mayEditNotices(\mysqli $db, int $userId, int $siteId, ?array $board): bool
    {
        return $board !== null && $board['kind'] === 'board'
            && self::mayManage($db, $userId, $siteId, $board) === true;
    }

    // =========================================================================
    // 4️⃣ Who may see
    // =========================================================================

    /**
     * May this person open this board? `members`: anybody who belongs to the
     * organisation. `managers`: only its managers. `roles`: holders of any of
     * the chosen roles, and its managers. Managers always see their own board.
     * Anything that cannot be asked is no.
     *
     * @param array{boardID:int, siteID:int, audience:string}|null $board
     */
    public static function maySee(\mysqli $db, int $userId, int $siteId, ?array $board): bool
    {
        if ($board === null || (int) $board['siteID'] !== $siteId || $userId <= 0) {
            return false;
        }
        try {
            if ($board['audience'] === 'members') {
                return Site::isOwnOrganisation($userId, $siteId, $db) === true
                    || self::mayManage($db, $userId, $siteId, $board) === true;
            }
            if (self::mayManage($db, $userId, $siteId, $board) === true) {
                return true;
            }
            if ($board['audience'] !== 'roles') {
                return false;
            }
            $boardId = (int) $board['boardID'];
            $stmt = $db->prepare('SELECT `roleKey` FROM `tblNoticeboardAudienceRoles` WHERE `boardID` = ? AND `siteID` = ?');
            $stmt->bind_param('ii', $boardId, $siteId);
            $stmt->execute();
            $keys = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $keys[] = (string) $row['roleKey'];
            }
            $stmt->close();
            return Roles::hasAnyOf($db, $userId, $siteId, $keys);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Every board of the organisation this person may open, default first.
     *
     * @return list<array<string, mixed>>
     */
    public static function seeableBy(\mysqli $db, int $userId, int $siteId): array
    {
        $out = [];
        foreach (self::allBoards($db, $siteId) as $board) {
            if (self::maySee($db, $userId, $siteId, $board) === true) {
                $out[] = $board;
            }
        }
        return $out;
    }

    /**
     * Every board of the organisation this person may manage, default first.
     *
     * @return list<array<string, mixed>>
     */
    public static function manageableBy(\mysqli $db, int $userId, int $siteId): array
    {
        $out = [];
        foreach (self::allBoards($db, $siteId) as $board) {
            if (self::mayManage($db, $userId, $siteId, $board) === true) {
                $out[] = $board;
            }
        }
        return $out;
    }

    /** @return list<array<string, mixed>> Not archived, the default first. */
    private static function allBoards(\mysqli $db, int $siteId): array
    {
        if (self::ready($db) === false) {
            return [];
        }
        self::defaultBoardId($db, $siteId);
        $stmt = $db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM `tblNoticeboards` WHERE `siteID` = ? AND `isArchived` = 0 '
            . 'ORDER BY `isDefault` DESC, `sortOrder` ASC, `boardID` ASC'
        );
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as $i => $row) {
            $rows[$i]['boardID'] = (int) $row['boardID'];
            $rows[$i]['siteID']  = (int) $row['siteID'];
            $rows[$i]['isDefault']    = (int) $row['isDefault'];
            $rows[$i]['onPublicDoor'] = (int) $row['onPublicDoor'];
            $rows[$i]['isArchived']   = (int) $row['isArchived'];
            $rows[$i]['sortOrder']    = (int) $row['sortOrder'];
        }
        return $rows;
    }

    // =========================================================================
    // 5️⃣ Which notices
    // =========================================================================

    /**
     * The WHERE fragment that limits a query on the posters table to one board,
     * and the ONE place the empty board number is read: on the default board an
     * empty number counts, because it means "the default board".
     *
     * @param string                                  $alias The posters table's alias ('' for none).
     * @param array{boardID:int, isDefault:int}       $board From `boardFor()`.
     *
     * @return array{sql:string, types:string, params:list<int>} Begins with ' AND '.
     */
    public static function boardWhere(string $alias, array $board): array
    {
        $col = self::column($alias, 'boardID');
        if ((int) $board['isDefault'] === 1) {
            return ['sql' => ' AND (' . $col . ' = ? OR ' . $col . ' IS NULL)', 'types' => 'i', 'params' => [(int) $board['boardID']]];
        }
        return ['sql' => ' AND ' . $col . ' = ?', 'types' => 'i', 'params' => [(int) $board['boardID']]];
    }

    /**
     * What a combined board shows: a notice another board of the SAME
     * organisation has allowed out (`sharedOut`), that is live there (not
     * removed, not a draft, not a fallback, inside its show-from and
     * show-until days), whose board holds notices of its own, is not archived
     * and is open to every member. When the combined board lists sources,
     * only those; when it lists none, every eligible board. Read live, never
     * copied, so withdrawing the tick or archiving the board takes effect at
     * once. A combined board's own managers cannot set the tick.
     *
     * @param string                 $alias Posters table alias.
     * @param array{boardID:int}     $aggregate The combined board.
     * @param int                    $siteId The organisation.
     * @param string                 $today  The organisation's calendar day, Y-m-d.
     *
     * @return array{sql:string, types:string, params:list<int|string>} Begins with ' AND '.
     */
    public static function aggregateWhere(string $alias, array $aggregate, int $siteId, string $today): array
    {
        $p = self::column($alias, '');
        $aggId = (int) $aggregate['boardID'];
        $sql = ' AND ' . $p . '`siteID` = ? AND ' . $p . '`isDeleted` = 0 AND ' . $p . '`isDraft` = 0 AND ' . $p . '`isFallback` = 0 '
            . 'AND ' . $p . '`sharedOut` = 1 '
            . 'AND (' . $p . '`showFrom` IS NULL OR ' . $p . '`showFrom` <= ?) AND (' . $p . '`showUntil` IS NULL OR ' . $p . '`showUntil` >= ?) '
            . 'AND EXISTS (SELECT 1 FROM `tblNoticeboards` sb WHERE sb.`siteID` = ' . $p . '`siteID` AND sb.`kind` = \'board\' '
            . 'AND sb.`isArchived` = 0 AND sb.`audience` = \'members\' '
            . 'AND (sb.`boardID` = ' . $p . '`boardID` OR (' . $p . '`boardID` IS NULL AND sb.`isDefault` = 1)) '
            . 'AND (NOT EXISTS (SELECT 1 FROM `tblNoticeboardAggregateSources` s1 WHERE s1.`aggregateBoardID` = ? AND s1.`siteID` = ' . $p . '`siteID`) '
            . 'OR EXISTS (SELECT 1 FROM `tblNoticeboardAggregateSources` s2 WHERE s2.`aggregateBoardID` = ? AND s2.`siteID` = ' . $p . '`siteID` '
            . 'AND s2.`sourceBoardID` = sb.`boardID`)))';
        return ['sql' => $sql, 'types' => 'issii', 'params' => [$siteId, $today, $today, $aggId, $aggId]];
    }

    /**
     * 🔒 The condition "this notice's OWN board is open to every member and not archived" for a query over
     * the posters table (#1257, P5), for a screen that is NOT the public door (the foyer set to show every
     * notice): a notice on a managers-only or chosen-roles board, or on an archived one, never reaches it.
     * A notice with no board number belongs to the default board. Only call it when `ready()` is true.
     * The public door asks the stricter `PublicWebsite::posterWhere(..., true)`, which adds "on the door".
     *
     * @return string Begins with ' AND '.
     */
    public static function membersBoardSql(string $alias, bool $onDoorOnly = false): string
    {
        $p = self::column($alias, '');
        // 🚪 P7: a notice shared onto a combined board that is shown at the door is shown only if its OWN board is on the door.
        return ' AND EXISTS (SELECT 1 FROM `tblNoticeboards` mb WHERE mb.`siteID` = ' . $p . '`siteID` AND mb.`kind` = \'board\' '
            . 'AND mb.`isArchived` = 0 AND mb.`audience` = \'members\' ' . ($onDoorOnly === true ? 'AND mb.`onPublicDoor` = 1 ' : '')
            . 'AND (mb.`boardID` = ' . $p . '`boardID` OR (' . $p . '`boardID` IS NULL AND mb.`isDefault` = 1)))';
    }

    /**
     * What an ordinary reader sees of a board's notices: no draft, and only
     * inside the notice's show-from and show-until days. A manager reads the
     * manage section, which does not use this.
     *
     * @return array{sql:string, types:string, params:list<string>} Begins with ' AND '.
     */
    public static function readerWhere(string $alias, string $today): array
    {
        $p = self::column($alias, '');
        return [
            'sql'    => ' AND ' . $p . '`isDraft` = 0 AND (' . $p . '`showFrom` IS NULL OR ' . $p . '`showFrom` <= ?) '
                . 'AND (' . $p . '`showUntil` IS NULL OR ' . $p . '`showUntil` >= ?)',
            'types'  => 'ss',
            'params' => [$today, $today],
        ];
    }

    /**
     * A column name with an optional alias, both checked: an alias is a short
     * word, never anything a request supplied.
     */
    private static function column(string $alias, string $name): string
    {
        if ($alias !== '' && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,20}$/', $alias) !== 1) {
            throw new \InvalidArgumentException('Not a table alias.');
        }
        $prefix = $alias === '' ? '' : $alias . '.';
        return $name === '' ? $prefix : $prefix . '`' . $name . '`';
    }

    /**
     * The board a WRITE is about, judged once for save and upload.
     *
     * Before migration 496 has run there is one board and the callers keep
     * their old gate: the answer is `board` null with no refusal. After it, a
     * missing board name means the default board; a board that is not this
     * organisation's (or does not exist, or is archived) is the same 404; a
     * person (not an API key, whose authority is its scope) must manage it,
     * else 403; and a combined board refuses notices of its own with 422.
     *
     * @param bool $isSession True for a signed-in person, false for an API key.
     *
     * @return array{board:?array<string, mixed>, error:?string, status:int}
     */
    public static function boardForWrite(\mysqli $db, int $siteId, mixed $raw, bool $isSession, int $userId): array
    {
        if (self::ready($db) === false) {
            return ['board' => null, 'error' => null, 'status' => 200];
        }
        $board = self::boardFor($db, $siteId, $raw);
        if ($board === null) {
            return ['board' => null, 'error' => 'That noticeboard is not here.', 'status' => 404];
        }
        if ($isSession === true && self::mayManage($db, $userId, $siteId, $board) === false) {
            return ['board' => null, 'error' => 'Admin access required', 'status' => 403];
        }
        if ($board['kind'] !== 'board') {
            return ['board' => null, 'error' => 'A combined noticeboard holds no notices of its own. Choose one of the boards it draws from.', 'status' => 422];
        }
        return ['board' => $board, 'error' => null, 'status' => 200];
    }

    // =========================================================================
    // 6️⃣ Words for a refusal
    // =========================================================================

    /**
     * Why this person may not manage this board, in a sentence — or '' when they may.
     *
     * @param array{boardID:int, siteID:int}|null $board
     */
    public static function whyNotManage(\mysqli $db, int $userId, int $siteId, ?array $board): string
    {
        if ($board === null) {
            return 'That noticeboard is not here.';
        }
        return self::mayManage($db, $userId, $siteId, $board) === true
            ? ''
            : 'Only an administrator, or somebody named as a manager of this noticeboard, can change it.';
    }

    /**
     * Why this person may not open this board — or '' when they may.
     *
     * @param array{boardID:int, siteID:int, audience:string}|null $board
     */
    public static function whyNotSee(\mysqli $db, int $userId, int $siteId, ?array $board): string
    {
        if ($board === null) {
            return 'That noticeboard is not here.';
        }
        return self::maySee($db, $userId, $siteId, $board) === true ? '' : 'You cannot open this noticeboard.';
    }

    /** The signed-in account number, or 0 for nobody. The only method here that reads the session. */
    public static function sessionViewerId(): int
    {
        return Auth::check() === true ? (int) ($_SESSION['user_id'] ?? 0) : 0;
    }
}
