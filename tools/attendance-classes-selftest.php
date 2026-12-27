<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/attendance-classes-selftest.php
 *
 * Classes inside an attendance service type (D-295, package B-1 "data and
 * rules"): migration 509, Portal\Core\AttendanceClasses, the Adventist class
 * defaults, and the three places that look a count line up by its text.
 *
 * WHY: a class line must always land in exactly one class, one organisation can
 * never name another's class, the migration must change no existing figure, and
 * a group or check-in called "Primary" must never overwrite a Primary class line.
 *
 * HOW: the class is driven directly against a REAL database (it needs no web
 * server: B-1 changes no page). Migration 509 is run, twice, on a scratch copy
 * built from the install script with the new parts taken off and old-shape
 * records put in, and the result is compared with a fresh install.
 * Then each guard is broken on purpose in a scratch copy of the class and the
 * named check is required to go red (section P).
 *
 * WHAT IT CANNOT DO: one connection, so two administrators adding the defaults
 * at the very same moment are not tested (the organisation row lock is read, not
 * driven). SmallGroups::pushHeadcountToAttendance() needs the whole portal
 * started, so its look-up is checked by reading the source (section I), not by
 * running it; the check-in look-up IS run.
 *
 * Usage: SELFTEST_DB_NAME=selftest_attclasses [SELFTEST_DB_HOST/USER/PASS/PORT] \
 *        php tools/attendance-classes-selftest.php
 * The database must already hold web/_sql/full_schema.sql. Scratch databases
 * named <SELFTEST_DB_NAME>_old are made and dropped by the run. Refuses rather
 * than skipping when anything is missing.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$repo = dirname(__DIR__);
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

// ── What it needs ────────────────────────────────────────────────────────────
$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes rows");
}
$dbHost = getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1';
$dbUser = getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root';
$dbPass = getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '';
$dbPort = getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306;
$oldName = $dbName . '_old';
foreach (['proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this test needs {$needed}(), which this PHP does not have");
    }
}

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

// The class under test. A planted run points ATTCLASSES_FILE at a broken copy.
$classFile = getenv('ATTCLASSES_FILE') !== false && getenv('ATTCLASSES_FILE') !== '' ? (string) getenv('ATTCLASSES_FILE') : $repo . '/web/_core/AttendanceClasses.php';
if (is_file($classFile) === false) {
    refuse("no class file at {$classFile}");
}
$isPlantRun = getenv('ATTCLASSES_PLANT_RUN') === '1';
require_once $classFile;
require_once $repo . '/web/_core/AnonymousCheckins.php';

use Portal\Core\AnonymousCheckins;
use Portal\Core\AttendanceClasses as AC;

