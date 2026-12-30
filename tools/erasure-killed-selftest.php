<?php
// Path: tools/erasure-killed-selftest.php
/**
 * -----------------------------------------------------------------------------
 * An erasure cut off part way, on the real pages 🔪🧪 (#591)
 * -----------------------------------------------------------------------------
 * A web host can stop a page at any moment. This test does that to a real
 * erasure run: it starts the portal in its own server process, presses
 * "Execute", holds one step open with a database trigger, and KILLS the server
 * while the run is inside that step. It then proves that:
 *
 *   - no step is half done: a record is changed if and only if the sealed
 *     audit trail has its line;
 *   - a run that may still be going cannot be put back or run twice;
 *   - once it has shown no sign of life for long enough, the list says it
 *     stopped part way, "Put back to waiting" puts it back, and running it
 *     again completes it.
 *
 * The moment of the kill is a state that is CHECKED (the database's own list of
 * connections shows the run asleep inside the trigger), never a hoped-for wait.
 *
 * WHAT IT CANNOT PROVE: that no other moment in a run can leave half a step.
 * It cuts one step, between the change and its audit line, which are the two
 * things that must be saved together. It runs on the PHP it is started with
 * and the MySQL or MariaDB it is pointed at.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=<port> SELFTEST_DB_PASS=<pw> \
 *           SELFTEST_WEB_PORT=<free port> php tools/erasure-killed-selftest.php
 *         The database must be a throwaway one built from web/_sql/full_schema.sql,
 *         its name starting selftest_. The account needs CREATE TRIGGER and must
 *         be able to see its own connections.
 * Exit:   0 only when exactly EXPECTED_CHECKS checks ran and none failed.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/591
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

const EXPECTED_CHECKS = 8;
const ADMIN_ID        = 919001; // a root administrator of organisation 1, who presses the buttons
const PERSON_ID       = 919002; // the person being erased
const REQUEST_ID      = 919100;
const BOOKING_ID      = 919200;
const VISITOR_ID      = 919201;
const ROOM_ID         = 919202;
const TRIGGER         = 'selftest_erasure_killed_hold';

function refuse(string $why): never
{
    echo "REFUSED — {$why}. Nothing more was checked, and this run fails.\n";
    exit(1);
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes and erases rows");
}
foreach (['curl_init', 'curl_multi_init', 'proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this PHP has no {$needed}()");
    }
}
$portRaw = getenv('SELFTEST_WEB_PORT');
$port    = ($portRaw === false || $portRaw === '') ? 9073 : (int) $portRaw;

$settings = [
    'db_host' => getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    'db_user' => getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    'db_pass' => getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    'db_name' => $dbName,
    'db_port' => getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306,
];
mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
$db = new mysqli($settings['db_host'], $settings['db_user'], $settings['db_pass'], $dbName, $settings['db_port']);
$db->set_charset('utf8mb4');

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
    echo 'FAIL — ' . $label . ($detail === '' ? '' : "\n        " . mb_substr($detail, 0, 900)) . "\n";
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

function removeWorld(): void
{
    global $db;
    $db->query('DROP TRIGGER IF EXISTS `' . TRIGGER . '`');
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    q('DELETE FROM tblErasureAudit WHERE requestID = ?', 'i', [REQUEST_ID]);
    q('DELETE FROM tblErasureRequest WHERE requestID = ?', 'i', [REQUEST_ID]);
    q('DELETE FROM tblResourceBooking WHERE bookingID = ?', 'i', [BOOKING_ID]);
    q('DELETE FROM tblResource WHERE resourceID = ?', 'i', [ROOM_ID]);
    q('DELETE FROM tblVisitor WHERE visitorID = ?', 'i', [VISITOR_ID]);
    q('DELETE FROM tblLocalAccounts WHERE userID IN (?, ?)', 'ii', [ADMIN_ID, PERSON_ID]);
    q('DELETE FROM tblActivityLogs WHERE userID IN (?, ?)', 'ii', [ADMIN_ID, PERSON_ID]);
    q('DELETE FROM tblUserSites WHERE userID IN (?, ?)', 'ii', [ADMIN_ID, PERSON_ID]);
    q('DELETE FROM tblUsers WHERE userID IN (?, ?)', 'ii', [ADMIN_ID, PERSON_ID]);
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
}

// =============================================================================
// 🏗️ A scratch copy of the portal, and the made-up world
// =============================================================================
$sep     = DIRECTORY_SEPARATOR;
$webSrc  = (string) realpath(dirname(__DIR__) . $sep . 'web');
$child   = sys_get_temp_dir() . $sep . 'erasure-killed-' . bin2hex(random_bytes(6));
$server  = null;
$cleanup = static function () use (&$server, $child): void {
    if (is_resource($server) === true) {
        proc_terminate($server, 9);
        proc_close($server);
        $server = null;
    }
    try {
        removeWorld();
    } catch (Throwable $e) {
        echo 'FAIL — the clean-up could not put the database back: ' . $e->getMessage() . "\n";
    }
    // Only the folder this run made (its name is random and held only here).
    if (is_dir($child) === true) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
};

$probe = @fsockopen('127.0.0.1', $port, $errorNumber, $errorText, 0.5);
if (is_resource($probe) === true) {
    refuse("something already answers on port {$port}; this test never drives a server it did not start");
}
mkdir($child, 0700);
register_shutdown_function($cleanup);

// The server's own private folders are never copied: the copy gets its own.
$walk = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($webSrc, FilesystemIterator::SKIP_DOTS),
    static fn (SplFileInfo $f): bool => in_array($f->getFilename(), ['_auth_keys', '_uploads', '_backups'], true) === false
), RecursiveIteratorIterator::SELF_FIRST);
mkdir($child . $sep . 'web', 0700);
foreach ($walk as $path => $info) {
    $to = $child . $sep . 'web' . substr((string) $path, strlen($webSrc));
    $info->isDir() === true ? mkdir($to, 0700) : copy((string) $path, $to);
}
mkdir($child . $sep . 'web' . $sep . '_auth_keys', 0700);
mkdir($child . $sep . 'sessions', 0700);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\nreturn " . var_export($settings, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));
file_put_contents($child . $sep . 'router.php', <<<'ROUTER'
<?php
declare(strict_types=1);
$root = (string) realpath(__DIR__ . '/web/public_html');
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$real = $uri === '/' ? false : realpath($root . $uri);
if ($real !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR) === true && is_file($real) === true
    && strtolower(pathinfo($real, PATHINFO_EXTENSION)) !== 'php') {
    readfile($real);
    return true;
}
$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['PHP_SELF']        = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
chdir($root);
require $root . '/index.php';
return true;
ROUTER);

removeWorld();
$password = bin2hex(random_bytes(12)) . 'Aa1!';
foreach ([[ADMIN_ID, 'Ada Admin', 1], [PERSON_ID, 'Pia Person', 0]] as [$id, $name, $root]) {
    q('INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin) VALUES (?, ?, ?, 1, 0, ?)', 'issi', [$id, $name, 'u' . $id . '@selftest.invalid', $root]);
    q('INSERT INTO tblUserSites (userID, siteID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES (?, 1, 1, ?, ?)', 'iii', [$id, $root, $root]);
}
q('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)', 'iss', [ADMIN_ID, 'selftest-erasure-killed', password_hash($password, PASSWORD_DEFAULT)]);
q("INSERT INTO tblVisitor (visitorID, siteID, fullName, assignedToID, createdByID) VALUES (?, 1, 'Vic Visitor', ?, ?)", 'iii', [VISITOR_ID, PERSON_ID, ADMIN_ID]);
q("INSERT INTO tblResource (resourceID, siteID, name, category, isActive) VALUES (?, 1, 'Selftest killed hall', 'room', 1)", 'i', [ROOM_ID]);
q("INSERT INTO tblResourceBooking (bookingID, resourceID, bookedByID, startAt, endAt, purpose, status) VALUES (?, ?, ?, '2027-03-01 10:00:00', '2027-03-01 11:00:00', 'Pia supper', 'pending')", 'iii', [BOOKING_ID, ROOM_ID, PERSON_ID]);
q(
    'INSERT INTO tblErasureRequest (requestID, siteID, userID, subjectEmail, subjectName, status, dueBy) '
    . "VALUES (?, 1, ?, 'u919002@selftest.invalid', 'Pia Person', 'pending_review', DATE_ADD(NOW(), INTERVAL 1 MONTH))",
    'ii',
    [REQUEST_ID, PERSON_ID]
);

// =============================================================================
// 🌐 The server, and one real request to it
// =============================================================================
function startServer(string $child, int $port): mixed
{
    $sep = DIRECTORY_SEPARATOR;
    $env = getenv();
    unset($env['PHP_CLI_SERVER_WORKERS']);
    $env['PORTAL_ENV'] = 'prod';
    $proc = proc_open(
        [PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log',
            '-d', 'display_errors=0', '-d', 'opcache.enable=0', '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server.log', 'a'], 2 => ['file', $child . $sep . 'server.log', 'a']],
        $pipes,
        $child,
        $env
    );
    if (is_resource($proc) === false) {
        refuse('the web server could not be started');
    }
    $until = microtime(true) + 10;
    while (microtime(true) < $until) {
        $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorText, 0.5);
        if (is_resource($socket) === true) {
            fclose($socket);

            return $proc;
        }
        usleep(100000);
    }
    refuse('the web server never answered on port ' . $port);
}

/** @param array<string,mixed>|null $post */
function handleFor(string $path, ?array $post): CurlHandle
{
    global $port, $child;
    $handle = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 120, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_HTTPHEADER => ['Expect:'], CURLOPT_COOKIEJAR => $child . DIRECTORY_SEPARATOR . 'jar', CURLOPT_COOKIEFILE => $child . DIRECTORY_SEPARATOR . 'jar',
    ]);
    if ($post !== null) {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($post));
    }

    return $handle;
}

