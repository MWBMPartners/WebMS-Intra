<?php
// Path: tools/task-recurrence-selftest.php
/**
 * Repeating tasks: completing one and making the next (#1061, #1062; D-307).
 *
 * Needs a MySQL/MariaDB database named selftest_* built from
 * web/_sql/full_schema.sql (rows numbered 944000-944099, removed afterwards)
 * and starts its own web server with several workers on SELFTEST_WEB_PORT
 * (default 9896) over a scratch copy of web/.
 *
 *   A. The date rule on its own, with no database: 31st, 29 February, the
 *      reminder keeping its days and time, the end date, the year 10000.
 *   B. The page: completing, completing again, a deleted task, somebody
 *      else's task, the day a series belongs to when a task is edited, and
 *      when a reminder is re-armed.
 *   C. The API, by sign-in session and by API key, and another
 *      organisation's task from the page and by key.
 *   D. The page and the API completing the SAME task at once: the test holds
 *      the row's lock, both requests wait on it, and exactly one next task
 *      may exist afterwards.
 *
 * WHAT IT CANNOT SHOW: a real browser; MariaDB unless it is pointed at one.
 */

declare(strict_types=1);

/** Every row this test inserts has one of these numbers, or the next ones. */
const ADMIN  = 944001;
const MEMBER = 944002;
const OTHER  = 944003;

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
$sep    = DIRECTORY_SEPARATOR;
$repo   = (string) realpath(dirname(__DIR__));
$webSrc = $repo . $sep . 'web';
$parentRaw = getenv('SELFTEST_WEB_DIR');
$parent    = realpath(($parentRaw === false || $parentRaw === '') ? sys_get_temp_dir() : (string) $parentRaw);
if ($parent === false || is_dir($parent) === false) {
    refuse('the scratch parent folder (SELFTEST_WEB_DIR) does not exist');
}
if (str_starts_with($repo . $sep, $parent . $sep) === true || str_starts_with($parent . $sep, $repo . $sep) === true) {
    refuse("the scratch parent folder '{$parent}' and the repository must not contain each other; choose another with SELFTEST_WEB_DIR");
}
$portRaw = getenv('SELFTEST_WEB_PORT');
$port    = ($portRaw === false || $portRaw === '') ? 9896 : (int) $portRaw;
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

/** ✅ Report one check. `$detail` is shown only on failure. */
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

/** @param list<mixed> $params */
function one(string $sql, string $types = '', array $params = []): ?array
{
    return q($sql, $types, $params)[0] ?? null;
}

/** Remove this run's rows and what the portal wrote about its people; answers how many are left. */
function removeWorld(): int
{
    q('SET FOREIGN_KEY_CHECKS = 0');
    $left = 0;
    try {
        q('DELETE FROM `tblTasks` WHERE `assignedToID` BETWEEN 944000 AND 944099 OR `createdByID` BETWEEN 944000 AND 944099 OR `title` LIKE \'Selftest tr %\'');
        q('DELETE FROM `tblApiKeys` WHERE `name` = \'Selftest tr key\'');
        q('DELETE FROM `tblSites` WHERE `siteKey` = \'selftest-tr-other\'');
        foreach (['tblActivityLogs', 'tblAuditTrail', 'tblLocalAccounts', 'tblUserSites', 'tblUsers'] as $table) {
            q('DELETE FROM `' . $table . '` WHERE `userID` BETWEEN 944000 AND 944099');
            $left += (int) (one('SELECT COUNT(*) AS n FROM `' . $table . '` WHERE `userID` BETWEEN 944000 AND 944099')['n'] ?? 0);
        }
    } finally {
        q('SET FOREIGN_KEY_CHECKS = 1');
    }

    return $left;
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

/** Put back everything this run changed, ONCE. Also registered as a shutdown function. */
function cleanup(): void
{
    global $state;
    if ($state['started'] === false || $state['cleaned'] === true) {
        return;
    }
    $state['cleaned'] = true;
    if (is_resource($state['proc']) === true) {
        // With several workers, ending the server's first process leaves the
        // others listening on the port, so end its children first. Only ones
        // whose parent is the server this run started.
        $pid = (int) proc_get_status($state['proc'])['pid'];
        exec('pkill -P ' . $pid . ' 2>/dev/null');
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
        && @file_get_contents($child . DIRECTORY_SEPARATOR . '.task-recurrence-selftest-owner') === $state['token']) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
}

/**
 * One real HTTP request to the server this run started, built but not sent.
 * An answer without this run's header is returned as status -1.
 *
 * @param array<string,mixed>|string|null $post
 */
function handle(string $jar, string $method, string $path, array|string|null $post = null, array $headers = []): \CurlHandle
{
    global $port;
    $h = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($h, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_HTTPHEADER => array_merge(['Expect:', 'Accept-Language: en'], $headers),
    ]);
    if ($jar !== '') {
        curl_setopt($h, CURLOPT_COOKIEJAR, $jar);
        curl_setopt($h, CURLOPT_COOKIEFILE, $jar);
    }
    if ($method === 'POST') {
        curl_setopt($h, CURLOPT_POST, true);
        curl_setopt($h, CURLOPT_POSTFIELDS, is_array($post) === true ? http_build_query($post) : (string) $post);
    }

    return $h;
}