/** Run a SQL file through the mysql client against one database. */
function runSqlFile(string $file, string $database): void
{
    global $dbHost, $dbUser, $dbPass, $dbPort;
    $cmd = ['mysql', '--protocol=TCP', '-h', $dbHost, '-P', (string) $dbPort, '-u', $dbUser, $database];
    $env = array_merge(getenv(), ['MYSQL_PWD' => $dbPass]);
    $p = proc_open($cmd, [0 => ['file', $file, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (is_resource($p) === false) {
        refuse('could not start the mysql client');
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($p);
    if ($code !== 0) {
        refuse("mysql failed on {$file}: {$err}{$out}");
    }
}

function one(mysqli $db, string $sql): mixed
{
    $r = $db->query($sql)->fetch_row();
    return $r === null ? null : $r[0];
}

/** Add a service type and answer its id. */
function addType(mysqli $db, int $site, ?int $parent, string $name, string $slug, array $extra = []): int
{
    $stmt = $db->prepare(
        'INSERT INTO `tblAttendanceServiceTypes` (`siteID`,`parentID`,`typeName`,`typeSlug`,`isActive`,`ageGroup`,`splitWho`,`recordingMode`) VALUES (?,?,?,?,?,?,?,?)'
    );
    $active = (int) ($extra['active'] ?? 1);
    $age    = $extra['age'] ?? null;
    $split  = (int) ($extra['split'] ?? 0);
    $mode   = (string) ($extra['mode'] ?? 'per-class');
    $stmt->bind_param('iissisis', $site, $parent, $name, $slug, $active, $age, $split, $mode);
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}

function addSession(mysqli $db, int $site, int $type, string $date): int
{
    $stmt = $db->prepare('INSERT INTO `tblAttendanceSessions` (`siteID`,`serviceTypeID`,`sessionDate`) VALUES (?,?,?)');
    $stmt->bind_param('iis', $site, $type, $date);
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}

function addCount(mysqli $db, int $session, string $label, int $n, ?int $class = null, ?string $who = null): int
{
    $stmt = $db->prepare('INSERT INTO `tblAttendanceCounts` (`sessionID`,`groupLabel`,`headcount`,`classTypeID`,`who`) VALUES (?,?,?,?,?)');
    $stmt->bind_param('isiis', $session, $label, $n, $class, $who);
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
}

$tag    = bin2hex(random_bytes(3));
$siteA  = (int) one($db, 'SELECT MIN(siteID) FROM tblSites');
$db->query("INSERT INTO tblSites (siteName, siteKey, isActive) VALUES ('Other {$tag}', 'other-{$tag}', 1)");
$siteB  = (int) $db->insert_id;
$siteC  = 0; // a third, empty organisation for the defaults
$db->query("INSERT INTO tblSites (siteName, siteKey, isActive) VALUES ('Empty {$tag}', 'empty-{$tag}', 1)");
$siteC  = (int) $db->insert_id;
$cleanup = static function () use ($db, $oldName, $siteA, $siteB, $siteC, $tag): void {
    // Runs on every way out (a fatal error in a planted run included), so a run
    // never leaves its rows behind. Everything written into the first
    // organisation carries this run's tag in its mark.
    $db->query("DELETE c FROM tblAttendanceCounts c WHERE c.classTypeID IN (SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE typeSlug LIKE '%-{$tag}') OR c.sessionID IN (SELECT sessionID FROM tblAttendanceSessions WHERE serviceTypeID IN (SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE typeSlug LIKE '%-{$tag}'))");
    $db->query("DELETE FROM tblAttendanceSessions WHERE siteID = {$siteA} AND serviceTypeID IN (SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE typeSlug LIKE '%-{$tag}')");
    $db->query("DELETE FROM tblEvents WHERE eventSlug = 'ev-{$tag}'");
    $db->query("UPDATE tblAttendanceServiceTypes SET parentID = NULL WHERE typeSlug LIKE '%-{$tag}'");
    $db->query("DELETE FROM tblAttendanceServiceTypes WHERE typeSlug LIKE '%-{$tag}'");
    foreach ([$siteB, $siteC] as $sid) {
        $db->query("DELETE c FROM tblAttendanceCounts c INNER JOIN tblAttendanceSessions s ON s.sessionID = c.sessionID WHERE s.siteID = {$sid}");
    }
    $db->query("DELETE FROM tblAttendanceSessions WHERE siteID IN ({$siteB}, {$siteC})");
    $db->query("UPDATE tblAttendanceServiceTypes SET parentID = NULL WHERE siteID IN ({$siteB}, {$siteC})");
    $db->query("DELETE FROM tblAttendanceServiceTypes WHERE siteID IN ({$siteB}, {$siteC})");
    $db->query("DELETE FROM tblSites WHERE siteID IN ({$siteB}, {$siteC})");
    $db->query("DROP DATABASE IF EXISTS `{$oldName}`");
};
register_shutdown_function($cleanup);

// Everything this run writes into the first organisation carries the tag, and is
// removed at the end by the tagged slugs.
$slugA = static fn (string $s): string => $s . '-' . $tag;

if ($isPlantRun === false) {
echo "A. The install script has the new shape\n";
}
$colInfo = static function (mysqli $d, string $table, string $col): ?array {
    $stmt = $d->prepare('SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->bind_param('ss', $table, $col);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r === null ? null : [(string) $r['COLUMN_TYPE'], (string) $r['IS_NULLABLE'], $r['COLUMN_DEFAULT'] === null ? null : trim((string) $r['COLUMN_DEFAULT'], "'")];
};
check('A01 recordingMode is per-class by default', $colInfo($db, 'tblAttendanceServiceTypes', 'recordingMode'), ["enum('per-class','one-session')", 'NO', 'per-class']);
check('A02 ageGroup is empty by default', $colInfo($db, 'tblAttendanceServiceTypes', 'ageGroup')[1] ?? null, 'YES');
check('A03 splitWho is off by default', $colInfo($db, 'tblAttendanceServiceTypes', 'splitWho')[2] ?? null, '0');
check('A04 classTypeID and who may be empty', [$colInfo($db, 'tblAttendanceCounts', 'classTypeID')[1] ?? null, $colInfo($db, 'tblAttendanceCounts', 'who')[1] ?? null], ['YES', 'YES']);
$fkRule = (string) one($db, "SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_att_count_class'");
check('A05 the class link is RESTRICT (a type with counted lines cannot be deleted)', $fkRule, 'RESTRICT');
check('A06 the migration is marked as run on a fresh install', (int) one($db, "SELECT COUNT(*) FROM tblMigrations WHERE filename = '509_attendance_classes.sql'"), 1);
check('A07 no unique key was put over the counts', (int) one($db, "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceCounts' AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'"), 0);
check('A08 a fresh install seeds no attendance types', (int) one($db, 'SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID NOT IN (' . $siteB . ',' . $siteC . ') AND typeSlug LIKE \'ss-%\''), 0);

// ── B. The upgrade ──────────────────────────────────────────────────────────
if ($isPlantRun === false) {
    echo "B. Migration 509 on an old-shape database, run twice\n";
    $db->query("DROP DATABASE IF EXISTS `{$oldName}`");
    $db->query("CREATE DATABASE `{$oldName}` CHARACTER SET utf8mb4");
    runSqlFile($repo . '/web/_sql/full_schema.sql', $oldName);
    $old = new mysqli($dbHost, $dbUser, $dbPass, $oldName, $dbPort);
    $old->set_charset('utf8mb4');
    // Take the new parts off and the mark away: the previous release's shape.
    $old->query('ALTER TABLE `tblAttendanceCounts` DROP FOREIGN KEY `fk_att_count_class`');
    $old->query('ALTER TABLE `tblAttendanceCounts` DROP KEY `idx_att_count_class`, DROP COLUMN `classTypeID`, DROP COLUMN `who`');
    $old->query('ALTER TABLE `tblAttendanceServiceTypes` DROP COLUMN `recordingMode`, DROP COLUMN `ageGroup`, DROP COLUMN `splitWho`');
    $old->query("DELETE FROM tblMigrations WHERE filename = '509_attendance_classes.sql'");
    $oldSite = (int) one($old, 'SELECT MIN(siteID) FROM tblSites');
    // Migration 009's types, as the pilot holds them, and records in the old shape.
    $ss = 0;
    $old->query("INSERT INTO tblAttendanceServiceTypes (siteID, typeName, typeSlug, sortOrder) VALUES ({$oldSite}, 'Sabbath School', 'sabbath-school', 1)");
    $ss = (int) $old->insert_id;
    $slugs = ['Babies' => 'ss-babies', 'Beginner' => 'ss-beginner', 'Kindergarten' => 'ss-kindergarten', 'Primary' => 'ss-primary', 'PowerPoints' => 'ss-powerpoints',
              'RealTime Faith' => 'ss-realtime-faith', 'Cornerstone Connections' => 'ss-cornerstone', 'Youth / Young Adult' => 'ss-youth', 'Adult' => 'ss-adult', 'Baptismal Class' => 'ss-baptismal'];
    $ids = [];
    foreach ($slugs as $n => $s) {
        $old->query("INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug) VALUES ({$oldSite}, {$ss}, '" . $old->real_escape_string($n) . "', '{$s}')");
        $ids[$s] = (int) $old->insert_id;
    }
    // A class whose age group an administrator will set BEFORE the migration, and one cleared AFTER.
    $n = 0;
    foreach ($ids as $s => $id) {
        $old->query("INSERT INTO tblAttendanceSessions (siteID, serviceTypeID, sessionDate) VALUES ({$oldSite}, {$id}, '2026-11-0" . (++$n % 9 + 1) . "')");
        $sid = (int) $old->insert_id;
        $old->query("INSERT INTO tblAttendanceCounts (sessionID, groupLabel, headcount) VALUES ({$sid}, 'Adults', {$n}), ({$sid}, 'Children', " . ($n * 10) . ')');
    }
    $fingerprint = static fn (mysqli $d): string => md5(json_encode([
        $d->query('SELECT sessionID, siteID, serviceTypeID, sessionDate, notes FROM tblAttendanceSessions ORDER BY sessionID')->fetch_all(),
        $d->query('SELECT countID, sessionID, groupLabel, headcount, sortOrder FROM tblAttendanceCounts ORDER BY countID')->fetch_all(),
        $d->query('SELECT serviceTypeID, siteID, parentID, typeName, typeSlug, shortCode, description, sortOrder, isActive FROM tblAttendanceServiceTypes ORDER BY serviceTypeID')->fetch_all(),
    ]));
    $before = $fingerprint($old);
    $migration = $repo . '/web/_sql/509_attendance_classes.sql';
    runSqlFile($migration, $oldName);
    check('B01 upgrading changed no session, count or type (every old figure is as it was)', $fingerprint($old), $before);
    check('B02 every type is still "a session per class"', (int) one($old, "SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE recordingMode <> 'per-class' OR splitWho <> 0"), 0);
    check('B03 no count line was given a class or a who', (int) one($old, 'SELECT COUNT(*) FROM tblAttendanceCounts WHERE classTypeID IS NOT NULL OR who IS NOT NULL'), 0);
    $ages = [];
    foreach ($old->query("SELECT typeSlug, ageGroup FROM tblAttendanceServiceTypes WHERE parentID = {$ss}")->fetch_all(MYSQLI_ASSOC) as $r) {
        $ages[$r['typeSlug']] = $r['ageGroup'];
    }
    check('B04 the seeded classes got their age groups', $ages, [
        'ss-babies' => 'children', 'ss-beginner' => 'children', 'ss-kindergarten' => 'children', 'ss-primary' => 'children', 'ss-powerpoints' => 'children',
        'ss-realtime-faith' => 'children', 'ss-cornerstone' => 'youth', 'ss-youth' => 'youth', 'ss-adult' => 'adult', 'ss-baptismal' => 'adult',
    ]);
    check('B05 Sabbath School itself has no age group', one($old, "SELECT ageGroup FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$ss}"), null);
    // An administrator clears one and changes another, then the script is replayed.
    $old->query("UPDATE tblAttendanceServiceTypes SET ageGroup = NULL WHERE typeSlug = 'ss-primary'");
    $old->query("UPDATE tblAttendanceServiceTypes SET ageGroup = 'adult' WHERE typeSlug = 'ss-babies'");
    runSqlFile($migration, $oldName);
    check('B06 a second run does not refill an age group an administrator cleared', one($old, "SELECT ageGroup FROM tblAttendanceServiceTypes WHERE typeSlug = 'ss-primary'"), null);
    check('B07 a second run does not overwrite one an administrator changed', one($old, "SELECT ageGroup FROM tblAttendanceServiceTypes WHERE typeSlug = 'ss-babies'"), 'adult');
    check('B08 the mark is written exactly once', (int) one($old, "SELECT COUNT(*) FROM tblMigrations WHERE filename = '509_attendance_classes.sql'"), 1);
    check('B09 the second run changed no count or session either', $fingerprint($old), $before);

    // The upgraded database must equal a fresh install in the two tables' shape.
    $shape = static function (mysqli $d): array {
        $out = [];
        foreach (['tblAttendanceServiceTypes', 'tblAttendanceCounts'] as $t) {
            $out[$t]['columns'] = $d->query("SELECT ORDINAL_POSITION, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$t}' ORDER BY ORDINAL_POSITION")->fetch_all();
            $out[$t]['indexes'] = $d->query("SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$t}' ORDER BY INDEX_NAME, SEQ_IN_INDEX")->fetch_all();
            $out[$t]['links'] = $d->query("SELECT CONSTRAINT_NAME, DELETE_RULE, REFERENCED_TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = '{$t}' ORDER BY CONSTRAINT_NAME")->fetch_all();
        }
        return $out;
    };
    check('B10 the upgraded two tables are equal to a fresh install (columns, order, keys, links)', $shape($old), $shape($db));
    $old->close();
    $db->query("DROP DATABASE IF EXISTS `{$oldName}`");
}

// ── The world for the rules ─────────────────────────────────────────────────
$ssA    = addType($db, $siteA, null, 'Sabbath School ' . $tag, $slugA('sabbath-school'), ['mode' => 'one-session']);
$childA = addType($db, $siteA, $ssA, 'Children ' . $tag, $slugA('ss-children'), ['age' => 'children']);
$primA  = addType($db, $siteA, $childA, 'Primary ' . $tag, $slugA('ss-primary'), ['age' => 'children', 'split' => 1]);
$begA   = addType($db, $siteA, $childA, 'Beginner ' . $tag, $slugA('ss-beginner'), ['age' => 'children']);
$adultA = addType($db, $siteA, $ssA, 'Adult ' . $tag, $slugA('ss-adult'), ['age' => 'adult']);
$offA   = addType($db, $siteA, $ssA, 'Old class ' . $tag, $slugA('ss-old'), ['active' => 0]);
$prayA  = addType($db, $siteA, null, 'Prayer ' . $tag, $slugA('prayer'));
$prayCA = addType($db, $siteA, $prayA, 'Prayer circle ' . $tag, $slugA('pray-circle'));
$ssB    = addType($db, $siteB, null, 'Sabbath School', 'sabbath-school');
$primB  = addType($db, $siteB, $ssB, 'Primary', 'ss-primary', ['split' => 1]);

echo "C. Is it the same class?\n";
check('C01 capitals, spaces and hyphens are ignored', AC::sameClass('RealTime Faith', 'ss-realtime-faith', 'Real-Time Faith', 'x'), true);
check('C02 the mark with and without ss-', AC::sameClass('Zzz', 'ss-primary', 'Qqq', 'primary'), true);
check('C03 a mark can equal the other side\'s name', AC::sameClass('Primary', 'zz', 'Other', 'ss-primary'), true);
check('C04 different classes differ', AC::sameClass('Primary', 'ss-primary', 'Adult', 'ss-adult'), false);
check('C05 two empty names are not the same class', AC::sameClass('', '', '!!', ''), false);

echo "D. Reading the tree\n";
$map = AC::typeMap($db, $siteA);
check('D01 only this organisation\'s types are read', isset($map[$ssB]) || isset($map[$primB]), false);
check('D02 ancestors, nearest first, for a grandchild', AC::ancestorIds($map, $primA), [$childA, $ssA]);
check('D03 a top-level type has none', AC::ancestorIds($map, $ssA), []);
check('D04 isBelow is true for a grandchild, false for the reverse and for itself', [AC::isBelow($map, $primA, $ssA), AC::isBelow($map, $ssA, $primA), AC::isBelow($map, $ssA, $ssA)], [true, false, false]);
$desc = AC::descendantIds($map, $ssA);
sort($desc);
$want = [$childA, $primA, $begA, $adultA, $offA];
sort($want);
check('D05 every descendant at any depth', $desc, $want);

echo "E. Judging posted lines\n";
$ok = static fn (array $r): bool => $r['ok'] === true;
$j = AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => $primA, 'who' => 'members'], ['classTypeID' => $primA, 'who' => 'leaders'], ['classTypeID' => $adultA], ['classTypeID' => null, 'who' => null]]);
check('E01 a good list passes (a grandchild class, split, a plain class and a plain line)', $ok($j), true);
check('E02 and comes back cleaned', $j['lines'], [['classTypeID' => $primA, 'who' => 'members'], ['classTypeID' => $primA, 'who' => 'leaders'], ['classTypeID' => $adultA, 'who' => null], ['classTypeID' => null, 'who' => null]]);
check('E03 another organisation\'s class is refused', $ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => $primB]])), false);
check('E04 a class of ANOTHER service type is refused', $ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => $prayCA]])), false);
check('E05 the session\'s own type is not a class of itself', $ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => $ssA]])), false);
check('E06 a switched-off class is refused', $ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => $offA]])), false);
check('E07 …unless it is already on the record', $ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => $offA]], [$offA])), true);
check('E08 the same class twice is refused', $ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => $adultA], ['classTypeID' => $adultA]])), false);
check('E09 the same class and who twice is refused', $ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => $primA, 'who' => 'members'], ['classTypeID' => $primA, 'who' => 'members']])), false);
check('E10 who on a class that is not split is refused', $ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => $adultA, 'who' => 'members']])), false);
check('E11 a who that is not on the list is refused', $ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => $primA, 'who' => 'visitors']])), false);
check('E12 who with no class is refused', $ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => null, 'who' => 'members']])), false);
check('E13 one class as a single number AND by who is refused', $ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => $primA], ['classTypeID' => $primA, 'who' => 'leaders']])), false);
check('E14 text that is not a whole number is refused', [$ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => '12abc']])), $ok(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => [1]]]))], [false, false]);
check('E15 a session type of another organisation is refused', $ok(AC::judgeLines($db, $siteA, $ssB, [['classTypeID' => $primB]])), false);
check('E16 a class cannot be named on a session of a type that has no classes', $ok(AC::judgeLines($db, $siteA, $adultA, [['classTypeID' => $primA]])), false);
check('E17 a middle level works as the session type (grandchild below it)', $ok(AC::judgeLines($db, $siteA, $childA, [['classTypeID' => $primA, 'who' => 'members']])), true);
check('E18 no lines at all is fine', AC::judgeLines($db, $siteA, $ssA, [])['ok'], true);
check('E19 the label for a split line, a children\'s class and others', [AC::lineLabel('Primary', 'members', 'children'), AC::lineLabel('Adult', 'members', 'adult'), AC::lineLabel('Adult', 'leaders', 'adult'), AC::lineLabel('Primary', null, 'children')], ['Primary - Children', 'Adult - Class members', 'Adult - Teachers or leaders', 'Primary']);
check('E20 a label is cut to the column\'s width', mb_strlen(AC::lineLabel(str_repeat('x', 300), 'helpers', null)), 100);

