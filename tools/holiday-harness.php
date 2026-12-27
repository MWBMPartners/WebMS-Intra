<?php
// Path: tools/holiday-harness.php
/**
 * -----------------------------------------------------------------------------
 * A small shared harness for the public-holiday page tests 🧰 (D-288, packages P3 and P4)
 * -----------------------------------------------------------------------------
 * `tools/holiday-display-selftest.php` and `tools/integrations-os-key-selftest.php`
 * both need the same things: a throwaway database that is NOT a real one, a
 * scratch copy of `web/` with its own connection file and key, a real PHP web
 * server on a spare port, real sign-in through the real sign-in page, and a way
 * to ask for a page and read what came back. This file holds that once.
 *
 * It follows `tools/api-description-access-selftest.php`, which is the pattern
 * this repository uses for "drive the real pages". Nothing here touches the
 * repository's own files: the copy is made new each run and removed at the end.
 *
 * USE: `require __DIR__ . '/holiday-harness.php';` then `hh_boot([...])`, make
 * your own people and rows with `q()`, then `hh_start()`. Everything the test
 * wrote must be removable by `$config['removeWorld']`, which runs at the start,
 * at the end and from a shutdown function.
 *
 * WHAT IT CANNOT DO: Apache. The router imitates `.htaccess`'s address rules
 * only far enough to reach the same files.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

/** @var array<string,mixed> $HH the harness's own state */
$HH = [];

function refuse(string $why): never
{
    echo "REFUSED — {$why}. Nothing more was checked, and this run fails.\n";
    exit(1);
}

/**
 * Check the environment, connect, and remember the settings. `$config`:
 * tag (short word), port (default), removeWorld (callable), settings (key => value to set for the run).
 *
 * @param array<string,mixed> $config
 */
function hh_boot(array $config): void
{
    global $HH, $db, $pass, $fail, $creds;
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
    $parent = realpath(getenv('SELFTEST_WEB_DIR') !== false && getenv('SELFTEST_WEB_DIR') !== '' ? (string) getenv('SELFTEST_WEB_DIR') : sys_get_temp_dir());
    if ($parent === false || is_dir($parent) === false) {
        refuse('the scratch parent folder (SELFTEST_WEB_DIR) does not exist');
    }
    if (str_starts_with($repo . $sep, $parent . $sep) === true || str_starts_with($parent . $sep, $repo . $sep) === true) {
        refuse("the scratch parent folder '{$parent}' and the repository must not contain each other");
    }
    $portRaw = getenv('SELFTEST_WEB_PORT');
    $port    = ($portRaw === false || $portRaw === '') ? (int) $config['port'] : (int) $portRaw;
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
    $HH   = [
        'config' => $config, 'port' => $port, 'parent' => $parent, 'sep' => $sep, 'repo' => $repo, 'proc' => null,
        'child' => '', 'token' => bin2hex(random_bytes(16)), 'saved' => [], 'started' => false, 'cleaned' => false,
        'password' => bin2hex(random_bytes(12)) . 'Aa1!',
    ];
    $child = $parent . $sep . 'hh-' . $config['tag'] . '-' . getmypid() . '-' . bin2hex(random_bytes(8));
    if (file_exists($child) === true || @mkdir($child, 0700) === false) {
        refuse("could not make a NEW scratch folder '{$child}'");
    }
    $HH['child'] = $child;
    file_put_contents($child . $sep . '.hh-owner', $HH['token']);
    register_shutdown_function('hh_cleanup');
    if (hh_portAnswers($port) === true) {
        refuse("something already answers on port {$port}; this test never drives a server it did not start");
    }
    // Settings the run needs, saved so the clean-up can put them back.
    foreach ((array) ($config['settings'] ?? []) as $key => $value) {
        $rows = q('SELECT `settingID`, `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
        if (count($rows) !== 1) {
            refuse("the database must hold exactly one portal-wide row for the setting {$key} (found " . count($rows) . ')');
        }
        $HH['saved'][$key] = $rows[0];
    }
    $HH['started'] = true;
    ($config['removeWorld'])();
    foreach ((array) ($config['settings'] ?? []) as $key => $value) {
        q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ?', 'si', [(string) $value, (int) $HH['saved'][$key]['settingID']]);
    }
}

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

function hh_portAnswers(int $port): bool
{
    $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorText, 0.5);
    if (is_resource($socket) === true) {
        fclose($socket);

        return true;
    }

    return false;
}

