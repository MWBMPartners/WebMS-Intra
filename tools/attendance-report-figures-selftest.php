<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/attendance-report-figures-selftest.php
 *
 * Attendance report figures and formats (D-297, package R-1 "figures and
 * storage"): migration 510, Portal\Core\AttendanceReport (the ONE place a figure
 * is worked out) and Portal\Core\AttendanceReportFormats (the ONE place a saved
 * report design is read, checked and saved).
 *
 * WHY: a figure that is wrong is believed. The report must count one session
 * once however many class lines it has, add up exactly, never show another
 * organisation's types, never read a note, and keep a format safe against two
 * people saving at once.
 *
 * HOW: the classes are driven directly against a REAL database (R-1 adds no
 * page). Every expected number below was worked out by hand from the fixture
 * and, for the totals, compared with a plain query written here. Section P then
 * breaks each guard on purpose in a scratch copy of the class and requires the
 * named check to go red.
 *
 * WHAT IT CANNOT DO: one connection, so two people saving at the very same
 * moment are not driven (the second save with the first one's old version
 * stands in for it, which is what the row lock turns the race into). Access to
 * the pages that use these classes is the pages' job and is tested with them.
 *
 * Usage: SELFTEST_DB_NAME=selftest_attreport [SELFTEST_DB_HOST/USER/PASS/PORT] \
 *        php tools/attendance-report-figures-selftest.php
 * The database must already hold web/_sql/full_schema.sql. Refuses rather than
 * skipping when anything is missing.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$repo   = dirname(__DIR__);
$sep    = DIRECTORY_SEPARATOR;
$passed = 0;
$failed = 0;

function refuse(string $why): never
{
    echo "REFUSED: {$why}.\nNothing was checked, and this run fails. A skipped test reads exactly\nlike a passing one, which is why this refuses rather than skipping.\n";
    exit(2);
}

