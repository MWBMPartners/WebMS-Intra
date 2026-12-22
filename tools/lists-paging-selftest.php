<?php
/**
 * Lists, paging and tasks — self-test (#1263 M13 tasks, M14, M15; Batch 5).
 *
 * Path: tools/lists-paging-selftest.php
 *
 * Needs a MySQL/MariaDB database named selftest_* (rows numbered 929000-929099
 * and removed afterwards) and starts its own web server on SELFTEST_WEB_PORT
 * (default 9673) over a scratch copy of web/ (harness of form-keep-selftest.php).
 *
 *   A. The shared page list on its own: keeps the page's other values, escapes
 *      them, prints ONE ellipsis per run, ignores an array.
 *   B. Source: every list page reads the template; no page keeps the old
 *      silent cut-off.
 *   C. Over HTTP: the 16th announcement is on page 2 and its links keep other
 *      values; tasks filters combine and stay in the page links; `?status[]=x`
 *      does not fail; a refused task save hands the typed words back once.
 *   D. Over HTTP: prayer, praise, projects, service plans, payments and
 *      recordings show rows past their old limits.
 *
 * WHAT IT CANNOT SHOW: a real browser's rendering; two people paging at once.
 */

declare(strict_types=1);

/** Every row this test inserts has this number, or the next ones. */
const ADMIN  = 929001;
const MEMBER = 929002;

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
$port    = ($portRaw === false || $portRaw === '') ? 9673 : (int) $portRaw;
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
                $where = '`' . $column['c'] . '` BETWEEN 929000 AND 929099';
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
    try {
        $state['left'] = removeWorld();
    } catch (Throwable $e) {
        echo 'FAIL — the clean-up could not put the database back: ' . $e->getMessage() . "\n";
    }
    $child = (string) $state['child'];
    if ($child !== '' && is_link($child) === false
        && @file_get_contents($child . DIRECTORY_SEPARATOR . '.lists-paging-selftest-owner') === $state['token']) {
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
    if (preg_match('/^X-Lists-Paging-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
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
    refuse('rows with this test\'s numbers (929000 to 929099) are in the database and could not be removed');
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
        [$id, 'Lists Paging Selftest ' . ucfirst($who), "selftest-lp-{$who}@lists-paging.selftest.invalid", $admin, $admin]);
    q('INSERT INTO tblUserSites (userID, siteID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES (?, ?, 1, ?, ?)', 'iiii', [$id, $site, $admin, $admin]);
    q('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)', 'iss', [$id, 'selftest-lp-' . $who, $hash]);
}

// The scratch copy of web/, with a throwaway connection file and key.
$child = $parent . $sep . 'lists-paging-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.lists-paging-selftest-owner', $state['token']); // the marker FIRST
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
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\n// Written by tools/lists-paging-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router: imitates web/public_html/.htaccess and marks every answer.
$router = <<<'ROUTER'
<?php
// Written by tools/lists-paging-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Lists-Paging-Selftest: __TOKEN__');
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

echo "\nLists, paging and tasks — self-test (#1263 M13, M14, M15)\n";
echo 'server process ' . (int) proc_get_status($state['proc'])['pid'] . ', port ' . $port . ', PHP ' . PHP_VERSION
    . ', database ' . (string) one('SELECT VERSION() AS v')['v'] . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";

/** Sign one made-up person in through the real sign-in page; returns their cookie jar. */
function signIn(string $who): string
{
    global $child, $sep, $password;
    $file   = $child . $sep . 'jar-' . $who . '-' . bin2hex(random_bytes(3)) . '.txt';
    $tok    = token(req($file, 'GET', '/login')['body']);
    $answer = req($file, 'POST', '/login', ['csrf_token' => $tok, 'username' => 'selftest-lp-' . $who, 'password' => $password]);
    if ($answer['status'] !== 302 || str_contains($answer['location'], '/login') === true) {
        refuse("signing in as selftest-lp-{$who} did not work (HTTP {$answer['status']} {$answer['location']})");
    }

    return $file;
}

