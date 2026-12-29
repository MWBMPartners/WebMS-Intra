<?php
// Path: tools/attendance-report-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The attendance report PAGE and its spreadsheet, driven over real HTTP 📊🧪
 * (D-297, package R-3)
 * -----------------------------------------------------------------------------
 * Serves a scratch copy of the portal with PHP's own web server on a REAL,
 * freshly loaded database and drives `attendance/report` and
 * `attendance/report/csv` as people would (D-065: where the property is "this
 * code runs", drive it).
 *
 * WHAT IT CHECKS
 *   A. NOTHING CHANGED. For the made-up year the old links (`?year=`,
 *      `?year=&month=`, `month=99`) show exactly the totals a plain query
 *      written HERE gives: records and headcount, deleted records left out,
 *      another organisation's types and sessions never counted.
 *   B. THE TREE ADDS UP. Three levels (a class inside a class), every row with
 *      different numbers, both ways of recording. A parent's headcount is its
 *      rows below plus "not by class"; the top rows add up to the plain total;
 *      ONE record with two classes counts as ONE record at the parent.
 *      A type in a loop, one with a missing parent and one whose parent belongs
 *      to another organisation still show, and the total still holds.
 *   C. DATES. 29 February, `from[]=x`, 31 February, a start after the end, a
 *      range of more than ten years, `month=99`: each answers in words with a
 *      page, and none writes a row to `tblErrors`. The week of 1 January that
 *      began in December is one bar, marked as part of a week.
 *   D. THE CHART'S DATA BLOCK is JSON that decodes to figures equal to the
 *      table's, for month, week, type, a split by type and by class, and a
 *      comparison; a pie is offered only where it makes sense.
 *   E. WHO MAY SEE IT. An administrator and a holder of the permission see the
 *      page and the spreadsheet; an ordinary member, another organisation's
 *      administrator and a signed-out visitor do not, and a member's refusal
 *      is the same 404 as an address that does not exist (and shows no figure).
 *   F. WORDS ARE WORDS. A type called `</script><img src=x onerror=...>` is
 *      those words in the page, in the JSON block and in the spreadsheet (never
 *      markup); `=1+1` is made harmless in the spreadsheet.
 *   G. NOTES NEVER APPEAR: a note on an ordinary record and on an "Other"
 *      record is in neither the page nor the spreadsheet; an anonymous
 *      check-in's event name is not either, and the anonymous section follows
 *      the chosen dates and is not in the spreadsheet.
 *   H. NO OUTSIDE HOST for the chart: the script tags are the portal's own,
 *      and the report's own markup asks no outside host for anything.
 *   I. PLANTED FAULTS in the scratch copy, each required to turn named checks
 *      red, each restored byte for byte (SHA-1 compared with the repository).
 *
 * WHAT IT CANNOT DO. It reads the page as text and DOM; it does not run the
 * chart (tools/attendance-report-browser-selftest.mjs does, in a real browser).
 * One administrator session at a time, one server worker, one engine.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x [SELFTEST_DB_HOST/USER/PASS/PORT] \
 *             [SELFTEST_WEB_DIR] [SELFTEST_WEB_PORT=9693] php tools/attendance-report-selftest.php
 *         The database must already hold web/_sql/full_schema.sql. Needs curl, proc_open.
 * Exit:   0 only when every check ran and passed; 1 otherwise.
 *
 * Rows it adds: people, types, sessions, counts, an event and its check-ins and a second
 * organisation, all numbered 928001 and up; removed afterwards.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

const ADMIN = 928001;
const MEMBER = 928002;
const HOLDER = 928003;
const OTHER_ADMIN = 928004;
const SITE_OTHER = 928001;
const EVENT = 928001;
// service types
const T_DS = 928001;
const T_SS = 928002;
const T_YOUTH = 928003;
const T_ADULT = 928004;
const T_TEENS = 928005;
const T_XSS = 928006;
const T_FORM = 928007;
const T_OTHER = 928008;
const T_LOOPA = 928009;
const T_LOOPB = 928010;
const T_ORPHAN = 928011;
const T_FOREIGNPARENT = 928012;
const T_FOREIGN = 928020;
const XSS_NAME = '</script><img src=x onerror=alert(1)>';
const FORMULA_NAME = '=1+1';

function refuse(string $why): never
{
    echo "REFUSED — {$why}. Nothing more was checked, and this run fails.\n";
    exit(1);
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes rows");
}
foreach (['curl_init', 'proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this PHP has no {$needed}()");
    }
}
$sep       = DIRECTORY_SEPARATOR;
$repo      = (string) realpath(dirname(__DIR__));
$webSrc    = $repo . $sep . 'web';
$parentRaw = getenv('SELFTEST_WEB_DIR');
$parent    = realpath(($parentRaw === false || $parentRaw === '') ? sys_get_temp_dir() : (string) $parentRaw);
if ($parent === false || is_dir($parent) === false) {
    refuse('the scratch parent folder (SELFTEST_WEB_DIR) does not exist');
}
if (str_starts_with($repo . $sep, $parent . $sep) === true || str_starts_with($parent . $sep, $repo . $sep) === true) {
    refuse("the scratch parent folder '{$parent}' and the repository must not contain each other");
}
$portRaw = getenv('SELFTEST_WEB_PORT');
$port    = ($portRaw === false || $portRaw === '') ? 9693 : (int) $portRaw;
if ($port < 1024 || $port > 65535) {
    refuse('SELFTEST_WEB_PORT must be between 1024 and 65535');
}

mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
$db = new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);
$db->set_charset('utf8mb4');

$pass = 0;
$fail = 0;
/** @var list<string> labels that failed in the CURRENT run (reset for each planted run) */
$failedLabels = [];
$quiet        = false;

/** ✅ Report one check. */
function ok(string $label, bool $passed, string $detail = ''): void
{
    global $pass, $fail, $failedLabels, $quiet;
    if ($passed === true) {
        if ($quiet === false) {
            $pass++;
            echo 'PASS — ' . $label . "\n";
        }

        return;
    }
    $failedLabels[] = $label;
    if ($quiet === false) {
        $fail++;
        echo 'FAIL — ' . $label . ($detail === '' ? '' : "\n        " . substr($detail, 0, 600)) . "\n";
    }
}

function head(string $text): void
{
    global $quiet;
    if ($quiet === false) {
        echo "\n=== " . $text . " ===\n";
    }
}

