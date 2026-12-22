<?php
// Path: _core/NoticeboardManage.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboards: every write the manage section makes 🛠️ (#1257, P3 and P4)
 * -----------------------------------------------------------------------------
 * The manage pages (`web/_apps/noticeboard/manage/`) draw forms and hand the
 * answers here. This class is the ONE place that changes a board, its notices,
 * its categories and its managers from those pages; the pages never write.
 *
 * THE RULE EVERY WRITE FOLLOWS (#647). Opening the page and pressing the button
 * are two moments, and a person's rights may change between them (a manager is
 * removed, an administrator is demoted, a board is archived). So every write:
 *   1. opens a transaction;
 *   2. reads the BOARD's row `FOR UPDATE` — the one lock every write to a board
 *      takes, so a manager being removed and that manager's last press cannot
 *      overlap: whichever commits second sees the other;
 *   3. asks `NoticeboardBoards` again whether this person may do it, on facts
 *      read inside the transaction (`inBoard()` below is the only place that
 *      does steps 1 to 3);
 *   4. only then reads the notice or category it changes (also `FOR UPDATE`) and
 *      writes.
 * A lock taken outside a transaction is decoration; the lock is taken after
 * `begin_transaction()` and every path out either commits or rolls back.
 *
 * WHAT IT DOES NOT DECIDE. Who may do what is `NoticeboardBoards`; what a
 * notice may contain is `NoticeboardPosters::judge()`; a repeat or a run of
 * days is `NoticeboardSchedule` (its own page); who may put a notice on the
 * public website is `PublicWebsite`. This class asks them and never copies
 * their rules.
 *
 * WORDS. Every answer carries a plain sentence in `message` that is true of
 * what happened. Activity-log lines carry numbers and fixed words only (never
 * a title, a category or a board name, which a person typed).
 *
 * KNOWN LIMIT, SAID PLAINLY. `api/save.php` reads a board's categories BEFORE
 * its own transaction, so a notice saved at the very moment its category is
 * archived could land in an archived category. The word is still on the notice
 * and still shown; the manage categories page lists it as "in use".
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

final class NoticeboardManage
{
    /** The most boards one organisation may have (a ceiling so a form cannot make them for ever). */
    public const MAX_BOARDS = 50;

    /** The most categories one board may have. */
    public const MAX_CATEGORIES = 30;

    /** The most people named as managers of one board. */
    public const MAX_MANAGERS = 100;

    /** What a notice's flags are called on the manage page, and the column each one is. */
    public const FLAGS = [
        'pinned'   => ['column' => 'isPinned',   'on' => 'pinned',                         'off' => 'unpinned'],
        'shared'   => ['column' => 'sharedOut',  'on' => 'offered to the combined board',  'off' => 'no longer offered to the combined board'],
        'fallback' => ['column' => 'isFallback', 'on' => 'marked as a fallback notice',    'off' => 'no longer a fallback notice'],
        'draft'    => ['column' => 'isDraft',    'on' => 'made a draft',                   'off' => 'published'],
    ];

    // =========================================================================
    // 1️⃣ The page's own start-up and small shared pieces
    // =========================================================================

    /**
     * Answer "not found" and stop. ONE answer for a board or notice that does
     * not exist, is another organisation's, or is not this person's to open.
     */
    public static function notFound(string $what = 'Noticeboard'): never
    {
        http_response_code(404);
        exit($what . ' not found');
    }

    /**
     * What every manage page needs first: a signed-in person, the storage in
     * place (before migration 496 there is nothing to manage), and the
     * organisation and account numbers.
     *
     * @return array{siteId:int, userId:int}
     */
    public static function start(\mysqli $db): array
    {
        Auth::ensureSession();
        Auth::requireLogin();
        if (NoticeboardBoards::ready($db) === false) {
            self::notFound();
        }
        $userId = NoticeboardBoards::sessionViewerId();
        if ($userId <= 0) {
            self::notFound();
        }
        return ['siteId' => Site::id(), 'userId' => $userId];
    }

    /**
     * A whole number of one to nine digits from a request field, or 0.
     */
    public static function number(mixed $raw): int
    {
        return (is_string($raw) === true && preg_match('/^\d{1,9}$/', $raw) === 1) ? (int) $raw : 0;
    }

