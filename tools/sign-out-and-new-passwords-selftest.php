<?php
// Path: tools/sign-out-and-new-passwords-selftest.php
/**
 * -----------------------------------------------------------------------------
 * "Sign everybody out" and "Make everybody choose a new password" — self-test 🚪🔁 (#582 items 1 and 2)
 * -----------------------------------------------------------------------------
 * WHAT IT PROVES, over real HTTP against a scratch copy of web/ (the harness is
 * the one tools/admin-password-selftest.php uses):
 *
 *   A. The made-up world is as the checks need it: two global administrators,
 *      one administrator of a single organisation, ordinary members with a
 *      password, one of them with a passkey as well, a passkey-only person, a
 *      Microsoft-only person, and a person whose password is the EMPTY-STRING
 *      "unusable" marker (#728).
 *   B. Sign everybody out: only a global administrator may; a wrong or
 *      differently-capitalised phrase, a bad form token or an administrator of
 *      one organisation changes nothing; the right phrase moves every
 *      account's sign-in number, ends every browser (the administrator's too),
 *      redirects to the sign-in page, and leaves an activity line holding fixed
 *      words and no name or address.
 *   C. Choose a new password: the same guards; then the right phrase marks every
 *      sign-in row that has a password EXCEPT the pressing administrator's, never
 *      marks the empty-string row, never changes any hash; the old password no
 *      longer signs a marked person in (and says why); a wrong password still
 *      gets the ordinary refusal (the new-password message is only for somebody
 *      who typed the RIGHT password); the exempt administrator still signs in;
 *      a passkey stays; the real reset-link flow clears the mark and the new
 *      password signs in; "also sign everybody out" really does.
 *   D. PLANTS. Each guard is removed from the SCRATCH copy, one at a time, and the
 *      check that guards it must go red; the file is then put back and proved
 *      identical. (A guard that nothing notices missing is not a guard.)
 *
 * WHAT IT CANNOT PROVE: no browser, so no script; one worker, so two
 * administrators pressing at once is untested; it uses PHP's built-in server, not
 * Apache; nobody checks that e-mail is really delivered for a reset link (the
 * link is inserted into the table as the portal itself would store it).
 *
 * WHAT IT CHANGES, AND PUTS BACK: made-up people numbered 928001 to 928999,
 * removed at the start and at the end; one scratch folder of its own. It never
 * prints a password or a hash.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… SELFTEST_DB_PASS=… \
 *             SELFTEST_WEB_DIR=/a/quiet/folder php tools/sign-out-and-new-passwords-selftest.php
 *         SELFTEST_WEB_PORT (default 8471). Exit 0 only when every check ran and passed.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/582
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

/** How many checks a full run makes. A different number means a block was skipped or ran twice. */
const EXPECTED = 46;

const ADMIN     = 928001; // a global administrator, who presses the buttons
const ADMIN2    = 928002; // another global administrator
const SITEADMIN = 928003; // an administrator of ONE organisation (not global)
const MEMBER    = 928004; // an ordinary member with a password
const MEMBER2   = 928005; // a member with a password AND a passkey
const KEYONLY   = 928006; // a passkey and no password row
const MSONLY    = 928007; // a linked Microsoft account and no password row
const EMPTIED   = 928008; // a password row holding the EMPTY-STRING unusable marker

function refuse(string $why): never
{
    echo "REFUSED — {$why}. Nothing more was checked, and this run fails.\n";
    exit(1);
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes rows");
}
foreach (['curl_init', 'proc_open', 'mb_strlen'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this PHP has no {$needed}()");
    }
}
$sep     = DIRECTORY_SEPARATOR;
$repo    = (string) realpath(dirname(__DIR__));
$webSrc  = $repo . $sep . 'web';
$parentRaw = getenv('SELFTEST_WEB_DIR');
$parent    = realpath(($parentRaw === false || $parentRaw === '') ? sys_get_temp_dir() : (string) $parentRaw);
if ($parent === false || is_dir($parent) === false) {
    refuse('the scratch parent folder (SELFTEST_WEB_DIR) does not exist');
}
if (str_starts_with($repo . $sep, $parent . $sep) === true || str_starts_with($parent . $sep, $repo . $sep) === true) {
    refuse("the scratch parent folder '{$parent}' and the repository must not contain each other; choose another with SELFTEST_WEB_DIR");
}
$portRaw = getenv('SELFTEST_WEB_PORT');
// 🔌 8471: a port no other test in tools/run-all-selftests.sh is given, so
//    that this one can run beside them in the same job. A default that clashes
//    with a neighbour only shows up when somebody tidies the environment block.
$port = ($portRaw === false || $portRaw === '') ? 8471 : (int) $portRaw;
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