/** @return array{status:int, location:string, body:string} */
function answer(\CurlHandle $h, string|bool|null $raw): array
{
    global $state;
    if (is_string($raw) === false || $raw === '') {
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($h)];
    }
    $headSize = (int) curl_getinfo($h, CURLINFO_HEADER_SIZE);
    $head     = substr($raw, 0, $headSize);
    if (preg_match('/^X-Task-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
        return ['status' => -1, 'location' => '', 'body' => 'an answer from a server this run did not start'];
    }

    return [
        'status'   => (int) curl_getinfo($h, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S*)\s*$/mi', $head, $l) === 1 ? $l[1] : '',
        'body'     => substr($raw, $headSize),
    ];
}

/** @param array<string,mixed>|string|null $post */
function req(string $jar, string $method, string $path, array|string|null $post = null, array $headers = []): array
{
    $h = handle($jar, $method, $path, $post, $headers);

    return answer($h, curl_exec($h));
}

/** The form token on a page. */
function token(string $html): string
{
    return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $m) === 1 ? $m[1] : '';
}

register_shutdown_function('cleanup');

// =============================================================================
// 🏗️ The world, the scratch copy and the server
// =============================================================================
$state['started'] = true;
if (removeWorld() > 0) {
    refuse('rows with this test\'s numbers (944000 to 944099) are in the database and could not be removed');
}
$site = (int) (one('SELECT MIN(siteID) AS s FROM tblSites WHERE isActive = 1')['s'] ?? 0);
if ($site <= 0) {
    refuse('the database has no organisation: load web/_sql/full_schema.sql first');
}

// The two people.
$password = bin2hex(random_bytes(12)) . 'Aa1!';
$hash     = password_hash($password, PASSWORD_DEFAULT);
foreach ([[ADMIN, 'admin', 1], [MEMBER, 'member', 0], [OTHER, 'other', 0]] as [$id, $who, $admin]) {
    q('INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin) VALUES (?, ?, ?, 1, ?, ?)', 'issii',
        [$id, 'Task Selftest ' . ucfirst($who), "selftest-tr-{$who}@task.selftest.invalid", $admin, $admin]);
    q('INSERT INTO tblUserSites (userID, siteID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES (?, ?, 1, ?, ?)', 'iiii', [$id, $site, $admin, $admin]);
    q('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)', 'iss', [$id, 'selftest-tr-' . $who, $hash]);
}

// The scratch copy of web/, with a throwaway connection file and key.
$child = $parent . $sep . 'task-recurrence-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.task-recurrence-selftest-owner', $state['token']); // the marker FIRST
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
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\n// Written by tools/task-recurrence-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router: imitates web/public_html/.htaccess and marks every answer.
$router = <<<'ROUTER'
<?php
// Written by tools/task-recurrence-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Task-Selftest: __TOKEN__');
$root = (string) realpath(__DIR__ . '/web/public_html');
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (preg_match('#(^|/)\.(?!well-known)#', $uri) === 1) { http_response_code(403); exit('403'); }
if (preg_match('#\.(php\d?|phtml|phar)$#i', $uri) === 1 && in_array($uri, ['/index.php', '/api-docs/index.php', '/error.php'], true) === false) { http_response_code(404); exit('404'); }
// Required at the TOP LEVEL, never inside a function: the portal's start-up
// sets $mysqli and $SETTINGS as globals.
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

