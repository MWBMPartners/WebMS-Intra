<?php
// Path: tools/attendance-report-pdf-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The attendance report PDF and its charts 📄 (D-297, package R-4)
 * -----------------------------------------------------------------------------
 * WHAT IT CHECKS, with a real database, a real copy of web/ served over HTTP and
 * the REAL dompdf making REAL PDFs that are then read back with `pdftotext` and
 * turned into pictures with `pdftoppm`:
 *   A  the chart drawing class on its own: deterministic, safe against typed
 *      words, a polygon (never an arc) for every slice, no <text> in a picture.
 *   B  who may ask: a visitor is sent to sign in, an ordinary member, and an
 *      account that belongs to another organisation, get no PDF; only an
 *      administrator of the organisation does.
 *   C  every ready-made format, and an organisation's own (A4 and Letter, both
 *      ways round, every kind of section), makes a PDF whose words contain the
 *      figures worked out by hand from the fixture and the accented names, and
 *      whose pictures really show chart colours (a chart that did not draw
 *      leaves white, with no error anywhere).
 *   D  what must NEVER be in it: a marker word planted in a record's Notes, in
 *      an event's name, in another organisation's type name and in its figures
 *      is searched for in the bytes (and in the text) and must be absent; an
 *      "Other" record is listed as "Other".
 *   E  refusals in words: an unknown, switched-off or another organisation's
 *      format; a bad date; a range too long; a headcount list over 600 lines.
 *   F  nothing is stored: no new file anywhere under the scratch copy's
 *      _uploads or elsewhere in web/ after all of it.
 *   G  with dompdf taken away the same report comes back as a page to print;
 *      with PHP's `xml` extension off (the drawing needs it) the PDF is made
 *      WITHOUT charts and says so.
 *   H  broken on purpose: Notes leaking into the list, one record counted
 *      twice, the charts missing, an outside address in the page, a slice
 *      drawn as an arc, words put inside the picture, the access gate removed,
 *      and the PDF written to disk. Each is planted in the scratch copy, the
 *      check that should notice is required to go red, and the file is put back
 *      byte for byte.
 *
 * WHAT IT CANNOT DO: judge whether a report LOOKS good (the pictures were
 * looked at by a person while it was built); run two administrators at once;
 * prove a page of paper size to the millimetre.
 *
 * REFUSES (never silently passes) without dompdf, pdftotext, pdftoppm, gd,
 * curl or proc_open.
 *
 * Its made-up people are numbered 941201 to 941299; its made-up organisation is
 * found by its key. All are removed at the start and at the end.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_attpdf SELFTEST_DOMPDF_DIR=/somewhere/dompdf \
 *             php tools/attendance-report-pdf-selftest.php
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

const U_MEMBER   = 941201; // an ordinary member of the default organisation
const U_ORGADM   = 941202; // an administrator of the default organisation
const U_OUTSIDER = 941203; // an administrator of ANOTHER organisation, member of none here


function refuse(string $why): never
{
    echo "REFUSED — {$why}. Nothing more was checked, and this run fails.\n";
    exit(1);
}
$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes rows");
}
foreach (['curl_init', 'proc_open', 'imagecreatefrompng'] as $needed) {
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
$port    = ($portRaw === false || $portRaw === '') ? 9151 : (int) $portRaw;
if ($port < 1024 || $port > 65535) {
    refuse('SELFTEST_WEB_PORT must be between 1024 and 65535');
}

mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
$creds = [
    'db_host' => getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    'db_user' => getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    'db_pass' => getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    'db_name' => $dbName,
    'db_port' => getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306,
];
$db = new mysqli($creds['db_host'], $creds['db_user'], $creds['db_pass'], $creds['db_name'], $creds['db_port']);
$db->set_charset('utf8mb4');

$dompdfDir = (string) getenv('SELFTEST_DOMPDF_DIR');
if ($dompdfDir === '') {
    // Not given: fetch it once into the scratch parent, the way the package
    // build does. The PDFs are really made, so there is no running without it.
    $dompdfDir = $parent . $sep . 'attendance-report-pdf-selftest-dompdf' . $sep . 'dompdf';
    if (is_readable($dompdfDir . $sep . 'autoload.inc.php') === false) {
        passthru('bash ' . escapeshellarg($repo . $sep . 'tools' . $sep . 'download-dompdf.sh') . ' ' . escapeshellarg($dompdfDir) . ' > /dev/null');
    }
}
if (is_readable($dompdfDir . $sep . 'autoload.inc.php') === false) {
    refuse("dompdf could not be found or downloaded (looked in '{$dompdfDir}'). Set SELFTEST_DOMPDF_DIR to a folder made by bash tools/download-dompdf.sh <folder>");
}
ini_set('memory_limit', '512M');

$pass = 0;
$fail = 0;

function ok(string $label, bool $passed, string $detail = ''): void
{
    global $pass, $fail;
    if ($passed === true) {
        $pass++;
        echo 'PASS — ' . $label . "\n";

        return;
    }
    $fail++;
    echo 'FAIL — ' . $label . ($detail === '' ? '' : "\n        " . $detail) . "\n";
}

function head(string $text): void
{
    echo "\n=== " . $text . " ===\n";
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


$state = ['proc' => null, 'child' => '', 'token' => bin2hex(random_bytes(16)), 'settings' => [], 'started' => false, 'cleaned' => false];
$child = $parent . $sep . 'arp-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.arp-selftest-owner', $state['token']);

function portAnswers(int $port): bool
{
    $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorText, 0.5);
    if (is_resource($socket) === true) {
        fclose($socket);

        return true;
    }

    return false;
}

function stopServer(): void
{
    global $state, $port;
    if (is_resource($state['proc']) === false) {
        return;
    }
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
    $until         = microtime(true) + 5;
    while (portAnswers($port) === true && microtime(true) < $until) {
        usleep(50000);
    }
}


// =============================================================================
// THE MADE-UP WORLD
// =============================================================================
$tag = 'arp' . getmypid();
function removeWorld(): void
{
    global $db;
    $sites = [];
    foreach (q("SELECT `siteID` FROM `tblSites` WHERE `siteKey` LIKE 'arp-%'") as $r) {
        $sites[] = (int) $r['siteID'];
    }
    q("DELETE FROM `tblAttendanceReportFormats` WHERE `updatedByID` BETWEEN 941201 AND 941299 OR `siteID` IN (" . implode(',', array_merge([0], $sites)) . ')');
    $own = "`createdByID` BETWEEN 941201 AND 941299 OR `siteID` IN (" . implode(',', array_merge([0], $sites)) . ')';
    q("DELETE FROM `tblAttendanceCounts` WHERE `sessionID` IN (SELECT `sessionID` FROM `tblAttendanceSessions` WHERE {$own})");
    q("DELETE FROM `tblAttendanceSessions` WHERE {$own}");
    q("DELETE FROM `tblAttendanceServiceTypes` WHERE `typeSlug` LIKE 'arp-%'");
    q('DELETE FROM `tblEvents` WHERE `eventID` BETWEEN 941301 AND 941399');
    q('DELETE FROM `tblActivityLogs` WHERE `userID` BETWEEN 941201 AND 941299');
    q('DELETE FROM `tblUserSites` WHERE `userID` BETWEEN 941201 AND 941299');
    q('DELETE FROM `tblLocalAccounts` WHERE `userID` BETWEEN 941201 AND 941299');
    q('DELETE FROM `tblUsers` WHERE `userID` BETWEEN 941201 AND 941299');
    if ($sites !== []) {
        q('DELETE FROM `tblSites` WHERE `siteID` IN (' . implode(',', $sites) . ')');
    }
}
function cleanup(): void
{
    global $state;
    if ($state['cleaned'] === true) {
        return;
    }
    $state['cleaned'] = true;
    stopServer();
    stopServer2();
    if ($state['started'] === true) {
        try {
            foreach ($state['settings'] as $key => $before) {
                q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ?', 'si', [$before['settingValue'], (int) $before['settingID']]);
            }
            removeWorld();
        } catch (Throwable $e) {
            echo 'FAIL — the clean-up could not put the database back: ' . $e->getMessage() . "\n";
        }
    }
    $child = (string) $state['child'];
    if ($child !== '' && is_link($child) === false && @file_get_contents($child . DIRECTORY_SEPARATOR . '.arp-selftest-owner') === $state['token']) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
}
register_shutdown_function('cleanup');
$state['proc2'] = null;
function stopServer2(): void
{
    global $state;
    if (is_resource($state['proc2']) === true) {
        proc_terminate($state['proc2'], 9);
        proc_close($state['proc2']);
        $state['proc2'] = null;
    }
}

