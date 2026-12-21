<?php
/**
 * Saved drafts and kept refusals — self-test (#1263 M13, M27; D-273, D-277).
 *
 * Path: tools/form-keep-selftest.php
 *
 * Needs a MySQL/MariaDB database named selftest_* (it writes rows, all numbered
 * 927000-927099 and removed afterwards) and starts its own web server on
 * SELFTEST_WEB_PORT (default 9671) over a scratch copy of web/. The harness
 * below is the one `tools/help-pages-selftest.php` uses.
 *
 *   A. FormKeep as a class (no database): once only, wrong organisation, wrong
 *      account, expired, length caps, visitors, unknown forms, the draft key.
 *   B. What the SOURCE says: only the three D-277 forms carry a draft attribute;
 *      the anonymous prayer form never names FormKeep.
 *   C. Over real HTTP: the key tag is printed for a signed-in member and EMPTY for
 *      a visitor; a refused prayer form and a refused suggestion come back with
 *      the words, once; a saved one leaves nothing.
 *
 * WHAT IT CANNOT SHOW: the browser half (encrypting, restoring, erasing at
 * sign-out) is driven by tools/form-keep-browser-selftest.mjs; a KIOSK session
 * cannot be made over HTTP here, so the "no key for a kiosk" rule is proved on
 * the class (section A) and the header's use of it is pinned as text (section B);
 * a VISITOR's suggestion cannot be sent here because the form is members-only
 * until an anti-robot provider is set up (EventSuggestions::mayUseForm()), so the
 * visitor path is proved on the class only.
 */

declare(strict_types=1);

/** Every row this test inserts has this number, or the next ones. */
const ADMIN  = 927001;
const MEMBER = 927002;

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
$port    = ($portRaw === false || $portRaw === '') ? 9671 : (int) $portRaw;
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
                $where = '`' . $column['c'] . '` BETWEEN 927000 AND 927099';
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
        && @file_get_contents($child . DIRECTORY_SEPARATOR . '.form-keep-selftest-owner') === $state['token']) {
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
    if (preg_match('/^X-Form-Keep-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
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
    refuse('rows with this test\'s numbers (927000 to 927099) are in the database and could not be removed');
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
        [$id, 'Form Keep Selftest ' . ucfirst($who), "selftest-fk-{$who}@form-keep.selftest.invalid", $admin, $admin]);
    q('INSERT INTO tblUserSites (userID, siteID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES (?, ?, 1, ?, ?)', 'iiii', [$id, $site, $admin, $admin]);
    q('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)', 'iss', [$id, 'selftest-fk-' . $who, $hash]);
}

// The scratch copy of web/, with a throwaway connection file and key.
$child = $parent . $sep . 'form-keep-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.form-keep-selftest-owner', $state['token']); // the marker FIRST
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
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\n// Written by tools/form-keep-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router: imitates web/public_html/.htaccess and marks every answer.
$router = <<<'ROUTER'
<?php
// Written by tools/form-keep-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Form-Keep-Selftest: __TOKEN__');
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

echo "\nSaved drafts and kept refusals — self-test (#1263 M13, M27)\n";
echo 'server process ' . (int) proc_get_status($state['proc'])['pid'] . ', port ' . $port . ', PHP ' . PHP_VERSION
    . ', database ' . (string) one('SELECT VERSION() AS v')['v'] . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";

/** Sign one made-up person in through the real sign-in page; returns their cookie jar. */
function signIn(string $who): string
{
    global $child, $sep, $password;
    $file   = $child . $sep . 'jar-' . $who . '-' . bin2hex(random_bytes(3)) . '.txt';
    $tok    = token(req($file, 'GET', '/login')['body']);
    $answer = req($file, 'POST', '/login', ['csrf_token' => $tok, 'username' => 'selftest-fk-' . $who, 'password' => $password]);
    if ($answer['status'] !== 302 || str_contains($answer['location'], '/login') === true) {
        refuse("signing in as selftest-fk-{$who} did not work (HTTP {$answer['status']} {$answer['location']})");
    }

    return $file;
}

$jars = ['admin' => signIn('admin'), 'member' => signIn('member')];

require_once $webSrc . $sep . '_core' . $sep . 'FormKeep.php';
use Portal\Core\FormKeep;

// =============================================================================
// A. THE CLASS
// =============================================================================
head('A. FormKeep as a class');
$post = ['subject' => 'Heal my mother', 'body' => "Line one\nLine two", 'visibility' => 'congregation', 'isAnonymous' => '1',
         'password' => 'hunter2', 'csrf_token' => 'tok', 'extra' => 'not listed'];