$jars = ['admin' => signIn('admin'), 'member' => signIn('member')];


$webCore = $webSrc . $sep . '_core';

/** Run the shared page list in this process with a made-up query string. */
function pageList(array $get, int $page, int $total, string $param = 'page'): string
{
    global $webCore, $sep;
    $_GET                  = $get;
    $paginationPage        = $page;
    $paginationTotalPages  = $total;
    $paginationLabel       = 'Things';
    $paginationParam       = $param;
    ob_start();
    include $webCore . $sep . 'templates' . $sep . 'pagination.php';

    return (string) ob_get_clean();
}

// =============================================================================
// A. THE PAGE LIST ITSELF
// =============================================================================
head('A. The shared page list');
$h = pageList(['status' => 'pending', 'q' => 'a&b "x"', 'page' => '7', 'tag' => ['one', 'two']], 2, 12);
ok('A01 other values are kept in every link', substr_count($h, 'status=pending') >= 6 && str_contains($h, 'tag%5B0%5D=one'));
ok('A02 the old page number is replaced, not kept', str_contains($h, 'page=7') === false && str_contains($h, 'page=3'));
ok('A03 a value with & and a quote cannot break the link or add a parameter',
    str_contains($h, 'q=a%26b+%22x%22') && str_contains($h, '&amp;page=') && str_contains($h, '"x"') === false);
ok('A04 one hidden run prints one ellipsis (page 1 of 12)', substr_count(pageList([], 1, 12), '&hellip;') === 1);
ok('A05 a middle page prints two, one per run (page 6 of 12)', substr_count(pageList([], 6, 12), '&hellip;') === 2);
ok('A06 nothing is printed for a single page', trim(pageList(['a' => 'b'], 1, 1)) === '');
ok('A07 an array nested in an array is dropped, not an error', str_contains(pageList(['x' => [['deep']]], 1, 3), 'x%5B') === false);
$h = pageList(['mypage' => '2', 'page' => '3'], 2, 5, 'mypage');
ok('A08 a second list keeps the first list\'s page and replaces only its own', str_contains($h, 'page=3') && str_contains($h, 'mypage=1') && str_contains($h, 'mypage=2') === true && str_contains($h, 'mypage=5'));

// =============================================================================
// B. WHAT THE SOURCE SAYS
// =============================================================================
head('B. The source');
$pages = ['announcements', 'prayer-requests', 'praise', 'projects', 'recordings', 'service-plans', 'payments', 'tasks'];
$missing = [];
foreach ($pages as $p) {
    $t = (string) file_get_contents($webSrc . $sep . '_apps' . $sep . $p . $sep . 'index.php');
    if (str_contains($t, "templates' . DIRECTORY_SEPARATOR . 'pagination.php") === false) {
        $missing[] = $p;
    }
}
ok('B01 every list page reads the shared page list', $missing === [], implode(', ', $missing));
$silent = [];
foreach (['prayer-requests', 'praise', 'projects', 'recordings', 'service-plans', 'payments', 'tasks'] as $p) {
    $t = (string) file_get_contents($webSrc . $sep . '_apps' . $sep . $p . $sep . 'index.php');
    if (preg_match('/LIMIT\s+(20|25|50|60|100|200)\b/', $t) === 1 || str_contains($t, 'Showing the first') === true || str_contains($t, 'newest requests') === true) {
        $silent[] = $p;
    }
}
ok('B02 no list page still stops at a fixed number', $silent === [], implode(', ', $silent));
ok('B03 the page-list file keeps the one-ellipsis guard', str_contains((string) file_get_contents($webCore . $sep . 'templates' . $sep . 'pagination.php'), '$inGap'));