if (portAnswers($port) === true || portAnswers($port + 1) === true) {
    refuse("something already answers on port {$port} or " . ($port + 1) . '; this test never drives a server it did not start');
}
$wanted = ['multisite.enabled' => 'false', 'portal.maintenance.active' => '0'];
foreach ($wanted as $key => $value) {
    $rows = q('SELECT `settingID`, `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
    if (count($rows) !== 1) {
        refuse("the database must hold exactly one portal-wide row for the setting {$key} (found " . count($rows) . ')');
    }
    $state['settings'][$key] = $rows[0];
}
$state['started'] = true;
removeWorld();
foreach ($wanted as $key => $value) {
    q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ?', 'si', [$value, (int) $state['settings'][$key]['settingID']]);
}
foreach (['pdftotext', 'pdftoppm'] as $program) {
    if (trim((string) shell_exec('command -v ' . $program)) === '') {
        refuse("{$program} is not installed (poppler-utils): the words and pictures inside the PDFs cannot be read back");
    }
}

q("INSERT INTO `tblSites` (`siteName`, `siteKey`, `isActive`) VALUES ('Other organisation ZQFOREIGN9902', 'arp-other-{$tag}', 1)");
$site2 = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];

$people = [
    'member'   => [U_MEMBER, 0, 1, true],
    'orgadm'   => [U_ORGADM, 1, 1, true],
    'outsider' => [U_OUTSIDER, 1, $site2, true],
];
$password = bin2hex(random_bytes(12)) . 'Aa1!';
$hash     = password_hash($password, PASSWORD_DEFAULT);
foreach ($people as $who => [$id, $siteAdmin, $inSite, $isMember]) {
    q('INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`) VALUES (?, ?, ?, 1, 0, 0)', 'iss', [$id, 'Selftest Report ' . $who, $who . '.arp@selftest.invalid']);
    q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$id, $inSite, $siteAdmin]);
    q('INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$id, 'selftest-arp-' . $who, $hash]);
}

function addType(int $site, ?int $parent, string $name, string $slug, ?string $age = null): int
{
    global $tag;
    q('INSERT INTO `tblAttendanceServiceTypes` (`siteID`, `parentID`, `typeName`, `typeSlug`, `sortOrder`, `isActive`, `ageGroup`) VALUES (?, ?, ?, ?, ?, 1, ?)', 'iissis', [$site, $parent, $name, 'arp-' . $slug . '-' . $tag, 1, $age]);

    return (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
}
function addSession(int $site, int $type, string $day, array $lines, ?string $notes = null, ?int $event = null, int $deleted = 0): int
{
    q('INSERT INTO `tblAttendanceSessions` (`siteID`, `serviceTypeID`, `sessionDate`, `isDeleted`, `notes`, `eventID`, `createdByID`) VALUES (?, ?, ?, ?, ?, ?, 941202)', 'iisisi', [$site, $type, $day, $deleted, $notes, $event]);
    $id = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
    foreach ($lines as $n => [$label, $head, $class]) {
        q('INSERT INTO `tblAttendanceCounts` (`sessionID`, `groupLabel`, `headcount`, `classTypeID`, `sortOrder`) VALUES (?, ?, ?, ?, ?)', 'isiii', [$id, $label, $head, $class, $n]);
    }

    return $id;
}
const NOTE_A = 'ZQNOTE7731';
const NOTE_O = 'ZQOTHER4410';
const EVENT_N = 'ZQEVENT5519';
const FOREIGN = 'ZQFOREIGN9902';
$MARKERS = [NOTE_A, NOTE_O, EVENT_N, FOREIGN, '77777'];

q('INSERT INTO `tblEvents` (`eventID`, `siteID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `isAllDay`, `timezone`, `status`, `isPublic`) VALUES (941301, 1, ?, ?, ?, ?, 1, ?, ?, 0)', 'ssssss', [EVENT_N . ' social', 'selftest-arp-941301', '2019-04-18 00:00:00', '2019-04-18 23:59:00', 'Europe/London', 'published']);
$ss      = addType(1, null, 'Sabbath School', 'ss');
$youth   = addType(1, $ss, 'Youth / Young Adult', 'youth', 'youth');
$kids    = addType(1, $ss, 'Kids', 'kids', 'children');
$worship = addType(1, null, 'Łódź Worship', 'worship');
$other   = addType(1, null, 'Other', 'other');
$foreign = addType($site2, null, 'Secret ' . FOREIGN, 'foreign');
// 2019 is long past, so no relative "last month" or "this year" can reach it.
addSession(1, $ss, '2019-03-07', [['Adults', 30, $youth], ['Children', 20, $kids]]);          // ONE record, a count for each class
addSession(1, $youth, '2019-03-14', [['Adults', 40, null]]);
addSession(1, $worship, '2019-03-08', [['Adults', 100, null], ['Children', 25, null]]);
addSession(1, $worship, '2019-04-12', []);
addSession(1, $other, '2019-04-18', [['Adults', 15, null]], NOTE_O . ' something typed by a person', 941301);
addSession(1, $ss, '2019-05-02', [['Adults', 60, null]], NOTE_A . ' a private remark');
addSession(1, $worship, '2019-03-20', [['Adults', 999, null]], null, null, 1);               // deleted: must not count
addSession($site2, $foreign, '2019-03-07', [['Adults', 77777, null]]);                        // another organisation's
$retired = addType(1, null, 'Retired Evening', 'retired');
addSession(1, $retired, '2019-01-10', [['Adults', 500, null]]);                               // ONLY the earlier period has people at this type
// Relative to the real clock, for the ready-made formats whose dates are "last month" and "this year".
$lastMonth = (new DateTimeImmutable('first day of last month', new DateTimeZone('UTC')))->format('Y-m-10');
addSession(1, $worship, $lastMonth, [['Adults', 33, null]]);
addSession(1, $ss, gmdate('Y') . '-01-02', [['Adults', 11, null]]);

// The scratch copy of web/, with a throwaway connection file and key.
mkdir($child . $sep . 'web', 0700);
$copied = 0;
$tree   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($webSrc, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($tree as $path => $info) {
    $rel = substr((string) $path, strlen($webSrc) + 1);
    if (in_array(explode($sep, $rel)[0], ['_auth_keys', '_uploads', '_backups', '_libraries', '.channel'], true) === true) {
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
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\n// Written by tools/api-description-access-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

$router = <<<'ROUTER'
<?php
// Written by tools/api-description-access-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Arp-Selftest: __TOKEN__');
$root = (string) realpath((string) $_SERVER['DOCUMENT_ROOT']);
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (preg_match('#(^|/)\.(?!well-known)#', $uri) === 1) { http_response_code(403); exit('403'); }
if (preg_match('#\.(php\d?|phtml|phar)$#i', $uri) === 1 && in_array($uri, ['/index.php', '/api-docs/index.php', '/error.php'], true) === false) { http_response_code(404); exit('404'); }
// Apache answers /api-docs/ with that folder's OWN index.php and never hands it to the portal's index.php.
// Any other spelling, /api-docs// for one, falls through to index.php: the way a server that hands every
// address to the front controller reaches the same page.
if ($uri === '/api-docs' || $uri === '/api-docs/') { $uri = '/api-docs/index.php'; }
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
// The scratch copy gets dompdf, so the PDF address can really make one.
function copyTree(string $from, string $to): void
{
    mkdir($to, 0700, true);
    $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($tree as $path => $info) {
        $target = $to . DIRECTORY_SEPARATOR . substr((string) $path, strlen($from) + 1);
        $info->isDir() === true ? mkdir($target, 0700, true) : copy((string) $path, $target);
    }
}
$library = $child . $sep . 'web' . $sep . '_libraries' . $sep . 'dompdf';
copyTree(rtrim($dompdfDir, $sep), $library);

$env = getenv();
unset($env['PHP_CLI_SERVER_WORKERS'], $env['PORTAL_ENV']);
$state['proc'] = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log', '-d', 'log_errors=1',
        '-d', 'display_errors=1', '-d', 'html_errors=0', '-d', 'opcache.enable=0', '-d', 'memory_limit=512M', '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php'],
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
echo 'server on port ' . $port . ', PHP ' . PHP_VERSION . ', database ' . (string) q('SELECT VERSION() AS v')[0]['v'] . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";

/**
 * One real HTTP request. Redirects are never followed. An answer without this run's header came from
 * One real HTTP request. Redirects are never followed. An answer without this run's header came from
 * somewhere else and is returned as status -1.
 *
 * @param list<string> $headers
 * @return array{status:int, location:string, body:string, head:string}
 */
function req(string $jar, string $method, string $path, ?array $post = null, array $headers = []): array
{
    global $port, $state;
    $usePort = (int) ($GLOBALS['curPort'] ?? $port);
    $handle = curl_init('http://127.0.0.1:' . $usePort . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_HTTPHEADER => array_merge(['Expect:', 'Accept-Language: en'], $headers),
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
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($handle), 'head' => ''];
    }
    $headSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $head     = substr((string) $raw, 0, $headSize);
    if (preg_match('/^X-Arp-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
        return ['status' => -1, 'location' => '', 'body' => 'an answer without this run\'s header', 'head' => ''];
    }

    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S+)\s*$/mi', $head, $l) === 1 ? $l[1] : '',
        'body'     => substr((string) $raw, $headSize),
        'head'     => $head,
    ];
}

function said(array $answer): string
{
    return 'HTTP ' . $answer['status'] . ($answer['location'] === '' ? '' : ' to ' . $answer['location']) . '; first bytes ' . json_encode(substr(trim($answer['body']), 0, 80));
}

function signIn(string $who): array
{
    global $child, $sep, $password;
    $jar  = $child . $sep . 'jar-' . $who . '.txt';
    $form = req($jar, 'GET', '/login');
    $tok  = preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $form['body'], $m) === 1 ? $m[1] : '';
    $in   = req($jar, 'POST', '/login', ['csrf_token' => $tok, 'username' => 'selftest-arp-' . $who, 'password' => $password]);

    return ['jar' => $jar, 'answer' => $in, 'in' => $in['status'] === 302 && str_contains($in['location'], 'login') === false];
}
$jars = ['visitor' => ''];
foreach (array_keys($people) as $who) {
    $in = signIn($who);
    if ($in['in'] === false) {
        refuse('could not sign in the made-up ' . $who . ': ' . said($in['answer']));
    }
    $jars[$who] = $in['jar'];
}

