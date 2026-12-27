<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/attendance-record-browser-selftest.php
 *
 * The PHP half of the attendance record page's real-browser test (B-6; D-295).
 * It builds a made-up organisation with a service that has classes (one counted
 * by who), a plain service and an "Other" one, signs an administrator in over
 * real HTTP, saves the HTML the REAL record page sends, and then runs
 * tools/attendance-record-browser-selftest.mjs on that saved page, so the
 * markup and script that browser drives are the page's own and not a copy.
 *
 * WHAT IT CANNOT DO: the browser half serves the saved page from a plain file
 * server, so the portal's own menu scripts are not loaded; it judges only this
 * form. Needs node, and Chrome or Edge (CHROME_PATH). It REFUSES rather than
 * skipping when something is missing.
 *
 * Usage: SELFTEST_DB_NAME=selftest_attrecbrowser SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        CHROME_PATH=/usr/bin/google-chrome CHROME_NO_SANDBOX=1 php tools/attendance-record-browser-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9198). The database must already hold web/_sql/full_schema.sql.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$sep  = DIRECTORY_SEPARATOR;
$repo = dirname(__DIR__);

$passed = 0;
$failed = 0;
$state  = ['proc' => null, 'child' => null];

function refuse(string $why): never
{
    echo "REFUSED: {$why}.\n";
    echo "Nothing was checked, and this run fails. A skipped test reads exactly\n";
    echo "like a passing one, which is why this refuses rather than skipping.\n";
    exit(2);
}

function check(string $name, $got, $want): void
{
    global $passed, $failed;
    if ($got === $want) {
        $passed += 1;
        echo "  ✓ {$name}\n";
        return;
    }
    $failed += 1;
    echo "  ✗ {$name}\n";
    echo '      wanted: ' . var_export($want, true) . "\n";
    echo '      got:    ' . var_export($got, true) . "\n";
}

// ── What it needs ────────────────────────────────────────────────────────────
$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes rows");
}
foreach (['curl_init', 'proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this test needs {$needed}(), which this PHP does not have");
    }
}
$dbHost = getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1';
$dbUser = getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root';
$dbPass = getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '';
$dbPort = getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
} catch (Throwable $e) {
    refuse("could not reach {$dbName} on {$dbHost}:{$dbPort}");
}
$tables = (int) ($db->query(
    'SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
)->fetch_assoc()['n'] ?? 0);
if ($tables < 100) {
    refuse("the database holds only {$tables} tables — load web/_sql/full_schema.sql first");
}

// ── A copy of web/, so a planted fault never touches the repository ─────────
$child = sys_get_temp_dir() . $sep . 'attendance-rec-browser-' . bin2hex(random_bytes(6));
$state['child'] = $child;
register_shutdown_function(static function () use (&$state): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
    }
    if ($state['child'] !== null && is_dir($state['child']) === true) {
        // A folder THIS run made, under the system temp folder, random name.
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($state['child'], FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $entry) {
            $entry->isDir() === true ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($state['child']);
    }
});
mkdir($child, 0700, true);
$copied = 0;
$walk = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($repo . $sep . 'web', FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
foreach ($walk as $entry) {
    $rel = substr($entry->getPathname(), strlen($repo . $sep . 'web'));
    // Nobody's real uploads come along: the copy starts with none.
    if (str_starts_with($rel, $sep . '_uploads') === true) {
        continue;
    }
    $to = $child . $sep . 'web' . $rel;
    if ($entry->isDir() === true) {
        mkdir($to, 0700, true);
        continue;
    }
    copy($entry->getPathname(), $to);
    $copied++;
}
if ($copied < 100) {
    refuse("the copy of web/ holds only {$copied} files");
}
@mkdir($child . $sep . 'web' . $sep . '_auth_keys', 0700);
mkdir($child . $sep . 'sessions', 0700);
file_put_contents(
    $child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php',
    "<?php\n// Written by tools/attendance-record-browser-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/attendance-record-browser-selftest.php for ONE run. Test only.
declare(strict_types=1);
$root = (string) realpath(__DIR__ . '/web/public_html');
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
file_put_contents($child . $sep . 'router.php', $router);

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9198;
$jar      = $child . $sep . 'cookies-member.txt';
$state['jar'] = $jar;
$phpLog   = $child . $sep . 'php-errors.log';

/** Start (or restart) the server against the child tree. */
$startServer = static function () use (&$state, $child, $sep, $port, $phpLog): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
        $state['proc'] = null;
        usleep(400000);
    }
    $env = getenv();
    unset($env['PHP_CLI_SERVER_WORKERS']);
    $env['PORTAL_ENV'] = 'prod';
    $state['proc'] = proc_open(
        [
            PHP_BINARY,
            // E_ALL, said on the command line as well as by the portal's own
            // start-up, so a deprecation cannot be hidden by either.
            '-d', 'error_reporting=' . E_ALL,
            '-d', 'session.save_path=' . $child . DIRECTORY_SEPARATOR . 'sessions',
            '-d', 'error_log=' . $phpLog,
            '-d', 'log_errors=1', '-d', 'display_errors=0',
            '-d', 'upload_max_filesize=20M', '-d', 'post_max_size=24M',
            '-d', 'max_execution_time=120',
            '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
            '-S', '127.0.0.1:' . $port,
            '-t', $child . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'public_html',
            $child . DIRECTORY_SEPARATOR . 'router.php',
        ],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server.log', 'a'], 2 => ['file', $child . $sep . 'server.log', 'a']],
        $pipes,
        $child,
        $env
    );
    if (is_resource($state['proc']) === false) {
        refuse('could not start PHP\'s web server');
    }
};