/** @param list<mixed> $params @return list<array<string,mixed>> */
function q(string $sql, string $types = '', array $params = []): array
{
    global $db;
    $stmt = $db->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows   = $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

/** Remove this test's rows; returns how many are left (must be none). */
function removeWorld(): int
{
    q('SET FOREIGN_KEY_CHECKS = 0');
    try {
        q('DELETE FROM `tblAnonymousCheckins` WHERE `eventID` = ?', 'i', [EVENT]);
        q('DELETE FROM `tblAnonymousCheckinDays` WHERE `eventID` = ?', 'i', [EVENT]);
        q('DELETE FROM `tblEvents` WHERE `eventID` = ?', 'i', [EVENT]);
        q('DELETE c FROM `tblAttendanceCounts` c INNER JOIN `tblAttendanceSessions` s ON s.`sessionID` = c.`sessionID` WHERE s.`sessionID` BETWEEN 928000 AND 928999');
        q('DELETE FROM `tblAttendanceSessions` WHERE `sessionID` BETWEEN 928000 AND 928999');
        q('DELETE FROM `tblAttendanceServiceTypes` WHERE `serviceTypeID` BETWEEN 928000 AND 928999');
        q('DELETE FROM `tblUserRoles` WHERE `userID` BETWEEN 928000 AND 928999');
        q('DELETE FROM `tblSites` WHERE `siteID` = ?', 'i', [SITE_OTHER]);
        foreach ([['tblActivityLog', 'userID'], ['tblLocalAccounts', 'userID'], ['tblUserSites', 'userID'], ['tblUsers', 'userID']] as [$t, $col]) {
            try {
                q('DELETE FROM `' . $t . '` WHERE `' . $col . '` BETWEEN 928000 AND 928999');
            } catch (Throwable $e) {
                // a table this schema does not have: nothing of ours is in it
            }
        }
    } finally {
        q('SET FOREIGN_KEY_CHECKS = 1');
    }

    return (int) q('SELECT COUNT(*) AS n FROM `tblUsers` WHERE `userID` BETWEEN 928000 AND 928999')[0]['n']
        + (int) q('SELECT COUNT(*) AS n FROM `tblAttendanceSessions` WHERE `sessionID` BETWEEN 928000 AND 928999')[0]['n']
        + (int) q('SELECT COUNT(*) AS n FROM `tblAttendanceServiceTypes` WHERE `serviceTypeID` BETWEEN 928000 AND 928999')[0]['n']
        + (int) q('SELECT COUNT(*) AS n FROM `tblSites` WHERE `siteID` = ?', 'i', [SITE_OTHER])[0]['n'];
}

function portAnswers(int $port): bool
{
    $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorText, 0.5);
    if (is_resource($socket) === true) {
        fclose($socket);

        return true;
    }

    return false;
}

$state = ['started' => false, 'cleaned' => false, 'proc' => null, 'child' => '', 'token' => bin2hex(random_bytes(16)), 'left' => -1];

/** Put back everything this run changed, ONCE. Also a shutdown function. */
function cleanup(): void
{
    global $state;
    if ($state['started'] === false || $state['cleaned'] === true) {
        return;
    }
    $state['cleaned'] = true;
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        $until = microtime(true) + 5;
        while (proc_get_status($state['proc'])['running'] === true && microtime(true) < $until) {
            usleep(50000);
        }
        if (proc_get_status($state['proc'])['running'] === true) {
            proc_terminate($state['proc'], 9);
        }
        proc_close($state['proc']);
        $state['proc'] = null;
    }
    try {
        $state['left'] = removeWorld();
    } catch (Throwable $e) {
        echo 'FAIL — the clean-up could not put the database back: ' . $e->getMessage() . "\n";
    }
    $child = (string) $state['child'];
    if ($child !== '' && is_link($child) === false
        && @file_get_contents($child . DIRECTORY_SEPARATOR . '.attendance-report-owner') === $state['token']) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
}

/**
 * One real HTTP request; redirects are not followed.
 *
 * @param array<string,mixed>|null $post
 *
 * @return array{status:int, location:string, body:string}
 */
function req(string $jar, string $method, string $path, ?array $post = null): array
{
    global $port, $state;
    $handle = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_HTTPHEADER => ['Expect:', 'Accept-Language: en'],
    ]);
    if ($jar !== '') {
        curl_setopt($handle, CURLOPT_COOKIEJAR, $jar);
        curl_setopt($handle, CURLOPT_COOKIEFILE, $jar);
    }
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($post ?? []));
    }
    $raw = curl_exec($handle);
    if ($raw === false) {
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($handle)];
    }
    $headSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $head     = substr((string) $raw, 0, $headSize);
    if (preg_match('/^X-Attendance-Report-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
        return ['status' => -1, 'location' => '', 'body' => 'an answer without this run\'s header'];
    }

    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S*)\s*$/mi', $head, $l) === 1 ? $l[1] : '',
        'body'     => substr((string) $raw, $headSize),
    ];
}

function token(string $html): string
{
    return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $m) === 1 ? $m[1] : '';
}

register_shutdown_function('cleanup');

// =============================================================================
// 🏗️ The world
// =============================================================================
$state['started'] = true;
if (removeWorld() > 0) {
    refuse('rows with this test\'s numbers (928001 and up) are in the database and could not be removed');
}
$site = (int) (q('SELECT MIN(`siteID`) AS `s` FROM `tblSites` WHERE `isActive` = 1')[0]['s'] ?? 0);
if ($site <= 0) {
    refuse('the database has no organisation: load web/_sql/full_schema.sql first');
}
$attendanceCoordinatorRole = (int) (q("SELECT `roleID` FROM `tblRoles` WHERE `roleKey` = 'attendance_coordinator'")[0]['roleID'] ?? 0);
if ($attendanceCoordinatorRole <= 0) {
    refuse('the role attendance_coordinator is not in this database');
}

$password = bin2hex(random_bytes(12)) . 'Aa1!';
$hash     = password_hash($password, PASSWORD_DEFAULT);
q('INSERT INTO `tblSites` (`siteID`, `siteName`, `siteKey`, `isActive`) VALUES (?, ?, ?, 0)', 'iss', [SITE_OTHER, 'Report selftest other organisation', 'report-selftest-other']);
$people = [
    [ADMIN, 'Report Admin', 'admin', 1, $site, 1],
    [MEMBER, 'Report Member', 'member', 0, $site, 0],
    [HOLDER, 'Report Holder', 'holder', 0, $site, 0],
    [OTHER_ADMIN, 'Report Other Org Admin', 'other', 0, SITE_OTHER, 1],
];
foreach ($people as [$uid, $name, $login, $isAdmin, $siteOf, $siteAdmin]) {
    q('INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`) VALUES (?, ?, ?, 1, ?, 0)', 'issi',
        [$uid, $name, 'selftest-report-' . $login . '@attendance-report.selftest.invalid', $isAdmin]);
    q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$uid, $siteOf, $siteAdmin]);
    q('INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$uid, 'selftest-report-' . $login, $hash]);
}
q('INSERT INTO `tblUserRoles` (`userID`, `roleID`, `siteID`) VALUES (?, ?, ?)', 'iii', [HOLDER, $attendanceCoordinatorRole, $site]);