$s = [];
ok('A01 a signed-in prayer refusal is kept', FormKeep::keep($s, 'prayer', $post, 1, 42, 1000) === true);
$kept = $s[FormKeep::SESSION_KEY]['prayer']['fields'] ?? [];
ok('A02 only the listed boxes are kept, never a password, token or unlisted box',
    array_keys($kept) === ['subject', 'body', 'visibility', 'isAnonymous'], json_encode(array_keys($kept)) ?: '');
ok('A03 another organisation is refused', FormKeep::take($s, 'prayer', 2, 42, 1001) === null);
ok('A04 and that attempt DELETED it (a refused read still spends it)', isset($s[FormKeep::SESSION_KEY]) === false);

$s = [];
FormKeep::keep($s, 'prayer', $post, 1, 42, 1000);
ok('A05 another account is refused', FormKeep::take($s, 'prayer', 1, 43, 1001) === null);
$s = [];
FormKeep::keep($s, 'prayer', $post, 1, 42, 1000);
ok('A06 after the use-by moment it is refused', FormKeep::take($s, 'prayer', 1, 42, 1000 + FormKeep::USE_BY_SECONDS + 1) === null);
$s = [];
FormKeep::keep($s, 'prayer', $post, 1, 42, 1000);
ok('A07 inside the use-by moment the right person gets every box', FormKeep::take($s, 'prayer', 1, 42, 1000 + FormKeep::USE_BY_SECONDS) === $kept);
ok('A08 and a second read gets nothing: ONCE only', FormKeep::take($s, 'prayer', 1, 42, 1001) === null);

$s = [];
ok('A09 a visitor (account 0) is refused for the prayer form', FormKeep::keep($s, 'prayer', $post, 1, 0, 1000) === false && $s === []);
$sug = ['eventName' => 'Quiz', 'submitterEmail' => 'v@example.invalid', 'submitterName' => 'V'];
ok('A10 a visitor IS kept for the event suggestion form', FormKeep::keep($s, 'suggest-event', $sug, 1, 0, 1000) === true);
ok('A11 and handed back to the visitor only', FormKeep::take($s, 'suggest-event', 1, 7, 1001) === null);
$s = [];
FormKeep::keep($s, 'suggest-event', $sug, 1, 0, 1000);
ok('A12 the visitor gets it back (account 0 matches 0 only where the form allows visitors)',
    (FormKeep::take($s, 'suggest-event', 1, 0, 1001)['submitterEmail'] ?? '') === 'v@example.invalid');
$s = [];
ok('A13 a form not on the list is refused (the anonymous prayer form, care notes, safeguarding)',
    FormKeep::keep($s, 'prayer-anonymous', $post, 1, 42, 1000) === false && FormKeep::keep($s, 'care-note', $post, 1, 42, 1000) === false && $s === []);
FormKeep::keep($s, 'prayer', ['subject' => str_repeat('é', FormKeep::MAX_FIELD_CHARS + 500), 'body' => 'b'], 1, 42, 1000);
ok('A14 an over-long box is cut to the cap in characters',
    mb_strlen((string) (FormKeep::take($s, 'prayer', 1, 42, 1001)['subject'] ?? ''), 'UTF-8') === FormKeep::MAX_FIELD_CHARS);
ok('A15 an array posted where a string belongs is ignored, not an error',
    FormKeep::keep($s, 'prayer', ['subject' => ['x'], 'body' => 'b'], 1, 42, 1000) === true
    && array_keys(FormKeep::take($s, 'prayer', 1, 42, 1001) ?? []) === ['body']);
$s = [];
FormKeep::keep($s, 'prayer', $post, 1, 42, 1000);
FormKeep::forget($s, 'prayer');
ok('A16 forget() leaves nothing', $s === []);
$bad = [];
foreach (FormKeep::FORMS as $form => $def) {
    foreach ($def['fields'] as $field) {
        if (preg_match('/pass|csrf|token|captcha|turnstile|secret|file/i', $field) === 1) {
            $bad[] = $form . '.' . $field;
        }
    }
}
ok('A17 no listed box has a secret-looking name', $bad === [], implode(', ', $bad));
// The task form (Batch 5, #1263 M13) keeps words after a REFUSED save only; it has no browser draft, which D-277 limits to three forms.
ok('A18 the list is exactly the three forms that may keep words after a refusal', array_keys(FormKeep::FORMS) === ['prayer', 'task', 'suggest-event']);

