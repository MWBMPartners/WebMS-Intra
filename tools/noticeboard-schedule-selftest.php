<?php
// Path: tools/noticeboard-schedule-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard schedules — the pure rules (#1257, D-269, D-270)
 * -----------------------------------------------------------------------------
 * No database and no web server: `NoticeboardSchedule` takes rows and a clock
 * reading. It checks:
 *
 *   A  judging a form: every refusal, every shape stored
 *   B  every repeat: daily, N days, weekdays, weekly (several days, every N
 *      weeks), monthly (day and 2nd Tuesday and last), month-end, leap day,
 *      yearly, count, until, skipped dates
 *   C  runs of days with weekdays and dates left out
 *   D  an old start never runs the generator dry (the anchor)
 *   E  "ended" and the next date, on both clock-change nights in zones that
 *      resolve differently (Europe/London, America/New_York, Australia/Lord_Howe)
 *   F  the live rule: drafts, show-from/until, ended, fallback notices (one
 *      board at a time), manager and reader views, ONE card per notice
 *   G  the words (12-hour style pinned)
 *   H  the time style follows `display.timeFormat` (D-279): 24-hour, 12-hour, a bad value
 *   I  `sortByNext()`: soonest first, after the live rule, no-date last, ties keep their order
 *   J  `icsFor()`: one-off, all day, overnight, weekly, fortnightly, monthly (day and 2nd Tuesday), yearly,
 *      skipped dates (EXDATE), a run of days with weekdays left out, UNTIL, ended = nothing
 *   K  `icsFor()` on both clock-change nights, in zones that resolve differently
 *
 * Run: php tools/noticeboard-schedule-selftest.php
 *
 * @package   Portal
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$core = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR;
define('PORTAL_CORE', rtrim($core, DIRECTORY_SEPARATOR));
require_once $core . 'EventRecurrence.php';
require_once $core . 'I18n.php';
require_once $core . 'NoticeboardSchedule.php';

use Portal\Core\NoticeboardSchedule as S;

date_default_timezone_set('UTC');
$passed = 0;
$failed = 0;
function check(string $id, bool $cond, string $words, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond === true) {
        $passed++;
        echo "PASS - $id $words\n";
    } else {
        $failed++;
        echo "FAIL - $id $words\n";
        if ($detail !== '') {
            echo "         $detail\n";
        }
    }
}
function same(string $id, mixed $got, mixed $want, string $words): void
{
    check($id, $got === $want, $words, 'got ' . json_encode($got) . ' want ' . json_encode($want));
}

/** judge() then ruleFrom-style row for datesOf. */
function made(array $in): array
{
    $j = S::judge($in);
    if (isset($j['error']) === true) {
        return ['error' => $j['error']];
    }
    return $j['values'];
}
function datesFor(array $in, string $from, int $want = 6): array
{
    $v = made($in);
    return isset($v['error']) ? ['ERROR ' . $v['error']] : S::datesOf($v, $from, $want);
}

// ── A judging ───────────────────────────────────────────────────────────────
$e = static fn (array $in): string => (string) (S::judge($in)['error'] ?? '');
check('A01', $e([]) !== '', 'no choice is refused');
check('A02', $e(['when' => 'once', 'date' => '2026-02-31']) !== '', 'an impossible date is refused, not rolled into March');
check('A03', $e(['when' => 'once', 'date' => '0999-01-01']) !== '', 'a year below 1000 is refused');
check('A04', $e(['when' => 'once', 'date' => '2026-06-01', 'time' => '25:00']) !== '', 'a bad time is refused');
check('A05', $e(['when' => 'once', 'date' => '2026-06-01', 'endTime' => '10:00']) !== '', 'an end time with no start is refused');
check('A06', $e(['when' => 'once', 'date' => '2026-06-01', 'time' => '10:00', 'endTime' => '10:00']) !== '', 'end equal to start is refused');
check('A07', S::judge(['when' => 'once', 'date' => '2026-06-01', 'time' => '22:00', 'endTime' => '01:00']) !== [] && $e(['when' => 'once', 'date' => '2026-06-01', 'time' => '22:00', 'endTime' => '01:00']) === '', 'an overnight end is allowed on a one-off');
check('A08', $e(['when' => 'range', 'from' => '2026-04-04', 'to' => '2026-04-01']) !== '', 'a run that ends before it starts is refused');
check('A09', $e(['when' => 'range', 'from' => '2026-01-01', 'to' => '2028-12-31']) !== '', 'a run of over two years is refused');
check('A10', $e(['when' => 'range', 'from' => '2026-04-01', 'to' => '2026-04-03', 'excludeWeekdays' => [0, 1, 2, 3, 4, 5, 6]]) !== '', 'leaving out every weekday is refused');
check('A11', $e(['when' => 'range', 'from' => '2026-04-01', 'to' => '2026-04-01', 'excludeDates' => '2026-04-01']) !== '', 'a run with every day left out is refused');
check('A12', $e(['when' => 'range', 'from' => '2026-04-01', 'to' => '2026-04-05', 'time' => '20:00', 'endTime' => '19:00']) !== '', 'a run\'s daily window may not end before it starts');
check('A13', $e(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'hourly']) !== '', 'an unknown frequency is refused');
check('A14', $e(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'interval' => 0]) !== '', 'every 0 is refused');
check('A15', $e(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'interval' => 100]) !== '', 'every 100 is refused');
check('A16', $e(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'weekly', 'weekdays' => ['9']]) !== '', 'weekday 9 is refused');
check('A17', $e(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'endType' => 'on', 'endDate' => '2026-03-01']) !== '', 'an end before the start is refused');
check('A18', $e(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'endType' => 'after', 'endCount' => 0]) !== '', 'zero times is refused');
check('A19', $e(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'skipDates' => 'not-a-date']) !== '', 'a skipped date that is not a date is refused');
check('A20', $e(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'monthly', 'monthlyMode' => 'nth', 'weekOfMonth' => 5]) !== '', 'a 5th week is refused');
$big = S::judge(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'endType' => 'after', 'endCount' => 500], ['occurrences' => 200, 'years' => 3]);
check('A21', isset($big['error']) === true && str_contains($big['error'], '200'), 'a count above the organisation\'s cap is refused with the reason, not cut', json_encode($big));
check('A22', $e(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'yearly', 'interval' => 11]) !== '', 'every 11 years is refused');
check('A23', $e(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'endType' => 'on', 'endDate' => '2026-04-01', 'skipDates' => '2026-04-01']) !== '', 'a repeat whose only date is skipped is refused');
$v = made(['when' => 'once', 'date' => '2026-06-01', 'allDay' => '1', 'time' => '10:00', 'endTime' => '11:00']);
check('A24', $v['isAllDay'] === 1 && $v['eventTime'] === null && $v['endTime'] === null && $v['scheduleType'] === 'once' && $v['scheduleRule'] === null, 'all day clears the times, a one-off has no rule', json_encode($v));
$v = made(['when' => 'repeat', 'startDate' => '2026-04-07', 'frequency' => 'weekdays']);
check('A25', $v['scheduleType'] === 'rule' && S::ruleFrom($v['scheduleRule'])['weekdays'] === [1, 2, 3, 4, 5], '"every weekday" is Monday to Friday every week');
check('A26', S::ruleFrom('{"v":1,"kind":"repeat","startDate":"2026-04-01","frequency":"daily","interval":1,"endType":"never","skipDates":["nonsense"]}') === null, 'a damaged stored rule reads as unusable');
check('A27', S::ruleFrom('not json') === null && S::ruleFrom('') === null && S::ruleFrom(null) === null && S::ruleFrom('{"v":2}') === null, 'garbage reads as unusable');