q('SET FOREIGN_KEY_CHECKS = 0');
// [id, site, parent, name, slug, code, sort]
$types = [
    [T_DS, $site, null, 'Divine Service', 'rpt-ds', 'DS', 1],
    [T_SS, $site, null, 'Sabbath School', 'rpt-ss', 'SS', 2],
    [T_YOUTH, $site, T_SS, 'Youth / Young Adult', 'rpt-youth', 'YYA', 1],
    [T_ADULT, $site, T_SS, 'Adult Class', 'rpt-adult', 'AC', 2],
    [T_TEENS, $site, T_YOUTH, 'Teens', 'rpt-teens', 'TN', 1],
    [T_XSS, $site, null, XSS_NAME, 'rpt-xss', 'XS', 3],
    [T_FORM, $site, null, FORMULA_NAME, 'rpt-formula', 'FM', 4],
    [T_OTHER, $site, null, 'Other', 'rpt-other', 'OT', 5],
    [T_LOOPA, $site, T_LOOPB, 'Loop A', 'rpt-loopa', 'LA', 6],
    [T_LOOPB, $site, T_LOOPA, 'Loop B', 'rpt-loopb', 'LB', 7],
    [T_ORPHAN, $site, 999999, 'Orphan Type', 'rpt-orphan', 'OR', 8],
    [T_FOREIGNPARENT, $site, T_FOREIGN, 'Child Of Foreign', 'rpt-foreignparent', 'CF', 9],
    [T_FOREIGN, SITE_OTHER, null, 'Foreign Org Type SECRETFOREIGN', 'rpt-foreign', 'FO', 1],
];
foreach ($types as [$id, $s, $p, $name, $slug, $code, $sort]) {
    q('INSERT INTO `tblAttendanceServiceTypes` (`serviceTypeID`, `siteID`, `parentID`, `typeName`, `typeSlug`, `shortCode`, `sortOrder`, `isActive`) VALUES (?, ?, ?, ?, ?, ?, ?, 1)',
        'iiisssi', [$id, $s, $p, $name, $slug, $code, $sort]);
}
q('SET FOREIGN_KEY_CHECKS = 1');

// [id, site, type, day, deleted, notes, lines: [[label, headcount, classTypeID|null]]]
$sessions = [
    [928001, $site, T_DS, '2025-03-01', 0, null, [['Adults', 50, null], ['Children', 10, null]]],
    [928002, $site, T_DS, '2025-03-08', 0, null, [['Total', 70, null]]],
    [928003, $site, T_DS, '2025-03-15', 1, null, [['Total', 99, null]]],          // deleted: never counted
    [928004, $site, T_DS, '2025-04-05', 0, null, []],                              // a record with no counts
    [928005, $site, T_DS, '2025-01-04', 0, null, [['Total', 40, null]]],
    [928006, $site, T_SS, '2025-03-01', 0, null, [['Youth', 12, T_YOUTH], ['Adults', 20, T_ADULT]]],   // ONE record, two classes
    [928007, $site, T_YOUTH, '2025-03-08', 0, null, [['Total', 15, null]]],        // recorded for the class itself
    [928008, $site, T_SS, '2025-05-03', 0, null, [['Total', 5, null]]],            // not by class
    [928009, $site, T_SS, '2025-06-07', 0, null, [['Teens', 4, T_TEENS]]],         // a class inside a class
    [928010, $site, T_XSS, '2025-01-11', 0, null, [['Total', 25, null]]],
    [928011, $site, T_FORM, '2025-02-01', 0, null, [['Total', 3, null]]],
    [928012, $site, T_OTHER, '2025-02-08', 0, 'OTHERNOTE77', [['Total', 7, null]]],
    [928013, $site, T_DS, '2025-03-22', 0, 'NOTESECRET42', [['Total', 11, null]]],
    [928014, $site, T_LOOPA, '2025-02-15', 0, null, [['Total', 2, null]]],
    [928015, $site, T_ORPHAN, '2025-02-22', 0, null, [['Total', 4, null]]],
    [928016, $site, T_FOREIGNPARENT, '2025-02-23', 0, null, [['Total', 6, null]]],
    [928017, SITE_OTHER, T_FOREIGN, '2025-03-01', 0, null, [['Total', 1000, null]]],   // another organisation: never counted here
    [928018, $site, T_DS, '2024-03-02', 0, null, [['Total', 30, null]]],           // last year, for comparing
];
foreach ($sessions as [$id, $s, $t, $day, $del, $notes, $lines]) {
    q('INSERT INTO `tblAttendanceSessions` (`sessionID`, `siteID`, `serviceTypeID`, `sessionDate`, `isDeleted`, `notes`) VALUES (?, ?, ?, ?, ?, ?)', 'iiisis', [$id, $s, $t, $day, $del, $notes]);
    foreach ($lines as $i => [$label, $head, $class]) {
        q('INSERT INTO `tblAttendanceCounts` (`sessionID`, `groupLabel`, `headcount`, `sortOrder`, `classTypeID`) VALUES (?, ?, ?, ?, ?)', 'isiii', [$id, $label, $head, $i, $class]);
    }
}
// An event with three anonymous check-ins in the year and one outside it.
q('INSERT INTO `tblEvents` (`eventID`, `siteID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `timezone`) VALUES (?, ?, ?, ?, ?, ?, ?)', 'iisssss',
    [EVENT, $site, 'ANONEVENTNAME', 'rpt-anon-event', '2025-03-10 10:00:00', '2025-03-10 12:00:00', 'UTC']);
foreach ([['2025-03-10 10:05:00', 2], ['2025-03-10 10:06:00', 1], ['2025-03-12 09:00:00', 1], ['2024-03-10 10:05:00', 5]] as [$at, $heads]) {
    q('INSERT INTO `tblAnonymousCheckins` (`eventID`, `headcount`, `source`, `checkedInAt`) VALUES (?, ?, \'qr\', ?)', 'iis', [EVENT, $heads, $at]);
}

// The plain figures, from a query written HERE (never from the page's own class).
function plain(string $from, string $to): array
{
    global $site;
    $r = q('SELECT COUNT(DISTINCT s.`sessionID`) AS rec, COALESCE(SUM(c.`headcount`), 0) AS hc FROM `tblAttendanceSessions` s '
        . 'LEFT JOIN `tblAttendanceCounts` c ON c.`sessionID` = s.`sessionID` WHERE s.`siteID` = ? AND s.`isDeleted` = 0 AND s.`sessionDate` >= ? AND s.`sessionDate` <= ?',
        'iss', [$site, $from, $to])[0];

    return ['records' => (int) $r['rec'], 'headcount' => (int) $r['hc']];
}