/**
 * One request. `$post` is either form fields (an array of strings) or, when
 * it holds a CURLFile, a multipart upload. Returns status, lower-cased
 * headers, the Location and the body.
 */
$http = static function (string $method, string $path, array $post = [], array $headers = [], bool $useJar = true) use ($port, &$state): array {
    $jar = $state['jar'];
    $handle = curl_init('http://127.0.0.1:' . $port . $path);
    $opts = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method,
    ];
    if ($useJar === true) {
        $opts[CURLOPT_COOKIEJAR]  = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    if ($method === 'POST') {
        $multipart = false;
        foreach ($post as $v) {
            if ($v instanceof CURLFile) {
                $multipart = true;
            }
        }
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = $multipart === true ? $post : http_build_query($post);
    }
    curl_setopt_array($handle, $opts);
    $raw = curl_exec($handle);
    if ($raw === false) {
        return ['status' => 0, 'headers' => [], 'location' => '', 'body' => 'no answer: ' . curl_error($handle)];
    }
    $size  = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $named = [];
    foreach (preg_split('/\r?\n/', trim(substr((string) $raw, 0, $size))) ?: [] as $i => $line) {
        if ($i === 0 || str_contains($line, ':') === false) {
            continue;
        }
        [$k, $v] = explode(':', $line, 2);
        $named[strtolower(trim($k))] = trim($v);
    }
    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'headers'  => $named,
        'location' => $named['location'] ?? '',
        'body'     => substr((string) $raw, $size),
    ];
};

$tokenOn = static function (string $html): string {
    if (preg_match('/<meta\s+name="csrf-token"\s+content="([^"]+)"/i', $html, $m) === 1) {
        return $m[1];
    }
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m) === 1) {
        return $m[1];
    }
    return '';
};

$waitForServer = static function () use ($http): void {
    for ($i = 0; $i < 80; $i++) {
        if ($http('GET', '/login', [], [], false)['status'] > 0) {
            return;
        }
        usleep(250000);
    }
    refuse('the test server never answered');
};

$startServer();
$waitForServer();

// ── The world ────────────────────────────────────────────────────────────────
// One administrator (edits need one) and a full tree of types:
//
//   Sabbath School   (one session, a count for each class)
//     ├ Children     (a group; its classes are the boxes)
//     │   ├ Primary
//     │   └ Kindergarten   (counted by who)
//     ├ Youth
//     ├ Adult
//     └ Old class    (switched off)
//   Other Service    (one session) with Other Class under it
//   Separate Parent  (a session per class) with Own Class under it, counted by who
//   Plain Service    (nothing special: exactly the old way)
//   and one class of ANOTHER organisation.
$siteId = (int) ($db->query('SELECT MIN(siteID) AS s FROM tblSites')->fetch_assoc()['s'] ?? 0);
if ($siteId <= 0) {
    refuse('the database has no organisation');
}
$tag = 'rb' . bin2hex(random_bytes(4));
$password = 'Rb' . bin2hex(random_bytes(8)) . '!9x';
$hash = password_hash($password, PASSWORD_DEFAULT);