/** @param array<string,mixed>|null $post */
function page(string $path, ?array $post = null): string
{
    $handle = handleFor($path, $post);
    $body   = (string) curl_exec($handle);
    // The cookie file is written when the handle goes.
    unset($handle);

    return $body;
}

function token(string $html): string
{
    return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $m) === 1 ? $m[1] : '';
}

/** Press one of the list's buttons and answer the list as it then is. */
function press(string $action): string
{
    $list = page('/admin/erasure-requests');
    page('/admin/erasure-requests/process', ['csrf_token' => token($list), 'requestID' => REQUEST_ID, 'action' => $action]);

    return page('/admin/erasure-requests');
}

/** What is stored now: the request's state, the two records, the account, and the audit lines. */
function state(): array
{
    $lines = [];
    foreach (q('SELECT tableName, action FROM tblErasureAudit WHERE requestID = ? ORDER BY auditID', 'i', [REQUEST_ID]) as $row) {
        $lines[] = $row['tableName'] . ':' . $row['action'];
    }

    return [
        'status'  => (string) q('SELECT status FROM tblErasureRequest WHERE requestID = ?', 'i', [REQUEST_ID])[0]['status'],
        'booking' => q('SELECT bookedByID, purpose FROM tblResourceBooking WHERE bookingID = ?', 'i', [BOOKING_ID])[0],
        'visitor' => q('SELECT assignedToID FROM tblVisitor WHERE visitorID = ?', 'i', [VISITOR_ID])[0]['assignedToID'],
        'name'    => (string) q('SELECT fullName FROM tblUsers WHERE userID = ?', 'i', [PERSON_ID])[0]['fullName'],
        'lines'   => $lines,
    ];
}