// =============================================================================
// 🏗️ The scratch copy and the server
// =============================================================================
$child = $parent . $sep . 'attendance-report-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.attendance-report-owner', $state['token']);
mkdir($child . $sep . 'web', 0700);
$copied = 0;
$tree   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($webSrc, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($tree as $path => $info) {
    $rel = substr((string) $path, strlen($webSrc) + 1);
    if (in_array(explode($sep, $rel)[0], ['_auth_keys', '_uploads', '_backups', '_libraries'], true) === true) {
        continue;
    }
    if ($info->isLink() === true) {
        refuse('web/ holds a link (' . $rel . '); refusing to copy it');
    }
    if ($info->isDir() === true) {
        mkdir($child . $sep . 'web' . $sep . $rel, 0700);
    } else {
        copy((string) $path, $child . $sep . 'web' . $sep . $rel);
        $copied++;
    }
}
if ($copied < 100) {
    refuse("the copy of web/ holds only {$copied} files");
}
mkdir($child . $sep . 'web' . $sep . '_auth_keys', 0700);
mkdir($child . $sep . 'sessions', 0700);
$creds = [
    'db_host' => getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    'db_user' => getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    'db_pass' => getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    'db_name' => $dbName,
    'db_port' => getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306,
];
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\n// Written by tools/attendance-report-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

$router = <<<'ROUTER'
<?php
// Written by tools/attendance-report-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Attendance-Report-Selftest: __TOKEN__');
$root = (string) realpath(__DIR__ . '/web/public_html');
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (preg_match('#(^|/)\.(?!well-known)#', $uri) === 1) { http_response_code(403); exit('403'); }
if (preg_match('#\.(php\d?|phtml|phar)$#i', $uri) === 1 && in_array($uri, ['/index.php', '/api-docs/index.php', '/error.php'], true) === false) { http_response_code(404); exit('404'); }
$target = $root . '/index.php';
$real   = ($uri === '/' || preg_match('#^/assets/?$#', $uri) === 1) ? false : realpath($root . $uri);
if ($real !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR) === true && is_file($real) === true) {
    if (strtolower(pathinfo($real, PATHINFO_EXTENSION)) === 'php') { $target = $real; } else { readfile($real); return true; }
}
$_SERVER['SCRIPT_NAME']     = substr($target, strlen($root));
$_SERVER['PHP_SELF']        = $_SERVER['SCRIPT_NAME'];
$_SERVER['SCRIPT_FILENAME'] = $target;
chdir(dirname($target));
require $target;
return true;
ROUTER;
file_put_contents($child . $sep . 'router.php', str_replace('__TOKEN__', $state['token'], $router));

$env = getenv();
unset($env['PHP_CLI_SERVER_WORKERS']);
$env['PORTAL_ENV'] = 'prod';
$state['proc']     = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log', '-d', 'log_errors=1',
        '-d', 'display_errors=0', '-d', 'max_execution_time=120', '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
        '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server-output.log', 'a'], 2 => ['file', $child . $sep . 'server-output.log', 'a']],
    $pipes,
    $child,
    $env
);
if (is_resource($state['proc']) === false) {
    refuse('the web server could not be started');
}
$deadline = microtime(true) + 10;
while (portAnswers($port) === false && microtime(true) < $deadline) {
    usleep(100000);
}
if (portAnswers($port) === false) {
    refuse('the web server never answered on port ' . $port);
}

echo "\nThe attendance report page and its spreadsheet — self-test (D-297, R-3)\n";
echo 'server process ' . (int) proc_get_status($state['proc'])['pid'] . ', port ' . $port . ', PHP ' . PHP_VERSION
    . ', database ' . (string) q('SELECT VERSION() AS `v`')[0]['v'] . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";

/** Sign a person in through the real page; returns the cookie jar. */
function signIn(string $login): string
{
    global $child, $sep, $password;
    $jar    = $child . $sep . 'jar-' . $login . '.txt';
    $answer = req($jar, 'POST', '/login', ['csrf_token' => token(req($jar, 'GET', '/login')['body']), 'username' => 'selftest-report-' . $login, 'password' => $password]);
    if ($answer['status'] !== 302 || str_contains($answer['location'], '/login') === true) {
        refuse("signing in as {$login} did not work (HTTP {$answer['status']} {$answer['location']})");
    }

    return $jar;
}
$jarAdmin  = signIn('admin');
$jarMember = signIn('member');
$jarHolder = signIn('holder');
$jarOther  = signIn('other');
$jarNobody = $child . $sep . 'jar-nobody.txt';

// -----------------------------------------------------------------------------
// reading the page
// -----------------------------------------------------------------------------
function firstInt(string $text): ?int
{
    return preg_match('/-?\d[\d,]*/', $text, $m) === 1 ? (int) str_replace(',', '', $m[0]) : null;
}

/** The value printed in the summary card with this label. */
function card(string $html, string $label): ?int
{
    return preg_match('/<h3 class="mb-1">([^<]*)<\/h3>\s*<small class="text-muted">\s*' . preg_quote($label, '/') . '\s*<\/small>/', $html, $m) === 1 ? firstInt($m[1]) : null;
}

/** @return list<array{node:int, kind:string, level:int, label:string, records:int, dates:int, headcount:int}> */
function treeRows(string $html): array
{
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $out = [];
    foreach ($dom->getElementsByTagName('div') as $row) {
        if ($row->hasAttribute('data-node') === false) {
            continue;
        }
        $cols = [];
        foreach ($row->childNodes as $cell) {
            if ($cell instanceof DOMElement && $cell->tagName === 'div') {
                $cols[] = trim($cell->textContent);
            }
        }
        $out[] = [
            'node' => (int) $row->getAttribute('data-node'), 'kind' => $row->getAttribute('data-kind'), 'level' => (int) $row->getAttribute('data-level'),
            'label' => $row->getAttribute('data-label'),
            'records' => (int) firstInt((string) preg_replace('/^[^:]*:\s*/', '', $cols[1] ?? '')),
            'dates' => (int) firstInt((string) preg_replace('/^[^:]*:\s*/', '', $cols[2] ?? '')),
            'headcount' => (int) firstInt((string) preg_replace('/^[^:]*:\s*/', '', $cols[3] ?? '')),
        ];
    }

    return $out;
}

/** The chart's data block, decoded. @return array<string,mixed>|null */
function chartData(string $html): ?array
{
    if (preg_match('/<script type="application\/json" id="attendance-report-data" nonce="([0-9a-f]{32})">(.*?)<\/script>/s', $html, $m) !== 1) {
        return null;
    }
    $d = json_decode($m[2], true);

    return is_array($d) === true ? $d : null;
}