// =============================================================================
// HELPERS FOR READING A PDF BACK
// =============================================================================
$isPdf = static fn (array $a): bool => $a['status'] === 200 && str_starts_with($a['body'], '%PDF-') && preg_match('/^Content-Type:\s*application\/pdf/mi', $a['head']) === 1;
$has   = static fn (array $a, string $words): bool => str_contains($a['body'], $words);

function scratchFile(string $suffix): string
{
    global $child, $sep;

    return $child . $sep . 'work-' . bin2hex(random_bytes(6)) . $suffix;
}
/** The words in a PDF, as pdftotext reads them, every run of spaces and line breaks made one space. */
function pdfText(string $bytes): string
{
    $file = scratchFile('.pdf');
    file_put_contents($file, $bytes);
    $text = (string) shell_exec('pdftotext -layout -enc UTF-8 ' . escapeshellarg($file) . ' - 2>/dev/null');
    @unlink($file);

    return trim((string) preg_replace('/\s+/u', ' ', $text));
}
function pdfPages(string $bytes): int
{
    return (int) preg_match_all('#/Type\s*/Page\b#', $bytes);
}
/**
 * How many pixels, on all pages, are close to each colour. A chart that did not
 * draw leaves white and no error anywhere, so only looking finds it.
 *
 * @param list<string> $hexes
 * @return array<string, int>
 */
function pdfColours(string $bytes, array $hexes): array
{
    $file = scratchFile('.pdf');
    $base = scratchFile('-page');
    file_put_contents($file, $bytes);
    shell_exec('pdftoppm -r 50 -png ' . escapeshellarg($file) . ' ' . escapeshellarg($base) . ' 2>/dev/null');
    $count = array_fill_keys($hexes, 0);
    foreach ((array) glob($base . '*.png') as $png) {
        $im = imagecreatefrompng((string) $png);
        if ($im === false) {
            continue;
        }
        $w = imagesx($im);
        $h = imagesy($im);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($im, $x, $y);
                $r = ($c >> 16) & 255;
                $g = ($c >> 8) & 255;
                $b = $c & 255;
                foreach ($hexes as $hex) {
                    if (abs($r - hexdec(substr($hex, 1, 2))) <= 14 && abs($g - hexdec(substr($hex, 3, 2))) <= 14 && abs($b - hexdec(substr($hex, 5, 2))) <= 14) {
                        $count[$hex]++;
                    }
                }
            }
        }
        unset($im);
        @unlink((string) $png);
    }
    @unlink($file);

    return $count;
}
function filesUnder(string $dir): array
{
    global $sep;
    $out = [];
    $it  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $path => $info) {
        $rel = substr((string) $path, strlen($dir) + 1);
        if (str_starts_with($rel, '_libraries') === false) {
            $out[$rel] = true;
        }
    }
    ksort($out);

    return array_keys($out);
}

$B       = '/attendance/report/pdf';
$range   = 'from=2019-03-01&to=2019-05-31';
$adm     = $jars['orgadm'];
$webCopy = $child . $sep . 'web';
$filesBefore = filesUnder($webCopy);
$palette = ['#257de0', '#f47230', '#00b894'];
$markersIn = static function (string $text, string $raw) use ($MARKERS): array {
    $found = [];
    foreach ($MARKERS as $m) {
        if (str_contains($text, $m) === true || str_contains($raw, $m) === true) {
            $found[] = $m;
        }
    }

    return $found;
};

// =============================================================================
// A. THE DRAWING CLASS ON ITS OWN
// =============================================================================
head('A. The chart drawing class');
require_once $repo . $sep . 'web' . $sep . '_core' . $sep . 'AttendanceCharts.php';
use Portal\Core\AttendanceCharts as Ch;
$labels = ['Jan <b>x</b>', 'Feb "q"', 'Łódź'];
$series = [['name' => 'One & <i>two</i>', 'values' => [5, 0, 12]], ['name' => 'Two', 'values' => [3, 9, 1]]];
foreach (Ch::KINDS as $kind) {
    $one = Ch::draw($kind, $labels, $series);
    $two = Ch::draw($kind, $labels, $series);
    ok("A {$kind}: the same figures give the same bytes twice", $one === $two && $one !== '');
    $svg = preg_match('#data:image/svg\+xml;base64,([A-Za-z0-9+/=]+)#', $one, $m) === 1 ? (string) base64_decode($m[1], true) : '';
    ok("A {$kind}: the picture holds no <text> and no arc, only shapes", $svg !== '' && str_contains($svg, '<text') === false && preg_match('/\sd="[^"]*[Aa]\s*[\d.]/', $svg) !== 1 && str_contains($svg, '<path') === false, substr($svg, 0, 120));
    ok("A {$kind}: typed words are escaped, never markup", str_contains($one, '<b>x</b>') === false && str_contains($one, '<i>two</i>') === false);
}
$pieSvg = (string) base64_decode(preg_match('#base64,([^"]+)"#', Ch::draw('pie', ['a', 'b'], [['name' => 'x', 'values' => [10, 10]]]), $pm) === 1 ? $pm[1] : '', true);
ok('A a two-slice pie has at least 90 points on each half', preg_match_all('/<polygon points="([^"]+)"/', $pieSvg, $polys) === 2 && count(explode(' ', $polys[1][0])) >= 90);
ok('A nothing to chart gives one plain sentence', str_contains(Ch::draw('bar', ['a'], [['name' => 'x', 'values' => [0]]]), 'There is nothing to chart'));
ok('A more than seven parts fold the rest into "Other (n types)"', array_column(Ch::foldTail(array_map(static fn (int $i): array => ['name' => 'p' . $i, 'values' => [$i]], range(1, 10))), 'name')[7] === 'Other (3 types)');

