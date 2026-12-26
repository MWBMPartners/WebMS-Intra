<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/attendance-report-formats-selftest.php
 *
 * The attendance report format designer (D-297, package R-5), over real HTTP
 * against a real database: the list, switching ready-made formats on and off,
 * copying, the form that works without JavaScript (add, move, remove a section),
 * saving with a version, a stale save refused with the typed values kept, using
 * an earlier version again, deleting, the limits, who may do any of it, another
 * organisation's formats, escaping, and what the activity log holds.
 *
 * Then PLANTED FAULTS: each guard is broken in a private copy of web/, the check
 * that should notice is shown to fail, and the file is put back byte for byte.
 *
 * WHAT IT CANNOT DO: one web worker, so two saves at the very same moment are
 * not tested (the stale-version refusal is tested one after the other, which is
 * the same rule). It does not make a PDF: that is another package.
 *
 * Usage: SELFTEST_DB_NAME=selftest_attformats SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/attendance-report-formats-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9186). The database must already hold
 * web/_sql/full_schema.sql. Refuses rather than skipping when anything is missing.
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
$child = sys_get_temp_dir() . $sep . 'attendance-formats-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/attendance-report-formats-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/attendance-report-formats-selftest.php for ONE run. Test only.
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

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9186;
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
$siteId = (int) ($db->query('SELECT MIN(siteID) AS s FROM tblSites')->fetch_assoc()['s'] ?? 0);
if ($siteId <= 0) {
    refuse('the database has no organisation');
}
$tag = 'af' . bin2hex(random_bytes(4));
$password = 'Af' . bin2hex(random_bytes(8)) . '!9x';
$hash = password_hash($password, PASSWORD_DEFAULT);

$makePerson = static function (string $label, int $admin = 0) use ($db, $siteId, $tag, $hash): array {
    $email = $tag . $label . '@selftest.invalid';
    $name  = 'Steward ' . $label . ' ' . $tag;
    $ins = $db->prepare('INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES (?, ?, 1, ?, 0, NOW())');
    $ins->bind_param('ssi', $name, $email, $admin);
    $ins->execute();
    $userId = (int) $db->insert_id;
    $ins->close();
    $db->query("INSERT IGNORE INTO tblUserSites (siteID, userID, isActive) VALUES ({$siteId}, {$userId}, 1)");
    $signIn = 'selftest-' . $tag . $label;
    $acc = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
    $acc->bind_param('iss', $userId, $signIn, $hash);
    $acc->execute();
    $acc->close();
    return ['id' => $userId, 'name' => $name, 'signIn' => $signIn, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'af-' . $tag . $label . '.txt'];
};
$admin  = $makePerson('admin', 1);
$member = $makePerson('member', 0);
$people = [$admin, $member];

// A second organisation with a format of its own, which an administrator of the first must never reach.
$otherKey = 'o' . bin2hex(random_bytes(4));
$db->query("INSERT INTO tblSites (siteName, siteKey, isActive) VALUES ('Other {$tag}', '{$otherKey}', 1)");
$otherSite = (int) $db->insert_id;

$cleanFormats = static function () use ($db, $siteId, $otherSite): void {
    $db->query("DELETE FROM tblAttendanceReportFormats WHERE siteID IN ({$siteId}, {$otherSite})");
};
$cleanFormats();
register_shutdown_function(static function () use ($db, $people, $otherSite, $siteId): void {
    $db->query("DELETE FROM tblAttendanceReportFormats WHERE siteID IN ({$siteId}, {$otherSite})");
    foreach ($people as $p) {
        @unlink($p['jar']);
        $db->query("DELETE FROM tblActivityLogs WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblLocalAccounts WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUserSites WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUsers WHERE userID = {$p['id']}");
    }
    $db->query("DELETE FROM tblSites WHERE siteID = {$otherSite}");
});

$signInAs = static function (array $who) use (&$state, $http, $tokenOn): void {
    $state['jar'] = $who['jar'];
    @unlink($who['jar']);
    $page  = $http('GET', '/login');
    $token = $tokenOn($page['body']);
    if ($token === '') {
        refuse('the sign-in page carried no form token');
    }
    $in = $http('POST', '/login', ['csrf_token' => $token, 'username' => $who['signIn'], 'password' => $GLOBALS['password']]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse('signing ' . $who['signIn'] . ' in did not redirect (status ' . $in['status'] . ')');
    }
};

const FORMATS_PAGE = '/attendance/report/formats';
const FORMATS_SAVE = '/attendance/report/formats/save';

/** A post to the save address with a FRESH form token (the portal replaces it at every accepted post). */
$post = static function (array $fields, ?string $token = null) use ($http, $tokenOn): array {
    $t = $token ?? $tokenOn($http('GET', FORMATS_PAGE)['body']);
    if ($t === '' && $token === null) {
        refuse('no form token on the formats page');
    }
    return $http('POST', FORMATS_SAVE, $fields + ['csrf_token' => $t]);
};
/** The page a refusal or success redirects to, with the flash it left (read once, as a person would). */
$follow = static function (array $answer) use ($http): array {
    return $answer['location'] === '' ? ['status' => 0, 'headers' => [], 'location' => '', 'body' => ''] : $http('GET', (string) parse_url($answer['location'], PHP_URL_PATH) . (($q = parse_url($answer['location'], PHP_URL_QUERY)) !== null && $q !== false ? '?' . $q : ''));
};
$rowOf = static function (int $id) use ($db): ?array {
    $r = $db->query("SELECT formatID, siteID, formatName, definition, versionNo, isActive FROM tblAttendanceReportFormats WHERE formatID = {$id}")->fetch_assoc();
    return $r === false ? null : $r;
};
$ownRows = static function () use ($db, $siteId): array {
    $out = [];
    $res = $db->query("SELECT formatID, formatName, versionNo FROM tblAttendanceReportFormats WHERE siteID = {$siteId} AND builtInKey IS NULL ORDER BY formatID");
    while ($r = $res->fetch_assoc()) {
        $out[] = $r;
    }
    return $out;
};
$builtRow = static function (string $key) use ($db, $siteId): ?array {
    $k = $db->real_escape_string($key);
    $r = $db->query("SELECT isActive FROM tblAttendanceReportFormats WHERE siteID = {$siteId} AND builtInKey = '{$k}'")->fetch_assoc();
    return $r === false ? null : $r;
};
$section = static fn (string $type = 'chart-time', string $heading = '', string $chart = 'bar', string $group = 'month', string $split = 'none', string $compare = 'none'): array
    => ['type' => $type, 'heading' => $heading, 'chart' => $chart, 'group' => $group, 'split' => $split, 'compare' => $compare];