function page(string $jar, string $query = ''): array
{
    return req($jar, 'GET', '/attendance/report' . ($query === '' ? '' : '?' . $query));
}

function csv(string $jar, string $query = ''): array
{
    return req($jar, 'GET', '/attendance/report/csv' . ($query === '' ? '' : '?' . $query));
}

function errorCount(): int
{
    return (int) q('SELECT COUNT(*) AS n FROM `tblErrors`')[0]['n'];
}

// =============================================================================
// ✅ The checks (run once for real, then again for each planted fault)
// =============================================================================
function runChecks(): void
{
    global $jarAdmin, $jarMember, $jarHolder, $jarOther, $jarNobody;

    $year  = plain('2025-01-01', '2025-12-31');
    $march = plain('2025-03-01', '2025-03-31');

    head('A. Nothing changed: the old links and the plain totals');
    ok('A00 the fixture is what the checks assume (15 records, 284 people in 2025)', $year === ['records' => 15, 'headcount' => 284], json_encode($year));
    foreach ([['A01', 'year=2025', $year], ['A02', 'year=2025&month=3', $march], ['A03', 'year=2025&month=99', $year], ['A04', 'from=2025-01-01&to=2025-12-31', $year]] as [$id, $qs, $want]) {
        $r = page($jarAdmin, $qs);
        ok($id . ' ?' . $qs . ' answers a page', $r['status'] === 200, 'HTTP ' . $r['status']);
        ok($id . 'b records equal the plain query (' . $want['records'] . ')', card($r['body'], 'Total Sessions') === $want['records'], (string) card($r['body'], 'Total Sessions'));
        ok($id . 'c headcount equals the plain query (' . $want['headcount'] . ')', card($r['body'], 'Total Headcount') === $want['headcount'], (string) card($r['body'], 'Total Headcount'));
    }
    $r = page($jarAdmin, 'year=2025');
    ok('A05 another organisation\'s type and its 1,000 people never appear', str_contains($r['body'], 'SECRETFOREIGN') === false && str_contains($r['body'], '1,000') === false);
    ok('A06 a deleted record\'s 99 people are not in the figures', card($r['body'], 'Total Headcount') === 284);

    head('A2. The PDF control');
    $rp = page($jarAdmin, 'from=2025-02-01&to=2025-04-30&group=week');
    $form = preg_match('#<form[^>]*data-testid="report-pdf-form".*?</form>#s', $rp['body'], $fm) === 1 ? $fm[0] : '';
    ok('A2a the page draws a plain GET form to the PDF address', $form !== '' && str_contains($form, 'method="get"') && str_contains($form, 'attendance/report/pdf"'), substr($form, 0, 200));
    ok('A2b it carries the chosen dates and grouping as fields, so it works without JavaScript', str_contains($form, 'name="from" value="2025-02-01"') && str_contains($form, 'name="to" value="2025-04-30"') && str_contains($form, 'name="group" value="week"') && str_contains($form, 'name="useDates" value="1"') && str_contains($form, 'checked'), $form);
    ok('A2c it offers the ready-made formats and not "As on screen" while that is off', str_contains($form, 'value="monthly-summary"') && str_contains($form, 'value="two-periods"') && str_contains($form, 'as-screen') === false, $form);
    ok('A2d it holds no script and no element handler', preg_match('/<script|\son[a-z]+=/i', $form) === 0);

    head('B. The tree adds up');
    $rows = treeRows($r['body']);
    ok('B01 the tree has rows', count($rows) >= 10, (string) count($rows));
    $byLabel = [];
    foreach ($rows as $row) {
        $byLabel[$row['kind'] . '|' . $row['label']] = $row;
    }
    $ss = $byLabel['type|Sabbath School'] ?? null;
    ok('B02 Sabbath School: 4 different records (the record with two classes counts once), 56 people', $ss !== null && $ss['records'] === 4 && $ss['headcount'] === 56, json_encode($ss));
    ok('B03 Sabbath School counts 4 different days', $ss !== null && $ss['dates'] === 4, json_encode($ss));
    $yy = $byLabel['type|Youth / Young Adult'] ?? null;
    ok('B04 Youth (a class with a class inside it): 3 records, 31 people', $yy !== null && $yy['records'] === 3 && $yy['headcount'] === 31 && $yy['level'] === 1, json_encode($yy));
    $teens = $byLabel['type|Teens'] ?? null;
    ok('B05 Teens (the third level): 1 record, 4 people, level 2', $teens !== null && $teens['records'] === 1 && $teens['headcount'] === 4 && $teens['level'] === 2, json_encode($teens));
    $adult = $byLabel['type|Adult Class'] ?? null;
    ok('B06 Adult Class: 1 record, 20 people', $adult !== null && $adult['records'] === 1 && $adult['headcount'] === 20, json_encode($adult));
    ok('B07 "Sabbath School, not by class" is its own row (5 people)', ($byLabel['direct|Sabbath School, not by class']['headcount'] ?? -1) === 5, json_encode($byLabel['direct|Sabbath School, not by class'] ?? null));
    // Every parent equals the rows below it plus "not by class".
    $bad = [];
    foreach ($rows as $i => $row) {
        if ($row['kind'] !== 'type') {
            continue;
        }
        $sum = 0;
        $has = false;
        for ($j = $i + 1; $j < count($rows) && $rows[$j]['level'] > $row['level']; $j++) {
            if ($rows[$j]['level'] === $row['level'] + 1) {
                $sum += $rows[$j]['headcount'];
                $has = true;
            }
        }
        if ($has === true && $sum !== $row['headcount']) {
            $bad[] = $row['label'] . ' ' . $row['headcount'] . ' <> ' . $sum;
        }
    }
    ok('B08 every parent\'s people equal its rows below plus "not by class"', $bad === [], implode('; ', $bad));
    $top = 0;
    foreach ($rows as $row) {
        if ($row['level'] === 0 && $row['kind'] === 'type') {
            $top += $row['headcount'];
        }
    }
    ok('B09 the top rows add up to the plain total (284)', $top === 284, (string) $top);
    ok('B10 a type in a loop still shows (Loop A, 2 people)', ($byLabel['type|Loop A']['headcount'] ?? -1) === 2);
    ok('B11 a type with a missing parent still shows (Orphan Type, 4 people)', ($byLabel['type|Orphan Type']['headcount'] ?? -1) === 4);
    ok('B12 a type whose parent is another organisation\'s still shows (Child Of Foreign, 6 people)', ($byLabel['type|Child Of Foreign']['headcount'] ?? -1) === 6);
    ok('B13 the page does not say the subtotals fail to add up', str_contains($r['body'], 'do not add up to the overall total') === false);
    ok('B14 the page explains what the columns mean', str_contains($r['body'], 'counts each attendance record once'));

    head('C. Dates');
    $before = errorCount();
    $cases = [
        ['C01', 'from[]=x&to=2025-02-01', 'Both a start date and an end date are needed'],
        ['C02', 'from=2025-02-31&to=2025-03-01', 'Both a start date and an end date are needed'],
        ['C03', 'from=2025-03-01&to=2025-02-01', 'The start date is after the end date'],
        ['C04', 'from=2000-01-01&to=2025-12-31', 'longer than 10 years'],
        ['C05', 'from=2024-02-29&to=2024-02-29', ''],
        ['C06', 'from=2025-01-01&to=2025-03-31&group=week&compare=custom&compareFrom=bad&compareTo=bad', 'second period needs'],
        ['C07', 'group[]=x', 'was not recognised'],
        ['C08', 'year=abc&month=-4', ''],
    ];
    foreach ($cases as [$id, $qs, $says]) {
        $c = page($jarAdmin, $qs);
        ok($id . ' ?' . $qs . ' answers a whole page', $c['status'] === 200 && str_contains($c['body'], '</html>') === true, 'HTTP ' . $c['status']);
        if ($says !== '') {
            ok($id . 'b says what was wrong, in words', str_contains($c['body'], $says) === true);
        }
    }
    ok('C09 none of those wrote a row to tblErrors', errorCount() === $before, 'before ' . $before . ' after ' . errorCount());
    $leap = page($jarAdmin, 'from=2025-02-28&to=2025-02-28&compare=last-year');
    ok('C10 28 February compared with last year answers a page', $leap['status'] === 200);
    $w = page($jarAdmin, 'from=2025-01-01&to=2025-01-31&group=week');
    $wd = chartData($w['body']);
    ok('C11 the week holding 1 January that began in December is one bar, marked as part of a week', $wd !== null && ($wd['labels'][0] ?? '') === 'Week of 30 Dec 2024 (part)', json_encode($wd['labels'] ?? null));
    ok('C12 grouped by week the chart has the 5 weeks that touch January', $wd !== null && count($wd['labels']) === 5, (string) count($wd['labels'] ?? []));

    head('D. The chart\'s data block equals the table');
    $d = chartData($r['body']);
    ok('D01 the data block is JSON that decodes', $d !== null);
    $sum = 0;
    foreach ($d['datasets'][0]['data'] ?? [] as $v) {
        $sum += (int) $v;
    }
    ok('D02 by month the chart adds up to the card (284)', $sum === 284 && count($d['labels'] ?? []) === 12, (string) $sum);
    ok('D03 line, area and bar are offered; stacked and pie are not without a split, and say why', ($d['kinds']['line']['ok'] ?? false) === true && ($d['kinds']['stacked']['ok'] ?? true) === false && ($d['kinds']['pie']['ok'] ?? true) === false && ($d['kinds']['pie']['why'] ?? '') !== '');
    $t = page($jarAdmin, 'from=2025-01-01&to=2025-12-31&group=type');
    $td = chartData($t['body']);
    $sumT = 0;
    foreach ($td['datasets'][0]['data'] ?? [] as $v) {
        $sumT += (int) $v;
    }
    ok('D04 by service type the bars are the top rows and add up (284)', $sumT === 284, (string) $sumT);
    ok('D05 by service type a pie is offered and a line is not', ($td['kinds']['pie']['ok'] ?? false) === true && ($td['kinds']['line']['ok'] ?? true) === false);
    foreach ([['D06', 'split=type', 'Divine Service'], ['D07', 'split=class', 'Not by class']] as [$id, $split, $label]) {
        $s = page($jarAdmin, 'from=2025-01-01&to=2025-12-31&group=month&' . $split);
        $sd = chartData($s['body']);
        $tot = 0;
        foreach ($sd['datasets'] ?? [] as $set) {
            foreach ($set['data'] as $v) {
                $tot += (int) $v;
            }
        }
        $labels = array_column($sd['datasets'] ?? [], 'label');
        ok($id . ' ' . $split . ': the parts add up to the card (284) and include "' . $label . '"', $tot === 284 && in_array($label, $labels, true) === true, $tot . ' ' . json_encode($labels));
        ok($id . 'b ' . $split . ': stacked and pie are offered', ($sd['kinds']['stacked']['ok'] ?? false) === true && ($sd['kinds']['pie']['ok'] ?? false) === true);
    }
    $cp = page($jarAdmin, 'from=2025-03-01&to=2025-03-31&compare=last-year');
    $cd = chartData($cp['body']);
    $a = array_sum($cd['datasets'][0]['data'] ?? []);
    $b = array_sum($cd['datasets'][1]['data'] ?? []);
    ok('D08 comparing: this March 188 people, March last year 30', $a === 188 && $b === 30, $a . ' / ' . $b);
    ok('D09 comparing: pie, doughnut, stacked and area are not offered, with the reason', ($cd['kinds']['pie']['ok'] ?? true) === false && ($cd['kinds']['stacked']['ok'] ?? true) === false && ($cd['kinds']['area']['ok'] ?? true) === false && str_contains((string) ($cd['kinds']['pie']['why'] ?? ''), 'comparing'));
    ok('D10 the page prints both periods', str_contains($cp['body'], 'compared with') && str_contains($cp['body'], '1 Mar 2024'));
    ok('D11 "Total" is explained under the headcount groups', str_contains($r['body'], 'it is not a group beside "Adults"') || str_contains($r['body'], 'it is not a group beside &quot;Adults&quot;'));
    ok('D12 the table is always drawn by PHP (a heading and rows) and linked from the chart', str_contains($r['body'], 'id="attendance-report-table"') && str_contains($r['body'], 'href="#attendance-report-table"'));
    ok('D13 with no script the page says so in one sentence', str_contains($r['body'], 'The chart needs JavaScript'));
    $empty = page($jarAdmin, 'from=2031-01-01&to=2031-01-31');
    $ed = chartData($empty['body']);
    ok('D14 a period with no records offers no chart type and says so', $empty['status'] === 200 && $ed !== null && ($ed['kinds']['bar']['ok'] ?? true) === false && str_contains($empty['body'], 'No attendance records in these dates'));

    head('E. Who may see it');
    foreach ([['page', 'page'], ['spreadsheet', 'csv']] as [$name, $fn]) {
        $get = $fn === 'page' ? 'page' : 'csv';
        $adm = $get($jarAdmin, 'year=2025');
        $hol = $get($jarHolder, 'year=2025');
        ok('E01 ' . $name . ': an administrator sees it', $adm['status'] === 200);
        ok('E02 ' . $name . ': a holder of the permission sees it', $hol['status'] === 200);
        $mem = $get($jarMember, 'year=2025');
        $oth = $get($jarOther, 'year=2025');
        $non = $get($jarNobody, 'year=2025');
        ok('E03 ' . $name . ': an ordinary member gets the ordinary 404 and no figure', $mem['status'] === 404 && str_contains($mem['body'], '284') === false && str_contains($mem['body'], 'Divine Service') === false, 'HTTP ' . $mem['status']);
        ok('E04 ' . $name . ': another organisation\'s administrator is refused and sees no figure', $oth['status'] !== 200 && str_contains($oth['body'], 'Divine Service') === false, 'HTTP ' . $oth['status']);
        ok('E05 ' . $name . ': a signed-out visitor is not shown it (sent to sign in)', $non['status'] !== 200 && str_contains($non['body'], 'Divine Service') === false, 'HTTP ' . $non['status']);
        $made = req($jarMember, 'GET', '/attendance/report-zzz-not-real');
        ok('E06 ' . $name . ': the member\'s refusal is the same status as an address that does not exist', $mem['status'] === $made['status'], $mem['status'] . ' vs ' . $made['status']);
    }

    head('F. Words are words');
    $bytype = page($jarAdmin, 'from=2025-01-01&to=2025-12-31&group=type');
    ok('F01 the page never holds the type\'s markup raw', str_contains($bytype['body'], '</script><img src=x') === false && str_contains($bytype['body'], '<img src=x onerror') === false);
    ok('F02 the page holds its words, escaped', str_contains($bytype['body'], '&lt;/script&gt;&lt;img src=x onerror=alert(1)&gt;'));
    ok('F03 the data block carries the same words as text', in_array(XSS_NAME, $td['labels'] ?? [], true) === true);
    $cs = csv($jarAdmin, 'from=2025-01-01&to=2025-12-31');
    ok('F04 the spreadsheet holds the words, never as markup that runs (a file)', $cs['status'] === 200 && str_contains($cs['body'], XSS_NAME));
    ok('F05 a cell that starts with = is made harmless', str_contains($cs['body'], "'=1+1") === true && preg_match('/(^|,|\n)"?=1\+1/', $cs['body']) !== 1);

    head('G. Notes and event names never appear');
    foreach (['', 'group=type', 'split=class', 'group=week&from=2025-01-01&to=2025-03-31', 'compare=previous&from=2025-03-01&to=2025-03-31'] as $qs) {
        $g = page($jarAdmin, $qs);
        ok('G01 page ?' . $qs . ': no note, no event name', $g['status'] === 200 && str_contains($g['body'], 'NOTESECRET42') === false && str_contains($g['body'], 'OTHERNOTE77') === false && str_contains($g['body'], 'ANONEVENTNAME') === false);
    }
    ok('G02 spreadsheet: no note, no event name', str_contains($cs['body'], 'NOTESECRET42') === false && str_contains($cs['body'], 'OTHERNOTE77') === false && str_contains($cs['body'], 'ANONEVENTNAME') === false);
    $an = page($jarAdmin, 'from=2025-03-01&to=2025-03-31');
    ok('G03 the anonymous section follows the dates: 3 check-ins in March 2025, not the 1 in 2024', str_contains($an['body'], 'Anonymous check-ins at the door') && preg_match('/<h4 class="mb-0">3<\/h4>\s*<small class="text-muted">Check-ins<\/small>/', $an['body']) === 1);
    ok('G04 it says it is counted on a different basis and is never in the chart, PDF or spreadsheet', str_contains($an['body'], 'never in the chart, the PDF or the spreadsheet of totals'));
    ok('G05 the spreadsheet has no anonymous figure', stripos($cs['body'], 'anonymous') === false);
    $chartJson = chartData($an['body']);
    ok('G06 the chart data holds no anonymous figure', $chartJson !== null && stripos((string) json_encode($chartJson), 'anonymous') === false);

    head('H. No outside host for the chart');
    preg_match_all('/<script\b[^>]*\bsrc="([^"]*)"/', $r['body'], $m);
    $srcs = $m[1];
    $chartTags = array_values(array_filter($srcs, static fn (string $s): bool => stripos($s, 'chart') !== false || str_contains($s, 'attendance-report') === true));
    ok('H01 the page loads the portal\'s own Chart.js and its own script, both from this portal', count($chartTags) === 2 && count(array_filter($chartTags, static fn (string $s): bool => str_starts_with($s, '/assets/') === true)) === 2, json_encode($chartTags));
    ok('H02 the Chart.js tag is the committed 4.6.3 file with its fingerprint', preg_match('#<script src="/assets/vendor/chartjs/chart-4\.6\.3\.umd\.min\.js" integrity="sha384-#', $r['body']) === 1);
    $mine = (string) substr($r['body'], (int) strpos($r['body'], 'data-testid="report-cards"'));
    $mine = (string) preg_replace('#<footer.*#s', '', $mine);
    ok('H03 the report\'s own markup asks no outside host for anything', preg_match('#(?:src|href|action)="https?://#i', $mine) !== 1, (string) (preg_match('#(?:src|href|action)="(https?://[^"]*)#i', $mine, $mm) === 1 ? $mm[1] : ''));
    ok('H04 the data block carries the page\'s nonce', chartData($r['body']) !== null);
    $h5dom = new DOMDocument();
    @$h5dom->loadHTML('<?xml encoding="utf-8"?>' . $mine);
    $h5 = [];
    foreach ((new DOMXPath($h5dom))->query("//@*[starts-with(name(), 'on')]") as $attr) {
        $h5[] = $attr->nodeName;
    }
    ok('H05 no inline event handler anywhere in the report\'s own markup', $h5 === [], implode(',', $h5));
    ok('H06 the links to the spreadsheet, PDF and formats pages are drawn', str_contains($r['body'], 'attendance/report/csv') && str_contains($r['body'], 'attendance/report/pdf') && str_contains($r['body'], 'attendance/report/formats'));

    head('I. The spreadsheet');
    $lines = array_values(array_filter(array_map('trim', explode("\n", str_replace("\xEF\xBB\xBF", '', $cs['body']))), static fn (string $l): bool => $l !== ''));
    $header = str_getcsv($lines[0] ?? '', ',', '"', '');
    ok('I01 the columns are as promised', $header === ['Level', 'Full path', 'Short label', 'Row kind', 'Records', 'Dates', 'Headcount'], json_encode($header));
    $total = 0;
    $kinds = [];
    foreach (array_slice($lines, 1) as $line) {
        $cells = str_getcsv($line, ',', '"', '');
        $kinds[$cells[3] ?? ''] = true;
        if (($cells[0] ?? '') === '1' && ($cells[3] ?? '') === 'total with everything under it') {
            $total += (int) ($cells[6] ?? 0);
        }
    }
    ok('I02 the top rows add up to the plain total (284), as on the page', $total === 284, (string) $total);
    ok('I03 both row kinds are there, so nobody adds them together by mistake', isset($kinds['total with everything under it'], $kinds['directly']));
    ok('I04 another organisation\'s type is not in it', str_contains($cs['body'], 'SECRETFOREIGN') === false);
    $cc = csv($jarAdmin, 'from=2025-03-01&to=2025-03-31&compare=last-year');
    ok('I05 comparing adds the earlier headcount and the change', str_contains($cc['body'], 'Earlier headcount') && str_contains($cc['body'], 'Change percent'));
}