// =============================================================================
// B. WHO MAY ASK
// =============================================================================
head('B. Who may ask');
$a = req('', 'GET', $B . '?format=by-service-type&' . $range);
ok('B a visitor is sent to sign in and gets no PDF', $a['status'] === 302 && str_contains($a['location'], 'login') && str_contains($a['body'], '%PDF-') === false, said($a));
$made = req($jars['member'], 'GET', '/attendance/report/zz-not-here');
$a    = req($jars['member'], 'GET', $B . '?format=by-service-type&' . $range);
ok('B an ordinary member gets the ordinary "page not found", the same as an address that does not exist', $a['status'] === 404 && $made['status'] === 404 && str_contains($a['body'], '%PDF-') === false && str_contains($a['body'], 'format') === false, said($a));
$a = req($jars['outsider'], 'GET', $B . '?format=by-service-type&' . $range);
ok('B an administrator of ANOTHER organisation gets no PDF of this one', $a['status'] !== 200 && str_contains($a['body'], '%PDF-') === false && str_contains($a['body'], 'ZQ') === false, said($a));
$a = req($adm, 'GET', $B . '?format=by-service-type&' . $range);
ok('B an administrator of the organisation gets a PDF', $isPdf($a) === true, said($a));
ok('B it is a download with a safe name, kept private and never cached', preg_match('/^Content-Disposition:\s*attachment; filename="attendance-report-2019-03-01-to-2019-05-31\.pdf"/mi', $a['head']) === 1 && preg_match('/^Cache-Control:.*no-store/mi', $a['head']) === 1 && preg_match('/^X-Content-Type-Options:\s*nosniff/mi', $a['head']) === 1, $a['head']);

// =============================================================================
// C. THE FORMATS
// =============================================================================
head('C. Every ready-made format');
require_once $repo . $sep . 'web' . $sep . '_core' . $sep . 'AttendanceReportFormats.php';
use Portal\Core\AttendanceReportFormats as F;
$readyMade = ['by-service-type', 'by-class-and-age-group', 'two-periods', 'several-years', 'headcount-list', 'monthly-summary', 'year-at-a-glance'];
$texts = [];
foreach ($readyMade as $key) {
    $a = req($adm, 'GET', $B . '?format=' . $key . '&' . $range);
    $t = $isPdf($a) === true ? pdfText($a['body']) : '';
    $texts[$key] = $t;
    ok("C {$key}: a PDF of at least one page, with a title, page numbers and the organisation's name", $isPdf($a) === true && pdfPages($a['body']) >= 1 && str_contains($t, 'Page 1') && str_contains($t, 'Made on') && str_contains($t, 'Portal'), said($a) . ' ' . substr($t, 0, 120));
    ok("C {$key}: the accented name Łódź survives, and no marker, no other organisation's name or figure is in it", ($key === 'by-class-and-age-group' || str_contains($t, 'Łódź') || in_array($key, ['monthly-summary', 'year-at-a-glance', 'two-periods', 'several-years'], true)) && $markersIn($t, $a['body']) === [], implode(',', $markersIn($t, $a['body'])));
}
$t = $texts['by-service-type'];
ok('C by-service-type: Sabbath School row is 3 records, 3 dates, headcount 150, averages 50.0 and 50.0, counted once though one record has two class lines', preg_match('/Sabbath School \(SS\) 3 3 150 50\.0 50\.0/', $t) === 1, substr($t, 0, 600));
ok('C by-service-type: the child sits under its parent and Łódź Worship has 2 records and 125', str_contains($t, 'Youth / Young Adult') && preg_match('/Łódź Worship[^0-9]*2 2 125/u', $t) === 1, substr($t, 0, 700));
ok('C by-service-type: the "not by class" row keeps the rows adding up', str_contains($t, 'Sabbath School, not by class'));
$t = $texts['headcount-list'];
ok('C headcount-list: a line for each record, "SS: Youth / Young Adult" for a class, "Other" as just Other, 6 records and 290 in all', str_contains($t, 'SS: Youth / Young Adult') && preg_match('/Other\b/', $t) === 1 && str_contains($t, '6 records 290'), substr($t, 0, 700));
ok('C headcount-list: each record once (the record with two class lines is one line)', substr_count($t, '7 March 2019') === 1 && substr_count($t, '14 March 2019') === 1, '7 March x' . substr_count($t, '7 March 2019'));
ok('C headcount-list: the deleted record (999) and the one of another organisation (77777) are not counted', str_contains($t, '999') === false && str_contains($t, '77777') === false);
$t = $texts['by-class-and-age-group'];
ok('C by-class-and-age-group: age groups Youth 70, Children 20 and "No age group" 200; classes Youth 70, Kids 20, "Not by class" 200', preg_match('/Youth 70/', $t) === 1 && preg_match('/Children 20/', $t) === 1 && str_contains($t, 'No age group 200') && str_contains($t, 'Not by class 200'), substr($t, 0, 900));
$t = $texts['two-periods'];
ok('C two-periods: both date ranges are printed in full and the change is in words', str_contains($t, '1 March 2019 to 31 May 2019') && str_contains($t, '1 December 2018 to 28 February 2019') && str_contains($t, 'no earlier figure'), substr($t, 0, 700));
ok('C monthly-summary and year-at-a-glance: relative to today, and made with their figures (33 last month, 11 in January)', str_contains($texts['monthly-summary'], '33') && str_contains($texts['year-at-a-glance'], 'year at a glance') && preg_match('/\\b11\\b/', $texts['year-at-a-glance']) === 1, substr($texts['monthly-summary'], 0, 300));

head('C. The pictures really show charts');
$a = req($adm, 'GET', $B . '?format=by-service-type&' . $range);
$px = pdfColours($a['body'], $palette);
ok('C by-service-type: the bar chart drew (the first chart colour is on the page)', $px[$palette[0]] >= 100, json_encode($px));
$a  = req($adm, 'GET', $B . '?format=by-class-and-age-group&' . $range);
$px = pdfColours($a['body'], $palette);
ok('C by-class-and-age-group: the doughnut drew all three slices (a missing arc leaves white)', $px[$palette[0]] >= 20 && $px[$palette[1]] >= 20 && $px[$palette[2]] >= 20, json_encode($px));
$a  = req($adm, 'GET', $B . '?format=several-years&' . $range);
$px = pdfColours($a['body'], $palette);
ok('C several-years: its charts drew', $px[$palette[0]] >= 50, json_encode($px));

