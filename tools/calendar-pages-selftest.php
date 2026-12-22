<?php
// Path: tools/calendar-pages-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The calendar's everyday pages, over real HTTP 📆
 * -----------------------------------------------------------------------------
 * WHAT IT CHECKS, against MySQL and a copy of web/, signed in as a plain
 * member, as an administrator and not signed in at all:
 *   B  finding things: the Subscribe menu, the public download staying public,
 *      "download the events I can see", the calendar feed page, the
 *      suggestions badge, and Manage Events' order, search and past switch.
 *
 * WHAT IT CANNOT CHECK
 *   - How any of it looks. tools/layout-audit.mjs looks at pages in a browser.
 *   - Whether a calendar app accepts the feed.
 *
 * Its made-up people are numbered 942001 to 942099 and its made-up events
 * 942101 to 942199; all are removed at the start and at the end.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_cp SELFTEST_DB_PORT=… SELFTEST_DB_PASS=… \
 *             php tools/calendar-pages-selftest.php
 *         SELFTEST_WEB_PORT (default 9142), SELFTEST_WEB_DIR (scratch parent).
 *         The database must already hold `web/_sql/full_schema.sql`.
 * Exit:   0 only when every check ran and passed; 1 otherwise.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

const U_MEMBER   = 942001; // a member of the default organisation
const U_ORGADM   = 942002; // an administrator of the default organisation
const U_OUTSIDER = 942003; // a live account that belongs to no organisation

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
$port    = ($portRaw === false || $portRaw === '') ? 9142 : (int) $portRaw;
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

echo "The calendar's everyday pages — self-test\n";
$state = ['proc' => null, 'child' => '', 'token' => bin2hex(random_bytes(16)), 'settings' => [], 'started' => false, 'cleaned' => false];
$child = $parent . $sep . 'cp-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.cp-selftest-owner', $state['token']);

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

/** Remove this test's rows: only its own account and event numbers. */
function removeWorld(): void
{
    q('DELETE FROM `tblEvents` WHERE `eventID` BETWEEN 942101 AND 942199');
    q('DELETE FROM `tblActivityLogs` WHERE `userID` BETWEEN 942001 AND 942099');
    q('DELETE FROM `tblUserSites` WHERE `userID` BETWEEN 942001 AND 942099');
    q('DELETE FROM `tblLocalAccounts` WHERE `userID` BETWEEN 942001 AND 942099');
    q('DELETE FROM `tblUsers` WHERE `userID` BETWEEN 942001 AND 942099');
}
function cleanup(): void
{
    global $state;
    if ($state['cleaned'] === true) {
        return;
    }
    $state['cleaned'] = true;
    stopServer();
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
    if ($child !== '' && is_link($child) === false && @file_get_contents($child . DIRECTORY_SEPARATOR . '.cp-selftest-owner') === $state['token']) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
}
register_shutdown_function('cleanup');