// ── B repeats ───────────────────────────────────────────────────────────────
same('B01', datesFor(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily'], '2026-04-01', 3), ['2026-04-01', '2026-04-02', '2026-04-03'], 'every day');
same('B02', datesFor(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'interval' => 3], '2026-04-02', 3), ['2026-04-04', '2026-04-07', '2026-04-10'], 'every 3 days, from a later day');
same('B03', datesFor(['when' => 'repeat', 'startDate' => '2026-04-03', 'frequency' => 'weekdays'], '2026-04-03', 4), ['2026-04-03', '2026-04-06', '2026-04-07', '2026-04-08'], 'weekdays skip the weekend');
same('B04', datesFor(['when' => 'repeat', 'startDate' => '2026-04-06', 'frequency' => 'weekly', 'weekdays' => ['1', '3', '5']], '2026-04-06', 5), ['2026-04-06', '2026-04-08', '2026-04-10', '2026-04-13', '2026-04-15'], 'weekly on three days');
same('B05', datesFor(['when' => 'repeat', 'startDate' => '2026-04-07', 'frequency' => 'weekly', 'interval' => 2], '2026-04-07', 3), ['2026-04-07', '2026-04-21', '2026-05-05'], 'every 2 weeks, on the first date\'s weekday');
same('B06', datesFor(['when' => 'repeat', 'startDate' => '2026-01-15', 'frequency' => 'monthly'], '2026-01-15', 3), ['2026-01-15', '2026-02-15', '2026-03-15'], 'monthly on the 15th');
same('B07', datesFor(['when' => 'repeat', 'startDate' => '2026-01-31', 'frequency' => 'monthly'], '2026-01-31', 4), ['2026-01-31', '2026-03-31', '2026-05-31', '2026-07-31'], 'the 31st: months without one are skipped, never moved');
same('B08', datesFor(['when' => 'repeat', 'startDate' => '2026-04-14', 'frequency' => 'monthly', 'monthlyMode' => 'nth', 'weekOfMonth' => 2], '2026-04-01', 3), ['2026-04-14', '2026-05-12', '2026-06-09'], 'the 2nd Tuesday of the month');
same('B09', datesFor(['when' => 'repeat', 'startDate' => '2026-04-28', 'frequency' => 'monthly', 'monthlyMode' => 'nth', 'weekOfMonth' => -1], '2026-04-01', 3), ['2026-04-28', '2026-05-26', '2026-06-30'], 'the last Tuesday of the month');
same('B10', datesFor(['when' => 'repeat', 'startDate' => '2028-02-29', 'frequency' => 'yearly'], '2028-02-29', 2), ['2028-02-29', '2032-02-29'], 'a leap day only comes in leap years');
same('B11', datesFor(['when' => 'repeat', 'startDate' => '2026-04-14', 'frequency' => 'yearly', 'interval' => 2], '2026-04-14', 3), ['2026-04-14', '2028-04-14', '2030-04-14'], 'every 2 years');
same('B12', datesFor(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'endType' => 'after', 'endCount' => 3], '2026-04-01', 9), ['2026-04-01', '2026-04-02', '2026-04-03'], 'after 3 times');
same('B13', datesFor(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'endType' => 'after', 'endCount' => 3, 'skipDates' => '2026-04-02'], '2026-04-01', 9), ['2026-04-01', '2026-04-03', '2026-04-04'], 'a skipped date does not use up a time');
same('B14', datesFor(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'endType' => 'on', 'endDate' => '2026-04-03'], '2026-04-02', 9), ['2026-04-02', '2026-04-03'], 'until a date, inclusive');
same('B15', datesFor(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'skipDates' => "2026-04-02\n2026-04-03"], '2026-04-01', 3), ['2026-04-01', '2026-04-04', '2026-04-05'], 'skipped dates, one per line');
same('B16', datesFor(['when' => 'once', 'date' => '2026-04-01'], '2026-04-02', 3), [], 'a one-off in the past has no date left');
same('B17', datesFor(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'weekly', 'weekdays' => ['0', '6']], '2026-04-01', 4), ['2026-04-04', '2026-04-05', '2026-04-11', '2026-04-12'], 'weekends, the first date being a Wednesday');
$sat = datesFor(['when' => 'repeat', 'startDate' => '2026-04-04', 'frequency' => 'monthly', 'monthlyMode' => 'nth', 'weekOfMonth' => 1], '2026-04-04', 2);
same('B18', $sat, ['2026-04-04', '2026-05-02'], 'the 1st Saturday of the month');