// =============================================================================
// 🏗️ Rows for C and D
// =============================================================================
$ADMIN = ADMIN; $MEMBER = MEMBER;
const OTHER = 929003;
q('INSERT INTO tblUsers (userID, fullName, emailAddress, isActive) VALUES (?, ?, ?, 1)', 'iss', [OTHER, 'Lists Paging Other', 'selftest-lp-other@lists-paging.selftest.invalid']);
q('INSERT INTO tblUserSites (userID, siteID, isActive) VALUES (?, ?, 1)', 'ii', [OTHER, $site]);
$mark = 'lpst' . bin2hex(random_bytes(3));
q('DELETE FROM tblAnnouncements WHERE siteID = ?', 'i', [$site]);
for ($i = 1; $i <= 16; $i++) {
    q("INSERT INTO tblAnnouncements (siteID, title, slug, body, isPublished, isPinned, createdByID, createdAt) VALUES (?, ?, ?, 'body', 1, 0, ?, ?)", 'issis',
        [$site, sprintf('%s announcement %02d', $mark, $i), sprintf('%s-a%02d', $mark, $i), $ADMIN, sprintf('2026-01-%02d 10:00:00', $i)]);
}
// Tasks: 30 for the member; one other person's; one the member made for the other.
for ($i = 1; $i <= 30; $i++) {
    $pri = ['high', 'low', 'normal'][$i % 3];
    q("INSERT INTO tblTasks (siteID, title, description, priority, status, assignedToID, createdByID, dueDate) VALUES (?, ?, ?, ?, ?, ?, ?, ?)", 'issssiis',
        [$site, sprintf('%s task %02d', $mark, $i), $i === 7 ? 'has zetaword inside' : 'plain', $pri, $i % 2 === 0 ? 'pending' : 'in_progress', $MEMBER, $MEMBER, sprintf('2026-06-%02d', $i)]);
}
q("INSERT INTO tblTasks (siteID, title, priority, status, assignedToID, createdByID) VALUES (?, ?, 'normal', 'pending', ?, ?)", 'isii', [$site, $mark . ' others private task', OTHER, OTHER]);
q("INSERT INTO tblTasks (siteID, title, priority, status, assignedToID, createdByID) VALUES (?, ?, 'normal', 'pending', ?, ?)", 'isii', [$site, $mark . ' made by member for other', OTHER, $MEMBER]);
// Prayer: the member's own 22 and 27 shared with the congregation (by the other person).
for ($i = 1; $i <= 22; $i++) {
    q("INSERT INTO tblPrayerRequests (siteID, submitterID, kind, subject, body, visibility, status, createdAt) VALUES (?, ?, 'request', ?, 'b', 'leadership', 'active', ?)", 'iiss',
        [$site, $MEMBER, sprintf('%s own %02d', $mark, $i), sprintf('2026-02-%02d 09:00:00', $i)]);
}
for ($i = 1; $i <= 27; $i++) {
    q("INSERT INTO tblPrayerRequests (siteID, submitterID, kind, subject, body, visibility, status, createdAt) VALUES (?, ?, 'request', ?, 'b', 'congregation', 'active', ?)", 'iiss',
        [$site, OTHER, sprintf('%s shared %02d', $mark, $i), sprintf('2026-03-%02d 09:00:00', $i)]);
}
for ($i = 1; $i <= 26; $i++) {
    q("INSERT INTO tblPrayerRequests (siteID, submitterID, kind, subject, body, status, createdAt) VALUES (?, ?, 'praise', ?, 'b', 'active', ?)", 'iiss',
        [$site, OTHER, sprintf('%s praise %02d', $mark, $i), sprintf('2026-04-%02d 09:00:00', $i)]);
}
for ($i = 1; $i <= 26; $i++) {
    q("INSERT INTO tblProject (siteID, slug, title, targetAmountPence, currency, isPublic, status) VALUES (?, ?, ?, 1000, 'GBP', 1, 'active')", 'iss',
        [$site, sprintf('%s-p%02d', $mark, $i), sprintf('%s project %02d', $mark, $i)]);
    q("INSERT INTO tblServicePlan (siteID, title, serviceDate) VALUES (?, ?, ?)", 'iss', [$site, sprintf('%s plan %02d', $mark, $i), sprintf('2026-05-%02d', $i)]);
    q("INSERT INTO tblPayment (siteID, provider, providerRef, amountPence, currency, status, purpose) VALUES (?, 'stripe', ?, 100, 'GBP', 'succeeded', 'other')", 'is',
        [$site, sprintf('%s-pay%02d', $mark, $i)]);
}
for ($i = 1; $i <= 52; $i++) {
    q("INSERT INTO tblRecording (siteID, title, isPublished, recordedAt, kind) VALUES (?, ?, 1, ?, 'sermon')", 'iss',
        [$site, sprintf('%s rec %02d', $mark, $i) . ($i === 3 ? ' 100% sure' : ''), sprintf('2026-01-01 %02d:%02d:00', intdiv($i, 60), $i % 60)]);
}
// The two apps below are switched off in a fresh installation; switch them on
// for this run and put the switches back in $cleanRows.
$appSwitches = ['payments.enabled', 'service_plans.enabled'];
$switchWas   = [];
foreach ($appSwitches as $k) {
    $switchWas[$k] = (string) (one('SELECT settingValue AS v FROM tblSettings WHERE settingKey = ? AND siteID IS NULL', 's', [$k])['v'] ?? '0');
    q("UPDATE tblSettings SET settingValue = '1' WHERE settingKey = ? AND siteID IS NULL", 's', [$k]);
}
$cleanRows = static function () use ($site, $mark, $switchWas): void {
    foreach ($switchWas as $k => $v) {
        q('UPDATE tblSettings SET settingValue = ? WHERE settingKey = ? AND siteID IS NULL', 'ss', [$v, $k]);
    }
    foreach (['tblAnnouncements' => 'title', 'tblTasks' => 'title', 'tblPrayerRequests' => 'subject', 'tblProject' => 'title', 'tblServicePlan' => 'title', 'tblRecording' => 'title'] as $t => $c) {
        q("DELETE FROM `$t` WHERE `$c` LIKE ?", 's', [$mark . '%']);
    }
    q('DELETE FROM tblPayment WHERE providerRef LIKE ?', 's', [$mark . '%']);
};
register_shutdown_function($cleanRows);