head('A2. The draft key');
$s = [];
ok('A20 nobody signed in: no key', FormKeep::draftKey($s) === '' && $s === []);
$s = ['user_id' => 42];
$k1 = FormKeep::draftKey($s);
ok('A21 a signed-in member gets a 32-byte key, as text', strlen($k1) === 44 && strlen((string) base64_decode($k1, true)) === 32);
ok('A22 the same session gets the same key every page', FormKeep::draftKey($s) === $k1);
$s2 = ['user_id' => 42];
ok('A23 a NEW session (a new sign-in) gets a different key', FormKeep::draftKey($s2) !== $k1);
$s3 = ['user_id' => 42, 'kiosk_user_id' => 42];
ok('A24 a kiosk browser gets NO key even with an account in the session', FormKeep::draftKey($s3) === '' && isset($s3[FormKeep::DRAFT_KEY_SESSION]) === false);
$s4 = ['user_id' => 0];
ok('A25 account 0 gets no key', FormKeep::draftKey($s4) === '');

// =============================================================================
// B. THE SOURCE
// =============================================================================
head('B. What the source says');
$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($webSrc . $sep . '_apps', FilesystemIterator::SKIP_DOTS));
foreach ($it as $path => $info) {
    if ($info->isFile() === true && str_ends_with((string) $path, '.php') === true) {
        $files[] = (string) $path;
    }
}
$withDraft = [];
$namingKeep = [];
foreach ($files as $f) {
    $text = (string) file_get_contents($f);
    $rel  = str_replace($sep, '/', substr($f, strlen($webSrc . $sep . '_apps' . $sep)));
    if (str_contains($text, 'data-portal-draft=') === true) {
        $withDraft[] = $rel;
    }
    if (str_contains($text, 'FormKeep') === true) {
        $namingKeep[] = $rel;
    }
}
sort($withDraft);
sort($namingKeep);
ok('B01 a saved draft is switched on in exactly three pages (D-277)',
    $withDraft === ['announcements/manage.php', 'calendar/manage/index.php', 'prayer-requests/submit.php'], implode(', ', $withDraft));
ok('B02 FormKeep is named only by the prayer, suggestion and task pages',
    $namingKeep === ['calendar/submit-save.php', 'calendar/submit.php', 'prayer-requests/save.php', 'prayer-requests/submit.php', 'tasks/index.php', 'tasks/save.php'], implode(', ', $namingKeep));
$anonymous = [];
foreach (glob($webSrc . $sep . '_apps' . $sep . 'prayer-requests' . $sep . 'anonymous*') ?: [] as $f) {
    $anonymous[] = $f;
    ok('B03 ' . basename($f) . ' (the anonymous prayer form) never names FormKeep or a draft', str_contains((string) file_get_contents($f), 'FormKeep') === false
        && str_contains((string) file_get_contents($f), 'data-portal-draft') === false);
}
ok('B04 the anonymous prayer files exist to be checked', count($anonymous) >= 1);
$header = (string) file_get_contents($webSrc . $sep . '_core' . $sep . 'templates' . $sep . 'header.php');
ok('B05 header.php prints the key tag from FormKeep::draftKey() only',
    str_contains($header, 'name="portal-draft-key" content="<?php echo htmlspecialchars(\\Portal\\Core\\FormKeep::draftKeyNow()') === true);
$draftKeyBody = (string) file_get_contents($webSrc . $sep . '_core' . $sep . 'FormKeep.php');
ok('B06 draftKey() refuses a kiosk session', str_contains($draftKeyBody, "isset(\$session['kiosk_user_id']) === true") === true);
$logout = (string) file_get_contents($webSrc . $sep . '_core' . $sep . 'Auth.php');
ok('B07 the sign-out page erases every draft', str_contains($logout, 'dk.indexOf("portal-draft:") === 0') === true);

// =============================================================================
// C. OVER REAL HTTP
// =============================================================================
head('C. Over real HTTP');
$member = $jars['member'];
$page = req($member, 'GET', '/prayer-requests/submit');
ok('C01 the prayer form opens for a member', $page['status'] === 200, 'HTTP ' . $page['status']);
ok('C02 a member sees a key tag holding a 44-character key',
    preg_match('/<meta name="portal-draft-key" content="([A-Za-z0-9+\/=]{44})">/', $page['body']) === 1);
ok('C03 the prayer form asks for a draft and a warning', preg_match('/data-portal-draft="prayer-[0-9]+"/', $page['body']) === 1
    && str_contains($page['body'], 'data-portal-warn-unsaved') === true);
