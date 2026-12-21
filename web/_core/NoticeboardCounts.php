<?php
// Path: _core/NoticeboardCounts.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — how often each notice is looked at, as daily totals 🔢 (#1257, B3; D-279)
 * -----------------------------------------------------------------------------
 * THE ONE PLACE a notice's view count is written, read, judged countable and cleared.
 *
 * WHAT IS COUNTED, and nothing else: per notice, per day on the ORGANISATION'S own calendar, per kind
 * of look (`open`, `page`, `scan`, `link`, `ics`), a plain number. Nobody is counted as a person: no
 * account number, no internet address, no browser description, no referrer, no cookie and no session
 * value is read by anything on the counting path, and the table has no column that could hold one.
 * `tools/audit-checks/check_noticeboard_counts_anonymous.py` is the hard gate that fails when the
 * counting path reads any of those, and `tools/noticeboard-counts-selftest.php` reads the column list
 * out of the database and drives the real endpoint.
 *
 * WHY THIS CLASS TAKES FACTS AND ASKS ONLY THE ORGANISATION'S CLOCK: a count has to be written from the
 * public door (no session at all), from the members' board and from the file downloads, so nothing here
 * may depend on who is asking. Whether a notice may be counted for a signed-in reader is asked once,
 * by `readerSees()`, which uses the same rule the board's list uses.
 *
 * `bump()` NEVER THROWS and never stops the page it is called from: a missing table (files reach a
 * server before "Run migrations") or a database fault means the look is simply not counted. The cost,
 * stated: a failed count is silent, so the figures under-count rather than break a page.
 *
 * THIRTEEN MONTHS: `sweep()` is called by the nightly retention sweep, the one place old rows go.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardCounts
{
    /** The five kinds of look, the ONE list (the column's own ENUM says the same). */
    public const KINDS = ['open', 'page', 'scan', 'link', 'ics'];

    /** How many months of daily totals are kept (D-279). */
    public const KEEP_MONTHS = 13;

    /** @var array<int,bool> */
    private static array $ready = [];

    /** Whether the table exists yet (migration 504). */
    public static function ready(\mysqli $db): bool
    {
        $key = spl_object_id($db);
        if (isset(self::$ready[$key]) === false) {
            $stmt = $db->prepare("SELECT COUNT(*) AS `n` FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardCounts'");
            $n = 0;
            if ($stmt !== false) {
                $stmt->execute();
                $n = (int) ($stmt->get_result()->fetch_assoc()['n'] ?? 0);
                $stmt->close();
            }
            self::$ready[$key] = $n > 0;
        }

        return self::$ready[$key];
    }

    /** Forget what `ready()` found (a test creates and drops the table). */
    public static function forgetCache(): void
    {
        self::$ready = [];
    }

    /** Today on the organisation's own calendar, `Y-m-d`. */
    public static function dayFor(int $siteId): string
    {
        try {
            $zone = new \DateTimeZone(Site::timezone($siteId));
        } catch (\Throwable) {
            $zone = new \DateTimeZone('UTC');
        }

        return substr(I18n::wallClockNow($zone), 0, 10);
    }

    /**
     * Count one look at a notice. The caller has ALREADY decided the notice may be counted (it is one the
     * reader sees, or one the public door shows): this only adds one to the day's total.
     *
     * @return bool true when a count was written.
     */
    public static function bump(\mysqli $db, int $siteId, int $posterId, string $kind): bool
    {
        if ($posterId <= 0 || in_array($kind, self::KINDS, true) === false) {
            return false;
        }
        try {
            if (self::ready($db) === false) {
                return false;
            }
            $day  = self::dayFor($siteId);
            $stmt = $db->prepare(
                'INSERT INTO `tblNoticeboardCounts` (`siteID`, `posterID`, `day`, `kind`, `total`) VALUES (?, ?, ?, ?, 1) '
                . 'ON DUPLICATE KEY UPDATE `total` = LEAST(`total` + 1, 4294967295)'
            );
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('iiss', $siteId, $posterId, $day, $kind);
            $stmt->execute();
            $stmt->close();

            return true;
        } catch (\Throwable) {
            // The fault's own words are not kept: nothing here may be worth logging about a person, and a
            // missed count must never break a page.
            return false;
        }
    }

    /**
     * Count one look, but only when the notice is a LIVE one of this organisation (not removed, not a draft,
     * not a member's waiting suggestion). For the places that have no board or reader to ask (the file
     * downloads and the public door): they have already decided the notice may be shown to this person.
     */
    public static function bumpLive(\mysqli $db, int $siteId, int $posterId, string $kind): bool
    {
        try {
            if (self::ready($db) === false) {
                return false;
            }
            $stmt = $db->prepare('SELECT 1 FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ? AND `isDeleted` = 0 AND `isDraft` = 0 LIMIT 1');
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('ii', $posterId, $siteId);
            $stmt->execute();
            $there = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
        } catch (\Throwable) {
            return false;
        }

        return $there === true && self::bump($db, $siteId, $posterId, $kind);
    }

    /**
     * Whether a signed-in person (or a key, with `$viewerId` 0) sees this notice on this board RIGHT NOW as an
     * ordinary reader: the same rule `api/noticeboard/list` applies to a reader (the board is open to them, the
     * notice is on it and live, not a draft, not a waiting suggestion, inside its days, and an event-built
     * notice only where the event may be seen). A manager reading drafts does NOT make a draft countable.
     * "Not here" for every other case, so the caller answers one 404.
     *
     * @param array<string,mixed> $board From `NoticeboardBoards::boardFor()`.
     */
    public static function readerSees(\mysqli $db, int $viewerId, int $siteId, ?array $board, int $posterId): bool
    {
        $timezone = Site::timezone($siteId);
        $today    = self::dayFor($siteId);
        $sql   = '';
        $types = '';
        $args  = [];
        $isAgg = false;
        if (NoticeboardBoards::ready($db) === true) {
            if ($board === null || NoticeboardBoards::maySee($db, $viewerId, $siteId, $board) === false) {
                return false;
            }
            if ((string) $board['kind'] === 'aggregate') {
                $isAgg = true;
                $agg   = NoticeboardBoards::aggregateWhere('', $board, $siteId, $today);
                $sql   = $agg['sql'];
                $types = $agg['types'];
                $args  = $agg['params'];
            } else {
                $bw    = NoticeboardBoards::boardWhere('', $board);
                $rw    = NoticeboardBoards::readerWhere('', $today);
                $sql   = $bw['sql'] . $rw['sql'];
                $types = $bw['types'] . $rw['types'];
                $args  = array_merge($bw['params'], $rw['params']);
            }
        }
        $stmt = $db->prepare(
            'SELECT ' . NoticeboardPosters::columnsFor($db) . ' FROM `tblNoticeboardPosters` WHERE '
            . ($isAgg === true ? '1 = 1' : '`siteID` = ? AND `isDeleted` = 0')
            . $sql . (NoticeboardSuggestions::ready($db) === true ? ' AND `suggestState` IS NULL' : '') . ' AND `posterID` = ?'
        );
        if ($stmt === false) {
            return false;
        }
        if ($isAgg === true) {
            $stmt->bind_param($types . 'i', ...[...$args, $posterId]);
        } else {
            $stmt->bind_param('i' . $types . 'i', ...[$siteId, ...$args, $posterId]);
        }
        $stmt->execute();
        $found = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        if ($found === []) {
            return false;
        }
        if (NoticeboardBoards::ready($db) === true) {
            $found = NoticeboardEvents::visibleTo($db, $viewerId, $siteId, $found);
            $found = NoticeboardSchedule::liveRows($found, $timezone, NoticeboardSchedule::VIEW_READER, ' · ', null, NoticeboardBoards::defaultBoardId($db, $siteId));
        }

        return $found !== [];
    }

    /**
     * The totals the board's managers see: for each notice, the last 30 days and everything kept (up to 13
     * months), by kind. Only the notices asked for, only this organisation. Numbers only.
     *
     * @param list<int> $posterIds
     *
     * @return array<int, array{last30: array<string,int>, all: array<string,int>}> Keyed by notice number.
     */
    public static function totalsFor(\mysqli $db, int $siteId, array $posterIds): array
    {
        $out = [];
        foreach ($posterIds as $id) {
            $out[(int) $id] = ['last30' => array_fill_keys(self::KINDS, 0), 'all' => array_fill_keys(self::KINDS, 0)];
        }
        if ($posterIds === [] || self::ready($db) === false) {
            return $out;
        }
        try {
            $from  = (new \DateTimeImmutable(self::dayFor($siteId) . ' 00:00:00', new \DateTimeZone('UTC')))->modify('-29 days')->format('Y-m-d');
            $marks = implode(',', array_fill(0, count($posterIds), '?'));
            $stmt  = $db->prepare(
                'SELECT `posterID`, `kind`, SUM(`total`) AS `all`, SUM(CASE WHEN `day` >= ? THEN `total` ELSE 0 END) AS `recent` '
                . 'FROM `tblNoticeboardCounts` WHERE `siteID` = ? AND `posterID` IN (' . $marks . ') GROUP BY `posterID`, `kind`'
            );
            if ($stmt === false) {
                return $out;
            }
            $stmt->bind_param('si' . str_repeat('i', count($posterIds)), $from, $siteId, ...array_map('intval', $posterIds));
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $pid = (int) $row['posterID'];
                if (isset($out[$pid]) === true && in_array((string) $row['kind'], self::KINDS, true) === true) {
                    $out[$pid]['all'][(string) $row['kind']]     = (int) $row['all'];
                    $out[$pid]['last30'][(string) $row['kind']]  = (int) $row['recent'];
                }
            }
            $stmt->close();
        } catch (\Throwable) {
            // A figure that cannot be read is shown as nothing counted; the page still draws.
        }

        return $out;
    }

    /**
     * The nightly clear-out: delete daily totals older than thirteen months, each organisation measured on its
     * OWN calendar. With `$reallyDelete` false, only count them.
     *
     * @return int rows (deleted or counted), or -1 when it could not be done (the table is missing, or a fault).
     */
    public static function sweep(\mysqli $db, bool $reallyDelete): int
    {
        try {
            if (self::ready($db) === false) {
                return 0;
            }
            $sites = $db->query('SELECT DISTINCT `siteID` FROM `tblNoticeboardCounts`');
            if ($sites === false) {
                return -1;
            }
            $total = 0;
            foreach ($sites->fetch_all(MYSQLI_ASSOC) as $one) {
                $siteId = (int) $one['siteID'];
                $cut    = (new \DateTimeImmutable(self::dayFor($siteId) . ' 00:00:00', new \DateTimeZone('UTC')))
                    ->modify('-' . self::KEEP_MONTHS . ' months')->format('Y-m-d');
                $stmt = $db->prepare(
                    ($reallyDelete === true ? 'DELETE FROM' : 'SELECT COUNT(*) AS `n` FROM')
                    . ' `tblNoticeboardCounts` WHERE `siteID` = ? AND `day` < ?'
                );
                if ($stmt === false) {
                    return -1;
                }
                $stmt->bind_param('is', $siteId, $cut);
                $stmt->execute();
                $total += $reallyDelete === true ? max(0, $stmt->affected_rows) : (int) ($stmt->get_result()->fetch_assoc()['n'] ?? 0);
                $stmt->close();
            }

            return $total;
        } catch (\Throwable) {
            return -1;
        }
    }
}