function hh_stopServer(): void
{
    global $HH;
    if (is_resource($HH['proc'] ?? null) === false) {
        return;
    }
    proc_terminate($HH['proc']);
    $until = microtime(true) + 5;
    while (proc_get_status($HH['proc'])['running'] === true && microtime(true) < $until) {
        usleep(50000);
    }
    if (proc_get_status($HH['proc'])['running'] === true) {
        proc_terminate($HH['proc'], 9);
    }
    proc_close($HH['proc']);
    $HH['proc'] = null;
}

function hh_cleanup(): void
{
    global $HH;
    if (($HH['cleaned'] ?? true) === true) {
        return;
    }
    $HH['cleaned'] = true;
    hh_stopServer();
    if ($HH['started'] === true) {
        try {
            foreach ($HH['saved'] as $key => $before) {
                q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ?', 'si', [$before['settingValue'], (int) $before['settingID']]);
            }
            ($HH['config']['removeWorld'])();
        } catch (Throwable $e) {
            echo 'FAIL — the clean-up could not put the database back: ' . $e->getMessage() . "\n";
        }
    }
    $child = (string) $HH['child'];
    if ($child !== '' && is_link($child) === false && @file_get_contents($child . DIRECTORY_SEPARATOR . '.hh-owner') === $HH['token']) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
}

/** Make a made-up account: a member of organisation $siteId, with a local sign-in. Returns the sign-in name. */
function hh_person(string $tag, string $who, int $userId, int $siteId, bool $siteAdmin, bool $global): string
{
    global $HH;
    $hash = password_hash($HH['password'], PASSWORD_DEFAULT);
    q('INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`) VALUES (?, ?, ?, 1, ?, ?)', 'issii', [$userId, 'Selftest ' . $tag . ' ' . $who, $who . '.' . $tag . '@selftest.invalid', $global === true ? 1 : 0, $global === true ? 1 : 0]);
    q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$userId, $siteId, $siteAdmin === true ? 1 : 0]);
    $name = 'selftest-' . $tag . '-' . $who;
    q('INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$userId, $name, $hash]);

    return $name;
}

/** Remove made-up accounts in a number range (all their rows the harness made). */
function hh_removePeople(int $from, int $to): void
{
    foreach (['tblActivityLogs', 'tblUserRoles', 'tblUserSites', 'tblLocalAccounts', 'tblUsers'] as $table) {
        q('DELETE FROM `' . $table . '` WHERE `userID` BETWEEN ? AND ?', 'ii', [$from, $to]);
    }
}

/** Copy web/, write the connection file and key, start the server. */
function hh_start(): void
{
    global $HH, $creds;
    $sep      = $HH['sep'];
    $child    = $HH['child'];
    $port     = $HH['port'];
    $webSrc   = $HH['repo'] . $sep . 'web';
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
    file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\n// Written by the holiday harness for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n");
    // 🗝️ A throwaway key. The key test reads it back to prove the stored key is sealed with it.
    $HH['keyFile'] = $child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key';
    file_put_contents($HH['keyFile'], bin2hex(random_bytes(32)));

    $router = <<<'ROUTER'
<?php
// Written by tools/holiday-harness.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Hh-Selftest: __TOKEN__');
// A test that must set a test-only static asks for `prepend` (see hh_start). PHP's own auto_prepend_file is NOT
// applied when the server is started with a router script, so the router includes it itself.
if (is_file(__DIR__ . '/prepend.php') === true) { require_once __DIR__ . '/prepend.php'; }
$root = (string) realpath((string) $_SERVER['DOCUMENT_ROOT']);
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (preg_match('#(^|/)\.(?!well-known)#', $uri) === 1) { http_response_code(403); exit('403'); }
if (preg_match('#\.(php\d?|phtml|phar)$#i', $uri) === 1 && in_array($uri, ['/index.php', '/api-docs/index.php', '/error.php'], true) === false) { http_response_code(404); exit('404'); }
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
    file_put_contents($child . $sep . 'router.php', str_replace('__TOKEN__', $HH['token'], $router));

    $env = getenv();
    unset($env['PHP_CLI_SERVER_WORKERS'], $env['PORTAL_ENV']);
    // 🧪 Optional: PHP run before every page of THIS run's server (for a test that must set a test-only
    //    static, such as the holiday list addresses). `__WEB__` becomes the scratch copy's web folder.
    $prependArgs = [];
    if (is_string($HH['config']['prepend'] ?? null) === true && $HH['config']['prepend'] !== '') {
        $prependFile = $child . $sep . 'prepend.php';
        file_put_contents($prependFile, str_replace('__WEB__', $child . $sep . 'web', (string) $HH['config']['prepend']));
        $prependArgs = [];
    }
    $HH['proc'] = proc_open(
        array_merge([PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions'], $prependArgs, [ '-d', 'error_log=' . $child . $sep . 'php-errors.log', '-d', 'log_errors=1',
            '-d', 'display_errors=1', '-d', 'html_errors=0', '-d', 'opcache.enable=0', '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php']),
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server-output.log', 'a'], 2 => ['file', $child . $sep . 'server-output.log', 'a']],
        $pipes,
        $child,
        $env
    );
    if (is_resource($HH['proc']) === false) {
        refuse('the web server could not be started');
    }
    $deadline = microtime(true) + 10;
    while (hh_portAnswers($port) === false && microtime(true) < $deadline) {
        usleep(100000);
    }
    if (hh_portAnswers($port) === false) {
        refuse('the web server never answered on port ' . $port);
    }
    echo 'server on port ' . $port . ', PHP ' . PHP_VERSION . ', database ' . (string) q('SELECT VERSION() AS v')[0]['v'] . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";
}