if (portAnswers($port) === true) {
    refuse("something already answers on port {$port}; this test never drives a server it did not start");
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

$people = [
    'member'   => [U_MEMBER, 0, true],
    'orgadm'   => [U_ORGADM, 1, true],
    'outsider' => [U_OUTSIDER, 0, false],
];
$password = bin2hex(random_bytes(12)) . 'Aa1!';
$hash     = password_hash($password, PASSWORD_DEFAULT);
foreach ($people as $who => [$id, $siteAdmin, $isMember]) {
    q('INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`) VALUES (?, ?, ?, 1, 0, 0)', 'iss', [$id, 'Selftest CalendarPages ' . $who, $who . '.cp@selftest.invalid']);
    if ($isMember === true) {
        q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, 1, 1, ?, 0)', 'ii', [$id, $siteAdmin]);
    }
    q('INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$id, 'selftest-cp-' . $who, $hash]);
}
// Dates are worked out from today, so "coming" and "over" stay true.
$day = static fn (int $offset): string => gmdate('Y-m-d', time() + $offset * 86400);
foreach ([
    [942101, 'Zebra public picnic', 'published', 1, 10, null],
    [942102, 'Walrus members supper', 'published', 0, 20, null],
    [942103, 'Penguin draft outing', 'draft', 1, 12, null],
    [942104, 'Otter bygone fete', 'published', 1, -40, null],
    [942105, 'Lemur suggested coffee', 'draft', 0, 15, 'pending'],
] as [$eventId, $name, $status, $isPublic, $offset, $submission]) {
    q('INSERT INTO `tblEvents` (`eventID`, `siteID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `isAllDay`, `timezone`, `status`, `isPublic`, `submissionStatus`) VALUES (?, 1, ?, ?, ?, ?, 0, ?, ?, ?, ?)', 'issssssis', [$eventId, $name, 'selftest-cp-' . $eventId, $day($offset) . ' 10:00:00', $day($offset) . ' 12:00:00', 'Europe/London', $status, $isPublic, $submission]);
}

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
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\n// Written by tools/calendar-pages-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

$router = <<<'ROUTER'
<?php
// Written by tools/calendar-pages-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Cp-Selftest: __TOKEN__');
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
 * somewhere else and is returned as status -1.
 *
 * @param list<string> $headers
 * @return array{status:int, location:string, body:string, head:string}
 */
function req(string $jar, string $method, string $path, ?array $post = null, array $headers = []): array
{
    global $port, $state;
    $handle = curl_init('http://127.0.0.1:' . $port . $path);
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
    if (preg_match('/^X-Cp-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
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
    $in   = req($jar, 'POST', '/login', ['csrf_token' => $tok, 'username' => 'selftest-cp-' . $who, 'password' => $password]);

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

$form  = '/calendar/year-planner';
$print = '/calendar/year-planner?format=print&year=2027';
$pdf   = '/calendar/year-planner?format=pdf&year=2027';
$has   = static fn (array $a, string $words): bool => str_contains($a['body'], $words);
$isPdf = static fn (array $a): bool => $a['status'] === 200 && str_starts_with($a['body'], '%PDF-');

$has = static fn (array $a, string $words): bool => str_contains($a['body'], $words);
/** The form token on a page this person can open. */
$token = static function (string $jar, string $path): string {
    $page = req($jar, 'GET', $path);

    return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $page['body'], $m) === 1 ? $m[1] : '';
};

head('B. Subscribe');
$a = req('', 'GET', '/calendar');
ok('B01 a visitor is offered the public subscription address', $a['status'] === 200 && $has($a, 'data-calendar-subscribe') === true && $has($a, 'id="cal-public-feed"') === true, said($a));
ok('B02 a visitor is not offered "events I can see"', $has($a, 'mine=1') === false);
$a = req($jars['member'], 'GET', '/calendar');
ok('B03 a member is offered their own feed and their own download', $has($a, 'account/calendar-feed') === true && $has($a, 'mine=1') === true, said($a));
$a = req($jars['member'], 'GET', '/calendar/export?all=1');
ok('B04 the public download holds the public event', $a['status'] === 200 && $has($a, 'Zebra public picnic') === true, said($a));
ok('B05 the public download leaves out the members-only event, even for a signed-in member', $has($a, 'Walrus') === false);
$a = req($jars['member'], 'GET', '/calendar/export?all=1&mine=1');
ok('B06 "events I can see" holds the members-only event for a member', $a['status'] === 200 && $has($a, 'Walrus members supper') === true, said($a));
ok('B07 "events I can see" is not to be kept by a shared cache', preg_match('/^Cache-Control:.*private.*no-store/mi', $a['head']) === 1, $a['head']);
ok('B08 "events I can see" holds no draft', $has($a, 'Penguin') === false);
$a = req('', 'GET', '/calendar/export?all=1&mine=1');
ok('B09 asked for by a visitor, "events I can see" is the public download', $has($a, 'Walrus') === false && $has($a, 'Zebra') === true, said($a));
$a = req($jars['outsider'], 'GET', '/calendar/export?all=1&mine=1');
ok('B10 asked for by somebody who is not a member, no members-only event is given', $has($a, 'Walrus') === false, said($a));
$a = req($jars['member'], 'GET', '/account/calendar-feed');
ok('B11 before a feed address is made, the page says there is none', $has($a, "You don't have an active feed URL.") === true, said($a));
$a = req($jars['member'], 'POST', '/account/calendar-feed', ['csrf_token' => $token($jars['member'], '/account/calendar-feed'), 'action' => 'regenerate']);
ok('B12 the new feed address uses this portal\'s own scheme and host', preg_match('#http://127\.0\.0\.1:' . $port . '/calendar\.ics\?token=[0-9a-f]{64}#', $a['body']) === 1, said($a));
ok('B13 beside the new address the page no longer says there is none', $has($a, "You don't have an active feed URL.") === false && $has($a, 'Your feed URL is active.') === true);
ok('B14 the QR picture is drawn into the page, so the secret is in no picture address', $has($a, 'data:image/') === true && $has($a, 'qr?content=') === false);
$a = req($jars['member'], 'GET', '/account');
ok('B15 the account page links to the calendar feed', $a['status'] === 200 && $has($a, 'account/calendar-feed') === true, said($a));

head('B. Suggestions waiting');
$a = req($jars['orgadm'], 'GET', '/calendar/manage');
ok('B16 Manage Events says one suggestion is waiting', $a['status'] === 200 && $has($a, 'Suggestions waiting (1)') === true, said($a));
ok('B17 Manage Events links to the series page', $has($a, 'calendar/manage/series"') === true);
ok('B18 each event links to its coordinators', $has($a, 'admin/calendar/coordinators?eventID=942101') === true);
ok('B19 the administrator menu has an Event suggestions entry', $has($a, 'Event suggestions') === true);
$a = req($jars['orgadm'], 'GET', '/admin');
ok('B20 the Admin page says one suggestion is waiting', $a['status'] === 200 && $has($a, 'Suggestions waiting (1)') === true, said($a));
$a = req($jars['member'], 'GET', '/calendar');
ok('B21 a plain member is shown neither the badge nor the menu entry', $has($a, 'Suggestions waiting') === false && $has($a, 'admin/calendar/moderation') === false, said($a));
$a = req($jars['member'], 'GET', '/calendar/manage');
ok('B22 a plain member still cannot open Manage Events', $a['status'] === 403, said($a));

head('B. Manage Events: order, search, past');
$a = req($jars['orgadm'], 'GET', '/calendar/manage');
$zebra  = strpos($a['body'], '<strong>Zebra public picnic</strong>');
$walrus = strpos($a['body'], '<strong>Walrus members supper</strong>');
ok('B23 coming events are listed soonest first', $zebra !== false && $walrus !== false && $zebra < $walrus, said($a));
ok('B24 an event that is over is not in the coming list', $has($a, 'Otter bygone fete') === false);
$a = req($jars['orgadm'], 'GET', '/calendar/manage?past=1');
ok('B25 "Past events" shows the event that is over, and not the coming ones', $has($a, 'Otter bygone fete') === true && $has($a, '<strong>Zebra public picnic</strong>') === false, said($a));
$a = req($jars['orgadm'], 'GET', '/calendar/manage?q=walrus');
ok('B26 searching by name finds the one event', $has($a, '<strong>Walrus members supper</strong>') === true && $has($a, '<strong>Zebra public picnic</strong>') === false, said($a));
$a = req($jars['orgadm'], 'GET', '/calendar/manage?q=' . urlencode('%'));
ok('B27 a percent sign in the search is a percent sign, not "anything"', $has($a, '<strong>Zebra public picnic</strong>') === false, said($a));

// Zebra (942101, public, to come), Walrus (942102, members only, to come).
$slugOf  = static fn (int $id): string => 'selftest-cp-' . $id;
$regRows = static fn (int $id): int => (int) (q('SELECT COUNT(*) AS `n` FROM `tblEventRegistrations` WHERE `eventID` = ?', 'i', [$id])[0]['n'] ?? -1);
$register = static function (string $jar, int $id) use ($token, $slugOf): array {
    // The token comes from a page that always draws one, so a refusal below
    // is the registration rule's and not the form token's.
    $t = $token($jar, '/calendar/event/register?slug=selftest-cp-942101');

    return req($jar, 'POST', '/calendar/event/register/save', ['csrf_token' => $t, 'slug' => $slugOf($id), 'fullName' => 'Selftest Registrant', 'registeredFor' => 'me']);
};
$save = static function (int $id, array $extra) use ($token, $jars, $day, $slugOf): array {
    $row = q('SELECT * FROM `tblEvents` WHERE `eventID` = ?', 'i', [$id])[0];
    $t   = $token($jars['orgadm'], '/calendar/manage?edit=' . $id);

    return req($jars['orgadm'], 'POST', '/calendar/manage/save', array_merge([
        'csrf_token' => $t, 'action' => 'update', 'eventID' => (string) $id,
        'eventName' => (string) $row['eventName'], 'status' => 'published',
        'startDateTime' => substr(str_replace(' ', 'T', (string) $row['startDateTime']), 0, 16),
        'endDateTime' => substr(str_replace(' ', 'T', (string) $row['endDateTime']), 0, 16),
        'timezone' => 'Europe/London',
    ], (int) $row['isPublic'] === 1 ? ['isPublic' => '1'] : [], $extra));
};

head('C. Registration is switched on from the event form, and only there');
$a = req($jars['orgadm'], 'GET', '/calendar/manage?edit=942101');
ok('C01 the event form has the registration switch', $a['status'] === 200 && $has($a, 'name="registrationEnabled"') === true, said($a));
$a = req($jars['member'], 'GET', '/calendar/event?slug=' . $slugOf(942101));
ok('C02 while it is off a member sees no Register button', $a['status'] === 200 && $has($a, 'data-event-register') === false, said($a));
$a = req($jars['member'], 'GET', '/calendar/event/register?slug=' . $slugOf(942101));
ok('C03 while it is off the form is a whole page saying so, with a way back', $a['status'] === 404 && $has($a, 'data-registration-refusal="off"') === true && $has($a, 'Back to the event') === true && $has($a, 'name="medicalNotes"') === false, said($a));

$a = $save(942101, ['registrationFields' => '1', 'registrationEnabled' => '1']);
ok('C04 an administrator switches it on', (int) q('SELECT `registrationEnabled` AS `v` FROM `tblEvents` WHERE `eventID` = 942101')[0]['v'] === 1, said($a));
$a = $save(942101, []);
ok('C05 a save that did not carry the registration boxes leaves it on', (int) q('SELECT `registrationEnabled` AS `v` FROM `tblEvents` WHERE `eventID` = 942101')[0]['v'] === 1, said($a));
$a = req($jars['member'], 'GET', '/calendar/event?slug=' . $slugOf(942101));
ok('C06 now a plain member sees the Register button', $has($a, 'data-event-register') === true, said($a));
$a = req($jars['member'], 'GET', '/calendar/event/register?slug=' . $slugOf(942101));
ok('C07 and gets the form', $a['status'] === 200 && $has($a, 'name="medicalNotes"') === true, said($a));
$before = $regRows(942101);
$a = $register($jars['member'], 942101);
ok('C08 and can register, with no anti-robot check set up', $regRows(942101) === $before + 1, said($a));
// A visitor, on the same public event, while no anti-robot check is set up (D-240).
$before = $regRows(942101);
$anon   = $child . $sep . 'jar-anon.txt';
$a = req($anon, 'GET', '/calendar/event/register?slug=' . $slugOf(942101));
ok('C08a a visitor is told registration is for members at the moment, and gets no form', $a['status'] === 403 && $has($a, 'data-registration-refusal="members-only"') === true && $has($a, 'name="medicalNotes"') === false, said($a));
$t = $token($anon, '/login');
$a = req($anon, 'POST', '/calendar/event/register/save', ['csrf_token' => $t, 'slug' => $slugOf(942101), 'fullName' => 'Selftest Visitor']);
ok('C08b and a registration a visitor posts by hand is refused', $t !== '' && $a['status'] === 403 && $has($a, 'data-registration-refusal="members-only"') === true, said($a));
ok('C08c and nothing is stored', $regRows(942101) === $before);

// #1219: a provider that is set up but switched off for suggestions protects
// nothing, so the suggestion form goes back to members only.
$robotRows = [];
foreach (['auth.turnstile.siteKey', 'auth.turnstile.secretKey', 'calendar.publicSubmit.requireCaptcha'] as $key) {
    $robotRows[$key] = q('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
}
$robotSet = static function (string $key, string $value): void {
    q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
    q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, ?, ?, \'\', 0)', 'ss', [$key, $value]);
};
$robotSet('auth.turnstile.siteKey', 'selftest-site-key');
$robotSet('auth.turnstile.secretKey', 'selftest-secret-key');
$robotSet('calendar.publicSubmit.requireCaptcha', 'true');
$a = req('', 'GET', '/calendar/submit');
ok('C08d with a robot check set up and switched on, a visitor gets the suggestion form', $a['status'] === 200 && $has($a, 'name="eventName"') === true && $has($a, 'data-suggest-members-only') === false, said($a));
$robotSet('calendar.publicSubmit.requireCaptcha', 'false');
$a = req('', 'GET', '/calendar/submit');
ok('C08e with the robot check switched off, a visitor is told suggestions are for members', $a['status'] === 200 && $has($a, 'data-suggest-members-only') === true && $has($a, 'name="eventName"') === false, said($a));
foreach ($robotRows as $key => $rows) {
    if ($rows === []) {
        q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
    } else {
        $robotSet($key, (string) $rows[0]['settingValue']);
    }
}

$a = req($jars['member'], 'GET', '/calendar/event/register?slug=' . $slugOf(942102));
ok('C09 the members-only event with registration off says so to a member', $a['status'] === 404 && $has($a, 'data-registration-refusal="off"') === true, said($a));
$save(942102, ['registrationFields' => '1', 'registrationEnabled' => '1']);
$a = req($jars['outsider'], 'GET', '/calendar/event/register?slug=' . $slugOf(942102));
ok('C10 somebody who is not a member gets neither the form nor the event\'s name', $has($a, 'name="medicalNotes"') === false && $has($a, 'Walrus') === false, said($a));
$a = req('', 'GET', '/calendar/event/register?slug=' . $slugOf(942102));
ok('C11 a visitor gets neither the form nor the name of a members-only event', $has($a, 'name="medicalNotes"') === false && $has($a, 'Walrus') === false, said($a));
$before = $regRows(942102);
$a = $register('' . $jars['outsider'], 942102);
ok('C12 and a non-member cannot post a registration for it', $regRows(942102) === $before, said($a));

$save(942101, ['registrationFields' => '1', 'registrationEnabled' => '1', 'registrationOpensAt' => $day(5) . 'T09:00']);
$a = req($jars['member'], 'GET', '/calendar/event/register?slug=' . $slugOf(942101));
ok('C13 before the opening time the page says when it opens', $a['status'] === 403 && $has($a, 'data-registration-refusal="not-yet"') === true, said($a));
$before = $regRows(942101);
q('UPDATE `tblEvents` SET `registrationOpensAt` = NULL WHERE `eventID` = 942101');
$t = $token($jars['member'], '/calendar/event/register?slug=' . $slugOf(942101));
q('UPDATE `tblEvents` SET `registrationClosesAt` = ? WHERE `eventID` = 942101', 's', [$day(-2) . ' 09:00:00']);
$a = req($jars['member'], 'POST', '/calendar/event/register/save', ['csrf_token' => $t, 'slug' => $slugOf(942101), 'fullName' => 'Too late']);
ok('C14 after the closing time a posted registration is refused and nothing is stored', $a['status'] === 403 && $has($a, 'data-registration-refusal="closed"') === true && $regRows(942101) === $before, said($a));
$save(942101, ['registrationFields' => '1', 'registrationEnabled' => '1', 'registrationOpensAt' => $day(8) . 'T09:00', 'registrationClosesAt' => $day(6) . 'T09:00']);
$a = req($jars['orgadm'], 'GET', '/calendar/manage');
ok('C15 a closing time before the opening time is refused', $has($a, 'Registration cannot close before it opens.') === true, said($a));
$t = $token($jars['member'], '/calendar');
req($jars['member'], 'POST', '/calendar/manage/save', ['csrf_token' => $t, 'action' => 'update', 'eventID' => '942101', 'registrationFields' => '1', 'eventName' => 'x', 'startDateTime' => $day(10) . 'T10:00']);
ok('C16 a plain member cannot change the switch', (int) q('SELECT `registrationEnabled` AS `v` FROM `tblEvents` WHERE `eventID` = 942101')[0]['v'] === 1);

head('C. A refused new event keeps what was typed');
$t = $token($jars['orgadm'], '/calendar/manage');
req($jars['orgadm'], 'POST', '/calendar/manage/save', ['csrf_token' => $t, 'action' => 'create', 'eventName' => 'Quokka fun day', 'description' => 'Bring a rug', 'startDateTime' => $day(12) . 'T15:00', 'endDateTime' => $day(12) . 'T09:00', 'timezone' => 'Europe/London']);
$a = req($jars['orgadm'], 'GET', '/calendar/manage');
ok('C17 the form comes back open with the name and description in it', $has($a, 'value="Quokka fun day"') === true && $has($a, '>Bring a rug</textarea>') === true && $has($a, 'collapse show mb-4" id="createEventForm"') === true, said($a));
$a = req($jars['orgadm'], 'GET', '/calendar/manage');
ok('C18 once only', $has($a, 'Quokka fun day') === false, said($a));
$a = req($jars['orgadm'], 'GET', '/calendar/manage?edit=99999999');
ok('C19 an edit address for an event that does not exist says so', $has($a, 'That event was not found.') === true, said($a));

head('C. RSVP');
$t = $token($jars['member'], '/calendar/event?slug=' . $slugOf(942101));
req($jars['member'], 'POST', '/calendar/rsvp', ['csrf_token' => $t, 'eventID' => '942101', 'slug' => $slugOf(942101), 'response' => 'maybe']);
$a = req($jars['member'], 'GET', '/calendar/event?slug=' . $slugOf(942101));
ok('C20 the answer to an RSVP is shown on the event page', $has($a, 'data-event-flash') === true && $has($a, 'RSVP saved') === true, said($a));
ok('C21 a plain member is not shown who answered', $has($a, 'data-rsvp-names') === false);
$a = req($jars['orgadm'], 'GET', '/calendar/event?slug=' . $slugOf(942101));
ok('C22 an administrator is shown who answered', $has($a, 'data-rsvp-names') === true, said($a));
$a = req($jars['member'], 'GET', '/calendar/event?slug=' . $slugOf(942104));
ok('C23 an event that is over shows no RSVP buttons', $a['status'] === 200 && $has($a, 'data-rsvp-over') === true && $has($a, 'value="going"') === false, said($a));
$t = $token($jars['member'], '/calendar/event?slug=' . $slugOf(942101));
req($jars['member'], 'POST', '/calendar/rsvp', ['csrf_token' => $t, 'eventID' => '942104', 'slug' => $slugOf(942104), 'response' => 'going']);
ok('C24 and a posted answer for it is refused', (int) q('SELECT COUNT(*) AS `n` FROM `tblEventRSVPs` WHERE `eventID` = 942104')[0]['n'] === 0);

head('C. Small things');
$a = req($jars['member'], 'GET', '/calendar?view=year&date=9999');
ok('C25 the year 9999 shows this year instead', $a['status'] === 200 && str_contains((string) preg_replace('#<ul class="dropdown-menu dropdown-menu-end">.*?</ul>#s', '', $a['body']), '9999') === false /* the language menu keeps the address (798410e) */ && $has($a, date('Y')) === true, said($a));
$a = req($jars['member'], 'GET', '/calendar?view=week');
ok('C26 the week view says where to open its grid, and asks for no prompts over it', $has($a, 'data-cal-open-at="') === true && $has($a, 'data-portal-no-prompts') === true, said($a));
$a = req($jars['member'], 'GET', '/account');
ok('C27 other pages still allow the tour and the install prompt', $a['status'] === 200 && $has($a, 'data-portal-no-prompts') === false, said($a));
q("UPDATE `tblEvents` SET `startDateTime` = '2027-10-31 10:00:00', `endDateTime` = '2027-10-31 12:00:00' WHERE `eventID` = 942101");
$siteZone = (string) q('SELECT `timezone` AS `v` FROM `tblSites` WHERE `siteID` = 1')[0]['v'];
q("UPDATE `tblSites` SET `timezone` = 'Europe/London' WHERE `siteID` = 1");
$a = req('', 'GET', '/calendar/export?id=942101');
q('UPDATE `tblSites` SET `timezone` = ? WHERE `siteID` = 1', 's', [$siteZone]);
ok('C28 the calendar file gives the autumn change at 02:00 on the old clock', $a['status'] === 200 && preg_match('/BEGIN:STANDARD\r\nDTSTART:\d{8}T020000\r\nTZOFFSETFROM:\+0100/', $a['body']) === 1, said($a));
// An event on another clock than the organisation's: the file must describe
// that clock too, and Tokyo's (which never changes) is nine hours ahead.
$zoneWas = (string) q('SELECT `timezone` AS `v` FROM `tblEvents` WHERE `eventID` = 942101')[0]['v'];
q("UPDATE `tblEvents` SET `timezone` = 'Asia/Tokyo' WHERE `eventID` = 942101");
q("UPDATE `tblSites` SET `timezone` = 'Europe/London' WHERE `siteID` = 1");
$a = req('', 'GET', '/calendar/export?id=942101');
q('UPDATE `tblSites` SET `timezone` = ? WHERE `siteID` = 1', 's', [$siteZone]);
q('UPDATE `tblEvents` SET `timezone` = ? WHERE `eventID` = 942101', 's', [$zoneWas]);
ok('C28a the calendar file describes the event\'s own zone as well as the organisation\'s', $a['status'] === 200 && str_contains($a['body'], "TZID:Asia/Tokyo\r\n") === true && str_contains($a['body'], "TZID:Europe/London\r\n") === true && str_contains($a['body'], 'DTSTART;TZID=Asia/Tokyo:20271031T100000') === true, said($a));
ok('C28b a zone whose clocks never change is given its real offset', preg_match('/TZID:Asia\/Tokyo\r\nBEGIN:STANDARD\r\nDTSTART:19700101T000000\r\nTZOFFSETFROM:\+0900\r\nTZOFFSETTO:\+0900/', $a['body']) === 1, said($a));
$t = $token($jars['orgadm'], '/calendar/manage');
req($jars['orgadm'], 'POST', '/calendar/manage/save', ['csrf_token' => $t, 'action' => 'create', 'eventName' => 'Echidna early walk', 'startDateTime' => '2027-03-28T01:30', 'timezone' => 'Europe/London']);
$a = req($jars['orgadm'], 'GET', '/calendar/manage');
ok('C29 a start the clocks skip is saved, with a warning', $has($a, 'does not exist in Europe/London') === true, said($a));
q("DELETE FROM `tblEvents` WHERE `eventName` = 'Echidna early walk'");
head('D. When an event is over, on its own clock');
// Kiritimati (UTC+14) and Etc/GMT+12 (UTC-12) are 26 hours apart, so a rule that
// read the server's clock, or the organisation's, gets at least one of each pair wrong.
$there = static fn (string $zone, string $change, string $format): string => (new DateTimeImmutable('now', new DateTimeZone($zone)))->modify($change)->format($format);
$west  = 'Etc/GMT+12';
$east  = 'Pacific/Kiritimati';
$clock = 'Y-m-d H:i:s';
foreach ([
    [942111, 'Axolotl today no end', $there($west, 'now', 'Y-m-d 00:00:00'), null, 1, $west],
    [942112, 'Badger today midnight end', $there($west, 'now', 'Y-m-d 00:00:00'), $there($west, 'now', 'Y-m-d 00:00:00'), 1, $west],
    [942113, 'Civet yesterday all day', $there($east, '-1 day', 'Y-m-d 00:00:00'), $there($east, '-1 day', 'Y-m-d 00:00:00'), 1, $east],
    [942114, 'Dingo ended at midnight', $there($east, '-2 days', 'Y-m-d 00:00:00'), $there($east, 'now', 'Y-m-d 00:00:00'), 1, $east],
    [942115, 'Ermine last day today', $there($west, '-2 days', 'Y-m-d 00:00:00'), $there($west, 'now', 'Y-m-d 23:59:59'), 1, $west],
    [942116, 'Ferret just finished', $there($east, '-3 hours', $clock), $there($east, '-1 hour', $clock), 0, $east],
    [942117, 'Gecko still going', $there($west, '-1 hour', $clock), $there($west, '+2 hours', $clock), 0, $west],
] as [$eventId, $name, $start, $end, $allDay, $zone]) {
    q('INSERT INTO `tblEvents` (`eventID`, `siteID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `isAllDay`, `timezone`, `status`, `isPublic`, `registrationEnabled`) VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, 1, 1)', 'issssiss', [$eventId, $name, $slugOf($eventId), $start, $end, $allDay, $zone, 'published']);
}
$listed = static function (string $name, bool $past) use ($jars, $has): bool {
    $a = req($jars['orgadm'], 'GET', '/calendar/manage?q=' . urlencode($name) . ($past === true ? '&past=1' : ''));

    return $a['status'] === 200 && $has($a, '<strong>' . $name . '</strong>') === true;
};
foreach ([
    ['D01 an all-day event with no end is coming all through its day', 'Axolotl today no end', false],
    ['D02 an all-day event stored as ending at its own midnight is coming all through its day', 'Badger today midnight end', false],
    ['D03 an all-day event is past the day after', 'Civet yesterday all day', true],
    ['D04 an event of several days whose end is exactly midnight is past once that midnight has gone', 'Dingo ended at midnight', true],
    ['D05 an event of several days is coming on its last day', 'Ermine last day today', false],
    ['D06 a timed event that finished an hour ago on its own clock is past', 'Ferret just finished', true],
    ['D07 a timed event still going on its own clock is coming', 'Gecko still going', false],
] as [$label, $name, $past]) {
    ok($label, $listed($name, $past) === true && $listed($name, !$past) === false);
}

$a = req($jars['member'], 'GET', '/calendar/event/register?slug=' . $slugOf(942117));
ok('D08 an event still going on its own clock has its registration form', $a['status'] === 200 && $has($a, 'name="medicalNotes"') === true, said($a));
$a = req($jars['member'], 'GET', '/calendar/event/register?slug=' . $slugOf(942111));
ok('D09 so does an all-day event on its own day', $a['status'] === 200 && $has($a, 'name="medicalNotes"') === true, said($a));
$a = req($jars['member'], 'GET', '/calendar/event/register?slug=' . $slugOf(942116));
ok('D10 an event that has ended on its own clock has no registration form, and the page says it has closed', $a['status'] === 403 && $has($a, 'data-registration-refusal="closed"') === true && $has($a, 'name="medicalNotes"') === false, said($a));
$a = req($jars['member'], 'GET', '/calendar/event/register?slug=' . $slugOf(942113));
ok('D11 nor has an all-day event the day after', $a['status'] === 403 && $has($a, 'data-registration-refusal="closed"') === true, said($a));
foreach ([[942116, 'D12', 'a timed event that has ended'], [942113, 'D13', 'an all-day event that is over']] as [$overId, $code, $what]) {
    $before = $regRows($overId);
    $t = $token($jars['member'], '/calendar/event/register?slug=' . $slugOf(942117));
    $a = req($jars['member'], 'POST', '/calendar/event/register/save', ['csrf_token' => $t, 'slug' => $slugOf($overId), 'fullName' => 'Selftest Latecomer', 'registeredFor' => 'me']);
    ok($code . ' a registration posted for ' . $what . ' is refused and nothing is stored', $t !== '' && $a['status'] === 403 && $has($a, 'data-registration-refusal="closed"') === true && $regRows($overId) === $before, said($a));
}

head('D. A cancelled event');
$t = $token($jars['member'], '/calendar/event?slug=' . $slugOf(942117));
req($jars['member'], 'POST', '/calendar/rsvp', ['csrf_token' => $t, 'eventID' => '942117', 'slug' => $slugOf(942117), 'response' => 'going']);
$a = req($jars['orgadm'], 'GET', '/calendar/event?slug=' . $slugOf(942117));
ok('D14 premise: before it is cancelled an administrator sees who is going', $a['status'] === 200 && $has($a, 'data-rsvp-names') === true && $has($a, 'Selftest CalendarPages member') === true, said($a));
q("UPDATE `tblEvents` SET `status` = 'cancelled' WHERE `eventID` = 942117");
$a = req($jars['orgadm'], 'GET', '/calendar/event?slug=' . $slugOf(942117));
ok('D15 once it is cancelled the names are not shown', $a['status'] === 200 && $has($a, 'This event has been cancelled') === true && $has($a, 'data-rsvp-names') === false && $has($a, 'Who has answered') === false, said($a));

head('E. A draft, and the Publish button (#1238)');
$statusOf  = static fn (int $id): string => (string) q('SELECT `status` AS `v` FROM `tblEvents` WHERE `eventID` = ?', 'i', [$id])[0]['v'];
$addEvent  = static function (int $id, string $name, string $status, int $deleted) use ($day, $slugOf): void {
    q('INSERT INTO `tblEvents` (`eventID`, `siteID`, `eventName`, `eventSlug`, `description`, `startDateTime`, `endDateTime`, `isAllDay`, `timezone`, `status`, `isPublic`, `isDeleted`) VALUES (?, 1, ?, ?, ?, ?, ?, 0, ?, ?, 1, ?)', 'isssssssi', [$id, $name, $slugOf($id), 'Selftest description marker', $day(30) . ' 10:00:00', $day(30) . ' 12:00:00', 'Europe/London', $status, $deleted]);
};
$publish = static function (string $who, int $id, array $extra = []) use ($jars, $token): array {
    $t = $token($jars[$who], $who === 'orgadm' ? '/calendar/manage' : '/calendar/event?slug=selftest-cp-942101');

    return req($jars[$who], 'POST', '/calendar/manage/save', array_merge(['csrf_token' => $t, 'action' => 'publish', 'eventID' => (string) $id], $extra));
};
q("DELETE FROM `tblEvents` WHERE `siteID` = 1 AND `eventName` = 'Koala draft day'");
$t = $token($jars['orgadm'], '/calendar/manage');
req($jars['orgadm'], 'POST', '/calendar/manage/save', ['csrf_token' => $t, 'action' => 'create', 'eventName' => 'Koala draft day', 'startDateTime' => $day(25) . 'T15:00', 'endDateTime' => $day(25) . 'T16:00', 'timezone' => 'Europe/London']);
$a = req($jars['orgadm'], 'GET', '/calendar/manage');
ok('E01 a new draft says that members cannot see it yet', $has($a, 'created successfully') === true && $has($a, 'Members can&#039;t see it yet') === true, said($a));
ok('E02 and offers a Publish button', $has($a, 'data-event-publish') === true && $has($a, 'name="action" value="publish"') === true, said($a));
$a = req($jars['orgadm'], 'GET', '/calendar/manage');
ok('E03 once only', $has($a, 'data-event-publish') === false, said($a));
$t = $token($jars['orgadm'], '/calendar/manage');
req($jars['orgadm'], 'POST', '/calendar/manage/save', ['csrf_token' => $t, 'action' => 'create', 'eventName' => 'Koala draft day', 'status' => 'published', 'startDateTime' => $day(26) . 'T15:00', 'timezone' => 'Europe/London']);
$a = req($jars['orgadm'], 'GET', '/calendar/manage');
ok('E04 an event created published says nothing about drafts and offers no button', $has($a, 'created successfully') === true && $has($a, 'see it yet, because') === false && $has($a, 'data-event-publish') === false, said($a));
q("DELETE FROM `tblEvents` WHERE `siteID` = 1 AND `eventName` = 'Koala draft day'");

$addEvent(942150, 'Badger draft walk', 'draft', 0);
$addEvent(942151, 'Badger hidden walk', 'draft', 1);
$addEvent(942152, 'Badger cancelled walk', 'cancelled', 0);
$a = req($jars['orgadm'], 'GET', '/calendar/event?slug=' . $slugOf(942150));
ok('E05 an administrator looking at a draft is offered Publish', $a['status'] === 200 && $has($a, 'data-event-publish') === true, said($a));
$a = req($jars['orgadm'], 'GET', '/calendar/event?slug=' . $slugOf(942105));
ok('E06 but not for a suggestion still waiting to be approved', $a['status'] === 200 && $has($a, 'Draft - not visible to the public') === true && $has($a, 'data-event-publish') === false, said($a));
$a = $publish('member', 942150);
ok('E07 a plain member cannot publish', $a['status'] === 403 && $statusOf(942150) === 'draft', said($a));
$a = $publish('orgadm', 942105);
ok('E08 a waiting suggestion is refused and stays a draft', $statusOf(942105) === 'draft', said($a));
$b = req($jars['orgadm'], 'GET', '/calendar/manage');
ok('E09 and the refusal says why', $has($b, 'still waiting to be approved') === true, said($b));
$a = $publish('orgadm', 942151);
ok('E10 a hidden or deleted event is refused', $statusOf(942151) === 'draft', said($a));
$a = $publish('orgadm', 942152);
ok('E11 a cancelled event is not published by the button', $statusOf(942152) === 'cancelled', said($a));
$a = $publish('orgadm', 99999999);
$b = req($jars['orgadm'], 'GET', '/calendar/manage');
ok('E12 a number nobody has is "not found"', $has($b, 'could not be found here') === true, said($b));
$a = req($jars['orgadm'], 'POST', '/calendar/manage/save', ['csrf_token' => str_repeat('0', 64), 'action' => 'publish', 'eventID' => '942150']);
ok('E13 without the form token nothing is published', $statusOf(942150) === 'draft', said($a));
$a = $publish('orgadm', 942150, ['back' => 'event']);
ok('E14 an administrator publishes the draft, and comes back to its page', $statusOf(942150) === 'published' && $a['status'] === 302 && str_contains($a['location'], 'calendar/event?slug=' . $slugOf(942150)) === true, said($a));
$a = req($jars['member'], 'GET', '/calendar/event?slug=' . $slugOf(942150));
ok('E15 and members can now open it', $a['status'] === 200 && $has($a, 'Badger draft walk') === true, said($a));
$a = $publish('orgadm', 942150, ['back' => 'https://elsewhere.invalid/']);
ok('E16 pressed again nothing changes, and `back` is never used as an address', $statusOf(942150) === 'published' && str_contains($a['location'], 'elsewhere') === false && str_contains($a['location'], 'calendar/manage') === true, said($a));

head('E. Add event, More and Filter (#1238)');
$a = req($jars['orgadm'], 'GET', '/calendar?view=month');
ok('E17 an administrator has an Add event button on the calendar', $a['status'] === 200 && $has($a, 'data-calendar-add-event') === true && $has($a, 'calendar/manage?new=1') === true, said($a));
$a = req($jars['member'], 'GET', '/calendar?view=month');
ok('E18 a member has not', $a['status'] === 200 && $has($a, 'data-calendar-add-event') === false, said($a));
$a = req($jars['orgadm'], 'GET', '/calendar/manage?new=1');
ok('E19 the button lands on the create form, open', $has($a, 'collapse show mb-4" id="createEventForm"') === true, said($a));
$a = req($jars['orgadm'], 'GET', '/calendar/manage');
ok('E20 which is closed otherwise', $has($a, 'collapse mb-4" id="createEventForm"') === true, said($a));
$more = preg_match('/data-manage-more>.*?<\/ul>/s', $a['body'], $m) === 1 ? $m[0] : '';
ok('E21 the five management pages are in the More menu', $more !== '' && array_filter(['calendar/manage/series', 'calendar/manage/types', 'calendar/manage/month-themes', 'calendar/manage/import', 'admin/settings/repeats'], static fn (string $p): bool => str_contains($more, $p) === false) === [], $more);
$a = req($jars['member'], 'GET', '/calendar?view=month');
ok('E22 the filters start closed behind a Filter button', $has($a, 'data-calendar-filter-toggle') === true && $has($a, '<div class="collapse" id="cal-filters">') === true, said($a));
$a = req($jars['member'], 'GET', '/calendar?view=list&q=Zebra');
ok('E23 and start open when one is set', $has($a, '<div class="collapse show" id="cal-filters">') === true, said($a));

head('E. RSVP (#1238)');
$slug   = $slugOf(942150);
$page   = '/calendar/event?slug=' . $slug;
$mine   = static fn (): array => q('SELECT `response`, `guestCount` FROM `tblEventRSVPs` WHERE `eventID` = 942150 AND `userID` = ?', 'i', [U_MEMBER]);
$answer = static function (array $fields) use ($jars, $token, $page, $slug): array {
    return req($jars['member'], 'POST', '/calendar/rsvp', array_merge(['csrf_token' => $token($jars['member'], $page), 'eventID' => '942150', 'slug' => $slug], $fields));
};
$a = req($jars['member'], 'GET', $page);
ok('E24 the RSVP form is on the page once', substr_count($a['body'], 'data-rsvp-form') === 1, said($a));
ok('E25 all three answers are offered, none pressed, and nothing to clear', $has($a, 'value="going"') === true && $has($a, 'value="maybe"') === true && $has($a, 'value="not_going"') === true && $has($a, 'aria-pressed="true"') === false && $has($a, 'Clear my answer') === false, said($a));
ok('E26 it comes before the description, which is where a phone shows it', strpos($a['body'], 'data-rsvp-form') !== false && strpos($a['body'], 'data-rsvp-form') < strrpos($a['body'], 'Selftest description marker'), said($a));
$answer(['response' => 'not_going']);
$a = req($jars['member'], 'GET', $page);
ok('E27 the answer given is the one pressed, and is not a submit button', preg_match('/<button type="button"\s+class="btn btn-secondary active"\s+aria-pressed="true"/', $a['body']) === 1 && $has($a, 'value="not_going"') === false, said($a));
ok('E28 it reads "Can\'t go" and can be cleared', $has($a, 'Can&#039;t go') === true && $has($a, 'Clear my answer') === true, said($a));
$answer(['response' => 'cancel']);
ok('E29 "Clear my answer" deletes the answer', $mine() === []);
$answer(['response' => 'going', 'guestCount' => '2']);
$answer(['response' => 'going']);
ok('E30 the same answer posted again leaves the guests as they were', count($mine()) === 1 && (int) $mine()[0]['guestCount'] === 2, json_encode($mine()));
$a = $answer(['response' => 'maybe', 'back' => 'home']);
ok('E31 back=home stores the answer and returns to the home page', $a['status'] === 302 && parse_url($a['location'], PHP_URL_PATH) === '/' && $mine()[0]['response'] === 'maybe', said($a));
$a = $answer(['response' => 'going', 'back' => 'https://elsewhere.invalid/']);
ok('E32 any other value of back returns to the event page, never to that value', $a['status'] === 302 && str_contains($a['location'], 'calendar/event?slug=' . $slug) === true && str_contains($a['location'], 'elsewhere') === false, said($a));

q('DELETE FROM `tblEventRegistrations` WHERE `eventID` BETWEEN 942101 AND 942199');
q('DELETE FROM `tblEventRSVPs` WHERE `eventID` BETWEEN 942101 AND 942199');

stopServer();
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