/** A full edit-form post. */
$editFields = static function (int $id, int $version, string $name, string $title, array $sections, array $more = []): array {
    return $more + [
        'action' => 'edit', 'formatID' => (string) $id, 'expectedVersion' => (string) $version, 'op' => 'save',
        'formatName' => $name, 'title' => $title, 'intro' => '', 'paper' => 'A4', 'orientation' => 'portrait', 'dates' => 'as-asked',
        'logo' => '0', 'sections' => $sections,
    ];
};
/** Take the markup of a page and remove what changes between two requests (nonces, form tokens). */
$steady = static function (string $html): string {
    $html = (string) preg_replace('/nonce="[^"]*"/', 'nonce=""', $html);
    $html = (string) preg_replace('/(name="csrf-token"\s+content=")[^"]*/', '$1', $html);
    $html = (string) preg_replace('/(name="csrf_token"\s+value=")[^"]*/', '$1', $html);

    return $html;
};
$lastActivity = static function (int $userId) use ($db): string {
    // Read the rows and join them here: MySQL cuts GROUP_CONCAT at 1024 bytes, silently.
    $res = $db->query("SELECT CONCAT(activityType, ' | ', activityDescription) FROM tblActivityLogs WHERE userID = {$userId} AND activityType LIKE 'AttendanceReportFormat%' ORDER BY logID");
    return implode("\n", array_column($res->fetch_all(), 0));
};

// The real class and schema, for the plain checks (no database needed by these).
require_once $repo . $sep . 'web' . $sep . '_core' . $sep . 'AttendanceReportFormats.php';
use Portal\Core\AttendanceReportFormats as F;

// ═════════════════════════════════════════════════════════════════════════════
echo "A. Who may open the designer\n";
$state['jar'] = $member['jar'];
check('A signed out: sent to sign in, not shown', in_array($http('GET', FORMATS_PAGE, [], [], false)['status'], [302, 303], true), true);
check('A signed out: a post is not accepted', in_array($http('POST', FORMATS_SAVE, ['action' => 'toggle-built-in', 'key' => 'two-periods', 'active' => '0'], [], false)['status'], [302, 303], true), true);
$signInAs($member);
$notFoundPage = $http('GET', '/attendance/report/no-such-thing-' . $tag);
$memberPage = $http('GET', FORMATS_PAGE);
check('A a member gets 404 on the designer', $memberPage['status'], 404);
check('A ... the same answer as an address that does not exist', $steady($memberPage['body']) === $steady($notFoundPage['body']), true);
check('A a member gets 404 on the editor too', $http('GET', FORMATS_PAGE . '?new=1')['status'], 404);
// A member cannot even get a form token from this page, so use one from another page of theirs.
$memberToken = $tokenOn($http('GET', '/')['body']);
$answer = $http('POST', FORMATS_SAVE, ['action' => 'toggle-built-in', 'key' => 'two-periods', 'active' => '0', 'csrf_token' => $memberToken]);
check('A a member\'s post gets 404', $answer['status'], 404);
check('A ... and changed nothing', $builtRow('two-periods'), null);

$signInAs($admin);
$page = $http('GET', FORMATS_PAGE);
check('A an administrator sees the designer', $page['status'], 200);
check('A the page is whole', str_contains($page['body'], '</html>'), true);

// ═════════════════════════════════════════════════════════════════════════════
echo "B. The list and switching a ready-made format\n";
$body = $page['body'];
foreach (['Monthly summary', 'Year at a glance', 'Several years', 'By service type', 'By class and age group', 'Two periods side by side', 'Headcount list', 'As on screen'] as $n) {
    check("B lists {$n}", str_contains($body, '>' . $n . '<') || str_contains($body, '<strong>' . $n . '</strong>'), true);
}
check('B "As on screen" starts switched off', (bool) preg_match('/As on screen<\/strong>.*?badge bg-secondary">Off</s', $body), true);
check('B every switched-on ready-made format has a Try it link to the PDF address with its own word', [str_contains($body, 'attendance/report/pdf?format=monthly-summary'), str_contains($body, 'attendance/report/pdf?format=by-service-type'), preg_match('/format=as-screen/', $body)], [true, true, 0]);
check('B ready-made formats have no Change link', str_contains($body, 'formats?edit=') === false, true);
check('B no element handlers on the page (a tag carrying onclick, onchange, ...)', preg_match('/<[a-z][^>]*\son(click|change|submit|input)=/i', $body), 0);
$r = $post(['action' => 'toggle-built-in', 'key' => F::AS_ON_SCREEN, 'active' => '1']);
check('B switching "As on screen" on is accepted', in_array($r['status'], [302, 303], true), true);
check('B ... and recorded', (int) ($builtRow(F::AS_ON_SCREEN)['isActive'] ?? 0), 1);
check('B ... and listed as On', (bool) preg_match('/As on screen<\/strong>.*?badge bg-success">On</s', $http('GET', FORMATS_PAGE)['body']), true);
$post(['action' => 'toggle-built-in', 'key' => 'monthly-summary', 'active' => '0']);
check('B a ready-made format can be switched off', (int) ($builtRow('monthly-summary')['isActive'] ?? 1), 0);
check('B ... and then has no Try it link, while the one just switched on has one', [str_contains($http('GET', FORMATS_PAGE)['body'], 'pdf?format=monthly-summary'), str_contains($http('GET', FORMATS_PAGE)['body'], 'pdf?format=as-screen')], [false, true]);
$before = (int) $db->query('SELECT COUNT(*) FROM tblAttendanceReportFormats')->fetch_row()[0];
$r = $post(['action' => 'toggle-built-in', 'key' => 'made-up-key', 'active' => '1']);
check('B a made-up ready-made key is refused', [$builtRow('made-up-key'), (int) $db->query('SELECT COUNT(*) FROM tblAttendanceReportFormats')->fetch_row()[0]], [null, $before]);
$bad = $post(['action' => 'toggle-built-in', 'key' => 'two-periods', 'active' => '0'], 'not-a-token');
check('B a wrong form token changes nothing', [$bad['status'] >= 300 && $bad['status'] < 400, $builtRow('two-periods')], [true, null]);