$server = startServer($child, $port);
page('/login', ['csrf_token' => token(page('/login')), 'username' => 'selftest-erasure-killed', 'password' => $password]);
$list = page('/admin/erasure-requests');
if (str_contains($list, 'name="requestID" value="' . REQUEST_ID . '"') === false) {
    refuse('the administrator could not sign in and see the request on the list');
}

// =============================================================================
echo "An erasure cut off part way — self-test (#591), PHP " . PHP_VERSION . ', database ' . (string) q('SELECT VERSION() AS v')[0]['v'] . "\n\n";
// =============================================================================
// 🪤 Hold the run between a step's change and its audit line. The trigger runs
//    inside that step's own transaction.
$db->query(
    'CREATE TRIGGER `' . TRIGGER . '` BEFORE INSERT ON `tblErasureAudit` FOR EACH ROW BEGIN '
    . 'IF NEW.requestID = ' . REQUEST_ID . " AND NEW.tableName = 'tblResourceBooking' AND NEW.action = 'anonymise' THEN DO SLEEP(8); END IF; END"
);

$run   = handleFor('/admin/erasure-requests/process', ['csrf_token' => token($list), 'requestID' => REQUEST_ID, 'action' => 'execute']);
$multi = curl_multi_init();
curl_multi_add_handle($multi, $run);
$sleeping = static fn (): array => q("SELECT ID FROM information_schema.PROCESSLIST WHERE DB = ? AND STATE = 'User sleep' AND ID <> CONNECTION_ID()", 's', [(string) getenv('SELFTEST_DB_NAME')]);
$held     = [];
$until    = microtime(true) + 60;
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi, 0.1);
    $held = $sleeping();
} while ($held === [] && $running > 0 && microtime(true) < $until);
ok('THE PREMISE: the run is inside the held step, seen in the database\'s own list of connections, and its request says "processing"',
    count($held) === 1 && state()['status'] === 'processing', 'connections asleep: ' . count($held) . '; ' . json_encode(state()));
