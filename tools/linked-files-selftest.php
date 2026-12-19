<?php
// Path: tools/linked-files-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Linking files from OneDrive and Google Drive, end to end 🔗🧪
 * -----------------------------------------------------------------------------
 * Serves a copy of the portal with PHP's own web server, puts the HTTPS
 * stand-in (`tools/https-standin.php`) where Microsoft stands, and drives the
 * real pages: connect an account, browse, choose a file, see the sharing
 * warning, add the link, re-check, open, delete, disconnect.
 *
 * WHAT IT PROVES: what the PORTAL does with the answers a company gives, and
 * that every request it makes is a read (the only POSTs are the sign-in's own
 * token calls) and never asks for a file's contents.
 *
 * WHAT IT CANNOT PROVE, said plainly: that Microsoft or Google would give
 * those answers. The permissions listing under the `Files.Read` scope, and
 * Google's Picker in a real browser, have NOT been tried against the real
 * companies. Google's side is covered only by the pure rules in part A; its
 * browser-side picker is not driven at all.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_WEB_DIR=/a/quiet/folder \
 *             php tools/linked-files-selftest.php
 *         (SELFTEST_DB_HOST/USER/PASS/PORT, SELFTEST_WEB_PORT default 9681.)
 *         The database must already hold full_schema.sql and every migration.
 * Exit:   0 only when every check ran and passed.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

/** Every row this test inserts has this number, or the next ones. */
const ADMIN  = 926001;
const MEMBER = 926002;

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
$port    = ($portRaw === false || $portRaw === '') ? 9681 : (int) $portRaw;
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

/**
 * Remove every row with one of this test's numbers, and every row the PORTAL
 * wrote about its two people. Returns how many such rows are LEFT, which must
 * be none.
 *
 * The second half matters: signing in and opening pages makes the portal write
 * rows of its own that point at the person (the activity log, for one), and the
 * database then refuses to remove the person. So the database is asked for
 * every column that points at a person, and each is cleared of this test's
 * numbers — the same approach `tools/page-scripts-selftest.php` uses, and for
 * the same reason.
 */
function removeWorld(): int
{
    $columns = q(
        "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE "
        . "WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'tblUsers' "
        . "UNION SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c "
        . "JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE' "
        . "WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME = 'userID'"
    );
    foreach ([['tblLocalAccounts', 'userID'], ['tblUserSites', 'userID'], ['tblUsers', 'userID']] as [$table, $column]) {
        $columns[] = ['t' => $table, 'c' => $column];
    }
    $left = 0;
    q('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach ([1, 2] as $round) {
            foreach ($columns as $column) {
                $where = '`' . $column['c'] . '` BETWEEN 926000 AND 926999';
                if ($round === 1) {
                    q('DELETE FROM `' . $column['t'] . '` WHERE ' . $where);
                } else {
                    $left += (int) (one('SELECT COUNT(*) AS n FROM `' . $column['t'] . '` WHERE ' . $where)['n'] ?? 0);
                }
            }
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
    if (isset($state['standin']) === true && is_array($state['standin']) === true) {
        httpsStandinStop($state['standin']);
    }
    try {
        $state['left'] = removeWorld();
    } catch (Throwable $e) {
        echo 'FAIL — the clean-up could not put the database back: ' . $e->getMessage() . "\n";
    }
    $child = (string) $state['child'];
    if ($child !== '' && is_link($child) === false
        && @file_get_contents($child . DIRECTORY_SEPARATOR . '.linked-files-selftest-owner') === $state['token']) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
}

/**
 * One real HTTP request to the server this run started. Redirects are never
 * followed. An answer without this run's header came from somewhere else and
 * is returned as status -1, which no check expects.
 *
 * @param array<string,mixed>|null $post
 *
 * @return array{status:int, location:string, body:string, head:string}
 */
function req(string $jar, string $method, string $path, ?array $post = null): array
{
    global $port, $state;
    $handle = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 150,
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
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($handle), 'head' => ''];
    }
    $headSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $head     = substr((string) $raw, 0, $headSize);
    if (preg_match('/^X-Linked-Files-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
        return ['status' => -1, 'location' => '', 'body' => 'an answer without this run\'s header: it came from a server this run did not start', 'head' => ''];
    }

    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S*)\s*$/mi', $head, $l) === 1 ? $l[1] : '',
        'body'     => substr((string) $raw, $headSize),
        'head'     => $head,
    ];
}

/** The form token on a page. */
function token(string $html): string
{
    return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $m) === 1 ? $m[1] : '';
}

/**
 * How much PHP has written to its own error log so far.
 *
 * WHY THIS EXISTS, AND IT IS THE HONEST ANSWER TO A CLAIM I GOT WRONG
 * ------------------------------------------------------------------
 * The first version of this test called the closing `</html>` "THE CHECK THAT
 * MATTERS MOST" and said that a page which throws part-way is caught because
 * only that tag shows the page finished. **That was wrong, and wrong in the
 * reassuring direction** — found by an independent check, which planted a
 * `throw` half way down a help page and watched BOTH checks pass:
 *
 *     status 200, 63,316 bytes, contains </html>: YES, no PHP error words,
 *     and the content after the throw simply missing.
 *
 * The portal's own error handler prints the footer, so a page that dies
 * mid-render still ends in an ordinary `</html>`. **`.claude/CLAUDE.md`'s own
 * record of #669 says exactly that** — "the error handler printed the footer,
 * so the answer was HTTP 200 ending in an ordinary `</html>` with the preview
 * silently missing" — so the issue I cited as proof of my claim disproves it.
 * #669 would have passed the first version of this test.
 *
 * So the real detector is the error LOG. The harness points PHP's `error_log`
 * at a file of its own and `display_errors` off, which is how a customer's
 * server is set up; an uncaught throw lands there whatever the page sends to
 * the browser. Watching that file grow across one request catches the shape
 * `</html>` cannot see.
 *
 * WHAT IT STILL CANNOT SEE, said plainly: a page that renders the wrong thing
 * without erroring, and a fault the portal CATCHES and handles deliberately
 * (which is not a fault). It also cannot tell WHICH request wrote a line when
 * two overlap — the harness runs one worker, so they do not.
 */