echo "F. Judging a posted type\n";
$jt = static fn (?int $id, ?int $parent, ?string $age = null, mixed $split = 0, string $mode = 'per-class'): bool => AC::judgeType($db, $siteA, $id, $parent, $age, $split, $mode)['ok'];
check('F01 a new type under this organisation\'s own parent', $jt(null, $ssA, 'adult'), true);
check('F02 a parent of another organisation is refused', $jt(null, $ssB), false);
check('F03 a parent that does not exist is refused', $jt(null, 99999999), false);
check('F04 nesting to a third level is allowed (the top-level rule is gone)', $jt(null, $primA), true);
check('F05 a type cannot be its own parent', $jt($childA, $childA), false);
check('F06 a type cannot go under its own descendant', $jt($ssA, $primA), false);
check('F07 an age group that is not on the list is refused', $jt(null, $ssA, 'toddlers'), false);
check('F08 a way of recording that is not on the list is refused', $jt(null, $ssA, null, 0, 'sometimes'), false);
check('F09 a split that is not on or off is refused', $jt(null, $ssA, null, 'maybe'), false);
check('F10 a type of another organisation cannot be edited', AC::judgeType($db, $siteA, $ssB, null, null, 0, 'per-class')['ok'], false);
// Depth: build a chain up to the limit, then one more.
$chain = $ssA;
$levels = 1;
$chainIds = [];
while ($levels < AC::TREE_DEPTH) {
    $chain = addType($db, $siteA, $chain, 'Deep ' . $levels . ' ' . $tag, $slugA('deep-' . $levels));
    $chainIds[] = $chain;
    $levels++;
}
check('F11 a type under the deepest level is refused', $jt(null, $chain), false);
check('F12 …and the level above it is still fine', $jt(null, $chainIds[count($chainIds) - 2]), true);
// Moving a type whose records exist.
$moveFree = addType($db, $siteA, $ssA, 'Move free ' . $tag, $slugA('move-free'));
$moveUsed = addType($db, $siteA, $ssA, 'Move used ' . $tag, $slugA('move-used'));
$usedSess = addSession($db, $siteA, $moveUsed, '2026-01-04');
check('F13 a type with no records can be moved to another parent', $jt($moveFree, $prayA), true);
check('F14 a type with a session cannot be moved (past totals would change)', $jt($moveUsed, $prayA), false);
check('F15 …but may be edited without moving', $jt($moveUsed, $ssA, 'adult'), true);
$classUsed = addType($db, $siteA, $childA, 'Class used ' . $tag, $slugA('class-used'));
$sessSS = addSession($db, $siteA, $ssA, '2026-01-11');
addCount($db, $sessSS, 'Class used', 4, $classUsed, null);
check('F16 a type whose class only appears on a count line cannot be moved either', $jt($classUsed, $prayA), false);
check('F17 moving a PARENT whose class is used is refused too', $jt($childA, $prayA), false);