if ($held === []) {
    refuse('the run never reached the held step, so nothing could be cut off');
}

// 🔪 What a web host does: the process serving the page is stopped dead.
proc_terminate($server, 9);
proc_close($server);
$server = null;
curl_multi_remove_handle($multi, $run);
unset($run, $multi);
$until = microtime(true) + 60;
do {
    usleep(200000);
    $gone = q('SELECT ID FROM information_schema.PROCESSLIST WHERE ID = ?', 'i', [(int) $held[0]['ID']]) === [];
} while ($gone === false && microtime(true) < $until);
$db->query('DROP TRIGGER IF EXISTS `' . TRIGGER . '`');
$cut = state();

$bookingLine = in_array('tblResourceBooking:anonymise', $cut['lines'], true);
ok('the step it was cut in left NOTHING: the booking still names the person and keeps their words, and there is no audit line for it',
    $gone === true && $bookingLine === false && (int) $cut['booking']['bookedByID'] === PERSON_ID && $cut['booking']['purpose'] === 'Pia supper',
    'connection gone: ' . var_export($gone, true) . '; ' . json_encode($cut));
ok('every step is whole: the visitor is unlinked exactly when the trail says so, the account (a later step) is untouched, and earlier steps did write their lines',
    (($cut['visitor'] === null) === in_array('tblVisitor:anonymise', $cut['lines'], true))
    && $cut['name'] === 'Pia Person' && $cut['lines'] !== [] && $cut['status'] === 'processing', json_encode($cut));

$server = startServer($child, $port);
$list   = press('putback');
ok('straight away the run may still be going, so "Put back to waiting" refuses and changes nothing',
    str_contains($list, 'was not put back') && state() === $cut && str_contains($list, 'data-erasure-stuck=') === false, json_encode(state()));

// ⏳ Twenty minutes with no sign of life.
q('UPDATE tblErasureRequest SET claimedAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 20 MINUTE) WHERE requestID = ?', 'i', [REQUEST_ID]);
$list = page('/admin/erasure-requests');
ok('after 20 quiet minutes the list says, beside this request, that the run stopped part way and that running it again is safe',
    str_contains($list, 'data-erasure-stuck="' . REQUEST_ID . '"') && str_contains($list, 'This run looks to have stopped part way.'));
$list = press('putback');
ok('"Put back to waiting" then puts it back to pending review, changing no record',
    str_contains($list, 'is back at pending review') && state()['status'] === 'pending_review' && state()['booking'] === $cut['booking'], json_encode(state()));
$list = press('execute');
$done = state();
ok('running it again completes it: the booking, the visitor and the account are all erased',
    str_contains($list, 'is completed: all') && $done['status'] === 'completed' && $done['booking']['bookedByID'] === null
    && $done['booking']['purpose'] === null && $done['visitor'] === null && $done['name'] === '[Deleted User]', json_encode($done));
ok('...and the step that was cut off now has exactly one line saying it emptied the record',
    count(array_keys($done['lines'], 'tblResourceBooking:anonymise', true)) === 1
    && count(array_keys($cut['lines'], 'tblResourceBooking:anonymise', true)) === 0, json_encode($done['lines']));

echo "\n{$pass} passed, {$fail} failed, " . ($pass + $fail) . ' ran of ' . EXPECTED_CHECKS . " expected.\n";
exit(($fail === 0 && ($pass + $fail) === EXPECTED_CHECKS) ? 0 : 1);