head('C. An organisation\'s own formats, every section, both papers, both ways round');
$every = [
    ['type' => 'cards', 'heading' => 'Figures ŁÓDŹ'], ['type' => 'chart-time', 'heading' => 'Stacked by type', 'chart' => 'stacked', 'group' => 'month', 'split' => 'type'],
    ['type' => 'chart-time', 'heading' => 'Pie by class', 'chart' => 'pie', 'group' => 'month', 'split' => 'class'], ['type' => 'chart-time', 'heading' => 'Weeks', 'chart' => 'line', 'group' => 'week'],
    ['type' => 'chart-time', 'heading' => 'Area', 'chart' => 'area', 'group' => 'month'], ['type' => 'chart-type', 'heading' => 'Doughnut by type', 'chart' => 'doughnut'], ['type' => 'tree', 'heading' => 'Tree'],
    ['type' => 'classes', 'heading' => 'Classes', 'chart' => 'bar'], ['type' => 'age-groups', 'heading' => 'Ages', 'chart' => 'pie'],
    ['type' => 'comparison', 'heading' => 'Against before', 'chart' => 'line', 'compare' => 'previous'], ['type' => 'headcount-groups', 'heading' => 'Groups'], ['type' => 'headcount-list', 'heading' => 'List'],
];
$ownIds = [];
foreach ([['A4', 'portrait'], ['A4', 'landscape'], ['Letter', 'portrait'], ['Letter', 'landscape']] as [$paper, $way]) {
    $saved = F::saveOwn($db, 1, U_ORGADM, 0, 0, "Own {$paper} {$way}", ['title' => "Own report {$paper} {$way} ŁÓDŹ", 'intro' => "Introduction with <b>markup</b> & accents: Łódź.", 'paper' => $paper, 'orientation' => $way, 'logo' => false, 'dates' => 'as-asked', 'sections' => $every]);
    ok("C an own {$paper} {$way} format with every kind of section saves", $saved['ok'] === true, json_encode($saved));
    $ownIds[$paper . $way] = (int) $saved['formatID'];
    $a = req($adm, 'GET', $B . '?format=' . $saved['formatID'] . '&' . $range . '&compare=none');
    $t = $isPdf($a) === true ? pdfText($a['body']) : '';
    preg_match('#/MediaBox\s*\[\s*[\d.]+\s+[\d.]+\s+([\d.]+)\s+([\d.]+)#', $a['body'], $bx);
    $wantW = $paper === 'Letter' ? ($way === 'landscape' ? 792.0 : 612.0) : ($way === 'landscape' ? 841.89 : 595.28);
    ok("C the own {$paper} {$way} format makes a PDF on that paper", $isPdf($a) === true && abs((float) ($bx[1] ?? 0) - $wantW) < 1.0, said($a) . ' box ' . ($bx[1] ?? '?'));
    ok("C {$paper} {$way}: its title, the accents, the typed markup as plain words, and every section heading", str_contains($t, 'Own report ' . $paper . ' ' . $way . ' ŁÓDŹ') && str_contains($t, '<b>markup</b>') && str_contains($t, 'Doughnut by type') && str_contains($t, 'Against before') && str_contains($t, 'Groups') && str_contains($t, 'List') && $markersIn($t, $a['body']) === [], substr($t, 0, 300));
}
$px = pdfColours(req($adm, 'GET', $B . '?format=' . $ownIds['A4portrait'] . '&' . $range)['body'], $palette);
ok('C the own format with every chart kind drew all three first colours', $px[$palette[0]] >= 100 && $px[$palette[1]] >= 50 && $px[$palette[2]] >= 20, json_encode($px));

head('C. "As on screen"');
$a = req($adm, 'GET', $B . '?format=as-screen&' . $range);
ok('C "As on screen" starts switched off: asking for it is refused in words, as for a format that does not exist', $a['status'] === 404 && str_contains($a['body'], 'That report format is not available') && str_contains($a['body'], '%PDF-') === false, said($a));
ok('C the form-token-free address also refuses a format sent as a list', req($adm, 'GET', $B . '?format[]=x&' . $range)['status'] === 404);
F::setBuiltInActive($db, 1, U_ORGADM, 'as-screen', true);
$a = req($adm, 'GET', $B . '?format=as-screen&chart=line&' . $range);
ok('C switched on, it makes a PDF', $isPdf($a) === true, said($a));
$a = req($adm, 'GET', $B . '?format=as-screen&chart=pie&' . $range);
$t = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('C a pie asked for where the figures are not split is drawn as bars, and the page says so', str_contains($t, 'Shown as bars because the figures are not split'), substr($t, 0, 300));

// What the report PAGE really sends: the form's own hidden fields, and the keys the legend would switch off.
/** @return array{fields: array<string,string>, keys: list<string>} */
function pageSends(string $jar, string $query): array
{
    $r    = req($jar, 'GET', '/attendance/report?' . $query);
    $form = preg_match('#<form[^>]*data-testid="report-pdf-form".*?</form>#s', $r['body'], $fm) === 1 ? $fm[0] : '';
    $f    = [];
    if (preg_match_all('#<input type="hidden" name="([^"]+)" value="([^"]*)"#', $form, $mm, PREG_SET_ORDER) > 0) {
        foreach ($mm as $x) {
            $f[html_entity_decode($x[1])] = html_entity_decode($x[2]);
        }
    }
    $keys = [];
    if (preg_match('#<script type="application/json" id="attendance-report-data"[^>]*>(.*?)</script>#s', $r['body'], $d) === 1) {
        $j = json_decode($d[1], true);
        foreach ($j['datasets'] ?? [] as $ds) {
            $keys[] = (string) $ds['key'];
        }
    }

    return ['fields' => $f, 'keys' => $keys];
}

head('C. "As on screen" matches the page (grouping, split, comparison, hidden series)');
$q1  = 'from=2019-03-01&to=2019-05-31&group=week&split=type&compare=last-year';
$ps  = pageSends($adm, $q1);
ok('C the page form carries the page\'s grouping, split and comparison', ($ps['fields']['group'] ?? '') === 'week' && ($ps['fields']['split'] ?? '') === 'type' && ($ps['fields']['compare'] ?? '') === 'last-year', json_encode($ps['fields']));
$a  = req($adm, 'GET', $B . '?' . http_build_query($ps['fields'] + ['format' => 'as-screen', 'chart' => 'bar', 'useDates' => '1']));
$t  = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('C the "as on screen" PDF of a weekly, compared page is by WEEK and compares', str_contains($t, 'Week of') && str_contains($t, 'Compared with') && str_contains($t, '1 March 2018 to 31 May 2018'), substr($t, 0, 400));
ok('C ... and does not say the figures are unsplit or cannot be compared', str_contains($t, 'not split into parts') === false, substr($t, 0, 300));
$q2  = 'from=2019-03-01&to=2019-05-31&group=month&split=type';
$ps2 = pageSends($adm, $q2);
$a   = req($adm, 'GET', $B . '?' . http_build_query($ps2['fields'] + ['format' => 'as-screen', 'chart' => 'stacked']));
$t0  = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('C split by type and stacked: a stacked chart with a column for each type, and no "bars because" note', str_contains($t0, 'Sabbath School') && str_contains($t0, 'Shown as bars') === false, substr($t0, 0, 300));
$ssKey = '';
foreach ($ps2['keys'] as $k) {
    if (preg_match('/^type:\d+$/', $k) === 1 && $ssKey === '') {
        $ssKey = $k;
    }
}
ok('C the page\'s own legend keys look like type:<number>', $ssKey !== '', json_encode($ps2['keys']));
// The first part is the first type in the tree order of the page; read its name from the page's own data.
$r2 = req($adm, 'GET', '/attendance/report?' . $q2);
preg_match('#id="attendance-report-data"[^>]*>(.*?)</script>#s', $r2['body'], $dd);
$dj = json_decode($dd[1], true);
$hideName = '';
foreach ($dj['datasets'] as $ds) {
    if ($ds['key'] === $ssKey) {
        $hideName = (string) $ds['label'];
    }
}
$a  = req($adm, 'GET', $B . '?' . http_build_query($ps2['fields'] + ['format' => 'as-screen', 'chart' => 'stacked', 'hide' => [$ssKey]]));
$t1 = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('C a series switched off with the KEY the page sends (' . $ssKey . ' = ' . $hideName . ') is left out of the chart (one fewer mention) but the table keeps every figure', $hideName !== '' && substr_count($t1, $hideName) === substr_count($t0, $hideName) - 1 && str_contains($t1, 'Whole period'), $hideName . ' ' . substr_count($t1, $hideName) . ' vs ' . substr_count($t0, $hideName));

head('C. Comparing two periods lists a type only the earlier period had');
$q3  = 'from=2019-03-01&to=2019-05-31&group=month&compare=previous';
$ps3 = pageSends($adm, $q3);
$a   = req($adm, 'GET', $B . '?' . http_build_query($ps3['fields'] + ['format' => 'two-periods']));
$t   = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('C PDF comparison names the type that stopped, with its 500 earlier', preg_match('/Retired Evening 0 500/', $t) === 1, substr($t, 0, 900));
$pg = req($adm, 'GET', '/attendance/report?' . $q3);
ok('C the page\'s by-service-type table lists it too', preg_match('/data-node="\d+" data-kind="type" data-level="0" data-label="Retired Evening"/', $pg['body']) === 1 && str_contains($pg['body'], 'Earlier 500'), '');
$csv = req($adm, 'GET', '/attendance/report/csv?' . $q3);
$sumEarlier = 0;
foreach (preg_split('/\r?\n/', trim($csv['body'])) as $i => $line) {
    $cells = str_getcsv($line, ',', '"', '');
    if ($i > 0 && ($cells[0] ?? '') === '1' && ($cells[3] ?? '') === 'total with everything under it') {
        $sumEarlier += (int) ($cells[7] ?? 0);
    }
}
ok('C the spreadsheet lists it and its top rows\' earlier column adds up to the earlier total (500)', str_contains($csv['body'], 'Retired Evening') && $sumEarlier === 500, 'sum ' . $sumEarlier . ' ' . substr($csv['body'], 0, 300));