// =============================================================================
// 🧹 The world: made, and taken away again
// =============================================================================

/** Every table this test inserts into, with the column its numbers go in. */
const WORLD = [
    ['tblWebAuthnCredentials', 'userID'], ['tblLinkedAccounts', 'userID'],
    ['tblLocalAccounts', 'userID'], ['tblUserSites', 'userID'], ['tblUsers', 'userID'],
];

/**
 * Remove every row with one of this test's numbers, and every row the PORTAL
 * wrote about its people. Returns how many such rows are LEFT, which must be
 * none.
 *
 * The second half matters: signing in and opening pages makes the portal write
 * rows of its own that point at the person (the activity log, for one), and
 * the database then refuses to remove the person. So, as
 * `tools/page-scripts-selftest.php` does, the database is asked for every
 * column that points at a person, and each is cleared of this test's numbers.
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
    foreach (WORLD as [$table, $column]) {
        $columns[] = ['t' => $table, 'c' => $column];
    }
    $left = 0;
    q('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach ([1, 2] as $round) {
            foreach ($columns as $column) {
                $where = '`' . $column['c'] . '` BETWEEN 928001 AND 928999';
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
    // The server, by the process proc_open() gave — never by a name.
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
        && @file_get_contents($child . DIRECTORY_SEPARATOR . '.signout-selftest-owner') === $state['token']) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
}
register_shutdown_function('cleanup');

/**
 * One real HTTP request to the server this run started. Redirects are never
 * followed, because the answer this test reads is the redirect. An answer
 * without this run's header came from somewhere else and is returned as
 * status -1, which no check expects.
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
    if (preg_match('/^X-Signout-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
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


$state['started'] = true;
if (removeWorld() > 0) {
    refuse('rows with this test\'s numbers (928001 to 928999) are in the database and could not be removed');
}
$site = (int) (one('SELECT MIN(siteID) AS s FROM tblSites WHERE isActive = 1')['s'] ?? 0);
if ($site <= 0) {
    refuse('the database has no organisation: load web/_sql/full_schema.sql first');
}
$oldPassword = 'Aa1!old-selftest582-' . bin2hex(random_bytes(4));
$newPassword = 'Aa1!new-selftest582-' . bin2hex(random_bytes(4));
$oldHash     = password_hash($oldPassword, PASSWORD_DEFAULT);
$address     = static fn (int $id): string => 'selftest-582-' . $id . '@sign-out.invalid';
$signName    = static fn (int $id): string => 'selftest-582-u' . $id;
$people = [
    ADMIN     => ['global' => 1, 'site' => 1],
    ADMIN2    => ['global' => 1, 'site' => 1],
    SITEADMIN => ['global' => 0, 'site' => 1],
    MEMBER    => ['global' => 0, 'site' => 0],
    MEMBER2   => ['global' => 0, 'site' => 0],
    KEYONLY   => ['global' => 0, 'site' => 0],
    MSONLY    => ['global' => 0, 'site' => 0],
    EMPTIED   => ['global' => 0, 'site' => 0],
];
foreach ($people as $id => $who) {
    q('INSERT INTO tblUsers (userID, fullName, emailAddress, phoneNumber, isActive, isAdmin, isRootAdmin) VALUES (?, ?, ?, ?, 1, ?, ?)',
        'isssii', [$id, 'Signout Selftest Person ' . $id, $address($id), '01000 000000', max($who['global'], $who['site']), $who['global']]);
    q('INSERT INTO tblUserSites (userID, siteID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES (?, ?, 1, ?, ?)',
        'iiii', [$id, $site, $who['site'], $who['global']]);
}
foreach ([ADMIN, ADMIN2, SITEADMIN, MEMBER, MEMBER2] as $id) {
    q('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)', 'iss', [$id, $signName($id), $oldHash]);
}
q('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, \'\', 1)', 'is', [EMPTIED, $signName(EMPTIED)]);
foreach ([MEMBER2, KEYONLY] as $id) {
    q('INSERT INTO tblWebAuthnCredentials (userID, credentialID, publicKey, friendlyName) VALUES (?, ?, ?, \'Selftest key\')',
        'iss', [$id, bin2hex(random_bytes(16)), bin2hex(random_bytes(32))]);
}
q('INSERT INTO tblLinkedAccounts (userID, provider, providerSub, providerEmail) VALUES (?, \'ms365\', ?, ?)',
    'iss', [MSONLY, 'selftest-582-subject-' . bin2hex(random_bytes(6)), $address(MSONLY)]);

// The scratch copy of web/, with a throwaway connection file and key.
$child = $parent . $sep . 'signout-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.signout-selftest-owner', $state['token']); // the marker FIRST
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
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\n// Written by tools/sign-out-and-new-passwords-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router: imitates web/public_html/.htaccess and marks every answer.
$router = <<<'ROUTER'
<?php
// Written by tools/sign-out-and-new-passwords-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Signout-Selftest: __TOKEN__');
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
// nothing can outlive it. No stored copies of compiled pages: part E changes a
// file and must be served the changed one.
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


/** The copy of the pages and the core the plants are written into. */
$scratchAuth  = $child . $sep . 'web' . $sep . '_core' . $sep . 'Auth.php';
$scratchOut   = $child . $sep . 'web' . $sep . '_apps' . $sep . 'admin' . $sep . 'maintenance' . $sep . 'sign-everyone-out.php';
$scratchForce = $child . $sep . 'web' . $sep . '_apps' . $sep . 'admin' . $sep . 'maintenance' . $sep . 'force-new-passwords.php';