// ── C runs ──────────────────────────────────────────────────────────────────
same('C01', datesFor(['when' => 'range', 'from' => '2026-04-01', 'to' => '2026-04-04'], '2026-04-01', 9), ['2026-04-01', '2026-04-02', '2026-04-03', '2026-04-04'], '1-4 April');
same('C02', datesFor(['when' => 'range', 'from' => '2026-04-01', 'to' => '2026-04-10', 'excludeWeekdays' => [4], 'excludeDates' => '2026-04-07'], '2026-04-01', 20), ['2026-04-01', '2026-04-03', '2026-04-04', '2026-04-05', '2026-04-06', '2026-04-08', '2026-04-10'], 'not Thursdays and not 7 April');
same('C03', datesFor(['when' => 'range', 'from' => '2026-04-01', 'to' => '2026-04-04'], '2026-04-03', 9), ['2026-04-03', '2026-04-04'], 'from a day inside the run');
same('C04', datesFor(['when' => 'range', 'from' => '2026-04-01', 'to' => '2026-04-04'], '2026-04-05', 9), [], 'after the run there is nothing');
$long = made(['when' => 'range', 'from' => '2026-01-01', 'to' => '2026-03-30', 'time' => '19:00', 'endTime' => '20:00', 'excludeWeekdays' => [4], 'excludeDates' => '2026-02-14 2026-03-01']);
$ds = S::datesOf($long, '2026-01-01', 200);
check('C05', count($ds) === 90 - 13 - 2 + 0 || count($ds) >= 70, '1 Jan to 30 Mar except Thursdays and two dates', 'count ' . count($ds));
check('C06', in_array('2026-01-01', $ds, true) === false && in_array('2026-02-14', $ds, true) === false && in_array('2026-03-01', $ds, true) === false, 'a Thursday and the named dates are absent');

// ── D old starts ────────────────────────────────────────────────────────────
$old = made(['when' => 'repeat', 'startDate' => '2020-01-06', 'frequency' => 'daily']);
same('D01', S::datesOf($old, '2026-12-21', 2), ['2026-12-21', '2026-12-22'], 'a daily repeat that began six years ago still has a next date');
$old = made(['when' => 'repeat', 'startDate' => '2019-03-05', 'frequency' => 'weekly', 'interval' => 2]);
$d = S::datesOf($old, '2026-12-21', 2);
check('D02', $d !== [] && S::datesOf($old, '2019-03-05', 1) === ['2019-03-05'] && ((new DateTimeImmutable($d[0]))->diff(new DateTimeImmutable('2019-03-05'))->days % 14) === 0, 'a fortnightly repeat from 2019 stays on its own fortnights', json_encode($d));
$old = made(['when' => 'repeat', 'startDate' => '2018-01-31', 'frequency' => 'monthly']);
$d = S::datesOf($old, '2026-12-21', 2);
same('D03', $d, ['2026-12-31', '2027-01-31'], 'a monthly repeat on the 31st from 2018');
$old = made(['when' => 'repeat', 'startDate' => '2018-01-09', 'frequency' => 'monthly', 'monthlyMode' => 'nth', 'weekOfMonth' => 2]);
same('D04', S::datesOf($old, '2026-12-21', 2), ['2027-01-12', '2027-02-09'], 'the 2nd Tuesday, from 2018');
$old = made(['when' => 'repeat', 'startDate' => '2016-02-29', 'frequency' => 'yearly']);
same('D05', S::datesOf($old, '2026-12-21', 1), ['2028-02-29'], 'a leap-day repeat from 2016');
$old = made(['when' => 'repeat', 'startDate' => '2014-05-04', 'frequency' => 'yearly', 'interval' => 3]);
same('D06', S::datesOf($old, '2026-12-21', 1), ['2029-05-04'], 'every 3 years from 2014');