echo "G. Every line lands in exactly one class\n";
// One-session record on Sabbath School: Primary members 5, leaders 3, Adult 11, a plain "Visitors" 13.
// Per-class record on the Adult type: a plain "Adults" 17. A record on a top-level type with a plain line: 19.
$sOne = addSession($db, $siteA, $ssA, '2026-02-07');
addCount($db, $sOne, 'Primary - Children', 5, $primA, 'members');
addCount($db, $sOne, 'Primary - Teachers or leaders', 3, $primA, 'leaders');
addCount($db, $sOne, 'Adult', 11, $adultA, null);
addCount($db, $sOne, 'Visitors', 13, null, null);
$sAdult = addSession($db, $siteA, $adultA, '2026-02-07');
addCount($db, $sAdult, 'Adults', 17);
$sPray = addSession($db, $siteA, $prayA, '2026-02-07');
addCount($db, $sPray, 'Everyone', 19);
$classSql  = AC::classOfLineSql('c', 's', 't');
$parentSql = AC::parentOfLineSql('c', 's', 't', 'ct');
$byClass = [];
$q = "SELECT {$classSql} AS cls, {$parentSql} AS par, c.headcount FROM tblAttendanceCounts c "
   . 'INNER JOIN tblAttendanceSessions s ON s.sessionID = c.sessionID INNER JOIN tblAttendanceServiceTypes t ON t.serviceTypeID = s.serviceTypeID '
   . 'LEFT JOIN tblAttendanceServiceTypes ct ON ct.serviceTypeID = c.classTypeID '
   . "WHERE s.sessionDate = '2026-02-07' AND s.siteID = {$siteA} ORDER BY c.countID";