echo "\nSign everybody out and make everybody choose a new password — self-test (#582)\n";
echo 'server process ' . (int) proc_get_status($state['proc'])['pid'] . ', port ' . $port . ', PHP ' . PHP_VERSION
    . ', database ' . (string) one('SELECT VERSION() AS v')['v'] . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";
/**
 * Sign one of this test's people in through the real sign-in page, under the
 * name or address given. Answers their cookie jar, or '' when the portal would
 * not let them in — which several checks here want to know.
 */
function trySignIn(string $identifier, string $password): string
{
    global $child, $sep;
    $file   = $child . $sep . 'jar-' . substr(sha1($identifier . $password), 0, 10) . '.txt';
    @unlink($file);
    $tok    = token(req($file, 'GET', '/login')['body']);
    $answer = req($file, 'POST', '/login', ['csrf_token' => $tok, 'username' => $identifier, 'password' => $password]);
    if ($answer['status'] !== 302 || str_contains($answer['location'], '/login') === true) {
        return '';
    }

    return $file;
}


/** One sign-in try through the real page: the jar ('' when refused), the page's words and the status. */
function attempt(string $identifier, string $password): array
{
    global $child, $sep;
    $file = $child . $sep . 'jar-' . substr(sha1($identifier . $password . microtime()), 0, 10) . '.txt';
    $tok  = token(req($file, 'GET', '/login')['body']);
    $ans  = req($file, 'POST', '/login', ['csrf_token' => $tok, 'username' => $identifier, 'password' => $password]);
    $in   = $ans['status'] === 302 && str_contains($ans['location'], '/login') === false;

    return ['jar' => $in === true ? $file : '', 'body' => $ans['body'], 'status' => $ans['status']];
}

/** Is this browser signed in? The sign-in page sends a signed-in browser away. */
function signedIn(string $jar): bool
{
    return $jar !== '' && req($jar, 'GET', '/login')['status'] === 302;
}