function errorLogSize(): int
{
    global $child, $sep;
    $file = $child . $sep . 'php-errors.log';
    clearstatcache(true, $file);

    return is_file($file) === true ? (int) filesize($file) : 0;
}

/**
 * What is wrong with one answer to a help page, in words. An empty list means
 * nothing is wrong WITH THE ANSWER — it says nothing about the words on it.
 *
 * `$mayRefuse` is true for the member, who is allowed to be turned away.
 * `$loggedBytes` is how much PHP wrote to its error log while this answer was
 * being made: anything at all means the page threw, however complete the page
 * that arrived looks. See errorLogSize() for why that is the real test and
 * `</html>` is not.
 *
 * @return list<string>
 */
function faultsIn(array $answer, bool $mayRefuse, int $loggedBytes = 0): array
{
    $wrong = [];
    $status = $answer['status'];

    if ($status === 0 || $status === -1) {
        return [trim((string) $answer['body'])];
    }
    if ($status >= 500) {
        $wrong[] = "HTTP {$status}: the page failed on the server";

        return $wrong;
    }
    if ($mayRefuse === true && ($status === 403 || $status === 404 || ($status >= 300 && $status < 400))) {
        // A clean refusal or a redirect to the sign-in. That is a DECISION
        // about who may read the page, not a fault, and this test does not
        // second-guess it — `tools/access-pages-selftest.php` is where who may
        // open what is settled.
        return $wrong;
    }
    if ($status !== 200) {
        $wrong[] = "HTTP {$status}" . ($answer['location'] === '' ? '' : ' to ' . $answer['location']);

        return $wrong;
    }
    if (trim((string) $answer['body']) === '') {
        $wrong[] = 'the answer has no page in it';

        return $wrong;
    }
    // 📌 WHAT THIS ONE REALLY PROVES, AND WHAT IT DOES NOT. A missing closing
    //    tag means the answer was cut off before the footer — a hard stop, a
    //    timeout, a killed worker. It does NOT mean the page is whole: the
    //    portal's error handler PRINTS the footer, so a page that throws
    //    half way through still ends in an ordinary `</html>`. That is #669's
    //    own recorded shape, and the first version of this test cited #669 as
    //    proof of the opposite. The error-log check below is what catches it.
    if (stripos((string) $answer['body'], '</html>') === false) {
        $wrong[] = 'the answer was cut off before the footer (no </html>)';
    }
    // 🔎 The real test for a page that threw: PHP wrote to its error log while
    //    this answer was being made. See errorLogSize().
    if ($loggedBytes > 0) {
        $wrong[] = 'PHP wrote ' . $loggedBytes . ' byte(s) to its error log while making this answer, '
                 . 'so the page threw — whatever arrived in the browser';
    }
    foreach (['Fatal error', 'Parse error', 'Uncaught ', 'Warning: ', 'Deprecated: ', 'Stack trace:'] as $leak) {
        if (str_contains((string) $answer['body'], $leak) === true) {
            $wrong[] = 'the page shows PHP\'s own error text ("' . trim($leak) . '"), which a customer must never see';
        }
    }

    return $wrong;
}

register_shutdown_function('cleanup');

// =============================================================================
// 🏗️ The world, the scratch copy and the server
// =============================================================================
$state['started'] = true;
if (removeWorld() > 0) {
    refuse('rows with this test\'s numbers (926000 to 926999) are in the database and could not be removed');
}
$site = (int) (one('SELECT MIN(siteID) AS s FROM tblSites WHERE isActive = 1')['s'] ?? 0);
if ($site <= 0) {
    refuse('the database has no organisation: load web/_sql/full_schema.sql first');
}

// The two people.
$password = bin2hex(random_bytes(12)) . 'Aa1!';
$hash     = password_hash($password, PASSWORD_DEFAULT);
foreach ([[ADMIN, 'admin', 1], [MEMBER, 'member', 0]] as [$id, $who, $admin]) {
    q('INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin) VALUES (?, ?, ?, 1, ?, ?)', 'issii',
        [$id, 'Linked Files Selftest ' . ucfirst($who), "selftest-linkfiles-{$who}@linked-files.selftest.invalid", $admin, $admin]);
    q('INSERT INTO tblUserSites (userID, siteID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES (?, ?, 1, ?, ?)', 'iiii', [$id, $site, $admin, $admin]);
    q('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)', 'iss', [$id, 'selftest-linkfiles-' . $who, $hash]);
}

// The scratch copy of web/, with a throwaway connection file and key.
$child = $parent . $sep . 'linked-files-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.linked-files-selftest-owner', $state['token']); // the marker FIRST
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
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\n// Written by tools/help-pages-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router: imitates web/public_html/.htaccess and marks every answer.
$router = <<<'ROUTER'
<?php
// Written by tools/help-pages-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Linked-Files-Selftest: __TOKEN__');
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

require __DIR__ . DIRECTORY_SEPARATOR . 'https-standin-client.php';
$standin = httpsStandinStart($child . $sep . 'standin', ['login.microsoftonline.com', 'graph.microsoft.com', 'accounts.google.com', 'oauth2.googleapis.com', 'www.googleapis.com'], [], 'refuse');
$state['standin'] = &$standin;