$rows = $db->query($q)->fetch_all(MYSQLI_ASSOC);
check('G01 each line appears once', count($rows), 6);
$cls = [];
$par = [];
foreach ($rows as $r) {
    $cls[(string) ($r['cls'] ?? 'none')] = ($cls[(string) ($r['cls'] ?? 'none')] ?? 0) + (int) $r['headcount'];
    $par[(string) $r['par']] = ($par[(string) $r['par']] ?? 0) + (int) $r['headcount'];
}
check('G02 the class totals (different numbers everywhere, so a swap cannot pass)', $cls, [(string) $primA => 8, (string) $adultA => 28, 'none' => 32]);
check('G03 the parent each line rolls up to', $par, [(string) $childA => 8, (string) $ssA => 41, (string) $prayA => 19]);
check('G04 the roll-up adds up to the plain total (no line counted twice, none missed)', [array_sum($cls), array_sum($par)], [68, 68]);
check('G05 both equal the plain sum of the day', (int) one($db, "SELECT SUM(c.headcount) FROM tblAttendanceCounts c INNER JOIN tblAttendanceSessions s ON s.sessionID = c.sessionID WHERE s.sessionDate = '2026-02-07' AND s.siteID = {$siteA}"), 68);
$threw = false;
try {
    AC::classOfLineSql('c; DROP TABLE x', 's', 't');
} catch (InvalidArgumentException $e) {
    $threw = true;
}
check('G06 an alias that is not a plain name is refused (it goes into the statement)', $threw, true);