/** @return array<int,int> every made-up account's sign-in number */
function versions(): array
{
    $out = [];
    foreach (q('SELECT userID, signInVersion FROM tblUsers WHERE userID BETWEEN 928001 AND 928999') as $r) {
        $out[(int) $r['userID']] = (int) $r['signInVersion'];
    }

    return $out;
}

/** The "must choose a new password" moment on an account's row, or null. */
function mark(int $userId): ?string
{
    $r = one('SELECT mustChangePasswordAt AS m FROM tblLocalAccounts WHERE userID = ? LIMIT 1', 'i', [$userId]);

    return $r === null || $r['m'] === null ? null : (string) $r['m'];
}

function markedCount(): int
{
    return (int) (one('SELECT COUNT(*) AS n FROM tblLocalAccounts WHERE userID BETWEEN 928001 AND 928999 AND mustChangePasswordAt IS NOT NULL')['n'] ?? 0);
}

/** @return array<int,string> each made-up account's stored hash (never printed) */
function hashes(): array
{
    $out = [];
    foreach (q('SELECT userID, passwordHash FROM tblLocalAccounts WHERE userID BETWEEN 928001 AND 928999') as $r) {
        $out[(int) $r['userID']] = (string) $r['passwordHash'];
    }

    return $out;
}

/** Put the world's passwords and marks back as they started (the test's own SQL, not the portal's). */
function resetWorld(): void
{
    global $oldHash;
    q('UPDATE tblLocalAccounts SET mustChangePasswordAt = NULL, passwordHash = ? WHERE userID BETWEEN 928001 AND 928999 AND passwordHash <> \'\'', 's', [$oldHash]);
    q('UPDATE tblLocalAccounts SET mustChangePasswordAt = NULL WHERE userID BETWEEN 928001 AND 928999');
}

/**
 * Press a button on one of the two pages as one person: a fresh sign-in, a fresh form token,
 * the fields given. $tokenOk false sends a made-up token.
 *
 * @param array<string,string> $fields
 * @return array{status:int, location:string, body:string, jar:string}
 */
function press(int $as, string $page, array $fields, bool $tokenOk = true): array
{
    global $oldPassword, $signName;
    $in = attempt($signName($as), $oldPassword);
    if ($in['jar'] === '') {
        return ['status' => -3, 'location' => '', 'body' => 'could not sign in as ' . $as, 'jar' => ''];
    }
    $get = req($in['jar'], 'GET', $page);
    $tok = $tokenOk === true ? token($get['body']) : str_repeat('a', 64);
    $ans = req($in['jar'], 'POST', $page, ['csrf_token' => $tok] + $fields);

    return $ans + ['jar' => $in['jar']];
}

const OUT_PAGE   = '/admin/maintenance/sign-everyone-out';
const FORCE_PAGE = '/admin/maintenance/force-new-passwords';
const OUT_WORDS  = 'SIGN EVERYONE OUT';
const FORCE_WORDS = 'MAKE EVERYONE CHOOSE A NEW PASSWORD';

// =============================================================================
// A. THE WORLD
// =============================================================================
head('A. The made-up world');
ok('A01 eight people: five with a password row, one with the EMPTY-STRING marker, one passkey-only, one Microsoft-only',
    (int) one('SELECT COUNT(*) AS n FROM tblLocalAccounts WHERE userID BETWEEN 928001 AND 928999 AND passwordHash <> \'\'')['n'] === 5
    && (int) one('SELECT COUNT(*) AS n FROM tblLocalAccounts WHERE userID BETWEEN 928001 AND 928999 AND passwordHash = \'\'')['n'] === 1
    && signInRowsOf(KEYONLY) === 0 && signInRowsOf(MSONLY) === 0);
function signInRowsOf(int $id): int
{
    return (int) (one('SELECT COUNT(*) AS n FROM tblLocalAccounts WHERE userID = ?', 'i', [$id])['n'] ?? 0);
}
ok('A02 the column the pages rely on exists and starts empty for everybody', markedCount() === 0);
$pageAsAdmin = attempt($signName(ADMIN), $oldPassword);
ok('A03 the made-up global administrator signs in, and both pages open for them',
    $pageAsAdmin['jar'] !== '' && req($pageAsAdmin['jar'], 'GET', OUT_PAGE)['status'] === 200 && req($pageAsAdmin['jar'], 'GET', FORCE_PAGE)['status'] === 200,
    'HTTP ' . $pageAsAdmin['status']);
