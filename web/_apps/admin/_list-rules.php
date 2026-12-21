<?php
// Path: _apps/admin/_list-rules.php
/**
 * -----------------------------------------------------------------------------
 * The rules the History and Error log lists share (#1263, A12-A14)
 * -----------------------------------------------------------------------------
 * ONE place for three questions that used to be answered twice, by two files that
 * could (and did) disagree:
 *
 *   1. Which activity records does a filter pick? The History page AND its CSV
 *      export ask `activityWhere()`. The export used to carry its own clause,
 *      `siteID = ? OR siteID IS NULL`, for EVERY administrator, while the page
 *      showed an ordinary administrator only `siteID = ?` — so the file held
 *      records the screen did not (the ones with no organisation at all). One
 *      function now; the file is exactly what the page would list.
 *   2. Which errors does an administrator see, and so may change? The Error log
 *      page AND every write to it (one resolve, one un-resolve, a ticked batch)
 *      ask `errorOrgRule()`. The single "resolve" used to be
 *      `UPDATE tblErrors … WHERE errorID = ?` with no organisation test, so one
 *      organisation's administrator could resolve another's error by posting its
 *      number. The page never offered that, which is why nothing noticed.
 *   3. What counts as a typed value: a text, a real calendar day. `$_GET['x']`
 *      can be an ARRAY (`?x[]=1`), and `trim()` on one throws; every reader
 *      here refuses a non-string as "nothing typed".
 *
 * WHAT THIS FILE DOES NOT DO: it decides who may open a page (each page keeps
 * its own administrator check), and it prints nothing.
 *
 * A date typed on a filter is a DAY ON THE ORGANISATION'S CALENDAR. The records
 * are stored in UTC, so a day is turned into the two UTC moments that bound it
 * in the organisation's own zone (`utcBounds()`), the same reading the page
 * prints times in. The end is EXCLUSIVE (the start of the next day), so a day
 * of 23 or 25 hours on a clock-change night is still the whole day.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Admin;

use Portal\Core\GdprEraser;
use Portal\Core\Giving;

final class ListRules
{
    /** The most rows one CSV export holds. The page and the file both say this number. */
    public const EXPORT_CAP = 5000;

    /** The most errors one ticked batch may name (a page shows 50; this is a ceiling, not a feature). */
    public const BATCH_CAP = 200;

    /** The longest search text taken. */
    public const SEARCH_MAX = 100;

    /** A value typed into a filter, or '' when none was (or it was an array, an object, anything not text). */
    public static function word(mixed $value, int $max = 100): string
    {
        if (is_string($value) === false) {
            return '';
        }

        return mb_substr(trim($value), 0, $max);
    }

    /** A real calendar day as YYYY-MM-DD, or '' (a day that does not exist is not "close enough"). */
    public static function day(mixed $value): string
    {
        return Giving::isRealDay($value) === true ? (string) $value : '';
    }

    /** A whole number of at least 1 as text, or ''. */
    public static function number(mixed $value): string
    {
        $text = self::word($value, 12);

        return (preg_match('/\A[1-9][0-9]{0,9}\z/', $text) === 1) ? $text : '';
    }

    /**
     * The UTC moment (as stored) at which a day starts on the organisation's calendar;
     * with `$nextDay`, the moment the FOLLOWING day starts (an exclusive end).
     *
     * @param string $day  A real day, YYYY-MM-DD (see `day()`).
     * @param string $zone The organisation's zone name (`Site::timezone()`).
     */
    public static function utcBounds(string $day, string $zone, bool $nextDay): string
    {
        try {
            $tz    = new \DateTimeZone($zone);
            $start = new \DateTimeImmutable($day . ' 00:00:00', $tz);
            if ($nextDay === true) {
                $start = $start->modify('+1 day');
            }

            return $start->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            // An unreadable zone must not turn a filter into a fatal page: read the day as UTC.
            return $day . ($nextDay === true ? ' 24:00:00' : ' 00:00:00');
        }
    }

    /** `%` and `_` typed by somebody are letters to a search, not wildcards. The escape character is `|`. */
    public static function likePattern(string $text): string
    {
        return '%' . str_replace(['|', '%', '_'], ['||', '|%', '|_'], $text) . '%';
    }

    // ------------------------------------------------------------------------
    // 📋 History (activity records)
    // ------------------------------------------------------------------------

    /**
     * The filters of the History page, from a request's values (`$_GET` for the
     * page, `$_POST` for the export). Each is '' when not given or not valid, so
     * a stray `?user[]=1` is "no filter", never an error.
     *
     * @param array<string,mixed> $source
     *
     * @return array{type:string,user:string,from:string,to:string,q:string}
     */
    public static function activityFilters(array $source): array
    {
        return [
            'type' => self::word($source['type'] ?? null, 100),
            'user' => self::number($source['user'] ?? null),
            'from' => self::day($source['from'] ?? null),
            'to'   => self::day($source['to'] ?? null),
            'q'    => self::word($source['q'] ?? null, self::SEARCH_MAX),
        ];
    }

    /**
     * ONE definition of "the activity records this administrator's filter picks",
     * for the page's list, its count AND the CSV export.
     *
     * An ordinary administrator sees their own organisation's records; the
     * installation's administrator sees all of them (the History page's own rule
     * since before the export existed).
     *
     * @param array{type:string,user:string,from:string,to:string,q:string} $f
     *
     * @return array{0:string,1:string,2:list<mixed>} the WHERE text ('' or 'WHERE …'), bind types, values
     */
    public static function activityWhere(bool $isUmbrella, int $siteId, array $f, string $zone): array
    {
        $conditions = [];
        $types      = '';
        $params     = [];

        if ($isUmbrella === false) {
            $conditions[] = 'a.siteID = ?';
            $types       .= 'i';
            $params[]     = $siteId;
        }
        if ($f['type'] !== '') {
            $conditions[] = 'a.activityType = ?';
            $types       .= 's';
            $params[]     = $f['type'];
        }
        if ($f['user'] !== '') {
            $conditions[] = 'a.userID = ?';
            $types       .= 'i';
            $params[]     = (int) $f['user'];
        }
        if ($f['from'] !== '') {
            $conditions[] = 'a.timestamp >= ?';
            $types       .= 's';
            $params[]     = self::utcBounds($f['from'], $zone, false);
        }
        if ($f['to'] !== '') {
            $conditions[] = 'a.timestamp < ?';
            $types       .= 's';
            $params[]     = self::utcBounds($f['to'], $zone, true);
        }
        if ($f['q'] !== '') {
            $conditions[] = "a.activityDescription LIKE ? ESCAPE '|'";
            $types       .= 's';
            $params[]     = self::likePattern($f['q']);
        }

        return [count($conditions) > 0 ? 'WHERE ' . implode(' AND ', $conditions) : '', $types, $params];
    }

    /**
     * The people the History page's "person" box offers: THIS organisation's own
     * members and nobody else. It used to list everybody who had ever left a
     * record anywhere the viewer could see, which on the installation's
     * administrator's page was every person on the installation. An account
     * erased on request is left out (it has no name to offer).
     *
     * @return list<array{userID:int,fullName:string}>
     */
    public static function members(\mysqli $db, int $siteId): array
    {
        $out  = [];
        $stmt = $db->prepare(
            'SELECT u.userID, u.fullName FROM tblUserSites us '
            . 'JOIN tblUsers u ON u.userID = us.userID '
            . 'WHERE us.siteID = ? AND us.isActive = 1 AND NOT ' . GdprEraser::emptiedAccountSql('u') . ' '
            . 'ORDER BY u.fullName ASC LIMIT 1000'
        );
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $out[] = ['userID' => (int) $row['userID'], 'fullName' => (string) $row['fullName']];
        }
        $stmt->close();

        return $out;
    }

    // ------------------------------------------------------------------------
    // 🔴 Error log
    // ------------------------------------------------------------------------

    /**
     * The filters of the Error log page, from `$_GET` or `$_POST`.
     *
     * @param array<string,mixed> $source
     *
     * @return array{platform:string,severity:string,resolved:string,from:string,to:string}
     */
    public static function errorFilters(array $source): array
    {
        $resolved = self::word($source['resolved'] ?? null, 1);

        return [
            'platform' => self::word($source['platform'] ?? null, 100),
            'severity' => self::word($source['severity'] ?? null, 100),
            'resolved' => ($resolved === '0' || $resolved === '1') ? $resolved : '',
            'from'     => self::day($source['from'] ?? null),
            'to'       => self::day($source['to'] ?? null),
        ];
    }

    /**
     * THE organisation rule for the error log: which errors an administrator may
     * see AND change. An ordinary administrator: this organisation's. The
     * installation's administrator: every organisation's. Asked by the list, the
     * count, the single resolve, the single un-resolve and the ticked batch.
     *
     * @return array{0:string,1:string,2:list<mixed>} SQL ('' for everybody), bind types, values
     */
    public static function errorOrgRule(bool $isUmbrella, int $siteId, string $alias = 'e'): array
    {
        if ($isUmbrella === true) {
            return ['', '', []];
        }

        return [$alias . '.siteID = ?', 'i', [$siteId]];
    }

    /**
     * @param array{platform:string,severity:string,resolved:string,from:string,to:string} $f
     *
     * @return array{0:string,1:string,2:list<mixed>}
     */
    public static function errorWhere(bool $isUmbrella, int $siteId, array $f, string $zone): array
    {
        $conditions = [];
        $types      = '';
        $params     = [];

        [$orgSql, $orgTypes, $orgParams] = self::errorOrgRule($isUmbrella, $siteId);
        if ($orgSql !== '') {
            $conditions[] = $orgSql;
            $types       .= $orgTypes;
            array_push($params, ...$orgParams);
        }
        if ($f['platform'] !== '') {
            $conditions[] = 'e.errorPlatform = ?';
            $types       .= 's';
            $params[]     = $f['platform'];
        }
        if ($f['severity'] !== '') {
            $conditions[] = 'e.errorSeverity = ?';
            $types       .= 's';
            $params[]     = $f['severity'];
        }
        if ($f['resolved'] !== '') {
            $conditions[] = 'e.isResolved = ?';
            $types       .= 'i';
            $params[]     = (int) $f['resolved'];
        }
        if ($f['from'] !== '') {
            $conditions[] = 'e.createdAt >= ?';
            $types       .= 's';
            $params[]     = self::utcBounds($f['from'], $zone, false);
        }
        if ($f['to'] !== '') {
            $conditions[] = 'e.createdAt < ?';
            $types       .= 's';
            $params[]     = self::utcBounds($f['to'], $zone, true);
        }

        return [count($conditions) > 0 ? 'WHERE ' . implode(' AND ', $conditions) : '', $types, $params];
    }

    /**
     * Error numbers named by a form: whole numbers of at least 1, no repeats, at
     * most BATCH_CAP. Anything that is not a list of such numbers gives [].
     *
     * @return list<int>
     */
    public static function errorNumbers(mixed $posted): array
    {
        if (is_array($posted) === false) {
            return [];
        }
        $ids = [];
        foreach ($posted as $one) {
            $text = self::number($one);
            if ($text !== '') {
                $ids[(int) $text] = true;
            }
            if (count($ids) >= self::BATCH_CAP) {
                break;
            }
        }

        return array_keys($ids);
    }

    /**
     * Mark errors resolved (or not), in ONE statement, under the organisation rule.
     * The error numbers come from a form, so a number belonging to another
     * organisation is simply not matched: nothing is changed and nothing says it
     * exists. Resolving touches only errors still open (and un-resolving only
     * those resolved), so the count returned is the number REALLY changed.
     *
     * @param list<int> $ids
     *
     * @return int how many errors were changed; -1 when the statement could not be run
     */
    public static function setResolved(\mysqli $db, array $ids, bool $resolved, int $actorId, bool $isUmbrella, int $siteId): int
    {
        if (count($ids) === 0) {
            return 0;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        [$orgSql, $orgTypes, $orgParams] = self::errorOrgRule($isUmbrella, $siteId, 'tblErrors');

        if ($resolved === true) {
            $sql   = 'UPDATE tblErrors SET isResolved = 1, resolvedAt = UTC_TIMESTAMP(), resolvedByID = ? '
                   . 'WHERE isResolved = 0 AND errorID IN (' . $marks . ')';
            $types = 'i' . str_repeat('i', count($ids));
            $bind  = array_merge([$actorId], $ids);
        } else {
            $sql   = 'UPDATE tblErrors SET isResolved = 0, resolvedAt = NULL, resolvedByID = NULL '
                   . 'WHERE isResolved = 1 AND errorID IN (' . $marks . ')';
            $types = str_repeat('i', count($ids));
            $bind  = $ids;
        }
        if ($orgSql !== '') {
            $sql   .= ' AND ' . $orgSql;
            $types .= $orgTypes;
            array_push($bind, ...$orgParams);
        }

        try {
            $stmt = $db->prepare($sql);
            if ($stmt === false) {
                return -1;
            }
            $stmt->bind_param($types, ...$bind);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();

            return max(0, (int) $changed);
        } catch (\Throwable $e) {
            return -1;
        }
    }
}