    /**
     * A typed word or short line: trimmed, inner runs of spaces made single,
     * no control characters, valid text, 1 to `$max` characters. Null when it
     * is none of those. A name is judged here and never trimmed quietly to fit
     * (#668: a number or word somebody typed is refused with a reason).
     */
    public static function cleanWord(mixed $raw, int $max): ?string
    {
        if (is_string($raw) === false) {
            return null;
        }
        if (preg_match('//u', $raw) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $raw) === 1) {
            return null;
        }
        $word = trim((string) preg_replace('/\s+/u', ' ', $raw));
        $len  = mb_strlen($word);
        return ($len >= 1 && $len <= $max) ? $word : null;
    }

    /**
     * A calendar day typed as `YYYY-MM-DD`: '' gives null (no limit), a real
     * day gives itself, anything else gives false. Checked as text and with
     * checkdate(), never `strtotime()` (#777).
     */
    public static function day(mixed $raw): string|false|null
    {
        if (is_string($raw) === false) {
            return false;
        }
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) !== 1
            || (int) $m[1] < 1000
            || checkdate((int) $m[2], (int) $m[3], (int) $m[1]) === false
        ) {
            return false;
        }
        return $raw;
    }

    /** A flash message for the next page. */
    public static function flash(string $message, string $type): void
    {
        $_SESSION['flash_msg']  = $message;
        $_SESSION['flash_type'] = $type;
    }

    /** The waiting flash message as a Bootstrap alert, taken out of the session ('' for none). */
    public static function takeFlash(): string
    {
        if (isset($_SESSION['flash_msg']) === false) {
            return '';
        }
        $type = in_array($_SESSION['flash_type'] ?? '', ['success', 'danger', 'warning', 'info'], true) === true ? (string) $_SESSION['flash_type'] : 'info';
        $html = '<div class="alert alert-' . $type . '" role="status">' . htmlspecialchars((string) $_SESSION['flash_msg'], ENT_QUOTES, 'UTF-8') . '</div>';
        unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
        return $html;
    }

    /**
     * The board a manage page is about, read from `$source` (`$_GET` or `$_POST`).
     * A missing number means the default board for reading; `$explicit` makes a
     * missing number an answer of null, so a write never lands on the default
     * board by accident.
     *
     * @param array<string,mixed> $source
     * @return array<string,mixed>|null
     */
    public static function boardFrom(\mysqli $db, int $siteId, array $source, bool $explicit): ?array
    {
        $raw = $source['board'] ?? null;
        if ($explicit === true && (is_string($raw) === false || preg_match('/^\d{1,9}$/', $raw) !== 1)) {
            return null;
        }
        return NoticeboardBoards::boardFor($db, $siteId, $raw);
    }

    /** The `?board=` part of an address for a board ('' for the default board). */
    public static function boardQuery(array $board): string
    {
        return (int) $board['isDefault'] === 1 ? '' : '?board=' . (int) $board['boardID'];
    }

    /** The manage address of a board's notices page. */
    public static function boardUrl(array $board): string
    {
        return Site::url('noticeboard/manage/board') . '?board=' . (int) $board['boardID'];
    }

    // =========================================================================
    // 2️⃣ The one transaction every board write goes through
    // =========================================================================

    /**
     * Run `$work` inside a transaction that holds the board's row lock, after
     * asking again whether this person may do it (#647).
     *
     * `$level` is `notices` (an administrator, a holder of the capability, or a
     * named manager of THIS board, and the board holds notices) or `boards` (an
     * administrator or a holder of the capability only).
     *
     * `$work` receives the board row as read under the lock and returns
     * `['ok' => bool, 'message' => string, 'data' => mixed]`; a false `ok`
     * rolls everything back. Any exception rolls back and is thrown again.
     *
     * @param callable(array<string,mixed>):array{ok:bool, message:string, data?:mixed} $work
     * @return array{ok:bool, message:string, status:int, data?:mixed}
     */
    public static function inBoard(\mysqli $db, int $userId, int $siteId, int $boardId, string $level, callable $work, bool $allowArchived = false): array
    {
        $db->begin_transaction();
        try {
            $board = self::readBoard($db, $siteId, $boardId, true, $allowArchived);
            if ($board === null) {
                $db->rollback();
                return ['ok' => false, 'message' => 'That noticeboard is not here.', 'status' => 404];
            }
            $may = $level === 'boards'
                ? NoticeboardBoards::mayManageBoards($db, $userId, $siteId)
                : NoticeboardBoards::mayEditNotices($db, $userId, $siteId, $board);
            if ($may === false) {
                $db->rollback();
                return ['ok' => false, 'message' => 'You may not do that on this noticeboard (your access may have changed).', 'status' => 403];
            }
            $result = $work($board);
            if ($result['ok'] !== true) {
                $db->rollback();
                return $result + ['status' => 422];
            }
            $db->commit();
            return $result + ['status' => 200];
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }
    }

    /**
     * One board of this organisation by number, with every column typed.
     *
     * @return array<string,mixed>|null
     */
    public static function readBoard(\mysqli $db, int $siteId, int $boardId, bool $lock, bool $allowArchived = false): ?array
    {
        $stmt = $db->prepare(
            'SELECT ' . NoticeboardBoards::COLUMNS . ' FROM `tblNoticeboards` WHERE `boardID` = ? AND `siteID` = ?'
            . ($allowArchived === true ? '' : ' AND `isArchived` = 0') . ($lock === true ? ' FOR UPDATE' : '')
        );
        $stmt->bind_param('ii', $boardId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            return null;
        }
        foreach (['boardID', 'siteID', 'isDefault', 'onPublicDoor', 'isArchived', 'sortOrder'] as $k) {
            $row[$k] = (int) $row[$k];
        }
        return $row;
    }

    /**
     * One live notice of a board, read under a lock. The board part is the
     * one `NoticeboardBoards::boardWhere()` writes, so a number from another
     * board is "not on this board".
     *
     * @param array<string,mixed> $board
     * @return array<string,mixed>|null
     */
    private static function lockPoster(\mysqli $db, int $siteId, array $board, int $posterId, bool $includeDeleted = false): ?array
    {
        $bw  = NoticeboardBoards::boardWhere('', $board);
        $sql = 'SELECT `posterID`, `title`, `revision`, `eventID`, `scheduleType`, `isPinned`, `sharedOut`, `isFallback`, `isDraft`, `showOnWebsite`, `sortOrder`, `isDeleted`, `showFrom`, `showUntil` '
            . 'FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ?' . $bw['sql']
            . ($includeDeleted === true ? '' : ' AND `isDeleted` = 0') . ' FOR UPDATE';
        $stmt = $db->prepare($sql);
        $stmt->bind_param('ii' . $bw['types'], $posterId, $siteId, ...$bw['params']);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row;
    }

    // =========================================================================
    // 3️⃣ Notices: flags, order, show-from and show-until, removal
    // =========================================================================

    /**
     * Switch one of a notice's marks on or off (see `FLAGS`).
     *
     * Pinning puts the notice LAST among the pinned ones, so it never jumps
     * ahead of an order somebody chose. A notice's revision is not moved:
     * these columns are ones the board's own editor never sends, and moving
     * the revision would make an open board's next save look like a clash.
     *
     * `$was` is what the person's page SHOWED for this mark (null = the caller
     * does not say, the mark is simply set). When it is given and the stored
     * mark is no longer that, somebody else changed it meanwhile: if it is
     * already what this person wants nothing is written, otherwise the change is
     * refused, so a stale page can never undo another manager's work (#1257).
     *
     * @return array{ok:bool, message:string, status:int}
     */
    public static function setFlag(\mysqli $db, int $userId, int $siteId, int $boardId, int $posterId, string $flag, bool $on, ?bool $was = null): array
    {
        if (isset(self::FLAGS[$flag]) === false) {
            return ['ok' => false, 'message' => 'That is not something a notice can be marked as.', 'status' => 422];
        }
        $meta = self::FLAGS[$flag];
        $out  = self::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $siteId, $posterId, $flag, $on, $meta, $was): array {
            $poster = self::lockPoster($db, $siteId, $board, $posterId);
            if ($poster === null) {
                return ['ok' => false, 'message' => 'That notice is not on this board (it may have been removed).'];
            }
            // ✋ #1257 B4: a member's suggestion becomes a live notice ONLY by being approved (it carries a private picture
            //    and the member's words); publishing it through this mark would skip that and leave it half-finished.
            if ($flag === 'draft' && NoticeboardSuggestions::isSuggestion($db, $siteId, $posterId) === true) {
                return ['ok' => false, 'message' => NoticeboardSuggestions::approveElsewhereWords()];
            }
            // 📅 #1257 PE: an event's notice ends WITH its event; a fallback notice stays up after ending, which would defeat that.
            if ($flag === 'fallback' && $on === true && $poster['eventID'] !== null) {
                return ['ok' => false, 'message' => NoticeboardEvents::fallbackWords()];
            }
            $value = $on === true ? 1 : 0;
            $column = $meta['column'];
            if ($was !== null && (int) $poster[$column] !== ($was === true ? 1 : 0)) {
                // Somebody else changed this mark since the page was drawn.
                if ((int) $poster[$column] === $value) {
                    return ['ok' => true, 'message' => 'The notice is already ' . ($on === true ? $meta['on'] : $meta['off']) . '.', 'data' => (string) $poster['title']];
                }
                return ['ok' => false, 'message' => 'Someone else changed this notice (' . $flag . ') since you opened the page, so that mark was not changed. Reload the page and look again.'];
            }
            if ($flag === 'pinned' && $on === true) {
                $bw   = NoticeboardBoards::boardWhere('', $board);
                $next = $db->prepare(
                    'SELECT COALESCE(MAX(`sortOrder`), 0) + 1 AS `n` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0 AND `isPinned` = 1' . $bw['sql']
                );
                $next->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
                $next->execute();
                $order = (int) $next->get_result()->fetch_assoc()['n'];
                $next->close();
                $upd = $db->prepare('UPDATE `tblNoticeboardPosters` SET `isPinned` = 1, `sortOrder` = ? WHERE `posterID` = ? AND `siteID` = ?');
                $upd->bind_param('iii', $order, $posterId, $siteId);
            } else {
                // The column name is one of four fixed words from FLAGS, never a request value.
                $upd = $db->prepare('UPDATE `tblNoticeboardPosters` SET `' . $column . '` = ? WHERE `posterID` = ? AND `siteID` = ?');
                $upd->bind_param('iii', $value, $posterId, $siteId);
            }
            $upd->execute();
            $upd->close();
            return ['ok' => true, 'message' => 'The notice is now ' . ($on === true ? $meta['on'] : $meta['off']) . '.', 'data' => (string) $poster['title']];
        });
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardNoticeChanged', 'Notice #' . $posterId . ' on board #' . $boardId . ': ' . $flag . ' set to ' . ($on === true ? '1' : '0') . '.', $userId);
        }
        return $out;
    }

    /**
     * Is this pinned notice one the manage page lists under "Pinned"? An ended
     * notice and a fallback notice are listed in their own groups, so they must
     * not count when somebody moves a notice up or down (the page and `move()`
     * both ask this, so the buttons and the move agree).
     *
     * @param array<string,mixed> $row A row holding the poster and schedule columns.
     */
    public static function isVisiblyPinned(array $row, string $zone): bool
    {
        if ((int) $row['isPinned'] !== 1 || (int) $row['isFallback'] === 1) {
            return false;
        }
        return NoticeboardSchedule::state($row, $zone)['ended'] !== true;
    }

    /**
     * Move a PINNED notice one place up or down among the pinned ones. The
     * unpinned notices follow their dates, so they have no order to change.
     *
     * Every pinned notice is read under the lock and renumbered 1, 2, 3 ... in
     * the order they stand, then the two swap: that also repairs equal numbers
     * (two notices made at the same moment) so the swap always changes
     * something.
     *
     * @return array{ok:bool, message:string, status:int}
     */
    public static function move(\mysqli $db, int $userId, int $siteId, int $boardId, int $posterId, string $direction): array
    {
        if ($direction !== 'up' && $direction !== 'down') {
            return ['ok' => false, 'message' => 'Choose up or down.', 'status' => 422];
        }
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $siteId, $posterId, $direction): array {
            $bw   = NoticeboardBoards::boardWhere('', $board);
            $stmt = $db->prepare(
                'SELECT ' . NoticeboardPosters::COLUMNS . ', ' . NoticeboardPosters::SCHEDULE_COLUMNS . ' FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0 AND `isPinned` = 1' . $bw['sql']
                . ' ORDER BY `sortOrder` ASC, `posterID` ASC FOR UPDATE'
            );
            $stmt->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
            $stmt->execute();
            $all = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            // Only the notices the page lists under "Pinned" count: an ended or fallback notice is listed in another group.
            $zone = Site::timezone($siteId);
            $rows = array_values(array_filter($all, static fn (array $r): bool => self::isVisiblyPinned($r, $zone)));
            $ids = array_map(static fn (array $r): int => (int) $r['posterID'], $rows);
            $at  = array_search($posterId, $ids, true);
            if ($at === false) {
                return ['ok' => false, 'message' => 'Only a pinned notice can be moved. Pin it first.'];
            }
            $to = $direction === 'up' ? $at - 1 : $at + 1;
            if ($to < 0 || $to >= count($ids)) {
                return ['ok' => false, 'message' => 'It is already ' . ($direction === 'up' ? 'first' : 'last') . ' among the pinned notices.'];
            }
            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
            $upd = $db->prepare('UPDATE `tblNoticeboardPosters` SET `sortOrder` = ? WHERE `posterID` = ? AND `siteID` = ?');
            // Renumber the whole stored pinned list, the hidden ones keeping their place after the visible ones' swap.
            $visible = $ids;
            $hidden  = array_values(array_map(static fn (array $r): int => (int) $r['posterID'], array_filter($all, static fn (array $r): bool => self::isVisiblyPinned($r, $zone) === false)));
            $ids     = array_merge($visible, $hidden);
            foreach ($ids as $i => $id) {
                $place = $i + 1;
                $upd->bind_param('iii', $place, $id, $siteId);
                $upd->execute();
            }
            $upd->close();
            return ['ok' => true, 'message' => 'Moved ' . $direction . '.'];
        });
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardNoticeChanged', 'Notice #' . $posterId . ' on board #' . $boardId . ' moved ' . $direction . '.', $userId);
        }
        return $out;
    }

    /**
     * Set the first and last day a notice is shown on its board. Both are
     * optional; the last day may not be before the first.
     *
     * `$rawWas` is what the page SHOWED (`['from' => ..., 'until' => ...]`; null
     * = not said). When given, only the day the person really changed is
     * written, and a day somebody else changed meanwhile is refused rather than
     * overwritten; the other day is left exactly as stored (#1257).
     *
     * @param array{from:mixed,until:mixed}|null $rawWas
     * @return array{ok:bool, message:string, status:int}
     */
    public static function setDates(\mysqli $db, int $userId, int $siteId, int $boardId, int $posterId, mixed $rawFrom, mixed $rawUntil, ?array $rawWas = null): array
    {
        $from  = self::day($rawFrom);
        $until = self::day($rawUntil);
        if ($from === false || $until === false) {
            return ['ok' => false, 'message' => 'A day must be a real date, written like 2027-03-14 (or left empty for no limit).', 'status' => 422];
        }
        $was = null;
        if ($rawWas !== null) {
            $was = ['from' => self::day($rawWas['from']), 'until' => self::day($rawWas['until'])];
            if ($was['from'] === false || $was['until'] === false) {
                return ['ok' => false, 'message' => 'The page sent a day that is not a real date, so nothing was changed.', 'status' => 422];
            }
        }
        if ($was === null && $from !== null && $until !== null && $until < $from) {
            return ['ok' => false, 'message' => 'The last day cannot be before the first day.', 'status' => 422];
        }
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $siteId, $posterId, $from, $until, $was): array {
            $poster = self::lockPoster($db, $siteId, $board, $posterId);
            if ($poster === null) {
                return ['ok' => false, 'message' => 'That notice is not on this board (it may have been removed).'];
            }
            if ($was !== null) {
                // Judge each day on what is stored NOW, read under the lock.
                $stored = ['from' => $poster['showFrom'] === null ? null : (string) $poster['showFrom'], 'until' => $poster['showUntil'] === null ? null : (string) $poster['showUntil']];
                $new    = ['from' => $from, 'until' => $until];
                $final  = $stored;
                $clash  = false;
                foreach (['from', 'until'] as $k) {
                    if ($new[$k] === $was[$k]) {
                        continue; // this person did not touch it: leave whatever is stored
                    }
                    if ($stored[$k] !== $was[$k] && $stored[$k] !== $new[$k]) {
                        $clash = true;
                    }
                    $final[$k] = $new[$k];
                }
                if ($clash === true) {
                    return ['ok' => false, 'message' => 'Someone else changed the first or last day of this notice since you opened the page, so the days were not changed. Reload the page and look again.'];
                }
                if ($final === $stored) {
                    return ['ok' => true, 'message' => 'The days were already as you wanted.'];
                }
                if ($final['from'] !== null && $final['until'] !== null && $final['until'] < $final['from']) {
                    return ['ok' => false, 'message' => 'The last day cannot be before the first day.'];
                }
                $from  = $final['from'];
                $until = $final['until'];
            }
            $upd = $db->prepare('UPDATE `tblNoticeboardPosters` SET `showFrom` = ?, `showUntil` = ? WHERE `posterID` = ? AND `siteID` = ?');
            $upd->bind_param('ssii', $from, $until, $posterId, $siteId);
            $upd->execute();
            $upd->close();
            return ['ok' => true, 'message' => $from === null && $until === null ? 'The notice has no first or last day now.' : 'The first and last day were saved.'];
        });
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardNoticeChanged', 'Notice #' . $posterId . ' on board #' . $boardId . ': show-from and show-until set.', $userId);
        }
        return $out;
    }

    /**
     * Tick or untick "show on the public website" for one notice, for somebody
     * who may choose what is on the website. The judgement is
     * `PublicWebsite::judgePosterFields()`, asked on the values read under the
     * lock; the website's own first and last days are left to its own page.
     *
     * @return array{ok:bool, message:string, status:int}
     */
    public static function setWebsite(\mysqli $db, int $userId, int $siteId, int $boardId, int $posterId, bool $on): array
    {
        $changes = [];
        $title   = '';
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $userId, $siteId, $posterId, $on, &$changes, &$title): array {
            $bw   = NoticeboardBoards::boardWhere('', $board);
            $stmt = $db->prepare(
                'SELECT `posterID`, `title`, `showOnWebsite`, `websiteFrom`, `websiteUntil` FROM `tblNoticeboardPosters` '
                . 'WHERE `posterID` = ? AND `siteID` = ? AND `isDeleted` = 0' . $bw['sql'] . ' FOR UPDATE'
            );
            $stmt->bind_param('ii' . $bw['types'], $posterId, $siteId, ...$bw['params']);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row === null) {
                return ['ok' => false, 'message' => 'That notice is not on this board (it may have been removed).'];
            }
            // 🔒 #1257 B4 fix 1: a member's unfinished suggestion is not a notice yet, so it cannot be put on the website.
            if ($on === true && NoticeboardSuggestions::isSuggestion($db, $siteId, $posterId) === true) {
                return ['ok' => false, 'message' => NoticeboardSuggestions::approveElsewhereWords()];
            }
            // 🔒 #1257 (P5): only a notice of a board open to EVERY member may be put on the public website.
            //    Switching OFF is always allowed. Judged on the board row read under this transaction's lock.
            if ($on === true && (string) $board['audience'] !== 'members') {
                return ['ok' => false, 'message' => 'This noticeboard is not open to every member, so none of its notices can go on the public website.'];
            }
            // 📅 #1257 PE: a notice built from an event goes on the public website only while the event itself is on it.
            if ($on === true) {
                $whyNot = NoticeboardEvents::whyNotOnWebsite($db, $siteId, $posterId);
                if ($whyNot !== '') {
                    return ['ok' => false, 'message' => $whyNot];
                }
            }
            // Asked again here, inside the transaction, on the person's rights as they stand now.
            $judged = PublicWebsite::judgePosterFields(['showOnWebsite' => $on === true ? '1' : '0'], $row, PublicWebsite::mayPublish($db, $userId, $siteId));
            if ($judged['ok'] !== true) {
                return ['ok' => false, 'message' => (string) $judged['reason']];
            }
            $title = (string) $row['title'];
            if ($judged['changed'] === true) {
                $v   = $judged['values'];
                $upd = $db->prepare('UPDATE `tblNoticeboardPosters` SET `showOnWebsite` = ?, `websiteFrom` = ?, `websiteUntil` = ?, `updatedByID` = ? WHERE `posterID` = ? AND `siteID` = ?');
                $upd->bind_param('issiii', $v['showOnWebsite'], $v['websiteFrom'], $v['websiteUntil'], $userId, $posterId, $siteId);
                $upd->execute();
                $upd->close();
                $changes = $judged['changes'];
            }
            return ['ok' => true, 'message' => $judged['changed'] === true ? 'The notice is ' . ($on === true ? 'now' : 'no longer') . ' on the public website.' : 'Nothing was different, so nothing changed.'];
        });
        if ($out['ok'] === true && $changes !== []) {
            PublicWebsite::recordPosterChange($posterId, $title, $changes, $userId, 'Noticeboard, Manage');
        }
        return $out;
    }

    /**
     * Take a notice off the board and the public website, exactly as
     * `api/save.php` does: soft delete, website tick cleared, the time noted,
     * the version moved. The version the person was looking at must still be
     * the stored one, so somebody else's change is never thrown away unseen.
     *
     * @return array{ok:bool, message:string, status:int}
     */
    public static function remove(\mysqli $db, int $userId, int $siteId, int $boardId, int $posterId, int $revision): array
    {
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $userId, $siteId, $posterId, $revision): array {
            $poster = self::lockPoster($db, $siteId, $board, $posterId, true);
            if ($poster === null) {
                return ['ok' => false, 'message' => 'That notice is not on this board.'];
            }
            if ((int) $poster['isDeleted'] === 1) {
                return ['ok' => false, 'message' => 'This notice was removed by someone else already.'];
            }
            if ((int) $poster['revision'] !== $revision) {
                return ['ok' => false, 'message' => 'Someone else changed this notice since you opened this page, so it was not removed. Look at it again first.'];
            }
            $bw  = NoticeboardBoards::boardWhere('', $board);
            $del = $db->prepare(
                'UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1, `showOnWebsite` = 0, `deletedAt` = UTC_TIMESTAMP(), '
                // 🔗 D-285: removing a notice switches its picture share link off; putting it back does not switch it on again.
                . (NoticeboardMedia::hasShareColumn($db) === true ? '`mediaShareToken` = NULL, ' : '')
                . '`revision` = `revision` + 1, `updatedByID` = ? WHERE `posterID` = ? AND `siteID` = ?' . $bw['sql'] . ' AND `isDeleted` = 0 AND `revision` = ?'
            );
            $del->bind_param('iii' . $bw['types'] . 'i', $userId, $posterId, $siteId, ...[...$bw['params'], $revision]);
            $del->execute();
            $done = $del->affected_rows;
            $del->close();
            if ($done !== 1) {
                return ['ok' => false, 'message' => 'Someone else changed this notice since you opened this page, so it was not removed.'];
            }
            return ['ok' => true, 'message' => 'The notice was removed from the board and the public website.'];
        });
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardNoticeRemoved', 'Notice #' . $posterId . ' removed from board #' . $boardId . '.', $userId);
            NoticeboardMedia::cleanupOrphans($siteId);
        }
        return $out;
    }

    /**
     * 🔗 Switch the share link for one notice's picture or video on or off (D-285). Anybody holding the link can
     * see THAT notice's own picture or video, even outside the board's audience. Done inside the board's lock
     * with the right to edit notices asked again (#647). Switching on always mints a NEW token, so a link given
     * out before and switched off since stays dead. Offered only for an image or video notice whose file is one
     * of this portal's own uploads. Nothing here changes the notice's version: the link is not part of its words.
     *
     * @return array{ok:bool, message:string, status:int, data?:mixed}
     */
    public static function setMediaShare(\mysqli $db, int $userId, int $siteId, int $boardId, int $posterId, bool $on): array
    {
        if (NoticeboardMedia::hasShareColumn($db) === false) {
            return ['ok' => false, 'message' => 'Share links are available after the database upgrade has been run.', 'status' => 422];
        }
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $siteId, $posterId, $on): array {
            $bw  = NoticeboardBoards::boardWhere('', $board);
            $sel = $db->prepare(
                'SELECT `mediaType`, `mediaUrl` FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ? AND `isDeleted` = 0'
                . $bw['sql'] . ' FOR UPDATE'
            );
            $sel->bind_param('ii' . $bw['types'], $posterId, $siteId, ...$bw['params']);
            $sel->execute();
            $row = $sel->get_result()->fetch_assoc();
            $sel->close();
            if ($row === null) {
                return ['ok' => false, 'message' => 'That notice is not on this board.'];
            }
            $token = null;
            if ($on === true) {
                if (in_array((string) $row['mediaType'], ['image', 'video'], true) === false
                    || NoticeboardMedia::extractStoredName((string) $row['mediaUrl']) === null) {
                    return ['ok' => false, 'message' => 'Only a notice with a picture or video uploaded to this portal can have a share link.'];
                }
                $token = NoticeboardMedia::newShareToken();
            }
            $upd = $db->prepare(
                'UPDATE `tblNoticeboardPosters` SET `mediaShareToken` = ? WHERE `posterID` = ? AND `siteID` = ?' . $bw['sql'] . ' AND `isDeleted` = 0'
            );
            $upd->bind_param('sii' . $bw['types'], $token, $posterId, $siteId, ...$bw['params']);
            $upd->execute();
            $upd->close();

            return ['ok' => true, 'message' => $on === true ? 'The share link is on.' : 'The share link is off.', 'data' => $token];
        });
        if ($out['ok'] === true) {
            // 📝 Numbers only (D-138): never the token or the file name.
            Logger::activity('NoticeboardNoticeChanged', 'Notice #' . $posterId . ' on board #' . $boardId . ': picture share link switched ' . ($on === true ? 'on' : 'off') . '.', $userId);
        }

        return $out;
    }

    /** How many days a removed notice can be put back (the same 30 days its picture is kept, `NoticeboardMedia`). */
    public const PUT_BACK_DAYS = 30;

    /**
     * 🗑️↩️ #1257 (B3, item 18): the notices removed from this board in the last 30 days, newest first, for the
     * manage page's "Recently removed" list. A member's waiting suggestion never appears (it is not a removed
     * notice), and a notice removed before migration 308 (no recorded moment) is not offered.
     *
     * @param array<string,mixed> $board
     * @return list<array<string,mixed>> posterID, title, category, deletedAt (UTC), isDraft.
     */
    public static function recentlyRemoved(\mysqli $db, int $siteId, array $board): array
    {
        $bw  = NoticeboardBoards::boardWhere('', $board);
        $sug = NoticeboardSuggestions::ready($db) === true ? ' AND `suggestState` IS NULL' : '';
        $stmt = $db->prepare(
            'SELECT `posterID`, `title`, `category`, `deletedAt`, `isDraft` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 1'
            . ' AND `deletedAt` IS NOT NULL AND `deletedAt` >= (UTC_TIMESTAMP() - INTERVAL ' . self::PUT_BACK_DAYS . ' DAY)'
            . $bw['sql'] . $sug . ' ORDER BY `deletedAt` DESC, `posterID` DESC LIMIT 50'
        );
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $rows;
    }

    /**
     * 🗑️↩️ Put a removed notice back (#1257, B3, item 18). Rights are asked again under the board's lock (#647).
     *
     * WHAT COMES BACK: the notice exactly as it was removed, EXCEPT that it is NOT on the public website (removal
     * switched that off, and putting back never switches it on: ticking it again is a deliberate act on the website
     * page) and that it is a draft only if it was one (it is published only if it was). Its version moves on, so a
     * board page still open on the old state asks again before it saves over it.
     *
     * `$revision` is the version the removal left (the removal's own answer carries it), or 0 when the caller
     * (the manage list) does not hold one: with a number given, a notice changed since is refused, not overwritten.
     * Only a notice removed within the last 30 days, and not a member's suggestion, is offered back.
     *
     * @return array{ok:bool, message:string, status:int}
     */
    public static function restore(\mysqli $db, int $userId, int $siteId, int $boardId, int $posterId, int $revision = 0): array
    {
        $title = '';
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $userId, $siteId, $posterId, $revision, &$title): array {
            $poster = self::lockPoster($db, $siteId, $board, $posterId, true);
            if ($poster === null) {
                return ['ok' => false, 'message' => 'That notice is not on this board.', 'status' => 404];
            }
            if ((int) $poster['isDeleted'] !== 1) {
                return ['ok' => false, 'message' => 'That notice is already on the board.', 'status' => 409];
            }
            if ($revision > 0 && (int) $poster['revision'] !== $revision) {
                return ['ok' => false, 'message' => 'Someone else changed this notice since it was removed, so it was not put back. Look at the list again.', 'status' => 409];
            }
            // A member's waiting suggestion is not a removed notice: it has its own page.
            if (NoticeboardSuggestions::ready($db) === true) {
                $q = $db->prepare('SELECT `suggestState`, `deletedAt` FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ?');
                $q->bind_param('ii', $posterId, $siteId);
                $q->execute();
                $extra = $q->get_result()->fetch_assoc();
                $q->close();
                if ($extra !== null && $extra['suggestState'] !== null) {
                    return ['ok' => false, 'message' => 'That notice is not on this board.', 'status' => 404];
                }
            }
            $bw  = NoticeboardBoards::boardWhere('', $board);
            $up  = $db->prepare(
                'UPDATE `tblNoticeboardPosters` SET `isDeleted` = 0, `deletedAt` = NULL, `showOnWebsite` = 0, '
                . '`revision` = `revision` + 1, `updatedByID` = ? WHERE `posterID` = ? AND `siteID` = ?' . $bw['sql']
                . ' AND `isDeleted` = 1 AND `deletedAt` IS NOT NULL AND `deletedAt` >= (UTC_TIMESTAMP() - INTERVAL ' . self::PUT_BACK_DAYS . ' DAY)'
            );
            $up->bind_param('iii' . $bw['types'], $userId, $posterId, $siteId, ...$bw['params']);
            $up->execute();
            $done = $up->affected_rows;
            $up->close();
            if ($done !== 1) {
                return ['ok' => false, 'message' => 'That notice was removed more than ' . self::PUT_BACK_DAYS . ' days ago, so it cannot be put back.', 'status' => 409];
            }
            $title = (string) $poster['title'];

            return [
                'ok'      => true,
                'status'  => 200,
                'message' => (int) $poster['isDraft'] === 1
                    ? 'The notice was put back as a draft. It is not on the public website.'
                    : 'The notice was put back on the board. It is not on the public website: tick it there again if you want it.',
                'data'    => (int) $poster['revision'] + 1,
            ];
        });
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardNoticeRestored', 'Notice #' . $posterId . ' put back on board #' . $boardId . '.', $userId);
        }

        return $out;
    }

    // =========================================================================
    // 4️⃣ Notices: adding and changing one from the manage form
    // =========================================================================

    /**
     * Add a notice (`$posterId` 0) or change one, from values
     * `NoticeboardPosters::judge()` has already accepted.
     *
     * Saving from this form leaves a repeat or a run of days exactly as it is
     * unless the form chose a one-off date or a weekly day (the schedule page
     * is the only place that makes or changes a rich schedule). A new notice
     * cannot claim one. `$draft` is the form's own tick; `null` leaves it.
     *
     * @param array<string,mixed> $v        `judge()`'s `values`.
     * @return array{ok:bool, message:string, status:int, data?:int}
     */
    public static function saveNotice(\mysqli $db, int $userId, int $siteId, int $boardId, int $posterId, int $revision, array $v, ?bool $draft): array
    {
        if ($posterId === 0 && $v['keepSchedule'] === true) {
            return ['ok' => false, 'message' => 'Save the notice first, then set its repeat or run of days on its schedule page.', 'status' => 422];
        }
        $saved = 0;
        $out   = self::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $userId, $siteId, $boardId, $posterId, $revision, $v, $draft, &$saved): array {
            $bw = NoticeboardBoards::boardWhere('', $board);
            if ($posterId > 0) {
                $poster = self::lockPoster($db, $siteId, $board, $posterId, true);
                if ($poster === null) {
                    return ['ok' => false, 'message' => 'That notice is not on this board.'];
                }
                if ((int) $poster['isDeleted'] === 1) {
                    return ['ok' => false, 'message' => 'This notice was removed by someone else since you opened it.'];
                }
                if ((int) $poster['revision'] !== $revision) {
                    return ['ok' => false, 'message' => 'Someone else changed this notice since you opened this page, so your change was not saved. Open it again to see their version.'];
                }
                if (NoticeboardSuggestions::isSuggestion($db, $siteId, $posterId) === true) {
                    // ✋ #1257 B4: a member's suggestion is decided on the suggestions page, never edited as an ordinary notice.
                    return ['ok' => false, 'message' => NoticeboardSuggestions::approveElsewhereWords()];
                }
                if ($poster['eventID'] !== null) {
                    // 📅 #1257 PE: an event's notice is the event's own; its words and times change on the event.
                    return ['ok' => false, 'message' => NoticeboardEvents::ownedWords()];
                }
                $wasRich = in_array((string) $poster['scheduleType'], ['rule', 'range'], true);
                if ($v['keepSchedule'] === true && $wasRich === false) {
                    return ['ok' => false, 'message' => 'This notice has no repeat or run of days to keep. Choose its date or weekday.'];
                }
                $sets  = ['`title` = ?', '`kicker` = ?', '`category` = ?'];
                $types = 'sss';
                $args  = [$v['title'], $v['kicker'], $v['category']];
                if ($v['keepSchedule'] === false) {
                    array_push($sets, '`scheduleType` = ?', '`eventDate` = ?', '`weekday` = ?', '`eventTime` = ?', '`scheduleRule` = NULL');
                    $types .= 'ssis';
                    array_push($args, $v['schedule'], $v['date'], $v['weekday'], $v['time']);
                    // An end time needs a start time; a start time typed here ends "all day" (as the board's own save does).
                    $sets[] = $wasRich === true ? '`endTime` = NULL' : '`endTime` = CASE WHEN ? IS NULL THEN NULL ELSE `endTime` END';
                    $sets[] = $wasRich === true ? '`isAllDay` = 0' : '`isAllDay` = CASE WHEN ? IS NULL THEN `isAllDay` ELSE 0 END';
                    if ($wasRich === false) {
                        $types .= 'ss';
                        array_push($args, $v['time'], $v['time']);
                    }
                }
                array_push($sets, '`location` = ?', '`link` = ?', '`mediaType` = ?', '`mediaUrl` = ?', '`canvaUrl` = ?', '`thumbUrl` = ?',
                    '`colorIndex` = ?', '`aspect` = ?', '`useSerif` = ?', '`showOverlay` = ?', '`updatedByID` = ?', '`revision` = `revision` + 1');
                $types .= 'ssssssisiii';
                array_push($args, $v['location'], $v['link'], $v['mediaType'], $v['image'], $v['canva'], $v['thumb'],
                    $v['colorIndex'], $v['aspect'], $v['serif'], $v['overlay'], $userId);
                if ($draft !== null) {
                    $sets[]  = '`isDraft` = ?';
                    $types  .= 'i';
                    $args[]  = $draft === true ? 1 : 0;
                }
                $up = $db->prepare(
                    'UPDATE `tblNoticeboardPosters` SET ' . implode(', ', $sets)
                    . ' WHERE `posterID` = ? AND `siteID` = ?' . $bw['sql'] . ' AND `isDeleted` = 0 AND `revision` = ?'
                );
                $up->bind_param($types . 'ii' . $bw['types'] . 'i', ...[...$args, $posterId, $siteId, ...$bw['params'], $revision]);
                $up->execute();
                $done = $up->affected_rows;
                $up->close();
                if ($done !== 1) {
                    return ['ok' => false, 'message' => 'Someone else changed this notice since you opened this page, so your change was not saved.'];
                }
                $saved = $posterId;
                return ['ok' => true, 'message' => 'The notice was saved.'];
            }

            // A new notice goes last in its board's line, counted per board.
            $next = $db->prepare('SELECT COALESCE(MAX(`sortOrder`), 0) + 1 AS `n` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0' . $bw['sql']);
            $next->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
            $next->execute();
            $order = (int) $next->get_result()->fetch_assoc()['n'];
            $next->close();
            $isDraft = $draft === true ? 1 : 0;
            $ins = $db->prepare(
                'INSERT INTO `tblNoticeboardPosters` '
                . '(`siteID`, `title`, `kicker`, `category`, `scheduleType`, `eventDate`, `weekday`, `eventTime`, '
                . '`location`, `link`, `mediaType`, `mediaUrl`, `canvaUrl`, `thumbUrl`, `colorIndex`, `aspect`, `useSerif`, '
                . '`showOverlay`, `sortOrder`, `createdByID`, `updatedByID`, `boardID`, `isDraft`) '
                . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            );
            $ins->bind_param(
                'isssssisssssssisiiiiiii',
                $siteId, $v['title'], $v['kicker'], $v['category'], $v['schedule'], $v['date'], $v['weekday'], $v['time'],
                $v['location'], $v['link'], $v['mediaType'], $v['image'], $v['canva'], $v['thumb'],
                $v['colorIndex'], $v['aspect'], $v['serif'], $v['overlay'], $order, $userId, $userId, $boardId, $isDraft
            );
            $ins->execute();
            $saved = (int) $db->insert_id;
            $ins->close();
            return ['ok' => true, 'message' => 'The notice was added.'];
        });
        if ($out['ok'] === true) {
            $out['data'] = $saved;
            NoticeboardMedia::linkToPoster($siteId, $saved, (string) $v['image']);
            NoticeboardMedia::cleanupOrphans($siteId);
            Logger::activity($posterId > 0 ? 'NoticeboardNoticeChanged' : 'NoticeboardNoticeAdded', 'Notice #' . $saved . ' on board #' . $boardId . ($posterId > 0 ? ' changed.' : ' added.'), $userId);
        }
        return $out;
    }

    // =========================================================================
    // 5️⃣ Categories
    // =========================================================================

    /**
     * Every category of a board, archived ones too, with how many live notices
     * use each. A board with no rows yet shows the nine it has always offered.
     *
     * @param array<string,mixed> $board
     * @return list<array{categoryID:int, name:string, isArchived:int, inUse:int}>
     */
    public static function categoryRows(\mysqli $db, int $siteId, array $board): array
    {
        $boardId = (int) $board['boardID'];
        $stmt = $db->prepare('SELECT `categoryID`, `name`, `isArchived` FROM `tblNoticeboardCategories` WHERE `boardID` = ? AND `siteID` = ? ORDER BY `sortOrder` ASC, `categoryID` ASC');
        $stmt->bind_param('ii', $boardId, $siteId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $bw    = NoticeboardBoards::boardWhere('', $board);
        $use   = $db->prepare('SELECT `category`, COUNT(*) AS `n` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0' . $bw['sql'] . ' GROUP BY `category`');
        $use->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
        $use->execute();
        $counts = [];
        foreach ($use->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $counts[mb_strtolower((string) $r['category'])] = (int) $r['n'];
        }
        $use->close();
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['categoryID' => (int) $r['categoryID'], 'name' => (string) $r['name'], 'isArchived' => (int) $r['isArchived'], 'inUse' => $counts[mb_strtolower((string) $r['name'])] ?? 0];
        }
        return $out;
    }

    /** Add a category to a board. @return array{ok:bool, message:string, status:int} */
    public static function addCategory(\mysqli $db, int $userId, int $siteId, int $boardId, mixed $rawName): array
    {
        $name = self::cleanWord($rawName, 40);
        if ($name === null) {
            return ['ok' => false, 'message' => 'Type a category of one to 40 characters, with no line breaks.', 'status' => 422];
        }
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $siteId, $boardId, $name): array {
            // A board that never had its list written offers the nine usual words; write them first so adding one does not hide them.
            $count = $db->prepare('SELECT COUNT(*) AS `n`, COALESCE(MAX(`sortOrder`), 0) AS `m` FROM `tblNoticeboardCategories` WHERE `boardID` = ? AND `siteID` = ?');
            $count->bind_param('ii', $boardId, $siteId);
            $count->execute();
            $have = $count->get_result()->fetch_assoc();
            $count->close();
            if ((int) $have['n'] === 0) {
                NoticeboardBoards::seedCategories($db, $boardId, $siteId);
                $count = $db->prepare('SELECT COUNT(*) AS `n`, COALESCE(MAX(`sortOrder`), 0) AS `m` FROM `tblNoticeboardCategories` WHERE `boardID` = ? AND `siteID` = ?');
                $count->bind_param('ii', $boardId, $siteId);
                $count->execute();
                $have = $count->get_result()->fetch_assoc();
                $count->close();
            }
            if ((int) $have['n'] >= self::MAX_CATEGORIES) {
                return ['ok' => false, 'message' => 'A noticeboard can have at most ' . self::MAX_CATEGORIES . ' categories.'];
            }
            $order = (int) $have['m'] + 1;
            $ins   = $db->prepare('INSERT INTO `tblNoticeboardCategories` (`boardID`, `siteID`, `name`, `sortOrder`) VALUES (?, ?, ?, ?)');
            $ins->bind_param('iisi', $boardId, $siteId, $name, $order);
            try {
                $ins->execute();
            } catch (\mysqli_sql_exception $e) {
                $ins->close();
                if ($e->getCode() === 1062) {
                    return ['ok' => false, 'message' => 'This noticeboard already has a category with that name.'];
                }
                throw $e;
            }
            $ins->close();
            return ['ok' => true, 'message' => 'The category was added.'];
        });
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardCategoryChanged', 'Category added on board #' . $boardId . '.', $userId);
        }
        return $out;
    }

    /**
     * Rename a category AND move every notice that carries the old word to the
     * new one, in one transaction, with the notices locked first. A notice's
     * version moves, so an open board is told to reload rather than saving the
     * old word back.
     *
     * @return array{ok:bool, message:string, status:int}
     */
    public static function renameCategory(\mysqli $db, int $userId, int $siteId, int $boardId, int $categoryId, mixed $rawName): array
    {
        $name = self::cleanWord($rawName, 40);
        if ($name === null) {
            return ['ok' => false, 'message' => 'Type a category of one to 40 characters, with no line breaks.', 'status' => 422];
        }
        $moved = 0;
        $out   = self::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $siteId, $boardId, $categoryId, $name, &$moved): array {
            $cat = self::lockCategory($db, $siteId, $boardId, $categoryId);
            if ($cat === null) {
                return ['ok' => false, 'message' => 'That category is not on this noticeboard.'];
            }
            $old = (string) $cat['name'];
            if ($old === $name) {
                return ['ok' => false, 'message' => 'That is already its name, so nothing changed.'];
            }
            $bw = NoticeboardBoards::boardWhere('', $board);
            // Lock the notices that carry the old word BEFORE changing anything, so a save cannot slip one in between.
            $lock = $db->prepare('SELECT `posterID` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `category` = ?' . $bw['sql'] . ' FOR UPDATE');
            $lock->bind_param('is' . $bw['types'], $siteId, $old, ...$bw['params']);
            $lock->execute();
            $lock->get_result()->fetch_all();
            $lock->close();
            $upd = $db->prepare('UPDATE `tblNoticeboardCategories` SET `name` = ? WHERE `categoryID` = ? AND `boardID` = ? AND `siteID` = ?');
            $upd->bind_param('siii', $name, $categoryId, $boardId, $siteId);
            try {
                $upd->execute();
            } catch (\mysqli_sql_exception $e) {
                $upd->close();
                if ($e->getCode() === 1062) {
                    return ['ok' => false, 'message' => 'This noticeboard already has a category with that name.'];
                }
                throw $e;
            }
            $upd->close();
            $mv = $db->prepare('UPDATE `tblNoticeboardPosters` SET `category` = ?, `revision` = `revision` + 1 WHERE `siteID` = ? AND `category` = ?' . $bw['sql']);
            $mv->bind_param('sis' . $bw['types'], $name, $siteId, $old, ...$bw['params']);
            $mv->execute();
            $moved = $mv->affected_rows;
            $mv->close();
            return ['ok' => true, 'message' => 'The category was renamed' . ($moved > 0 ? ' and ' . $moved . ' notice' . ($moved === 1 ? '' : 's') . ' moved to the new name.' : '.')];
        });
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardCategoryChanged', 'Category #' . $categoryId . ' renamed on board #' . $boardId . '; ' . $moved . ' notice(s) moved.', $userId);
        }
        return $out;
    }

    /**
     * Archive a category (no longer offered for new notices) or bring it back.
     * Archiving is refused while any live notice of the board uses it, and
     * the last category in use cannot be archived.
     *
     * @return array{ok:bool, message:string, status:int}
     */
    public static function setCategoryArchived(\mysqli $db, int $userId, int $siteId, int $boardId, int $categoryId, bool $archive): array
    {
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $siteId, $boardId, $categoryId, $archive): array {
            $cat = self::lockCategory($db, $siteId, $boardId, $categoryId);
            if ($cat === null) {
                return ['ok' => false, 'message' => 'That category is not on this noticeboard.'];
            }
            if ($archive === true) {
                $bw   = NoticeboardBoards::boardWhere('', $board);
                $word = (string) $cat['name'];
                $use  = $db->prepare('SELECT `posterID` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0 AND `category` = ?' . $bw['sql'] . ' FOR UPDATE');
                $use->bind_param('is' . $bw['types'], $siteId, $word, ...$bw['params']);
                $use->execute();
                $inUse = $use->get_result()->num_rows;
                $use->close();
                if ($inUse > 0) {
                    return ['ok' => false, 'message' => $inUse . ' notice' . ($inUse === 1 ? ' still uses' : 's still use') . ' that category. Move ' . ($inUse === 1 ? 'it' : 'them') . ' to another category first (or rename the category instead).'];
                }
                $left = $db->prepare('SELECT COUNT(*) AS `n` FROM `tblNoticeboardCategories` WHERE `boardID` = ? AND `siteID` = ? AND `isArchived` = 0 AND `categoryID` <> ?');
                $left->bind_param('iii', $boardId, $siteId, $categoryId);
                $left->execute();
                $others = (int) $left->get_result()->fetch_assoc()['n'];
                $left->close();
                if ($others < 1) {
                    return ['ok' => false, 'message' => 'A noticeboard needs at least one category, so the last one cannot be archived.'];
                }
            }
            $flag = $archive === true ? 1 : 0;
            $upd  = $db->prepare('UPDATE `tblNoticeboardCategories` SET `isArchived` = ? WHERE `categoryID` = ? AND `boardID` = ? AND `siteID` = ?');
            $upd->bind_param('iiii', $flag, $categoryId, $boardId, $siteId);
            $upd->execute();
            $upd->close();
            return ['ok' => true, 'message' => $archive === true ? 'The category is archived. Notices can no longer be put in it.' : 'The category is back.'];
        });
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardCategoryChanged', 'Category #' . $categoryId . ' ' . ($archive === true ? 'archived' : 'restored') . ' on board #' . $boardId . '.', $userId);
        }
        return $out;
    }

    /** @return array<string,mixed>|null One category of this board, locked. */
    private static function lockCategory(\mysqli $db, int $siteId, int $boardId, int $categoryId): ?array
    {
        $stmt = $db->prepare('SELECT `categoryID`, `name`, `isArchived` FROM `tblNoticeboardCategories` WHERE `categoryID` = ? AND `boardID` = ? AND `siteID` = ? FOR UPDATE');
        $stmt->bind_param('iii', $categoryId, $boardId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row;
    }

    // =========================================================================
    // 6️⃣ Boards: making, settings, archiving
    // =========================================================================

    /**
     * Every board of the organisation, archived too, default first.
     *
     * @return list<array<string,mixed>>
     */
    public static function allBoardsWithArchived(\mysqli $db, int $siteId): array
    {
        NoticeboardBoards::defaultBoardId($db, $siteId);
        $stmt = $db->prepare('SELECT ' . NoticeboardBoards::COLUMNS . ' FROM `tblNoticeboards` WHERE `siteID` = ? ORDER BY `isArchived` ASC, `isDefault` DESC, `sortOrder` ASC, `boardID` ASC');
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as $i => $r) {
            foreach (['boardID', 'siteID', 'isDefault', 'onPublicDoor', 'isArchived', 'sortOrder'] as $k) {
                $rows[$i][$k] = (int) $r[$k];
            }
        }
        return $rows;
    }

    /**
     * Make a new, ordinary board. The organisation's own row is locked first,
     * so two people making boards at once cannot pass the ceiling together or
     * make two with the same name.
     *
     * @return array{ok:bool, message:string, status:int, data?:int}
     */
    public static function createBoard(\mysqli $db, int $userId, int $siteId, mixed $rawName, mixed $rawAudience, mixed $rawKind = 'board'): array
    {
        // 🔗 #1257 (P7): a COMBINED board holds no notices of its own and shows what other boards have shared
        //    out. Only the two words are accepted: anything else makes an ordinary board.
        $kind = $rawKind === 'aggregate' ? 'aggregate' : 'board';
        $name = self::cleanWord($rawName, 80);
        if ($name === null) {
            return ['ok' => false, 'message' => 'Type a name of one to 80 characters, with no line breaks.', 'status' => 422];
        }
        $audience = is_string($rawAudience) === true && in_array($rawAudience, ['members', 'managers'], true) === true ? $rawAudience : 'members';
        $db->begin_transaction();
        try {
            $lock = $db->prepare('SELECT `siteID` FROM `tblSites` WHERE `siteID` = ? FOR UPDATE');
            $lock->bind_param('i', $siteId);
            $lock->execute();
            $lock->get_result()->fetch_all();
            $lock->close();
            if (NoticeboardBoards::mayManageBoards($db, $userId, $siteId) === false) {
                $db->rollback();
                return ['ok' => false, 'message' => 'Only an administrator can make a noticeboard.', 'status' => 403];
            }
            $have = $db->prepare('SELECT COUNT(*) AS `n`, SUM(LOWER(`name`) = LOWER(?)) AS `same` FROM `tblNoticeboards` WHERE `siteID` = ?');
            $have->bind_param('si', $name, $siteId);
            $have->execute();
            $counts = $have->get_result()->fetch_assoc();
            $have->close();
            if ((int) $counts['n'] >= self::MAX_BOARDS) {
                $db->rollback();
                return ['ok' => false, 'message' => 'An organisation can have at most ' . self::MAX_BOARDS . ' noticeboards.', 'status' => 422];
            }
            if ((int) $counts['same'] > 0) {
                $db->rollback();
                return ['ok' => false, 'message' => 'There is already a noticeboard with that name (an archived one counts).', 'status' => 422];
            }
            $order = (int) $counts['n'] + 1;
            $ins = $db->prepare(
                'INSERT INTO `tblNoticeboards` (`siteID`, `name`, `kind`, `isDefault`, `audience`, `onPublicDoor`, `sortOrder`, `createdByID`, `updatedByID`, `updatedAtUtc`) '
                . 'VALUES (?, ?, ?, 0, ?, 0, ?, ?, ?, UTC_TIMESTAMP())'
            );
            $ins->bind_param('isssiii', $siteId, $name, $kind, $audience, $order, $userId, $userId);
            $ins->execute();
            $boardId = (int) $db->insert_id;
            $ins->close();
            // A combined board has no categories of its own: it shows its sources' (see index.php).
            if ($kind === 'board') {
                NoticeboardBoards::seedCategories($db, $boardId, $siteId);
            }
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }
        Logger::activity('NoticeboardBoardCreated', 'Noticeboard #' . $boardId . ' created' . ($kind === 'aggregate' ? ' (combined).' : '.'), $userId);
        return ['ok' => true, 'message' => $kind === 'aggregate'
            ? 'The combined noticeboard was made. It shows the notices other boards have shared out; choose below which boards it draws from.'
            : 'The noticeboard was made. It has no managers yet: administrators and anybody holding "Manage every noticeboard" can manage it, and you can name managers below.', 'status' => 200, 'data' => $boardId];
    }

    /**
     * Change a board's name, who may see it and (for somebody who may choose
     * what is on the public website) whether it may be shown there.
     *
     * `$roleKeys` is read only when the audience is `roles`, and every key must
     * be a role of THIS organisation. `$onDoor` null leaves the website switch
     * alone (the form did not draw it).
     *
     * `$sources` (a combined board only, #1257 P7): the numbers of the boards it draws from; an empty list means
     * "every board that has shared notices out". Null leaves them alone (the form did not draw them). Each must be
     * an ordinary board of THIS organisation, not archived and open to every member.
     *
     * @param list<string> $roleKeys
     * @param list<int>|null $sources
     * @return array{ok:bool, message:string, status:int}
     */
    public static function updateSettings(\mysqli $db, int $userId, int $siteId, int $boardId, mixed $rawName, mixed $rawAudience, array $roleKeys, ?bool $onDoor, ?array $sources = null): array
    {
        $name = self::cleanWord($rawName, 80);
        if ($name === null) {
            return ['ok' => false, 'message' => 'Type a name of one to 80 characters, with no line breaks.', 'status' => 422];
        }
        if (is_string($rawAudience) === false || in_array($rawAudience, ['members', 'managers', 'roles'], true) === false) {
            return ['ok' => false, 'message' => 'Choose who may see this noticeboard.', 'status' => 422];
        }
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'boards', function (array $board) use ($db, $userId, $siteId, $boardId, $name, $rawAudience, $roleKeys, $onDoor, $sources): array {
            $dup = $db->prepare('SELECT COUNT(*) AS `n` FROM `tblNoticeboards` WHERE `siteID` = ? AND `boardID` <> ? AND LOWER(`name`) = LOWER(?)');
            $dup->bind_param('iis', $siteId, $boardId, $name);
            $dup->execute();
            $same = (int) $dup->get_result()->fetch_assoc()['n'];
            $dup->close();
            if ($same > 0) {
                return ['ok' => false, 'message' => 'There is already a noticeboard with that name.'];
            }
            $valid = [];
            if ($rawAudience === 'roles') {
                $roles = $db->prepare('SELECT `roleKey` FROM `tblRoles` WHERE `siteID` = ?');
                $roles->bind_param('i', $siteId);
                $roles->execute();
                $known = array_map(static fn (array $r): string => (string) $r['roleKey'], $roles->get_result()->fetch_all(MYSQLI_ASSOC));
                $roles->close();
                foreach ($roleKeys as $key) {
                    if (is_string($key) === true && in_array($key, $known, true) === true) {
                        $valid[$key] = $key;
                    }
                }
                if ($valid === []) {
                    return ['ok' => false, 'message' => 'Choose at least one role, or choose a different audience.'];
                }
            }
            // 🔒 The right to choose what is public is asked AGAIN here, under the board's lock: the page asked
            //    it before, and a role may have been taken away since. Only a change of the switch needs it.
            if ($onDoor !== null && PublicWebsite::mayPublish($db, $userId, $siteId) === false) {
                return ['ok' => false, 'message' => 'You may not choose what appears on the public website (your access may have changed). Nothing was saved.'];
            }
            $door = $onDoor === null ? (int) $board['onPublicDoor'] : ($onDoor === true ? 1 : 0);
            if ($door === 1 && $rawAudience !== 'members') {
                return ['ok' => false, 'message' => 'Only a noticeboard open to every member can be put on the public website.'];
            }
            $upd = $db->prepare('UPDATE `tblNoticeboards` SET `name` = ?, `audience` = ?, `onPublicDoor` = ?, `updatedByID` = ?, `updatedAtUtc` = UTC_TIMESTAMP() WHERE `boardID` = ? AND `siteID` = ?');
            $upd->bind_param('ssiiii', $name, $rawAudience, $door, $userId, $boardId, $siteId);
            $upd->execute();
            $upd->close();
            $del = $db->prepare('DELETE FROM `tblNoticeboardAudienceRoles` WHERE `boardID` = ? AND `siteID` = ?');
            $del->bind_param('ii', $boardId, $siteId);
            $del->execute();
            $del->close();
            $ins = $db->prepare('INSERT INTO `tblNoticeboardAudienceRoles` (`boardID`, `siteID`, `roleKey`) VALUES (?, ?, ?)');
            foreach ($valid as $key) {
                $ins->bind_param('iis', $boardId, $siteId, $key);
                $ins->execute();
            }
            $ins->close();
            // 🔗 A combined board's sources: replaced as a whole, each one asked again under the lock.
            if ($sources !== null && $board['kind'] === 'aggregate') {
                $okIds = array_map(static fn (array $b): int => (int) $b['boardID'], self::eligibleSources($db, $siteId));
                $keep  = [];
                foreach ($sources as $one) {
                    if (is_int($one) === true && in_array($one, $okIds, true) === true) {
                        $keep[$one] = $one;
                    }
                }
                $dropAll = $db->prepare('DELETE FROM `tblNoticeboardAggregateSources` WHERE `aggregateBoardID` = ? AND `siteID` = ?');
                $dropAll->bind_param('ii', $boardId, $siteId);
                $dropAll->execute();
                $dropAll->close();
                $add = $db->prepare('INSERT INTO `tblNoticeboardAggregateSources` (`aggregateBoardID`, `sourceBoardID`, `siteID`) VALUES (?, ?, ?)');
                foreach ($keep as $one) {
                    $add->bind_param('iii', $boardId, $one, $siteId);
                    $add->execute();
                }
                $add->close();
            }
            return ['ok' => true, 'message' => 'The settings were saved.'];
        });
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardBoardChanged', 'Noticeboard #' . $boardId . ' settings changed.', $userId);
        }
        return $out;
    }

    /**
     * Archive a board (hidden everywhere, its notices kept) or bring it back.
     * The default board cannot be archived.
     *
     * @return array{ok:bool, message:string, status:int}
     */
    public static function setBoardArchived(\mysqli $db, int $userId, int $siteId, int $boardId, bool $archive): array
    {
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'boards', function (array $board) use ($db, $userId, $siteId, $boardId, $archive): array {
            if ($archive === true && (int) $board['isDefault'] === 1) {
                return ['ok' => false, 'message' => 'The default noticeboard cannot be archived: it is where an address with no board name goes.'];
            }
            if ((int) $board['isArchived'] === ($archive === true ? 1 : 0)) {
                return ['ok' => false, 'message' => $archive === true ? 'That noticeboard is archived already.' : 'That noticeboard is not archived.'];
            }
            $flag = $archive === true ? 1 : 0;
            $upd  = $db->prepare('UPDATE `tblNoticeboards` SET `isArchived` = ?, `updatedByID` = ?, `updatedAtUtc` = UTC_TIMESTAMP() WHERE `boardID` = ? AND `siteID` = ?');
            $upd->bind_param('iiii', $flag, $userId, $boardId, $siteId);
            $upd->execute();
            $upd->close();
            return ['ok' => true, 'message' => $archive === true ? 'The noticeboard is archived. Its notices are kept and it can be brought back.' : 'The noticeboard is back.'];
        }, true);
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardBoardChanged', 'Noticeboard #' . $boardId . ' ' . ($archive === true ? 'archived' : 'restored') . '.', $userId);
        }
        return $out;
    }

    // =========================================================================
    // 🎨 Colours, and the combined board's two extra questions (#1257, P6 and P7)
    // =========================================================================

    /**
     * The boards a combined board may draw from: ordinary boards of this
     * organisation, not archived and open to every member (a private board's
     * notices are never offered out, whatever their ticks say).
     *
     * @return list<array<string,mixed>>
     */
    public static function eligibleSources(\mysqli $db, int $siteId): array
    {
        $out = [];
        foreach (self::allBoardsWithArchived($db, $siteId) as $b) {
            if ($b['kind'] === 'board' && $b['isArchived'] === 0 && $b['audience'] === 'members') {
                $out[] = $b;
            }
        }
        return $out;
    }

    /**
     * Save a board's colours. `$typed` holds the four colours by short name
     * (an empty one means "today's look"); `$tickedLow` is the box allowing a
     * pair that is readable but weak; `$reset` clears all four. The WHOLE set
     * is judged together by `NoticeboardColours::judge()` — a refusal changes
     * nothing — and the question of who may is asked again under the lock.
     *
     * @param array<string,mixed> $typed
     * @return array{ok:bool, message:string, status:int}
     */
    public static function setColours(\mysqli $db, int $userId, int $siteId, int $boardId, array $typed, bool $tickedLow, bool $reset): array
    {
        if ($reset === true) {
            $values = ['wall' => null, 'heading' => null, 'accent' => null, 'text' => null];
        } else {
            $judged = NoticeboardColours::judge($typed, $tickedLow);
            if ($judged['ok'] !== true) {
                $words = $judged['problems'] !== []
                    ? implode(' ', $judged['problems'])
                    : implode(' ', $judged['weak']) . ' Tick the box to keep them anyway, or choose colours that stand out more.';
                return ['ok' => false, 'message' => 'The colours were not saved. ' . $words, 'status' => 422];
            }
            $values = $judged['values'];
        }
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'boards', function (array $board) use ($db, $userId, $siteId, $boardId, $values): array {
            $upd = $db->prepare(
                'UPDATE `tblNoticeboards` SET `colourWall` = ?, `colourHeading` = ?, `colourAccent` = ?, `colourText` = ?, '
                . '`updatedByID` = ?, `updatedAtUtc` = UTC_TIMESTAMP() WHERE `boardID` = ? AND `siteID` = ?'
            );
            $upd->bind_param('ssssiii', $values['wall'], $values['heading'], $values['accent'], $values['text'], $userId, $boardId, $siteId);
            $upd->execute();
            $upd->close();
            $any = array_filter($values, static fn (?string $c): bool => $c !== null) !== [];
            return ['ok' => true, 'message' => $any === true ? 'The colours were saved.' : 'The noticeboard looks as it always did again.'];
        });
        if ($out['ok'] === true) {
            // Numbers only: the colours themselves say nothing about anybody.
            Logger::activity('NoticeboardBoardChanged', 'Noticeboard #' . $boardId . ' colours ' . ($reset === true ? 'reset.' : 'changed.'), $userId);
        }
        return $out;
    }

    /**
     * Take every notice of ONE board back from the combined boards at once
     * ("stop sharing everything from this board"). Only the board's own
     * managers may; the tick on each notice is the managers' consent and the
     * combined board's managers can never set it. Revisions are not moved (the
     * board's own editor never sends this column), so an open board's next save
     * does not look like a clash.
     *
     * @return array{ok:bool, message:string, status:int, data?:int}
     */
    public static function stopSharingAll(\mysqli $db, int $userId, int $siteId, int $boardId): array
    {
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $siteId): array {
            $bw  = NoticeboardBoards::boardWhere('', $board);
            $upd = $db->prepare('UPDATE `tblNoticeboardPosters` SET `sharedOut` = 0 WHERE `siteID` = ? AND `isDeleted` = 0 AND `sharedOut` = 1' . $bw['sql']);
            $upd->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
            $upd->execute();
            $n = $upd->affected_rows;
            $upd->close();
            return ['ok' => true, 'message' => $n > 0
                ? 'Stopped sharing ' . $n . ' notice(s). They have gone from every combined noticeboard.'
                : 'No notice of this board was being shared.', 'data' => (int) $n];
        });
        if ($out['ok'] === true && (int) ($out['data'] ?? 0) > 0) {
            Logger::activity('NoticeboardSharingStopped', 'Noticeboard #' . $boardId . ': ' . (int) $out['data'] . ' notice(s) no longer shared.', $userId);
        }
        return $out;
    }

    // =========================================================================
    // 7️⃣ Managers
    // =========================================================================

    /**
     * The people named as managers of a board, and the active members of the
     * organisation who are not yet (for the "add" list).
     *
     * @return array{managers:list<array{userID:int, fullName:string}>, candidates:list<array{userID:int, fullName:string}>}
     */
    public static function managerLists(\mysqli $db, int $siteId, int $boardId): array
    {
        $stmt = $db->prepare(
            'SELECT u.`userID`, u.`fullName` FROM `tblNoticeboardManagers` m JOIN `tblUsers` u ON u.`userID` = m.`userID` '
            . 'WHERE m.`boardID` = ? AND m.`siteID` = ? ORDER BY u.`fullName` ASC, u.`userID` ASC'
        );
        $stmt->bind_param('ii', $boardId, $siteId);
        $stmt->execute();
        $managers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $cand = $db->prepare(
            'SELECT u.`userID`, u.`fullName` FROM `tblUserSites` us JOIN `tblUsers` u ON u.`userID` = us.`userID` '
            . 'WHERE us.`siteID` = ? AND us.`isActive` = 1 AND u.`isActive` = 1 '
            . 'AND NOT EXISTS (SELECT 1 FROM `tblNoticeboardManagers` m WHERE m.`boardID` = ? AND m.`userID` = u.`userID`) '
            . 'ORDER BY u.`fullName` ASC, u.`userID` ASC LIMIT 1000'
        );
        $cand->bind_param('ii', $siteId, $boardId);
        $cand->execute();
        $candidates = $cand->get_result()->fetch_all(MYSQLI_ASSOC);
        $cand->close();
        $shape = static fn (array $r): array => ['userID' => (int) $r['userID'], 'fullName' => (string) $r['fullName']];
        return ['managers' => array_map($shape, $managers), 'candidates' => array_map($shape, $candidates)];
    }

    /**
     * Name somebody a manager of ONE board. They must be an active member of
     * this organisation with an active account, judged under the lock.
     *
     * @return array{ok:bool, message:string, status:int}
     */
    public static function addManager(\mysqli $db, int $userId, int $siteId, int $boardId, int $targetId): array
    {
        if ($targetId <= 0) {
            return ['ok' => false, 'message' => 'Choose a person to add.', 'status' => 422];
        }
        $out = self::inBoard($db, $userId, $siteId, $boardId, 'boards', function (array $board) use ($db, $userId, $siteId, $boardId, $targetId): array {
            if ($board['kind'] !== 'board') {
                return ['ok' => false, 'message' => 'A combined noticeboard has no managers of its own.'];
            }
            $who = $db->prepare(
                'SELECT 1 FROM `tblUserSites` us JOIN `tblUsers` u ON u.`userID` = us.`userID` '
                . 'WHERE us.`siteID` = ? AND us.`userID` = ? AND us.`isActive` = 1 AND u.`isActive` = 1 FOR UPDATE'
            );
            $who->bind_param('ii', $siteId, $targetId);
            $who->execute();
            $found = $who->get_result()->fetch_row();
            $who->close();
            if ($found === null) {
                return ['ok' => false, 'message' => 'That person is not an active member of this organisation.'];
            }
            $count = $db->prepare('SELECT COUNT(*) AS `n` FROM `tblNoticeboardManagers` WHERE `boardID` = ? AND `siteID` = ?');
            $count->bind_param('ii', $boardId, $siteId);
            $count->execute();
            $n = (int) $count->get_result()->fetch_assoc()['n'];
            $count->close();
            if ($n >= self::MAX_MANAGERS) {
                return ['ok' => false, 'message' => 'A noticeboard can have at most ' . self::MAX_MANAGERS . ' named managers.'];
            }
            $ins = $db->prepare('INSERT INTO `tblNoticeboardManagers` (`boardID`, `siteID`, `userID`, `grantedByID`, `grantedAtUtc`) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())');
            $ins->bind_param('iiii', $boardId, $siteId, $targetId, $userId);
            try {
                $ins->execute();
            } catch (\mysqli_sql_exception $e) {
                $ins->close();
                if ($e->getCode() === 1062) {
                    return ['ok' => false, 'message' => 'That person already manages this noticeboard.'];
                }
                throw $e;
            }
            $ins->close();
            return ['ok' => true, 'message' => 'They can now manage this noticeboard.'];
        });
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardManagerAdded', 'Account #' . $targetId . ' named a manager of noticeboard #' . $boardId . '.', $userId);
        }
        return $out;
    }

    /**
     * Take somebody off a board's managers. The answer says how many named
     * managers are left in `data`, so the page can say plainly that nobody is.
     *
     * @return array{ok:bool, message:string, status:int, data?:int}
     */
    public static function removeManager(\mysqli $db, int $userId, int $siteId, int $boardId, int $targetId): array
    {
        $left = 0;
        $out  = self::inBoard($db, $userId, $siteId, $boardId, 'boards', function (array $board) use ($db, $siteId, $boardId, $targetId, &$left): array {
            $del = $db->prepare('DELETE FROM `tblNoticeboardManagers` WHERE `boardID` = ? AND `siteID` = ? AND `userID` = ?');
            $del->bind_param('iii', $boardId, $siteId, $targetId);
            $del->execute();
            $gone = $del->affected_rows;
            $del->close();
            if ($gone !== 1) {
                return ['ok' => false, 'message' => 'That person is not a named manager of this noticeboard.'];
            }
            $count = $db->prepare('SELECT COUNT(*) AS `n` FROM `tblNoticeboardManagers` WHERE `boardID` = ? AND `siteID` = ?');
            $count->bind_param('ii', $boardId, $siteId);
            $count->execute();
            $left = (int) $count->get_result()->fetch_assoc()['n'];
            $count->close();
            return ['ok' => true, 'message' => $left === 0
                ? 'They no longer manage this noticeboard. It now has no named managers: administrators and anybody holding "Manage every noticeboard" can still manage it.'
                : 'They no longer manage this noticeboard.'];
        });
        if ($out['ok'] === true) {
            $out['data'] = $left;
            Logger::activity('NoticeboardManagerRemoved', 'Account #' . $targetId . ' removed as a manager of noticeboard #' . $boardId . '.', $userId);
        }
        return $out;
    }
}