$M = $jars['member']; $A = $jars['admin'];
/** GET and say what is wrong with the answer, if anything. */
function get(string $jar, string $path, bool $mayRefuse = false): array
{
    $before = errorLogSize();
    $a = req($jar, 'GET', $path);
    $a['faults'] = faultsIn($a, $mayRefuse, errorLogSize() - $before);

    return $a;
}
/** How many of this run's rows with a given word are on the page. */
function seen(string $body, string $word): int
{
    return preg_match_all('/' . preg_quote($word, '/') . '/', $body);
}

// =============================================================================
// C. ANNOUNCEMENTS AND TASKS
// =============================================================================
head('C. Announcements and tasks over HTTP');
$p1 = get($M, '/announcements?foo=bar'); $p2 = get($M, '/announcements?page=2&foo=bar');
ok('C01 announcements: page 1 shows 15 of 16 and answers cleanly', $p1['faults'] === [] && seen($p1['body'], $mark . ' announcement') === 15, json_encode($p1['faults']) . seen($p1['body'], $mark . ' announcement'));
ok('C02 the oldest (16th) is on page 2 alone', seen($p2['body'], $mark . ' announcement') === 1 && str_contains($p2['body'], $mark . ' announcement 01'));
ok('C03 the page links keep other values', str_contains($p1['body'], 'foo=bar&amp;page=2') || str_contains($p1['body'], 'page=2&amp;foo=bar'));
ok('C04 a page past the end shows the last page, not an empty one', seen(get($M, '/announcements?page=99')['body'], $mark . ' announcement') === 1);
ok('C05 ?page[]=x is page 1 and does not fail', get($M, '/announcements?page[]=x')['faults'] === []);