// ═════════════════════════════════════════════════════════════════════════════
echo "C. Copying a ready-made format, then changing it\n";
$r = $post(['action' => 'copy', 'key' => 'year-at-a-glance']);
check('C copying redirects to the editor', preg_match('#/attendance/report/formats\?edit=([0-9]+)$#', $r['location'], $m), 1);
$fid = (int) ($m[1] ?? 0);
$row = $rowOf($fid);
check('C the copy is the organisation\'s own, named for its source, version 1', [$row['siteID'] ?? 0, $row['formatName'] ?? '', $row['versionNo'] ?? 0], [(string) $siteId, 'Copy of Year at a glance', '1']);
$stored = json_decode((string) ($row['definition'] ?? ''), true);
check('C ... holding the ready-made design, which checks clean', [$stored == F::builtIn()['year-at-a-glance']['definition'], F::validate($stored)['problems']], [true, []]);
$edit = $http('GET', FORMATS_PAGE . '?edit=' . $fid);
check('C the editor opens', $edit['status'], 200);
check('C ... showing the name and every section', [str_contains($edit['body'], 'value="Copy of Year at a glance"'), substr_count($edit['body'], 'name="sections[')], [true, 3 * 6]);
check('C ... carrying the version it was opened with', str_contains($edit['body'], 'name="expectedVersion" value="1"'), true);
check('C ... the first button in the form is Save (Enter must save)', (bool) preg_match('/<form[^>]*>(?:(?!<button).)*?<button type="submit" name="op" value="save"/s', $edit['body']), true);
check('C ... and works with no script at all', preg_match('/<form[^>]*formats\/save[^>]*>(?:(?!<\/form>).)*<script/s', $edit['body']), 0);
check('C ready-made formats cannot be edited by address', $http('GET', FORMATS_PAGE . '?edit=0')['status'], 404);

$s3 = [$section('cards', 'Figures'), $section('chart-time', 'By month', 'line', 'month', 'none', 'last-year'), $section('tree', 'Types')];
$r = $post($editFields($fid, 1, 'Our year report', 'Year ' . $tag, $s3));
$row = $rowOf($fid);
check('C saving makes version 2', [(int) ($row['versionNo'] ?? 0), $row['formatName'] ?? ''], [2, 'Our year report']);
check('C ... the old version was filed', (int) $db->query("SELECT COUNT(*) FROM tblAttendanceReportFormatVersions WHERE formatID = {$fid} AND versionNo = 1")->fetch_row()[0], 1);
$def = json_decode((string) $row['definition'], true);
check('C ... the title and sections are stored', [$def['title'] ?? '', count($def['sections'] ?? [])], ['Year ' . $tag, 3]);
$after = $http('GET', FORMATS_PAGE . '?edit=' . $fid);
check('C ... and the editor now carries version 2', str_contains($after['body'], 'name="expectedVersion" value="2"'), true);
check('C ... and lists version 1 to use again', str_contains($after['body'], 'Use this version again'), true);