// -----------------------------------------------------------------------------
// the real run
// -----------------------------------------------------------------------------
runChecks();

// =============================================================================
// 🔨 Planted faults, each in the scratch copy and each restored byte for byte
// =============================================================================
head('J. Planted faults');
$scratch = static fn (string $rel): string => $child . $sep . 'web' . $sep . str_replace('/', $sep, $rel);
$original = static fn (string $rel): string => $webSrc . $sep . str_replace('/', $sep, $rel);
$plants = [
    ['the report page\'s gate removed', '_apps/attendance/report.php',
        "if (AttendanceAccess::mayViewTotals(\$mysqli, \$viewerId, \$siteId, App::isAdmin(), App::isRootAdmin()) === false) {", 'if (false) {', ['E03 page', 'E04 page', 'E06 page']],
    ['the spreadsheet\'s gate removed', '_apps/attendance/report/csv.php',
        "if (AttendanceAccess::mayViewTotals(\$mysqli, (int) (\$_SESSION['user_id'] ?? 0), \$siteId, App::isAdmin(), App::isRootAdmin()) === false) {", 'if (false) {', ['E03 spreadsheet', 'E04 spreadsheet', 'E06 spreadsheet']],
    ['records added up instead of counted once', '_core/AttendanceReport.php',
        "\$t['s'] += \$c['s'];", "foreach (\$c['s'] as \$k => \$v) { \$t['s'][\$k . 'x' . \$child] = true; }", ['B02']],
    ['a parent\'s people counted twice', '_core/AttendanceReport.php',
        "\$t['h'] += \$c['h'];", "\$t['h'] += 2 * \$c['h'];", ['B02', 'B04', 'B08', 'B09']],
    ['the organisation test removed from the read', '_core/AttendanceReport.php',
        'WHERE s.`siteID` = ? AND s.`isDeleted` = 0 AND s.`sessionDate` >= ?', 'WHERE ? > 0 AND s.`isDeleted` = 0 AND s.`sessionDate` >= ?', ['A01b', 'A05']],
    ['a deleted record counted', '_core/AttendanceReport.php',
        'AND s.`isDeleted` = 0 AND s.`sessionDate` >= ?', 'AND s.`sessionDate` >= ?', ['A01c', 'A06']],
    ['words written without escaping', '_apps/attendance/report.php',
        "\$e = static fn (mixed \$v): string => htmlspecialchars((string) \$v, ENT_QUOTES, 'UTF-8');", "\$e = static fn (mixed \$v): string => (string) \$v;", ['F01', 'F02']],
    ['the data block\'s tag escaping removed', '_apps/attendance/report.php',
        'JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | ', '', ['F01']],
    ['formula cells not made harmless', '_core/CsvExporter.php',
        "if (strpbrk(\$value[0], \"=+-@\\t\\r\") !== false) {", 'if (false) {', ['F05']],
    ['an outside script added to the page', '_apps/attendance/report.php',
        '<script src="<?php echo htmlspecialchars(\\Portal\\Core\\Asset::url(\'/assets/js/attendance-report.js\'), ENT_QUOTES, \'UTF-8\'); ?>" defer></script>',
        '<script src="<?php echo htmlspecialchars(\\Portal\\Core\\Asset::url(\'/assets/js/attendance-report.js\'), ENT_QUOTES, \'UTF-8\'); ?>" defer></script><script src="https://cdn.example.invalid/chart.js"></script>', ['H01', 'H03']],
    ['a record\'s note added to the spreadsheet\'s path', '_apps/attendance/report/csv.php',
        "'Full path'   => (string) \$r['path']", "'Full path'   => (string) \$r['path'] . (string) (\$GLOBALS['mysqli']->query('SELECT notes FROM tblAttendanceSessions WHERE notes IS NOT NULL LIMIT 1')->fetch_row()[0] ?? '')", ['G02']],
    ['the anonymous section ignores the dates', '_apps/attendance/report.php',
        'AnonymousCheckins::summaryForRange($mysqli, $siteId, $c[\'from\'], $c[\'to\'])', 'AnonymousCheckins::summaryForRange($mysqli, $siteId, \'2024-01-01\', \'2025-12-31\')', ['G03']],
];
foreach ($plants as [$what, $rel, $find, $put, $expectRed]) {
    $file = $scratch($rel);
    $src  = (string) file_get_contents($file);
    if (substr_count($src, $find) !== 1) {
        ok('J00 plant "' . $what . '" could be applied exactly once', false, 'found ' . substr_count($src, $find) . ' times in ' . $rel);
        continue;
    }
    file_put_contents($file, str_replace($find, $put, $src));
    $failedLabels = [];
    $quiet        = true;
    try {
        runChecks();
    } catch (Throwable $t) {
        $failedLabels[] = 'crashed: ' . $t->getMessage();
    }
    $quiet = false;
    $red   = $failedLabels;
    file_put_contents($file, $src);
    $restored = sha1_file($file) === sha1_file($original($rel));
    $missing  = [];
    foreach ($expectRed as $prefix) {
        $hit = false;
        foreach ($red as $label) {
            if (str_starts_with($label, $prefix) === true) {
                $hit = true;
            }
        }
        if ($hit === false) {
            $missing[] = $prefix;
        }
    }
    ok('J01 planted "' . $what . '" turns the named checks red', $missing === [], 'not red: ' . implode(', ', $missing) . ' | red: ' . implode(' / ', array_slice($red, 0, 6)));
    ok('J02 and the file is put back byte for byte', $restored === true);
}
$failedLabels = [];
$quiet        = true;
runChecks();
$quiet = false;
ok('J03 after every plant is restored, every check is green again', $failedLabels === [], implode(' / ', array_slice($failedLabels, 0, 6)));

$phpLog = (string) @file_get_contents($child . $sep . 'php-errors.log');
ok('K01 the server wrote no PHP warning, notice, deprecation or fatal error while all this ran', preg_match('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error)/', $phpLog) !== 1, substr($phpLog, 0, 500));

cleanup();
ok('K00 this test left none of its rows behind', $state['left'] === 0, (string) $state['left']);
echo "\n" . $pass . ' passed, ' . $fail . " failed.\n";
exit($fail === 0 ? 0 : 1);