head('C. Headings are true for any range, and years beyond the palette');
$a = req($adm, 'GET', $B . '?format=monthly-summary&useDates=1&' . $range);
$t = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('C monthly summary over three months does not say "The month in figures" or "the month before"', str_contains($t, 'The month in figures') === false && str_contains($t, 'the month before') === false && str_contains($t, 'The period in figures'), substr($t, 0, 300));
$a = req($adm, 'GET', $B . '?format=several-years&from=2010-01-01&to=2019-12-31');
$t = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('C several years over ten years does not claim "a line for each year" it did not draw', str_contains($t, 'a line for each year') === false && str_contains($t, 'By month') && str_contains($t, 'One line for each year') === false, substr($t, 0, 400));
$a = req($adm, 'GET', $B . '?format=several-years&from=2017-01-01&to=2019-12-31');
$t = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('C several years over three years still draws a line for each year, under its heading', str_contains($t, 'By month, a line for each year') && str_contains($t, 'One line for each year'), substr($t, 0, 400));
F::setBuiltInActive($db, 1, U_ORGADM, 'as-screen', false);
ok('C switched off again, it is refused again', req($adm, 'GET', $B . '?format=as-screen&' . $range)['status'] === 404);

head('C. The chosen dates (useDates=1)');
$a = req($adm, 'GET', $B . '?format=monthly-summary&' . $range);
$t = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('C without useDates, Monthly summary keeps its own dates (last month, not the 2019 range)', $isPdf($a) === true && str_contains($t, '1 March 2019') === false, substr($t, 0, 200));
$a = req($adm, 'GET', $B . '?format=monthly-summary&useDates=1&' . $range);
$t = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('C with useDates=1, Monthly summary is made for the chosen dates and shows them', $isPdf($a) === true && str_contains($t, '1 March 2019') && str_contains($t, '31 May 2019'), substr($t, 0, 300));
$a = req($adm, 'GET', $B . '?format=year-at-a-glance&useDates=1&' . $range);
$t = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('C with useDates=1, Year at a glance uses them too', $isPdf($a) === true && str_contains($t, '1 March 2019') && str_contains($t, '31 May 2019'), substr($t, 0, 300));
$a = req($adm, 'GET', $B . '?format=monthly-summary&useDates=1&from=2019-13-01&to=2019-05-31');
ok('C useDates=1 with a bad date is still refused with 400', $a['status'] === 400 && str_contains($a['body'], '%PDF-') === false, said($a));
$a = req($adm, 'GET', $B . '?format=monthly-summary&useDates=1&from=2000-01-01&to=2019-05-31');
ok('C useDates=1 with a range over ten years is refused with 400', $a['status'] === 400, said($a));
$a = req($adm, 'GET', $B . '?format=987654321&useDates=1&' . $range);
ok('C useDates=1 does not open another organisation\'s or a made-up format', $a['status'] === 404);

// =============================================================================
// D. ISOLATION
// =============================================================================
head('D. Another organisation\'s format');
$other = F::saveOwn($db, $site2, U_ORGADM, 0, 0, 'Foreign format', ['title' => 'Foreign ' . FOREIGN, 'intro' => '', 'paper' => 'A4', 'orientation' => 'portrait', 'logo' => false, 'dates' => 'as-asked', 'sections' => [['type' => 'cards', 'heading' => 'x']]]);
$a = req($adm, 'GET', $B . '?format=' . $other['formatID'] . '&' . $range);
$b = req($adm, 'GET', $B . '?format=987654321&' . $range);
ok('D another organisation\'s format number answers exactly as one that does not exist', $other['ok'] === true && $a['status'] === 404 && $b['status'] === 404 && str_contains($a['body'], FOREIGN) === false && preg_replace('/\s+/', '', preg_replace('/(nonce|value)="[^"]*"/', '', $a['body'])) === preg_replace('/\s+/', '', preg_replace('/(nonce|value)="[^"]*"/', '', $b['body'])), said($a));
F::setOwnActive($db, 1, U_ORGADM, $ownIds['A4portrait'], false);
ok('D one of the organisation\'s own formats switched off is refused too', req($adm, 'GET', $B . '?format=' . $ownIds['A4portrait'] . '&' . $range)['status'] === 404);
F::setOwnActive($db, 1, U_ORGADM, $ownIds['A4portrait'], true);

// =============================================================================
// E. REFUSALS IN WORDS
// =============================================================================
head('E. Refusals and the empty report');
$a = req($adm, 'GET', $B . '?format=by-service-type&from=2019-13-01&to=2019-05-31');
ok('E a bad date is refused with 400 and says why, and no PDF is made', $a['status'] === 400 && str_contains($a['body'], 'real day') && str_contains($a['body'], '%PDF-') === false, said($a));
$a = req($adm, 'GET', $B . '?format=by-service-type&from[]=x&to=2019-05-31');
ok('E a date sent as a list is refused, not a crash', $a['status'] === 400, said($a));
$a = req($adm, 'GET', $B . '?format=by-service-type&from=2000-01-01&to=2019-05-31');
ok('E a range of more than ten years is refused in words', $a['status'] === 400 && str_contains($a['body'], 'longer than 10 years'), said($a));
$a = req($adm, 'GET', $B . '?format=by-service-type&year=2019&month=99');
ok('E the old address style (year and month, a month that is not one) still makes the whole year', $isPdf($a) === true && str_contains(pdfText($a['body']), '31 December 2019'), said($a));
$a = req($adm, 'GET', $B . '?format=several-years&from=2018-01-01&to=2018-01-31');
$t = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('E a range with no attendance at all still makes a PDF, and says so in words', $t !== '' && str_contains($t, 'There is nothing to chart'), substr($t, 0, 300));
$a = req($adm, 'GET', $B . '?format=by-service-type&from=2018-01-01&to=2018-01-31');
ok('E an empty range: the tree says nothing was recorded', str_contains(pdfText($a['body']), 'No attendance was recorded'));

// A headcount list over 600 lines.
$bulk = [];
for ($i = 0; $i < 601; $i++) {
    $bulk[] = '(1, ' . $worship . ", '2031-01-01', 0, 941202)";
}
q('INSERT INTO `tblAttendanceSessions` (`siteID`, `serviceTypeID`, `sessionDate`, `isDeleted`, `createdByID`) VALUES ' . implode(',', $bulk));
$a = req($adm, 'GET', $B . '?format=headcount-list&from=2031-01-01&to=2031-12-31');
ok('E 601 records: the headcount list is refused before anything is made, with the number and a pointer to the spreadsheet', $a['status'] === 400 && str_contains($a['body'], '601') && str_contains($a['body'], 'spreadsheet') && str_contains($a['body'], '%PDF-') === false, said($a));
q("DELETE FROM `tblAttendanceSessions` WHERE `sessionDate` = '2031-01-01' AND `createdByID` = 941202 LIMIT 1");
$a = req($adm, 'GET', $B . '?format=headcount-list&from=2031-01-01&to=2031-12-31');
ok('E exactly 600 records: a PDF is made', $isPdf($a) === true && str_contains(pdfText($a['body']), '600 records'), said($a));
q("DELETE FROM `tblAttendanceSessions` WHERE `sessionDate` = '2031-01-01' AND `createdByID` = 941202");