$memberTry = attempt($signName(MEMBER), $oldPassword);
ok('A04 an ordinary member signs in, and both pages refuse them with 403',
    $memberTry['jar'] !== '' && req($memberTry['jar'], 'GET', OUT_PAGE)['status'] === 403 && req($memberTry['jar'], 'GET', FORCE_PAGE)['status'] === 403);
$siteTry = attempt($signName(SITEADMIN), $oldPassword);
ok('A05 an administrator of ONE organisation signs in and both pages refuse them with 403 too (global administrators only)',
    $siteTry['jar'] !== '' && req($siteTry['jar'], 'GET', OUT_PAGE)['status'] === 403 && req($siteTry['jar'], 'GET', FORCE_PAGE)['status'] === 403);

// =============================================================================
// B. SIGN EVERYBODY OUT
// =============================================================================
/** Scenario: each guard of the page; true when the guard HELD (nothing changed). */
function outPhraseHolds(): bool
{
    $before = versions();
    $a = press(ADMIN, OUT_PAGE, ['confirm' => 'sign everyone out']);
    $b = press(ADMIN, OUT_PAGE, ['confirm' => '']);

    return $a['status'] === 200 && $b['status'] === 200 && versions() === $before;
}
function outRootHolds(): bool
{
    $before = versions();
    $a = press(SITEADMIN, OUT_PAGE, ['confirm' => OUT_WORDS]);

    return $a['status'] === 403 && versions() === $before;
}
function outTokenHolds(): bool
{
    $before = versions();
    $a = press(ADMIN, OUT_PAGE, ['confirm' => OUT_WORDS], false);

    return $a['status'] === 200 && versions() === $before;
}
head('B. Sign everybody out');
ok('B01 a wrong, wrong-capitals or empty phrase signs nobody out', outPhraseHolds() === true);
ok('B02 an administrator of one organisation cannot press it, even with the right phrase', outRootHolds() === true);
ok('B03 a bad form token signs nobody out, even with the right phrase', outTokenHolds() === true);

$adminIn  = attempt($signName(ADMIN), $oldPassword)['jar'];
$memberIn = attempt($signName(MEMBER2), $oldPassword)['jar'];
q("INSERT INTO tblTrustedDevices (userID, tokenHash, expiresAt) VALUES (?, ?, '2099-01-01 00:00:00')", 'is', [MEMBER, str_repeat('b', 64)]);
$beforeVersions = versions();
$tokOut   = token(req($adminIn, 'GET', OUT_PAGE)['body']);
$done     = req($adminIn, 'POST', OUT_PAGE, ['csrf_token' => $tokOut, 'confirm' => OUT_WORDS]);
$afterVersions = versions();
$moved = true;
foreach ($beforeVersions as $id => $v) {
    $moved = $moved && ($afterVersions[$id] ?? $v) !== $v;
}
ok('B04 the right phrase redirects to the sign-in page', $done['status'] === 302 && str_contains($done['location'], '/login') === true, $done['status'] . ' ' . $done['location']);
ok('B05 every made-up account\'s sign-in number moved, including ones with no password row', $moved === true && count($afterVersions) === 8);
ok('B06 the administrator\'s own browser and another person\'s browser are both signed out', signedIn($adminIn) === false && signedIn($memberIn) === false);
ok('B09 and remembered devices are cancelled too, so the two-step code is asked again (#1269)',
    (int) (one('SELECT COUNT(*) AS n FROM tblTrustedDevices WHERE userID = ? AND revokedAt IS NULL', 'i', [MEMBER])['n'] ?? -1) === 0);