// The server: its command as a list (no shell in between).
$env = getenv();
$env['PHP_CLI_SERVER_WORKERS'] = '4'; // two requests must be able to run at once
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

echo "\nRepeating tasks — self-test (#1061, #1062)\n";
echo 'PHP ' . PHP_VERSION . ', database ' . (string) one('SELECT VERSION() AS v')['v'] . "\n";

/** Sign one made-up person in through the real sign-in page; returns their cookie jar. */
function signIn(string $who): string
{
    global $child, $sep, $password;
    $file   = $child . $sep . 'jar-' . $who . '-' . bin2hex(random_bytes(3)) . '.txt';
    $tok    = token(req($file, 'GET', '/login')['body']);
    $answer = req($file, 'POST', '/login', ['csrf_token' => $tok, 'username' => 'selftest-tr-' . $who, 'password' => $password]);
    if ($answer['status'] !== 302 || str_contains($answer['location'], '/login') === true) {
        refuse("signing in as selftest-tr-{$who} did not work (HTTP {$answer['status']} {$answer['location']})");
    }

    return $file;
}

require $webSrc . $sep . '_core' . $sep . 'I18n.php';
require $webSrc . $sep . '_core' . $sep . 'TaskRecurrence.php';

use Portal\Core\TaskRecurrence;

// =============================================================================
// A. THE RULE
// =============================================================================
echo "\nA. The date rule\n";

/** A locked-row stand-in. */
function row(?string $due, ?string $reminder, string $type, ?int $day = null, int $every = 1, ?string $end = null): array
{
    return ['isRecurring' => 1, 'recurrenceType' => $type, 'recurrenceInterval' => $every, 'recurrenceEndDate' => $end,
        'recurrenceDay' => $day, 'dueDate' => $due, 'reminderDate' => $reminder];
}

/** The series followed `$times` times: the due dates it takes. */
function series(string $due, string $type, int $times): array
{
    $dates = [];
    $task  = row($due, null, $type);
    for ($i = 0; $i < $times; $i++) {
        $next  = TaskRecurrence::nextOccurrence($task);
        $dates[] = $next['dueDate'];
        $task  = row($next['dueDate'], null, $type, $next['recurrenceDay']);
    }

    return $dates;
}

/** @param mixed $got @param mixed $want */
function same(string $label, mixed $got, mixed $want): void
{
    ok($label, $got === $want, 'got ' . json_encode($got) . ', wanted ' . json_encode($want));
}

same('A01 31 January monthly: 28 February, back to 31 March, 30 April, 31 May',
    series('2027-01-31', 'monthly', 4), ['2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31']);
same('A02 29 February yearly: 28 February for three years, then 29 February again',
    series('2028-02-29', 'yearly', 4), ['2029-02-28', '2030-02-28', '2031-02-28', '2032-02-29']);
same('A03 the 30th stays the 30th through February', series('2027-01-30', 'monthly', 2), ['2027-02-28', '2027-03-30']);
$n = TaskRecurrence::nextOccurrence(row('2027-01-31', '2027-01-29 09:30:00', 'monthly'));
same('A04 the reminder keeps two days before the due date and its time', [$n['dueDate'], $n['reminderDate'], $n['recurrenceDay']], ['2027-02-28', '2027-02-26 09:30:00', 31]);
$n = TaskRecurrence::nextOccurrence(row('2027-01-31', '2027-02-02 23:59:00', 'monthly'));
same('A05 a reminder AFTER the due date keeps its distance too', $n['reminderDate'], '2027-03-02 23:59:00');
$n = TaskRecurrence::nextOccurrence(row('2027-03-27', '2027-03-27 01:30:00', 'daily'));
same('A06 01:30 onto the morning London\'s clocks go forward stays 01:30; a daily series remembers no day',
    [$n['reminderDate'], $n['recurrenceDay']], ['2027-03-28 01:30:00', null]);