echo "H. A tree that loops cannot hang or break anything\n";
$db->query("UPDATE tblAttendanceServiceTypes SET parentID = {$begA} WHERE serviceTypeID = {$childA}");   // Children under Beginner under Children
$loop = AC::typeMap($db, $siteA);
$anc = AC::ancestorIds($loop, $primA);
check('H01 ancestors of a looped type are finite and each type once', count($anc) === count(array_unique($anc)) && count($anc) <= AC::TREE_DEPTH, true);
check('H02 descendants of a looped type are finite and each once', count(AC::descendantIds($loop, $childA)) === count(array_unique(AC::descendantIds($loop, $childA))), true);
check('H03 the label of a looped type still builds', AC::typeMap($db, $siteA) !== [] && is_array(AC::descendantIds($loop, $ssA)), true);
check('H04 judging lines on a looped tree answers (does not hang)', is_bool(AC::judgeLines($db, $siteA, $ssA, [['classTypeID' => $primA]])['ok']), true);
$db->query("UPDATE tblAttendanceServiceTypes SET parentID = {$ssA} WHERE serviceTypeID = {$childA}");

echo "I. The two look-ups that find a line by its text\n";
// A check-in event whose label equals an existing CLASS line's text must not overwrite it.
$evSlug = 'ev-' . $tag;
$db->query("INSERT INTO tblEvents (siteID, eventName, eventSlug, startDateTime, timezone) VALUES ({$siteA}, 'Primary {$tag}', '{$evSlug}', '2026-03-07 10:00:00', 'UTC')");
$eventId = (int) $db->insert_id;
$label   = AnonymousCheckins::labelFor('Primary ' . $tag);
$sI = addSession($db, $siteA, $ssA, '2026-03-07');
$classLine = addCount($db, $sI, $label, 21, $primA, 'members');
check('I05 before any check-in, the stored-number read ignores the class line (nothing stored for it)', AnonymousCheckins::storedInSession($db, $siteA, $eventId, $sI) ?? 'none', 'none');
$res = AnonymousCheckins::addToAttendanceSession($db, $siteA, $eventId, $sI, null);
check('I01 the check-in was written', $res['ok'] ?? false, true);
check('I02 the class line still holds its own number', (int) one($db, "SELECT headcount FROM tblAttendanceCounts WHERE countID = {$classLine}"), 21);
check('I03 the class line is still its class and who', $db->query("SELECT classTypeID, who FROM tblAttendanceCounts WHERE countID = {$classLine}")->fetch_row(), [(string) $primA, 'members']);
check('I04 the check-in went to its own plain line', (int) one($db, "SELECT COUNT(*) FROM tblAttendanceCounts WHERE sessionID = {$sI} AND groupLabel = '" . $db->real_escape_string($label) . "' AND classTypeID IS NULL AND who IS NULL"), 1);
check('I05b after the check-in, the read finds the plain line, not the class line', AnonymousCheckins::storedInSession($db, $siteA, $eventId, $sI), 0);
$res2 = AnonymousCheckins::addToAttendanceSession($db, $siteA, $eventId, $sI, null);
check('I06 pressing again updates that plain line and still leaves the class line', [(int) one($db, "SELECT COUNT(*) FROM tblAttendanceCounts WHERE sessionID = {$sI}"), (int) one($db, "SELECT headcount FROM tblAttendanceCounts WHERE countID = {$classLine}")], [2, 21]);
$sg = (string) file_get_contents($repo . '/web/_core/SmallGroups.php');
check('I07 the small-group push finds its line among plain lines only (source read: the push needs the whole portal started)', substr_count($sg, 'WHERE sessionID = ? AND groupLabel = ? AND classTypeID IS NULL AND who IS NULL LIMIT 1'), 1);
$sgPlanted = str_replace(' AND classTypeID IS NULL AND who IS NULL', '', $sg);
check('I08 …and the same read goes red when the clause is taken out (the pin is not vacuous)', substr_count($sgPlanted, 'WHERE sessionID = ? AND groupLabel = ? AND classTypeID IS NULL AND who IS NULL LIMIT 1'), 0);
$ac = (string) file_get_contents($repo . '/web/_core/AnonymousCheckins.php');
check('I09 the check-in file holds the clause on both its look-ups', substr_count($ac, 'AND classTypeID IS NULL AND who IS NULL') + substr_count($ac, 'AND c.classTypeID IS NULL AND c.who IS NULL'), 2);