// The server: its command as a LIST (no shell in between), ONE process, so
// nothing can outlive it. `display_errors=0` on purpose — part C proves no
// page leaks PHP's own error text, and leaving it on would make that check
// pass for the wrong reason.
$env = getenv();
unset($env['PHP_CLI_SERVER_WORKERS']);
$env['PORTAL_ENV'] = 'prod';
$env = httpsStandinServerEnv($standin, $env);
$state['proc']     = proc_open(
    [...[PHP_BINARY], ...httpsStandinServerArgs($standin), '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log', '-d', 'log_errors=1',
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

echo "\nLinking files from OneDrive and Google Drive — self-test\n";
echo 'server process ' . (int) proc_get_status($state['proc'])['pid'] . ', port ' . $port . ', PHP ' . PHP_VERSION
    . ', database ' . (string) one('SELECT VERSION() AS v')['v'] . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";

/** Sign one made-up person in through the real sign-in page; returns their cookie jar. */
function signIn(string $who): string
{
    global $child, $sep, $password;
    $file   = $child . $sep . 'jar-' . $who . '-' . bin2hex(random_bytes(3)) . '.txt';
    $tok    = token(req($file, 'GET', '/login')['body']);
    $answer = req($file, 'POST', '/login', ['csrf_token' => $tok, 'username' => 'selftest-linkfiles-' . $who, 'password' => $password]);
    if ($answer['status'] !== 302 || str_contains($answer['location'], '/login') === true) {
        refuse("signing in as selftest-linkfiles-{$who} did not work (HTTP {$answer['status']} {$answer['location']})");
    }

    return $file;
}

$jars = ['admin' => signIn('admin'), 'member' => signIn('member')];


// =============================================================================
// 🔧 Switch the feature on, for the whole installation, with made-up client details
// =============================================================================
$settingKeys = [
    'fileLinks.enabled' => '1', 'fileLinks.microsoft.clientID' => 'ms-client-id', 'fileLinks.microsoft.clientSecret' => 'ms-client-secret',
    'fileLinks.google.clientID' => 'g-client-id', 'fileLinks.google.clientSecret' => 'g-client-secret',
    'fileLinks.google.apiKey' => 'g-api-key', 'fileLinks.google.appID' => 'g-app-id',
    'fileLinks.mode' => 'named', 'fileLinks.wideAcknowledged' => '0', 'fileLinks.orgMode' => '',
];
$savedSettings = [];
foreach ($settingKeys as $key => $value) {
    $savedSettings[$key] = one('SELECT `settingValue` AS v FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key])['v'] ?? null;
    q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ? AND `siteID` IS NULL', 'ss', [$value, $key]);
}
$restoreSettings = static function () use ($savedSettings): void {
    foreach ($savedSettings as $key => $value) {
        if ($value !== null) {
            q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ? AND `siteID` IS NULL', 'ss', [$value, $key]);
        }
    }
};
register_shutdown_function($restoreSettings);

/** Tidy this test's rows from the new tables (they are keyed by this test's people and documents). */
function removeLinkRows(): void
{
    q('DELETE FROM `tblDocumentLinks` WHERE `documentID` IN (SELECT `documentID` FROM `tblDocuments` WHERE `uploadedByID` BETWEEN 926000 AND 926999)');
    q('DELETE FROM `tblDocuments` WHERE `uploadedByID` BETWEEN 926000 AND 926999');
    q('DELETE FROM `tblFileLinkAccount` WHERE `userID` BETWEEN 926000 AND 926999');
}
removeLinkRows();
register_shutdown_function('removeLinkRows');

$ms = 'graph.microsoft.com';
/** What Microsoft's file service says about one made-up item and what it is shared as. */
function msItem(string $id, ?array $permissions, string $url = 'https://contoso-my.sharepoint.com/personal/x/Documents/plan.docx', bool $folder = false): array
{
    $item = ['id' => $id, 'name' => 'plan.docx', 'size' => 2048, 'webUrl' => $url, 'file' => ['mimeType' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']];
    if ($folder === true) {
        unset($item['file']);
        $item['folder'] = ['childCount' => 1];
    }
    $entries = [];
    $entries[] = $permissions === null
        ? ['path' => "/v1.0/me/drive/items/{$id}/permissions", 'status' => 403, 'json' => ['error' => 'denied']]
        : ['path' => "/v1.0/me/drive/items/{$id}/permissions", 'status' => 200, 'json' => ['value' => $permissions]];
    $entries[] = ['path' => "/v1.0/me/drive/items/{$id}", 'status' => 200, 'json' => $item];

    return $entries;
}
$tokenAnswer = static fn (string $access, string $refresh): array => ['path' => '/', 'status' => 200, 'json' => ['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => 3600, 'scope' => 'Files.Read offline_access']];

// =============================================================================
// A. THE RULES THAT NEED NO SERVER
// =============================================================================
head('A. Link, identifier and sharing rules');
require_once $webSrc . $sep . '_core' . $sep . 'LinkedFiles.php';
use Portal\Core\LinkedFiles as LF;

ok('A01 only read-only scopes are ever asked for', LF::SCOPES === [LF::MICROSOFT => 'Files.Read offline_access', LF::GOOGLE => 'https://www.googleapis.com/auth/drive.file'], json_encode(LF::SCOPES));
ok('A02 an https SharePoint link is accepted', LF::acceptableLink('microsoft', 'https://contoso.sharepoint.com/x/y.docx') !== null);
foreach ([
    'plain http' => 'http://contoso.sharepoint.com/x', 'another company\'s host' => 'https://evil.example/x', 'look-alike host' => 'https://contoso.sharepoint.com.evil.example/x',
    'sign-in details in the address' => 'https://u:p@contoso.sharepoint.com/x', 'a port' => 'https://contoso.sharepoint.com:8443/x',
    'javascript' => 'javascript:alert(1)', 'a space' => "https://contoso.sharepoint.com/a b", 'Google link for Microsoft' => 'https://drive.google.com/file/d/abc',
] as $label => $url) {
    ok("A03 refused: {$label}", LF::acceptableLink('microsoft', $url) === null);
}
ok('A04 a Google Drive link is accepted for Google and refused for Microsoft', LF::acceptableLink('google', 'https://drive.google.com/file/d/abcdefghij/view') !== null && LF::acceptableLink('microsoft', 'https://drive.google.com/file/d/abcdefghij/view') === null);
ok('A05 an over-long link is refused', LF::acceptableLink('microsoft', 'https://contoso.sharepoint.com/' . str_repeat('a', 2000)) === null);
ok('A06 Microsoft ids: odd characters refused', LF::idLooksValid('microsoft', '01ABC!_-.=') === true && LF::idLooksValid('microsoft', '../x') === false && LF::idLooksValid('microsoft', '') === false);
ok('A07 Google ids: too short or odd characters refused', LF::idLooksValid('google', '1AbCdEfGhIjK') === true && LF::idLooksValid('google', 'short') === false && LF::idLooksValid('google', 'a/b/c/d/e/f/g/h') === false);
ok('A08 Microsoft verdicts', LF::verdictFromMicrosoft([['link' => ['scope' => 'anonymous']]]) === 'anyone'
    && LF::verdictFromMicrosoft([['link' => ['scope' => 'organization']]]) === 'organisation'
    && LF::verdictFromMicrosoft([['grantedToV2' => ['user' => []]]]) === 'people'
    && LF::verdictFromMicrosoft(null) === 'unknown'
    && LF::verdictFromMicrosoft([['link' => ['scope' => 'organization']], ['link' => ['scope' => 'anonymous']]]) === 'anyone');
ok('A09 Google verdicts', LF::verdictFromGoogle(['permissions' => [['type' => 'anyone']]]) === 'anyone'
    && LF::verdictFromGoogle(['permissions' => [['type' => 'domain']]]) === 'organisation'
    && LF::verdictFromGoogle(['permissions' => [['type' => 'user']]]) === 'people'
    && LF::verdictFromGoogle(['shared' => false]) === 'people'
    && LF::verdictFromGoogle([]) === 'unknown');
ok('A10 only an "anyone" file has no warning; every other verdict has one', LF::warningFor('anyone') === ''
    && LF::warningFor('organisation') !== '' && LF::warningFor('people') !== '' && LF::warningFor('unknown') !== '' && LF::warningFor('nonsense') !== '');

// =============================================================================
// B. CONNECTING A PERSON'S OWN ACCOUNT
// =============================================================================
head('B. Connecting an account');
$admin  = $jars['admin'];
$member = $jars['member'];
$page   = req($admin, 'GET', '/account/integrations/files');
ok('B01 the connect page opens for an administrator and offers both companies', $page['status'] === 200 && str_contains($page['body'], 'integrations/files/connect?provider=microsoft') && str_contains($page['body'], 'integrations/files/connect?provider=google'), 'HTTP ' . $page['status']);
$m = req($member, 'GET', '/account/integrations/files');
ok('B02 an ordinary member is turned away', in_array($m['status'], [302, 403, 404], true), 'HTTP ' . $m['status']);
$m = req($member, 'GET', '/account/integrations/files/connect?provider=microsoft');
ok('B03 an ordinary member cannot start a connection', $m['status'] !== 302 || str_contains($m['location'], 'login.microsoftonline.com') === false, $m['location']);

// D-254: a member holding the Document Linker role (the `documents.link` permission) may link files
// without being an administrator; taken away again at once, because later checks need the plain member.
$role = one('SELECT roleID FROM tblRoles WHERE siteID = ? AND roleKey = ?', 'is', [$site, 'document_linker']);
ok('B03a the Document Linker role is seeded for the organisation', $role !== null);
if ($role !== null) {
    q('INSERT INTO tblUserRoles (userID, roleID, siteID, grantedAt) VALUES (?, ?, ?, NOW())', 'iii', [MEMBER, (int) $role['roleID'], $site]);
    $m = req($member, 'GET', '/account/integrations/files');
    ok('B03b a member holding the permission may open the connect page', $m['status'] === 200 && str_contains($m['body'], 'Microsoft') === true, 'HTTP ' . $m['status']);
    $m = req($member, 'GET', '/documents/link');
    ok('B03c ...and the link-a-file page', $m['status'] === 200, 'HTTP ' . $m['status']);
    q('DELETE FROM tblUserRoles WHERE userID = ? AND roleID = ?', 'ii', [MEMBER, (int) $role['roleID']]);
    $m = req($member, 'GET', '/account/integrations/files');
    ok('B03d with the role taken away, the member is turned away again', in_array($m['status'], [302, 403, 404], true), 'HTTP ' . $m['status']);
}

$go = req($admin, 'GET', '/account/integrations/files/connect?provider=microsoft');
$url = $go['location'];
parse_str((string) parse_url($url, PHP_URL_QUERY), $qs);
ok('B04 connecting sends the person to Microsoft with only the read-only scope, a state and the portal\'s own return address',
    $go['status'] === 302 && str_starts_with($url, 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize?')
    && ($qs['scope'] ?? '') === 'Files.Read offline_access' && strlen((string) ($qs['state'] ?? '')) === 32
    && str_ends_with((string) ($qs['redirect_uri'] ?? ''), '/account/integrations/files/callback'), $url);
ok('B05 the return address names no ".php"', str_contains((string) ($qs['redirect_uri'] ?? ''), '.php') === false);
$oauthState = (string) ($qs['state'] ?? '');

$callback = '/account/integrations/files/callback';
httpsStandinAnswers($standin, [
    'login.microsoftonline.com' => [$tokenAnswer('MS-ACCESS-1', 'MS-REFRESH-1')],
    $ms => [['path' => '/v1.0/me/drive', 'status' => 200, 'json' => ['id' => 'drive-1', 'driveType' => 'business', 'owner' => ['user' => ['displayName' => 'Pat Example']]]]],
]);
$bad = req($admin, 'GET', $callback . '?code=abc&state=' . str_repeat('0', 32));
ok('B06 a return with the wrong state connects nothing', (int) one('SELECT COUNT(*) AS n FROM `tblFileLinkAccount` WHERE `userID` = ?', 'i', [ADMIN])['n'] === 0 && $bad['status'] === 302);
// the wrong-state attempt used up the pending state, as designed: start again.
$go = req($admin, 'GET', '/account/integrations/files/connect?provider=microsoft');
parse_str((string) parse_url($go['location'], PHP_URL_QUERY), $qs);
$oauthState = (string) ($qs['state'] ?? '');
$done  = req($admin, 'GET', $callback . '?code=thecode&state=' . $oauthState);
$row   = one('SELECT * FROM `tblFileLinkAccount` WHERE `userID` = ? AND `provider` = ?', 'is', [ADMIN, 'microsoft']);
ok('B07 a correct return stores the connection with the account\'s label', $row !== null && $row['accountLabel'] === 'Pat Example' && $row['providerAccountID'] === 'drive-1', json_encode($row));
ok('B08 neither token is stored readable', $row !== null && !str_contains((string) $row['refreshTokenEnc'], 'MS-REFRESH-1') && !str_contains((string) $row['accessTokenEnc'], 'MS-ACCESS-1') && strlen((string) $row['refreshTokenEnc']) > 40);
$again = req($admin, 'GET', $callback . '?code=thecode&state=' . $oauthState);
ok('B09 the same return cannot be used twice', $again['status'] === 302 && (int) one('SELECT COUNT(*) AS n FROM `tblFileLinkAccount` WHERE `userID` = ?', 'i', [ADMIN])['n'] === 1);
$cancel = req($admin, 'GET', '/account/integrations/files/connect?provider=google');
parse_str((string) parse_url($cancel['location'], PHP_URL_QUERY), $gq);
ok('B10 Google is asked for drive.file only, offline, and never for the account\'s other grants', ($gq['scope'] ?? '') === 'https://www.googleapis.com/auth/drive.file' && ($gq['access_type'] ?? '') === 'offline' && isset($gq['include_granted_scopes']) === false, $cancel['location']);
req($admin, 'GET', $callback . '?error=access_denied&state=' . ($gq['state'] ?? 'x'));
ok('B11 cancelling at Google connects nothing', (int) one('SELECT COUNT(*) AS n FROM `tblFileLinkAccount` WHERE `userID` = ? AND `provider` = ?', 'is', [ADMIN, 'google'])['n'] === 0);

// =============================================================================
// C. CHOOSING A FILE AND ADDING THE LINK
// =============================================================================
head('C. Browsing, choosing and the sharing warning');
httpsStandinAnswers($standin, [
    'login.microsoftonline.com' => [$tokenAnswer('MS-ACCESS-2', 'MS-REFRESH-2')],
    $ms => array_merge(
        [['path' => '/v1.0/me/drive/root/children', 'status' => 200, 'json' => ['value' => [
            ['id' => '01FOLD', 'name' => 'Minutes', 'folder' => ['childCount' => 1]],
            ['id' => '01ANY', 'name' => 'plan.docx', 'size' => 2048],
        ]]]],
        msItem('01ANY', [['link' => ['scope' => 'anonymous']]]),
        msItem('01ORG', [['link' => ['scope' => 'organization']]]),
        msItem('01PEO', [['grantedToV2' => ['user' => ['displayName' => 'Sam']]]]),
        msItem('01UNK', null),
        msItem('01BADHOST', [['link' => ['scope' => 'anonymous']]], 'https://evil.example/x.docx'),
        msItem('01FOLDER', [], 'https://contoso.sharepoint.com/folder', true)
    ),
]);
$list = req($admin, 'GET', '/documents/link/microsoft');
ok('C01 the OneDrive page lists the person\'s files and folders', $list['status'] === 200 && str_contains($list['body'], 'plan.docx') && str_contains($list['body'], 'Minutes'), 'HTTP ' . $list['status']);
$mlist = req($member, 'GET', '/documents/link/microsoft');
ok('C02 an ordinary member cannot reach it', in_array($mlist['status'], [302, 403, 404], true) && str_contains($mlist['body'], 'plan.docx') === false);

/** Choose one item, then return what the confirm page says. */
$choose = static function (string $itemId, string $provider = 'microsoft') use ($admin): array {
    $t  = token(req($admin, 'GET', '/documents/link/microsoft')['body']);
    $go = req($admin, 'POST', '/documents/link/select', ['csrf_token' => $t, 'provider' => $provider, 'itemID' => $itemId]);
    $page = $go['status'] === 302 && str_contains($go['location'], '/documents/link/confirm') ? req($admin, 'GET', '/documents/link/confirm') : ['status' => 0, 'body' => '', 'location' => $go['location']];

    return ['select' => $go, 'confirm' => $page];
};
$r = $choose('01BADHOST');
ok('C03 a file whose address is on another company\'s host is refused at choosing', str_contains($r['select']['location'], '/documents/link/confirm') === false, $r['select']['location']);
$r = $choose('01FOLDER');
ok('C04 a folder is refused', str_contains($r['select']['location'], '/documents/link/confirm') === false);
ok('C05 an item id with a path in it is refused without asking the company', str_contains(req($admin, 'POST', '/documents/link/select', ['csrf_token' => token(req($admin, 'GET', '/documents/link/microsoft')['body']), 'provider' => 'microsoft', 'itemID' => '../etc'])['location'], 'confirm') === false);
$noToken = req($admin, 'POST', '/documents/link/select', ['provider' => 'microsoft', 'itemID' => '01ANY']);
ok('C06 choosing without a form token is refused', $noToken['status'] === 400);

$tk = static fn (): string => token(req($admin, 'GET', '/documents/link/confirm')['body']);
foreach (['01ORG' => 'organisation', '01PEO' => 'people', '01UNK' => 'unknown'] as $item => $verdict) {
    $r = $choose($item);
    ok("C07 {$verdict}: the confirm page shows a warning and a required tick box", $r['confirm']['status'] === 200 && str_contains($r['confirm']['body'], 'name="understood"'), 'HTTP ' . $r['confirm']['status']);
    $tok = token($r['confirm']['body']);
    $before = (int) one('SELECT COUNT(*) AS n FROM `tblDocumentLinks`')['n'];
    $post = req($admin, 'POST', '/documents/link/confirm', ['csrf_token' => $tok, 'title' => 'Plan ' . $verdict]);
    ok("C08 {$verdict}: adding without ticking the box adds nothing", (int) one('SELECT COUNT(*) AS n FROM `tblDocumentLinks`')['n'] === $before && $post['status'] === 200);
    $tok  = token($post['body']);
    $post = req($admin, 'POST', '/documents/link/confirm', ['csrf_token' => $tok, 'title' => 'Plan ' . $verdict, 'understood' => '1']);
    $doc  = one('SELECT d.*, l.provider, l.webUrl, l.sharingVerdict, l.providerItemID FROM `tblDocuments` d JOIN `tblDocumentLinks` l ON l.documentID = d.documentID WHERE d.title = ?', 's', ['Plan ' . $verdict]);
    ok("C09 {$verdict}: with the box ticked the link is added, and no file is stored", $post['status'] === 302 && $doc !== null && $doc['filePath'] === '' && $doc['sharingVerdict'] === $verdict && $doc['providerItemID'] === $item && $doc['provider'] === 'microsoft', json_encode($doc));
}
$r = $choose('01ANY');
ok('C10 an "anyone" file needs no tick box', $r['confirm']['status'] === 200 && str_contains($r['confirm']['body'], 'name="understood"') === false);
$post = req($admin, 'POST', '/documents/link/confirm', ['csrf_token' => token($r['confirm']['body']), 'title' => 'Plan anyone']);
$doc  = one('SELECT l.documentID, l.sharingVerdict FROM `tblDocuments` d JOIN `tblDocumentLinks` l ON l.documentID = d.documentID WHERE d.title = ?', 's', ['Plan anyone']);
ok('C11 it is added at once, as "anyone"', $post['status'] === 302 && $doc !== null && $doc['sharingVerdict'] === 'anyone');
$replay = req($admin, 'GET', '/documents/link/confirm');
ok('C12 once added, the pending choice is gone', $replay['status'] === 302);

// =============================================================================
// D. USING AND REMOVING A LINK
// =============================================================================
head('D. Documents list, download, re-check and delete');
$docId = (int) $doc['documentID'];
$index = req($admin, 'GET', '/documents');
ok('D01 the Documents list shows the linked file with its sharing state', $index['status'] === 200 && str_contains($index['body'], 'Plan anyone'), 'HTTP ' . $index['status']);
$dl = req($admin, 'GET', '/documents/download?id=' . $docId);
ok('D02 opening a linked file sends the browser to the company\'s own address', $dl['status'] === 302 && str_starts_with($dl['location'], 'https://contoso-my.sharepoint.com/') && stripos($dl['head'], 'Referrer-Policy: no-referrer') !== false, $dl['status'] . ' ' . $dl['location']);
$api = req($admin, 'GET', '/api/documents/list');
ok('D03 the API list says which company and the address', $api['status'] === 200 && str_contains($api['body'], 'linkProvider') , 'HTTP ' . $api['status']);

httpsStandinAnswers($standin, [
    'login.microsoftonline.com' => [$tokenAnswer('MS-ACCESS-3', 'MS-REFRESH-3')],
    $ms => msItem('01ANY', [['grantedToV2' => ['user' => []]]]),
]);
// force a refresh: expire the stored access token.
q('UPDATE `tblFileLinkAccount` SET `accessTokenExpiresAtUtc` = ? WHERE `userID` = ?', 'si', [gmdate('Y-m-d H:i:s', time() - 100), ADMIN]);
$before = (string) one('SELECT `refreshTokenEnc` AS r FROM `tblFileLinkAccount` WHERE `userID` = ?', 'i', [ADMIN])['r'];
$re = req($admin, 'POST', '/documents/link/recheck', ['csrf_token' => token(req($admin, 'GET', '/documents')['body']), 'documentID' => (string) $docId]);
$now = one('SELECT `sharingVerdict` AS v FROM `tblDocumentLinks` WHERE `documentID` = ?', 'i', [$docId])['v'];
ok('D04 re-checking asks the company again and records the new answer', $re['status'] === 302 && $now === 'people', (string) $now);
$after = (string) one('SELECT `refreshTokenEnc` AS r FROM `tblFileLinkAccount` WHERE `userID` = ?', 'i', [ADMIN])['r'];
ok('D05 an expired access token was refreshed, and the new refresh token kept', $after !== $before && $after !== '');

$del = req($admin, 'POST', '/documents/delete', ['csrf_token' => token(req($admin, 'GET', '/documents')['body']), 'documentID' => (string) $docId]);
ok('D06 deleting the document removes its link row', (int) one('SELECT COUNT(*) AS n FROM `tblDocumentLinks` WHERE `documentID` = ?', 'i', [$docId])['n'] === 0);

$dis = req($admin, 'POST', '/account/integrations/files/disconnect', ['csrf_token' => token(req($admin, 'GET', '/account/integrations/files')['body']), 'provider' => 'microsoft']);
ok('D07 disconnecting removes the stored tokens', (int) one('SELECT COUNT(*) AS n FROM `tblFileLinkAccount` WHERE `userID` = ?', 'i', [ADMIN])['n'] === 0, 'HTTP ' . $dis['status']);


// =============================================================================
// F. GOOGLE DRIVE, THROUGH THE SAME STEPS (the browser-side picker is not driven)
// =============================================================================
head('F. Google Drive');
httpsStandinAnswers($standin, [
    'oauth2.googleapis.com' => [['path' => '/token', 'status' => 200, 'json' => ['access_token' => 'G-ACCESS-1', 'refresh_token' => 'G-REFRESH-1', 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/drive.file']]],
    'www.googleapis.com' => [
        ['path' => '/drive/v3/about', 'status' => 200, 'json' => ['user' => ['displayName' => 'Gail', 'emailAddress' => 'gail@example.invalid', 'permissionId' => 'perm-1']]],
        ['path' => '/drive/v3/files/1AbCdEfGhIjK', 'status' => 200, 'json' => ['id' => '1AbCdEfGhIjK', 'name' => 'Rota.pdf', 'mimeType' => 'application/pdf', 'size' => '999', 'webViewLink' => 'https://drive.google.com/file/d/1AbCdEfGhIjK/view', 'shared' => true, 'permissions' => [['type' => 'domain', 'role' => 'reader']]]],
        ['path' => '/drive/v3/files/1TrashedFileXX', 'status' => 200, 'json' => ['id' => '1TrashedFileXX', 'name' => 'Old', 'mimeType' => 'application/pdf', 'webViewLink' => 'https://drive.google.com/file/d/x/view', 'trashed' => true]],
    ],
]);
$go = req($admin, 'GET', '/account/integrations/files/connect?provider=google');
parse_str((string) parse_url($go['location'], PHP_URL_QUERY), $gq);
req($admin, 'GET', $callback . '?code=gcode&state=' . ($gq['state'] ?? 'x'));
$grow = one('SELECT * FROM `tblFileLinkAccount` WHERE `userID` = ? AND `provider` = ?', 'is', [ADMIN, 'google']);
ok('F01 a Google connection is stored with the account\'s label and encrypted tokens', $grow !== null && $grow['accountLabel'] === 'gail@example.invalid' && !str_contains((string) $grow['refreshTokenEnc'], 'G-REFRESH-1'), json_encode($grow));
$gp = req($admin, 'GET', '/documents/link/google');
ok('F02 the Google page opens and hands the browser the picker settings but not the client secret', $gp['status'] === 200 && str_contains($gp['body'], 'g-api-key') && !str_contains($gp['body'], 'g-client-secret') && !str_contains($gp['body'], 'G-REFRESH-1'), 'HTTP ' . $gp['status']);
ok('F03 that page allows Google\'s picker scripts, and the portal\'s other pages still do not', str_contains($gp['head'], 'apis.google.com') && !str_contains(req($admin, 'GET', '/documents')['head'], 'apis.google.com'));
$sel = req($admin, 'POST', '/documents/link/select', ['csrf_token' => token($gp['body']), 'provider' => 'google', 'itemID' => '1AbCdEfGhIjK', 'wantJson' => '1']);
$j = json_decode($sel['body'], true);
ok('F04 choosing by file id answers JSON with the next page and a fresh form token', is_array($j) && ($j['ok'] ?? false) === true && preg_match('/^[0-9a-f]{64}$/', (string) ($j['csrfToken'] ?? '')) === 1, $sel['body']);
$conf = req($admin, 'GET', '/documents/link/confirm');
ok('F05 a domain-shared Google file shows the warning and needs the tick', $conf['status'] === 200 && str_contains($conf['body'], 'name="understood"'));
$post = req($admin, 'POST', '/documents/link/confirm', ['csrf_token' => token($conf['body']), 'title' => 'Rota (Google)', 'understood' => '1']);
$gd = one('SELECT l.provider, l.sharingVerdict, l.webUrl FROM `tblDocuments` d JOIN `tblDocumentLinks` l ON l.documentID = d.documentID WHERE d.title = ?', 's', ['Rota (Google)']);
ok('F06 the Google link is added as "organisation"', $gd !== null && $gd['provider'] === 'google' && $gd['sharingVerdict'] === 'organisation' && str_starts_with($gd['webUrl'], 'https://drive.google.com/'), json_encode($gd));
$sel = req($admin, 'POST', '/documents/link/select', ['csrf_token' => token(req($admin, 'GET', '/documents/link/google')['body']), 'provider' => 'google', 'itemID' => '1TrashedFileXX', 'wantJson' => '1']);
ok('F07 a file in Google\'s bin is refused', (json_decode($sel['body'], true)['ok'] ?? true) === false, $sel['body']);
q('UPDATE `tblFileLinkAccount` SET `accessTokenExpiresAtUtc` = ? WHERE `userID` = ?', 'si', [gmdate('Y-m-d H:i:s', time() - 100), ADMIN]);
httpsStandinAnswers($standin, ['oauth2.googleapis.com' => [['path' => '/token', 'status' => 200, 'json' => ['access_token' => 'G-ACCESS-2', 'expires_in' => 3600]]]]);
$beforeRefresh = (string) one('SELECT `refreshTokenEnc` AS r FROM `tblFileLinkAccount` WHERE `userID` = ? AND `provider` = ?', 'is', [ADMIN, 'google'])['r'];
$probe = req($admin, 'GET', '/documents/link/google');
$afterRefresh = (string) one('SELECT `refreshTokenEnc` AS r FROM `tblFileLinkAccount` WHERE `userID` = ? AND `provider` = ?', 'is', [ADMIN, 'google'])['r'];
ok('F08 a refresh that brings no new refresh token still leaves one stored', $probe['status'] === 200 && $afterRefresh !== '' && $afterRefresh !== $beforeRefresh);

// =============================================================================
// G. HOW FAR PEOPLE MAY REACH (#1251, D-266)
// =============================================================================
head('G. The three modes, the warning, and an organisation that may only narrow');
$modeNow = static fn (): string => (string) (one('SELECT `settingValue` AS v FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', ['fileLinks.mode'])['v'] ?? '');
$saveFiles = static function (array $fields) use ($admin): array {
    $page = req($admin, 'GET', '/admin/integrations/files');
    return req($admin, 'POST', '/admin/integrations/files/save', array_merge(['csrf_token' => token($page['body']), 'enabled' => '1', 'msClientID' => 'ms-client-id', 'msTenant' => 'common', 'gClientID' => 'g-client-id', 'gApiKey' => 'g-api-key', 'gAppID' => 'g-app-id'], $fields));
};
$connectScope = static function (string $provider) use ($admin): string {
    $go = req($admin, 'GET', '/account/integrations/files/connect?provider=' . $provider);
    parse_str((string) parse_url($go['location'], PHP_URL_QUERY), $q);
    return $go['status'] === 302 ? (string) ($q['scope'] ?? ('NO-SCOPE ' . $go['location'])) : 'REFUSED';
};
$activityCount = static fn (string $type): int => (int) one('SELECT COUNT(*) AS n FROM `tblActivityLogs` WHERE `activityType` = ?', 's', [$type])['n'];

ok('G01 the shipped default is "named", with no acknowledgement', $modeNow() === 'named' && (string) one('SELECT `settingValue` AS v FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', ['fileLinks.wideAcknowledged'])['v'] === '0');

// A wide choice without the tick is refused and writes nothing.
$r = $saveFiles(['mode' => 'wide']);
ok('G02 "wide" without the warning ticked is refused and nothing changes', $modeNow() === 'named' && str_contains($r['body'] . $r['head'], '') === true && $r['status'] === 302);
$r = $saveFiles(['mode' => 'nonsense']);
ok('G03 an unknown mode is refused', $modeNow() === 'named');

// Wide WITH the tick: stored, logged, and the wider scope is what a person is sent to Microsoft and Google for.
$before = $activityCount('FileLinksModeChanged');
$saveFiles(['mode' => 'wide', 'wideAck' => '1']);
ok('G04 "wide" with the warning ticked is stored with its acknowledgement and logged once', $modeNow() === 'wide' && $activityCount('FileLinksModeChanged') === $before + 1);
$gMs = $connectScope('microsoft');
$gGo = $connectScope('google');
ok('G05 in wide mode Microsoft and Google are asked for the wider read permissions', str_contains($gMs, 'Files.Read.All') && $gGo === 'https://www.googleapis.com/auth/drive.readonly', $gMs . ' | ' . $gGo);

// A connection made BEFORE the change (narrow scopes) must not be used in wide mode: the person has to agree again.
$row = one('SELECT `accountID` FROM `tblFileLinkAccount` WHERE `userID` = ? AND `provider` = ?', 'is', [ADMIN, 'microsoft']);
if ($row !== null) {
    $browse = req($admin, 'GET', '/documents/link/microsoft');
    ok('G06 a connection made with the narrow permission is not used in wide mode (nobody is browsed with a token that was never given the wider permission)', str_contains($browse['body'], 'Pat Example') === false || str_contains($browse['body'], 'connect again') === true || str_contains($browse['body'], 'could not') === true, 'HTTP ' . $browse['status']);
}

// "wide" with no acknowledgement row set to 1 counts as "named", whatever the mode row says.
q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ? AND `siteID` IS NULL', 'ss', ['0', 'fileLinks.wideAcknowledged']);
ok('G07 the word "wide" without the acknowledgement counts for nothing: the narrow permission is asked for', $connectScope('microsoft') === 'Files.Read offline_access');
q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ? AND `siteID` IS NULL', 'ss', ['1', 'fileLinks.wideAcknowledged']);

// An organisation may be narrower than the installation, never wider.
$orgRow = static fn (): ?string => one('SELECT `settingValue` AS v FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?', 'si', ['fileLinks.orgMode', $site])['v'] ?? null;
$orgSave = static function (string $choice) use ($admin): array {
    $page = req($admin, 'GET', '/admin/integrations/files');
    return req($admin, 'POST', '/admin/integrations/files/save', ['csrf_token' => token($page['body']), 'section' => 'org', 'orgMode' => $choice]);
};
$orgSave('named');
ok('G08 under a wide installation the organisation may choose "named", and its people are then asked for the narrow permission', $orgRow() === 'named' && $connectScope('microsoft') === 'Files.Read offline_access');
$orgSave('links');
ok('G09 the organisation may choose "links": nobody can connect, and no account page offers a company', $orgRow() === 'links' && str_starts_with($connectScope('microsoft'), 'NO-SCOPE') === true
    && str_contains(req($admin, 'GET', '/account/integrations/files')['body'], 'integrations/files/connect?provider=microsoft') === false);
$orgSave('');
ok('G10 an empty choice deletes the organisation\'s row, so it follows the installation again', $orgRow() === null && str_contains($connectScope('microsoft'), 'Files.Read.All'));
$saveFiles(['mode' => 'named']);
$orgSave('wide');
ok('G11 an organisation asking for something WIDER than the installation is refused, with no row written and the refusal recorded', $orgRow() === null && $activityCount('FileLinksOrgModeRefused') >= 1);
q('INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`, `updatedAt`) VALUES (?, ?, 0, ?, NOW())', 'ssi', ['fileLinks.orgMode', 'wide', $site]);
ok('G12 even a "wide" row put there by other means cannot widen the installation: the narrow permission is asked for', $connectScope('microsoft') === 'Files.Read offline_access');
q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?', 'si', ['fileLinks.orgMode', $site]);

// An ordinary member cannot change any of it.
$m = req($member, 'POST', '/admin/integrations/files/save', ['csrf_token' => 'x', 'mode' => 'links']);
ok('G13 an ordinary member cannot change the mode', $modeNow() === 'named' && in_array($m['status'], [302, 400, 403, 404], true));
q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ? AND `siteID` IS NULL', 'ss', ['0', 'fileLinks.wideAcknowledged']);

// =============================================================================
// E. WHAT THE PORTAL SAID TO THE OUTSIDE
// =============================================================================
head('E. Everything sent to the two companies');
$log = httpsStandinRequests($standin);
$odd = [];
foreach ($log as $line) {
    $isToken = $line['method'] === 'POST' && (str_contains($line['path'], '/oauth2/v2.0/token') || $line['path'] === '/token');
    if ($line['method'] !== 'GET' && $isToken === false) {
        $odd[] = $line['method'] . ' ' . $line['host'] . $line['path'];
    }
    if (str_contains($line['path'], '/content') === true) {
        $odd[] = 'asked for a file\'s CONTENT: ' . $line['host'] . $line['path'];
    }
}
ok('E01 every request was a read, except the sign-in\'s token calls; the portal never asked for a file\'s contents', $odd === [] && count($log) > 5, implode(' | ', $odd) . ' (' . count($log) . ' requests)');
$hosts = array_values(array_unique(array_map(static fn (array $l): string => $l['host'], $log)));
sort($hosts);
ok('E02 only Microsoft\'s and Google\'s own hosts were contacted', $hosts === ['graph.microsoft.com', 'login.microsoftonline.com', 'oauth2.googleapis.com', 'www.googleapis.com'], implode(',', $hosts));
$leak = (string) @file_get_contents($child . DIRECTORY_SEPARATOR . 'php-errors.log');
ok('E03 no token or secret appears in the portal\'s error log', !str_contains($leak, 'MS-ACCESS') && !str_contains($leak, 'MS-REFRESH') && !str_contains($leak, 'G-REFRESH') && !str_contains($leak, 'ms-client-secret'));

// =============================================================================
cleanup();
echo "\n" . $pass . ' passed, ' . $fail . " failed\n";
echo ($state['left'] === 0 ? '' : 'FAIL — the clean-up left ' . $state['left'] . " row(s) behind\n");
exit(($fail === 0 && $state['left'] === 0) ? 0 : 1);