// ═════════════════════════════════════════════════════════════════════════════
echo "D. Stale save refused, typed values kept\n";
$r = $post($editFields($fid, 1, 'Typed by the slow person', 'Slow ' . $tag, $s3));
check('D the stale save is refused', [(int) ($rowOf($fid)['versionNo'] ?? 0), $rowOf($fid)['formatName'] ?? ''], [2, 'Our year report']);
$shown = $follow($r);
check('D ... with a plain sentence', str_contains($shown['body'], 'Somebody else changed this format since you opened it. Nothing was saved.'), true);
check('D ... and what was typed is still in the boxes', [str_contains($shown['body'], 'value="Typed by the slow person"'), str_contains($shown['body'], 'value="Slow ' . $tag . '"')], [true, true]);
check('D ... with a clear warning that saving again replaces theirs', str_contains($shown['body'], 'your version replaces theirs'), true);
check('D ... the form now carries the stored version, so a deliberate save can work', str_contains($shown['body'], 'name="expectedVersion" value="2"'), true);
$post($editFields($fid, 2, 'Typed by the slow person', 'Slow ' . $tag, $s3));
check('D saving again on purpose makes version 3', [(int) ($rowOf($fid)['versionNo'] ?? 0), $rowOf($fid)['formatName'] ?? ''], [3, 'Typed by the slow person']);
check('D ... and the draft is gone', str_contains($http('GET', FORMATS_PAGE . '?edit=' . $fid)['body'], 'changes you have not saved'), false);
// An unfinished draft belongs to the organisation it was typed in: a person who administers two organisations
// must not see one's half-typed format in the other. Make a draft (a stale save is refused and kept), then change the
// organisation written in the session's own file and open the page again.
$post($editFields($fid, 1, 'Half typed in A', 'Draft A ' . $tag, $s3));
$sessionFiles = glob($child . $sep . 'sessions' . $sep . 'sess_*') ?: [];
$touched = 0;
foreach ($sessionFiles as $sf) {
    $raw = (string) file_get_contents($sf);
    if (str_contains($raw, 'attendance_format_draft') === true) {
        $new = preg_replace('/(attendance_format_draft\|a:\d+:\{s:6:"siteID";)i:' . $siteId . ';/', '${1}i:' . ($siteId + 7777) . ';', $raw, 1, $n);
        if ($n === 1) {
            file_put_contents($sf, $new);
            $touched++;
        }
    }
}
check('D2 the draft kept in the session names the organisation it was typed in', $touched, 1);
check('D2 that draft is NOT shown once the session says it was typed in another organisation', str_contains($http('GET', FORMATS_PAGE . '?edit=' . $fid)['body'], 'Half typed in A'), false);
$post($editFields($fid, 1, 'Half typed in A again', 'Draft A2 ' . $tag, $s3));
check('D2 (the premise) an untouched draft of the same organisation IS shown', str_contains($http('GET', FORMATS_PAGE . '?edit=' . $fid)['body'], 'Half typed in A again'), true);
$post(['action' => 'discard-draft', 'formatID' => (string) $fid]);

// ═════════════════════════════════════════════════════════════════════════════
echo "E. Add, move and remove a section without JavaScript\n";
$hdr = static fn (string $body): array => (preg_match_all('/name="sections\[[0-9]+\]\[heading\]"[^>]*value="([^"]*)"/', $body, $mm) > 0) ? $mm[1] : [];
$base = $editFields($fid, 3, 'Typed by the slow person', 'Slow ' . $tag, [$section('cards', 'One'), $section('tree', 'Two'), $section('chart-type', 'Three')]);
$base['op'] = 'add';
$r = $post($base);
$shown = $follow($r);
check('E add: a fourth section appears in the form', count($hdr($shown['body'])), 4);
check('E ... nothing was saved', (int) $rowOf($fid)['versionNo'], 3);
check('E ... and the page says it is not saved yet', str_contains($shown['body'], 'Not saved yet'), true);
$b = $base; $b['op'] = 'up:1';
$shown = $follow($post($b));
check('E move up: order becomes Two, One, Three, (new)', array_slice($hdr($shown['body']), 0, 3), ['Two', 'One', 'Three']);
$b = $base; $b['op'] = 'down:0';
$shown = $follow($post($b));
check('E move down: order becomes Two, One, Three', array_slice($hdr($shown['body']), 0, 3), ['Two', 'One', 'Three']);
$b = $base; $b['op'] = 'remove:0';
$shown = $follow($post($b));
check('E remove: One is gone', array_slice($hdr($shown['body']), 0, 2), ['Two', 'Three']);
$b = $base; $b['op'] = 'remove:99';
$shown = $follow($post($b));
check('E removing a section that is not there changes nothing and does not break', [$shown['status'], count($hdr($shown['body']))], [200, 3]);
// Save the moved order.
$r = $post($editFields($fid, 3, 'Typed by the slow person', 'Slow ' . $tag, [$section('tree', 'Two'), $section('cards', 'One')]));
$def = json_decode((string) $rowOf($fid)['definition'], true);
check('E the moved order is what gets stored', array_column($def['sections'], 'heading'), ['Two', 'One']);
$fill = array_fill(0, 12, $section('cards', 'x'));
$shown = $follow($post(array_replace($editFields($fid, 4, 'n', 't', $fill), ['op' => 'add'])));
check('E a thirteenth section cannot be added', [count($hdr($shown['body'])), str_contains($shown['body'], 'at most 12 sections')], [12, true]);
$post($editFields($fid, 4, 'Typed by the slow person', 'Slow ' . $tag, $fill));
check('E twelve sections can be saved', (int) $rowOf($fid)['versionNo'], 5);
$thirteen = array_fill(0, 13, $section('cards', 'x'));
$v0 = (int) $rowOf($fid)['versionNo'];
$post($editFields($fid, $v0, 'n', 't', $thirteen));
check('E thirteen posted by hand are refused, nothing saved', (int) $rowOf($fid)['versionNo'], $v0);