head('E. A type named like markup');
$evil = addType(1, null, '</script><img src=x onerror=alert(1)>', 'evil');
addSession(1, $evil, '2019-03-30', [['Adults', 8, null]]);
$a = req($adm, 'GET', $B . '?format=by-service-type&' . $range);
ok('E a type name that is markup appears as those words and cannot do anything', $isPdf($a) === true && str_contains(pdfText($a['body']), '</script><img src=x onerror=alert(1)>'), said($a));
q('DELETE FROM `tblAttendanceCounts` WHERE `sessionID` IN (SELECT `sessionID` FROM `tblAttendanceSessions` WHERE `serviceTypeID` = ' . $evil . ')');
q('DELETE FROM `tblAttendanceSessions` WHERE `serviceTypeID` = ' . $evil);
q('DELETE FROM `tblAttendanceServiceTypes` WHERE `serviceTypeID` = ' . $evil);

head('E. The activity record');
$log = q("SELECT `activityDescription` AS description FROM `tblActivityLogs` WHERE `userID` = ? AND `activityType` = 'AttendanceReportPdf' ORDER BY 1 DESC LIMIT 1", 'i', [U_ORGADM]);
ok('E what the log keeps is numbers and fixed words only (no title, no name, no date a person typed)', count($log) === 1 && preg_match('/^Attendance report PDF made: (ready-made format [a-z-]+|own format \d+), (with|without) charts, \d+ bytes$/', (string) $log[0]['description']) === 1, json_encode($log));

// =============================================================================
// F. NOTHING STORED
// =============================================================================
head('F. Nothing is stored');
$filesAfter = filesUnder($webCopy);
ok('F no new file anywhere in the scratch copy of web/ after all those reports', array_values(array_diff($filesAfter, $filesBefore)) === [], implode(', ', array_diff($filesAfter, $filesBefore)));
ok('F the _uploads folder was never even made', is_dir($webCopy . $sep . '_uploads') === false || filesUnder($webCopy . $sep . '_uploads') === []);

// =============================================================================
// G. WITHOUT THE PDF TOOL, AND WITHOUT PHP'S xml EXTENSION
// =============================================================================
head('G. Without dompdf');
rename($library, $library . '-away');
$a = req($adm, 'GET', $B . '?format=by-service-type&' . $range);
ok('G with dompdf missing the same report comes back as a page to print, and says why', $a['status'] === 200 && $has($a, 'data-report-pdf-fallback') && $has($a, 'Sabbath School') && str_contains($a['body'], '%PDF-') === false && $markersIn($a['body'], '') === [], said($a));
$a = req('', 'GET', $B . '?format=by-service-type&' . $range);
ok('G with dompdf missing a visitor is still refused', $a['status'] === 302 && $has($a, 'Sabbath School') === false, said($a));
rename($library . '-away', $library);

head('G. Without the xml extension (the drawing needs it)');
$extDir = ini_get('extension_dir');
$ext    = [];
foreach (['mysqlnd', 'mysqli', 'mbstring', 'dom', 'ctype', 'curl', 'iconv', 'intl', 'fileinfo', 'gd', 'simplexml', 'tokenizer', 'calendar', 'posix', 'sockets', 'xmlwriter', 'xmlreader'] as $e) {
    if (is_file($extDir . $sep . $e . '.so') === true && extension_loaded($e) === true) {
        $ext[] = '-d';
        $ext[] = 'extension=' . $e;
    }
}
// Some PHP builds (Homebrew on macOS) have `xml` built in, so `-n` cannot leave
// it out (#1299). There the function the drawing starts with is switched off
// instead: the drawing fails in the same way, and the same fallback must answer.
if (trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg('echo extension_loaded("xml") ? "yes" : "no";'))) === 'yes') {
    $ext[] = '-d';
    $ext[] = 'disable_functions=xml_parser_create,xml_parser_create_ns';
    echo "  (this PHP has xml built in: xml_parser_create is switched off instead)\n";
}
$state['proc2'] = proc_open(
    array_merge([PHP_BINARY, '-n'], $ext, ['-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors2.log', '-d', 'log_errors=1', '-d', 'display_errors=0',
        '-d', 'opcache.enable=0', '-d', 'memory_limit=512M', '-S', '127.0.0.1:' . ($port + 1), '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php']),
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server2-output.log', 'a'], 2 => ['file', $child . $sep . 'server2-output.log', 'a']],
    $pipes2,
    $child,
    $env
);
$until = microtime(true) + 10;
while (portAnswers($port + 1) === false && microtime(true) < $until) {
    usleep(100000);
}
if (portAnswers($port + 1) === false) {
    refuse('the second server (without xml) never answered');
}
$GLOBALS['curPort'] = $port + 1;
$a = req($adm, 'GET', $B . '?format=by-service-type&' . $range);
$t = $isPdf($a) === true ? pdfText($a['body']) : '';
ok('G with PHP\'s xml extension off the PDF is made WITHOUT charts, says so in one sentence, and the figures are all there', $isPdf($a) === true && str_contains($t, 'The charts could not be drawn on this server; the figures are complete.') && preg_match('/Sabbath School \(SS\) 3 3 150/', $t) === 1, said($a) . ' ' . substr($t, 0, 200));
ok('G without charts the pictures are plain white pages (no chart colour at all)', array_sum(pdfColours($a['body'], [$palette[0]])) < 20);
unset($GLOBALS['curPort']);
stopServer2();

// =============================================================================
// H. BROKEN ON PURPOSE
// =============================================================================
head('H. Each guard broken on purpose, then put back byte for byte');
$probe = <<<'PROBE'
<?php
// Written by tools/attendance-report-pdf-selftest.php for one run: builds the report HTML from the scratch copy's own classes.
declare(strict_types=1);
$web = $argv[1];
define('PORTAL_ROOT', $web);
define('PORTAL_CORE', $web . '/_core');
// I18n asks the portal's settings for its default language; a stand-in that answers "none" is all a CLI probe needs.
eval('namespace Portal\\Core; final class App { public static function settings(string $key, mixed $default = null): mixed { return $default; } }');
foreach (['I18n', 'AttendanceRules', 'AttendanceReport', 'AttendanceReportFormats', 'AttendanceCharts', 'AttendanceReportPdf'] as $c) {
    require_once PORTAL_CORE . '/' . $c . '.php';
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = new mysqli($argv[2], $argv[3], $argv[4], $argv[5], (int) $argv[6]);
$db->set_charset('utf8mb4');
$f = \Portal\Core\AttendanceReportFormats::builtIn()[$argv[7]]['definition'];
$read = \Portal\Core\AttendanceReport::choices(['from' => '2019-03-01', 'to' => '2019-05-31'], '2019-12-01');
$b = \Portal\Core\AttendanceReportPdf::build($db, 1, $f, $read['choices'], ['organisation' => 'Portal', 'madeOn' => 'now', 'today' => '2019-12-01', 'charts' => true]);
echo $b['html'];
PROBE;
file_put_contents($child . $sep . 'probe.php', $probe);
$htmlOf = static function (string $format) use ($child, $sep, $creds): string {
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child . $sep . 'probe.php') . ' ' . escapeshellarg($child . $sep . 'web') . ' ' . escapeshellarg($creds['db_host']) . ' ' . escapeshellarg($creds['db_user']) . ' '
        . escapeshellarg($creds['db_pass']) . ' ' . escapeshellarg($creds['db_name']) . ' ' . (int) $creds['db_port'] . ' ' . escapeshellarg($format) . ' 2>&1');
};
$html = $htmlOf('by-service-type');
$outside = static fn (string $h): bool => preg_match('#(src|href)\s*=\s*["\']?\s*(https?:)?//#i', $h) === 1 || preg_match('#url\(\s*["\']?\s*(https?:)?//#i', $h) === 1;
ok('H0 the report page asks no outside host for anything (no outside address in any source or link)', str_contains($html, '<!DOCTYPE html>') && str_contains($html, 'Sabbath School') && $outside($html) === false, substr($html, 0, 300));