$t = get($M, '/tasks');
ok('C10 tasks: the page answers cleanly and the other person\'s private task is not shown', $t['faults'] === [] && str_contains($t['body'], 'others private task') === false);
ok('C11 25 per page: the first page shows 25 of 31 (30 + one made for the other)', seen($t['body'], '<strong>' . $mark . ' task ') + seen($t['body'], '<strong>' . $mark . ' made by member for other') === 25, (string) seen($t['body'], '<strong>' . $mark . ' task '));
$t2 = get($M, '/tasks?page=2');
ok('C12 the rest are on page 2', seen($t2['body'], '<strong>' . $mark . ' task ') + seen($t2['body'], '<strong>' . $mark . ' made by member for other') === 6);
$f = get($M, '/tasks?status=pending&priority=high');
$rows = seen($f['body'], '<strong>' . $mark . ' task ');
$expect = 0;
for ($i = 1; $i <= 30; $i++) { if (['high', 'low', 'normal'][$i % 3] === 'high' && $i % 2 === 0) { $expect++; } }
ok('C13 status and priority together narrow the list', $f['faults'] === [] && $rows === $expect && $expect > 0, "$rows vs $expect");
ok('C14 text search finds the word in a description', seen(get($M, '/tasks?q=zetaword')['body'], '<strong>' . $mark . ' task 07') === 1 && seen(get($M, '/tasks?q=zetaword')['body'], '<strong>' . $mark . ' task ') === 1);
ok('C15 a % in the search is a real %, not "anything"', seen(get($M, '/tasks?q=%25')['body'], '<strong>' . $mark . ' task ') === 0);
ok('C16 scope=created shows the one made for the other person', str_contains(get($M, '/tasks?scope=created&q=made+by+member')['body'], '<strong>' . $mark . ' made by member for other') && str_contains(get($M, '/tasks?scope=assigned&q=made+by+member')['body'], '<strong>' . $mark . ' made by member for other') === false);
ok('C17 a member asking for scope=all still sees only their own', str_contains(get($M, '/tasks?scope=all&q=others+private')['body'], 'others private task') === false && str_contains(get($M, '/tasks?all=1&q=others+private')['body'], 'others private task') === false);
ok('C18 an administrator asking for scope=all sees everyone\'s', str_contains(get($A, '/tasks?scope=all&q=others+private')['body'], 'others private task'));
$sorted = get($M, '/tasks?sort=priority&status=pending');
preg_match_all('/<strong>' . preg_quote($mark, '/') . ' task (\d\d)/', $sorted['body'], $mm);
$firstPri = array_map(static fn (string $n): string => ['high', 'low', 'normal'][((int) $n) % 3], $mm[1]);
$ranks = array_map(static fn (string $p): int => ['high' => 0, 'normal' => 1, 'low' => 2][$p], $firstPri);
$sortedRanks = $ranks; sort($sortedRanks);
ok('C19 sort=priority puts high first, then normal, then low', $ranks === $sortedRanks && count($ranks) > 3, json_encode($ranks));
$bad = get($M, '/tasks?status[]=x&priority[]=y&q[]=z&sort[]=a&scope[]=b&edit[]=1&page[]=2');
ok('C20 array values for every filter do not fail', $bad['faults'] === [], json_encode($bad['faults']));
$pg = get($M, '/tasks?q=task&sort=newest');
ok('C21 the task page links keep the filters', preg_match('/href="\?q=task&amp;sort=newest&amp;page=2"/', $pg['body']) === 1);
ok('C22 a filter with no match says so and offers to clear', str_contains(get($M, '/tasks?q=nothingmatchesthis')['body'], 'No tasks match those filters'));