$n = TaskRecurrence::nextOccurrence(row(null, '2027-01-31 08:00:00', 'monthly'));
$m = TaskRecurrence::nextOccurrence(row(null, $n['reminderDate'], 'monthly', $n['recurrenceDay']));
same('A07 a reminder with no due date moves by the same rule', [$n['dueDate'], $n['reminderDate'], $m['reminderDate']], [null, '2027-02-28 08:00:00', '2027-03-31 08:00:00']);
same('A08 past the end date: nothing is made, and that is not "too far ahead"',
    [($n = TaskRecurrence::nextOccurrence(row('2027-01-01', null, 'weekly', null, 1, '2027-01-07')))['make'], $n['tooFarAhead']], [false, false]);
same('A09 on the end date itself it is made', TaskRecurrence::nextOccurrence(row('2027-01-01', null, 'weekly', null, 1, '2027-01-08'))['make'], true);
foreach ([['9999-12-31', 'daily', 1], ['9999-12-28', 'weekly', 1], ['9999-12-01', 'monthly', 1], ['9999-03-01', 'yearly', 1], ['2027-01-01', 'yearly', 2147483647], ['2027-01-01', 'daily', 2147483647]] as $i => [$due, $type, $every]) {
    $n = TaskRecurrence::nextOccurrence(row($due, null, $type, null, $every));
    same('A10.' . $i . ' past 9999-12-31 (' . $due . ' ' . $type . ' ' . $every . '): nothing made, said to be too far ahead', [$n['make'], $n['tooFarAhead']], [false, true]);
}
same('A11 a repeating task with no date at all makes nothing, as before', TaskRecurrence::nextOccurrence(row(null, null, 'daily'))['make'], false);
same('A12 a task that does not repeat makes nothing', TaskRecurrence::nextOccurrence(['isRecurring' => 0] + row('2027-01-01', null, 'daily'))['make'], false);

// =============================================================================
// B. THE PAGE
// =============================================================================
echo "\nB. The page\n";
$admin  = signIn('admin');
$member = signIn('member');

/** A new task straight into the database; returns its number. */
function make(array $with): int
{
    global $site, $db;
    static $n = 0;
    $n++;
    $t = $with + ['title' => 'Selftest tr ' . $n, 'assignedToID' => MEMBER, 'dueDate' => null, 'reminderDate' => null, 'recurrenceType' => null,
        'status' => 'pending', 'isDeleted' => 0, 'reminderSent' => 0, 'recurrenceDay' => null];
    q('INSERT INTO `tblTasks` (`siteID`, `title`, `assignedToID`, `createdByID`, `status`, `dueDate`, `reminderDate`, `reminderSent`, `isRecurring`, `recurrenceType`, `recurrenceDay`, `isDeleted`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        'isiisssiisii', [$site, $t['title'], $t['assignedToID'], MEMBER, $t['status'], $t['dueDate'], $t['reminderDate'], $t['reminderSent'],
            $t['recurrenceType'] === null ? 0 : 1, $t['recurrenceType'], $t['recurrenceDay'], $t['isDeleted']]);

    return (int) $db->insert_id;
}

function nexts(int $id): array
{
    return q('SELECT * FROM `tblTasks` WHERE `parentTaskID` = ? ORDER BY `taskID`', 'i', [$id]);
}

function statusOf(int $id): string
{
    return (string) (one('SELECT `status` FROM `tblTasks` WHERE `taskID` = ?', 'i', [$id])['status'] ?? '');
}

/** The message the next page shows. */
function said(string $jar): string
{
    $body = req($jar, 'GET', '/tasks')['body'];

    return preg_match('/data-portal-flash[^>]*>(.*?)<\/div>/s', $body, $m) === 1
        ? trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8')) : '';
}

function complete(string $jar, int $id): array
{
    return req($jar, 'POST', '/tasks/complete', ['csrf_token' => token(req($jar, 'GET', '/tasks?edit=0')['body']), 'taskID' => (string) $id]);
}

$t = make(['dueDate' => '2027-01-31', 'recurrenceType' => 'monthly']);
complete($member, $t);
$msg  = said($member);
$next = nexts($t);
same('B01 completing a monthly 31 January task makes one for 28 February that remembers the 31st',
    [count($next), $next[0]['dueDate'] ?? null, (int) ($next[0]['recurrenceDay'] ?? 0), statusOf($t), str_contains($msg, 'Task completed.')],
    [1, '2027-02-28', 31, 'completed', true]);