function check(string $name, mixed $got, mixed $want): void
{
    global $passed, $failed;
    if ($got === $want) {
        $passed++;
        echo "  ✓ {$name}\n";
        return;
    }
    $failed++;
    echo "  ✗ {$name}\n      wanted: " . var_export($want, true) . "\n      got:    " . var_export($got, true) . "\n";
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes rows");
}
$dbHost = getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1';
$dbUser = getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root';
$dbPass = getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '';
$dbPort = getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
} catch (Throwable $e) {
    refuse("could not reach {$dbName} on {$dbHost}:{$dbPort}");
}
$db->set_charset('utf8mb4');
$tables = (int) ($db->query('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetch_assoc()['n'] ?? 0);
if ($tables < 100) {
    refuse("the database holds only {$tables} tables: load web/_sql/full_schema.sql first");
}

define('PORTAL_ROOT', $repo . $sep . 'web');
define('PORTAL_CORE', PORTAL_ROOT . $sep . '_core');
require_once PORTAL_CORE . $sep . 'I18n.php';
require_once PORTAL_CORE . $sep . 'AttendanceRules.php';

// The classes under test. A planted run points these at broken copies.
$reportFile  = getenv('ATTREPORT_FILE') !== false && getenv('ATTREPORT_FILE') !== '' ? (string) getenv('ATTREPORT_FILE') : PORTAL_CORE . $sep . 'AttendanceReport.php';
$formatsFile = getenv('ATTFORMATS_FILE') !== false && getenv('ATTFORMATS_FILE') !== '' ? (string) getenv('ATTFORMATS_FILE') : PORTAL_CORE . $sep . 'AttendanceReportFormats.php';
foreach ([$reportFile, $formatsFile] as $f) {
    if (is_file($f) === false) {
        refuse("no class file at {$f}");
    }
}
$isPlantRun = getenv('ATTREPORT_PLANT_RUN') === '1';
require_once $reportFile;
require_once $formatsFile;

use Portal\Core\AttendanceReport as R;
use Portal\Core\AttendanceReportFormats as F;

function one(mysqli $db, string $sql): mixed
{
    $r = $db->query($sql)->fetch_row();
    return $r === null ? null : $r[0];
}

function addType(mysqli $db, int $site, ?int $parent, string $name, string $slug, array $extra = []): int
{
    $stmt = $db->prepare('INSERT INTO `tblAttendanceServiceTypes` (`siteID`,`parentID`,`typeName`,`typeSlug`,`sortOrder`,`isActive`,`ageGroup`) VALUES (?,?,?,?,?,?,?)');
    $sort   = (int) ($extra['sort'] ?? 0);
    $active = (int) ($extra['active'] ?? 1);
    $age    = $extra['age'] ?? null;
    $stmt->bind_param('iissiis', $site, $parent, $name, $slug, $sort, $active, $age);
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}

function addSession(mysqli $db, int $site, int $type, string $date, int $deleted = 0, ?string $notes = null): int
{
    $stmt = $db->prepare('INSERT INTO `tblAttendanceSessions` (`siteID`,`serviceTypeID`,`sessionDate`,`isDeleted`,`notes`) VALUES (?,?,?,?,?)');
    $stmt->bind_param('iisis', $site, $type, $date, $deleted, $notes);
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}

function addCount(mysqli $db, int $session, string $label, int $n, ?int $class = null, ?string $who = null): void
{
    $stmt = $db->prepare('INSERT INTO `tblAttendanceCounts` (`sessionID`,`groupLabel`,`headcount`,`classTypeID`,`who`) VALUES (?,?,?,?,?)');
    $stmt->bind_param('isiis', $session, $label, $n, $class, $who);
    $stmt->execute();
    $stmt->close();
}

/** @return array<string, mixed> the row of a tree for one node and kind */
function treeRow(array $period, int $node, string $kind = 'type'): ?array
{
    foreach ($period['tree'] as $r) {
        if ($r['nodeID'] === $node && $r['kind'] === $kind) {
            return $r;
        }
    }
    return null;
}

// ── The world ────────────────────────────────────────────────────────────────
$tag = bin2hex(random_bytes(3));
$db->query("INSERT INTO tblSites (siteName, siteKey, isActive) VALUES ('Report A {$tag}', 'repa-{$tag}', 1)");
$siteA = (int) $db->insert_id;
$db->query("INSERT INTO tblSites (siteName, siteKey, isActive) VALUES ('Report B {$tag}', 'repb-{$tag}', 1)");
$siteB = (int) $db->insert_id;
$db->query("INSERT INTO tblUsers (emailAddress) VALUES ('rep-{$tag}@example.invalid')");
$userId = (int) $db->insert_id;

$cleanup = static function () use ($db, $siteA, $siteB, $userId): void {
    $ids = "{$siteA}, {$siteB}";
    $db->query("DELETE c FROM tblAttendanceCounts c INNER JOIN tblAttendanceSessions s ON s.sessionID = c.sessionID WHERE s.siteID IN ({$ids})");
    $db->query("DELETE FROM tblAttendanceSessions WHERE siteID IN ({$ids})");
    $db->query("UPDATE tblAttendanceServiceTypes SET parentID = NULL WHERE siteID IN ({$ids})");
    $db->query("DELETE FROM tblAttendanceServiceTypes WHERE siteID IN ({$ids})");
    $db->query("DELETE FROM tblAttendanceReportFormats WHERE siteID IN ({$ids})");
    $db->query("DELETE FROM tblSites WHERE siteID IN ({$ids})");
    $db->query("DELETE FROM tblUsers WHERE userID = {$userId}");
};
register_shutdown_function($cleanup);

// Types for A: Sabbath School > Primary, Youth > Youth Two (three levels), Worship, a switched-off Old,
// an Orphan (its parent belongs to the other organisation) and two types that loop (X <-> Y).
$ss      = addType($db, $siteA, null, 'Sabbath School', "ss-{$tag}", ['sort' => 1]);
$primary = addType($db, $siteA, $ss, 'Primary', "primary-{$tag}", ['sort' => 1, 'age' => 'children']);
$youth   = addType($db, $siteA, $ss, 'Youth', "youth-{$tag}", ['sort' => 2, 'age' => 'youth']);
$youth2  = addType($db, $siteA, $youth, 'Youth Two', "youth2-{$tag}", ['sort' => 1]);
$worship = addType($db, $siteA, null, 'Worship', "worship-{$tag}", ['sort' => 2]);
$old     = addType($db, $siteA, null, 'Old', "old-{$tag}", ['sort' => 3, 'active' => 0]);
$bType   = addType($db, $siteB, null, 'Other Worship', "bworship-{$tag}", ['sort' => 1]);
$orphan  = addType($db, $siteA, $bType, 'Orphan', "orphan-{$tag}", ['sort' => 4]);
$loopX   = addType($db, $siteA, null, 'Loop X', "loopx-{$tag}", ['sort' => 5]);
$loopY   = addType($db, $siteA, $loopX, 'Loop Y', "loopy-{$tag}", ['sort' => 6]);
$db->query("UPDATE tblAttendanceServiceTypes SET parentID = {$loopY} WHERE serviceTypeID = {$loopX}");

$s1 = addSession($db, $siteA, $worship, '2026-05-02'); addCount($db, $s1, 'Adults', 80); addCount($db, $s1, 'Children', 20);
$s2 = addSession($db, $siteA, $worship, '2026-05-09'); addCount($db, $s2, 'Total', 90);
$s3 = addSession($db, $siteA, $worship, '2026-05-10');                                  // a record with no lines
$s4 = addSession($db, $siteA, $ss, '2026-05-02');                                       // ONE record, a count for each class
addCount($db, $s4, 'Primary', 10, $primary); addCount($db, $s4, 'Youth', 5, $youth);
addCount($db, $s4, 'Youth Two', 3, $youth2); addCount($db, $s4, 'Overall', 7);
$s5 = addSession($db, $siteA, $primary, '2026-05-09'); addCount($db, $s5, 'Total', 12);  // a record for a class
$s6 = addSession($db, $siteA, $youth2, '2026-05-09'); addCount($db, $s6, 'Teachers', 1, null, 'leaders'); addCount($db, $s6, 'Members', 3, null, 'members');
$s7 = addSession($db, $siteA, $worship, '2026-05-02', 1); addCount($db, $s7, 'Total', 999); // deleted
$s8 = addSession($db, $siteA, $old, '2026-05-16'); addCount($db, $s8, 'Total', 6);
$s9 = addSession($db, $siteA, $orphan, '2026-05-16'); addCount($db, $s9, 'Total', 2);
$s10 = addSession($db, $siteA, $loopX, '2026-05-16'); addCount($db, $s10, 'Total', 1);
$s11 = addSession($db, $siteA, $loopY, '2026-05-23'); addCount($db, $s11, 'Total', 1);
$s12 = addSession($db, $siteA, $worship, '2026-06-06'); addCount($db, $s12, 'Total', 50); // after the range
$s13 = addSession($db, $siteB, $bType, '2026-05-02'); addCount($db, $s13, 'Total', 500);   // another organisation
$s14 = addSession($db, $siteA, $worship, '2026-05-23', 0, 'SECRETNOTE-' . $tag); addCount($db, $s14, 'Total', 5);
$s15 = addSession($db, $siteA, $worship, '2026-04-30'); addCount($db, $s15, 'Total', 40);  // the day before the range
// Around the clocks going forward in Europe (29 March 2026): three days, three bars (by week: the 29th is a Sunday).
$d1 = addSession($db, $siteA, $worship, '2026-03-28'); addCount($db, $d1, 'Total', 11);
$d2 = addSession($db, $siteA, $worship, '2026-03-29'); addCount($db, $d2, 'Total', 22);
$d3 = addSession($db, $siteA, $worship, '2026-03-30'); addCount($db, $d3, 'Total', 44);
$archive = addType($db, $siteA, null, 'Archive', "archive-{$tag}", ['sort' => 7, 'active' => 0]);
$d4 = addSession($db, $siteA, $archive, '2026-04-10'); addCount($db, $d4, 'Total', 7);   // only in the earlier period

$may = ['from' => '2026-05-01', 'to' => '2026-05-31', 'group' => 'month', 'split' => 'none', 'who' => 'everyone', 'compare' => 'none', 'compareFrom' => '', 'compareTo' => ''];
$ch  = static fn (array $over = []): array => $over + $may;

if ($isPlantRun === false) {
    echo "A. Checking what was asked\n";
}
$c = R::choices(['year' => '2026', 'month' => '5'], '2026-12-22');
check('A01 the old address ?year=2026&month=5 is 1 to 31 May', [$c['choices']['from'], $c['choices']['to'], $c['problems']], ['2026-05-01', '2026-05-31', []]);
$c = R::choices(['year' => '2026', 'month' => '99'], '2026-12-22');
check('A02 month=99 is the whole year, with nothing to complain about', [$c['choices']['from'], $c['choices']['to'], $c['problems']], ['2026-01-01', '2026-12-31', []]);
$c = R::choices([], '2027-01-01');
check('A03 no dates is the whole of the organisation\'s "today" year', [$c['choices']['from'], $c['choices']['to']], ['2027-01-01', '2027-12-31']);
$c = R::choices(['from' => ['x'], 'to' => '2026-05-01'], '2026-12-22');
check('A04 from[]=x gives a message and this year', [count($c['problems']), $c['choices']['from']], [1, '2026-01-01']);
$c = R::choices(['from' => '2026-02-31', 'to' => '2026-03-01'], '2026-12-22');
check('A05 31 February gives a message and this year', [count($c['problems']), $c['choices']['from']], [1, '2026-01-01']);
$c = R::choices(['from' => '2026-05-10', 'to' => '2026-05-01'], '2026-12-22');
check('A06 a start after the end gives a message and this year', [count($c['problems']), $c['choices']['to']], [1, '2026-12-31']);
$c = R::choices(['from' => '2015-01-01', 'to' => '2026-01-01'], '2026-12-22');
check('A07 more than ten years is refused in words, never shortened', [$c['refused'], $c['choices']['from'], str_contains($c['problems'][0], 'longer than 10 years')], [true, '2026-01-01', true]);
$c = R::choices(['from' => '2016-01-01', 'to' => '2025-12-31'], '2026-12-22');
check('A08 exactly ten years is allowed', [$c['refused'], $c['choices']['from']], [false, '2016-01-01']);
$c = R::choices(['from' => '2022-01-01', 'to' => '2026-12-31', 'group' => 'week'], '2026-12-22');
check('A09 over 106 weeks grouped by week falls back to months with a message', [$c['refused'], $c['choices']['group']], [true, 'month']);
$c = R::choices(['from' => '2024-01-01', 'to' => '2025-12-31', 'group' => 'week'], '2026-12-22');
check('A10 exactly 105 weeks of weeks is allowed', [$c['refused'], $c['choices']['group']], [false, 'week']);
$c = R::choices(['group' => 'rainbow', 'split' => ['a'], 'who' => 'x', 'compare' => 'x'], '2026-12-22');
check('A11 unknown words give the usual choice and a message each', [$c['choices']['group'], $c['choices']['split'], $c['choices']['who'], $c['choices']['compare'], count($c['problems'])], ['month', 'none', 'everyone', 'none', 4]);
$c = R::choices(['from' => '2026-05-01', 'to' => '2026-05-31', 'compare' => 'previous'], '2026-12-22');
check('A12 the period before a whole month is the whole month before', [$c['choices']['compareFrom'], $c['choices']['compareTo']], ['2026-04-01', '2026-04-30']);
$c = R::choices(['from' => '2026-03-01', 'to' => '2026-03-31', 'compare' => 'previous'], '2026-12-22');
check('A13 March against February (28 days against 31)', [$c['choices']['compareFrom'], $c['choices']['compareTo']], ['2026-02-01', '2026-02-28']);
$c = R::choices(['from' => '2026-05-04', 'to' => '2026-05-10', 'compare' => 'previous'], '2026-12-22');
check('A14 a week against the week before', [$c['choices']['compareFrom'], $c['choices']['compareTo']], ['2026-04-27', '2026-05-03']);
$c = R::choices(['from' => '2028-02-29', 'to' => '2028-03-31', 'compare' => 'last-year'], '2028-12-22');
check('A15 29 February a year earlier is 28 February', [$c['choices']['compareFrom'], $c['choices']['compareTo']], ['2027-02-28', '2027-03-31']);
$c = R::choices(['from' => '2026-05-01', 'to' => '2026-05-31', 'compare' => 'custom', 'compareFrom' => '2025-01-01', 'compareTo' => '2025-01-31'], '2026-12-22');
check('A16 a second period of their own', [$c['choices']['compare'], $c['choices']['compareFrom']], ['custom', '2025-01-01']);
$c = R::choices(['from' => '2026-05-01', 'to' => '2026-05-31', 'compare' => 'custom', 'compareFrom' => 'nope', 'compareTo' => '2025-01-31'], '2026-12-22');
check('A17 a bad second period is not shown, with a message', [$c['choices']['compare'], count($c['problems'])], ['none', 1]);
$c = R::choices(['from' => '2026-12-29', 'to' => '2027-01-04', 'group' => 'week'], '2026-12-22');
check('A18 a week that began in December and ends in January is one bar', [count(R::figures($db, $siteA, $c['choices'])['main']['series'])], [2]);
check('A19 today for an organisation in Auckland is a real day', R::isRealDay(R::todayFor(new DateTimeZone('Pacific/Auckland'))), true);
check('A20 a day is moved by whole days with no 23-hour or 25-hour day', [R::addDays('2026-03-28', 1), R::addDays('2026-03-29', 1), R::addDays('2026-10-25', 1), R::addDays('2026-03-01', -1)], ['2026-03-29', '2026-03-30', '2026-10-26', '2026-02-28']);
check('A21 a week starts on a Monday', [R::mondayOf('2026-03-29'), R::mondayOf('2026-03-30'), R::mondayOf('2026-05-04')], ['2026-03-23', '2026-03-30', '2026-05-04']);
check('A22 percent of nothing is "no earlier figure"', [R::change(5, 0)['percent'], R::change(5, 0)['note'], R::change(150, 100)['percent'], R::change(50, 100)['percent']], [null, 'no earlier figure', 50.0, -50.0]);

if ($isPlantRun === false) {
    echo "\nB. Nothing is counted twice, and the rows add up\n";
}
$fig  = R::figures($db, $siteA, $ch());
$main = $fig['main'];
// A plain query written here, a different way from the class: lines joined to sessions.
$plain = (int) one($db, "SELECT COALESCE(SUM(c.headcount),0) FROM tblAttendanceCounts c INNER JOIN tblAttendanceSessions s ON s.sessionID = c.sessionID WHERE s.siteID = {$siteA} AND s.isDeleted = 0 AND s.sessionDate >= '2026-05-01' AND s.sessionDate <= '2026-05-31'");
$plainRecords = (int) one($db, "SELECT COUNT(*) FROM tblAttendanceSessions s WHERE s.siteID = {$siteA} AND s.isDeleted = 0 AND s.sessionDate >= '2026-05-01' AND s.sessionDate <= '2026-05-31'");
$plainDates = (int) one($db, "SELECT COUNT(DISTINCT sessionDate) FROM tblAttendanceSessions s WHERE s.siteID = {$siteA} AND s.isDeleted = 0 AND s.sessionDate >= '2026-05-01' AND s.sessionDate <= '2026-05-31'");
check('B01 the plain query gives the figures worked out by hand (246, 11 records, 5 dates)', [$plain, $plainRecords, $plainDates], [246, 11, 5]);
check('B02 the report\'s totals agree with the plain query', [$main['totals']['headcount'], $main['totals']['records'], $main['totals']['dates']], [246, 11, 5]);
check('B03 averages: 246 over 11 records and over 5 dates', [$main['totals']['averagePerRecord'], $main['totals']['averagePerDate']], [22.4, 49.2]);
$ssRow = treeRow($main, $ss);
check('B04 Sabbath School: ONE record with ten lines is counted once (3 records, 2 dates, 41 people)', [$ssRow['total']['records'], $ssRow['total']['dates'], $ssRow['total']['headcount']], [3, 2, 41]);
$pr = treeRow($main, $primary);
$yr = treeRow($main, $youth);
$y2 = treeRow($main, $youth2);
check('B05 Primary: 2 records, 22 people', [$pr['total']['records'], $pr['total']['headcount']], [2, 22]);
check('B06 Youth with Youth Two under it: 2 records (not 3), 12 people', [$yr['total']['records'], $yr['total']['headcount']], [2, 12]);
check('B07 Youth Two, three levels down: 2 records, 7 people', [$y2['total']['records'], $y2['total']['headcount'], $y2['level']], [2, 7, 2]);
$ssDirect = treeRow($main, $ss, 'direct');
$yDirect  = treeRow($main, $youth, 'direct');
check('B08 "Sabbath School, not by class" holds the line with no class (1 record, 7 people)', [$ssDirect['label'], $ssDirect['total']['records'], $ssDirect['total']['headcount']], ['Sabbath School, not by class', 1, 7]);
check('B09 Youth has its own "not by class" row too (1 record, 5 people)', [$yDirect['total']['records'], $yDirect['total']['headcount']], [1, 5]);
check('B10 Primary has no "not by class" row (it has no children)', treeRow($main, $primary, 'direct'), null);
check('B11 every parent equals its rows below plus "not by class" (headcount)',
    [$ssRow['total']['headcount'] === $pr['total']['headcount'] + $yr['total']['headcount'] + $ssDirect['total']['headcount'],
     $yr['total']['headcount'] === $y2['total']['headcount'] + $yDirect['total']['headcount']], [true, true]);
$wr = treeRow($main, $worship);
check('B12 Worship: 4 records (one with no lines), 195 people, 4 dates', [$wr['total']['records'], $wr['total']['headcount'], $wr['total']['dates']], [4, 195, 4]);
$top = 0;
foreach ($main['tree'] as $r) {
    if ($r['level'] === 0 && $r['kind'] === 'type') {
        $top += $r['total']['headcount'];
    }
}
check('B13 the top rows add up to the plain total, and the self-check says so', [$top, $main['selfCheck']['ok']], [246, true]);
check('B14 a deleted record and another organisation\'s record are not in any figure', [json_encode($main) !== false && str_contains((string) json_encode($main), '999'), str_contains((string) json_encode($main), '500')], [false, false]);
check('B15 a switched-off type with figures is shown', treeRow($main, $old)['total']['headcount'], 6);
check('B16 a type whose parent is another organisation\'s is shown at the top level, not dropped', [treeRow($main, $orphan)['level'], treeRow($main, $orphan)['total']['headcount']], [0, 2]);
check('B17 two types in a loop are both shown at the top level', [treeRow($main, $loopX)['level'], treeRow($main, $loopY)['level']], [0, 0]);
$order = array_values(array_map(static fn (array $r): int => $r['nodeID'], array_filter($main['tree'], static fn (array $r): bool => $r['kind'] === 'type')));
check('B18b the order is exactly this', $order, [$ss, $primary, $youth, $youth2, $worship, $old, $orphan, $loopX, $loopY]);
check('B19 the types recorded both ways are named', $main['bothWays'], ['Sabbath School']);
check('B20 "Total" is explained under the headcount groups', str_contains($main['groupNote'], '"Total" means the record had no breakdown'), true);
$groupMap = [];
foreach ($main['groups'] as $g) {
    $groupMap[$g['label']] = $g['headcount'];
}
check('B21 headcount groups add up to the total', array_sum($groupMap), 246);
check('B22 no note is anywhere in the figures', str_contains((string) json_encode($fig), 'SECRETNOTE'), false);

$none = R::figures($db, $siteA, $ch(['from' => '2030-01-01', 'to' => '2030-01-31']))['main'];
check('B23 a range with nothing in it: zeros, no rows, no averages, still a bar', [$none['totals']['headcount'], count($none['tree']), $none['totals']['averagePerRecord'], count($none['series']), $none['selfCheck']['ok']], [0, 0, null, 1, true]);

$bFig = R::figures($db, $siteB, $ch())['main'];
check('B24 another organisation sees only its own types and figures', [$bFig['totals']['headcount'], count($bFig['tree']), $bFig['tree'][0]['label']], [500, 1, 'Other Worship']);
check('B25 and none of ours is in its tree', in_array('Sabbath School', array_column($bFig['tree'], 'label'), true), false);

if ($isPlantRun === false) {
    echo "\nC. Bars, splits, who, comparison\n";
}
$week = R::figures($db, $siteA, $ch(['group' => 'week']))['main'];
check('C01 five weeks, Monday to Sunday, named by their Monday', [count($week['series']), $week['series'][0]['key'], $week['series'][0]['label'], $week['series'][4]['key']], [5, '2026-04-27', 'Week of 27 Apr 2026', '2026-05-25']);
check('C02 the first week is cut by the range and says so; the last is whole', [$week['series'][0]['partial'], $week['series'][4]['partial']], [true, false]);
check('C03 each bar by hand: 125, 106, 9, 6, 0 people', array_column($week['series'], 'headcount'), [125, 106, 9, 6, 0]);
check('C04 each bar by hand: records 2, 4, 3, 2, 0', array_column($week['series'], 'records'), [2, 4, 3, 2, 0]);
check('C05 the bars add up to the total and so do their records', [array_sum(array_column($week['series'], 'headcount')), array_sum(array_column($week['series'], 'records'))], [246, 11]);
$monthly = R::figures($db, $siteA, $ch())['main'];
check('C06 one whole month is one bar that is not partial', [count($monthly['series']), $monthly['series'][0]['label'], $monthly['series'][0]['partial'], $monthly['series'][0]['headcount']], [1, 'May 2026', false, 246]);
$part = R::figures($db, $siteA, $ch(['from' => '2026-04-15', 'to' => '2026-06-15']))['main'];
check('C07 a range that starts and ends mid-month has part months at both ends', [count($part['series']), $part['series'][0]['partial'], $part['series'][1]['partial'], $part['series'][2]['partial']], [3, true, false, true]);
check('C08 and says so in words', count(array_filter($part['warnings'], static fn (string $w): bool => str_contains($w, 'only part'))), 1);
$dst = R::figures($db, $siteA, $ch(['from' => '2026-03-01', 'to' => '2026-04-30', 'group' => 'week']))['main'];
$keys = array_column($dst['series'], 'key');
$gaps = [];
for ($i = 1; $i < count($keys); $i++) {
    $gaps[] = (int) ((strtotime($keys[$i] . ' UTC') - strtotime($keys[$i - 1] . ' UTC')) / 86400);
}
check('C09 across the clock change there are ten Monday bars, each 7 days after the last', [count($keys), array_unique($gaps)], [10, [7]]);
$byKey = array_column($dst['series'], 'headcount', 'key');
check('C10 Saturday 28 and Sunday 29 March are one week, Monday 30 the next', [$byKey['2026-03-23'], $byKey['2026-03-30']], [33, 44]);
$yearBars = R::figures($db, $siteA, $ch(['from' => '2025-01-01', 'to' => '2026-12-31', 'group' => 'year']))['main'];
check('C11 grouped by year: one bar a year', [array_column($yearBars['series'], 'label'), array_sum(array_column($yearBars['series'], 'headcount'))], [['2025', '2026'], 11 + 22 + 44 + 40 + 7 + 246 + 50]);
$typeGroup = R::figures($db, $siteA, $ch(['group' => 'type']))['main'];
check('C12 grouped by type there are no time bars but the tree is there', [count($typeGroup['series']), count($typeGroup['tree']) > 0], [0, true]);

$cls = R::figures($db, $siteA, $ch(['split' => 'class']))['main'];
$partsC = array_column($cls['parts'], 'headcount', 'key');
check('C13 split by class: each line in exactly one class, and the parts add up', [$partsC["class:{$primary}"], $partsC["class:{$youth}"], $partsC["class:{$youth2}"], $partsC['class:none'], array_sum($partsC)], [22, 5, 7, 212, 246]);
check('C14 split by class: "Not by class" comes last', end($cls['parts'])['key'], 'class:none');
$age = R::figures($db, $siteA, $ch(['split' => 'age']))['main'];
$partsA = array_column($age['parts'], 'headcount', 'key');
check('C15 split by age group: Youth Two takes its parent\'s group; the rest have none', [$partsA['age:children'], $partsA['age:youth'], $partsA['age:none'], array_sum($partsA)], [22, 12, 212, 246]);
$typ = R::figures($db, $siteA, $ch(['split' => 'type']))['main'];
$partsT = array_column($typ['parts'], 'headcount', 'key');
check('C16 split by service type: top-level types, adding up', [$partsT["type:{$ss}"], $partsT["type:{$worship}"], array_sum($partsT)], [41, 195, 246]);
$wk = R::figures($db, $siteA, $ch(['group' => 'week', 'split' => 'class']))['main'];
$sumParts = 0;
foreach ($wk['series'] as $b) {
    $sumParts += array_sum($b['parts']);
}
check('C17 each bar\'s parts add up to its headcount, and all bars to the total', [$sumParts, $wk['series'][0]['parts']["class:{$primary}"]], [246, 10]);
$nh = R::figures($db, $siteA, $ch(['who' => 'no-helpers']))['main'];
check('C18 "without teachers and parents" leaves the teacher\'s line out, keeps the record', [$nh['totals']['headcount'], $nh['totals']['records'], treeRow($nh, $youth2)['total']['headcount'], treeRow($nh, $youth2)['total']['records']], [245, 11, 6, 2]);
check('C19 and its self-check still holds', $nh['selfCheck']['ok'], true);

$cmp = R::figures($db, $siteA, $ch(['group' => 'week', 'compare' => 'previous', 'compareFrom' => '2026-04-01', 'compareTo' => '2026-04-30']));
check('C20 the second period is worked out the same way (April: 47 people, two records)', [$cmp['compare']['totals']['headcount'], $cmp['compare']['totals']['records']], [47, 2]);
check('C21 the totals change: 246 against 47, +199, +423.4%', [$cmp['comparison']['totals']['headcount']['change'], $cmp['comparison']['totals']['headcount']['percent']], [199, 423.4]);
check('C22 bars line up by position, both labels kept', [$cmp['comparison']['bars'][0]['mainLabel'], $cmp['comparison']['bars'][0]['compareLabel']], ['Week of 27 Apr 2026', 'Week of 30 Mar 2026']);
check('C23 31 days against 30 is said in words', str_contains($cmp['comparison']['lengthNote'], '31 days and 30 days'), true);
$cmp0 = R::figures($db, $siteA, $ch(['compare' => 'last-year', 'compareFrom' => '2025-05-01', 'compareTo' => '2025-05-31']));
check('C24 an earlier figure of 0 reads "no earlier figure", not a percentage', [$cmp0['comparison']['totals']['headcount']['percent'], $cmp0['comparison']['totals']['headcount']['note']], [null, 'no earlier figure']);
check('C25 a type that only exists in the earlier period is still listed in the comparison', in_array('Archive', array_column(array_filter($cmp['comparison']['tree'], static fn (array $r): bool => $r['headcount'] === 0), 'label'), true), true);

{
    echo "\nD. The class itself\n";
    $src = (string) file_get_contents($reportFile);
    check('D01 the word notes is in no SQL of the figures class', preg_match('/`notes`|\.`?notes`?\b|\bnotes\s*,/i', preg_replace('#/\*.*?\*/#s', '', $src) ?? '') === 1, false);
    $code = preg_replace('#/\*.*?\*/#s', '', $src) ?? '';
    check('D02 it never calls listingEvent() and never reads $_GET', [str_contains($code, 'listingEvent('), str_contains($code, '$_GET')], [false, false]);
}

if ($isPlantRun === false) {
    echo "\nE. Formats\n";
}
$list = F::listFor($db, $siteA);
$builtKeys = array_column(array_filter($list, static fn (array $f): bool => $f['kind'] === 'built-in'), 'key');
check('E01 the ready-made formats: the six, the headcount list, and "as on screen"', $builtKeys, ['monthly-summary', 'year-at-a-glance', 'several-years', 'by-service-type', 'by-class-and-age-group', 'two-periods', 'headcount-list', 'as-screen']);
$active = array_column($list, 'isActive', 'key');
check('E02 "As on screen" starts switched off, the rest on', [$active['as-screen'], $active['monthly-summary'], $active['headcount-list']], [false, true, true]);
$allValid = true;
foreach (F::builtIn() as $key => $b) {
    $v = F::validate($b['definition']);
    if (count($v['problems']) > 0 || $v['definition'] != $b['definition']) {
        $allValid = false;
        echo "      built-in {$key} is not valid or not in its clean form: " . json_encode($v['problems']) . "\n";
    }
}
check('E03 every ready-made format is valid and already in its clean form', $allValid, true);
check('E04 "as on screen" asked for by key while off is refused (null)', F::find($db, $siteA, 'as-screen'), null);
check('E05 switched on, it is found', [F::setBuiltInActive($db, $siteA, $userId, 'as-screen', true), F::find($db, $siteA, 'as-screen')['name'] ?? ''], [true, 'As on screen']);
check('E06 switching a ready-made one off and on again leaves ONE row for it', [F::setBuiltInActive($db, $siteA, $userId, 'as-screen', false), F::setBuiltInActive($db, $siteA, $userId, 'as-screen', true), (int) one($db, "SELECT COUNT(*) FROM tblAttendanceReportFormats WHERE siteID = {$siteA} AND builtInKey = 'as-screen'")], [true, true, 1]);
check('E07 a made-up ready-made key is refused', F::setBuiltInActive($db, $siteA, $userId, 'made-up', true), false);
check('E08 another organisation\'s switch is its own', F::find($db, $siteB, 'as-screen'), null);

$good = F::builtIn()['monthly-summary']['definition'];
$v = F::validate($good);
check('E09 a good design has no problems', $v['problems'], []);
$bad = $good;
$bad['sections'][0]['type'] = 'made-up';
check('E10 a made-up section word is refused', count(F::validate($bad)['problems']) >= 1, true);
$bad = $good;
$bad['paper'] = 'A0';
check('E11 a paper that is not offered is refused', count(F::validate($bad)['problems']) >= 1, true);
$bad = $good;
$bad['sections'] = array_fill(0, 13, $good['sections'][0]);
check('E12 more than twelve sections is refused', count(F::validate($bad)['problems']) >= 1, true);
$bad = $good;
$bad['intro'] = str_repeat('x', 501);
check('E13 an introduction over 500 letters is refused', count(F::validate($bad)['problems']) >= 1, true);
$weird = $good;
$weird['extra'] = 'SELECT 1';
$weird['sections'][0]['sql'] = 'DROP TABLE x';
check('E14 an unknown key is dropped and never carried', array_key_exists('extra', F::validate($weird)['definition']) || array_key_exists('sql', F::validate($weird)['definition']['sections'][0]), false);
check('E15 something that is not a design at all is refused', count(F::validate('hello')['problems']), 1);

$r1 = F::saveOwn($db, $siteA, $userId, 0, 0, 'Our report', $good);
check('E16 a new format is saved as version 1', [$r1['ok'], $r1['versionNo']], [true, 1]);
$fid = $r1['formatID'];
$own = F::findOwn($db, $siteA, $fid);
check('E17 and read back unchanged', [$own['name'], $own['versionNo'], $own['definition'] == $good, $own['readable']], ['Our report', 1, true, true]);
$good2 = $good;
$good2['title'] = 'Changed title';
$r2 = F::saveOwn($db, $siteA, $userId, $fid, 1, 'Our report 2', $good2);
check('E18 saving with the version the form was opened with makes version 2 and files version 1', [$r2['ok'], $r2['versionNo'], count(F::versions($db, $siteA, $fid))], [true, 2, 1]);
$r2b = F::saveOwn($db, $siteA, $userId, $fid, 1, 'Second person', $good);
check('E19 a second person saving with the OLD version is refused, and nothing is changed', [$r2b['ok'], $r2b['error'], F::findOwn($db, $siteA, $fid)['name']], [false, 'conflict', 'Our report 2']);
$rOther = F::saveOwn($db, $siteB, $userId, $fid, 2, 'Stolen', $good);
check('E20 another organisation cannot change it (not found), and cannot read it', [$rOther['error'], F::findOwn($db, $siteB, $fid), F::find($db, $siteB, (string) $fid)], ['not-found', null, null]);
check('E21 nor see its versions, use one again or delete it', [F::versions($db, $siteB, $fid), F::useVersionAgain($db, $siteB, $userId, $fid, 2, 1)['error'], F::deleteOwn($db, $siteB, $fid)], [[], 'not-found', false]);
$r3 = F::useVersionAgain($db, $siteA, $userId, $fid, 2, 1);
check('E22 an old version used again is saved as the newest', [$r3['ok'], $r3['versionNo'], F::findOwn($db, $siteA, $fid)['name'], F::findOwn($db, $siteA, $fid)['definition']['title']], [true, 3, 'Our report', $good['title']]);
check('E23 a bad design is refused and nothing is filed', [F::saveOwn($db, $siteA, $userId, $fid, 3, 'x', $bad)['error'], F::findOwn($db, $siteA, $fid)['versionNo']], ['invalid', 3]);
check('E24 a nameless format is refused', F::saveOwn($db, $siteA, $userId, $fid, 3, '   ', $good)['error'], 'name');
$last = 3;
for ($i = 0; $i < 22; $i++) {
    $rr = F::saveOwn($db, $siteA, $userId, $fid, $last, 'Our report', $good);
    $last = $rr['versionNo'];
}
$vers = F::versions($db, $siteA, $fid);
check('E25 only the last 20 earlier versions are kept, the newest first', [count($vers), $vers[0]['versionNo'], $vers[19]['versionNo'], $last], [20, $last - 1, $last - 20, 25]);
check('E26 switching an own format off hides it from use, but not from editing', [F::setOwnActive($db, $siteA, $userId, $fid, false), F::find($db, $siteA, (string) $fid), F::findOwn($db, $siteA, $fid)['isActive']], [true, null, false]);
// the 51st
$made = 1;
$refusedAt51 = false;
for ($i = 0; $i < 60; $i++) {
    $rr = F::saveOwn($db, $siteA, $userId, 0, 0, "Extra {$i}", $good);
    if ($rr['ok'] === false) {
        $refusedAt51 = true;
        check('E27 the 51st format of its own is refused in words', [$rr['error'], $made], ['too-many', 50]);
        break;
    }
    $made++;
}
if ($refusedAt51 === false) {
    check('E27 the 51st format of its own is refused in words', 'never refused', 'too-many');
}
check('E28 a stored design that can no longer be read is listed as unreadable and breaks nothing',
    (function () use ($db, $siteA, $fid): array {
        $db->query("UPDATE tblAttendanceReportFormats SET definition = '{\"title\":\"\",\"sections\":[{\"type\":\"nope\"}]}' WHERE formatID = {$fid}");
        $items = F::listFor($db, $siteA);
        foreach ($items as $f) {
            if ($f['formatID'] === $fid) {
                return [$f['readable'], F::find($db, $siteA, (string) $fid), count($items) > 8];
            }
        }
        return [null, null, false];
    })(), [false, null, true]);
check('E29 deleting a format deletes its versions', [F::deleteOwn($db, $siteA, $fid), (int) one($db, "SELECT COUNT(*) FROM tblAttendanceReportFormatVersions WHERE formatID = {$fid}")], [true, 0]);
check('E30 the saved shape\'s schema file names exactly the keys the class knows', (function (): array {
    $schema = json_decode((string) file_get_contents(F::schemaFile()), true);
    $top  = array_keys($schema['properties']);
    $sec  = array_keys($schema['properties']['sections']['items']['properties']);
    sort($top);
    $a = F::FORMAT_KEYS;
    sort($a);
    $b = F::SECTION_KEYS;
    sort($b);
    sort($sec);
    $lists = [
        $schema['properties']['paper']['enum'] === F::PAPERS, $schema['properties']['orientation']['enum'] === F::ORIENTATIONS,
        $schema['properties']['dates']['enum'] === F::DATES, $schema['properties']['sections']['items']['properties']['type']['enum'] === F::SECTION_TYPES,
        $schema['properties']['sections']['items']['properties']['chart']['enum'] === F::CHARTS,
        $schema['properties']['sections']['items']['properties']['group']['enum'] === F::GROUPS,
        $schema['properties']['sections']['items']['properties']['split']['enum'] === F::SPLITS,
        $schema['properties']['sections']['items']['properties']['compare']['enum'] === F::COMPARES,
        $schema['properties']['sections']['maxItems'] === F::MAX_SECTIONS,
    ];
    return [$top === $a, $sec === $b, $lists === array_fill(0, 9, true)];
})(), [true, true, true]);
check('E31 every property in the schema file has a description', (function (): bool {
    $schema = json_decode((string) file_get_contents(F::schemaFile()), true);
    $walk = static function (array $node) use (&$walk): bool {
        foreach ($node['properties'] ?? [] as $p) {
            if (isset($p['description']) === false || $walk($p) === false) {
                return false;
            }
        }
        if (isset($node['items']) === true && $walk($node['items']) === false) {
            return false;
        }
        return true;
    };
    return $walk($schema);
})(), true);
check('E32 the two tables carry only updatedByID as a link to a person', (function () use ($db): array {
    $r = [];
    foreach (['tblAttendanceReportFormats', 'tblAttendanceReportFormatVersions'] as $t) {
        $q = $db->query("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$t}' AND REFERENCED_TABLE_NAME = 'tblUsers'");
        $r[$t] = array_column($q->fetch_all(MYSQLI_ASSOC), 'COLUMN_NAME');
    }
    return $r;
})(), ['tblAttendanceReportFormats' => ['updatedByID'], 'tblAttendanceReportFormatVersions' => ['updatedByID']]);
check('E33 deleting the person who last saved a format keeps the format and empties the name', (function () use ($db, $siteA, $userId, $good): array {
    $db->query("INSERT INTO tblUsers (emailAddress) VALUES ('rep2-{$siteA}@example.invalid')");
    $u = (int) $db->insert_id;
    $r = F::saveOwn($db, $siteA, $u, 0, 0, 'Erase me', $good);
    $db->query("DELETE FROM tblUsers WHERE userID = {$u}");
    $by = one($db, "SELECT updatedByID FROM tblAttendanceReportFormats WHERE formatID = {$r['formatID']}");
    $n  = one($db, "SELECT COUNT(*) FROM tblAttendanceReportFormats WHERE formatID = {$r['formatID']}");
    return [$by, (int) $n];
})(), [null, 1]);

if ($isPlantRun === false) {
    echo "\nF. The migration and the install script agree\n";
    $routes = [];
    $q = $db->query("SELECT routeKey, targetFile, isProtected FROM tblRoutes WHERE routeKey IN ('attendance/report/pdf','attendance/report/csv','attendance/report/formats','attendance/report/formats/save','help/attendance') ORDER BY routeKey");
    foreach ($q->fetch_all(MYSQLI_ASSOC) as $r) {
        $routes[$r['routeKey']] = [$r['targetFile'], (int) $r['isProtected']];
    }
    check('F01 the five addresses are seeded, the four report ones behind sign-in', $routes, [
        'attendance/report/csv' => ['attendance/report/csv.php', 1], 'attendance/report/formats' => ['attendance/report/formats.php', 1],
        'attendance/report/formats/save' => ['attendance/report/formats-save.php', 1], 'attendance/report/pdf' => ['attendance/report/pdf.php', 1],
        'help/attendance' => ['help/attendance.php', 0],
    ]);
    check('F02 the migration is marked in the install script\'s own record', (int) one($db, "SELECT COUNT(*) FROM tblMigrations WHERE filename = '510_attendance_report_formats.sql'"), 1);
    // The migration replays as a no-op on a database that already has everything.
    $sql = (string) file_get_contents($repo . '/web/_sql/510_attendance_report_formats.sql');
    $before = (int) one($db, 'SELECT COUNT(*) FROM tblRoutes');
    $ok = true;
    try {
        $db->multi_query($sql);
        do {
            if ($res = $db->store_result()) {
                $res->free();
            }
        } while ($db->more_results() && $db->next_result());
    } catch (Throwable $e) {
        $ok = false;
    }
    check('F03 running the migration again changes nothing and does not fail', [$ok, (int) one($db, 'SELECT COUNT(*) FROM tblRoutes') - $before], [true, 0]);
    $key = $db->query("SELECT NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceReportFormats' AND INDEX_NAME = 'uq_attfmt_builtin' AND SEQ_IN_INDEX = 1")->fetch_row();
    check('F04 one ready-made format has at most one row for an organisation (the unique key), while own formats are not limited by it', [(int) ($key[0] ?? -1), (function () use ($db, $siteB, $good): bool {
        $a = F::saveOwn($db, $siteB, 0, 0, 0, 'One', $good);
        $b = F::saveOwn($db, $siteB, 0, 0, 0, 'Two', $good);
        return $a['ok'] && $b['ok'];
    })()], [0, true]);
}

// ── P. Planted faults ───────────────────────────────────────────────────────
if ($isPlantRun === false) {
    echo "\nP. Each guard broken on purpose, the named check must go red\n";
    $reportSrc  = (string) file_get_contents($reportFile);
    $formatsSrc = (string) file_get_contents($formatsFile);
    $plants = [
        // [file, what, find, replace, expected failing check]
        ['report', 'add up the rows below instead of counting different sessions', "\$t['s'] += \$c['s'];", "\$t['s'] = array_merge(array_values(\$t['s']), array_values(\$c['s']));", 'B04'],
        ['report', 'count a parent\'s headcount twice', "\$t['h'] += \$c['h'];", "\$t['h'] += \$c['h'] * 2;", 'B04'],
        ['report', 'drop a type with a missing parent', "if (\$p === null || isset(\$rows[\$p]) === false || \$p === \$id) {\n                \$effective[\$id] = null;\n                continue;\n            }", "if (\$p === null || isset(\$rows[\$p]) === false || \$p === \$id) {\n                unset(\$rows[\$id]);\n                continue;\n            }", 'B16'],
        ['report', 'drop the organisation test from the read', "WHERE s.`siteID` = ? AND s.`isDeleted` = 0", "WHERE s.`siteID` >= ? AND s.`isDeleted` = 0", 'B14'],
        ['report', 'include deleted records', "AND s.`isDeleted` = 0 AND s.`sessionDate` >= ?", "AND s.`sessionDate` >= ?", 'B02'],
        ['report', 'read the notes', "s.`serviceTypeID`, c.`countID`", "s.`serviceTypeID`, s.`notes`, c.`countID`", 'D01'],
        ['report', 'a week that starts on Sunday', "\$n = (int) self::utc(\$day)->format('N');", "\$n = (int) self::utc(\$day)->format('w') + 1;", 'A21'],
        ['report', 'shorten a too-long range silently', "\$refused     = true;\n        }\n\n        // ── the words ──", "\$refused     = false;\n        }\n\n        // ── the words ──", 'A07'],
        ['report', 'moving back a day goes the wrong way', "\$sign = \$days < 0 ? '-' : '+';", "\$sign = '+';", 'A20'],
        ['report', 'a percentage of nothing', "if (\$earlier === 0) {\n            return ['change' => \$diff, 'percent' => null, 'note' => 'no earlier figure'];\n        }", "if (\$earlier === 0) {\n            return ['change' => \$diff, 'percent' => 100.0, 'note' => ''];\n        }", 'A22'],
        ['report', 'split by class puts a class line in none', "return isset(\$types[\$node]) === true && \$types[\$node]['parent'] !== null ? 'class:' . \$node : 'class:none';", "return 'class:none';", 'C13'],
        ['report', 'skip the "who" filter', "\$skip = \$who === 'no-helpers' && (\$ln['who'] === 'leaders' || \$ln['who'] === 'helpers');", "\$skip = false;", 'C18'],
        ['formats', 'save without checking the version', "if ((int) \$cur['versionNo'] !== \$expectedVersion) {", "if (false) {", 'E19'],
        ['formats', 'another organisation\'s format can be changed', "WHERE `formatID` = ? AND `siteID` = ? AND `builtInKey` IS NULL FOR UPDATE", "WHERE `formatID` = ? AND `builtInKey` IS NULL FOR UPDATE", 'E20'],
        ['formats', 'keep every version for ever', "if (\$cut > 0) {", "if (false) {", 'E25'],
        ['formats', 'no limit on how many formats', "if (\$n >= self::MAX_FORMATS) {", "if (false) {", 'E27'],
        ['formats', 'a made-up section word is accepted', "in_array(\$type, self::SECTION_TYPES, true) === false", "false", 'E10'],
        ['formats', 'a switched-off format can be used', "return (\$f['readable'] === true && \$f['isActive'] === true) ? \$f : null;", "return \$f['readable'] === true ? \$f : null;", 'E04'],
    ];
    $dir = sys_get_temp_dir() . '/attreport-plants-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700);
    foreach ($plants as $i => [$which, $what, $find, $replace, $expect]) {
        $src = $which === 'report' ? $reportSrc : $formatsSrc;
        if (substr_count($src, $find) !== 1) {
            check('P' . ($i + 1) . " the plant for {$what} applies exactly once", substr_count($src, $find), 1);
            continue;
        }
        $file = $dir . "/plant{$i}.php";
        file_put_contents($file, str_replace($find, $replace, $src));
        $env = array_merge(getenv(), [
            $which === 'report' ? 'ATTREPORT_FILE' : 'ATTFORMATS_FILE' => $file,
            'ATTREPORT_PLANT_RUN' => '1', 'SELFTEST_DB_NAME' => $dbName,
        ]);
        $pp = proc_open([PHP_BINARY, __FILE__], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($pp);
        check('P' . ($i + 1) . " planted: {$what} turns {$expect} red", preg_match('/✗ ' . preg_quote($expect, '/') . ' /', $out) === 1, true);
    }
    array_map('unlink', glob($dir . '/*.php') ?: []);
    @rmdir($dir);
}

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