head('C2. A refused task save keeps the words');
$form = get($M, '/tasks?edit=0');
$tok  = token($form['body']);
$r = req($M, 'POST', '/tasks/save', ['csrf_token' => $tok, 'taskID' => '0', 'title' => '', 'description' => 'words I typed ' . $mark, 'priority' => 'high', 'dueDate' => '2026-09-01', 'isRecurring' => '1', 'recurrenceType' => 'weekly', 'recurrenceInterval' => '3']);
ok('C30 an empty title is refused and sent back to the form', $r['status'] === 302 && str_contains($r['location'], '/tasks?edit=0'), $r['status'] . ' ' . $r['location']);
$back = get($M, '/tasks?edit=0');
ok('C31 the form comes back with the typed words', str_contains($back['body'], 'words I typed ' . $mark) && str_contains($back['body'], '2026-09-01') && str_contains($back['body'], 'value="3"'));
ok('C32 priority and the recurring tick come back too', preg_match('/<option value="high"\s+selected/', $back['body']) === 1 && preg_match('/id="isRecurring"[^>]*checked/', $back['body']) === 1);
$again = get($M, '/tasks?edit=0');
ok('C33 and only once', str_contains($again['body'], 'words I typed') === false);
$r = req($M, 'POST', '/tasks/save', ['csrf_token' => 'wrong', 'taskID' => '0', 'title' => 'x', 'description' => 'after a stale form ' . $mark]);
ok('C34 an expired form token goes back to the form, not the list', $r['status'] === 302 && str_contains($r['location'], 'edit=0'), $r['location']);
ok('C35 and its words are kept', str_contains(get($M, '/tasks?edit=0')['body'], 'after a stale form ' . $mark));
req($M, 'POST', '/tasks/save', ['csrf_token' => token(get($M, '/tasks?edit=0')['body']), 'taskID' => '0', 'title' => '', 'description' => 'for another task ' . $mark]);
$oneId = (int) (one('SELECT taskID FROM tblTasks WHERE siteID = ? AND title LIKE ? LIMIT 1', 'is', [$site, $mark . ' task 01'])['taskID'] ?? 0);
ok('C36 words kept for the new-task form are NOT put into another task\'s edit form', str_contains(get($M, '/tasks?edit=' . $oneId)['body'], 'for another task') === false);
req($M, 'POST', '/tasks/save', ['csrf_token' => token(get($M, '/tasks?edit=0')['body']), 'taskID' => '0', 'title' => '', 'description' => 'left over ' . $mark]);
$ok = req($M, 'POST', '/tasks/save', ['csrf_token' => token(get($M, '/tasks?edit=0')['body']), 'taskID' => '0', 'title' => $mark . ' saved task', 'priority' => 'normal']);
ok('C37 a successful save forgets an earlier refusal', $ok['status'] === 302 && str_contains(get($M, '/tasks?edit=0')['body'], 'left over') === false);