// ═════════════════════════════════════════════════════════════════════════════
echo "F. What is refused, and nothing is shortened silently\n";
$ok = [$section('cards', 'Fine')];
$cur = static fn (): int => (int) $rowOf($GLOBALS['fid'])['versionNo'];
$tries = [
    'an unknown kind of section'  => $editFields($fid, $cur(), 'n', 't', [$section('evil-section')]),
    'an unknown chart'            => $editFields($fid, $cur(), 'n', 't', [$section('cards', 'h', 'radar')]),
    'an unknown grouping'         => $editFields($fid, $cur(), 'n', 't', [$section('cards', 'h', 'bar', 'decade')]),
    'an unknown split'            => $editFields($fid, $cur(), 'n', 't', [$section('cards', 'h', 'bar', 'month', 'everything')]),
    'an unknown comparison'       => $editFields($fid, $cur(), 'n', 't', [$section('cards', 'h', 'bar', 'month', 'none', 'forever')]),
    'an unknown paper'            => $editFields($fid, $cur(), 'n', 't', $ok, ['paper' => 'A0']),
    'an unknown direction'        => $editFields($fid, $cur(), 'n', 't', $ok, ['orientation' => 'diagonal']),
    'unknown usual dates'         => $editFields($fid, $cur(), 'n', 't', $ok, ['dates' => 'next-century']),
    'no title'                    => $editFields($fid, $cur(), 'n', '   ', $ok),
    'no name'                     => $editFields($fid, $cur(), '   ', 't', $ok),
    'no sections'                 => $editFields($fid, $cur(), 'n', 't', []),
    'a title of 151 letters'      => $editFields($fid, $cur(), 'n', str_repeat('T', 151), $ok),
    'a name of 151 letters'       => $editFields($fid, $cur(), str_repeat('N', 151), 't', $ok),
    'a heading of 101 letters'    => $editFields($fid, $cur(), 'n', 't', [$section('cards', str_repeat('H', 101))]),
    'an introduction of 501 letters' => $editFields($fid, $cur(), 'n', 't', $ok, ['intro' => str_repeat('I', 501)]),
    'a section list that is not a list' => $editFields($fid, $cur(), 'n', 't', $ok, ['sections' => 'nonsense']),
];
foreach ($tries as $what => $fields) {
    $v = $cur();
    $nameBefore = (string) $rowOf($fid)['formatName'];
    $r = $post($fields);
    $shown = $follow($r);
    check("F {$what}: refused, nothing changed", [$cur(), (string) $rowOf($fid)['formatName']], [$v, $nameBefore]);
    check("F {$what}: the person is told, and the form stays open", [$shown['status'], str_contains($shown['body'], 'alert-danger')], [200, true]);
}
check('F exactly 150 letters in a title is fine', (function () use ($post, $editFields, $fid, $ok, $cur, $rowOf): bool {
    $v = $cur();
    $post($editFields($fid, $v, 'n', str_repeat('T', 150), $ok));
    return $cur() === $v + 1;
})(), true);

// ═════════════════════════════════════════════════════════════════════════════
echo "G. Using an earlier version again\n";
$post($editFields($fid, $cur(), 'Version name A', 'Title A ' . $tag, $ok));
$vA = $cur();
$post($editFields($fid, $vA, 'Version name B', 'Title B ' . $tag, $ok));
$vB = $cur();
$r = $post(['action' => 'restore', 'formatID' => (string) $fid, 'versionNo' => (string) $vA, 'expectedVersion' => (string) ($vB - 1)]);
check('G a stale restore is refused', [$cur(), $rowOf($fid)['formatName']], [$vB, 'Version name B']);
$r = $post(['action' => 'restore', 'formatID' => (string) $fid, 'versionNo' => (string) $vA, 'expectedVersion' => (string) $vB]);
$d = json_decode((string) $rowOf($fid)['definition'], true);
check('G a restore is saved as a NEW newest version holding the old text', [$cur(), $rowOf($fid)['formatName'], $d['title']], [$vB + 1, 'Version name A', 'Title A ' . $tag]);
check('G ... the version it replaced is kept', (int) $db->query("SELECT COUNT(*) FROM tblAttendanceReportFormatVersions WHERE formatID = {$fid} AND versionNo = {$vB}")->fetch_row()[0], 1);
$r = $post(['action' => 'restore', 'formatID' => (string) $fid, 'versionNo' => '9999', 'expectedVersion' => (string) $cur()]);
check('G a version that does not exist is refused', $cur(), $vB + 1);

// ═════════════════════════════════════════════════════════════════════════════
echo "H. Another organisation's formats, and copying an own format\n";
$ins = $db->prepare("INSERT INTO tblAttendanceReportFormats (siteID, formatName, definition, versionNo, isActive) VALUES (?, 'Theirs', ?, 1, 1)");
$theirDef = json_encode(F::builtIn()['two-periods']['definition']);
$ins->bind_param('is', $otherSite, $theirDef);
$ins->execute();
$theirs = (int) $db->insert_id;
$ins->close();
check('H opening another organisation\'s format by number is 404', $http('GET', FORMATS_PAGE . '?edit=' . $theirs)['status'], 404);
check('H ... the same answer as a number that does not exist', $steady($http('GET', FORMATS_PAGE . '?edit=' . $theirs)['body']) === $steady($http('GET', FORMATS_PAGE . '?edit=987654')['body']), true);
check('H it is not in the list', str_contains($http('GET', FORMATS_PAGE)['body'], 'Theirs'), false);
$snapshot = json_encode($rowOf($theirs));
foreach ([
    ['action' => 'toggle-own', 'formatID' => (string) $theirs, 'active' => '0'],
    ['action' => 'delete-own', 'formatID' => (string) $theirs, 'confirm' => '1'],
    ['action' => 'copy', 'formatID' => (string) $theirs],
    ['action' => 'restore', 'formatID' => (string) $theirs, 'versionNo' => '1', 'expectedVersion' => '1'],
] as $f) {
    $post($f);
}
$post($editFields($theirs, 1, 'Taken over', 'Taken', $ok));
check('H toggling, deleting, copying, restoring and saving it all change nothing', [json_encode($rowOf($theirs)), count($ownRows())], [$snapshot, count($ownRows())]);
check('H ... and no copy of theirs was made', (int) $db->query("SELECT COUNT(*) FROM tblAttendanceReportFormats WHERE siteID = {$siteId} AND formatName LIKE 'Copy of Theirs%'")->fetch_row()[0], 0);
$r = $post(['action' => 'copy', 'formatID' => (string) $fid]);
check('H copying one of our own works', preg_match('#\?edit=([0-9]+)$#', $r['location'], $m2), 1);
$copyId = (int) ($m2[1] ?? 0);
check('H ... under a "Copy of" name, with the same design', [$rowOf($copyId)['formatName'] ?? '', ($rowOf($copyId)['definition'] ?? '') === ($rowOf($fid)['definition'] ?? 'x') || json_decode((string) $rowOf($copyId)['definition'], true) === json_decode((string) $rowOf($fid)['definition'], true)], ['Copy of Version name A', true]);