echo "J. The Adventist defaults\n";
$d = AC::defaults();
check('J01 ten classes in the file, each with a mark and an age group', [count($d['classes']), count(array_filter($d['classes'], static fn (array $c): bool => str_starts_with((string) $c['slug'], 'ss-') && in_array($c['ageGroup'], AC::AGE_GROUPS, true)))], [10, 10]);
check('J02 the optional split has three kinds', array_keys($d['who']), AC::WHO);
check('J03 no age is written into any default description (the courses are being replaced)', [count(array_filter($d['classes'], static fn (array $c): bool => isset($c['description']))), preg_match('/\d/', (string) $d['parent']['description'])], [0, 0]);
$before = AC::missingDefaults($db, $siteC);
check('J04 an empty organisation is missing all ten and has no Sabbath School', [$before['parentExists'], count($before['missing']), count($before['present'])], [false, 10, 0]);
$rowsBefore = (int) one($db, "SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteC}");
check('J05 asking what would be added adds nothing', $rowsBefore, 0);
$add = AC::addDefaults($db, $siteC);
check('J06 the first press adds the parent and ten classes', [$add['parentAdded'], count($add['added']), (int) one($db, "SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteC}")], [true, 10, 11]);
check('J07 the parent has the code SS, and the classes are children, youth and adult as listed', [
    one($db, "SELECT shortCode FROM tblAttendanceServiceTypes WHERE siteID = {$siteC} AND parentID IS NULL"),
    array_column($db->query("SELECT ageGroup, COUNT(*) AS n FROM tblAttendanceServiceTypes WHERE siteID = {$siteC} AND parentID IS NOT NULL GROUP BY ageGroup")->fetch_all(MYSQLI_ASSOC), 'n', 'ageGroup'),
], ['SS', ['children' => '6', 'youth' => '2', 'adult' => '2']]);
check('J08 the split starts off, every class is on, the recording choice is per class', (int) one($db, "SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteC} AND (splitWho <> 0 OR isActive <> 1 OR recordingMode <> 'per-class')"), 0);
$again = AC::addDefaults($db, $siteC);
check('J09 pressed a second time it adds nothing', [$again['parentAdded'], $again['added'], (int) one($db, "SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteC}")], [false, [], 11]);
check('J10 organisation A, and B, were not touched by C\'s press', [
    (int) one($db, "SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteB}"),
    (int) one($db, "SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteA} AND typeSlug IN ('ss-babies','ss-baptismal')"),
], [2, 0]);
check('J11 an organisation can add the same marks independently', [AC::addDefaults($db, $siteB)['added'] === ['Babies', 'Beginner', 'Kindergarten', 'PowerPoints', 'RealTime Faith', 'Cornerstone Connections', 'Youth / Young Adult', 'Adult', 'Baptismal Class'], (int) one($db, "SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteB}")], [true, 11]);
// A hand-typed, switched-off "Real-Time Faith" and a seeded-style set: nothing is duplicated, nothing switched on.
$db->query("DELETE FROM tblAttendanceServiceTypes WHERE siteID = {$siteC} AND parentID IS NOT NULL");
$parentC = (int) one($db, "SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE siteID = {$siteC} AND parentID IS NULL");
addType($db, $siteC, $parentC, 'Real-Time Faith', 'hand-typed-rtf', ['active' => 0]);
addType($db, $siteC, $parentC, 'primary', 'x-primary');
$st = AC::missingDefaults($db, $siteC);
check('J12 a hand-typed switched-off class and a lower-case one count as already there', [in_array('RealTime Faith', $st['present'], true), in_array('Primary', $st['present'], true), count($st['missing'])], [true, true, 8]);
$add3 = AC::addDefaults($db, $siteC);
check('J13 only the eight missing were added', [count($add3['added']), in_array('RealTime Faith', $add3['added'], true)], [8, false]);
check('J14 the switched-off class is still off and still named as typed', $db->query("SELECT isActive, typeName FROM tblAttendanceServiceTypes WHERE siteID = {$siteC} AND typeSlug = 'hand-typed-rtf'")->fetch_row(), ['0', 'Real-Time Faith']);
check('J15 the hand-typed lower-case name was not renamed', one($db, "SELECT typeName FROM tblAttendanceServiceTypes WHERE siteID = {$siteC} AND typeSlug = 'x-primary'"), 'primary');
$bad = false;
try {
    AC::addDefaults($db, 99999999);
} catch (RuntimeException $e) {
    $bad = true;
}
check('J16 a missing organisation is refused and nothing is left behind', [$bad, (int) one($db, 'SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = 99999999')], [true, 0]);