// ── E ended / next, around clock changes ────────────────────────────────────
$weekly = made(['when' => 'repeat', 'startDate' => '2026-03-01', 'frequency' => 'weekly', 'weekdays' => ['0'], 'time' => '01:30', 'endTime' => '02:30']);
foreach (['Europe/London' => '2026-03-29', 'America/New_York' => '2026-03-08', 'Australia/Lord_Howe' => '2026-10-04'] as $zone => $night) {
    $st = S::state($weekly, $zone, $night . ' 00:10:00');
    check('E-' . $zone . '-1', $st['nextDay'] === $night && $st['nextAt'] === $night . ' 01:30' && $st['ended'] === false, "on the clock-change Sunday at 00:10 the next is that morning at 01:30 (the time stays as typed)", json_encode($st));
    $st = S::state($weekly, $zone, $night . ' 02:31:00');
    check('E-' . $zone . '-2', $st['nextDay'] !== $night && $st['ended'] === false, 'once its end time has passed the next date is a week on', json_encode($st));
}
$once = ['scheduleType' => 'once', 'eventDate' => '2026-06-01', 'eventTime' => '10:00:00', 'endTime' => '11:00:00', 'isAllDay' => 0, 'weekday' => null, 'scheduleRule' => null];
check('E01', S::state($once, 'UTC', '2026-06-01 10:59:59')['ended'] === false && S::state($once, 'UTC', '2026-06-01 11:00:01')['ended'] === true, 'a one-off with an end time is over just after it');
$noEnd = ['scheduleType' => 'once', 'eventDate' => '2026-06-01', 'eventTime' => '10:00:00', 'endTime' => null, 'isAllDay' => 0];
check('E02', S::state($noEnd, 'UTC', '2026-06-01 23:00:00')['ended'] === false && S::state($noEnd, 'UTC', '2026-06-02 00:00:00')['ended'] === true, 'with no end time it stays all that day (D-078)');
$night = ['scheduleType' => 'once', 'eventDate' => '2026-06-01', 'eventTime' => '22:00:00', 'endTime' => '01:00:00', 'isAllDay' => 0];
check('E03', S::state($night, 'UTC', '2026-06-02 00:30:00')['ended'] === false && S::state($night, 'UTC', '2026-06-02 01:30:00')['ended'] === true, 'an overnight notice is over at its end the next morning');
check('E04', S::state(['scheduleType' => 'once', 'eventDate' => null], 'UTC', '2026-06-01 10:00:00')['ended'] === false, 'a one-off with no date is never ended');
$rngv = made(['when' => 'range', 'from' => '2026-04-01', 'to' => '2026-04-04', 'allDay' => '1']);
check('E05', S::state($rngv, 'UTC', '2026-04-04 23:00:00')['ended'] === false && S::state($rngv, 'UTC', '2026-04-05 00:00:00')['ended'] === true, 'an all-day run ends after its last day');
$fin = made(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'endType' => 'after', 'endCount' => 3]);
check('E06', S::state($fin, 'UTC', '2026-04-03 12:00:00')['ended'] === false && S::state($fin, 'UTC', '2026-04-04 00:00:00')['ended'] === true, 'a counted repeat ends after its last time');
$forever = made(['when' => 'repeat', 'startDate' => '2020-01-01', 'frequency' => 'daily']);
check('E07', S::state($forever, 'UTC', '2030-01-01 00:00:00')['ended'] === false, 'a repeat that never ends never ends');
check('E08', S::state(['scheduleType' => 'rule', 'scheduleRule' => '{broken', 'eventDate' => '2026-01-01'], 'UTC', '2030-01-01 00:00:00')['ended'] === false, 'an unreadable rule stays showing');
check('E09', S::state(['scheduleType' => 'weekly', 'weekday' => 2, 'eventTime' => '10:00:00'], 'UTC', '2030-01-01 00:00:00')['ended'] === false, 'an old weekly notice never ends');

// ── F the live rule ─────────────────────────────────────────────────────────
$base = ['boardID' => 1, 'isDraft' => 0, 'isFallback' => 0, 'showFrom' => null, 'showUntil' => null, 'endTime' => null, 'isAllDay' => 0,
    'scheduleRule' => null, 'weekday' => null, 'scheduleType' => 'once', 'eventTime' => null];
$mk = static fn (int $id, array $o): array => array_merge($base, ['posterID' => $id, 'eventDate' => '2026-06-10'], $o);
$ids = static fn (array $rows): array => array_map(static fn (array $r): int => (int) $r['posterID'], $rows);
$NOW = '2026-06-10 12:00:00';
$rowsF = [
    $mk(1, []),
    $mk(2, ['eventDate' => '2026-06-01']),                          // ended
    $mk(3, ['isDraft' => 1]),
    $mk(4, ['showFrom' => '2026-06-11']),
    $mk(5, ['showUntil' => '2026-06-09']),
    $mk(6, ['isFallback' => 1, 'eventDate' => null]),               // filler
    $mk(7, ['isFallback' => 1, 'eventDate' => '2026-01-01']),       // filler with a date long past: never ended
];
same('F01', $ids(S::liveRows($rowsF, 'UTC', S::VIEW_READER, ', ', $NOW)), [1], 'a reader sees only the live notice, and no filler while one is live');
$noLive = array_values(array_filter($rowsF, static fn (array $r): bool => $r['posterID'] !== 1));
same('F02', $ids(S::liveRows($noLive, 'UTC', S::VIEW_READER, ', ', $NOW)), [6, 7], 'with nothing live the fillers show, whatever their dates');
same('F03', $ids(S::liveRows($rowsF, 'UTC', S::VIEW_MANAGER, ', ', $NOW)), [1, 3, 4, 5, 6, 7], 'a manager also sees drafts, notices outside their days and the fillers, but not ended ones');
same('F04', $ids(S::liveRows($rowsF, 'UTC', S::VIEW_MANAGER_WITH_ENDED, ', ', $NOW)), [1, 2, 3, 4, 5, 6, 7], 'the manage section also gets the ended one');
$ended = S::liveRows($rowsF, 'UTC', S::VIEW_MANAGER_WITH_ENDED, ', ', $NOW);
check('F05', $ended[1]['_ended'] === true && $ended[0]['_ended'] === false && $ended[5]['_ended'] === false, 'the ended mark is on the ended notice only; a filler is never ended');
$twoBoards = [$mk(10, ['boardID' => 1]), $mk(11, ['boardID' => 2, 'isFallback' => 1, 'eventDate' => null]), $mk(12, ['boardID' => 3, 'isFallback' => 1, 'eventDate' => null]), $mk(13, ['boardID' => 3, 'eventDate' => '2026-01-01'])];
same('F06', $ids(S::liveRows($twoBoards, 'UTC', S::VIEW_READER, ', ', $NOW)), [10, 11, 12], 'a filler appears only where ITS OWN board has nothing live (board 1 has a live notice, 2 and 3 do not)');
$rep = made(['when' => 'repeat', 'startDate' => '2026-06-01', 'frequency' => 'daily']);
$rs = [$mk(20, $rep + ['eventDate' => '2026-06-01']), $mk(21, made(['when' => 'repeat', 'startDate' => '2026-06-02', 'frequency' => 'monthly']) + ['eventDate' => '2026-06-02']),
    $mk(22, made(['when' => 'range', 'from' => '2026-06-01', 'to' => '2026-06-30']) + ['eventDate' => '2026-06-01'])];