complete($member, $t);
$msg = said($member);
same('B02 pressing Complete again makes no second next task and says it is already completed',
    [count(nexts($t)), str_contains($msg, 'already completed')], [1, true]);
complete($member, (int) $next[0]['taskID']);
same('B03 the one after that is 31 March', nexts((int) $next[0]['taskID'])[0]['dueDate'] ?? null, '2027-03-31');
$d = make(['dueDate' => '2027-01-31', 'recurrenceType' => 'monthly', 'isDeleted' => 1]);
complete($member, $d);
same('B04 a deleted task is not completed and makes nothing', [statusOf($d), count(nexts($d)), str_contains(said($member), 'Task not found')], ['pending', 0, true]);
$o = make(['assignedToID' => OTHER, 'dueDate' => '2027-01-31', 'recurrenceType' => 'monthly']);
complete($member, $o);
same('B05 somebody else\'s task is refused', [statusOf($o), count(nexts($o)), str_contains(said($member), 'Only the assignee')], ['pending', 0, true]);
complete($admin, $o);
same('B06 an administrator may complete it, and the next is still the assignee\'s', [statusOf($o), (int) (nexts($o)[0]['assignedToID'] ?? 0)], ['completed', OTHER]);
$f = make(['dueDate' => '9999-12-31', 'recurrenceType' => 'daily']);
complete($member, $f);
$msg = said($member);
same('B07 a next date past the year 9999: completed, nothing made, and the message says why',
    [statusOf($f), count(nexts($f)), str_contains($msg, 'after 31 December 9999')], ['completed', 0, true]);
$r = make(['reminderDate' => '2027-01-31 08:00:00', 'recurrenceType' => 'monthly']);
complete($member, $r);
same('B08 a reminder with no due date is carried on', [nexts($r)[0]['reminderDate'] ?? null, nexts($r)[0]['dueDate'] ?? 'none'], ['2027-02-28 08:00:00', 'none']);

// The day a series belongs to, through the real form.
$save = static function (string $jar, int $id, array $fields): void {
    req($jar, 'POST', '/tasks/save', ['csrf_token' => token(req($jar, 'GET', '/tasks?edit=' . $id)['body']), 'taskID' => (string) $id,
        'priority' => 'normal', 'isRecurring' => '1', 'recurrenceType' => 'monthly'] + $fields);
};
$dayOf = static fn (int $id): ?int => ($v = one('SELECT `recurrenceDay` FROM `tblTasks` WHERE `taskID` = ?', 'i', [$id])['recurrenceDay']) === null ? null : (int) $v;
$save($member, 0, ['title' => 'Selftest tr made by form', 'dueDate' => '2027-01-31']);
$formId = (int) (one('SELECT `taskID` FROM `tblTasks` WHERE `title` = ?', 's', ['Selftest tr made by form'])['taskID'] ?? 0);
same('B09 a new task remembers its due day', $dayOf($formId), 31);
$e = make(['dueDate' => '2027-02-28', 'recurrenceType' => 'monthly', 'recurrenceDay' => 31]);
$save($member, $e, ['title' => 'Selftest tr renamed', 'dueDate' => '2027-02-28']);
same('B10 editing anything else in February does not turn the 31 into a 28', $dayOf($e), 31);
$save($member, $e, ['title' => 'Selftest tr renamed', 'dueDate' => '2027-02-15']);
same('B11 typing a new due date sets the new day', $dayOf($e), 15);
$save($member, $e, ['title' => 'Selftest tr renamed', 'dueDate' => '']);
same('B12 clearing the due date clears it', $dayOf($e), null);
$w = make(['reminderDate' => '2027-02-28 08:00:00', 'recurrenceType' => 'monthly', 'recurrenceDay' => 31]);
$save($member, $w, ['title' => 'Selftest tr reminder only', 'reminderDate' => '2027-02-28T08:00']);
same('B13 with no due date, an untouched reminder keeps the series\' day', $dayOf($w), 31);
$save($member, $w, ['title' => 'Selftest tr reminder only', 'reminderDate' => '2027-02-15T08:00']);
same('B14 and a moved reminder drops it', $dayOf($w), null);