ok('B07 people simply sign in again afterwards', attempt($signName(MEMBER2), $oldPassword)['jar'] !== '');
$line = one("SELECT activityDescription AS d FROM tblActivityLogs WHERE activityType = 'SignEveryoneOut' ORDER BY logID DESC LIMIT 1");
$leak = false;
foreach ([ADMIN, MEMBER, MEMBER2] as $id) {
    $leak = $leak || ($line !== null && (str_contains((string) $line['d'], $address($id)) || str_contains((string) $line['d'], $signName($id)) || str_contains((string) $line['d'], 'Signout Selftest')));
}
ok('B08 an activity line was written, in fixed words with no name, sign-in name or address', $line !== null && $leak === false, (string) ($line['d'] ?? 'none'));

// =============================================================================
// C. MAKE EVERYBODY CHOOSE A NEW PASSWORD
// =============================================================================
head('C. Make everybody choose a new password');
resetWorld();
$beforeVersionsC = versions();
$a = press(ADMIN, FORCE_PAGE, ['confirm' => 'make everyone choose a new password']);
$b = press(ADMIN, FORCE_PAGE, ['confirm' => '']);
ok('C01 a wrong, wrong-capitals or empty phrase marks nobody', markedCount() === 0 && $a['status'] === 200 && $b['status'] === 200);
$c = press(SITEADMIN, FORCE_PAGE, ['confirm' => FORCE_WORDS]);
ok('C02 an administrator of one organisation cannot press it', $c['status'] === 403 && markedCount() === 0);
$d = press(ADMIN, FORCE_PAGE, ['confirm' => FORCE_WORDS], false);
ok('C03 a bad form token marks nobody', $d['status'] === 200 && markedCount() === 0);

/**
 * Run the real press once from a clean world and report, as booleans, the facts the guards in
 * part D stand for. In a correct portal every value is true.
 *
 * @return array<string,bool>
 */
function forceRun(): array
{
    global $oldPassword, $newPassword, $signName, $address, $child, $sep;
    resetWorld();
    $beforeHashes = hashes();
    $r = press(ADMIN, FORCE_PAGE, ['confirm' => FORCE_WORDS]);
    $facts = [];
    $facts['pressed']          = $r['status'] === 200 && str_contains($r['body'], '4 account(s) will now be asked') === true;
    $facts['othersMarked']     = mark(ADMIN2) !== null && mark(SITEADMIN) !== null && mark(MEMBER) !== null && mark(MEMBER2) !== null;
    $facts['adminNotMarked']   = mark(ADMIN) === null;
    $facts['emptiedUntouched'] = mark(EMPTIED) === null && (hashes()[EMPTIED] ?? 'x') === '';
    $facts['noHashChanged']    = hashes() === $beforeHashes;
    $facts['noRowForOthers']   = signInRowsOf(KEYONLY) === 0 && signInRowsOf(MSONLY) === 0;
    $blocked = attempt($signName(MEMBER), $oldPassword);
    $facts['oldPasswordBlocked'] = $blocked['jar'] === '' && str_contains($blocked['body'], 'choose a new one') === true;
    $facts['adminStillSignsIn']  = attempt($signName(ADMIN), $oldPassword)['jar'] !== '';
    $both = attempt($signName(MEMBER2), $oldPassword);
    $facts['passkeyKept'] = $both['jar'] === '' && (int) one('SELECT COUNT(*) AS n FROM tblWebAuthnCredentials WHERE userID = ?', 'i', [MEMBER2])['n'] === 1;
    // The real reset-link flow: the link as the portal stores it, then the real form.
    $token = bin2hex(random_bytes(32));
    q('INSERT INTO tblPasswordResets (userID, tokenHash, expiresAt) VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL 30 MINUTE)',
        'is', [MEMBER, hash('sha256', 'reset-link-utc:' . $token)]);
    $jar  = $child . $sep . 'reset-jar-' . bin2hex(random_bytes(4)) . '.txt';
    $page = req($jar, 'GET', '/reset-password?token=' . $token);
    req($jar, 'POST', '/reset-password/save', ['csrf_token' => token($page['body']), 'token' => $token, 'password' => $newPassword, 'password_confirm' => $newPassword]);
    $facts['resetClearsMark'] = mark(MEMBER) === null;
    $facts['newPasswordSignsIn'] = attempt($signName(MEMBER), $newPassword)['jar'] !== '';
    $facts['otherStillMarked']   = mark(MEMBER2) !== null;

    return $facts;
}
$facts = forceRun();
foreach ([
    'pressed'            => 'C04 the right phrase answers with the count of accounts newly asked (4: the other administrator, the one-organisation administrator and two members)',
    'othersMarked'       => 'C05 every other account with a password is marked',
    'adminNotMarked'     => 'C06 the pressing administrator\'s own row is NOT marked (no self lock-out)',
    'emptiedUntouched'   => 'C07 the EMPTY-STRING marker row is neither marked nor changed (#728)',
    'noHashChanged'      => 'C08 no password hash was changed by it',
    'noRowForOthers'     => 'C09 passkey-only and Microsoft-only people have no row to mark, and none was made',
    'oldPasswordBlocked' => 'C10 a marked person typing their RIGHT old password is not signed in and is told to choose a new one',
    'adminStillSignsIn'  => 'C11 the exempt administrator still signs in with their old password',
    'passkeyKept'        => 'C12 a person with a password AND a passkey is blocked on the password and keeps the passkey',
    'resetClearsMark'    => 'C13 the real reset-link flow clears that person\'s mark',
    'newPasswordSignsIn' => 'C14 and the new password signs them in',
    'otherStillMarked'   => 'C15 clearing one person\'s mark leaves everybody else\'s',
] as $key => $label) {
    ok($label, $facts[$key] === true);
}
$wrong = attempt($signName(MEMBER2), 'Wrong-password-1!');
ok('C16 a WRONG password for a marked person gets the ordinary refusal and NOT the new-password message (a stranger learns nothing)',
    $wrong['jar'] === '' && str_contains($wrong['body'], 'choose a new one') === false && str_contains($wrong['body'], 'not right') === true);