// =============================================================================
// D. THE OTHER LISTS
// =============================================================================
head('D. Lists that used to stop silently');
$own1 = get($M, '/prayer-requests'); $own2 = get($M, '/prayer-requests?mypage=2'); $con2 = get($M, '/prayer-requests?page=2');
ok('D01 prayer: my requests show 20 on page 1 and 2 on page 2', $own1['faults'] === [] && seen($own1['body'], $mark . ' own ') === 20 && seen($own2['body'], $mark . ' own ') === 2, seen($own1['body'], $mark . ' own ') . '/' . seen($own2['body'], $mark . ' own '));
ok('D02 prayer: the congregation feed shows 25, then the last 2', seen($own1['body'], $mark . ' shared ') === 25 && seen($con2['body'], $mark . ' shared ') === 2);
ok('D03 prayer: moving through the feed keeps my list\'s place', str_contains(get($M, '/prayer-requests?mypage=2')['body'], 'mypage=2&amp;page=2'));
ok('D04 prayer: the old "newest only" notes are gone', str_contains($own1['body'], 'Showing your 20 newest') === false && str_contains($own1['body'], 'Showing the 25 newest') === false);
$pr = get($M, '/praise?page=2');
ok('D05 praise: 24 on a page, the remaining 2 on page 2', seen(get($M, '/praise')['body'], $mark . ' praise ') === 24 && seen($pr['body'], $mark . ' praise ') === 2);
ok('D06 projects: 24 on a page, the rest on page 2', seen(get($M, '/projects')['body'], $mark . ' project ') === 24 && seen(get($M, '/projects?page=2')['body'], $mark . ' project ') === 2);
$sp1 = get($A, '/service-plans');
ok('D07 service plans: 25 on a page, 1 on page 2', seen($sp1['body'], $mark . ' plan ') === 25 && seen(get($A, '/service-plans?page=2')['body'], $mark . ' plan ') === 1, 'HTTP ' . $sp1['status'] . ' ' . $sp1['location'] . ' ' . seen($sp1['body'], $mark . ' plan '));
$pay = get($A, '/payments'); $pay2 = get($A, '/payments?page=2');
ok('D08 payments: 25 on a page, the rest on page 2', $pay['faults'] === [] && seen($pay['body'], 'name="paymentID"') === 25 && seen($pay2['body'], 'name="paymentID"') === 1, seen($pay['body'], 'name="paymentID"') . '/' . seen($pay2['body'], 'name="paymentID"') . ' HTTP ' . $pay['status'] . ' ' . $pay['location']);
$rec = get($M, '/recordings?q=' . $mark); $rec2 = get($M, '/recordings?q=' . $mark . '&page=2');
ok('D09 recordings: 50 on a page, 2 on page 2, and the page links keep the search', $rec['faults'] === [] && seen($rec['body'], $mark . ' rec ') === 50 && seen($rec2['body'], $mark . ' rec ') === 2 && str_contains($rec['body'], 'q=' . $mark . '&amp;page=2'));
ok('D10 recordings: a % in the search matches only a real %', seen(get($M, '/recordings?q=' . rawurlencode($mark . ' rec 03 100%'))['body'], '100% sure') === 1 && seen(get($M, '/recordings?q=%25')['body'], $mark . ' rec ') === 1);
ok('D11 recordings: ?q[]=x does not fail', get($M, '/recordings?q[]=x&kind[]=y&topic[]=z')['faults'] === []);

// =============================================================================
// E. ROWS THAT SHARE ONE createdAt SECOND (the paging tie-break)
// =============================================================================
// WHY: with LIMIT/OFFSET, rows whose sort value is identical come back in no
// promised order, so a page boundary inside such a run could skip a row or show
// it twice. The three lists below end their ORDER BY with the row number. Every
// fixture row here has EXACTLY the same createdAt, so only that tie-break
// decides the order. The checks read EVERY page and demand every row once.
head('E. Equal-time rows: no gaps, no repeats between pages');
$mark2   = $mark . 'e'; // starts with $mark so $cleanRows removes these rows too
$sameAt  = '2026-07-01 12:00:00';
$eAnn    = 40;
$eOwn    = 45;
$eShared = 60;
// Insert in a scrambled order so row number order is not simply insertion order.
$scramble = static function (int $n): array {
    $ids = range(1, $n);
    mt_srand(1263);
    shuffle($ids);

    return $ids;
};
foreach ($scramble($eAnn) as $i) {
    q("INSERT INTO tblAnnouncements (siteID, title, slug, body, isPublished, isPinned, createdByID, createdAt) VALUES (?, ?, ?, 'body', 1, 0, ?, ?)", 'issis',
        [$site, sprintf('%s announcement %02d', $mark2, $i), sprintf('%s-a%02d', $mark2, $i), $ADMIN, $sameAt]);
}
foreach ($scramble($eOwn) as $i) {
    q("INSERT INTO tblPrayerRequests (siteID, submitterID, kind, subject, body, visibility, status, createdAt) VALUES (?, ?, 'request', ?, 'b', 'leadership', 'active', ?)", 'iiss',
        [$site, $MEMBER, sprintf('%s own %02d', $mark2, $i), $sameAt]);
}
foreach ($scramble($eShared) as $i) {
    q("INSERT INTO tblPrayerRequests (siteID, submitterID, kind, subject, body, visibility, status, createdAt) VALUES (?, ?, 'request', ?, 'b', 'congregation', 'active', ?)", 'iiss',
        [$site, OTHER, sprintf('%s shared %02d', $mark2, $i), $sameAt]);
}
/**
 * Read pages 1..$pages of one list and say how many times each of this run's
 * rows turned up. Returns [seen-once count, list of rows missing or repeated].
 *
 * @return array{0:int, 1:list<string>}
 */