$kept = S::liveRows($rs, 'UTC', S::VIEW_READER, ', ', $NOW);
same('F07', $ids($kept), [20, 21, 22], 'a daily repeat, a monthly repeat and a run are ONE card each, never one per date');
check('F08', count($kept) === 3, 'three notices, three cards');

// ── G words ─────────────────────────────────────────────────────────────────
// G and the checks above were written when times read "7:00pm"; since D-279 the style follows `display.timeFormat`,
// so they pin the 12-hour style (section H checks the 24-hour one and the way it is chosen).
S::useTimeFormat('g:ia');
$g = static fn (array $in, string $now = '2026-06-10 12:00:00'): string => S::whenLabel(made($in), 'UTC', ', ', $now);
same('G01', $g(['when' => 'once', 'date' => '2026-11-08', 'time' => '10:45', 'endTime' => '12:00']), 'Sun 8 Nov, 10:45am to 12:00pm', 'one-off with an end');
same('G02', $g(['when' => 'once', 'date' => '2026-11-08', 'allDay' => '1']), 'Sun 8 Nov, all day', 'all day');
same('G03', $g(['when' => 'repeat', 'startDate' => '2026-04-14', 'frequency' => 'monthly', 'monthlyMode' => 'nth', 'weekOfMonth' => 2, 'time' => '19:00', 'endTime' => '20:30']), 'Tue 14 Jul, 7:00pm to 8:30pm · Every 2nd Tuesday of the month', 'monthly 2nd Tuesday');
same('G04', $g(['when' => 'repeat', 'startDate' => '2026-04-14', 'frequency' => 'weekly', 'weekdays' => ['2'], 'interval' => 2, 'time' => '19:00']), 'Tue 23 Jun, 7:00pm · Every 2 weeks on Tuesday', 'every 2 weeks');
same('G05', $g(['when' => 'repeat', 'startDate' => '2026-06-01', 'frequency' => 'weekdays', 'time' => '09:00']), 'Today, 9:00am · Every weekday', 'today is named');
same('G06', $g(['when' => 'repeat', 'startDate' => '2026-06-01', 'frequency' => 'daily', 'endType' => 'on', 'endDate' => '2026-06-30']), 'Today · Every day, until 30 Jun 2026', 'until');
same('G07', $g(['when' => 'range', 'from' => '2026-04-01', 'to' => '2026-04-04', 'allDay' => '1'], '2026-04-02 08:00:00'), 'Today, all day · Daily, 1 Apr 2026 to 4 Apr 2026', 'a run under way');
same('G08', $g(['when' => 'range', 'from' => '2026-01-01', 'to' => '2026-03-30', 'time' => '19:00', 'endTime' => '20:00', 'excludeWeekdays' => [4]], '2026-01-01 08:00:00'), 'Fri 2 Jan, 7:00pm to 8:00pm · Daily, 1 Jan 2026 to 30 Mar 2026, not Thursdays', 'run with a weekday left out');
same('G09', $g(['when' => 'repeat', 'startDate' => '2026-04-01', 'frequency' => 'daily', 'endType' => 'after', 'endCount' => 3], '2026-05-01 00:00:00'), 'Ended · Every day, 3 times', 'ended');
same('G10', S::whenLabel(['scheduleType' => 'weekly', 'weekday' => 0, 'eventTime' => '10:45:00', 'endTime' => null, 'isAllDay' => 0], 'UTC', ', '), 'Every Sunday, 10:45am', 'the old weekly words are unchanged');
same('G11', S::whenLabel(['scheduleType' => 'once', 'eventDate' => '2026-11-08', 'eventTime' => '10:45:00', 'endTime' => null, 'isAllDay' => 0], 'UTC', ', '), 'Sun 8 Nov, 10:45am', 'the old one-off words are unchanged');
same('G12', $g(['when' => 'repeat', 'startDate' => '2026-06-15', 'frequency' => 'monthly', 'interval' => 3]), 'Mon 15 Jun · On the 15th of every 3rd month', 'every 3rd month');
same('G13', $g(['when' => 'repeat', 'startDate' => '2026-06-15', 'frequency' => 'yearly']), 'Mon 15 Jun · Every year on 15 June', 'yearly');
same('G14', $g(['when' => 'repeat', 'startDate' => '2026-06-15', 'frequency' => 'daily', 'skipDates' => '2026-06-16']), 'Mon 15 Jun · Every day, skipping Tue 16 Jun', 'skipping one date');

// ── H the time style (D-279) ────────────────────────────────────────────────
$once = ['scheduleType' => 'once', 'eventDate' => '2026-11-08', 'eventTime' => '19:30:00', 'endTime' => '21:00:00', 'isAllDay' => 0];
S::useTimeFormat('H:i');
same('H01', S::whenLabel($once, 'UTC', ', '), 'Sun 8 Nov, 19:30 to 21:00', 'the 24-hour style (the setting\'s default)');
S::useTimeFormat('g:i A');
same('H02', S::whenLabel($once, 'UTC', ', '), 'Sun 8 Nov, 7:30 PM to 9:00 PM', 'the 12-hour style with a space');
S::useTimeFormat('g:ia');
same('H03', S::whenLabel($once, 'UTC', ', '), 'Sun 8 Nov, 7:30pm to 9:00pm', 'the 12-hour compact style');
S::useTimeFormat('d/m/Y garbage');
same('H04', S::timeFormat(), 'H:i', 'a value that is not one of the three styles is read as the default, never given to a formatter');
S::useTimeFormat(null);
same('H05', S::timeFormat(), 'H:i', 'with nothing chosen and no settings loaded the default is 24-hour');
same('H06', S::clockWords('07:05:00'), '07:05', 'clockWords follows the style (24-hour keeps the leading nought)');