$firstMoment = mark(MEMBER2);
sleep(1);
q('UPDATE tblLocalAccounts SET mustChangePasswordAt = NULL WHERE userID = ?', 'i', [ADMIN2]);
$again = press(ADMIN, FORCE_PAGE, ['confirm' => FORCE_WORDS]);
ok('C17 pressing again keeps the original moment of accounts already marked, and re-marks only the two that had none (one cleared by hand, one who chose a new password)',
    mark(MEMBER2) === $firstMoment && mark(ADMIN2) !== null && mark(MEMBER) !== null && str_contains($again['body'], '2 account(s) will now be asked') === true);
resetWorld();
$aliveJar = attempt($signName(MEMBER), $oldPassword)['jar'];
$withOut  = press(ADMIN, FORCE_PAGE, ['confirm' => FORCE_WORDS, 'alsoSignOut' => '1']);
ok('C18 with "also sign everybody out" ticked, the administrator is sent to the sign-in page and an existing session is ended',
    $withOut['status'] === 302 && str_contains($withOut['location'], '/login') === true && signedIn($aliveJar) === false && signedIn($withOut['jar']) === false);
$memberOnlyJar = (function () use ($signName, $oldPassword): string {
    resetWorld();
    return attempt($signName(MEMBER), $oldPassword)['jar'];
})();
press(ADMIN, FORCE_PAGE, ['confirm' => FORCE_WORDS]);
ok('C19 WITHOUT that tick, somebody already signed in stays signed in', signedIn($memberOnlyJar) === true);
$logLine = one("SELECT activityDescription AS d FROM tblActivityLogs WHERE activityType = 'NewPasswordsRequired' ORDER BY logID DESC LIMIT 1");
ok('C20 an activity line with a number and no name or address was written',
    $logLine !== null && str_contains((string) $logLine['d'], '@') === false && str_contains((string) $logLine['d'], 'Signout Selftest') === false
    && preg_match('/newly asked: \d+/', (string) $logLine['d']) === 1, (string) ($logLine['d'] ?? 'none'));