/**
 * One real HTTP request, redirects never followed. An answer without this run's header is status -1.
 *
 * @return array{status:int, location:string, body:string, head:string}
 */
function req(string $jar, string $method, string $path, ?array $post = null): array
{
    global $HH;
    $handle = curl_init('http://127.0.0.1:' . $HH['port'] . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60,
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
    if (preg_match('/^X-Hh-Selftest:\s*' . $HH['token'] . '\s*$/mi', $head) !== 1) {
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

/** Sign one made-up account in through the real sign-in page. Returns its cookie jar and whether it worked. */
function hh_signIn(string $signInName): array
{
    global $HH;
    $jar  = $HH['child'] . $HH['sep'] . 'jar-' . $signInName . '-' . bin2hex(random_bytes(3)) . '.txt';
    $form = req($jar, 'GET', '/login');
    $tok  = preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $form['body'], $m) === 1 ? $m[1] : '';
    $in   = req($jar, 'POST', '/login', ['csrf_token' => $tok, 'username' => $signInName, 'password' => $HH['password']]);

    return ['jar' => $jar, 'in' => $in['status'] === 302 && str_contains($in['location'], 'login') === false, 'answer' => $in];
}

/** The form token a signed-in page carries (the first one on it), or ''. */
function hh_token(string $body): string
{
    return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $body, $m) === 1 ? $m[1] : '';
}

/** Print the totals and exit with the right code. */
function hh_finish(): never
{
    global $pass, $fail;
    echo "\n" . $pass . ' passed, ' . $fail . " failed.\n";
    exit($fail === 0 ? 0 : 1);
}

/** The path of a file inside the scratch copy of web/ (never the repository's own). */
function hh_scratchFile(string $relative): string
{
    global $HH;

    return $HH['child'] . $HH['sep'] . 'web' . $HH['sep'] . str_replace('/', $HH['sep'], $relative);
}

/**
 * 🌱 Plant a fault in the SCRATCH copy: replace one exact piece of text. Refuses when the text is not there
 * exactly once, so a plant that matched nothing cannot pass for a plant that was caught. Returns the
 * original bytes for hh_unplant().
 */
function hh_plant(string $relative, string $find, string $replace): string
{
    $file     = hh_scratchFile($relative);
    $original = (string) file_get_contents($file);
    if (substr_count($original, $find) !== 1) {
        refuse("plant in {$relative}: the text to replace appears " . substr_count($original, $find) . ' times, not once');
    }
    file_put_contents($file, str_replace($find, $replace, $original));

    return $original;
}

/** Put a planted file back byte for byte, and prove it. */
function hh_unplant(string $relative, string $original): bool
{
    $file = hh_scratchFile($relative);
    file_put_contents($file, $original);

    return hash_equals(hash('sha256', $original), hash('sha256', (string) file_get_contents($file)));
}