$ins = $db->prepare('INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES (?, ?, 1, 1, 0, NOW())');
$adminName = 'Admin ' . $tag;
$adminMail = $tag . 'admin@selftest.invalid';
$ins->bind_param('ss', $adminName, $adminMail);
$ins->execute();
$adminId = (int) $db->insert_id;
$ins->close();
$db->query("INSERT IGNORE INTO tblUserSites (siteID, userID, isActive) VALUES ({$siteId}, {$adminId}, 1)");
$signInName = 'selftest-' . $tag;
$acc = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
$acc->bind_param('iss', $adminId, $signInName, $hash);
$acc->execute();
$acc->close();
$admin = ['id' => $adminId, 'signIn' => $signInName, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rb-' . $tag . '.txt'];

$db->query("INSERT INTO tblSites (siteName, siteKey) VALUES ('Other org {$tag}', 'other-{$tag}')");
$otherSite = (int) $db->insert_id;

$typeIds = [];
$mkType = static function (string $key, ?string $parent, array $f = []) use ($db, $siteId, $tag, &$typeIds): int {
    $name = $f['name'] ?? $key;
    $slug = ($f['slug'] ?? strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $key))) . '-' . $tag;
    $pid  = $parent === null ? null : $typeIds[$parent];
    $mode = (string) ($f['mode'] ?? 'per-class');
    $age  = $f['age'] ?? null;
    $split = (int) ($f['split'] ?? 0);
    static $sort = 0;
    $sort++;
    $stmt = $db->prepare('INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug, recordingMode, ageGroup, splitWho, isActive, sortOrder) VALUES (?,?,?,?,?,?,?,1,?)');
    $stmt->bind_param('iissssii', $siteId, $pid, $name, $slug, $mode, $age, $split, $sort);
    $stmt->execute();
    $typeIds[$key] = (int) $db->insert_id;
    $stmt->close();
    return $typeIds[$key];
};
$mkType('ss', null, ['name' => 'Sabbath School ' . $tag, 'mode' => 'one-session']);
$mkType('primary', 'ss', ['name' => 'Primary ' . $tag, 'age' => 'children']);
$mkType('kinder', 'ss', ['name' => 'Kindergarten ' . $tag, 'age' => 'children', 'split' => 1]);
$mkType('plain', null, ['name' => 'Plain Service ' . $tag]);
// The page asks AttendanceRules::typeNeedsNote(slug) and the slug is 'other' + the made-up tag here,
// so the made-up "Other" is given exactly the slug the rule wants (a type's slug is unique per organisation).
$existingOther = $db->query("SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeSlug = 'other'")->fetch_row();
if ($existingOther !== null) {
    refuse("this organisation already has a type with the slug 'other'; use a fresh database");
}
$stmtO = $db->prepare("INSERT INTO tblAttendanceServiceTypes (siteID, typeName, typeSlug, recordingMode, splitWho, isActive, sortOrder) VALUES (?, 'Other', 'other', 'per-class', 0, 1, 99)");
$stmtO->bind_param('i', $siteId);
$stmtO->execute();
$typeIds['other'] = (int) $db->insert_id;
$stmtO->close();
$T = $typeIds;

register_shutdown_function(static function () use ($db, $admin, $typeIds, $otherSite): void {
    $ids = implode(',', array_map('intval', $typeIds));
    $db->query("UPDATE tblAttendanceServiceTypes SET parentID = NULL WHERE serviceTypeID IN ({$ids})");
    $db->query("DELETE FROM tblAttendanceServiceTypes WHERE serviceTypeID IN ({$ids})");
    @unlink($admin['jar']);
    $db->query("DELETE FROM tblActivityLogs WHERE userID = {$admin['id']}");
    $db->query("DELETE FROM tblLocalAccounts WHERE userID = {$admin['id']}");
    $db->query("DELETE FROM tblUserSites WHERE userID = {$admin['id']}");
    $db->query("DELETE FROM tblUsers WHERE userID = {$admin['id']}");
    $db->query("DELETE FROM tblSites WHERE siteID = {$otherSite}");
});



$state['jar'] = $admin['jar'];
@unlink($admin['jar']);
$page  = $http('GET', '/login');
$token = $tokenOn($page['body']);
if ($token === '') {
    refuse('the sign-in page carried no form token');
}
$in = $http('POST', '/login', ['csrf_token' => $token, 'username' => $admin['signIn'], 'password' => $password]);
if ($in['status'] !== 302 && $in['status'] !== 303) {
    refuse('signing the administrator in did not redirect (status ' . $in['status'] . ')');
}

// ── Save the real page, then drive it in a browser ───────────────────────────
$page = $http('GET', '/attendance/record');
if ($page['status'] !== 200 || str_contains($page['body'], 'data-class-panel="' . $T['ss'] . '"') === false) {
    refuse('the real record page did not come back with the class panel (status ' . $page['status'] . ')');
}
$saved = $child . $sep . 'record-page.html';
file_put_contents($saved, $page['body']);

$node = trim((string) shell_exec('command -v node 2>/dev/null'));
if ($node === '') {
    refuse('node is not installed');
}
$env = getenv();
$env['ATT_RECORD_HTML'] = $saved;
$env['ATT_RECORD_IDS']  = json_encode(array_map('intval', $T), JSON_THROW_ON_ERROR);
$run = proc_open([$node, __DIR__ . $sep . 'attendance-record-browser-selftest.mjs'], [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $repo, $env);
if (is_resource($run) === false) {
    refuse('could not start node');
}
$code = proc_close($run);
exit($code === 0 ? 0 : 1);