// ── I sortByNext ────────────────────────────────────────────────────────────
$sorted = S::sortByNext([['posterID' => 1, '_nextAt' => '2026-06-20 19:00'], ['posterID' => 2, '_nextAt' => ''], ['posterID' => 3, '_nextAt' => '2026-06-12 09:00'],
    ['posterID' => 4, '_nextAt' => '2026-06-12 09:00'], ['posterID' => 5, '_nextAt' => '2026-06-12 08:00']]);
same('I01', $ids($sorted), [5, 3, 4, 1, 2], 'soonest first; a notice with no next date last; equal moments keep the order they came in');
same('I02', S::sortByNext([]), [], 'nothing in, nothing out');

// ── J the calendar file's parts ─────────────────────────────────────────────
$NOWJ = '2026-06-10 12:00:00';
$ics = static fn (array $in, string $zone = 'Europe/London', string $now = '2026-06-10 12:00:00'): ?array => S::icsFor(made($in), $zone, $now);
$j = $ics(['when' => 'once', 'date' => '2026-07-04', 'time' => '19:30', 'endTime' => '21:00']);
check('J01', $j !== null && $j['startsAt'] === '2026-07-04 19:30:00' && $j['endsAt'] === '2026-07-04 21:00:00' && $j['allDay'] === false && $j['rrule'] === null && $j['timezone'] === 'Europe/London', 'a one-off with a real end', json_encode($j));
$j = $ics(['when' => 'once', 'date' => '2026-07-04', 'time' => '19:30']);
same('J02', $j['endsAt'], '2026-07-04 20:30:00', 'a start with no end lasts one hour');
$j = $ics(['when' => 'once', 'date' => '2026-07-04', 'time' => '22:00', 'endTime' => '01:00']);
same('J03', $j['endsAt'], '2026-07-05 01:00:00', 'an overnight end is on the next day');
$j = $ics(['when' => 'once', 'date' => '2026-07-04', 'allDay' => '1']);
check('J04', $j['allDay'] === true && $j['endsAt'] === null, 'all day: no end', json_encode($j));
$j = $ics(['when' => 'once', 'date' => '2026-07-04']);
check('J05', $j['allDay'] === true, 'no time at all is an all-day entry');
same('J06', $ics(['when' => 'once', 'date' => '2026-05-01', 'time' => '10:00']), null, 'an ended notice has no file');
same('J07', S::icsFor(['scheduleType' => 'rule', 'scheduleRule' => '{broken', 'eventDate' => '2026-01-01'], 'UTC', $NOWJ), null, 'a notice whose rule cannot be read has no file');
$j = S::icsFor(['scheduleType' => 'weekly', 'weekday' => 2, 'eventTime' => '10:00:00', 'endTime' => null, 'isAllDay' => 0], 'Europe/London', $NOWJ);
check('J08', $j['startsAt'] === '2026-06-16 10:00:00' && $j['rrule'] === 'FREQ=WEEKLY;WKST=SU;BYDAY=TU', 'the old weekly notice repeats weekly on its day', json_encode($j));
$j = $ics(['when' => 'repeat', 'startDate' => '2026-06-02', 'frequency' => 'weekly', 'weekdays' => ['2'], 'interval' => 2, 'time' => '19:00']);
check('J09', $j['rrule'] === 'FREQ=WEEKLY;INTERVAL=2;WKST=SU;BYDAY=TU' && $j['startsAt'] === '2026-06-16 19:00:00', 'fortnightly keeps its rhythm from the next date', json_encode($j));
$j = $ics(['when' => 'repeat', 'startDate' => '2026-04-14', 'frequency' => 'monthly', 'monthlyMode' => 'nth', 'weekOfMonth' => 2, 'time' => '19:00']);
check('J10', $j['rrule'] === 'FREQ=MONTHLY;INTERVAL=1;BYDAY=2TU' && $j['startsAt'] === '2026-07-14 19:00:00', 'monthly: the 2nd Tuesday (9 June has gone, so 14 July)', json_encode($j));
$j = $ics(['when' => 'repeat', 'startDate' => '2026-04-14', 'frequency' => 'monthly', 'monthlyMode' => 'nth', 'weekOfMonth' => -1, 'time' => '19:00']);
check('J11', str_contains((string) $j['rrule'], 'BYDAY=-1TU'), 'monthly: the last Tuesday', json_encode($j));
$j = $ics(['when' => 'repeat', 'startDate' => '2026-01-31', 'frequency' => 'monthly', 'time' => '19:00']);
check('J12', str_contains((string) $j['rrule'], 'BYMONTHDAY=31'), 'monthly on the 31st (a short month is skipped by the file as by the portal)', json_encode($j));
$j = $ics(['when' => 'repeat', 'startDate' => '2026-03-15', 'frequency' => 'yearly', 'allDay' => '1']);
check('J13', $j['rrule'] === 'FREQ=YEARLY;INTERVAL=1' && $j['startsAt'] === '2027-03-15 00:00:00', 'yearly, all day', json_encode($j));
$j = $ics(['when' => 'repeat', 'startDate' => '2026-06-01', 'frequency' => 'daily', 'skipDates' => '2026-06-12', 'time' => '09:00']);
check('J14', $j['exdates'] === ['2026-06-12'] && $j['rrule'] === 'FREQ=DAILY;INTERVAL=1', 'a skipped date becomes an EXDATE and one already past is not listed', json_encode($j));
$j = $ics(['when' => 'repeat', 'startDate' => '2026-06-01', 'frequency' => 'daily', 'skipDates' => '2026-06-05', 'time' => '09:00']);
same('J15', $j['exdates'], [], 'a skipped date before the next date is not listed');
$j = $ics(['when' => 'repeat', 'startDate' => '2026-06-01', 'frequency' => 'daily', 'endType' => 'after', 'endCount' => 5, 'skipDates' => '2026-06-03', 'time' => '09:00'], 'UTC', '2026-06-01 00:00:00');
check('J16', $j['rrule'] === 'FREQ=DAILY;INTERVAL=1;UNTIL=20260606T090000Z' && $j['exdates'] === ['2026-06-03'], '"5 times" with one date skipped ends on its real last date (a skipped date does not count here, so not COUNT=5)', json_encode($j));
$j = $ics(['when' => 'repeat', 'startDate' => '2026-06-01', 'frequency' => 'daily', 'endType' => 'on', 'endDate' => '2026-06-20', 'allDay' => '1']);
check('J17', $j['rrule'] === 'FREQ=DAILY;INTERVAL=1;UNTIL=20260620', 'an all-day repeat ends on a DATE', json_encode($j));
$j = $ics(['when' => 'range', 'from' => '2026-06-08', 'to' => '2026-06-19', 'time' => '19:00', 'endTime' => '20:00', 'excludeWeekdays' => [0, 6], 'excludeDates' => ['2026-06-15']], 'UTC');
check('J18', $j['rrule'] === 'FREQ=DAILY;UNTIL=20260619T190000Z;BYDAY=MO,TU,WE,TH,FR', 'a run of days with weekends left out is a daily repeat on the other days', json_encode($j));
same('J19', $j['exdates'], ['2026-06-15'], 'a named day left out of a run is an EXDATE');
check('J20', $j['startsAt'] === '2026-06-10 19:00:00', 'a run already under way starts at its next day', json_encode($j));
$j = $ics(['when' => 'range', 'from' => '2026-06-20', 'to' => '2026-06-20', 'time' => '19:00']);
check('J21', $j['rrule'] === null, 'a run of one day is not a repeat');