// ═════════════════════════════════════════════════════════════════════════════
echo "I. Switching, deleting, and the limit of fifty\n";
$post(['action' => 'toggle-own', 'formatID' => (string) $copyId, 'active' => '0']);
check('I an own format can be switched off', (int) $rowOf($copyId)['isActive'], 0);
check('I ... and the list says Off', (bool) preg_match('/Copy of Version name A<\/strong>.*?badge bg-secondary">Off</s', $http('GET', FORMATS_PAGE)['body']), true);
$post(['action' => 'delete-own', 'formatID' => (string) $copyId]);
check('I deleting without ticking "Really delete" does nothing', $rowOf($copyId) !== null, true);
$post(['action' => 'delete-own', 'formatID' => (string) $copyId, 'confirm' => '1']);
check('I deleting with the tick removes it and its versions', [$rowOf($copyId), (int) $db->query("SELECT COUNT(*) FROM tblAttendanceReportFormatVersions WHERE formatID = {$copyId}")->fetch_row()[0]], [null, 0]);
$have = count($ownRows());
$def50 = json_encode(F::builtIn()['two-periods']['definition']);
for ($i = $have; $i < F::MAX_FORMATS; $i++) {
    $q = $db->prepare("INSERT INTO tblAttendanceReportFormats (siteID, formatName, definition, versionNo, isActive) VALUES (?, ?, ?, 1, 1)");
    $nm = 'Filler ' . $i;
    $q->bind_param('iss', $siteId, $nm, $def50);
    $q->execute();
    $q->close();
}
check('I the organisation now holds fifty of its own', count($ownRows()), 50);
$r = $post(['action' => 'copy', 'formatID' => (string) $fid]);
check('I a fifty-first is refused in words', [count($ownRows()), str_contains($follow($r)['body'], 'at most 50 formats')], [50, true]);
$r = $post($editFields(0, 0, 'One too many', 'T', $ok));
check('I ... by the new-format form too', count($ownRows()), 50);
$db->query("DELETE FROM tblAttendanceReportFormats WHERE siteID = {$siteId} AND formatName LIKE 'Filler %'");

// ═════════════════════════════════════════════════════════════════════════════
echo "J. A new format from nothing, an unreadable one, and escaping\n";
$new = $http('GET', FORMATS_PAGE . '?new=1');
check('J the new-format form opens with one section to start', [$new['status'], count($hdr($new['body']))], [200, 1]);
$evil = '<img src=x onerror=alert(1)>';
$r = $post($editFields(0, 0, 'Brand new ' . $evil, 'Title ' . $evil, [$section('cards', $evil)]));
check('J a new format is saved as version 1', preg_match('#\?edit=([0-9]+)$#', $r['location'], $m3), 1);
$nid = (int) ($m3[1] ?? 0);
check('J ... as the organisation\'s own', [(int) ($rowOf($nid)['siteID'] ?? 0), (int) ($rowOf($nid)['versionNo'] ?? 0)], [$siteId, 1]);
$list = $http('GET', FORMATS_PAGE)['body'];
$ed   = $http('GET', FORMATS_PAGE . '?edit=' . $nid)['body'];
check('J typed markup is shown as words in the list', [str_contains($list, '<img src=x'), str_contains($list, '&lt;img src=x onerror=alert(1)&gt;')], [false, true]);
check('J ... and in the editor\'s boxes', [str_contains($ed, '<img src=x'), str_contains($ed, '&lt;img src=x onerror=alert(1)&gt;')], [false, true]);
// A refused save shows what was typed, escaped too.
$shown = $follow($post($editFields($nid, 1, 'x', '', [$section('cards', $evil)])));
check('J a refused draft also shows markup as words', [str_contains($shown['body'], '<img src=x'), str_contains($shown['body'], '&lt;img src=x onerror=alert(1)&gt;')], [false, true]);
$post(['action' => 'discard-draft', 'formatID' => (string) $nid]);
check('J "throw away my unsaved changes" brings the stored values back', str_contains($http('GET', FORMATS_PAGE . '?edit=' . $nid)['body'], 'changes you have not saved'), false);
$db->query("UPDATE tblAttendanceReportFormats SET definition = '{\"title\": 5}' WHERE formatID = {$nid}");
$lst = $http('GET', FORMATS_PAGE);
check('J an unreadable saved format is said to be unreadable and never breaks the list', [$lst['status'], str_contains($lst['body'], 'could not be read'), str_contains($lst['body'], '</html>')], [200, true, true]);
$er = $http('GET', FORMATS_PAGE . '?edit=' . $nid);
check('J ... and can be opened to repair', [$er['status'], str_contains($er['body'], 'could not be read')], [200, true]);
$post($editFields($nid, 1, 'Repaired', 'Fixed', $ok));
check('J ... saving it repairs it', [(int) $rowOf($nid)['versionNo'], F::validate(json_decode((string) $rowOf($nid)['definition'], true))['problems']], [2, []]);
check('J a made-up action is refused politely', str_contains($follow($post(['action' => 'format-the-disk']))['body'], 'not something this page can do'), true);
check('J a non-number for ?edit= is a 404, not an error', [$http('GET', FORMATS_PAGE . '?edit=abc')['status'], $http('GET', FORMATS_PAGE . '?edit[]=1')['status']], [404, 404]);

