<?php
// Path: _core/NoticeboardSchedule.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — when a notice happens, whether it is over, and what to say (#1257)
 * -----------------------------------------------------------------------------
 * The ONE place that judges a notice's schedule (D-269, D-270), works out its
 * NEXT occurrence, words it, says whether it has ENDED, and applies the ONE
 * "is this notice live" rule (including fallback notices, PF) that the board's
 * list, the foyer screen, the public door's feed and notice page all use.
 *
 * THE SHAPES (`tblNoticeboardPosters.scheduleType`)
 *   once   one date (`eventDate`), optional start and end time or all day.
 *   weekly the old "every <weekday>" (`weekday`), kept exactly as it was.
 *   rule   a repeat: daily every N days, weekly on chosen days every N weeks,
 *          monthly (day of month or "2nd Tuesday") every N months, yearly; it
 *          ends never, on a date or after N times; named dates are skipped.
 *   range  a run of consecutive days (`from` to `to`), with days of the week
 *          and named dates left out; the daily time window is the row's times.
 *
 * Only `rule` and `range` carry `scheduleRule`, a small JSON text described in
 * `_core/data/noticeboard-schedule.schema.json`. It is NEVER compared as text
 * (MariaDB keeps JSON as plain text and rewrites nothing; MySQL reorders keys):
 * it is read with `ruleFrom()`, which re-checks every part, so a hand-edited row
 * can never put anything unchecked into a page.
 *
 * CLOCKS (CLAUDE.md, "Times always respect the time zone", #777)
 *   A notice's date and times are READINGS on the organisation's own clock,
 *   never moments. Nothing here calls `strtotime()` or `date()` on a stored
 *   reading: days are stepped on objects built in UTC (no clock changes), the
 *   words come from `I18n::formatClockDateTime()`, and "now" is
 *   `I18n::wallClockNow()` for the organisation's zone, compared as text.
 *   The repeat patterns come from `EventRecurrence::datesFor()` (weekday, nth
 *   weekday, month-end and leap-day rules are not written twice); it is asked
 *   in `UTC` because only the DATES are wanted: the times are the notice's own
 *   readings, shown as typed on every morning of the year.
 *
 * THE CAPS (D-013). `judge()` refuses a repeat count above what the
 * organisation may make (`EventRecurrence::limitsFrom()`, the installation's
 * figure capping the organisation's). Finding the NEXT date uses the hard
 * ceilings instead, because an organisation's lower cap must never make a
 * running notice look finished.
 *
 * WHEN IN DOUBT, A NOTICE IS NOT ENDED. Anything this class cannot work out
 * (an unusable rule, a missing date) leaves the notice showing; only a
 * schedule it can PROVE is over ends a notice.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardSchedule
{
    /** The most days one run of consecutive days may cover (about two years). */
    public const MAX_RANGE_DAYS = 731;

    /** The most named dates that may be skipped or left out. */
    public const MAX_NAMED_DATES = 100;

    /** The largest "every N" a repeat may have. */
    public const MAX_INTERVAL = 99;

    /** The fixed-word names of the days, Sunday first (0 = Sunday, as the rest of the portal). */
    private const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /** How a week of a month reads. */
    private const NTH = [1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', -1 => 'last'];

    /** The four repeats. */
    private const FREQUENCIES = ['daily', 'weekly', 'monthly', 'yearly'];

    // =========================================================================
    // 1️⃣ Judging what a person typed
    // =========================================================================

    /**
     * Judge the schedule part of the full schedule form (or any caller's
     * array) and give back exactly the values the poster row stores.
     *
     * @param array<string,mixed> $in     `when` (once, repeat, range), the dates, `time`, `endTime`, `allDay` and the repeat's parts.
     * @param array{occurrences?:int,years?:int}|null $limits `EventRecurrence::limitsFrom()`, or null for the defaults.
     *
     * @return array{error:string}|array{values:array{scheduleType:string,eventDate:?string,weekday:null,eventTime:?string,endTime:?string,isAllDay:int,scheduleRule:?string}}
     */
    public static function judge(array $in, ?array $limits = null): array
    {
        $when = is_string($in['when'] ?? null) ? $in['when'] : '';
        if (in_array($when, ['once', 'repeat', 'range'], true) === false) {
            return ['error' => 'Choose whether the notice is for one date, repeats, or runs over several days in a row.'];
        }

        // ⏰ The times, shared by all three.
        $allDay = self::truthy($in['allDay'] ?? null);
        $start  = null;
        $end    = null;
        if ($allDay === false) {
            foreach (['time' => 'start time', 'endTime' => 'end time'] as $key => $what) {
                $raw = $in[$key] ?? '';
                if (is_string($raw) === false) {
                    return ['error' => 'The ' . $what . ' must be hours and minutes on the 24-hour clock, such as 19:30.'];
                }
                $raw = trim($raw);
                if ($raw === '') {
                    continue;
                }
                if (preg_match('/^([01]\d|2[0-3]):[0-5]\d(:00)?$/', $raw) !== 1) {
                    return ['error' => 'The ' . $what . ' must be hours and minutes on the 24-hour clock, such as 19:30.'];
                }
                if ($key === 'time') {
                    $start = substr($raw, 0, 5) . ':00';
                } else {
                    $end = substr($raw, 0, 5) . ':00';
                }
            }
            if ($end !== null && $start === null) {
                return ['error' => 'An end time needs a start time too. Leave both empty, or tick "All day".'];
            }
            if ($end !== null && $end === $start) {
                return ['error' => 'The end time is the same as the start time. Make it later, or leave it empty.'];
            }
        }

        $rule     = null;
        $firstDay = null;
        if ($when === 'once') {
            $date = self::date($in['date'] ?? null);
            if ($date === null) {
                return ['error' => 'Give the date as a real day.'];
            }
            $firstDay = $date;
            $type     = 'once';
        } elseif ($when === 'range') {
            $built = self::buildRange($in);
            if (isset($built['error']) === true) {
                return ['error' => $built['error']];
            }
            if ($end !== null && $start !== null && strcmp($end, $start) < 0) {
                return ['error' => 'On a run of days the daily end time must be later than the start time.'];
            }
            $rule     = $built['rule'];
            $firstDay = $rule['from'];
            $type     = 'range';
        } else {
            $built = self::buildRepeat($in, $limits);
            if (isset($built['error']) === true) {
                return ['error' => $built['error']];
            }
            $rule     = $built['rule'];
            $firstDay = $rule['startDate'];
            $type     = 'rule';
        }

        $json = null;
        if ($rule !== null) {
            // 🔁 What is stored is what this class would READ back, nothing more.
            $json = json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false || self::ruleFrom($json) === null) {
                return ['error' => 'That schedule could not be saved. Check the dates and try again.'];
            }
            // At least one date must really be left.
            $probe = ['scheduleType' => $type, 'eventDate' => $firstDay, 'scheduleRule' => $json,
                'eventTime' => $start, 'endTime' => $end, 'isAllDay' => $allDay ? 1 : 0, 'weekday' => null];
            if (self::datesOf($probe, $firstDay, 1) === []) {
                return ['error' => $type === 'range'
                    ? 'Every day in that run is left out, so the notice would never show. Leave fewer days out.'
                    : 'That repeat has no dates at all (check the end and the skipped dates).'];
            }
        }

        return ['values' => [
            'scheduleType' => $type,
            'eventDate'    => $firstDay,
            'weekday'      => null,
            'eventTime'    => $start,
            'endTime'      => $end,
            'isAllDay'     => $allDay === true ? 1 : 0,
            'scheduleRule' => $json,
        ]];
    }

    /** A checked box arrives as '1', 'on', 'true' or 1. */
    private static function truthy(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 'on' || $v === 'true';
    }

    /** A real calendar day written YYYY-MM-DD (year 1000 to 9999), or null. Never `strtotime()`: it rolls 31 February into March. */
    private static function date(mixed $v): ?string
    {
        if (is_string($v) === false || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($v), $m) !== 1) {
            return null;
        }
        if ((int) $m[1] < 1000 || checkdate((int) $m[2], (int) $m[3], (int) $m[1]) === false) {
            return null;
        }

        return trim($v);
    }

    /**
     * The named dates a person typed (one per line or separated by commas or
     * spaces) as a sorted list of real days, or an error sentence.
     *
     * @return array{error:string}|array{dates:list<string>}
     */
    private static function namedDates(mixed $raw, string $what): array
    {
        if (is_array($raw) === true) {
            $pieces = array_map(static fn (mixed $x): string => is_string($x) === true ? $x : '', $raw);
        } elseif (is_string($raw) === true) {
            $pieces = preg_split('/[\s,;]+/', trim($raw)) ?: [];
        } elseif ($raw === null) {
            $pieces = [];
        } else {
            return ['error' => 'The ' . $what . ' must be dates written like 2027-03-14.'];
        }
        $dates = [];
        foreach ($pieces as $piece) {
            if ($piece === '') {
                continue;
            }
            $day = self::date($piece);
            if ($day === null) {
                return ['error' => '"' . mb_substr($piece, 0, 20) . '" in the ' . $what . ' is not a real date. Write each as 2027-03-14.'];
            }
            $dates[$day] = true;
        }
        $dates = array_keys($dates);
        sort($dates);
        if (count($dates) > self::MAX_NAMED_DATES) {
            return ['error' => 'The ' . $what . ' can hold at most ' . self::MAX_NAMED_DATES . ' dates.'];
        }

        return ['dates' => $dates];
    }

    /** @return list<int> A list of weekday numbers 0-6 from a form (strings or ints), without repeats, or an error marker. */
    private static function weekdayList(mixed $raw): array|false
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_string($raw) === true) {
            $raw = preg_split('/[\s,]+/', trim($raw)) ?: [];
        }
        if (is_array($raw) === false) {
            return false;
        }
        $out = [];
        foreach ($raw as $one) {
            if (is_int($one) === false && (is_string($one) === false || preg_match('/^[0-6]$/', $one) !== 1)) {
                return false;
            }
            $n = (int) $one;
            if ($n < 0 || $n > 6) {
                return false;
            }
            $out[$n] = true;
        }
        $out = array_keys($out);
        sort($out);

        return $out;
    }

    /** @return array{error:string}|array{rule:array<string,mixed>} */
    private static function buildRange(array $in): array
    {
        $from = self::date($in['from'] ?? null);
        $to   = self::date($in['to'] ?? null);
        if ($from === null || $to === null) {
            return ['error' => 'Give both the first and the last day of the run as real dates.'];
        }
        if (strcmp($to, $from) < 0) {
            return ['error' => 'The last day comes before the first day.'];
        }
        if (self::daysBetween($from, $to) + 1 > self::MAX_RANGE_DAYS) {
            return ['error' => 'A run can cover at most ' . self::MAX_RANGE_DAYS . ' days (about two years). Split it into two notices.'];
        }
        $weekdays = self::weekdayList($in['excludeWeekdays'] ?? null);
        if ($weekdays === false) {
            return ['error' => 'Choose the days of the week to leave out from the list.'];
        }
        if (count($weekdays) === 7) {
            return ['error' => 'Every day of the week is left out, so the notice would never show.'];
        }
        $named = self::namedDates($in['excludeDates'] ?? null, 'dates to leave out');
        if (isset($named['error']) === true) {
            return ['error' => $named['error']];
        }

        return ['rule' => [
            'v'               => 1,
            'kind'            => 'range',
            'from'            => $from,
            'to'              => $to,
            'excludeWeekdays' => $weekdays,
            'excludeDates'    => $named['dates'],
        ]];
    }

    /**
     * @param array{occurrences?:int,years?:int}|null $limits
     *
     * @return array{error:string}|array{rule:array<string,mixed>}
     */
    private static function buildRepeat(array $in, ?array $limits): array
    {
        $start = self::date($in['startDate'] ?? null);
        if ($start === null) {
            return ['error' => 'Give the first date of the repeat as a real date.'];
        }
        $freq = is_string($in['frequency'] ?? null) ? $in['frequency'] : '';
        $days = self::weekdayList($in['weekdays'] ?? null);
        if ($days === false) {
            return ['error' => 'Choose the days of the week from the list.'];
        }
        if ($freq === 'weekdays') {
            // "Every weekday" is only a quicker way to say Monday to Friday every week.
            $freq = 'weekly';
            $days = [1, 2, 3, 4, 5];
            $in['interval'] = 1;
        }
        if (in_array($freq, self::FREQUENCIES, true) === false) {
            return ['error' => 'Choose how often it repeats: every day, week, month or year.'];
        }
        $intervalRaw = $in['interval'] ?? 1;
        if (is_string($intervalRaw) === true && preg_match('/^\d{1,2}$/', trim($intervalRaw)) === 1) {
            $intervalRaw = (int) trim($intervalRaw);
        }
        if (is_int($intervalRaw) === false || $intervalRaw < 1 || $intervalRaw > self::MAX_INTERVAL) {
            return ['error' => 'The "every" number must be a whole number from 1 to ' . self::MAX_INTERVAL . '.'];
        }
        $interval = $intervalRaw;
        if ($freq === 'yearly' && $interval > 10) {
            return ['error' => 'A yearly repeat can be every 1 to 10 years.'];
        }

        $startWeekday = self::weekdayOf($start);
        $rule = [
            'v'         => 1,
            'kind'      => 'repeat',
            'startDate' => $start,
            'frequency' => $freq,
            'interval'  => $interval,
        ];
        if ($freq === 'weekly') {
            if ($days === []) {
                $days = [$startWeekday];
            }
            $rule['weekdays'] = $days;
        }
        if ($freq === 'monthly') {
            $mode = is_string($in['monthlyMode'] ?? null) ? $in['monthlyMode'] : 'day';
            if ($mode !== 'day' && $mode !== 'nth') {
                return ['error' => 'Choose whether a monthly repeat is on a day of the month or on, say, the 2nd Tuesday.'];
            }
            $rule['monthlyMode'] = $mode;
            if ($mode === 'nth') {
                $week = $in['weekOfMonth'] ?? null;
                if (is_string($week) === true && preg_match('/^(-1|[1-4])$/', $week) === 1) {
                    $week = (int) $week;
                }
                if (is_int($week) === false || ($week !== -1 && ($week < 1 || $week > 4))) {
                    return ['error' => 'Choose which week of the month: 1st, 2nd, 3rd, 4th or last.'];
                }
                $rule['weekOfMonth'] = $week;
            }
        }

        // 🛑 How it ends.
        $endType = is_string($in['endType'] ?? null) && $in['endType'] !== '' ? $in['endType'] : 'never';
        if (in_array($endType, ['never', 'on', 'after'], true) === false) {
            return ['error' => 'Choose how the repeat ends: never, on a date, or after a number of times.'];
        }
        $rule['endType'] = $endType;
        $named = self::namedDates($in['skipDates'] ?? null, 'dates to skip');
        if (isset($named['error']) === true) {
            return ['error' => $named['error']];
        }
        if ($endType === 'on') {
            $endDate = self::date($in['endDate'] ?? null);
            if ($endDate === null) {
                return ['error' => 'Give the last date of the repeat as a real date.'];
            }
            if (strcmp($endDate, $start) < 0) {
                return ['error' => 'The last date comes before the first date.'];
            }
            $rule['endDate'] = $endDate;
        }
        if ($endType === 'after') {
            $count = $in['endCount'] ?? null;
            if (is_string($count) === true && preg_match('/^\d{1,4}$/', trim($count)) === 1) {
                $count = (int) trim($count);
            }
            $ceiling = (int) ($limits['occurrences'] ?? EventRecurrence::DEFAULT_MAX_OCCURRENCES);
            if (is_int($count) === false || $count < 1) {
                return ['error' => 'Say how many times it happens: a whole number, 1 or more.'];
            }
            // Refused with the reason, never quietly cut (D-013).
            if ($count + count($named['dates']) > $ceiling) {
                return ['error' => 'That is more dates than this organisation allows for one repeat (' . $ceiling
                    . ', counting skipped dates). Choose fewer, or end the repeat on a date instead.'];
            }
            $rule['endCount'] = $count;
        }
        $rule['skipDates'] = $named['dates'];

        return ['rule' => $rule];
    }

    // =========================================================================
    // 2️⃣ Reading a stored rule back
    // =========================================================================

    /**
     * A stored rule, decoded and checked again from nothing, or null when it is
     * missing or unusable. Every caller that draws or counts goes through here,
     * so a damaged or hand-edited row cannot reach a page.
     *
     * @return array<string,mixed>|null
     */
    public static function ruleFrom(?string $json): ?array
    {
        if ($json === null || $json === '' || strlen($json) > 20000) {
            return null;
        }
        $raw = json_decode($json, true);
        if (is_array($raw) === false || ($raw['v'] ?? null) !== 1) {
            return null;
        }
        $kind = $raw['kind'] ?? null;
        if ($kind === 'range') {
            $built = self::buildRange($raw);
            return isset($built['rule']) === true ? $built['rule'] : null;
        }
        if ($kind === 'repeat') {
            // A stored repeat re-judged WITHOUT the organisation's cap: a cap that
            // fell later must not make a running notice vanish.
            $built = self::buildRepeat($raw, ['occurrences' => EventRecurrence::HARD_MAX_OCCURRENCES]);
            return isset($built['rule']) === true ? $built['rule'] : null;
        }

        return null;
    }

    // =========================================================================
    // 3️⃣ Day arithmetic (UTC, so no clock change can stretch a day)
    // =========================================================================

    private static function utc(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone('UTC'));
    }

    /** Whole days from $a to $b (negative when $b is earlier). */
    private static function daysBetween(string $a, string $b): int
    {
        return (int) self::utc($a)->diff(self::utc($b))->format('%r%a');
    }

    private static function addDays(string $day, int $n): string
    {
        return self::utc($day)->modify(($n >= 0 ? '+' : '') . $n . ' days')->format('Y-m-d');
    }

    /** 0 = Sunday. */
    private static function weekdayOf(string $day): int
    {
        return (int) self::utc($day)->format('w');
    }

    // =========================================================================
    // 4️⃣ Dates
    // =========================================================================

    /**
     * Up to `$want` of the notice's days that are on or after `$fromDay`, oldest
     * first. A notice with no schedule that can be read gives an empty list.
     *
     * @param array<string,mixed> $row scheduleType, eventDate, weekday, scheduleRule
     *
     * @return list<string> Y-m-d days
     */
    public static function datesOf(array $row, string $fromDay, int $want): array
    {
        $want = max(1, min($want, 400));
        $type = (string) ($row['scheduleType'] ?? 'once');
        if ($type === 'once') {
            $d = self::date($row['eventDate'] ?? null);
            return $d !== null && strcmp($d, $fromDay) >= 0 ? [$d] : [];
        }
        if ($type === 'weekly') {
            if (($row['weekday'] ?? null) === null || $row['weekday'] === '') {
                return [];
            }
            $wd = (int) $row['weekday'];
            if ($wd < 0 || $wd > 6) {
                return [];
            }
            $first = self::addDays($fromDay, ($wd - self::weekdayOf($fromDay) + 7) % 7);
            $out   = [];
            for ($i = 0; $i < $want; $i++) {
                $out[] = self::addDays($first, 7 * $i);
            }
            return $out;
        }
        $rule = self::ruleFrom(isset($row['scheduleRule']) ? (string) $row['scheduleRule'] : null);
        if ($rule === null) {
            return [];
        }
        if ($rule['kind'] === 'range') {
            return self::rangeDates($rule, $fromDay, $want);
        }

        return self::repeatDates($rule, $fromDay, $want);
    }

    /** @return list<string> */
    private static function rangeDates(array $r, string $fromDay, int $want): array
    {
        $day  = strcmp($fromDay, $r['from']) > 0 ? $fromDay : $r['from'];
        $skip = array_flip($r['excludeDates']);
        $bar  = array_flip($r['excludeWeekdays']);
        $out  = [];
        // The run is at most MAX_RANGE_DAYS long, so this loop is bounded.
        for ($i = 0; $i <= self::MAX_RANGE_DAYS && strcmp($day, $r['to']) <= 0; $i++) {
            if (isset($skip[$day]) === false && isset($bar[self::weekdayOf($day)]) === false) {
                $out[] = $day;
                if (count($out) >= $want) {
                    break;
                }
            }
            $day = self::addDays($day, 1);
        }

        return $out;
    }

    /** @return list<string> */
    private static function repeatDates(array $r, string $fromDay, int $want): array
    {
        $skip = array_flip($r['skipDates']);
        $S    = $r['startDate'];
        $n    = (int) $r['interval'];
        $end  = $r['endType'] === 'on' ? (string) $r['endDate'] : null;
        $cnt  = $r['endType'] === 'after' ? (int) $r['endCount'] : null;

        if ($cnt !== null) {
            $kept = self::countedDates($r);
            return array_slice(array_values(array_filter($kept, static fn (string $d): bool => strcmp($d, $fromDay) >= 0)), 0, $want);
        }

        // Never-ending or ending on a date: start from an anchor shortly before $fromDay,
        // on the same rhythm as the first date, so an old start never runs the generator dry.
        $anchor = $S;
        if (strcmp($fromDay, $S) > 0) {
            $anchor = self::anchorNear($r, $fromDay);
        }
        $out = [];
        foreach (self::generate($r, $anchor, $want + count($skip) + 40, $end) as $d) {
            if (strcmp($d, $fromDay) < 0 || isset($skip[$d]) === true) {
                continue;
            }
            if ($end !== null && strcmp($d, $end) > 0) {
                break;
            }
            $out[] = $d;
            if (count($out) >= $want) {
                break;
            }
        }

        return $out;
    }

    /**
     * Every date of an "after N times" repeat, from its first date (skipped dates do not count towards N).
     * The ONE place that list is made: `repeatDates()` filters it and `lastDayOf()` takes its end.
     *
     * @return list<string>
     */
    private static function countedDates(array $r): array
    {
        $skip = array_flip($r['skipDates']);
        $cnt  = (int) $r['endCount'];
        $raw  = self::generate($r, $r['startDate'], min($cnt + count($skip), EventRecurrence::HARD_MAX_OCCURRENCES));
        $kept = [];
        foreach ($raw as $d) {
            if (isset($skip[$d]) === false) {
                $kept[] = $d;
            }
        }

        return array_slice($kept, 0, $cnt);
    }

    /**
     * The last day a repeat or a run can fall on, worked out from the rule itself and never from a capped
     * list of dates (`datesOf()` stops at 400, so a long daily repeat would have ended in the calendar file
     * on its 400th date). Null for a repeat that never ends.
     */
    public static function lastDayOf(array $r): ?string
    {
        if ($r['kind'] === 'range') {
            return (string) $r['to'];
        }
        if ($r['endType'] === 'on') {
            return (string) $r['endDate'];
        }
        if ($r['endType'] === 'after') {
            $kept = self::countedDates($r);
            return $kept === [] ? null : (string) end($kept);
        }

        return null;
    }

    /** A day on the rule's own rhythm a little before `$fromDay` (never before the first date). */
    private static function anchorNear(array $r, string $fromDay): string
    {
        $S = $r['startDate'];
        $n = (int) $r['interval'];
        switch ($r['frequency']) {
            case 'daily':
                $k = intdiv(max(0, self::daysBetween($S, $fromDay) - 2 * $n), $n);
                return self::addDays($S, $k * $n);
            case 'weekly':
                $k = intdiv(max(0, self::daysBetween($S, $fromDay) - 14), 7 * $n);
                return self::addDays($S, $k * 7 * $n);
            case 'monthly':
                $sy = (int) substr($S, 0, 4);
                $sm = (int) substr($S, 5, 2);
                $fy = (int) substr($fromDay, 0, 4);
                $fm = (int) substr($fromDay, 5, 2);
                $k  = intdiv(max(0, ($fy - $sy) * 12 + ($fm - $sm) - 2), $n);
                if ($k === 0) {
                    return $S;
                }
                $idx = $sy * 12 + ($sm - 1) + $k * $n;
                return sprintf('%04d-%02d-01', intdiv($idx, 12), $idx % 12 + 1);
            default: // yearly
                $sy = (int) substr($S, 0, 4);
                $fy = (int) substr($fromDay, 0, 4);
                $k  = intdiv(max(0, $fy - $sy - 1), $n);
                if ($k === 0) {
                    return $S;
                }
                return sprintf('%04d-%s-01', $sy + $k * $n, substr($S, 5, 2));
        }
    }

    /**
     * Raw repeat dates from `$anchor` on, before skipped dates are removed.
     *
     * @return list<string>
     */
    private static function generate(array $r, string $anchor, int $max, ?string $endOn = null): array
    {
        $max = max(1, min($max, EventRecurrence::HARD_MAX_OCCURRENCES));
        $n   = (int) $r['interval'];
        if ($r['frequency'] === 'daily') {
            $out = [];
            $d   = $anchor;
            for ($i = 0; $i < $max; $i++) {
                if ($endOn !== null && strcmp($d, $endOn) > 0) {
                    break;
                }
                $out[] = $d;
                $d = self::addDays($d, $n);
            }
            return $out;
        }
        $S = $r['startDate'];
        $row = [
            'frequency'      => $r['frequency'],
            'intervalVal'    => $n,
            'maxOccurrences' => $max,
        ];
        if ($endOn !== null) {
            $row['endDate'] = $endOn;
        }
        if ($r['frequency'] === 'weekly') {
            $row['dayOfWeek'] = implode(',', $r['weekdays']);
        } elseif ($r['frequency'] === 'monthly') {
            if (($r['monthlyMode'] ?? 'day') === 'nth') {
                $row['weekOfMonth'] = (int) $r['weekOfMonth'];
                $row['dayOfWeek']   = (string) self::weekdayOf($S);
            } else {
                $row['dayOfMonth'] = (int) substr($S, 8, 2);
            }
        } else {
            $row['monthOfYear'] = (int) substr($S, 5, 2);
            $row['dayOfMonth']  = (int) substr($S, 8, 2);
        }
        // Asked in UTC: only the DATES are wanted, and UTC has no skipped hour.
        $made = EventRecurrence::datesFor(
            $row,
            $anchor . ' 00:00:00',
            null,
            'UTC',
            ['occurrences' => EventRecurrence::HARD_MAX_OCCURRENCES, 'years' => EventRecurrence::HARD_MAX_YEARS]
        );
        $out = [];
        foreach ($made['dates'] as $one) {
            $out[] = substr($one['start'], 0, 10);
        }

        return $out;
    }

    // =========================================================================
    // 5️⃣ State: next, ended, words
    // =========================================================================

    /**
     * Whether an occurrence on `$day` is over at `$now` (a reading `Y-m-d H:i:s`
     * on the organisation's clock). With an end time it ends then (an end
     * earlier than the start means the next morning); with none, at the end of
     * the day, exactly as a one-off notice always stayed all day (D-078).
     */
    private static function dayIsOver(string $day, ?string $start, ?string $end, int $allDay, string $now): bool
    {
        $endReading = $day . ' 23:59:59';
        if ($allDay !== 1 && $end !== null && $start !== null) {
            $endDay = strcmp($end, $start) < 0 ? self::addDays($day, 1) : $day;
            $endReading = $endDay . ' ' . $end;
        }

        return strcmp($endReading, $now) < 0;
    }

    /**
     * Where one notice stands on the organisation's clock.
     *
     * @param array<string,mixed> $row  A poster row (scheduleType, eventDate, weekday, eventTime, endTime, isAllDay, scheduleRule).
     * @param string|null         $now  `Y-m-d H:i:s` on the organisation's clock; null = now there.
     *
     * @return array{ended:bool, nextDay:?string, nextAt:string, undated:bool}
     *         `nextAt` is `Y-m-d H:i` (the day alone as `Y-m-d 00:00` for all-day), sortable; '' with no next.
     */
    public static function state(array $row, string $zoneName, ?string $now = null): array
    {
        $now ??= I18n::wallClockNow(self::zone($zoneName));
        $today = substr($now, 0, 10);
        $start = self::clock($row['eventTime'] ?? null);
        $end   = self::clock($row['endTime'] ?? null);
        $all   = (int) ($row['isAllDay'] ?? 0);
        $type  = (string) ($row['scheduleType'] ?? 'once');

        // A repeat or a run whose rule cannot be read stays showing: never end what cannot be judged.
        if (($type === 'rule' || $type === 'range') && self::ruleFrom(isset($row['scheduleRule']) ? (string) $row['scheduleRule'] : null) === null) {
            return ['ended' => false, 'nextDay' => null, 'nextAt' => '', 'undated' => true];
        }
        // From YESTERDAY: an occurrence that began last night may still be running (an overnight end).
        $days = self::datesOf($row, self::addDays($today, -1), 4);
        foreach ($days as $d) {
            if (self::dayIsOver($d, $start, $end, $all, $now) === false) {
                return ['ended' => false, 'nextDay' => $d,
                    'nextAt' => $d . ' ' . ($all === 1 || $start === null ? '00:00' : substr($start, 0, 5)), 'undated' => false];
            }
        }
        if ($type === 'once' && self::date($row['eventDate'] ?? null) === null) {
            return ['ended' => false, 'nextDay' => null, 'nextAt' => '', 'undated' => true];
        }
        if ($type === 'weekly' && self::datesOf($row, $today, 1) === []) {
            return ['ended' => false, 'nextDay' => null, 'nextAt' => '', 'undated' => true];
        }
        if ($type === 'rule' || $type === 'range' || $type === 'once') {
            // Repeats that never end always find a next date above; reaching here means every date is behind us.
            $rule = $type === 'once' ? null : self::ruleFrom((string) $row['scheduleRule']);
            if ($rule !== null && $type === 'rule' && $rule['endType'] === 'never') {
                return ['ended' => false, 'nextDay' => null, 'nextAt' => '', 'undated' => true];
            }
            // A FALLBACK (filler) notice is never ended, whatever date it carries: it shows whenever its
            // board has nothing else live, so neither the board's JSON nor its words may say "Ended".
            if ((int) ($row['isFallback'] ?? 0) === 1) {
                return ['ended' => false, 'nextDay' => null, 'nextAt' => '', 'undated' => true];
            }
            return ['ended' => true, 'nextDay' => null, 'nextAt' => '', 'undated' => false];
        }

        return ['ended' => false, 'nextDay' => null, 'nextAt' => '', 'undated' => true];
    }

    /**
     * 🗓️ #1257 (B3, item 22): the one word a notice's next day earns on the ORGANISATION'S own calendar, for the board's
     * "Today" and "This week" chips and badges. `today` = its next (or still running) day is today or earlier; `week` =
     * one of the next six days (so seven days counting today); '' for anything later, no date, or an ended notice.
     * Worked out on the organisation's clock from a day TEXT (a reading, never a moment), so it is right on the two
     * nights the clocks change and wherever the server sits (#777).
     *
     * @param array{ended:bool, nextDay:?string} $state From `state()`.
     */
    public static function dayWord(array $state, string $zoneName, ?string $now = null): string
    {
        if (($state['ended'] ?? false) === true || ($state['nextDay'] ?? null) === null || $state['nextDay'] === '') {
            return '';
        }
        $now ??= I18n::wallClockNow(self::zone($zoneName));
        $today = substr($now, 0, 10);
        $next  = (string) $state['nextDay'];
        if (strcmp($next, $today) <= 0) {
            return 'today';
        }

        return strcmp($next, self::addDays($today, 6)) <= 0 ? 'week' : '';
    }

    private static function zone(string $name): \DateTimeZone
    {
        try {
            return new \DateTimeZone($name);
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }

    private static function clock(mixed $v): ?string
    {
        if ($v === null || preg_match('/^(\d{2}):(\d{2})/', (string) $v, $m) !== 1) {
            return null;
        }

        return $m[1] . ':' . $m[2] . ':00';
    }

    /** The three clock styles the portal's `display.timeFormat` setting offers (settings-schema.php). */
    private const TIME_FORMATS = ['H:i', 'g:i A', 'g:ia'];

    /** A style chosen for this request by `useTimeFormat()` / `useSiteTimeFormat()`; null = follow the setting. */
    private static ?string $timeFormat = null;

    /**
     * The clock style every noticeboard surface writes a time in (D-279): the organisation's
     * `display.timeFormat` setting (usually 24-hour "19:30"), the same one the calendar follows. THE ONE
     * PLACE a notice's times get their style. A value that is not one of the three styles the setting
     * offers (a hand-edited row) is read as the default 24-hour style, never passed to a formatter.
     */
    public static function timeFormat(): string
    {
        if (self::$timeFormat !== null) {
            return self::$timeFormat;
        }
        $setting = class_exists(App::class) === true ? App::settings('display.timeFormat') : null;

        return is_string($setting) === true && in_array($setting, self::TIME_FORMATS, true) === true ? $setting : 'H:i';
    }

    /** Fix the style for this request (a page that works for one organisation, or a test); null = follow the setting again. */
    public static function useTimeFormat(?string $format): void
    {
        self::$timeFormat = $format !== null && in_array($format, self::TIME_FORMATS, true) === true ? $format : null;
    }

    /**
     * Use one organisation's own `display.timeFormat`. For a request that is for an organisation other than the one
     * the portal's settings were loaded for (the public door and the foyer screen name theirs by address or secret).
     */
    public static function useSiteTimeFormat(int $siteId): void
    {
        $value = null;
        try {
            $value = App::settingForSite('display.timeFormat', $siteId);
        } catch (\Throwable) {
            $value = null;
        }
        self::$timeFormat = $value !== null && in_array($value, self::TIME_FORMATS, true) === true ? $value : null;
    }

    /** A clock reading in the organisation's style: "19:00" or "7:00pm" from `19:00:00`. */
    public static function clockWords(string $clock): string
    {
        return I18n::formatClockDateTime('2000-01-01 ' . substr($clock, 0, 5), self::timeFormat());
    }

    /** The times as words: "7:00pm to 8:30pm", "7:00pm", "all day" or ''. */
    private static function timesWords(array $row): string
    {
        if ((int) ($row['isAllDay'] ?? 0) === 1) {
            return 'all day';
        }
        $s = self::clock($row['eventTime'] ?? null);
        $e = self::clock($row['endTime'] ?? null);
        if ($s === null) {
            return '';
        }

        return $e === null ? self::clockWords($s) : self::clockWords($s) . ' to ' . self::clockWords($e);
    }

    private static function dayWords(string $day, string $format = 'D j M'): string
    {
        return I18n::formatClockDateTime($day . ' 00:00', $format);
    }

    private static function ordinal(int $n): string
    {
        $v = $n % 100;
        if ($v >= 11 && $v <= 13) {
            return $n . 'th';
        }

        return $n . ([1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th');
    }

    /** "Monday, Wednesday and Friday" */
    private static function joinWords(array $words): string
    {
        if (count($words) <= 1) {
            return implode('', $words);
        }
        $last = array_pop($words);

        return implode(', ', $words) . ' and ' . $last;
    }

    /**
     * The PATTERN in plain English, without the times: "Every 2nd Tuesday",
     * "Every weekday, until 30 Jun 2027", "Daily, 1 Jan to 30 Mar, not Thursdays".
     * Empty for a one-off.
     *
     * @param array<string,mixed> $row
     */
    public static function patternWords(array $row): string
    {
        $type = (string) ($row['scheduleType'] ?? 'once');
        if ($type === 'weekly' && ($row['weekday'] ?? null) !== null && $row['weekday'] !== '') {
            return 'Every ' . (self::DAYS[(int) $row['weekday']] ?? '');
        }
        if ($type !== 'rule' && $type !== 'range') {
            return '';
        }
        $r = self::ruleFrom(isset($row['scheduleRule']) ? (string) $row['scheduleRule'] : null);
        if ($r === null) {
            return '';
        }
        if ($r['kind'] === 'range') {
            $span = $r['from'] === $r['to']
                ? self::dayWords($r['from'], 'D j M Y')
                : self::dayWords($r['from'], 'j M Y') . ' to ' . self::dayWords($r['to'], 'j M Y');
            $words = 'Daily, ' . $span;
            $left  = [];
            if ($r['excludeWeekdays'] !== []) {
                $left[] = 'not ' . self::joinWords(array_map(static fn (int $d): string => self::DAYS[$d] . 's', $r['excludeWeekdays']));
            }
            if ($r['excludeDates'] !== []) {
                $left[] = count($r['excludeDates']) === 1 ? 'not ' . self::dayWords($r['excludeDates'][0], 'D j M')
                    : 'not on ' . count($r['excludeDates']) . ' named dates';
            }

            return $words . ($left === [] ? '' : ', ' . implode(', ', $left));
        }
        $n = (int) $r['interval'];
        switch ($r['frequency']) {
            case 'daily':
                $words = $n === 1 ? 'Every day' : 'Every ' . $n . ' days';
                break;
            case 'weekly':
                if ($r['weekdays'] === [1, 2, 3, 4, 5] && $n === 1) {
                    $words = 'Every weekday';
                } else {
                    $names = array_map(static fn (int $d): string => self::DAYS[$d], $r['weekdays']);
                    $words = $n === 1 ? 'Every ' . self::joinWords($names)
                        : 'Every ' . $n . ' weeks on ' . self::joinWords($names);
                }
                break;
            case 'monthly':
                if (($r['monthlyMode'] ?? 'day') === 'nth') {
                    $wd = self::DAYS[self::weekdayOf($r['startDate'])];
                    $w  = self::NTH[(int) $r['weekOfMonth']];
                    $words = $n === 1 ? 'Every ' . $w . ' ' . $wd . ' of the month'
                        : 'The ' . $w . ' ' . $wd . ' of every ' . self::ordinal($n) . ' month';
                } else {
                    $day = self::ordinal((int) substr($r['startDate'], 8, 2));
                    $words = $n === 1 ? 'Every month on the ' . $day : 'On the ' . $day . ' of every ' . self::ordinal($n) . ' month';
                }
                break;
            default:
                $on = self::dayWords($r['startDate'], 'j F');
                $words = $n === 1 ? 'Every year on ' . $on : 'Every ' . $n . ' years on ' . $on;
        }
        if ($r['endType'] === 'on') {
            $words .= ', until ' . self::dayWords((string) $r['endDate'], 'j M Y');
        } elseif ($r['endType'] === 'after') {
            $words .= ', ' . (int) $r['endCount'] . ($r['endCount'] === 1 ? ' time' : ' times');
        }
        if ($r['skipDates'] !== []) {
            $words .= count($r['skipDates']) === 1 ? ', skipping ' . self::dayWords($r['skipDates'][0], 'D j M')
                : ', skipping ' . count($r['skipDates']) . ' named dates';
        }

        return $words;
    }

    /**
     * The notice's "when" in one line.
     *
     * A one-off or a weekly notice reads as it always did ("Sun 8 Nov, 10:45am";
     * "Every Sunday, 10:45am"), plus an end time or "all day" when it has one.
     * A repeat or a run gives its NEXT day (or "Today") with the times, then the
     * pattern: "Tue 14 Apr, 7:00pm to 8:30pm · Every 2nd Tuesday of the month".
     *
     * @param array<string,mixed> $row
     * @param string              $sep Between the day and the times (', ' on a screen, ' · ' on the board).
     */
    public static function whenLabel(array $row, string $zoneName, string $sep = ', ', ?string $now = null): string
    {
        $now ??= I18n::wallClockNow(self::zone($zoneName));
        $type  = (string) ($row['scheduleType'] ?? 'once');
        $times = self::timesWords($row);
        if ($type === 'weekly') {
            $day = self::patternWords($row);
            return $day !== '' && $times !== '' ? $day . $sep . $times : $day . $times;
        }
        if ($type === 'once') {
            $d   = self::date($row['eventDate'] ?? null);
            $day = $d !== null ? self::dayWords($d) : '';
            return $day !== '' && $times !== '' ? $day . $sep . $times : $day . $times;
        }
        $pattern = self::patternWords($row);
        $st = self::state($row, $zoneName, $now);
        if ($st['ended'] === true) {
            return $pattern === '' ? 'Ended' : 'Ended · ' . $pattern;
        }
        $day = $st['nextDay'] === null ? '' : ($st['nextDay'] === substr($now, 0, 10) ? 'Today' : self::dayWords($st['nextDay']));
        $head = $day !== '' && $times !== '' ? $day . $sep . $times : $day . $times;

        return $head !== '' && $pattern !== '' ? $head . ' · ' . $pattern : $head . $pattern;
    }

    // =========================================================================
    // 6️⃣ THE one live rule (PS, PF)
    // =========================================================================

    public const VIEW_READER = 'reader';
    public const VIEW_MANAGER = 'manager';
    public const VIEW_MANAGER_WITH_ENDED = 'manager+ended';

    /**
     * Which of these notices a surface shows, and what to say about each. THE
     * ONE RULE every surface asks (the board's list, the foyer screen, the public
     * door's feed and notice page), so none can disagree:
     *
     *  - not removed (the query's job), not a draft, inside its show-from and
     *    show-until days, and not ended — that is LIVE;
     *  - a FALLBACK notice (filler) is shown only while its own board has no live
     *    ordinary notice; it needs no date and never counts as ended;
     *  - a repeat is ONE notice, never one per date (D-270): nothing here lists dates;
     *  - a board's managers also see drafts and notices outside their days, as the
     *    board always showed them, and fallbacks always; `VIEW_MANAGER_WITH_ENDED`
     *    adds the ended ones, which the manage section asks for.
     *
     * Each kept row gains `_when` (the words, `$sep`), `_nextAt`, `_ended`,
     * `_live` and `_fallback`, so no caller works any of them out again.
     *
     * @param list<array<string,mixed>> $rows Rows with the schedule columns plus boardID, isDraft, isFallback, showFrom, showUntil.
     * @param int|null $defaultBoardId The organisation's default board (`NoticeboardBoards::defaultBoardId()`). A notice with
     *                                 NO board belongs to that board (the same rule as `NoticeboardBoards::boardWhere()`), while
     *                                 a new notice carries the board's real number, so both must be grouped as ONE board or a
     *                                 filler notice would show beside live ones. Null (before migration 496) leaves a missing
     *                                 board as its own group.
     *
     * @return list<array<string,mixed>> The kept rows, in the order given.
     */
    public static function liveRows(array $rows, string $zoneName, string $view = self::VIEW_READER, string $sep = ', ', ?string $now = null, ?int $defaultBoardId = null): array
    {
        $now ??= I18n::wallClockNow(self::zone($zoneName));
        $today = substr($now, 0, 10);
        $judged = [];
        $boardHasLive = [];
        $boardOf = static function (array $r) use ($defaultBoardId): int {
            $id = $r['boardID'] ?? null;
            return $id === null || $id === '' ? (int) ($defaultBoardId ?? 0) : (int) $id;
        };
        foreach ($rows as $i => $row) {
            $isFallback = (int) ($row['isFallback'] ?? 0) === 1;
            $st = self::state($row, $zoneName, $now);
            $inWindow = (int) ($row['isDraft'] ?? 0) === 0
                && (($row['showFrom'] ?? null) === null || $row['showFrom'] === '' || strcmp((string) $row['showFrom'], $today) <= 0)
                && (($row['showUntil'] ?? null) === null || $row['showUntil'] === '' || strcmp((string) $row['showUntil'], $today) >= 0);
            // A fallback never counts as ended; an ordinary notice must also not have ended.
            $live = $inWindow && ($isFallback || $st['ended'] === false);
            $judged[$i] = ['st' => $st, 'fallback' => $isFallback, 'live' => $live, 'window' => $inWindow];
            if ($live === true && $isFallback === false) {
                $boardHasLive[$boardOf($row)] = true;
            }
        }

        $out = [];
        foreach ($rows as $i => $row) {
            $j = $judged[$i];
            $keep = false;
            if ($view === self::VIEW_READER) {
                $keep = $j['live'] === true && ($j['fallback'] === false || isset($boardHasLive[$boardOf($row)]) === false);
            } else {
                $keep = $j['st']['ended'] === false || $j['fallback'] === true || $view === self::VIEW_MANAGER_WITH_ENDED;
            }
            if ($keep === false) {
                continue;
            }
            $row['_when']     = self::whenLabel($row, $zoneName, $sep, $now);
            $row['_nextAt']   = $j['st']['nextAt'];
            $row['_ended']    = $j['st']['ended'] === true && $j['fallback'] === false;
            $row['_live']     = $j['live'];
            $row['_fallback'] = $j['fallback'];
            $out[] = $row;
        }

        return $out;
    }

    /**
     * 📅 Notices in the order a reader wants them: SOONEST NEXT DATE first (#1257, B1, item 3). THE ONE sort the public
     * door's feed and pages and the foyer screen use, asked AFTER `liveRows()` (the live rule) and BEFORE a limit, so a
     * website showing five notices shows the five coming soonest. A notice with no next date (a filler notice, one whose
     * rule cannot be read) comes last. Notices with the same next moment keep the order they came in (the board's own),
     * which `usort()` guarantees from PHP 8.0.
     *
     * @param list<array<string,mixed>> $rows Rows from `liveRows()` (each carries `_nextAt`).
     *
     * @return list<array<string,mixed>>
     */
    public static function sortByNext(array $rows): array
    {
        $rows = array_values($rows);
        usort($rows, static function (array $a, array $b): int {
            $x = (string) ($a['_nextAt'] ?? '');
            $y = (string) ($b['_nextAt'] ?? '');
            if ($x === '' || $y === '') {
                return $x === $y ? 0 : ($x === '' ? 1 : -1);
            }

            return strcmp($x, $y);
        });

        return $rows;
    }

    /** The two-letter weekday codes a calendar file uses, Sunday first (0 = Sunday). */
    private const ICS_DAYS = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'];

    /**
     * 🗓️ A notice as the parts of a calendar file entry (D-280): its first coming date, its real end, and its real
     * repeat as a standard RRULE with EXDATE lines for the days it skips. The caller adds the title, place, details and
     * address, and `Ical::emit()` writes the file with the organisation's time zone named, so a phone in another
     * country shows the right hour and keeps the repeat.
     *
     * Everything is a reading on the organisation's clock (#777): no `strtotime()`, no `date()`. The one "moment" made is
     * the UNTIL of a repeat that ends, which a calendar file requires in UTC when the start names a zone; it is the exact
     * start of the LAST occurrence, so the repeat stops there on either side of a clock change.
     *
     * A repeat that ends after N times is written with an UNTIL at its last real date, not with COUNT, because a
     * skipped date does not count toward "N times" here and does toward COUNT in a calendar file. A daily run of days
     * with weekdays left out is a daily repeat on the other weekdays, with its named left-out days as EXDATE lines.
     * A notice with no times is an all-day entry; with a start and no end it lasts one hour (stated, because a calendar
     * file must give an end or a length).
     *
     * @param array<string,mixed> $row A poster row with the schedule columns.
     *
     * @return array{startsAt:string, endsAt:?string, allDay:bool, timezone:string, rrule:?string, exdates:list<string>}|null
     *         Null when the notice has ended, or has no next date that can be worked out: no file is offered then.
     */
    public static function icsFor(array $row, string $zoneName, ?string $now = null): ?array
    {
        $now ??= I18n::wallClockNow(self::zone($zoneName));
        $st = self::state($row, $zoneName, $now);
        if ($st['ended'] === true || $st['nextDay'] === null) {
            return null;
        }
        $first  = $st['nextDay'];
        $start  = self::clock($row['eventTime'] ?? null);
        $end    = self::clock($row['endTime'] ?? null);
        $allDay = (int) ($row['isAllDay'] ?? 0) === 1 || $start === null;

        $startsAt = $first . ' ' . ($allDay ? '00:00:00' : $start);
        $endsAt   = null;
        if ($allDay === false) {
            if ($end !== null) {
                $endsAt = (strcmp($end, (string) $start) < 0 ? self::addDays($first, 1) : $first) . ' ' . $end;
            } else {
                // One hour on a calendar with no clock changes in it: the notice states a start only.
                $endsAt = (new \DateTimeImmutable($startsAt, new \DateTimeZone('UTC')))->modify('+1 hour')->format('Y-m-d H:i:s');
            }
        }

        $type    = (string) ($row['scheduleType'] ?? 'once');
        $rrule   = null;
        $exdates = [];
        $untilOf = static function (string $lastDay) use ($allDay, $start, $zoneName): string {
            if ($allDay === true) {
                return str_replace('-', '', $lastDay);
            }
            $instant = I18n::wallClockInstant($lastDay . ' ' . $start, self::zone($zoneName));
            return $instant === null ? str_replace('-', '', $lastDay) . 'T235959Z'
                : $instant->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        };

        if ($type === 'weekly') {
            $rrule = 'FREQ=WEEKLY;WKST=SU;BYDAY=' . self::ICS_DAYS[((int) $row['weekday']) % 7];
        } elseif ($type === 'rule' || $type === 'range') {
            $r   = self::ruleFrom(isset($row['scheduleRule']) ? (string) $row['scheduleRule'] : null);
            // Only "is there more than one date left?" is asked of the list; the end comes from the rule.
            $all = $r === null ? [] : self::datesOf($row, $first, 2);
            if ($r !== null && count($all) > 1) {
                $last = self::lastDayOf($r) ?? (string) end($all);
                if ($r['kind'] === 'range') {
                    $rrule = 'FREQ=DAILY;UNTIL=' . $untilOf($last);
                    if ($r['excludeWeekdays'] !== []) {
                        $allowed = array_values(array_diff([0, 1, 2, 3, 4, 5, 6], $r['excludeWeekdays']));
                        $rrule  .= ';BYDAY=' . implode(',', array_map(static fn (int $d): string => self::ICS_DAYS[$d], $allowed));
                    }
                    foreach ($r['excludeDates'] as $d) {
                        if (strcmp($d, $first) >= 0 && strcmp($d, $last) <= 0 && in_array(self::weekdayOf($d), $r['excludeWeekdays'], true) === false) {
                            $exdates[] = $d;
                        }
                    }
                } else {
                    $n = (int) $r['interval'];
                    switch ($r['frequency']) {
                        case 'daily':
                            $rrule = 'FREQ=DAILY;INTERVAL=' . $n;
                            break;
                        case 'weekly':
                            // WKST=SU: the portal counts weeks from Sunday, and a calendar file counts from Monday
                            // unless told otherwise, which moves every other week's Sunday for a Sat+Sun repeat.
                            $rrule = 'FREQ=WEEKLY;INTERVAL=' . $n . ';WKST=SU;BYDAY='
                                . implode(',', array_map(static fn (int $d): string => self::ICS_DAYS[$d], $r['weekdays']));
                            break;
                        case 'monthly':
                            $rrule = ($r['monthlyMode'] ?? 'day') === 'nth'
                                ? 'FREQ=MONTHLY;INTERVAL=' . $n . ';BYDAY=' . (int) $r['weekOfMonth'] . self::ICS_DAYS[self::weekdayOf($r['startDate'])]
                                : 'FREQ=MONTHLY;INTERVAL=' . $n . ';BYMONTHDAY=' . (int) substr($r['startDate'], 8, 2);
                            break;
                        default:
                            $rrule = 'FREQ=YEARLY;INTERVAL=' . $n;
                    }
                    if ($r['endType'] !== 'never') {
                        $rrule .= ';UNTIL=' . $untilOf($last);
                    }
                    foreach ($r['skipDates'] as $d) {
                        if (strcmp($d, $first) >= 0 && ($r['endType'] === 'never' || strcmp($d, $last) <= 0)) {
                            $exdates[] = $d;
                        }
                    }
                }
            }
        }
        sort($exdates);

        return ['startsAt' => $startsAt, 'endsAt' => $endsAt, 'allDay' => $allDay, 'timezone' => $zoneName,
            'rrule' => $rrule, 'exdates' => array_values(array_unique($exdates))];
    }

    /**
     * The numbers of the notices that are on the PUBLIC website today, by the ONE live rule: ticked for the
     * website and inside its website days (`PublicWebsite::posterWhere()`, its day pre-filter widened by a
     * day), then `liveRows()` as a reader (not a draft, inside its show days, not ended, a filler notice only
     * while its board has nothing live). The notice-list API and the "Public website" page both ask this, so
     * neither says "on the public website today" of a notice the door would not show.
     *
     * @return array<int,true> Poster number => true.
     */
    public static function publicTodayIds(\mysqli $db, int $siteId): array
    {
        $zone  = Site::timezone($siteId);
        $today = substr(I18n::wallClockNow(self::zone($zone)), 0, 10);
        $pw    = PublicWebsite::posterWhere('p', $today, true, NoticeboardBoards::ready($db));
        $rich  = NoticeboardBoards::ready($db) === true;
        $stmt  = $db->prepare(
            'SELECT p.`posterID`, p.`scheduleType`, p.`eventDate`, p.`weekday`, p.`eventTime`'
            . ($rich === true ? ', p.`boardID`, p.`isDraft`, p.`isFallback`, p.`showFrom`, p.`showUntil`, p.`endTime`, p.`isAllDay`, p.`scheduleRule`' : '')
            . ' FROM `tblNoticeboardPosters` p WHERE p.`siteID` = ?' . $pw['sql']
        );
        $stmt->bind_param('i' . $pw['types'], ...array_merge([$siteId], $pw['params']));
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        if ($rich === true) {
            $rows = self::liveRows($rows, $zone, self::VIEW_READER, ', ', null, NoticeboardBoards::defaultBoardId($db, $siteId));
        } else {
            // Before migration 496 the old day rule is all there is: drop a one-off whose day has gone.
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['scheduleType'] !== 'once' || (string) ($r['eventDate'] ?? '') === '' || (string) $r['eventDate'] >= $today));
        }
        $ids = [];
        foreach ($rows as $r) {
            $ids[(int) $r['posterID']] = true;
        }
        return $ids;
    }
}