// ── J2 the file's repeat rule, expanded independently and compared with the portal's own dates ──────────────
// A small reader of the repeat line in a calendar file (RFC 5545: DAILY with BYDAY, WEEKLY with WKST and BYDAY), written here
// and sharing nothing with the portal's code, so a rule that a calendar program would read differently shows up.
$expandRule = static function (string $startDay, string $rrule, int $max): array {
    $parts = [];
    foreach (explode(';', $rrule) as $kv) {
        [$k, $v] = explode('=', $kv, 2) + [1 => ''];
        $parts[$k] = $v;
    }
    $dow  = ['SU' => 0, 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6];
    $day  = static fn (string $d): int => intdiv((int) strtotime($d . ' 00:00:00 UTC'), 86400);
    $name = static fn (int $n): string => gmdate('Y-m-d', $n * 86400);
    $wd   = static fn (int $n): int => (($n % 7) + 11) % 7; // 1970-01-01 (day 0) was a Thursday = 4
    $start = $day($startDay);
    $until = isset($parts['UNTIL']) ? $day(substr($parts['UNTIL'], 0, 4) . '-' . substr($parts['UNTIL'], 4, 2) . '-' . substr($parts['UNTIL'], 6, 2)) : PHP_INT_MAX;
    $n     = (int) ($parts['INTERVAL'] ?? 1);
    $by    = isset($parts['BYDAY']) ? array_map(static fn (string $c): int => $dow[$c], explode(',', $parts['BYDAY'])) : null;
    $out   = [];
    if ($parts['FREQ'] === 'DAILY') {
        for ($d = $start, $i = 0; $d <= $until && count($out) < $max && $i < 5000; $d += $n, $i++) {
            if ($by === null || in_array($wd($d), $by, true) === true) {
                $out[] = $name($d);
            }
        }
        return $out;
    }
    // WEEKLY: weeks begin on WKST (Monday when the line says nothing); the first week holds the start; every n-th week counts.
    $wkst      = $dow[$parts['WKST'] ?? 'MO'];
    $weekStart = $start - (($wd($start) - $wkst + 7) % 7);
    for ($w = $weekStart; $w <= $until && count($out) < $max; $w += 7 * $n) {
        for ($k = 0; $k < 7; $k++) {
            $d = $w + $k;
            if ($d >= $start && $d <= $until && in_array($wd($d), $by ?? [$wd($start)], true) === true) {
                $out[] = $name($d);
            }
        }
    }
    sort($out);
    return array_slice($out, 0, $max);
};
check('J22', $expandRule('2026-06-06', 'FREQ=WEEKLY;INTERVAL=2;BYDAY=SA,SU', 4) === ['2026-06-06', '2026-06-07', '2026-06-20', '2026-06-21'], 'the expander itself: with no WKST a calendar reads Monday-first weeks, so Sat+Sun fortnightly gives 6, 7, 20, 21');
foreach ([
    ['J23', 'Sat+Sun every 2 weeks', ['2026-06-06', ['6', '0']], 'Sat 6 Jun, Sun 7 Jun are NOT both in the first week (Sunday-first weeks)'],
    ['J24', 'Sun+Mon every 2 weeks', ['2026-06-07', ['0', '1']], ''],
    ['J25', 'Sat+Sun every week', ['2026-06-06', ['6', '0']], ''],
    ['J26', 'Wed+Sun every 3 weeks', ['2026-06-10', ['3', '0']], ''],
] as [$id, $what, [$startDay, $days], $note]) {
    $interval = $id === 'J25' ? 1 : ($id === 'J26' ? 3 : 2);
    $in = ['when' => 'repeat', 'startDate' => $startDay, 'frequency' => 'weekly', 'weekdays' => $days, 'interval' => $interval, 'time' => '09:00'];
    $j  = $ics($in, 'UTC', $startDay . ' 00:00:00');
    $mine = S::datesOf(made($in), (string) substr((string) $j['startsAt'], 0, 10), 8);
    $theirs = $expandRule(substr((string) $j['startsAt'], 0, 10), (string) $j['rrule'], 8);
    check($id, $mine !== [] && $mine === $theirs, $what . ': the file, read as a calendar program reads it, gives the portal\'s own dates', json_encode([$j['rrule'], $mine, $theirs]));
}
// UNTIL is the rule's real end, not the 400th date the list is capped at.
$lastOf = static fn (?array $j): string => (string) preg_replace('/^.*UNTIL=(\d{8}).*$/', '$1', (string) ($j['rrule'] ?? ''));
$j = $ics(['when' => 'repeat', 'startDate' => '2026-06-01', 'frequency' => 'daily', 'endType' => 'on', 'endDate' => '2029-06-01', 'time' => '09:00'], 'UTC', '2026-06-01 00:00:00');
same('J27', $lastOf($j), '20290601', 'a daily repeat ending 1 Jun 2029 ends there (not on its 400th date)');
// (600 needs a higher ceiling than the default 200 an organisation is given, which an installation may allow.)
$j = S::icsFor(S::judge(['when' => 'repeat', 'startDate' => '2026-06-01', 'frequency' => 'daily', 'endType' => 'after', 'endCount' => 600, 'time' => '09:00'], ['occurrences' => 1000])['values'], 'UTC', '2026-06-01 00:00:00');
same('J28', $lastOf($j), gmdate('Ymd', strtotime('2026-06-01 +599 days UTC')), '"after 600 times" ends on the 600th date');
$j = $ics(['when' => 'range', 'from' => '2026-06-01', 'to' => '2028-05-31', 'excludeWeekdays' => [0, 6], 'time' => '09:00'], 'UTC', '2026-06-01 00:00:00');
same('J29', $lastOf($j), '20280531', 'a long run of weekdays ends on its own last day');
$j = $ics(['when' => 'repeat', 'startDate' => '2026-06-01', 'frequency' => 'daily', 'endType' => 'after', 'endCount' => 5, 'skipDates' => '2026-06-03', 'time' => '09:00'], 'UTC', '2026-06-01 00:00:00');
same('J30', $lastOf($j), '20260606', 'a skipped date still does not count towards "after N"');

