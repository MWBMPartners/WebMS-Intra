<?php
// Path: _core/AttendanceReport.php
/**
 * -----------------------------------------------------------------------------
 * Attendance report: the ONE place a figure is worked out (D-297) 📊
 * -----------------------------------------------------------------------------
 * The report page, the PDF and the spreadsheet all ask this class, so the
 * three can never disagree about a number. It prints nothing, reads no `$_GET`
 * of its own (the caller passes the array) and knows nothing about Notes: the
 * word `notes` appears in none of its SQL, so a note can never reach a chart,
 * a PDF or a spreadsheet through here.
 *
 *   choices()   checks what the person asked for (dates, grouping, split,
 *               who, comparison) and says what was wrong, in words.
 *   figures()   the numbers for those choices: the totals, one bar for each
 *               month / week / year, the tree of service types, the split,
 *               the headcount groups and, if asked, a second period.
 *
 * HOW NOTHING IS COUNTED TWICE
 *   Two different things are added up and they behave differently.
 *   * HEADCOUNT is added by LINE. Each count line belongs to exactly one place
 *     in the tree: its class if it has one, else the session's own type.
 *   * RECORDS (sessions) and DATES are counted as SETS of session numbers and
 *     of days, never by adding the rows below. With "one session, a count for
 *     each class" (D-295) ONE record has lines under ten classes; adding ten
 *     rows would say ten records. A parent's figure is the number of
 *     DIFFERENT sessions beneath it.
 *
 * DAYS AND TIME ZONES
 *   `sessionDate` is a plain day, so no time zone is applied to it. Only
 *   "today" has a zone, and the CALLER works that out (`todayFor()` helps).
 *   All day arithmetic here is done in UTC, which has no clock changes, so a
 *   day is never 23 or 25 hours long as far as this class is concerned.
 *
 * WHO MAY SEE THE FIGURES
 *   This class does not check. The PAGES do, with
 *   `AttendanceAccess::mayViewTotals()`, before they call it (D-106, #529).
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class AttendanceReport
{
    /** How the bars are grouped. `year` exists for the "Several years" format only. */
    public const GROUPS = ['month', 'week', 'type', 'year'];

    /** What the headcount can be split by. */
    public const SPLITS = ['none', 'type', 'class', 'age'];

    /** Whose counts are included. `no-helpers` leaves out teachers/leaders and parents/helpers. */
    public const WHO = ['everyone', 'no-helpers'];

    /** Ways to compare with a second period. */
    public const COMPARE = ['none', 'previous', 'last-year', 'custom'];

    /** Longest range allowed, in years. Over it the request is refused in words. */
    public const MAX_YEARS = 10;

    /** Most weeks a chart may group by. Over it the request is refused in words. */
    public const MAX_WEEKS = 106;

    /** The sentence printed under the headcount groups table. */
    public const GROUP_NOTE = '"Total" means the record had no breakdown, so it is not a group beside "Adults".';

    // ── 📅 what was asked ────────────────────────────────────────────────────

    /**
     * The organisation's "today" as a plain day, from its own clock.
     */
    public static function todayFor(\DateTimeZone $zone): string
    {
        return substr(I18n::wallClockNow($zone), 0, 10);
    }

    /**
     * Checks a request. Never throws, never writes to the error log: a bad
     * value is described in `problems` and replaced by the default.
     *
     * Old addresses keep working: `?year=2026&month=5` is 1 to 31 May 2026, and
     * a month that is not 1 to 12 means the whole year.
     *
     * @param array<string, mixed> $get   The request (usually `$_GET`).
     * @param string               $today A real day, `Y-m-d`, on the organisation's clock.
     *
     * @return array{choices: array{from: string, to: string, group: string, split: string, who: string, compare: string, compareFrom: string, compareTo: string}, problems: list<string>, refused: bool}
     */
    public static function choices(array $get, string $today): array
    {
        $problems = [];
        $refused  = false;
        if (self::isRealDay($today) === false) {
            $today = gmdate('Y-m-d');
        }

        // ── dates ──
        $thisYear = [substr($today, 0, 4) . '-01-01', substr($today, 0, 4) . '-12-31'];
        [$from, $to] = $thisYear;
        $hasFrom = array_key_exists('from', $get);
        $hasTo   = array_key_exists('to', $get);
        if ($hasFrom === true || $hasTo === true) {
            $f = $get['from'] ?? null;
            $t = $get['to'] ?? null;
            if (is_string($f) === true && is_string($t) === true && self::isRealDay(trim($f)) === true && self::isRealDay(trim($t)) === true) {
                [$from, $to] = [trim($f), trim($t)];
            } else {
                $problems[] = 'Both a start date and an end date are needed, each a real day written as year-month-day. This year is shown instead.';
            }
        } elseif (array_key_exists('year', $get) === true || array_key_exists('month', $get) === true) {
            // The old address: ?year=2026&month=5
            $y = is_string($get['year'] ?? null) && ctype_digit((string) $get['year']) ? (int) $get['year'] : (int) substr($today, 0, 4);
            if ($y < 1900 || $y > 9999) {
                $y = (int) substr($today, 0, 4);
            }
            $m = is_string($get['month'] ?? null) && ctype_digit((string) $get['month']) ? (int) $get['month'] : 0;
            $yy = sprintf('%04d', $y);
            if ($m >= 1 && $m <= 12) {
                $from = sprintf('%s-%02d-01', $yy, $m);
                $to   = self::lastDayOfMonth($from);
            } else {
                $from = $yy . '-01-01';
                $to   = $yy . '-12-31';
            }
        }
        if (strcmp($from, $to) > 0) {
            $problems[] = 'The start date is after the end date. This year is shown instead.';
            [$from, $to] = $thisYear;
        }
        if (self::rangeTooLong($from, $to) === true) {
            $problems[] = 'That range is longer than ' . self::MAX_YEARS . ' years, which is the most a report covers. Choose a shorter range. This year is shown instead.';
            [$from, $to] = $thisYear;
            $refused     = true;
        }

        // ── the words ──
        $group = self::word($get, 'group', self::GROUPS, 'month', $problems);
        $split = self::word($get, 'split', self::SPLITS, 'none', $problems);
        $who   = self::word($get, 'who', self::WHO, 'everyone', $problems);
        $kind  = self::word($get, 'compare', self::COMPARE, 'none', $problems);

        if ($group === 'week' && self::weeksIn($from, $to) > self::MAX_WEEKS) {
            $problems[] = 'That range is more than ' . self::MAX_WEEKS . ' weeks, which is too many bars to read. It is grouped by month instead; choose a shorter range to see weeks.';
            $group      = 'month';
            $refused    = true;
        }

        // ── the second period ──
        $cFrom = '';
        $cTo   = '';
        if ($kind === 'previous') {
            [$cFrom, $cTo] = self::periodBefore($from, $to);
        } elseif ($kind === 'last-year') {
            $cFrom = self::sameDayLastYear($from);
            $cTo   = self::sameDayLastYear($to);
        } elseif ($kind === 'custom') {
            $f = $get['compareFrom'] ?? null;
            $t = $get['compareTo'] ?? null;
            if (is_string($f) === true && is_string($t) === true && self::isRealDay(trim($f)) === true && self::isRealDay(trim($t)) === true && strcmp(trim($f), trim($t)) <= 0) {
                $cFrom = trim($f);
                $cTo   = trim($t);
            } else {
                $problems[] = 'The second period needs a start date and an end date, in that order, each a real day. It is not shown.';
                $kind       = 'none';
            }
        }
        if ($kind !== 'none' && self::rangeTooLong($cFrom, $cTo) === true) {
            $problems[] = 'The second period is longer than ' . self::MAX_YEARS . ' years, which is the most a report covers. It is not shown.';
            $kind       = 'none';
            $cFrom      = '';
            $cTo        = '';
            $refused    = true;
        }
        if ($kind !== 'none' && $group === 'week' && self::weeksIn($cFrom, $cTo) > self::MAX_WEEKS) {
            $problems[] = 'The second period is more than ' . self::MAX_WEEKS . ' weeks. It is not shown.';
            $kind       = 'none';
            $cFrom      = '';
            $cTo        = '';
            $refused    = true;
        }

        return [
            'choices'  => [
                'from' => $from, 'to' => $to, 'group' => $group, 'split' => $split, 'who' => $who,
                'compare' => $kind, 'compareFrom' => $cFrom, 'compareTo' => $cTo,
            ],
            'problems' => $problems,
            'refused'  => $refused,
        ];
    }

    /** One word out of a fixed list; anything else (an array too) is the default, with a problem. */
    private static function word(array $get, string $key, array $allowed, string $default, array &$problems): string
    {
        if (array_key_exists($key, $get) === false) {
            return $default;
        }
        $v = $get[$key];
        if (is_string($v) === true && in_array($v, $allowed, true) === true) {
            return $v;
        }
        $problems[] = 'The choice "' . $key . '" was not recognised, so the usual one is used.';

        return $default;
    }

    // ── 🗓️ day arithmetic (all in UTC, so no day is ever 23 or 25 hours) ─────

    /** Is this a real calendar day written exactly as year-month-day? */
    public static function isRealDay(string $day): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) !== 1) {
            return false;
        }

        return (int) $m[1] >= 1000 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function utc(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone('UTC'));
    }

    /** A day moved by whole days, e.g. `addDays('2026-03-29', 1)`. */
    public static function addDays(string $day, int $days): string
    {
        $sign = $days < 0 ? '-' : '+';

        return self::utc($day)->modify($sign . abs($days) . ' days')->format('Y-m-d');
    }

    /** Whole days from the first day to the second (a same-day range is 0). */
    private static function daysBetween(string $from, string $to): int
    {
        return (int) self::utc($from)->diff(self::utc($to))->format('%r%a');
    }

    private static function lastDayOfMonth(string $day): string
    {
        return self::utc(substr($day, 0, 8) . '01')->modify('last day of this month')->format('Y-m-d');
    }

    /** The Monday of the week a day is in (Monday to Sunday weeks). */
    public static function mondayOf(string $day): string
    {
        $n = (int) self::utc($day)->format('N');

        return self::addDays($day, -($n - 1));
    }

    private static function weeksIn(string $from, string $to): int
    {
        return intdiv(self::daysBetween(self::mondayOf($from), self::mondayOf($to)), 7) + 1;
    }

    /** Is the range longer than MAX_YEARS years? (Ten years from 1 Jan is up to 31 Dec of the tenth.) */
    private static function rangeTooLong(string $from, string $to): bool
    {
        $limit = self::utc($from)->modify('+' . self::MAX_YEARS . ' years')->modify('-1 day')->format('Y-m-d');

        return strcmp($to, $limit) > 0;
    }

    /** The same day a year earlier. 29 February becomes 28 February. */
    private static function sameDayLastYear(string $day): string
    {
        $y = (int) substr($day, 0, 4) - 1;
        $m = (int) substr($day, 5, 2);
        $d = (int) substr($day, 8, 2);
        while (checkdate($m, $d, $y) === false && $d > 28) {
            $d--;
        }

        return sprintf('%04d-%02d-%02d', $y, $m, $d);
    }

    /**
     * The period just before: whole months before whole months (a calendar
     * month against the calendar month before it), otherwise the same number
     * of days immediately before the start.
     *
     * @return array{0: string, 1: string}
     */
    private static function periodBefore(string $from, string $to): array
    {
        if (substr($from, 8, 2) === '01' && $to === self::lastDayOfMonth($to)) {
            $k      = ((int) substr($to, 0, 4) * 12 + (int) substr($to, 5, 2)) - ((int) substr($from, 0, 4) * 12 + (int) substr($from, 5, 2)) + 1;
            $before = self::addDays($from, -1);
            $start  = self::utc($from)->modify('-' . $k . ' months')->format('Y-m-d');

            return [$start, $before];
        }
        $n   = self::daysBetween($from, $to) + 1;
        $end = self::addDays($from, -1);

        return [self::addDays($end, -($n - 1)), $end];
    }

    // ── 🔢 the figures ───────────────────────────────────────────────────────

    /**
     * Works out the report for checked choices.
     *
     * @param array{from: string, to: string, group: string, split: string, who: string, compare: string, compareFrom: string, compareTo: string} $choices From `choices()`.
     *
     * @return array<string, mixed> `main` (the period asked for), `compare` (a second period or null) and
     *                              `comparison` (the two side by side, or null). See `period()` for the shape.
     */
    public static function figures(\mysqli $db, int $siteId, array $choices): array
    {
        $types = self::readTypes($db, $siteId);
        $main  = self::period($db, $siteId, $types, $choices['from'], $choices['to'], $choices['group'], $choices['split'], $choices['who']);

        $compare    = null;
        $comparison = null;
        if ($choices['compare'] !== 'none' && $choices['compareFrom'] !== '' && $choices['compareTo'] !== '') {
            $compare    = self::period($db, $siteId, $types, $choices['compareFrom'], $choices['compareTo'], $choices['group'], $choices['split'], $choices['who']);
            $comparison = self::compareTwo($main, $compare);
        }

        return ['main' => $main, 'compare' => $compare, 'comparison' => $comparison];
    }

    /**
     * Service types for one organisation, with the parent that counts: a parent
     * that is missing, belongs to another organisation (never read) or sits in a
     * loop leaves the type at the top level instead of dropping it.
     *
     * @return array<int, array{parent: ?int, name: string, slug: string, code: string, sort: int, active: bool, age: ?string}>
     */
    private static function readTypes(\mysqli $db, int $siteId): array
    {
        $rows = [];
        $stmt = $db->prepare(
            'SELECT `serviceTypeID`, `parentID`, `typeName`, `typeSlug`, `shortCode`, `sortOrder`, `isActive`, `ageGroup` '
            . 'FROM `tblAttendanceServiceTypes` WHERE `siteID` = ?'
        );
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $rows[(int) $r['serviceTypeID']] = [
                'parent' => $r['parentID'] === null ? null : (int) $r['parentID'],
                'name'   => (string) $r['typeName'],
                'slug'   => (string) $r['typeSlug'],
                'code'   => AttendanceRules::shortCodeFor((string) $r['typeName'], $r['shortCode'] === null ? null : (string) $r['shortCode']),
                'sort'   => (int) $r['sortOrder'],
                'active' => (int) $r['isActive'] === 1,
                'age'    => $r['ageGroup'] === null ? null : (string) $r['ageGroup'],
            ];
        }
        $stmt->close();

        // The parent that counts: only one that exists here, and never one that leads back to the type itself.
        $effective = [];
        foreach ($rows as $id => $row) {
            $p = $row['parent'];
            if ($p === null || isset($rows[$p]) === false || $p === $id) {
                $effective[$id] = null;
                continue;
            }
            $seen = [$id => true];
            $next = $p;
            $loop = false;
            while ($next !== null && isset($rows[$next]) === true) {
                if (isset($seen[$next]) === true) {
                    $loop = $next === $id;
                    break;
                }
                $seen[$next] = true;
                $next        = $rows[$next]['parent'];
            }
            $effective[$id] = $loop === true ? null : $p;
        }
        foreach ($rows as $id => $row) {
            $rows[$id]['parent'] = $effective[$id];
        }

        return $rows;
    }

    /**
     * One period.
     *
     * Returns: from, to, group, split, who; totals (records, dates, headcount,
     * averagePerRecord, averagePerDate); plainHeadcount (added up a different,
     * simple way, for the self-check); series (a bar for each month / week /
     * year, empty for "by type"); tree (rows); parts (the split's totals);
     * groups (headcount groups); warnings; bothWays (types recorded both ways).
     *
     * @param array<int, array<string, mixed>> $types
     *
     * @return array<string, mixed>
     */
    private static function period(\mysqli $db, int $siteId, array $types, string $from, string $to, string $group, string $split, string $who): array
    {
        $sessions = self::readSessions($db, $siteId, $from, $to);

        // ── where each type sits ──
        $kids = [];
        foreach ($types as $id => $t) {
            if ($t['parent'] !== null) {
                $kids[$t['parent']][] = $id;
            }
        }
        $order = static function (array $ids) use ($types): array {
            usort($ids, static function (int $a, int $b) use ($types): int {
                return [$types[$a]['sort'], strtolower($types[$a]['name']), $a] <=> [$types[$b]['sort'], strtolower($types[$b]['name']), $b];
            });

            return $ids;
        };
        $roots = [];
        foreach ($types as $id => $t) {
            if ($t['parent'] === null) {
                $roots[] = $id;
            }
        }
        $roots = $order($roots);
        foreach ($kids as $p => $list) {
            $kids[$p] = $order($list);
        }

        // ── the buckets (bars) ──
        $buckets = self::makeBuckets($from, $to, $group);

        // ── one pass over the lines ──
        $direct       = [];      // node id => ['s' => set, 'd' => set, 'h' => int]
        $nodeOf       = static function (array $session, ?int $classId) use ($types): int {
            if ($classId !== null && isset($types[$classId]) === true) {
                return $classId;
            }

            return isset($types[$session['type']]) === true ? $session['type'] : 0;
        };
        $plainHead    = 0;
        $allSessions  = [];
        $allDays      = [];
        $groups       = [];
        $partTotals   = [];
        $bucketData   = [];
        $oneSession   = [];      // type id => true: a session of this type has lines for classes
        $seenTypes    = [];      // type id => true: a session was recorded for this type

        foreach ($sessions as $s) {
            $sid = $s['id'];
            $allSessions[$sid] = true;
            $allDays[$s['day']] = true;
            $seenTypes[$s['type']] = true;
            $bi = $buckets['index'] === null ? null : self::bucketIndex($buckets, $s['day']);
            if ($bi !== null) {
                $bucketData[$bi]['s'][$sid]      = true;
                $bucketData[$bi]['d'][$s['day']] = true;
            }
            $lines = $s['lines'];
            if (count($lines) === 0) {
                $n = $nodeOf($s, null);
                $direct[$n]['s'][$sid]      = true;
                $direct[$n]['d'][$s['day']] = true;
                continue;
            }
            foreach ($lines as $ln) {
                $n = $nodeOf($s, $ln['class']);
                $direct[$n]['s'][$sid]      = true;
                $direct[$n]['d'][$s['day']] = true;
                if ($ln['class'] !== null) {
                    $oneSession[$s['type']] = true;
                }
                $skip = $who === 'no-helpers' && ($ln['who'] === 'leaders' || $ln['who'] === 'helpers');
                if ($skip === true) {
                    continue;
                }
                $h = $ln['head'];
                $direct[$n]['h'] = ($direct[$n]['h'] ?? 0) + $h;
                $plainHead      += $h;
                $groups[$ln['label']] = ($groups[$ln['label']] ?? 0) + $h;
                if ($split !== 'none') {
                    $key = self::partKey($types, $n, $split);
                    $partTotals[$key] = ($partTotals[$key] ?? 0) + $h;
                    if ($bi !== null) {
                        $bucketData[$bi]['parts'][$key] = ($bucketData[$bi]['parts'][$key] ?? 0) + $h;
                    }
                }
                if ($bi !== null) {
                    $bucketData[$bi]['h'] = ($bucketData[$bi]['h'] ?? 0) + $h;
                }
            }
        }

        // ── the tree: every node's total is its own figures plus everything under it ──
        $totalCache = [];
        $totalOf = null;
        $totalOf = static function (int $id) use (&$totalOf, &$totalCache, $direct, $kids): array {
            if (isset($totalCache[$id]) === true) {
                return $totalCache[$id];
            }
            $t = [
                's' => $direct[$id]['s'] ?? [],
                'd' => $direct[$id]['d'] ?? [],
                'h' => $direct[$id]['h'] ?? 0,
            ];
            foreach ($kids[$id] ?? [] as $child) {
                $c = $totalOf($child);
                $t['s'] += $c['s'];
                $t['d'] += $c['d'];
                $t['h'] += $c['h'];
            }

            return $totalCache[$id] = $t;
        };

        $rows = [];
        $emit = null;
        $emit = static function (int $id, int $level) use (&$emit, &$rows, &$totalOf, $types, $kids, $direct): void {
            $total = $totalOf($id);
            if (count($total['s']) === 0) {
                return;
            }
            $t = $types[$id] ?? ['name' => 'Type not found', 'code' => '', 'active' => true, 'parent' => null];
            $rows[] = [
                'nodeID' => $id, 'level' => $level, 'kind' => 'type', 'label' => $t['name'], 'code' => $t['code'],
                'path' => self::pathOf($types, $id), 'isActive' => $t['active'],
                'total' => self::fig($total['s'], $total['d'], $total['h']),
                'direct' => self::fig($direct[$id]['s'] ?? [], $direct[$id]['d'] ?? [], $direct[$id]['h'] ?? 0),
            ];
            $emittedBelow = false;
            foreach ($kids[$id] ?? [] as $child) {
                $before = count($rows);
                $emit($child, $level + 1);
                if (count($rows) > $before) {
                    $emittedBelow = true;
                }
            }
            if ($emittedBelow === true && count($direct[$id]['s'] ?? []) > 0) {
                $own = self::fig($direct[$id]['s'], $direct[$id]['d'] ?? [], $direct[$id]['h'] ?? 0);
                $rows[] = [
                    'nodeID' => $id, 'level' => $level + 1, 'kind' => 'direct', 'label' => $t['name'] . ', not by class',
                    'code' => $t['code'], 'path' => self::pathOf($types, $id), 'isActive' => $t['active'],
                    'total' => $own, 'direct' => $own,
                ];
            }
        };
        foreach ($roots as $r) {
            $emit($r, 0);
        }
        $emit(0, 0);   // sessions whose type cannot be read

        // ── self-check: the top rows must add up to the plain total ──
        $topHead = 0;
        foreach ($rows as $r) {
            if ($r['level'] === 0 && $r['kind'] === 'type') {
                $topHead += $r['total']['headcount'];
            }
        }
        $selfCheck = ['ok' => $topHead === $plainHead, 'treeHeadcount' => $topHead, 'plainHeadcount' => $plainHead];

        // ── the split's parts, in tree order ──
        $parts = self::orderParts($types, $rows, $split, $partTotals);

        // ── the bars ──
        $series = [];
        if ($buckets['index'] !== null) {
            foreach ($buckets['list'] as $i => $b) {
                $bd = $bucketData[$i] ?? [];
                $f  = self::fig($bd['s'] ?? [], $bd['d'] ?? [], $bd['h'] ?? 0);
                $bp = [];
                foreach ($parts as $p) {
                    $bp[$p['key']] = (int) ($bd['parts'][$p['key']] ?? 0);
                }
                $series[] = $b + $f + ['parts' => $bp];
            }
        }

        // ── headcount groups ──
        arsort($groups);
        $groupRows = [];
        foreach ($groups as $label => $count) {
            $groupRows[] = ['label' => (string) $label, 'headcount' => (int) $count];
        }

        // ── types recorded both ways: a session for the parent with class lines AND a session for a class ──
        $bothWays = [];
        foreach (array_keys($oneSession) as $parentType) {
            $below = self::descendantsOf($kids, $parentType);
            foreach ($below as $d) {
                if (isset($seenTypes[$d]) === true) {
                    $bothWays[] = $types[$parentType]['name'] ?? 'Type not found';
                    break;
                }
            }
        }

        $warnings = [];
        if ($selfCheck['ok'] === false) {
            $warnings[] = 'The figures for each service type do not add up to the overall total, so the subtotals are not shown as reliable. This has been noted.';
        }
        foreach ($bothWays as $name) {
            $warnings[] = $name . ' is recorded both ways in this period (one record with a count for each class, and a record for each class), so its classes may be counted in both. Check the records.';
        }
        foreach ($series as $b) {
            if ($b['partial'] === true) {
                $warnings[] = 'The first or last ' . ($group === 'week' ? 'week' : ($group === 'year' ? 'year' : 'month')) . ' is only part of one, because the dates cut it short.';
                break;
            }
        }

        return [
            'from' => $from, 'to' => $to, 'group' => $group, 'split' => $split, 'who' => $who,
            'totals' => self::fig($allSessions, $allDays, $plainHead),
            'plainHeadcount' => $plainHead,
            'series' => $series,
            'tree' => $rows,
            'parts' => $parts,
            'groups' => $groupRows,
            'groupNote' => self::GROUP_NOTE,
            'warnings' => $warnings,
            'bothWays' => $bothWays,
            'selfCheck' => $selfCheck,
        ];
    }

    /**
     * Every session in range with its count lines. Notes are NOT read.
     *
     * @return list<array{id: int, day: string, type: int, lines: list<array{head: int, label: string, class: ?int, who: ?string}>}>
     */
    private static function readSessions(\mysqli $db, int $siteId, string $from, string $to): array
    {
        $out  = [];
        $idx  = [];
        $stmt = $db->prepare(
            'SELECT s.`sessionID`, s.`sessionDate`, s.`serviceTypeID`, c.`countID`, c.`headcount`, c.`groupLabel`, c.`classTypeID`, c.`who` '
            . 'FROM `tblAttendanceSessions` s '
            . 'LEFT JOIN `tblAttendanceCounts` c ON c.`sessionID` = s.`sessionID` '
            . 'WHERE s.`siteID` = ? AND s.`isDeleted` = 0 AND s.`sessionDate` >= ? AND s.`sessionDate` <= ? '
            . 'ORDER BY s.`sessionDate`, s.`sessionID`, c.`sortOrder`, c.`countID`'
        );
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('iss', $siteId, $from, $to);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $sid = (int) $r['sessionID'];
            if (isset($idx[$sid]) === false) {
                $idx[$sid] = count($out);
                $out[] = ['id' => $sid, 'day' => (string) $r['sessionDate'], 'type' => (int) $r['serviceTypeID'], 'lines' => []];
            }
            if ($r['countID'] !== null) {
                $out[$idx[$sid]]['lines'][] = [
                    'head'  => (int) $r['headcount'],
                    'label' => (string) $r['groupLabel'],
                    'class' => $r['classTypeID'] === null ? null : (int) $r['classTypeID'],
                    'who'   => $r['who'] === null ? null : (string) $r['who'],
                ];
            }
        }
        $stmt->close();

        return $out;
    }

    /** The figures of a set of records and days. */
    private static function fig(array $sessions, array $days, int $head): array
    {
        $records = count($sessions);
        $dates   = count($days);

        return [
            'records' => $records, 'dates' => $dates, 'headcount' => $head,
            'averagePerRecord' => $records > 0 ? round($head / $records, 1) : null,
            'averagePerDate'   => $dates > 0 ? round($head / $dates, 1) : null,
        ];
    }

    /** "Sabbath School: Youth / Young Adult": the names from the top down. */
    private static function pathOf(array $types, int $id): string
    {
        if (isset($types[$id]) === false) {
            return 'Type not found';
        }
        $names = [$types[$id]['name']];
        $next  = $types[$id]['parent'];
        $guard = 0;
        while ($next !== null && isset($types[$next]) === true && $guard++ < 20) {
            array_unshift($names, $types[$next]['name']);
            $next = $types[$next]['parent'];
        }

        return implode(': ', $names);
    }

    /** @return list<int> */
    private static function descendantsOf(array $kids, int $id): array
    {
        $out   = [];
        $stack = [$id];
        $seen  = [$id => true];
        while (count($stack) > 0) {
            $cur = array_pop($stack);
            foreach ($kids[$cur] ?? [] as $c) {
                if (isset($seen[$c]) === false) {
                    $seen[$c] = true;
                    $out[]    = $c;
                    $stack[]  = $c;
                }
            }
        }

        return $out;
    }

    // ── 🍰 the split ─────────────────────────────────────────────────────────

    /** The part a line's headcount goes into, for the chosen split. One line, one part. */
    private static function partKey(array $types, int $node, string $split): string
    {
        if ($split === 'type') {
            $cur   = $node;
            $guard = 0;
            while (isset($types[$cur]) === true && $types[$cur]['parent'] !== null && $guard++ < 20) {
                $cur = $types[$cur]['parent'];
            }

            return 'type:' . (isset($types[$cur]) === true ? $cur : 0);
        }
        if ($split === 'class') {
            return isset($types[$node]) === true && $types[$node]['parent'] !== null ? 'class:' . $node : 'class:none';
        }
        // age group: this type's own, else the nearest above
        $cur   = $node;
        $guard = 0;
        while (isset($types[$cur]) === true && $guard++ < 20) {
            if ($types[$cur]['age'] !== null) {
                return 'age:' . $types[$cur]['age'];
            }
            if ($types[$cur]['parent'] === null) {
                break;
            }
            $cur = $types[$cur]['parent'];
        }

        return 'age:none';
    }

    /**
     * The parts that have figures, in the order the tree shows them.
     *
     * @return list<array{key: string, label: string, headcount: int}>
     */
    private static function orderParts(array $types, array $rows, string $split, array $totals): array
    {
        if ($split === 'none' || count($totals) === 0) {
            return [];
        }
        $ordered = [];
        if ($split === 'age') {
            foreach (['children' => 'Children', 'youth' => 'Youth', 'adult' => 'Adult', 'none' => 'No age group'] as $k => $label) {
                if (isset($totals['age:' . $k]) === true) {
                    $ordered[] = ['key' => 'age:' . $k, 'label' => $label, 'headcount' => (int) $totals['age:' . $k]];
                }
            }

            return $ordered;
        }
        $prefix = $split === 'type' ? 'type:' : 'class:';
        foreach ($rows as $r) {
            if ($r['kind'] !== 'type') {
                continue;
            }
            $key = $prefix . $r['nodeID'];
            if ($split === 'type' && $r['level'] !== 0) {
                continue;
            }
            if ($split === 'class' && ($r['nodeID'] === 0 || ($types[$r['nodeID']]['parent'] ?? null) === null)) {
                continue;
            }
            if (isset($totals[$key]) === true) {
                $ordered[] = ['key' => $key, 'label' => $r['label'], 'headcount' => (int) $totals[$key]];
            }
        }
        if ($split === 'class' && isset($totals['class:none']) === true) {
            $ordered[] = ['key' => 'class:none', 'label' => 'Not by class', 'headcount' => (int) $totals['class:none']];
        }
        // A key with figures that the tree did not show (cannot normally happen) is still added so the parts add up.
        $have = array_column($ordered, 'key');
        foreach ($totals as $key => $n) {
            if (in_array($key, $have, true) === false) {
                $ordered[] = ['key' => (string) $key, 'label' => 'Type not found', 'headcount' => (int) $n];
            }
        }

        return $ordered;
    }

    // ── 📊 the bars ──────────────────────────────────────────────────────────

    /**
     * The bars for a range: a bar for each month, week (Monday to Sunday) or
     * year the range touches, empty ones included. A bar the range cuts short
     * is marked `partial`.
     *
     * @return array{index: ?array<string, int>, list: list<array{key: string, label: string, from: string, to: string, partial: bool}>}
     */
    private static function makeBuckets(string $from, string $to, string $group): array
    {
        if ($group === 'type') {
            return ['index' => null, 'list' => []];
        }
        $list = [];
        $cur  = $group === 'week' ? self::mondayOf($from) : ($group === 'year' ? substr($from, 0, 4) . '-01-01' : substr($from, 0, 8) . '01');
        $guard = 0;
        while (strcmp($cur, $to) <= 0 && $guard++ < 2000) {
            if ($group === 'week') {
                $nomEnd = self::addDays($cur, 6);
                $label  = 'Week of ' . I18n::formatClockDateTime($cur . ' 00:00:00', 'j M Y');
                $next   = self::addDays($cur, 7);
            } elseif ($group === 'year') {
                $nomEnd = substr($cur, 0, 4) . '-12-31';
                $label  = substr($cur, 0, 4);
                $next   = self::utc($cur)->modify('+1 year')->format('Y-m-d');
            } else {
                $nomEnd = self::lastDayOfMonth($cur);
                $label  = I18n::formatClockDateTime($cur . ' 00:00:00', 'M Y');
                $next   = self::utc($cur)->modify('+1 month')->format('Y-m-d');
            }
            $start = strcmp($cur, $from) < 0 ? $from : $cur;
            $end   = strcmp($nomEnd, $to) > 0 ? $to : $nomEnd;
            $list[] = ['key' => $cur, 'label' => $label, 'from' => $start, 'to' => $end, 'partial' => $start !== $cur || $end !== $nomEnd];
            $cur = $next;
        }
        $index = [];
        foreach ($list as $i => $b) {
            $index[$b['key']] = $i;
        }

        return ['index' => $index, 'list' => $list];
    }

    /** Which bar a day falls in. */
    private static function bucketIndex(array $buckets, string $day): ?int
    {
        $list = $buckets['list'];
        // The bars are in date order and few: a walk from the end is plenty.
        for ($i = count($list) - 1; $i >= 0; $i--) {
            if (strcmp($day, $list[$i]['from']) >= 0 && strcmp($day, $list[$i]['to']) <= 0) {
                return $i;
            }
        }

        return null;
    }

    /**
     * The main period's tree of service types with every type that ONLY the
     * earlier period had added in, so a service that stopped is not left out
     * when two periods are compared (the page tables and the spreadsheet use
     * this). An added row is in its place under its parent, carries no figures
     * for the main period (all 0) and has `earlierOnly` = true; the earlier
     * figures are read, as for every other row, from `comparison['tree']`.
     * With no second period the main tree comes back as it is.
     *
     * @param array<string, mixed>      $main    `figures()['main']`
     * @param array<string, mixed>|null $compare `figures()['compare']` (the second period, in tree order)
     *
     * @return list<array<string, mixed>>
     */
    public static function treeWithEarlier(array $main, ?array $compare): array
    {
        $rows = $main['tree'];
        if ($compare === null) {
            return $rows;
        }
        $have = [];
        foreach ($rows as $r) {
            if ($r['kind'] === 'type') {
                $have[(int) $r['nodeID']] = true;
            }
        }
        $ancestor = [];   // level => nodeID of the nearest row above at that level
        foreach ($compare['tree'] as $r) {
            if ($r['kind'] !== 'type') {
                continue;
            }
            $level = (int) $r['level'];
            $id    = (int) $r['nodeID'];
            $ancestor[$level] = $id;
            if (isset($have[$id]) === true) {
                continue;
            }
            $have[$id] = true;
            $zero = self::fig([], [], 0);
            $new  = ['earlierOnly' => true, 'total' => $zero, 'direct' => $zero] + $r;
            $parent = $level > 0 ? ($ancestor[$level - 1] ?? null) : null;
            $at = count($rows);
            if ($parent !== null) {
                foreach ($rows as $i => $row) {
                    if ($row['kind'] === 'type' && (int) $row['nodeID'] === $parent) {
                        $at = $i + 1;
                        while ($at < count($rows) && (int) $rows[$at]['level'] > (int) $row['level']) {
                            $at++;
                        }
                        break;
                    }
                }
            }
            array_splice($rows, $at, 0, [$new]);
        }

        return $rows;
    }

    // ── ⚖️ comparing two periods ─────────────────────────────────────────────

    /**
     * How much a figure changed. The percentage is `null` where the earlier
     * figure is 0: that reads "no earlier figure", never a percentage.
     *
     * @return array{change: int, percent: ?float, note: string}
     */
    public static function change(int $now, int $earlier): array
    {
        $diff = $now - $earlier;
        if ($earlier === 0) {
            return ['change' => $diff, 'percent' => null, 'note' => 'no earlier figure'];
        }

        return ['change' => $diff, 'percent' => round($diff / $earlier * 100, 1), 'note' => ''];
    }

    /**
     * The two periods side by side. The bars line up by POSITION (the first
     * month with the first month); both dates are printed by the caller from
     * `mainLabel` and `compareLabel`.
     *
     * @return array<string, mixed>
     */
    private static function compareTwo(array $main, array $compare): array
    {
        $mainDays    = self::daysBetween($main['from'], $main['to']) + 1;
        $compareDays = self::daysBetween($compare['from'], $compare['to']) + 1;
        $note        = $mainDays === $compareDays ? '' : 'The two periods are not the same length (' . $mainDays . ' days and ' . $compareDays . ' days), so compare the averages as well as the totals.';

        $bars = [];
        $n    = max(count($main['series']), count($compare['series']));
        for ($i = 0; $i < $n; $i++) {
            $a = $main['series'][$i] ?? null;
            $b = $compare['series'][$i] ?? null;
            $bars[] = [
                'index' => $i,
                'mainLabel' => $a['label'] ?? '', 'compareLabel' => $b['label'] ?? '',
                'headcount' => $a['headcount'] ?? 0, 'compareHeadcount' => $b['headcount'] ?? 0,
                'records' => $a['records'] ?? 0, 'compareRecords' => $b['records'] ?? 0,
            ] + self::change((int) ($a['headcount'] ?? 0), (int) ($b['headcount'] ?? 0));
        }

        $byNode = [];
        foreach ($compare['tree'] as $r) {
            if ($r['kind'] === 'type') {
                $byNode[$r['nodeID']] = $r;
            }
        }
        $tree = [];
        $seen = [];
        foreach ($main['tree'] as $r) {
            if ($r['kind'] !== 'type') {
                continue;
            }
            $seen[$r['nodeID']] = true;
            $e = $byNode[$r['nodeID']]['total']['headcount'] ?? 0;
            $tree[] = ['nodeID' => $r['nodeID'], 'level' => $r['level'], 'label' => $r['label'], 'path' => $r['path'],
                'headcount' => $r['total']['headcount'], 'compareHeadcount' => $e] + self::change($r['total']['headcount'], (int) $e);
        }
        foreach ($byNode as $id => $r) {
            if (isset($seen[$id]) === false) {
                $tree[] = ['nodeID' => $id, 'level' => $r['level'], 'label' => $r['label'], 'path' => $r['path'],
                    'headcount' => 0, 'compareHeadcount' => $r['total']['headcount']] + self::change(0, $r['total']['headcount']);
            }
        }

        return [
            'lengthNote' => $note,
            'totals' => [
                'headcount' => ['now' => $main['totals']['headcount'], 'earlier' => $compare['totals']['headcount']] + self::change($main['totals']['headcount'], $compare['totals']['headcount']),
                'records'   => ['now' => $main['totals']['records'], 'earlier' => $compare['totals']['records']] + self::change($main['totals']['records'], $compare['totals']['records']),
                'dates'     => ['now' => $main['totals']['dates'], 'earlier' => $compare['totals']['dates']] + self::change($main['totals']['dates'], $compare['totals']['dates']),
            ],
            'bars' => $bars,
            'tree' => $tree,
        ];
    }
}