// ═════════════════════════════════════════════════════════════════════════════
echo "K. The activity log holds numbers, never what was typed\n";
$secret = 'Secret' . bin2hex(random_bytes(4));
$post($editFields($nid, (int) $rowOf($nid)['versionNo'], 'Name ' . $secret, 'Title ' . $secret, [$section('cards', 'Heading ' . $secret)], ['intro' => 'Intro ' . $secret]));
$logged = $lastActivity($admin['id']);
check('K the save is recorded', str_contains($logged, 'AttendanceReportFormatSaved'), true);
check('K ... with numbers only, none of the typed words', str_contains($logged, $secret), false);
check('K a copy, a switch and a delete are recorded too', [str_contains($logged, 'AttendanceReportFormatCreated'), str_contains($logged, 'AttendanceReportFormatSwitched'), str_contains($logged, 'AttendanceReportFormatDeleted')], [true, true, true]);

// ═════════════════════════════════════════════════════════════════════════════
// PLANTED FAULTS: break one guard in the private copy of web/, show the scenario
// that guards it going wrong, put the file back byte for byte.
// ═════════════════════════════════════════════════════════════════════════════
echo "L. Planted faults (each must be caught, then put back exactly)\n";
$webRoot = $child . $sep . 'web';
$plant = static function (string $name, string $relFile, string $find, string $replace, callable $guardHolds) use ($webRoot, $sep): void {
    $path = $webRoot . $sep . str_replace('/', $sep, $relFile);
    $orig = (string) file_get_contents($path);
    if (substr_count($orig, $find) !== 1) {
        check("L {$name}: the planted text is in the file exactly once", substr_count($orig, $find), 1);
        return;
    }
    check("L {$name}: holds before the fault", $guardHolds(), true);
    file_put_contents($path, str_replace($find, $replace, $orig));
    $caught = $guardHolds() === false;
    file_put_contents($path, $orig);
    check("L {$name}: the check goes red with the fault in", $caught, true);
    check("L {$name}: the file is back exactly", [file_get_contents($path) === $orig, $guardHolds()], [true, true]);
};

// Scenarios return true while the guard holds.
$memberPosts = static function () use ($signInAs, $member, $admin, $http, $tokenOn, $builtRow, $db, $siteId): bool {
    $db->query("DELETE FROM tblAttendanceReportFormats WHERE siteID = {$siteId} AND builtInKey = 'several-years'");
    $signInAs($member);
    $t = $tokenOn($http('GET', '/')['body']);
    $http('POST', FORMATS_SAVE, ['action' => 'toggle-built-in', 'key' => 'several-years', 'active' => '0', 'csrf_token' => $t]);
    $held = $builtRow('several-years') === null;
    $signInAs($admin);
    return $held;
};
$memberReads = static function () use ($signInAs, $member, $admin, $http): bool {
    $signInAs($member);
    $held = $http('GET', FORMATS_PAGE)['status'] === 404;
    $signInAs($admin);
    return $held;
};
$csrfHolds = static function () use ($http, $builtRow, $db, $siteId): bool {
    $db->query("DELETE FROM tblAttendanceReportFormats WHERE siteID = {$siteId} AND builtInKey = 'several-years'");
    $http('POST', FORMATS_SAVE, ['action' => 'toggle-built-in', 'key' => 'several-years', 'active' => '0', 'csrf_token' => 'forged']);
    return $builtRow('several-years') === null;
};
$otherOrgHolds = static function () use ($http, $theirs): bool {
    return $http('GET', FORMATS_PAGE . '?edit=' . $theirs)['status'] === 404;
};
$staleHolds = static function () use ($post, $editFields, $section, $rowOf, $db, $siteId): bool {
    $d = json_encode(F::builtIn()['two-periods']['definition']);
    $db->query("INSERT INTO tblAttendanceReportFormats (siteID, formatName, definition, versionNo, isActive) VALUES ({$siteId}, 'Stale probe', '" . $db->real_escape_string($d) . "', 2, 1)");
    $id = (int) $db->insert_id;
    $post($editFields($id, 1, 'Stale probe overwritten', 'T', [$section('cards', 'x')]));
    $held = (string) $rowOf($id)['formatName'] === 'Stale probe' && (int) $rowOf($id)['versionNo'] === 2;
    $db->query("DELETE FROM tblAttendanceReportFormats WHERE formatID = {$id}");
    return $held;
};
$tooLongHolds = static function () use ($post, $editFields, $section, $rowOf, $db, $siteId): bool {
    $d = json_encode(F::builtIn()['two-periods']['definition']);
    $db->query("INSERT INTO tblAttendanceReportFormats (siteID, formatName, definition, versionNo, isActive) VALUES ({$siteId}, 'Long probe', '" . $db->real_escape_string($d) . "', 1, 1)");
    $id = (int) $db->insert_id;
    $post($editFields($id, 1, 'Long probe', str_repeat('T', 151), [$section('cards', 'x')]));
    $held = (int) $rowOf($id)['versionNo'] === 1;
    $db->query("DELETE FROM tblAttendanceReportFormats WHERE formatID = {$id}");
    return $held;
};
$escapeHolds = static function () use ($http, $nid): bool {
    return str_contains($http('GET', FORMATS_PAGE . '?edit=' . $nid)['body'], '<img src=x') === false;
};
$logHolds = static function () use ($post, $editFields, $section, $rowOf, $nid, $lastActivity, $admin): bool {
    $w = 'Planted' . bin2hex(random_bytes(3));
    $post($editFields($nid, (int) $rowOf($nid)['versionNo'], 'N', 'Title ' . $w, [$section('cards', 'x')]));
    return str_contains($lastActivity($admin['id']), $w) === false;
};
$confirmHolds = static function () use ($post, $editFields, $section, $rowOf, $db, $siteId): bool {
    $d = json_encode(F::builtIn()['two-periods']['definition']);
    $db->query("INSERT INTO tblAttendanceReportFormats (siteID, formatName, definition, versionNo, isActive) VALUES ({$siteId}, 'Delete probe', '" . $db->real_escape_string($d) . "', 1, 1)");
    $id = (int) $db->insert_id;
    $post(['action' => 'delete-own', 'formatID' => (string) $id]);
    $held = $rowOf($id) !== null;
    $db->query("DELETE FROM tblAttendanceReportFormats WHERE formatID = {$id}");
    return $held;
};