// Re-arming the reminder.
$sent = static fn (int $id): int => (int) one('SELECT `reminderSent` FROM `tblTasks` WHERE `taskID` = ?', 'i', [$id])['reminderSent'];
$a = make(['reminderDate' => '2099-01-01 09:00:00', 'reminderSent' => 1]);
$save($member, $a, ['title' => 'Selftest tr armed', 'reminderDate' => '2099-01-01T09:00']);
same('B15 saving with the reminder unchanged does not re-arm it', $sent($a), 1);
$save($member, $a, ['title' => 'Selftest tr armed', 'reminderDate' => '2020-01-01T09:00']);
same('B16 a changed reminder re-arms it, even a time already past', $sent($a), 0);
$sec = make(['reminderDate' => '2099-01-01 09:00:45', 'reminderSent' => 1]);
$save($member, $sec, ['title' => 'Selftest tr seconds', 'reminderDate' => '2099-01-01T09:00']);
same('B17 stored seconds the box cannot show do not count as a change', $sent($sec), 1);

// =============================================================================
// C. THE API
// =============================================================================
echo "\nC. The API\n";
$key = 'wbms_' . bin2hex(random_bytes(16));
q("INSERT INTO `tblApiKeys` (`siteID`, `name`, `keyHash`, `keyPrefix`, `scopes`, `isActive`, `createdByID`) VALUES (?, 'Selftest tr key', ?, ?, 'tasks:write', 1, NULL)",
    'iss', [$site, hash('sha256', $key), substr($key, 0, 12)]);
$bearer = ['Authorization: Bearer ' . $key, 'Content-Type: application/json'];
$api = static fn (int $id): array => req('', 'POST', '/api/tasks/complete', (string) json_encode(['taskID' => $id]), $bearer);
$data = static fn (array $r): array => (array) (json_decode($r['body'], true)['data'] ?? []);

$k = make(['dueDate' => '2027-01-31', 'recurrenceType' => 'monthly']);
$res = $api($k);
same('C01 by API key: 200, and the answer carries the next task\'s number',
    [$res['status'], $data($res)['nextTaskID'] ?? null, nexts($k)[0]['dueDate'] ?? null, (int) (nexts($k)[0]['createdByID'] ?? 0)],
    [200, (int) (nexts($k)[0]['taskID'] ?? -1), '2027-02-28', MEMBER]);
same('C02 again: 409, and still one next task', [$api($k)['status'], count(nexts($k))], [409, 1]);
$kd = make(['dueDate' => '2027-01-31', 'recurrenceType' => 'monthly', 'isDeleted' => 1]);
same('C03 a deleted task: 404, untouched', [$api($kd)['status'], statusOf($kd), count(nexts($kd))], [404, 'pending', 0]);
$one = make([]);
$res = $api($one);
same('C04 a task that does not repeat answers a null next task', [$res['status'], array_key_exists('nextTaskID', $data($res)), $data($res)['nextTaskID'] ?? null], [200, true, null]);
$far = make(['dueDate' => '9999-12-31', 'recurrenceType' => 'daily']);
$res = $api($far);
same('C05 past the year 9999: completed, null next task', [$res['status'], $data($res)['nextTaskID'] ?? null, statusOf($far), count(nexts($far))], [200, null, 'completed', 0]);
$res = req('', 'POST', '/api/tasks/create', (string) json_encode(['title' => 'Selftest tr by API', 'dueDate' => '2027-01-31', 'assignedToID' => MEMBER]), $bearer);
same('C06 the create API stores the day', [$res['status'], $dayOf((int) ($data($res)['taskID'] ?? 0))], [201, 31]);

/** Headers for an API call made on a sign-in session. */
$sessionHeaders = static function (string $jar): array {
    $page = req($jar, 'GET', '/tasks?edit=0')['body'];

    return ['X-CSRF-Token: ' . token($page), 'Content-Type: application/json'];
};
$s = make(['assignedToID' => OTHER]);
$res = req($member, 'POST', '/api/tasks/complete', (string) json_encode(['taskID' => $s]), $sessionHeaders($member));
same('C07 on a sign-in session, somebody else\'s task: 403', [$res['status'], statusOf($s)], [403, 'pending']);