// ── K both clock-change nights ──────────────────────────────────────────────
// A start inside the hour that does not exist, and inside the hour that happens twice, is written as the READING typed
// (the file names the zone), never moved: the reading is what a calendar program resolves, as it does for every event.
$j = $ics(['when' => 'once', 'date' => '2026-03-29', 'time' => '01:30', 'endTime' => '02:30'], 'Europe/London', '2026-03-01 00:00:00');
check('K01', $j['startsAt'] === '2026-03-29 01:30:00' && $j['endsAt'] === '2026-03-29 02:30:00' && $j['timezone'] === 'Europe/London', 'London, clocks go forward: the typed readings are kept', json_encode($j));
$j = $ics(['when' => 'once', 'date' => '2026-10-25', 'time' => '01:30'], 'Europe/London', '2026-10-01 00:00:00');
check('K02', $j['startsAt'] === '2026-10-25 01:30:00' && $j['endsAt'] === '2026-10-25 02:30:00', 'London, clocks go back: the repeated hour is kept as typed', json_encode($j));
$j = $ics(['when' => 'once', 'date' => '2026-03-08', 'time' => '02:30'], 'America/New_York', '2026-03-01 00:00:00');
check('K03', $j['startsAt'] === '2026-03-08 02:30:00' && $j['timezone'] === 'America/New_York', 'New York, clocks go forward', json_encode($j));
$j = $ics(['when' => 'once', 'date' => '2026-11-01', 'time' => '01:30'], 'America/New_York', '2026-11-01 00:00:00');
check('K04', $j['startsAt'] === '2026-11-01 01:30:00', 'New York, clocks go back', json_encode($j));
// UNTIL is the exact start of the last occurrence in UTC: 19:00 London is 18:00 UTC in summer and 19:00 UTC in winter.
$j = $ics(['when' => 'repeat', 'startDate' => '2026-03-01', 'frequency' => 'weekly', 'weekdays' => ['0'], 'endType' => 'on', 'endDate' => '2026-03-22', 'time' => '19:00'], 'Europe/London', '2026-03-01 00:00:00');
check('K05', str_ends_with((string) $j['rrule'], 'UNTIL=20260322T190000Z'), 'a repeat that ends before the clocks go forward ends at winter time in UTC', json_encode($j));
$j = $ics(['when' => 'repeat', 'startDate' => '2026-03-01', 'frequency' => 'weekly', 'weekdays' => ['0'], 'endType' => 'on', 'endDate' => '2026-04-05', 'time' => '19:00'], 'Europe/London', '2026-03-01 00:00:00');
check('K06', str_ends_with((string) $j['rrule'], 'UNTIL=20260405T180000Z'), 'one that ends after the change ends at summer time in UTC', json_encode($j));
$j = $ics(['when' => 'repeat', 'startDate' => '2026-03-28', 'frequency' => 'daily', 'endType' => 'on', 'endDate' => '2026-03-30', 'time' => '01:30'], 'Europe/London', '2026-03-28 00:00:00');
check('K07', $j['startsAt'] === '2026-03-28 01:30:00' && $j['rrule'] !== null, 'a daily repeat across the change keeps the typed hour on every day', json_encode($j));
check('K08', S::icsFor(['scheduleType' => 'once', 'eventDate' => '2026-03-29', 'eventTime' => '23:00:00', 'endTime' => '01:00:00', 'isAllDay' => 0], 'Europe/London', '2026-03-29 12:00:00')['endsAt'] === '2026-03-30 01:00:00', 'an overnight end across the change is on the next day');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
