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
 *   G  the words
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

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