$plant('the administrator gate on the save address', '_apps/attendance/report/formats-save.php', "if (App::isAdmin() === false) {\n    Router::renderError(404);", "if (false) {\n    Router::renderError(404);", $memberPosts);
$plant('the administrator gate on the page', '_apps/attendance/report/formats.php', "if (App::isAdmin() === false) {\n    Router::renderError(404);", "if (false) {\n    Router::renderError(404);", $memberReads);
$plant('the form token check', '_apps/attendance/report/formats-save.php', "if (Auth::verifyCsrf((string) (\$_POST['csrf_token'] ?? '')) === false) {", "if (false) {", $csrfHolds);
// Another organisation's format VERSIONS: read in a separate process against the scratch copy of the class, so the
// planted fault in the served copy is what runs. (The pages refuse another organisation's format earlier still, so
// only this catches the organisation test inside the version queries themselves.)
$db->query("INSERT INTO tblAttendanceReportFormatVersions (formatID, versionNo, formatName, definition, updatedByID) VALUES ({$theirs}, 1, 'Their old name', '" . $db->real_escape_string($theirDef) . "', {$admin['id']})");
$versionsHold = static function () use ($webRoot, $sep, $dbHost, $dbUser, $dbPass, $dbName, $dbPort, $siteId, $theirs, $admin, $child): bool {
    $script = $child . $sep . 'versions-probe.php';
    file_put_contents($script, '<?php require ' . var_export($webRoot . $sep . '_core' . $sep . 'AttendanceReportFormats.php', true) . ';'
        . '$db = new mysqli(' . var_export($dbHost, true) . ',' . var_export($dbUser, true) . ',' . var_export($dbPass, true) . ',' . var_export($dbName, true) . ',' . (int) $dbPort . ');'
        . '$v = Portal\Core\AttendanceReportFormats::versions($db, ' . (int) $siteId . ', ' . (int) $theirs . ');'
        . '$u = Portal\Core\AttendanceReportFormats::useVersionAgain($db, ' . (int) $siteId . ', ' . (int) $admin['id'] . ', ' . (int) $theirs . ', 1, 1);'
        . 'echo json_encode([count($v), $u["ok"]]);');
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>/dev/null');

    return trim($out) === '[0,false]';
};
$plant('the organisation test when listing format versions', '_core/AttendanceReportFormats.php', "'WHERE v.`formatID` = ? AND f.`siteID` = ? AND f.`builtInKey` IS NULL ORDER BY v.`versionNo` DESC'", "'WHERE v.`formatID` = ? AND (f.`siteID` = ? OR 1 = 1) AND f.`builtInKey` IS NULL ORDER BY v.`versionNo` DESC'", $versionsHold);

// "Offered only where you have classes": a format that needs classes is refused (as not available) and not offered,
// where the organisation has none.
check('N the premise: this organisation has no class (no type with a parent)', F::hasClasses($db, $siteId), false);
check('N so the class format is not found by its key, and a format that needs none still is', [F::find($db, $siteId, 'by-class-and-age-group') === null, F::find($db, $siteId, 'two-periods') !== null], [true, true]);
$db->query("INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug, sortOrder, isActive) VALUES ({$siteId}, NULL, 'NParent {$tag}', 'nparent-{$tag}', 1, 1)");
$nParent = (int) $db->insert_id;
$db->query("INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug, sortOrder, isActive) VALUES ({$siteId}, {$nParent}, 'NClass {$tag}', 'nclass-{$tag}', 1, 1)");
check('N once a class exists the class format is found', [F::hasClasses($db, $siteId), F::find($db, $siteId, 'by-class-and-age-group') !== null], [true, true]);
$db->query("DELETE FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeSlug IN ('nparent-{$tag}', 'nclass-{$tag}')");
check('N and refused again when it is gone', F::find($db, $siteId, 'by-class-and-age-group'), null);

$plant('the organisation test when reading formats', '_core/AttendanceReportFormats.php', "'FROM `tblAttendanceReportFormats` WHERE `siteID` = ? ORDER BY", "'FROM `tblAttendanceReportFormats` WHERE (`siteID` = ? OR 1 = 1) ORDER BY", $otherOrgHolds);
$plant('the stale-version refusal', '_core/AttendanceReportFormats.php', "if ((int) \$cur['versionNo'] !== \$expectedVersion) {", "if (false) {", $staleHolds);
$plant('the over-long refusal', '_apps/attendance/report/formats-save.php', "if (count(\$tooLong) > 0) {", "if (false) {", $tooLongHolds);
$plant('escaping what was typed', '_apps/attendance/report/formats.php', "htmlspecialchars((string) \$s, ENT_QUOTES, 'UTF-8')", "(string) \$s", $escapeHolds);
$plant('keeping typed words out of the activity log', '_apps/attendance/report/formats-save.php', "'Format ' . \$result['formatID'] . ' saved as version ' . \$result['versionNo']);", "'Format ' . \$result['formatID'] . ' saved as version ' . \$result['versionNo'] . ' ' . \$def['title']);", $logHolds);
$plant('the "Really delete" tick', '_apps/attendance/report/formats-save.php', "if ((\$_POST['confirm'] ?? '') !== '1') {", "if (false) {", $confirmHolds);

$leftover = (string) @file_get_contents($child . $sep . 'php-errors.log');
check('M the portal logged no PHP error or warning during the whole run', preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)/', $leftover), 0);

echo "\n" . ($failed === 0 ? "ALL {$passed} CHECKS PASSED" : "{$failed} FAILED, {$passed} passed") . "\n";
exit($failed === 0 ? 0 : 1);
