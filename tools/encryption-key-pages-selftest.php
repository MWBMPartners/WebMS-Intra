<?php
/**
 * tools/encryption-key-pages-selftest.php
 *
 * Package: WebMS Intra   Author: MWBM Partners Ltd   Copyright: All Rights Reserved   Version: see web/_core/version.php
 *
 * 🔑 The encryption key page, driven over real HTTP (#582 item 3). The class itself is
 * tested by tools/encryption-key-selftest.php; this test proves the PAGE and its
 * handler: who may open them, the form-token gate, the method gate, the typed
 * phrase, the fresh-sign-in proof, the backup-first rule, and one real change
 * from button to key file. It then PLANTS three faults in a scratch copy of the
 * handler and requires each to be caught.
 *
 * What it cannot show: a real mysqldump-grade backup of a large database, two
 * administrators pressing at once (one worker), or a crash half way.
 * Needs a database named selftest_*, curl and proc_open. Port 8461 by default.
 */
declare(strict_types=1);

const ADMIN     = 929101; // a global administrator, who presses the buttons
const SITEADMIN = 929103; // an administrator of ONE organisation (not global)
const MEMBER    = 929104; // an ordinary member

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
// 🔌 8461: a port no other test in tools/run-all-selftests.sh is given, so
//    that this one can run beside them in the same job. A default that clashes
//    with a neighbour only shows up when somebody tidies the environment block.
$port = ($portRaw === false || $portRaw === '') ? 8461 : (int) $portRaw;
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
                $where = '`' . $column['c'] . '` BETWEEN 929101 AND 929199';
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
        && @file_get_contents($child . DIRECTORY_SEPARATOR . '.keyrot-selftest-owner') === $state['token']) {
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
    if (preg_match('/^X-Keyrot-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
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
    refuse('rows with this test\'s numbers (929101 to 929199) are in the database and could not be removed');
}
$site = (int) (one('SELECT MIN(siteID) AS s FROM tblSites WHERE isActive = 1')['s'] ?? 0);
if ($site <= 0) {
    refuse('the database has no organisation: load web/_sql/full_schema.sql first');
}
$oldPassword = 'Aa1!old-selftestkr-' . bin2hex(random_bytes(4));
$newPassword = 'Aa1!new-selftestkr-' . bin2hex(random_bytes(4));
$oldHash     = password_hash($oldPassword, PASSWORD_DEFAULT);
$address     = static fn (int $id): string => 'selftest-keyrot-' . $id . '@keyrot.invalid';
$signName    = static fn (int $id): string => 'selftest-keyrot-u' . $id;
$people = [
    ADMIN     => ['global' => 1, 'site' => 1],
    SITEADMIN => ['global' => 0, 'site' => 1],
    MEMBER    => ['global' => 0, 'site' => 0],
];
foreach ($people as $id => $who) {
    q('INSERT INTO tblUsers (userID, fullName, emailAddress, phoneNumber, isActive, isAdmin, isRootAdmin) VALUES (?, ?, ?, ?, 1, ?, ?)',
        'isssii', [$id, 'Keyrot Selftest Person ' . $id, $address($id), '01000 000000', max($who['global'], $who['site']), $who['global']]);
    q('INSERT INTO tblUserSites (userID, siteID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES (?, ?, 1, ?, ?)',
        'iiii', [$id, $site, $who['site'], $who['global']]);
}
foreach ([ADMIN, SITEADMIN, MEMBER] as $id) {
    q('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)', 'iss', [$id, $signName($id), $oldHash]);
}

// The scratch copy of web/, with a throwaway connection file and key.
$child = $parent . $sep . 'keyrot-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.keyrot-selftest-owner', $state['token']); // the marker FIRST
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
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\n// Written by tools/encryption-key-pages-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router: imitates web/public_html/.htaccess and marks every answer.
$router = <<<'ROUTER'
<?php
// Written by tools/encryption-key-pages-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Keyrot-Selftest: __TOKEN__');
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




// =============================================================================
// 🧰 Helpers for the checks
// =============================================================================
function attempt(string $identifier, string $password): array
{
    global $child, $sep;
    $file = $child . $sep . 'jar-' . substr(sha1($identifier . $password . microtime()), 0, 10) . '.txt';
    $tok  = token(req($file, 'GET', '/login')['body']);
    $ans  = req($file, 'POST', '/login', ['csrf_token' => $tok, 'username' => $identifier, 'password' => $password]);
    $in   = $ans['status'] === 302 && str_contains($ans['location'], '/login') === false;

    return ['jar' => $in === true ? $file : '', 'status' => $ans['status']];
}

/** The session file of a cookie jar (the server runs with the plain `php` format). */
function sessionFileOf(string $jar): string
{
    global $child, $sep;
    $text = (string) @file_get_contents($jar);
    if (preg_match('/PHPSESSID\s+([A-Za-z0-9,-]+)\s*$/m', $text, $m) !== 1) {
        return '';
    }

    return $child . $sep . 'sessions' . $sep . 'sess_' . $m[1];
}

/** Make the sign-in proof `$seconds` old, or take it away altogether (null). */
function ageProof(string $jar, ?int $seconds): bool
{
    $file = sessionFileOf($jar);
    $raw  = (string) @file_get_contents($file);
    if ($raw === '' || str_contains($raw, 'reauth_proof|') === false) {
        return false;
    }
    if ($seconds === null) {
        $new = preg_replace('/reauth_proof\|a:\d+:\{.*?\}(?=[A-Za-z_]+\||$)/s', '', $raw);
    } else {
        $new = preg_replace('/(reauth_proof\|a:3:\{.*?s:5:"atUtc";i:)\d+;/s', '${1}' . (time() - $seconds) . ';', $raw, 1);
    }
    if ($new === null || $new === $raw) {
        return false;
    }

    return file_put_contents($file, $new) !== false;
}

/** Press a button on the page: one GET for the token, one POST. */
function press(string $jar, array $fields, bool $withToken = true): array
{
    $page = req($jar, 'GET', '/admin/maintenance/encryption-key');
    $tok  = token($page['body']);
    if ($withToken === true) {
        $fields['csrf_token'] = $tok;
    }

    return req($jar, 'POST', '/admin/maintenance/encryption-key/save', $fields);
}

function flashOf(string $jar): string
{
    $body = req($jar, 'GET', '/admin/maintenance/encryption-key')['body'];

    return html_entity_decode(strip_tags($body));
}

$keyFile     = $child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key';
$retiredFile = $child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'retired-keys.json';
$phrase      = 'CHANGE THE ENCRYPTION KEY';
$settingsPw  = 'Aa1!pw-selftestkr-' . bin2hex(random_bytes(4));
$goodHash    = password_hash($settingsPw, PASSWORD_DEFAULT);
q('UPDATE tblLocalAccounts SET passwordHash = ? WHERE userID BETWEEN 929101 AND 929199', 's', [$goodHash]);

// =============================================================================
head('A. Who may open the page and the handler');
$admin = attempt($signName(ADMIN), $settingsPw);
ok('A0 the global administrator can sign in (premise)', $admin['jar'] !== '', 'status ' . $admin['status']);
$site = attempt($signName(SITEADMIN), $settingsPw);
$mem  = attempt($signName(MEMBER), $settingsPw);
$page = req($admin['jar'], 'GET', '/admin/maintenance/encryption-key');
$fp   = substr(hash('sha256', (string) file_get_contents($keyFile)), 0, 16);
ok('A1 a global administrator sees the page (200)', $page['status'] === 200 && str_contains($page['body'], 'Encryption key'), 'status ' . $page['status']);
ok('A2 it shows the fingerprint', str_contains($page['body'], substr($fp, 0, 8)));
ok('A3 it never prints the key text', str_contains($page['body'], (string) file_get_contents($keyFile)) === false);
ok('A4 an administrator of one organisation is refused', in_array(req($site['jar'], 'GET', '/admin/maintenance/encryption-key')['status'], [302, 403, 404], true));
ok('A5 an ordinary member is refused', in_array(req($mem['jar'], 'GET', '/admin/maintenance/encryption-key')['status'], [302, 403, 404], true));
$tokSite = token(req($site['jar'], 'GET', '/dashboard')['body']);
$siteSave = req($site['jar'], 'POST', '/admin/maintenance/encryption-key/save', ['csrf_token' => $tokSite, 'action' => 'start', 'confirm' => $phrase]);
ok('A6 a one-organisation administrator cannot press the button', in_array($siteSave['status'], [302, 403, 404], true) && file_get_contents($keyFile) !== '' && substr(hash('sha256', (string) file_get_contents($keyFile)), 0, 16) === $fp);
ok('A7 the handler refuses a GET (405)', req($admin['jar'], 'GET', '/admin/maintenance/encryption-key/save')['status'] === 405);
ok('A8 a visitor with no sign-in is not shown the page', in_array(req('', 'GET', '/admin/maintenance/encryption-key')['status'], [302, 401, 403, 404], true));

// =============================================================================
head('B. Refusals: nothing changes');
$same = static fn (): bool => substr(hash('sha256', (string) file_get_contents($keyFile)), 0, 16) === $fp && is_file($retiredFile) === false;
press($admin['jar'], ['action' => 'start', 'confirm' => $phrase], false);
ok('B1 no form token: key unchanged', $same() === true);
press($admin['jar'], ['action' => 'start', 'confirm' => 'change the encryption key please']);
ok('B2 wrong phrase: key unchanged', $same() === true);
ageProof($admin['jar'], 600);
press($admin['jar'], ['action' => 'start', 'confirm' => $phrase]);
ok('B3 a sign-in older than five minutes: key unchanged', $same() === true);
$fresh = attempt($signName(ADMIN), $settingsPw);
ageProof($fresh['jar'], null);
press($fresh['jar'], ['action' => 'start', 'confirm' => $phrase]);
ok('B4 no sign-in proof at all: key unchanged', $same() === true);

$fresh = attempt($signName(ADMIN), $settingsPw);
$backups = $child . $sep . 'web' . $sep . '_backups';
$hadBackups = is_dir($backups);
if ($hadBackups === true) { rename($backups, $backups . '.away'); }
file_put_contents($backups, 'a file where the folder should be');
press($fresh['jar'], ['action' => 'start', 'confirm' => $phrase]);
ok('B5 the backup cannot be made: key unchanged (refuse rather than carry on)', $same() === true);
unlink($backups);
if ($hadBackups === true) { rename($backups . '.away', $backups); }

q("INSERT INTO tblRestoreHeldRows (tableName, siteID, userID, rowJson, snapshotName, heldAtUtc) VALUES ('tblSettings', ?, 929199, '{}', 'selftest-keyrot', UTC_TIMESTAMP())", 'i', [$site]);
$fresh = attempt($signName(ADMIN), $settingsPw);
press($fresh['jar'], ['action' => 'start', 'confirm' => $phrase]);
ok('B6 rows waiting from a restore: key unchanged', $same() === true);
q('DELETE FROM tblRestoreHeldRows WHERE userID = 929199');

// =============================================================================
head('C. One real change');
// a sealed value to follow through the change
$sealedBefore = (string) (one("SELECT settingValue FROM tblSettings WHERE isSensitive = 1 AND settingValue <> '' LIMIT 1")['settingValue'] ?? '');
q("INSERT INTO tblGeocodeCache (queryHash, direction, latitude, longitude, provider, addressKind) VALUES (?, 'forward', 1, 1, 'nominatim', 'home')", 's', [hash('sha256', 'selftest-keyrot-home')]);
$fresh = attempt($signName(ADMIN), $settingsPw);
$ans = press($fresh['jar'], ['action' => 'start', 'confirm' => $phrase]);
$nowFp = substr(hash('sha256', (string) file_get_contents($keyFile)), 0, 16);
ok('C1 the handler answers with a redirect back to the page', $ans['status'] === 302, 'status ' . $ans['status'] . ' ' . substr($ans['body'], 0, 200));
ok('C2 the key file now holds a NEW key', $nowFp !== $fp);
$ret = is_file($retiredFile) ? json_decode((string) file_get_contents($retiredFile), true) : null;
ok('C3 the old key is in the retired file', is_array($ret) && ($ret['keys'][0]['fp'] ?? '') === $fp);
ok('C4 the retired file is private (0600)', is_file($retiredFile) && (fileperms($retiredFile) & 0777) === 0600);
ok('C5 no leftover new-key file', is_file($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key.new') === false);
$snaps = glob($backups . $sep . '*') ?: [];
ok('C6 a safety backup was made first', count($snaps) > 0);
$log = q("SELECT activityDescription AS d FROM tblActivityLogs WHERE activityType = 'EncryptionKeyChanged' ORDER BY logID DESC LIMIT 1");
ok('C7 the change is in the activity log', count($log) === 1);
$keyText = (string) file_get_contents($keyFile);
ok('C8 …and the log holds no key text', count($log) === 1 && str_contains($log[0]['d'], $keyText) === false && str_contains($log[0]['d'], trim($keyText)) === false);
ok('C9 the old sign-in still works', attempt($signName(ADMIN), $settingsPw)['jar'] !== '');
$after = req($fresh['jar'], 'GET', '/admin/maintenance/encryption-key');
ok('C10 the proof is used up: pressing again at once is refused', (function () use ($fresh, $phrase, $nowFp, $keyFile): bool {
    press($fresh['jar'], ['action' => 'start', 'confirm' => $phrase]);
    return substr(hash('sha256', (string) file_get_contents($keyFile)), 0, 16) === $nowFp;
})());
ok('C10b the home-position cache was emptied', (int) (one("SELECT COUNT(*) AS n FROM tblGeocodeCache WHERE addressKind = 'home'")['n'] ?? 1) === 0);
ok('C11 the page now lists the retired key by fingerprint only', str_contains($after['body'], substr($fp, 0, 8)) && str_contains($after['body'], $keyText) === false);

// =============================================================================
head('D. Finish and delete');
$fresh = attempt($signName(ADMIN), $settingsPw);
press($fresh['jar'], ['action' => 'finish']);
ok('D1 finish is accepted (the retired file stays)', is_file($retiredFile) === true);
$fresh = attempt($signName(ADMIN), $settingsPw);
press($fresh['jar'], ['action' => 'delete', 'fp' => $fp, 'confirm' => 'DELETE THIS KEY ' . substr($fp, 0, 8)]);
$ret = json_decode((string) file_get_contents($retiredFile), true);
$listed = array_column($ret['keys'] ?? [], 'fp');
$deleted = in_array($fp, $listed, true) === false;
$log = one("SELECT COUNT(*) AS n FROM tblActivityLogs WHERE activityType = 'RetiredKeyDeleted'");
ok('D2 deleting a retired key either happens with a log line or is refused with none', $deleted === (((int) ($log['n'] ?? 0)) > 0));
$fresh = attempt($signName(ADMIN), $settingsPw);
$before = (string) file_get_contents($retiredFile);
press($fresh['jar'], ['action' => 'delete', 'fp' => substr(hash('sha256', 'x'), 0, 16), 'confirm' => 'DELETE THIS KEY 00000000']);
ok('D3 an unknown fingerprint changes nothing', (string) file_get_contents($retiredFile) === $before);

// =============================================================================
head('E. Planted faults in a scratch copy of the handler');
$handler = $child . $sep . 'web' . $sep . '_apps' . $sep . 'admin' . $sep . 'maintenance' . $sep . 'encryption-key-save.php';
$orig    = (string) file_get_contents($handler);
$keyNow  = static fn (): string => substr(hash('sha256', (string) file_get_contents($keyFile)), 0, 16);
// Each plant: the text to break, its replacement, and the move that the REAL handler
// refuses; with the fault planted that move must now WORK, which is what the named
// check above would then report. A plant that changes nothing is itself a failure.
$plants = [
    'E1 form-token gate removed (B1 would fail)' => [
        "if (Auth::verifyCsrf((string) (\$_POST['csrf_token'] ?? '')) === false) {", 'if (false) {',
        static function () use ($signName, $settingsPw, $phrase): array {
            $j = attempt($signName(ADMIN), $settingsPw)['jar'];
            req($j, 'POST', '/admin/maintenance/encryption-key/save', ['action' => 'start', 'confirm' => $phrase]);
            return [];
        },
    ],
    'E2 method gate removed (A7 would fail)' => [
        "if ((\$_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {", 'if (false) {',
        static function () use ($signName, $settingsPw): array {
            $j = attempt($signName(ADMIN), $settingsPw)['jar'];
            return ['get' => req($j, 'GET', '/admin/maintenance/encryption-key/save')['status']];
        },
    ],
    'E3 administrator-only gate AND the class fact forced open (A6 would fail)' => [
        "'isGlobalAdmin'  => App::isRootAdmin() === true,", "'isGlobalAdmin'  => true,",
        static function () use ($signName, $settingsPw, $phrase): array {
            $j = attempt($signName(SITEADMIN), $settingsPw)['jar'];
            $t = token(req($j, 'GET', '/dashboard')['body']);
            req($j, 'POST', '/admin/maintenance/encryption-key/save', ['csrf_token' => $t, 'action' => 'start', 'confirm' => $phrase]);
            return [];
        },
    ],
];
foreach ($plants as $label => [$find, $repl, $move]) {
    $applied = str_contains($orig, $find) === true;
    ok($label . ': the plant was applied', $applied === true);
    if ($applied === false) {
        continue;
    }
    // E3 also needs the page's own gate open, or the one-organisation administrator never reaches the class.
    $text = str_replace($find, $repl, $orig);
    if (str_starts_with($label, 'E3') === true) {
        $text = str_replace("if (App::isAdmin() === false || App::isRootAdmin() === false) {", 'if (false) {', $text);
    }
    file_put_contents($handler, $text);
    $before = $keyNow();
    $out    = $move();
    $broke  = str_starts_with($label, 'E2') === true ? (($out['get'] ?? 405) !== 405) : ($keyNow() !== $before);
    file_put_contents($handler, $orig);
    ok($label . ': with the fault planted the refusal is gone, so the check meant to catch it would go red', $broke === true);
}
ok('E9 the handler is put back byte for byte', (string) file_get_contents($handler) === $orig);

echo "\n";
cleanup();
ok('Z1 the database holds none of this test\'s rows afterwards', $state['left'] === 0, 'left: ' . $state['left']);
echo ($fail === 0 ? "ALL OK — {$pass} passed, 0 failed\n" : "{$fail} FAILED — {$pass} passed\n");
exit($fail === 0 ? 0 : 1);