echo "K. A type with counted lines cannot be deleted (RESTRICT)\n";
$blocked = false;
try {
    $db->query("DELETE FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$primA}");
} catch (mysqli_sql_exception $e) {
    $blocked = true;
}
check('K01 deleting a class that has a counted line is refused by the database', $blocked, true);

// ── P. Break each guard on purpose ──────────────────────────────────────────
if ($isPlantRun === false) {
    echo "P. Planted faults: each must turn its named check red\n";
    $src = (string) file_get_contents($repo . '/web/_core/AttendanceClasses.php');
    $plants = [
        ['the organisation test on a type', "WHERE `siteID` = ?'", "WHERE (`siteID` = ? OR 1 = 1)'", 'F02'],
        ['the loop guard on ancestors', 'isset($seen[$next]) === false && count($chain)', 'count($chain)', 'H01'],
        ['matching by exact name', "'/[^\\p{L}\\p{N}]+/u'", "'/[^\\p{L}\\p{N} \\-]+/u'", 'C01'],
        ['ignoring switched-off defaults', "\$map[\$id]['typeSlug']) === true) {", "\$map[\$id]['typeSlug']) === true && \$map[\$id]['isActive'] === true) {", 'J12'],
        ['the who-needs-a-split rule', "if (\$map[\$classId]['splitWho'] === false && isset(\$shapeOnRecord[\$classId . '|' . \$rawWho]) === false) {", 'if (false) {', 'E10'],
        ['the moved-type rule', 'self::isUsed($db, $siteId, $typeId, $map) === true', 'false', 'F14'],
        ['rolling up by the session type only', 'COALESCE(`{$c}`.`classTypeID`, ', 'COALESCE(NULL, ', 'G02'],
        ['the depth limit', "if (\$above + \$height > self::TREE_DEPTH) {", 'if (false) {', 'F11'],
        ['the same class twice', "if (isset(\$seen[\$key]) === true) {", 'if (false) {', 'E08'],
        ['a class of another service', "|| self::isBelow(\$map, \$classId, \$sessionTypeId) === false", '|| false', 'E04'],
    ];
    $dir = sys_get_temp_dir() . '/attclasses-plants-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700);
    foreach ($plants as $i => [$what, $find, $replace, $expect]) {
        if (substr_count($src, $find) !== 1) {
            check("P" . ($i + 1) . " the plant for {$what} applies exactly once", substr_count($src, $find), 1);
            continue;
        }
        $file = $dir . "/plant{$i}.php";
        file_put_contents($file, str_replace($find, $replace, $src));
        // The planted file keeps its own defaults path: copy the data folder beside it.
        @mkdir($dir . '/data', 0700);
        copy($repo . '/web/_core/data/attendance-class-defaults.php', $dir . '/data/attendance-class-defaults.php');
        $env = array_merge(getenv(), ['ATTCLASSES_FILE' => $file, 'ATTCLASSES_PLANT_RUN' => '1', 'SELFTEST_DB_NAME' => $dbName]);
        $pp = proc_open([PHP_BINARY, __FILE__], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($pp);
        check("P" . ($i + 1) . " planted: {$what} turns {$expect} red", preg_match('/✗ ' . preg_quote($expect, '/') . ' /', $out) === 1, true);
    }
    array_map('unlink', glob($dir . '/data/*') ?: []);
    @rmdir($dir . '/data');
    array_map('unlink', glob($dir . '/*.php') ?: []);
    @rmdir($dir);
}

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