$readAll = static function (string $jar, string $path, string $param, int $pages, string $prefix, int $rows) use ($mark2): array {
    $counts = [];
    for ($p = 1; $p <= $pages; $p++) {
        $answer = get($jar, $path . (str_contains($path, '?') ? '&' : '?') . $param . '=' . $p);
        foreach (['faults' => $answer['faults']] as $f) {
            if ($f !== []) {
                return [0, ['page ' . $p . ' failed: ' . json_encode($f)]];
            }
        }
        for ($i = 1; $i <= $rows; $i++) {
            $title = sprintf('%s %s %02d', $mark2, $prefix, $i);
            $counts[$i] = ($counts[$i] ?? 0) + preg_match_all('/' . preg_quote($title, '/') . '(?!\d)/', $answer['body']);
        }
    }
    $once = 0;
    $bad  = [];
    for ($i = 1; $i <= $rows; $i++) {
        if (($counts[$i] ?? 0) === 1) {
            $once++;
        } else {
            $bad[] = sprintf('%02d x%d', $i, $counts[$i] ?? 0);
        }
    }

    return [$once, $bad];
};
// Page counts: announcements 16 + 40 = 56 rows at 15 a page = 4 pages;
// own requests 22 + 45 = 67 at 20 = 4 pages; feed 27 + 60 = 87 at 25 = 4 pages.
[$onceA, $badA] = $readAll($M, '/announcements', 'page', 4, 'announcement', $eAnn);
ok('E01 announcements: all ' . $eAnn . ' equal-time rows appear exactly once across the pages', $onceA === $eAnn, implode(', ', $badA));
[$onceO, $badO] = $readAll($M, '/prayer-requests', 'mypage', 4, 'own', $eOwn);
ok('E02 prayer, my requests: all ' . $eOwn . ' equal-time rows appear exactly once across the pages', $onceO === $eOwn, implode(', ', $badO));
[$onceS, $badS] = $readAll($M, '/prayer-requests', 'page', 4, 'shared', $eShared);
ok('E03 prayer, congregation feed: all ' . $eShared . ' equal-time rows appear exactly once across the pages', $onceS === $eShared, implode(', ', $badS));
// The source half: each ORDER BY ends with the row number, so the fix cannot be
// quietly dropped (the behavioural checks above are the real proof).
$srcPrayer = (string) file_get_contents($webSrc . $sep . '_apps' . $sep . 'prayer-requests' . $sep . 'index.php');
$srcAnn    = (string) file_get_contents($webSrc . $sep . '_apps' . $sep . 'announcements' . $sep . 'index.php');
ok('E04 all three ORDER BY clauses end with the row number',
    str_contains($srcPrayer, 'ORDER BY createdAt DESC, requestID DESC LIMIT')
    && str_contains($srcPrayer, 'ORDER BY pr.createdAt DESC, pr.requestID DESC LIMIT')
    && str_contains($srcAnn, 'a.createdAt DESC, a.announcementID DESC LIMIT'));

// 🧹 Rows are removed by the shutdown function; the portal's own rows by cleanup().
$cleanRows();
echo "\n" . $pass . ' passed, ' . $fail . " failed\n";
cleanup();
if ($state['left'] > 0) {
    echo 'FAIL — ' . $state['left'] . " rows with this test's numbers were left behind\n";
    $fail++;
}
exit($fail === 0 ? 0 : 1);