// =============================================================================
// D. PLANTS — remove each guard from the scratch copy; its check must go red
// =============================================================================
head('D. Each guard removed in turn must be noticed');
/** Edit one scratch file for the duration of $scenario, then put it back and prove it identical. */
function plant(string $file, string $find, string $replace, callable $scenario): mixed
{
    $was = (string) file_get_contents($file);
    if (substr_count($was, $find) !== 1) {
        return 'PLANT TEXT NOT FOUND EXACTLY ONCE: ' . $find;
    }
    file_put_contents($file, str_replace($find, $replace, $was));
    sleep(1);
    try {
        $result = $scenario();
    } finally {
        file_put_contents($file, $was);
    }
    sleep(1);
    if ((string) file_get_contents($file) !== $was) {
        return 'FILE NOT PUT BACK';
    }

    return $result;
}
$planted = [
    ['D01 phrase check removed from Sign everybody out is caught', $scratchOut, 'hash_equals($signOutPhrase, $typed) === false', 'false', fn () => outPhraseHolds()],
    ['D02 global-administrator gate removed from Sign everybody out is caught', $scratchOut, ' || App::isRootAdmin() === false', '', fn () => outRootHolds()],
    ['D03 form-token check removed from Sign everybody out is caught', $scratchOut, '$tokenOk === false', 'false', fn () => outTokenHolds()],
    ['D04 phrase check removed from Choose a new password is caught', $scratchForce, 'hash_equals($forcePhrase, $typed) === false', 'false',
        function () { resetWorld(); press(ADMIN, FORCE_PAGE, ['confirm' => 'nope']); return markedCount() === 0; }],
    ['D05 global-administrator gate removed from Choose a new password is caught', $scratchForce, ' || App::isRootAdmin() === false', '',
        function () { resetWorld(); $r = press(SITEADMIN, FORCE_PAGE, ['confirm' => FORCE_WORDS]); return $r['status'] === 403 && markedCount() === 0; }],
    ['D06 form-token check removed from Choose a new password is caught', $scratchForce, '$tokenOk === false', 'false',
        function () { resetWorld(); press(ADMIN, FORCE_PAGE, ['confirm' => FORCE_WORDS], false); return markedCount() === 0; }],
    ['D07 "leave the pressing administrator alone" removed is caught', $scratchAuth, 'AND `userID` <> ?\'', 'AND ? IS NOT NULL\'', fn () => forceRun()['adminNotMarked']],
    ['D08 "never mark the empty-string row" removed is caught', $scratchAuth, '`passwordHash` <> \\\'\\\' AND `mustChangePasswordAt` IS NULL', '`mustChangePasswordAt` IS NULL', fn () => forceRun()['emptiedUntouched']],
    ['D09 the sign-in check for the mark removed is caught', $scratchAuth, 'self::mustChooseNewPassword($mysqli, (int) $row[\'localID\']) === true', 'false', fn () => forceRun()['oldPasswordBlocked']],
    ['D10 clearing the mark when a password is stored removed is caught', $scratchAuth, 'self::clearMustChoosePassword($db, $existing);', '', fn () => forceRun()['resetClearsMark']],
];
foreach ($planted as [$label, $file, $find, $replace, $scenario]) {
    $held = plant((string) $file, (string) $find, (string) $replace, $scenario);
    ok($label, $held === false, is_string($held) === true ? $held : 'the guard was removed and NOTHING noticed');
}
resetWorld();
ok('D11 after all the plants, the clean run is clean again', array_sum(array_map('intval', forceRun())) === count(forceRun()) || in_array(false, forceRun(), true) === false);

// =============================================================================
// 🧾 The count, the clean-up, and the verdict
// =============================================================================
cleanup();
ok('Z01 the clean-up left none of this test\'s rows behind', $state['left'] === 0, (string) $state['left'] . ' row(s) left');
$ran = $pass + $fail;
if ($ran !== EXPECTED) {
    echo "\nFAIL — " . $ran . ' checks ran, and ' . EXPECTED . " were expected. A block was skipped or ran twice.\n";
    $fail++;
}
$ran = $pass + $fail;
echo "\n" . $pass . ' passed, ' . $fail . ' failed, of ' . $ran . " checks.\n";
exit($fail === 0 ? 0 : 1);