// Another organisation's task. It is given to the SAME member, so only the
// organisation test can refuse it: the assignee test would let the member by,
// and an administrator or an API key is not asked it at all.
q("INSERT INTO `tblSites` (`siteName`, `siteKey`) VALUES ('Selftest tr other organisation', 'selftest-tr-other')");
$otherSite = (int) $db->insert_id;
$foreign   = make(['dueDate' => '2027-01-31', 'recurrenceType' => 'monthly']);
q('UPDATE `tblTasks` SET `siteID` = ? WHERE `taskID` = ?', 'ii', [$otherSite, $foreign]);
// Still pending, and no next task in ANY organisation.
$untouched = static fn (): array => [statusOf($foreign), count(nexts($foreign))];

foreach (['C08' => ['a member', $member], 'C09' => ['an administrator', $admin]] as $label => [$who, $jar]) {
    complete($jar, $foreign);
    $msg = said($jar);
    same($label . ' ' . $who . ' of this organisation cannot complete another organisation\'s task from the page',
        [$untouched(), str_contains($msg, 'Task not found')], [['pending', 0], true]);
}
$res = $api($foreign);
same('C10 nor can this organisation\'s API key: 404', [$res['status'], $untouched()], [404, ['pending', 0]]);

// =============================================================================
// D. THE SAME TASK, TWO REQUESTS AT ONCE
// =============================================================================
echo "\nD. At once\n";
/**
 * Hold the task's row, send both requests, wait until both are waiting on the
 * database, then let go. Without the lock inside TaskRecurrence both would
 * already have read the task as not completed.
 *
 * @param list<\CurlHandle> $handles
 *
 * @return list<array{status:int, location:string, body:string}>
 */
function atOnce(int $taskId, array $handles): array
{
    global $db;
    $db->begin_transaction();
    q('SELECT `taskID` FROM `tblTasks` WHERE `taskID` = ? FOR UPDATE', 'i', [$taskId]);
    $multi = curl_multi_init();
    foreach ($handles as $h) {
        curl_multi_add_handle($multi, $h);
    }
    $until = microtime(true) + 4;
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.1);
    } while ($running > 0 && microtime(true) < $until);
    $db->commit();
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.1);
    } while ($running > 0);
    $answers = [];
    foreach ($handles as $h) {
        $answers[] = answer($h, curl_multi_getcontent($h));
        curl_multi_remove_handle($multi, $h);
    }

    return $answers;
}

$second = signIn('member');
$c = make(['dueDate' => '2027-01-31', 'recurrenceType' => 'monthly']);
$formToken = token(req($member, 'GET', '/tasks?edit=0')['body']);
$headers = $sessionHeaders($second);
$answers = atOnce($c, [
    handle($member, 'POST', '/tasks/complete', ['csrf_token' => $formToken, 'taskID' => (string) $c]),
    handle($second, 'POST', '/api/tasks/complete', (string) json_encode(['taskID' => $c]), $headers),
]);
same('D01 the page and the API at once make exactly one next task', count(nexts($c)), 1);
ok('D02 one succeeded and the other was told it is already completed',
    ($answers[1]['status'] === 409) !== str_contains(said($member), 'already completed') && in_array($answers[1]['status'], [200, 409], true) === true,
    'API HTTP ' . $answers[1]['status'] . ', page HTTP ' . $answers[0]['status']);

$c = make(['dueDate' => '2027-01-31', 'recurrenceType' => 'monthly']);
$answers = atOnce($c, [
    handle('', 'POST', '/api/tasks/complete', (string) json_encode(['taskID' => $c]), $bearer),
    handle('', 'POST', '/api/tasks/complete', (string) json_encode(['taskID' => $c]), $bearer),
]);
$codes = [$answers[0]['status'], $answers[1]['status']];
sort($codes);
same('D03 two API calls at once: one 200, one 409, one next task', [$codes, count(nexts($c))], [[200, 409], 1]);

$log = (string) @file_get_contents($child . $sep . 'php-errors.log');
ok('Z01 PHP logged no fault while any of this ran', preg_match('/Fatal|Warning|Uncaught|Deprecated/', $log) !== 1, substr($log, 0, 600));

cleanup();
ok('Z02 every row this run made is gone', $state['left'] === 0, 'left ' . $state['left']);
echo "\n{$pass} passed, {$fail} failed. REACHED THE END.\n";
exit($fail === 0 ? 0 : 1);
