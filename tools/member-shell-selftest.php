<?php
// Path: tools/member-shell-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The member shell: tiles, error pages, help search, account menu 🧭🧪
 * -----------------------------------------------------------------------------
 * UX review batch 1 (#1263: F13-F20 and the toast part of M22). Serves a copy
 * of the portal with PHP's own web server and drives the real pages as made-up
 * people, so what is checked is what a person would receive.
 *
 * WHAT IT CHECKS: reduced motion (static: nothing runs a browser here), the
 * dashboard's tile descriptions, welcome card and no-apps message, the 403 and
 * 404 links, the sign-in page's help link, the help index's ?q= search
 * (including ?q[]=x not throwing), the account menu's label and link, and the
 * account page's "On this page" list matching real ids.
 *
 * WHAT IT CANNOT DO: run the script (the Go back button's showing and the
 * welcome card's Hide are read as text, not clicked), judge whether wording is
 * kind, or see a layout. "Whole page" is judged by PHP's error log, not by
 * </html> (the portal's error handler prints a footer).
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… SELFTEST_WEB_DIR=… \
 *             php tools/member-shell-selftest.php   (own default port 9664)
 * It switches app settings off for one request and puts them back, and removes
 * its three people (numbers 926000 to 926999).
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1263
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

/** Every row this test inserts has this number, or the next ones. */
const ADMIN  = 926001;
const MEMBER = 926002;
const OLDER  = 926003;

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
$port    = ($portRaw === false || $portRaw === '') ? 9664 : (int) $portRaw;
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

/** @var array<int,string> Settings this run switched off: settingID => value to put back. */
$switchedOff = [];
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
    try {
        global $switchedOff;
        foreach ($switchedOff as $settingId => $was) {
            q('UPDATE tblSettings SET settingValue = ? WHERE settingID = ?', 'si', [$was, $settingId]);
        }
        $switchedOff = [];
        $state['left'] = removeWorld();
    } catch (Throwable $e) {
        echo 'FAIL — the clean-up could not put the database back: ' . $e->getMessage() . "\n";
    }
    $child = (string) $state['child'];
    if ($child !== '' && is_link($child) === false
        && @file_get_contents($child . DIRECTORY_SEPARATOR . '.member-shell-selftest-owner') === $state['token']) {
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
    if (preg_match('/^X-Member-Shell-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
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

// The three people: an administrator, a member who joined today, and one who joined 60 days ago.
$password = bin2hex(random_bytes(12)) . 'Aa1!';
$hash     = password_hash($password, PASSWORD_DEFAULT);
foreach ([[ADMIN, 'admin', 1, 0], [MEMBER, 'member', 0, 0], [OLDER, 'older', 0, 60]] as [$id, $who, $admin, $daysAgo]) {
    q('INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin) VALUES (?, ?, ?, 1, ?, ?)', 'issii',
        [$id, 'Member Shell Selftest ' . ucfirst($who), "selftest-shell-{$who}@member-shell.selftest.invalid", $admin, $admin]);
    q('INSERT INTO tblUserSites (userID, siteID, isActive, isSiteAdmin, isSiteRootAdmin, joinedAt) VALUES (?, ?, 1, ?, ?, UTC_TIMESTAMP() - INTERVAL ? DAY)', 'iiiii', [$id, $site, $admin, $admin, $daysAgo]);
    q('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)', 'iss', [$id, 'selftest-shell-' . $who, $hash]);
}

// The scratch copy of web/, with a throwaway connection file and key.
$child = $parent . $sep . 'member-shell-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.member-shell-selftest-owner', $state['token']); // the marker FIRST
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
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\n// Written by tools/member-shell-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router: imitates web/public_html/.htaccess and marks every answer.
$router = <<<'ROUTER'
<?php
// Written by tools/member-shell-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Member-Shell-Selftest: __TOKEN__');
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

// The server: its command as a LIST (no shell in between), ONE process, so
// nothing can outlive it. `display_errors=0` on purpose — part C proves no
// page leaks PHP's own error text, and leaving it on would make that check
// pass for the wrong reason.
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

echo "\nMember shell — self-test (#1263 batch 1: F13-F20, M22)\n";
echo 'server process ' . (int) proc_get_status($state['proc'])['pid'] . ', port ' . $port . ', PHP ' . PHP_VERSION
    . ', database ' . (string) one('SELECT VERSION() AS v')['v'] . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";
echo "organisation {$site}.\n";

/** Sign one made-up person in through the real sign-in page; returns their cookie jar. */
function signIn(string $who): string
{
    global $child, $sep, $password;
    $file   = $child . $sep . 'jar-' . $who . '-' . bin2hex(random_bytes(3)) . '.txt';
    $tok    = token(req($file, 'GET', '/login')['body']);
    $answer = req($file, 'POST', '/login', ['csrf_token' => $tok, 'username' => 'selftest-shell-' . $who, 'password' => $password]);
    if ($answer['status'] !== 302 || str_contains($answer['location'], '/login') === true) {
        refuse("signing in as selftest-shell-{$who} did not work (HTTP {$answer['status']} {$answer['location']})");
    }

    return $file;
}

$jars = ['admin' => signIn('admin'), 'member' => signIn('member'), 'older' => signIn('older')];

/** Whether the page threw, by the error log (see help-pages-selftest.php for why `</html>` proves nothing). */
function threw(callable $do): array
{
    $before = errorLogSize();
    $answer = $do();

    return [$answer, errorLogSize() - $before];
}

/** The text of a source file with every comment removed, for the static clauses. */
function codeOf(string $relative): string
{
    global $repo, $sep;

    return (string) file_get_contents($repo . $sep . str_replace('/', $sep, $relative));
}

// =============================================================================
head('F13. Reduced motion: one block in the style sheet, and the tour scrolls instantly');
$css = codeOf('web/public_html/assets/css/portal.css');
ok('F13a portal.css has a prefers-reduced-motion block that sets transitions, animations and smooth scrolling',
    preg_match('/@media\s*\(prefers-reduced-motion:\s*reduce\)\s*\{[^@]*animation-duration[^@]*transition-duration[^@]*scroll-behavior/s', $css) === 1);
$tour = codeOf('web/public_html/assets/js/portal-tour.js');
ok('F13b the guided tour asks matchMedia before it scrolls smoothly',
    str_contains($tour, 'prefers-reduced-motion: reduce') === true && str_contains($tour, "reduceMotion === true ? 'auto' : 'smooth'") === true);
$sw = codeOf('web/public_html/sw.js');
// #1249: the cache name now comes from the files' fingerprint, so a changed
// stylesheet or script gets a new cache without anybody renumbering it.
ok('F13c the service worker takes its cache name from the fingerprint in its own address, not a hand-kept number',
    preg_match('/var CACHE_VERSION = \(function \(\) \{/', $sw) === 1 && str_contains($sw, "'portal-v5'") === true
    && str_contains($sw, "var CACHE_VERSION = 'portal-") === false);

head('M22. The toast says status for good news and alert only for a problem');
$js = codeOf('web/public_html/assets/js/portal.js');
ok('M22a the toast chooses role and aria-live from the type',
    str_contains($js, "urgent === true ? 'alert' : 'status'") === true && str_contains($js, "urgent === true ? 'assertive' : 'polite'") === true
    && str_contains($js, "toast.setAttribute('aria-live', 'assertive')") === false);

head('F14. App tiles show what the app is for; a new member sees a welcome card');
[$dash, $logged] = threw(fn () => req($jars['member'], 'GET', '/'));
ok('F14a the dashboard opens whole for a member', $dash['status'] === 200 && $logged === 0, 'HTTP ' . $dash['status'] . ", log {$logged}");
ok('F14b at least one tile shows its one-line description', substr_count($dash['body'], 'data-app-description') > 0);
ok('F14c a member who joined today sees the welcome card with its three links',
    str_contains($dash['body'], 'data-portal-welcome') === true && str_contains($dash['body'], 'help/getting-started') === true
    && str_contains($dash['body'], 'account/notifications') === true && str_contains($dash['body'], 'data-portal-welcome-hide') === true);
$old = req($jars['older'], 'GET', '/');
ok('F14d a member who joined 60 days ago does not', $old['status'] === 200 && str_contains($old['body'], 'data-portal-welcome') === false);
ok('F14e the card stores nothing: "Hide this" is script-only (localStorage, no form, no address)',
    preg_match('/data-portal-welcome-hide[^>]*>/', $dash['body'], $hm) === 1 && str_contains($hm[0], 'formaction') === false
    && str_contains($js, "localStorage.setItem('portal-welcome-hidden'") === true);
$kids = codeOf('web/_core/apps/kids.php');
ok('F14f the Children\'s Ministry description is in plain words', str_contains($kids, '6-digit') === false && str_contains($kids, "'description'") === true);

head('F15. A member with no apps is told so, and who to ask');
$siteRows = q("SELECT settingID, settingValue FROM tblSettings WHERE settingKey LIKE '%.enabled' AND settingValue IN ('true', '1')");
foreach ($siteRows as $row) {
    $switchedOff[(int) $row['settingID']] = (string) $row['settingValue'];
    q("UPDATE tblSettings SET settingValue = 'false' WHERE settingID = ?", 'i', [(int) $row['settingID']]);
}
[$none, $loggedNone] = threw(fn () => req($jars['member'], 'GET', '/'));
ok('F15a with every app off the dashboard still opens whole (' . count($siteRows) . ' switches turned off, put back at the end)', $none['status'] === 200 && $loggedNone === 0, 'HTTP ' . $none['status'] . ", log {$loggedNone}");
ok('F15b it says no apps are switched on and links the Help centre',
    str_contains($none['body'], 'data-portal-no-apps') === true && str_contains($none['body'], 'No apps are switched on for you yet') === true);
foreach ($switchedOff as $settingId => $was) {
    q('UPDATE tblSettings SET settingValue = ? WHERE settingID = ?', 'si', [$was, $settingId]);
}
$switchedOff = [];
$again = req($jars['member'], 'GET', '/');
ok('F15c and with the apps back, the message is gone', str_contains($again['body'], 'data-portal-no-apps') === false);

head('F16. 403 and 404 offer a way on');
$missing = req($jars['member'], 'GET', '/this-page-does-not-exist-' . bin2hex(random_bytes(3)));
ok('F16a a missing page answers 404 with the Help centre, Finding things and a hidden Go back button',
    $missing['status'] === 404 && str_contains($missing['body'], 'help/finding-things') === true
    && preg_match('/<button[^>]*data-portal-go-back[^>]*\shidden/', $missing['body']) === 1
    && str_contains($missing['body'], 'javascript:') === false);
$denied = req($jars['member'], 'GET', '/admin/users');
ok('F16b a refused page answers 403, says who to ask, and offers the same links',
    $denied['status'] === 403 && str_contains($denied['body'], 'ask your organisation') === true && str_contains($denied['body'], 'data-portal-go-back') === true,
    'HTTP ' . $denied['status']);
ok('F16c portal.js shows Go back only when there is history, never from the Referer', str_contains($js, 'window.history.length > 1') === true && str_contains($js, 'document.referrer') === false);

head('F17. "Trouble signing in?" is on the sign-in page and its target opens signed out');
$login = req('', 'GET', '/login');
ok('F17a the sign-in page links to help/signing-in', str_contains($login['body'], 'data-trouble-signing-in') === true && str_contains($login['body'], 'help/signing-in') === true);
$helpOut = req('', 'GET', '/help/signing-in');
ok('F17b that page opens for somebody who is not signed in', $helpOut['status'] === 200, 'HTTP ' . $helpOut['status'] . ' ' . $helpOut['location']);

head('F18. The help index can be searched, with no script');
[$all] = threw(fn () => req($jars['member'], 'GET', '/help'));
[$some] = threw(fn () => req($jars['member'], 'GET', '/help?q=expense'));
[$nothing] = threw(fn () => req($jars['member'], 'GET', '/help?q=' . urlencode('zzzqqxxnomatch')));
[$arr, $loggedArr] = threw(fn () => req($jars['member'], 'GET', '/help?q[]=x'));
$cards = static fn (string $html): int => substr_count($html, 'portal-card-branded');
ok('F18a with no search every card shows', $cards($all['body']) > 3, (string) $cards($all['body']));
ok('F18b ?q=expense narrows the cards and keeps the word in the box', $cards($some['body']) > 0 && $cards($some['body']) < $cards($all['body']) && str_contains($some['body'], 'value="expense"') === true);
ok('F18c a search with no match says so, with a way back', str_contains($nothing['body'], 'data-help-no-match') === true && $cards($nothing['body']) === 0);
ok('F18d ?q[]=x is treated as no search: 200, no error logged, every card', $arr['status'] === 200 && $loggedArr === 0 && $cards($arr['body']) === $cards($all['body']), 'HTTP ' . $arr['status'] . ", log {$loggedArr}");

head('F19. The account menu names whose it is and links Notification preferences');
ok('F19a the toggle has an aria-label naming the person',
    str_contains($dash['body'], 'aria-label="Account menu for Member Shell Selftest Member"') === true);
ok('F19b the menu links Notification preferences', preg_match('#<a class="dropdown-item" href="[^"]*account/notifications"#', $dash['body']) === 1);

head('F20. The account page has an "On this page" list, and every link has a matching id');
[$acct, $loggedAcct] = threw(fn () => req($jars['member'], 'GET', '/account'));
ok('F20a the account page opens whole', $acct['status'] === 200 && $loggedAcct === 0, 'HTTP ' . $acct['status'] . ", log {$loggedAcct}");
$links = [];
if (preg_match('#<nav[^>]*data-account-jump.*?</nav>#s', $acct['body'], $nav) === 1) {
    preg_match_all('/href="#(acc-[a-z-]+)"/', $nav[0], $found);
    $links = $found[1];
}
ok('F20b the list holds several links (' . count($links) . ')', count($links) >= 3);
$dead = array_values(array_filter($links, static fn (string $id): bool => substr_count($acct['body'], 'id="' . $id . '"') !== 1));
ok('F20c every link has exactly one matching id', $dead === [], 'no single id for: ' . implode(', ', $dead));
$bare = preg_match_all('/<h2 class="h5 (?:card-title )?mb-0"(?!\s+id=)/', $acct['body']);
ok('F20d every card heading on the page carries an id, so none is missing from the list', $bare === 0, $bare . ' card heading(s) have no id');

echo "\n" . $pass . ' passed, ' . $fail . " failed.\n";
cleanup();
if ($state['left'] > 0) {
    echo 'FAIL — the clean-up left ' . $state['left'] . " row(s) behind.\n";
    exit(1);
}
exit($fail === 0 ? 0 : 1);