$good = [
    'notes'    => static function () use ($B, $range, $adm, $markersIn): bool {
        $a = req($adm, 'GET', $B . '?format=headcount-list&' . $range);

        return $markersIn(pdfText($a['body']), $a['body']) === [] && str_starts_with($a['body'], '%PDF-');
    },
    'twice'    => static function () use ($B, $range, $adm): bool {
        $a = req($adm, 'GET', $B . '?format=headcount-list&' . $range);

        return str_starts_with($a['body'], '%PDF-') && substr_count(pdfText($a['body']), '7 March 2019') === 1;
    },
    'charts'   => static function () use ($B, $range, $adm, $palette): bool {
        $a = req($adm, 'GET', $B . '?format=by-service-type&' . $range);

        return str_starts_with($a['body'], '%PDF-') && pdfColours($a['body'], [$palette[0]])[$palette[0]] >= 100;
    },
    'arcs'     => static function () use ($B, $range, $adm, $palette): bool {
        $a = req($adm, 'GET', $B . '?format=by-class-and-age-group&' . $range);
        $p = str_starts_with($a['body'], '%PDF-') ? pdfColours($a['body'], $palette) : array_fill_keys($palette, 0);

        return $p[$palette[0]] >= 20 && $p[$palette[1]] >= 20 && $p[$palette[2]] >= 20;
    },
    'shapes'   => static function () use ($htmlOf): bool {
        // Every picture is shapes only: no words inside it (they lose letters), no path and so no arc.
        $h = $htmlOf('by-class-and-age-group') . $htmlOf('by-service-type');
        if (preg_match_all('#data:image/svg\+xml;base64,([A-Za-z0-9+/=]+)#', $h, $m) < 2) {
            return false;
        }
        foreach ($m[1] as $b64) {
            $svg = (string) base64_decode($b64, true);
            if ($svg === '' || str_contains($svg, '<text') === true || str_contains($svg, '<path') === true) {
                return false;
            }
        }

        return true;
    },
    'gate'     => static function () use ($B, $range, $jars): bool {
        $a = req($jars['member'], 'GET', $B . '?format=by-service-type&' . $range);

        return $a['status'] === 404 && str_contains($a['body'], '%PDF-') === false;
    },
    'stored'   => static function () use ($B, $range, $adm, $webCopy): bool {
        $before = filesUnder($webCopy);
        req($adm, 'GET', $B . '?format=by-service-type&' . $range);

        return array_diff(filesUnder($webCopy), $before) === [];
    },
    'outside'  => static function () use ($htmlOf, $outside): bool {
        $h = $htmlOf('by-service-type');

        // The page must have been made at all, or "no outside address" is true of an error message.
        return str_contains($h, 'Sabbath School') === true && $outside($h) === false;
    },
];
foreach ($good as $name => $fn) {
    ok("H pre: the check '{$name}' is green on the real code", $fn() === true);
}

$plants = [
    ['Notes leaking into the headcount list', 'notes', '_core/AttendanceReportPdf.php',
        ["'SELECT s.`sessionID`, "], ["'SELECT s.`notes` AS nn, s.`sessionID`, "], ["\$label !== '' ? \$label : 'Type not found'"], ["\$r['nn'] . ' ' . \$label"]],
    ['one record counted once for every count line', 'twice', '_core/AttendanceReportPdf.php',
        ["'GROUP BY s.`sessionID`, s.`sessionDate`, s.`serviceTypeID` ORDER BY"], ["'GROUP BY c.`countID`, s.`sessionID`, s.`sessionDate`, s.`serviceTypeID` ORDER BY"]],
    ['the charts are not drawn', 'charts', '_core/AttendanceReportPdf.php',
        ["        if (\$charts === false) {\n            return '';\n        }\n\n        return AttendanceCharts::draw"], ["        return '';\n\n        return AttendanceCharts::draw"]],
    ['a pie slice drawn only as the outline of an arc (a faint line, no colour)', 'arcs', '_core/AttendanceCharts.php',
        ["\$svg  .= '<polygon points=\"' . \$poly . '\" fill=\"' . \$s['colour'] . '\" stroke=\"#ffffff\" stroke-width=\"1.5\" stroke-linejoin=\"round\"/>';"],
        ["\$svg  .= '<path d=\"M ' . self::f(\$cx) . ' ' . self::f(\$cy) . ' A ' . self::f(\$r) . ' ' . self::f(\$r) . ' 0 0 1 ' . self::f(\$outer[\$steps][0]) . ' ' . self::f(\$outer[\$steps][1]) . '\" fill=\"none\" stroke=\"' . \$s['colour'] . '\" stroke-width=\"0.4\"/>';"]],
    ['a pie slice drawn as a wedge with an arc in its path', 'shapes', '_core/AttendanceCharts.php',
        ["\$svg  .= '<polygon points=\"' . \$poly . '\" fill=\"' . \$s['colour'] . '\" stroke=\"#ffffff\" stroke-width=\"1.5\" stroke-linejoin=\"round\"/>';"],
        ["\$svg  .= '<path d=\"M ' . self::f(\$cx) . ' ' . self::f(\$cy) . ' L ' . self::f(\$outer[0][0]) . ' ' . self::f(\$outer[0][1]) . ' A ' . self::f(\$r) . ' ' . self::f(\$r) . ' 0 0 1 ' . self::f(\$outer[\$steps][0]) . ' ' . self::f(\$outer[\$steps][1]) . ' Z\" fill=\"' . \$s['colour'] . '\"/>';"]],
    ['words put inside the drawing', 'shapes', '_core/AttendanceCharts.php',
        ["'\" viewBox=\"0 0 ' . \$w . ' ' . \$h . '\">' . \$svg . '</svg>'"], ["'\" viewBox=\"0 0 ' . \$w . ' ' . \$h . '\">' . \$svg . '<text x=\"5\" y=\"12\" font-size=\"9\">Łódź</text></svg>'"]],
    ['the access gate removed from the PDF page alone', 'gate', '_apps/attendance/report/pdf.php',
        ["AttendanceAccess::mayViewTotals(\$mysqli, \$viewerId, \$siteId, App::isAdmin(), App::isRootAdmin()) === false"], ["AttendanceAccess::mayViewTotals(\$mysqli, \$viewerId, \$siteId, App::isAdmin(), App::isRootAdmin()) === false && false"]],
    ['the PDF written to disk', 'stored', '_apps/attendance/report/pdf.php',
        ["    echo \$made['bytes'];"], ["    @mkdir(dirname(__DIR__, 3) . '/_uploads'); file_put_contents(dirname(__DIR__, 3) . '/_uploads/r.pdf', \$made['bytes']);\n    echo \$made['bytes'];"]],
    ['an outside address in the page', 'outside', '_core/AttendanceReportPdf.php',
        ["'<div id=\"foot\">"], ["'<img src=\"https://example.invalid/x.png\"><div id=\"foot\">"]],
];
foreach ($plants as $plant) {
    [$what, $check, $file] = $plant;
    $pairs = array_slice($plant, 3);
    $path  = $child . $sep . 'web' . $sep . str_replace('/', $sep, $file);
    $orig  = (string) file_get_contents($path);
    $mod   = $orig;
    $applied = true;
    for ($i = 0; $i < count($pairs); $i += 2) {
        $find = $pairs[$i][0];
        if (substr_count($mod, $find) < 1) {
            $applied = false;
            break;
        }
        $mod = str_replace($find, $pairs[$i + 1][0], $mod);
    }
    ok("H plant '{$what}': the fault was really applied", $applied === true && $mod !== $orig);
    if ($applied === false) {
        continue;
    }
    file_put_contents($path, $mod);
    $red = $good[$check]() === false;
    file_put_contents($path, $orig);
    ok("H plant '{$what}': check '{$check}' goes red", $red === true);
    ok("H plant '{$what}': the file is put back byte for byte", md5((string) file_get_contents($path)) === md5($orig) && hash_file('sha256', $path) === hash('sha256', $orig));
    ok("H plant '{$what}': and the check is green again", $good[$check]() === true);
}
// A file the plants left in _uploads would fail section F's twin, so tidy it and say so.
if (is_dir($webCopy . $sep . '_uploads') === true) {
    foreach ((array) glob($webCopy . $sep . '_uploads' . $sep . '*') as $f) {
        @unlink((string) $f);
    }
    @rmdir($webCopy . $sep . '_uploads');
}

stopServer();
echo "\n" . $pass . ' passed, ' . $fail . " failed.\n";
exit($fail === 0 ? 0 : 1);