$page2 = req($member, 'GET', '/prayer-requests/submit');
preg_match('/portal-draft-key" content="([^"]*)"/', $page['body'], $a);
preg_match('/portal-draft-key" content="([^"]*)"/', $page2['body'], $b);
ok('C04 the key is the same on the next page of the same session', ($a[1] ?? 'x') === ($b[1] ?? 'y'));
$anon = req('', 'GET', '/calendar/submit'); // a page that uses header.php (the sign-in page draws its own head)
ok('C05 a visitor\'s page prints the key tag EMPTY (so the script erases drafts)',
    str_contains($anon['body'], '<meta name="portal-draft-key" content="">') === true);

// 🙏 A refused prayer request comes back with its words, once.
$words = 'Pray for <b>"Mum"</b> & the rest';
$tok   = token($page2['body']);
$ref   = req($member, 'POST', '/prayer-requests/save', ['csrf_token' => $tok, 'subject' => $words, 'body' => '', 'visibility' => 'congregation', 'isAnonymous' => '1', 'password' => 'p']);
ok('C10 a missing box sends the form back', $ref['status'] === 302 && str_contains($ref['location'], 'err=required') === true, $ref['status'] . ' ' . $ref['location']);
$back = req($member, 'GET', '/prayer-requests/submit?err=required');
ok('C11 the typed subject comes back, escaped', str_contains($back['body'], 'value="' . htmlspecialchars($words, ENT_QUOTES, 'UTF-8') . '"') === true);
ok('C12 the visibility and the anonymous tick come back',
    preg_match('/id="vis-congregation" value="congregation" checked/', $back['body']) === 1
    && preg_match('/id="isAnonymous" value="1" checked/', $back['body']) === 1);
ok('C13 no word of it is printed unescaped', str_contains($back['body'], '<b>"Mum"</b>') === false);
$again = req($member, 'GET', '/prayer-requests/submit');
ok('C14 and it is gone on the next visit (ONCE)', str_contains($again['body'], 'Mum') === false);

$tok2 = token($again['body']);
$bad  = req($member, 'POST', '/prayer-requests/save', ['csrf_token' => 'not-a-token', 'subject' => 'Kept after token', 'body' => 'Body kept']);
ok('C15 a refused form token sends it back', str_contains($bad['location'], 'err=csrf') === true);
$back2 = req($member, 'GET', '/prayer-requests/submit?err=csrf');
ok('C16 and the words come back', str_contains($back2['body'], 'Kept after token') === true && str_contains($back2['body'], 'Body kept') === true);
$ok = req($member, 'POST', '/prayer-requests/save', ['csrf_token' => token($back2['body']), 'subject' => 'Saved subject', 'body' => 'Saved body', 'visibility' => 'leadership']);
ok('C17 a good post is saved', $ok['status'] === 302 && str_contains($ok['location'], 'err=') === false, $ok['status'] . ' ' . $ok['location']);
$after = req($member, 'GET', '/prayer-requests/submit');
ok('C18 and leaves nothing kept', str_contains($after['body'], 'Saved subject') === false && str_contains($after['body'], 'Kept after token') === false);

// 📅 A refused event suggestion (a member; a visitor needs an anti-robot provider).
$sp  = req($member, 'GET', '/calendar/submit');
ok('C20 the suggestion form opens for a member', $sp['status'] === 200 && str_contains($sp['body'], 'name="eventName"') === true, 'HTTP ' . $sp['status']);
$sr  = req($member, 'POST', '/calendar/submit-save', ['csrf_token' => token($sp['body']), 'eventName' => 'Summer Quiz "Night"', 'startDateTime' => 'not a date', 'locationName' => 'Church Hall', 'description' => 'Bring a pen']);
ok('C21 a bad date sends it back', str_contains($sr['location'], 'err=') === true, $sr['status'] . ' ' . $sr['location']);
$sb  = req($member, 'GET', '/calendar/submit?err=date');
ok('C22 the typed boxes come back', str_contains($sb['body'], 'Summer Quiz &quot;Night&quot;') === true
    && str_contains($sb['body'], 'Church Hall') === true && str_contains($sb['body'], 'Bring a pen') === true);
$sc  = req($member, 'GET', '/calendar/submit');
ok('C23 and are gone on the next visit', str_contains($sc['body'], 'Summer Quiz') === false);

head('Summary');
echo "\n{$pass} passed, {$fail} failed.\n";
cleanup();
if ($state['left'] > 0) {
    echo "FAIL — {$state['left']} row(s) of this test's were left behind.\n";
    exit(1);
}
exit($fail === 0 ? 0 : 1);
