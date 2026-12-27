<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/attendance-classes-recording-selftest.php
 *
 * Recording attendance BY CLASS (D-295), over real HTTP on a real database:
 * the record form, its save handler and the attendance API, all asking the one
 * rule set in Portal\Core\AttendanceClasses.
 *
 * WHAT IT PROVES
 *   - a one-session service takes a count for each class (and each "who"), and
 *     the total adds up with different numbers in every box;
 *   - an EDIT keeps every class and who (the fault the independent check found:
 *     delete-and-rewrite that forgot the two columns), on the page AND the API;
 *   - a class of another organisation, a class of another service, a class
 *     twice, a who where the split is off, and too-long words are refused;
 *   - "Copy from last" copies typed groups only; an empty box stores nothing,
 *     a typed 0 is stored; a switched-off class already on a record stays;
 *   - an old-style plain payload still works, and cannot wipe the classes
 *     from the API without saying so (409);
 *   - then planted faults, each proved to turn the matching check red and
 *     restored byte for byte.
 *
 * WHAT IT CANNOT DO: one worker, so two presses at the very same instant are
 * not tested; the page's script is checked by its own browser test
 * (tools/attendance-label-browser-selftest.mjs), not here.
 *
 * Usage: SELFTEST_DB_NAME=selftest_attclassrec SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/attendance-classes-recording-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9197). The database must already hold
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
$child = sys_get_temp_dir() . $sep . 'attendance-classes-rec-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/attendance-classes-recording-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/attendance-classes-recording-selftest.php for ONE run. Test only.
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

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9197;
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
$tag = 'cr' . bin2hex(random_bytes(4));
$password = 'Cr' . bin2hex(random_bytes(8)) . '!9x';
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
$admin = ['id' => $adminId, 'signIn' => $signInName, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cr-' . $tag . '.txt'];

$db->query("INSERT INTO tblSites (siteName, siteKey) VALUES ('Other org {$tag}', 'other-{$tag}')");
$otherSite = (int) $db->insert_id;

$typeIds = [];
$mkType = static function (string $key, ?string $parent, array $f = []) use ($db, $siteId, $tag, &$typeIds): int {
    $name = $f['name'] ?? $key;
    $slug = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $key)) . '-' . $tag;
    $site = (int) ($f['site'] ?? $siteId);
    $pid  = $parent === null ? null : $typeIds[$parent];
    $mode = (string) ($f['mode'] ?? 'per-class');
    $age  = $f['age'] ?? null;
    $split = (int) ($f['split'] ?? 0);
    $active = (int) ($f['active'] ?? 1);
    $stmt = $db->prepare('INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug, recordingMode, ageGroup, splitWho, isActive, sortOrder) VALUES (?,?,?,?,?,?,?,?,?)');
    static $sort = 0;
    $sort++;
    $stmt->bind_param('iissssiii', $site, $pid, $name, $slug, $mode, $age, $split, $active, $sort);
    $stmt->execute();
    $typeIds[$key] = (int) $db->insert_id;
    $stmt->close();
    return $typeIds[$key];
};
$mkType('ss', null, ['name' => 'Sabbath School ' . $tag, 'mode' => 'one-session']);
$mkType('children', 'ss', ['name' => 'Children ' . $tag, 'age' => 'children']);
$mkType('primary', 'children', ['name' => 'Primary ' . $tag, 'age' => 'children']);
$mkType('kinder', 'children', ['name' => 'Kindergarten ' . $tag, 'age' => 'children', 'split' => 1]);
$mkType('youth', 'ss', ['name' => 'Youth ' . $tag, 'age' => 'youth']);
$mkType('adult', 'ss', ['name' => 'Adult ' . $tag, 'age' => 'adult']);
$mkType('old', 'ss', ['name' => 'Old class ' . $tag, 'age' => 'adult', 'active' => 0]);
$mkType('late', 'ss', ['name' => 'Late class ' . $tag, 'age' => 'adult']);
$mkType('otherSvc', null, ['name' => 'Other Service ' . $tag, 'mode' => 'one-session']);
$mkType('otherCls', 'otherSvc', ['name' => 'Other Class ' . $tag]);
$mkType('sepParent', null, ['name' => 'Separate Parent ' . $tag]);
$mkType('ownCls', 'sepParent', ['name' => 'Own Class ' . $tag, 'age' => 'children', 'split' => 1]);
$mkType('plain', null, ['name' => 'Plain Service ' . $tag]);
$mkType('foreignSvc', null, ['name' => 'Foreign ' . $tag, 'site' => $otherSite, 'mode' => 'one-session']);
$mkType('foreignCls', 'foreignSvc', ['name' => 'Foreign class ' . $tag, 'site' => $otherSite]);
$T = $typeIds;

register_shutdown_function(static function () use ($db, $admin, $typeIds, $otherSite): void {
    $ids = implode(',', array_map('intval', $typeIds));
    $db->query("DELETE c FROM tblAttendanceCounts c JOIN tblAttendanceSessions s ON s.sessionID = c.sessionID WHERE s.serviceTypeID IN ({$ids})");
    $db->query("DELETE FROM tblAttendanceSessions WHERE serviceTypeID IN ({$ids})");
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

$post = static function (array $fields) use ($http, $tokenOn): array {
    $t = $tokenOn($http('GET', '/')['body']);
    if ($t === '') {
        refuse('no form token on the dashboard');
    }
    return $http('POST', '/attendance/record/save', $fields + ['csrf_token' => $t]);
};
$sessionsOf = static function (string $key) use ($db, $T): int {
    return (int) $db->query("SELECT COUNT(*) FROM tblAttendanceSessions WHERE serviceTypeID = {$T[$key]}")->fetch_row()[0];
};
$allSessions = static function () use ($db, $typeIds): int {
    $ids = implode(',', $typeIds);
    return (int) $db->query("SELECT COUNT(*) FROM tblAttendanceSessions WHERE serviceTypeID IN ({$ids})")->fetch_row()[0];
};
$lastSession = static function (string $key) use ($db, $T): int {
    return (int) ($db->query("SELECT MAX(sessionID) FROM tblAttendanceSessions WHERE serviceTypeID = {$T[$key]}")->fetch_row()[0] ?? 0);
};
/** A session's lines as "classKey|who" => [label, count], class by KEY name ('' = none). */
$lines = static function (int $sessionId) use ($db, $typeIds): array {
    $flip = array_flip($typeIds);
    $out  = [];
    $res  = $db->query("SELECT groupLabel, headcount, classTypeID, who FROM tblAttendanceCounts WHERE sessionID = {$sessionId} ORDER BY sortOrder, countID");
    while ($r = $res->fetch_assoc()) {
        $k = ($r['classTypeID'] === null ? '' : $flip[(int) $r['classTypeID']]) . '|' . ($r['who'] ?? '');
        $out[$k] = [$r['groupLabel'], (int) $r['headcount']];
    }
    return $out;
};
$counts = static function (int $sessionId) use ($lines): array {
    return array_map(static fn (array $l): int => $l[1], $lines($sessionId));
};
$editPage = static function (int $sessionId) use ($http): string {
    return $http('GET', '/attendance/record?edit=' . $sessionId)['body'];
};
$flash = static function () use ($http): string {
    return html_entity_decode(strip_tags($http('GET', '/attendance/record')['body']), ENT_QUOTES, 'UTF-8');
};
$whoWords = (require $repo . $sep . 'web' . $sep . '_core' . $sep . 'data' . $sep . 'attendance-class-defaults.php')['who'];

$base = static fn (string $date) => [
    'action' => 'create', 'serviceTypeID' => (string) $T['ss'], 'sessionDate' => $date, 'sessionTime' => '10:00', 'notes' => '',
    'groups' => ['Visitors'], 'counts' => ['7'],
    'classCount' => [(string) $T['primary'] => '11', (string) $T['youth'] => '22', (string) $T['adult'] => '33'],
    'classWho'   => [(string) $T['kinder'] => ['members' => '4', 'leaders' => '5', 'helpers' => '6']],
];

echo "A. One session for Sabbath School, a count for each class\n";
$form = $http('GET', '/attendance/record')['body'];
check('A the form draws a box for a class', str_contains($form, 'name="classCount[' . $T['primary'] . ']"'), true);
check('A ...three boxes for a class counted by who', [
    str_contains($form, 'name="classWho[' . $T['kinder'] . '][members]"'),
    str_contains($form, 'name="classWho[' . $T['kinder'] . '][leaders]"'),
    str_contains($form, 'name="classWho[' . $T['kinder'] . '][helpers]"'),
], [true, true, true]);
check('A ...no box for a switched-off class or for the group "Children"', [
    str_contains($form, '[' . $T['old'] . ']'),
    str_contains($form, 'classCount[' . $T['children'] . ']'),
], [false, false]);
check('A a class of ANOTHER organisation is not on the form', str_contains($form, '[' . $T['foreignCls'] . ']'), false);
check('A a class of a one-session service is not offered as a service for a NEW record', str_contains($form, '<option value="' . $T['primary'] . '"'), false);
check('A the starter rows are marked so the page can hide them', str_contains($form, 'data-default-row="1"'), true);

$r = $post($base('2026-11-07'));
$ss1 = $lastSession('ss');
check('A saved', [$r['status'], $sessionsOf('ss')], [302, 1]);
$expect = [
    'primary|' => 11, 'youth|' => 22, 'adult|' => 33,
    'kinder|members' => 4, 'kinder|leaders' => 5, 'kinder|helpers' => 6, '|' => 7,
];
check('A every class and who is stored with its own number', $counts($ss1), $expect);
check('A the total adds every box (11+22+33+4+5+6+7)', (int) $db->query("SELECT SUM(headcount) FROM tblAttendanceCounts WHERE sessionID = {$ss1}")->fetch_row()[0], 88);
$l1 = $lines($ss1);
check('A the words kept in the line are the class name, then the kind of person', [
    $l1['primary|'][0],
    $l1['kinder|members'][0],
    $l1['kinder|leaders'][0],
], [
    'Primary ' . $tag,
    'Kindergarten ' . $tag . ' - ' . $whoWords['members']['childrenLabel'],
    'Kindergarten ' . $tag . ' - ' . $whoWords['leaders']['label'],
]);
check('A a typed group beside the classes is a plain line', $l1['|'], ['Visitors', 7]);

echo "B. Editing keeps every class and who\n";
$page = $editPage($ss1);
check('B the edit form shows each saved number in its own box', [
    preg_match('/name="classCount\[' . $T['primary'] . '\]"\s+value="11"/', $page),
    preg_match('/name="classCount\[' . $T['adult'] . '\]"\s+value="33"/', $page),
    preg_match('/name="classWho\[' . $T['kinder'] . '\]\[leaders\]"\s+value="5"/', $page),
], [1, 1, 1]);
check('B ...and the typed group is a typed row', str_contains($page, 'value="Visitors"'), true);
$same = $base('2026-11-07');
$same['action'] = 'update';
$same['sessionID'] = (string) $ss1;
$same['notes'] = 'Only the note changed';
$post($same);
check('B changing only the note leaves every class and who exactly as they were', [$counts($ss1), $lines($ss1)], [$expect, $l1]);
$same['classCount'][(string) $T['youth']] = '25';
$post($same);
$after = $counts($ss1);
check('B changing one number changes only that one', $after, array_merge($expect, ['youth|' => 25]));
// A browser sends an EMPTIED box as an empty value. A box never sent at all is
// refused instead (section L), so this case says it the way a browser does.
$same['classCount'][(string) $T['adult']] = '';
$same['classWho'][(string) $T['kinder']]['leaders'] = '';
$post($same);
$after = $counts($ss1);
check('B an emptied box stores no line (not counted)', [isset($after['adult|']), isset($after['kinder|leaders'])], [false, false]);
check('B ...and the others are still there', [$after['primary|'], $after['kinder|members'], $after['kinder|helpers']], [11, 4, 6]);
$same['classCount'][(string) $T['adult']] = '0';
$post($same);
check('B a typed 0 IS stored as 0', $counts($ss1)['adult|'] ?? null, 0);

echo "C. Refusals: nothing is saved, and the words say why\n";
$n = $allSessions();
$tryWith = static function (string $label, callable $change, string $words) use ($post, $base, $allSessions, &$n, $flash): void {
    $f = $base('2026-10-' . sprintf('%02d', 1 + (int) (crc32($label) % 25)));
    $f = $change($f);
    $post($f);
    check("C {$label}: nothing stored", $allSessions(), $n);
    check("C {$label}: said why", str_contains($flash(), $words), true);
};
$tryWith('a class of another organisation', function (array $f) use ($T) { $f['classCount'][(string) $T['foreignCls']] = '3'; return $f; }, 'that class is not one of yours');
$tryWith('a class of another service', function (array $f) use ($T) { $f['classCount'][(string) $T['otherCls']] = '3'; return $f; }, 'is not a class of this service type');
$tryWith('the service itself as a class', function (array $f) use ($T) { $f['classCount'][(string) $T['ss']] = '3'; return $f; }, 'is not a class of this service type');
$tryWith('a switched-off class', function (array $f) use ($T) { $f['classCount'][(string) $T['old']] = '3'; return $f; }, 'is switched off');
$tryWith('a class that is not a number', function (array $f) { $f['classCount']['abc'] = '3'; return $f; }, 'that is not a class');
$tryWith('a who where the split is off', function (array $f) use ($T) { $f['classWho'] = [(string) $T['primary'] => ['members' => '3']]; return $f; }, 'is not counted by who');
$tryWith('a kind of person that does not exist', function (array $f) use ($T) { $f['classWho'][(string) $T['kinder']]['bogus'] = '3'; return $f; }, 'not a kind of person counted');
$tryWith('one number AND by who on one class', function (array $f) use ($T) { $f['classCount'][(string) $T['kinder']] = '3'; return $f; }, 'both as one number and by who');
$tryWith('a count that is words', function (array $f) use ($T) { $f['classCount'][(string) $T['primary']] = 'lots'; return $f; }, 'must be a whole number');
$tryWith('a negative class count', function (array $f) use ($T) { $f['classCount'][(string) $T['primary']] = '-2'; return $f; }, 'must be a whole number');
$tryWith('a group name that is too long', function (array $f) { $f['groups'] = [str_repeat('x', 101)]; return $f; }, 'is longer than 100 letters');
$tryWith('a who with no class on a plain service', function (array $f) use ($T) { $f['serviceTypeID'] = (string) $T['plain']; $f['classCount'] = []; $f['classWho'] = []; $f['ownWho'] = ['members' => '3']; return $f; }, 'a count by who needs a class');
$f = $base('2026-10-31');
$f['classCount'] = [];
$f['classWho'] = [];
$f['groups'] = [''];
$f['counts'] = [''];
$post($f);
check('C a save with nothing counted anywhere is refused', [$allSessions(), str_contains($flash(), 'At least one headcount group is required')], [$n, true]);
foreach (['classCount' => ['x' => ['nested']], 'classWho' => ['x' => 'flat'], 'ownWho' => ['members' => ['n']]] as $field => $bad) {
    $r = $post(array_merge($base('2026-10-30'), [$field => $bad]));
    check("C {$field} sent as the wrong kind of thing answers 400", [$r['status'], $allSessions()], [400, $n]);
}
// The refused form keeps what was typed in the class boxes.
$f = $base('2026-10-29');
$f['classCount'][(string) $T['old']] = '3';
$f['classCount'][(string) $T['primary']] = '17';
$post($f);
check('C a refused form keeps the class numbers typed', preg_match('/name="classCount\[' . $T['primary'] . '\]"\s+value="17"/', $http('GET', '/attendance/record')['body']), 1);

echo "D. A class switched off or renamed since keeps its record\n";
$f = $base('2026-09-05');
$f['classCount'][(string) $T['late']] = '9';
$post($f);
$ss2 = $lastSession('ss');
$labelBefore = $lines($ss2)['late|'][0];
$db->query("UPDATE tblAttendanceServiceTypes SET isActive = 0, typeName = 'Renamed {$tag}' WHERE serviceTypeID = {$T['late']}");
$page = $editPage($ss2);
check('D the edit form still shows the switched-off class, marked', [preg_match('/name="classCount\[' . $T['late'] . '\]"\s+value="9"/', $page), str_contains($page, '(switched off)')], [1, true]);
$f['action'] = 'update';
$f['sessionID'] = (string) $ss2;
$f['notes'] = 'again';
$post($f);
check('D saving it again keeps that class line', $counts($ss2)['late|'] ?? null, 9);
check('D ...with the words of the day it was recorded (a rename does not rewrite history)', $lines($ss2)['late|'][0], $labelBefore);
$f2 = $f;
$f2['sessionID'] = (string) $ss2;
$f2['classCount'][(string) $T['old']] = '1';
$post($f2);
check('D a different switched-off class is still refused on that record', isset($counts($ss2)['old|']), false);

echo "E. Copy from last copies typed groups, not class lines\n";
$page = $http('GET', '/attendance/record?copyFrom=last&serviceTypeID=' . $T['ss'])['body'];
preg_match_all('/name="groups\[\]"[^>]*?value="([^"]*)"/s', $page, $m);
check('E only the typed group is copied, with no class word in it', $m[1], ['Visitors']);
check('E the class boxes are there, empty', preg_match('/name="classCount\[' . $T['primary'] . '\]"\s+value=""/', $page), 1);

echo "F. A session per class, the class counted by who\n";
$f = [
    'action' => 'create', 'serviceTypeID' => (string) $T['ownCls'], 'sessionDate' => '2026-08-08', 'sessionTime' => '',
    'notes' => '', 'groups' => ['Visitors'], 'counts' => ['2'], 'ownWho' => ['members' => '3', 'leaders' => '4', 'helpers' => '5'],
];
$page = $http('GET', '/attendance/record')['body'];
check('F the form draws the three boxes for that class', str_contains($page, 'name="ownWho[members]"'), true);
$post($f);
$own1 = $lastSession('ownCls');
check('F stored: no class on the line, the who on it', $counts($own1), ['|members' => 3, '|leaders' => 4, '|helpers' => 5, '|' => 2]);
$g = $f;
$g['action'] = 'update';
$g['sessionID'] = (string) $own1;
$g['notes'] = 'edited';
$post($g);
check('F an edit keeps them', $counts($own1), ['|members' => 3, '|leaders' => 4, '|helpers' => 5, '|' => 2]);

echo "G. A service with nothing special works exactly as before\n";
$page = $http('GET', '/attendance/record')['body'];
check('G its starter rows are on the form', preg_match_all('/data-default-row="1"/', $page), 3);
$f = ['action' => 'create', 'serviceTypeID' => (string) $T['plain'], 'sessionDate' => '2026-07-04', 'notes' => '', 'groups' => ['Adults', 'Children'], 'counts' => ['40', '9']];
$post($f);
$pl = $lastSession('plain');
check('G stored as plain lines, no class, no who', [$counts($pl), (int) $db->query("SELECT COUNT(*) FROM tblAttendanceCounts WHERE sessionID = {$pl} AND (classTypeID IS NOT NULL OR who IS NOT NULL)")->fetch_row()[0]], [['|' => 9], 0]);
// (labels differ, so the counts array above collapses to the last plain line: look at both labels.)
check('G both typed groups are there', array_column($db->query("SELECT groupLabel FROM tblAttendanceCounts WHERE sessionID = {$pl} ORDER BY sortOrder, countID")->fetch_all(MYSQLI_ASSOC), 'groupLabel'), ['Adults', 'Children']);

echo "H. Counted twice? A class session and its service on one date warn first\n";
$n = $allSessions();
$f = ['action' => 'create', 'serviceTypeID' => (string) $T['adult'], 'sessionDate' => '2026-11-07', 'notes' => '', 'groups' => ['Adults'], 'counts' => ['30']];
$post($f);
check('H the first press stops', [$allSessions(), str_contains($flash(), 'may count the same people')], [$n, true]);
$f['confirmDuplicate'] = '1';
$f['duplicateOf'] = 'both|' . $T['adult'] . '|2026-11-07';
$post($f);
check('H "Record anyway" stores it (the portal adds, never deducts)', $allSessions(), $n + 1);
$childSession = $lastSession('adult');

echo "I. Changing a record's service type may not strand its classes\n";
$g = $base('2026-11-07');
$g['action'] = 'update';
$g['sessionID'] = (string) $ss1;
$g['serviceTypeID'] = (string) $T['otherSvc'];
$g['classCount'] = [];
$g['classWho'] = [];
$post($g);
check('I refused, and the record is untouched', [(int) $db->query("SELECT serviceTypeID FROM tblAttendanceSessions WHERE sessionID = {$ss1}")->fetch_row()[0], count($counts($ss1))], [$T['ss'], 6]);
check('I said why', str_contains($flash(), 'not classes of the one you chose'), true);

echo "J. The API, same rules\n";
$apiToken = $tokenOn($http('GET', '/')['body']);
$api = static function (string $path, array $body) use (&$apiToken, $state, $port): array {
    $h = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($h, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_POST => true,
        CURLOPT_COOKIEJAR => $state['jar'], CURLOPT_COOKIEFILE => $state['jar'],
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $apiToken],
        CURLOPT_POSTFIELDS => json_encode($body),
    ]);
    $raw  = (string) curl_exec($h);
    $code = (int) curl_getinfo($h, CURLINFO_HTTP_CODE);
    $j = json_decode($raw, true);
    $next = $j['meta']['csrfToken'] ?? null;
    if (is_string($next) === true) {
        $apiToken = $next;
    }
    return ['status' => $code, 'json' => is_array($j) ? $j : [], 'next' => $next, 'raw' => $raw];
};
$n = $allSessions();
$r = $api('/api/attendance/create', [
    'serviceTypeID' => $T['ss'], 'sessionDate' => '2026-06-06',
    'counts' => [
        ['classTypeID' => $T['primary'], 'headcount' => 5],
        ['classTypeID' => (string) $T['kinder'], 'who' => 'leaders', 'headcount' => 2],
        ['groupLabel' => 'Visitors', 'headcount' => 3],
    ],
]);
check('J create with classes answers 201', $r['status'], 201);
$ap = $lastSession('ss');
check('J ...each line stored with its class and who', $counts($ap), ['primary|' => 5, 'kinder|leaders' => 2, '|' => 3]);
check('J ...the portal wrote the words for the class lines', $lines($ap)['kinder|leaders'][0], 'Kindergarten ' . $tag . ' - ' . $whoWords['leaders']['label']);
foreach ([
    'a class of another organisation' => [['classTypeID' => $T['foreignCls'], 'headcount' => 1]],
    'a class of another service'     => [['classTypeID' => $T['otherCls'], 'headcount' => 1]],
    'the same class twice'           => [['classTypeID' => $T['primary'], 'headcount' => 1], ['classTypeID' => $T['primary'], 'headcount' => 2]],
    'a who where the split is off'   => [['classTypeID' => $T['primary'], 'who' => 'members', 'headcount' => 1]],
    'a who that is not one'          => [['classTypeID' => $T['kinder'], 'who' => 'everyone', 'headcount' => 1]],
    'a switched-off class'           => [['classTypeID' => $T['old'], 'headcount' => 1]],
] as $label => $countsBody) {
    $r = $api('/api/attendance/create', ['serviceTypeID' => $T['ss'], 'sessionDate' => '2026-06-13', 'counts' => $countsBody]);
    check("J {$label}: 422 and nothing stored", [$r['status'], $allSessions()], [422, $n + 1]);
    check("J {$label}: the next form token comes back", is_string($r['next']) && $r['next'] !== '', true);
}
$r = $api('/api/attendance/create', ['serviceTypeID' => $T['plain'], 'sessionDate' => '2026-06-20', 'counts' => [['groupLabel' => 'Adults', 'headcount' => 12]]]);
check('J an old-style payload still works', [$r['status'], $counts($lastSession('plain'))], [201, ['|' => 12]]);
$r = $api('/api/attendance/create', ['serviceTypeID' => $T['plain'], 'sessionDate' => '2026-06-27', 'counts' => [['headcount' => 12]]]);
check('J a plain line with no group name is still 400', $r['status'], 400);

// Update
$r = $api('/api/attendance/update?id=' . $ap, ['counts' => [['groupLabel' => 'Adults', 'headcount' => 99]]]);
check('J plain lines over a session that holds classes: 409, nothing changed', [$r['status'], $counts($ap)], [409, ['primary|' => 5, 'kinder|leaders' => 2, '|' => 3]]);
$r = $api('/api/attendance/update?id=' . $ap, ['serviceTypeID' => $T['otherSvc']]);
check('J changing the type away from the classes: 409', $r['status'], 409);
$r = $api('/api/attendance/update?id=' . $ap, ['notes' => 'just a note']);
check('J a change with no counts leaves every line', [$r['status'], $counts($ap)], [200, ['primary|' => 5, 'kinder|leaders' => 2, '|' => 3]]);
$r = $api('/api/attendance/update?id=' . $ap, ['counts' => [
    ['classTypeID' => $T['primary'], 'headcount' => 6],
    ['classTypeID' => $T['kinder'], 'who' => 'leaders', 'headcount' => 2],
    ['groupLabel' => 'Visitors', 'headcount' => 3],
]]);
check('J counts that carry the classes replace them and keep class and who', [$r['status'], $counts($ap)], [200, ['primary|' => 6, 'kinder|leaders' => 2, '|' => 3]]);
$r = $api('/api/attendance/update?id=' . $ap, ['counts' => [['classTypeID' => $T['foreignCls'], 'headcount' => 1]]]);
check('J an update naming another organisation\'s class: 422, unchanged', [$r['status'], $counts($ap)], [422, ['primary|' => 6, 'kinder|leaders' => 2, '|' => 3]]);
$r = $api('/api/attendance/update?id=' . $ap, ['replaceClassLines' => true, 'counts' => [['groupLabel' => 'Adults', 'headcount' => 99]]]);
check('J replaceClassLines true replaces them on purpose', [$r['status'], $counts($ap)], [200, ['|' => 99]]);
$r = $api('/api/attendance/update?id=' . $pl, ['counts' => [['groupLabel' => 'Adults', 'headcount' => 41]]]);
check('J a plain session is replaced by plain lines as always', [$r['status'], $counts($pl)], [200, ['|' => 41]]);
$r2 = $http('GET', '/api/attendance/list?limit=100');
$list = json_decode($r2['body'], true)['data']['sessions'] ?? [];
$mine = array_values(array_filter($list, static fn (array $s): bool => (int) $s['sessionID'] === $childSession));
check('J the list names the parent of a class session', [$mine[0]['parentTypeID'] ?? null, $mine[0]['parentTypeName'] ?? null], [$T['ss'], 'Sabbath School ' . $tag]);
$mine = array_values(array_filter($list, static fn (array $s): bool => (int) $s['sessionID'] === $pl));
check('J ...and null for a top-level type, with no headcount anywhere', [count($mine), array_key_exists('parentTypeID', $mine[0] ?? []) ? $mine[0]['parentTypeID'] : 'missing', array_key_exists('headcount', $mine[0] ?? [])], [1, null, false]);

// ── Round 2 check, findings 1, 2, 3 and 7 (22 December 2026) ─────────────────
// The edit page is read and sent back exactly as a browser would: every field
// the page DREW and did not disable, plus a changed note. That is what makes
// these checks real: the fault was in what the page drew, and a hand-made post
// would have hidden it.
$serialiseForm = static function (string $html, ?int $chooseType = null): array {
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    $xp   = new DOMXPath($dom);
    $form = $xp->query('//form[@id="attendanceForm"]')->item(0);
    $pairs = [];
    if ($form === null) {
        return $pairs;
    }
    foreach ($xp->query('.//input|.//select|.//textarea', $form) as $el) {
        /** @var DOMElement $el */
        $name = $el->getAttribute('name');
        // A browser's script enables the boxes of the CHOSEN type and disables the
        // rest. $chooseType says "the person chose this type in the list": its boxes
        // count as enabled whatever the page was drawn with, the others do not.
        $inPanel = null;
        for ($up = $el->parentNode; $up instanceof DOMElement; $up = $up->parentNode) {
            if ($up->hasAttribute('data-class-panel') === true) {
                $inPanel = (int) $up->getAttribute('data-class-panel');
                break;
            }
        }
        $off = $el->hasAttribute('disabled') === true;
        if ($chooseType !== null && $inPanel !== null) {
            $off = $inPanel !== $chooseType;
        }
        if ($name === '' || $off === true) {
            continue;
        }
        $type = strtolower($el->getAttribute('type'));
        if (in_array($type, ['submit', 'button', 'checkbox', 'radio', 'file'], true) === true) {
            continue;
        }
        if ($el->nodeName === 'select') {
            $value = '';
            $first = true;
            foreach ($xp->query('.//option', $el) as $o) {
                /** @var DOMElement $o */
                if ($first === true) {
                    $value = $o->getAttribute('value');
                    $first = false;
                }
                if ($o->hasAttribute('selected') === true) {
                    $value = $o->getAttribute('value');
                    break;
                }
            }
        } elseif ($el->nodeName === 'textarea') {
            $value = $el->textContent;
        } else {
            $value = $el->getAttribute('value');
        }
        if ($chooseType !== null && $name === 'serviceTypeID') {
            $value = (string) $chooseType;
        }
        $pairs[] = urlencode($name) . '=' . urlencode($value);
    }
    parse_str(implode('&', $pairs), $fields);
    return $fields;
};
/** Open a session's edit page, change the note, press Save. */
$sendBack = static function (int $sessionId, string $note) use ($http, $serialiseForm): array {
    $fields = $serialiseForm($http('GET', '/attendance/record?edit=' . $sessionId)['body']);
    $fields['notes'] = $note;
    return $http('POST', '/attendance/record/save', $fields);
};
$setSplit = static function (string $key, int $on) use ($db, $T): void {
    $db->query("UPDATE tblAttendanceServiceTypes SET splitWho = {$on} WHERE serviceTypeID = {$T[$key]}");
};

echo "L. Switching \"Count by who\" never changes counts already recorded (finding 1)\n";
$f = $base('2027-01-02');
$post($f);
$rt1 = $lastSession('ss');
$want1 = ['primary|' => 11, 'youth|' => 22, 'adult|' => 33, 'kinder|members' => 4, 'kinder|leaders' => 5, 'kinder|helpers' => 6, '|' => 7];
check('L0 the world: a fresh record holds every line', $counts($rt1), $want1);
$labels1 = $lines($rt1);
// 1. Primary recorded as one number, the split then switched ON.
$setSplit('primary', 1);
$edit = $editPage($rt1);
check('L1 Primary (recorded as 11, split now on) is drawn as ONE box holding 11', [
    preg_match('/name="classCount\[' . $T['primary'] . '\]"\s+value="11"/', $edit),
    str_contains($edit, 'classWho[' . $T['primary'] . ']'),
], [1, false]);
$r = $sendBack($rt1, 'a changed note');
check('L1 saved, and every count is exactly as it was', [$r['status'], $counts($rt1), $lines($rt1)], [302, $want1, $labels1]);
$setSplit('primary', 0);
// 2. Kindergarten recorded 4/5/6, the split then switched OFF.
$setSplit('kinder', 0);
$edit = $editPage($rt1);
check('L2 Kindergarten (recorded by who, split now off) is still drawn as three boxes', [
    str_contains($edit, 'name="classWho[' . $T['kinder'] . '][members]"'),
    str_contains($edit, 'classCount[' . $T['kinder'] . ']'),
], [true, false]);
$r = $sendBack($rt1, 'another note');
check('L2 saved, and all three lines are still there with their words', [$r['status'], $counts($rt1), $lines($rt1)], [302, $want1, $labels1]);
$setSplit('kinder', 1);
// 3. Both ways at once is also steady: a class on the record in the OTHER shape.
$setSplit('primary', 1);
$setSplit('kinder', 0);
$r = $sendBack($rt1, 'both switched');
check('L3 both switches flipped: nothing lost', [$r['status'], $counts($rt1)], [302, $want1]);
$setSplit('primary', 0);
$setSplit('kinder', 1);
// A record made AFTER the split changed is still drawn by today's split.
$setSplit('kinder', 0);
$edit = $http('GET', '/attendance/record')['body'];
check('L4 a NEW record follows today\'s setting (Kindergarten now one box)', [
    str_contains($edit, 'name="classCount[' . $T['kinder'] . ']"'),
    str_contains($edit, 'classWho[' . $T['kinder'] . ']'),
], [true, false]);
$setSplit('kinder', 1);
// 5. A class's own session: 3 / 4 / 5 plus Visitors 2, then the split off.
$f = [
    'action' => 'create', 'serviceTypeID' => (string) $T['ownCls'], 'sessionDate' => '2027-01-09', 'sessionTime' => '',
    'notes' => '', 'groups' => ['Visitors'], 'counts' => ['2'], 'ownWho' => ['members' => '3', 'leaders' => '4', 'helpers' => '5'],
];
$post($f);
$rtOwn = $lastSession('ownCls');
$setSplit('ownCls', 0);
$edit = $editPage($rtOwn);
check('L5 the class\'s own session still draws its three boxes after the split goes off', [
    str_contains($edit, 'name="ownWho[members]"'), str_contains($edit, 'name="ownWho[helpers]"'),
], [true, true]);
$r = $sendBack($rtOwn, 'own note');
check('L5 saved, and 3 / 4 / 5 plus Visitors 2 are all still there', [$r['status'], $counts($rtOwn)], [302, ['|members' => 3, '|leaders' => 4, '|helpers' => 5, '|' => 2]]);
// ...and one made while the split is off draws no such boxes.
$other = $http('GET', '/attendance/record')['body'];
check('L5 a NEW record for that class has no by-who boxes while the split is off', str_contains($other, 'name="ownWho[members]"'), false);
$setSplit('ownCls', 1);
// 6. Primary recorded as 11 with split on, Kindergarten 4/5/6 with split off: a record made in
//    the other shape from the start (the API makes one: it accepts what the class allows today).
$setSplit('kinder', 0);
$r = $post($f = [
    'action' => 'create', 'serviceTypeID' => (string) $T['ss'], 'sessionDate' => '2027-01-16', 'sessionTime' => '10:00', 'notes' => '',
    'groups' => [], 'counts' => [], 'classCount' => [(string) $T['kinder'] => '15'],
]);
$rtK = $lastSession('ss');
$setSplit('kinder', 1);
$r = $sendBack($rtK, 'plain then split on');
check('L6 Kindergarten recorded as 15, split now on: 15 is kept', [$r['status'], $counts($rtK)], [302, ['kinder|' => 15]]);

echo "L7. A save that never sent a count the record holds is refused, not applied\n";
$fields = $serialiseForm($editPage($rt1));
unset($fields['classCount'][(string) $T['youth']]);
$fields['notes'] = 'should not be saved';
$r = $http('POST', '/attendance/record/save', $fields);
check('L7 refused, and nothing changed', [$r['status'], $counts($rt1)], [302, $want1]);
check('L7 a plain sentence says why, and what was typed is kept', [
    str_contains($flash(), 'did not send back'),
    (string) ($db->query("SELECT notes FROM tblAttendanceSessions WHERE sessionID = {$rt1}")->fetch_row()[0] ?? ''),
], [true, 'both switched']);
// An EMPTY box is a choice and is still allowed (it removes that one line).
$fields = $serialiseForm($editPage($rt1));
$fields['classCount'][(string) $T['youth']] = '';
$r = $http('POST', '/attendance/record/save', $fields);
$afterEmpty = $counts($rt1);
check('L7 an emptied box still removes only that class', [isset($afterEmpty['youth|']), count($afterEmpty)], [false, 6]);

echo "L8. The API accepts a session's own stored lines after the split went off\n";
$setSplit('kinder', 1);
$apiToken = $tokenOn($http('GET', '/')['body']);
$r = $api('/api/attendance/create', ['serviceTypeID' => $T['ss'], 'sessionDate' => '2027-01-23', 'counts' => [
    ['classTypeID' => $T['kinder'], 'who' => 'members', 'headcount' => 4],
    ['classTypeID' => $T['kinder'], 'who' => 'leaders', 'headcount' => 5],
    ['classTypeID' => $T['primary'], 'headcount' => 8],
]]);
$apiRt = $lastSession('ss');
check('L8 made while the split was on', [$r['status'], $counts($apiRt)], [201, ['kinder|members' => 4, 'kinder|leaders' => 5, 'primary|' => 8]]);
$setSplit('kinder', 0);
$r = $api('/api/attendance/update?id=' . $apiRt, ['notes' => 'n', 'counts' => [
    ['classTypeID' => $T['kinder'], 'who' => 'members', 'headcount' => 4],
    ['classTypeID' => $T['kinder'], 'who' => 'leaders', 'headcount' => 6],
    ['classTypeID' => $T['primary'], 'headcount' => 8],
]]);
check('L8 sending its own lines back after the split went off is accepted (not 422), and a changed number lands', [$r['status'], $counts($apiRt)], [200, ['kinder|members' => 4, 'kinder|leaders' => 6, 'primary|' => 8]]);
$r = $api('/api/attendance/update?id=' . $apiRt, ['counts' => [
    ['classTypeID' => $T['kinder'], 'who' => 'helpers', 'headcount' => 1],
]]);
check('L8 ...but a NEW by-who line for that class is still refused while the split is off', [$r['status'], $counts($apiRt)], [422, ['kinder|members' => 4, 'kinder|leaders' => 6, 'primary|' => 8]]);
$r = $api('/api/attendance/create', ['serviceTypeID' => $T['ss'], 'sessionDate' => '2027-01-30', 'counts' => [['classTypeID' => $T['kinder'], 'who' => 'members', 'headcount' => 1]]]);
check('L8 ...and a new session cannot start by who either', $r['status'], 422);
$setSplit('kinder', 1);

echo "M. \"Record anyway\" always gets there, even when both warnings apply (finding 2)\n";
$post($base('2027-02-06'));                         // the service itself
$f = ['action' => 'create', 'serviceTypeID' => (string) $T['adult'], 'sessionDate' => '2027-02-06', 'sessionTime' => '', 'notes' => '', 'groups' => ['Adults'], 'counts' => ['30']];
$n = $allSessions();
$presses = 0;
$post($f);                                          // first warning (class and its service)
for ($i = 0; $i < 5; $i++) {
    $pg = $http('GET', '/attendance/record')['body'];
    if (preg_match('/name="duplicateOf" value="([^"]*)"/', $pg, $mm) !== 1) {
        break;
    }
    $f['confirmDuplicate'] = '1';
    $f['duplicateOf'] = html_entity_decode($mm[1], ENT_QUOTES, 'UTF-8');
    $post($f);
    $presses++;
}
check('M1 a class session with its service on the date: saved after confirming', [$allSessions(), $presses], [$n + 1, 1]);
// Now a SECOND session of that class with the same (no) time: both warnings apply.
unset($f['confirmDuplicate'], $f['duplicateOf']);
$f['counts'] = ['31'];
$n = $allSessions();
$post($f);
$presses = 0;
for ($i = 0; $i < 6; $i++) {
    $pg = $http('GET', '/attendance/record')['body'];
    if (preg_match('/name="duplicateOf" value="([^"]*)"/', $pg, $mm) !== 1) {
        break;
    }
    $f['confirmDuplicate'] = '1';
    $f['duplicateOf'] = html_entity_decode($mm[1], ENT_QUOTES, 'UTF-8');
    $post($f);
    $presses++;
}
check('M2 both warnings apply: it is saved within two presses of "Record anyway"', [$allSessions(), $presses <= 2], [$n + 1, true]);
// A confirmation given for ANOTHER date does not carry over.
$post($base('2027-02-13'));                         // the service on ANOTHER date
$g = $f;
$g['sessionDate'] = '2027-02-13';
$n = $allSessions();
$post($g);
check('M3 a confirmation given for one date is not good for another (it still asks)', [$allSessions(), str_contains($flash(), 'Nothing has been saved yet')], [$n, true]);

echo "N. A plain line with no class needs its own name, on the page and the API alike (finding 3)\n";
$apiToken = $tokenOn($http('GET', '/')['body']);
$n = $allSessions();
foreach ([
    'classTypeID 0 with no name' => ['classTypeID' => 0, 'headcount' => 5],
    'classTypeID "0" with no name' => ['classTypeID' => '0', 'headcount' => 5],
    'classTypeID 0 with a 150-letter name' => ['classTypeID' => 0, 'groupLabel' => str_repeat('a', 150), 'headcount' => 5],
] as $what => $line) {
    $r = $api('/api/attendance/create', ['serviceTypeID' => $T['plain'], 'sessionDate' => '2027-03-06', 'counts' => [$line]]);
    check("N create, {$what}: 422 and nothing stored", [$r['status'], $allSessions()], [422, $n]);
}
$r = $api('/api/attendance/update?id=' . $pl, ['counts' => [['classTypeID' => 0, 'headcount' => 5]]]);
check('N update with classTypeID 0 and no name: 422, the session is untouched', [$r['status'], $counts($pl)], [422, ['|' => 41]]);
$r = $api('/api/attendance/update?id=' . $pl, ['counts' => [['classTypeID' => 0, 'groupLabel' => str_repeat('b', 150), 'headcount' => 5]]]);
check('N update with classTypeID 0 and a 150-letter name: 422, not 500', [$r['status'], $counts($pl)], [422, ['|' => 41]]);

echo "O. \"Copy from last\" uses the latest session that HAS typed groups (finding 7)\n";
$post([
    'action' => 'create', 'serviceTypeID' => (string) $T['ss'], 'sessionDate' => '2030-01-05', 'sessionTime' => '10:00', 'notes' => '',
    'groups' => [], 'counts' => [], 'classCount' => [(string) $T['youth'] => '9'],
]);
$onlyClasses = $lastSession('ss');
check('O0 the latest session of the service holds class counts only', array_keys($counts($onlyClasses)), ['youth|']);
$page = $http('GET', '/attendance/record?copyFrom=last&serviceTypeID=' . $T['ss'])['body'];
preg_match_all('/name="groups\[\]"[^>]*?value="([^"]*)"/s', $page, $m);
check('O1 the typed groups of the latest session that has some are copied', $m[1], ['Visitors']);
check('O1 and no false "no previous session" is shown', str_contains(html_entity_decode(strip_tags($page), ENT_QUOTES, 'UTF-8'), 'No previous session'), false);
$db->query("DELETE FROM tblAttendanceCounts WHERE sessionID = {$onlyClasses}");
$db->query("DELETE FROM tblAttendanceSessions WHERE sessionID = {$onlyClasses}");

$targetOf = static fn (string $rel): string => $GLOBALS['child'] . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);

// ── Round 3 check, findings 1 to 7 (22 December 2026) ────────────────────────
// Every scenario below reads the REAL edit page and sends back what it drew, as
// a browser would, and returns plain true/false answers so the planted faults
// at the end can run the same scenarios again and must turn the right ones red.
$qRaw = static function (int $sessionId) use ($db): array {
    $out = [];
    $res = $db->query("SELECT classTypeID, who, headcount FROM tblAttendanceCounts WHERE sessionID = {$sessionId} ORDER BY countID");
    while ($r = $res->fetch_assoc()) {
        $out[($r['classTypeID'] ?? '') . '|' . ($r['who'] ?? '')] = (int) $r['headcount'];
    }
    ksort($out);
    return $out;
};
$qTotal = static fn (int $sessionId): int => (int) $db->query("SELECT COALESCE(SUM(headcount),0) FROM tblAttendanceCounts WHERE sessionID = {$sessionId}")->fetch_row()[0];
$qType = static function (string $name, ?int $parent, string $age = 'adult') use ($db, $siteId, $tag): int {
    static $made = 0;
    $made++;
    $slug = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $name)) . '-' . $tag . '-' . $made;
    $full = $name . ' ' . $tag . ' ' . $made;
    $db->query("INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug, recordingMode, ageGroup, splitWho, isActive, sortOrder) VALUES ({$siteId}, " . ($parent === null ? 'NULL' : (string) $parent) . ", '{$full}', '{$slug}', 'per-class', '{$age}', 0, 1, 900)");
    return (int) $db->insert_id;
};
$qMade = [];   // type ids made here, removed at the end and on any exit
register_shutdown_function(static function () use ($db, &$qMade): void {
    if (count($qMade) > 0) {
        $ids = implode(',', array_map('intval', $qMade));
        $db->query("DELETE c FROM tblAttendanceCounts c JOIN tblAttendanceSessions s ON s.sessionID = c.sessionID WHERE s.serviceTypeID IN ({$ids})");
        $db->query("DELETE FROM tblAttendanceCounts WHERE classTypeID IN ({$ids})");
        $db->query("DELETE FROM tblAttendanceSessions WHERE serviceTypeID IN ({$ids})");
        $db->query("UPDATE tblAttendanceServiceTypes SET parentID = NULL WHERE serviceTypeID IN ({$ids})");
        $db->query("DELETE FROM tblAttendanceServiceTypes WHERE serviceTypeID IN ({$ids})");
    }
});
$qRun = 0;
$qD = static fn (string $md): string => (2040 + $GLOBALS['qRun']) . '-' . $md;
$qText = static fn (string $html): string => html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
$freshToken = static fn (): string => $tokenOn($http('GET', '/')['body']);

/** Finding 1: refused edit after a type change, then change the type back and save. */
$qScenarioBackAgain = static function () use ($qD, $base, $post, $lastSession, $counts, $editPage, $serialiseForm, $http, $T, $qText): array {
    $post($base($qD('04-03')));
    $s = $lastSession('ss');
    $want = $counts($s);
    $fields = $serialiseForm($editPage($s), $T['otherSvc']);
    $fields['notes'] = 'moved';
    $r1 = $http('POST', '/attendance/record/save', $fields);
    $page = $editPage($s);                       // the redrawn form, read once
    $said = str_contains($qText($page), 'not classes of the one you chose');
    $back = $serialiseForm($page, $T['ss']);
    $back['notes'] = 'moved and back';
    $http('POST', '/attendance/record/save', $back);
    return [
        'refused first, nothing changed' => $r1['status'] === 302 && $said === true,
        'type changed back and saved: every count is still there' => $counts($s) === $want && count($want) === 7,
    ];
};

/** Finding 2: somebody else adds a class; this page is older. Three ways to be refused, one second press each. */
$qScenarioRefusedOnce = static function () use ($qD, $base, $post, $lastSession, $editPage, $serialiseForm, $http, $db, $T, $qType, &$qMade, $qRaw, $qTotal, $qText, $freshToken): array {
    $out = [];
    foreach (['stale' => 'This record was changed after you opened it', 'noversion' => 'did not send back', 'token' => 'Invalid or expired'] as $way => $words) {
        $post($base($qD('04-1' . count($out))));
        $s = $lastSession('ss');
        $aPage = $serialiseForm($editPage($s));          // A opens the record
        $extra = $qType('Added ' . $way, $T['ss']);       // then a class is added...
        $qMade[] = $extra;
        $bFields = $serialiseForm($editPage($s));         // ...B opens it fresh
        $bFields['classCount'][(string) $extra] = '15';
        $http('POST', '/attendance/record/save', $bFields);
        $b15 = ($qRaw($s)[$extra . '|'] ?? null) === 15;
        $aPage['notes'] = 'from the older page';
        $aPage['csrf_token'] = $way === 'token' ? 'not-a-real-token' : $freshToken();
        if ($way === 'noversion') {
            unset($aPage['loadedVersion']);
        }
        $http('POST', '/attendance/record/save', $aPage);
        $same = ($qRaw($s)[$extra . '|'] ?? null) === 15;
        $page = $editPage($s);                            // the redrawn form
        $says = str_contains($qText($page), $words);
        $boxDrawn = preg_match('/name="classCount\[' . $extra . '\]"\s+value="15"/', $page) === 1;
        $second = $serialiseForm($page);                  // press Save again, as drawn
        $second['notes'] = 'second press';
        $http('POST', '/attendance/record/save', $second);
        $out["{$way}: B saved 15"] = $b15;
        $out["{$way}: refused, 15 still stored, and the page says why"] = $same === true && $says === true;
        $out["{$way}: the box the message names is redrawn holding 15"] = $boxDrawn;
        $out["{$way}: pressing Save again keeps the 15"] = ($qRaw($s)[$extra . '|'] ?? null) === 15;
    }
    return $out;
};

/** Finding 3: a signed-in member who may not see totals gets the SAME answer for a real and a made-up session. */
$qScenarioMember = static function () use ($qD, $db, $siteId, $tag, $http, $tokenOn, &$state, $admin, $base, $post, $lastSession, $qText, $T): array {
    static $member = null;
    if ($member === null) {
        $pw = 'Mm' . bin2hex(random_bytes(8)) . '!9x';
        $name = 'Member ' . $tag;
        $mail = $tag . 'member@selftest.invalid';
        $st = $db->prepare('INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES (?, ?, 1, 0, 0, NOW())');
        $st->bind_param('ss', $name, $mail);
        $st->execute();
        $uid = (int) $db->insert_id;
        $st->close();
        $db->query("INSERT IGNORE INTO tblUserSites (siteID, userID, isActive) VALUES ({$siteId}, {$uid}, 1)");
        $login = 'selftest-m-' . $tag;
        $h = password_hash($pw, PASSWORD_DEFAULT);
        $st = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
        $st->bind_param('iss', $uid, $login, $h);
        $st->execute();
        $st->close();
        $member = ['id' => $uid, 'login' => $login, 'pw' => $pw, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cr-m-' . $tag . '.txt'];
        register_shutdown_function(static function () use ($db, $member): void {
            @unlink($member['jar']);
            $db->query("DELETE FROM tblActivityLogs WHERE userID = {$member['id']}");
            $db->query("DELETE FROM tblLocalAccounts WHERE userID = {$member['id']}");
            $db->query("DELETE FROM tblUserSites WHERE userID = {$member['id']}");
            $db->query("DELETE FROM tblUsers WHERE userID = {$member['id']}");
        });
    }
    $post($base($qD('04-20')));
    $real = $lastSession('ss');
    $fake = $real + 7000;
    $adminJar = $state['jar'];
    $state['jar'] = $member['jar'];
    @unlink($member['jar']);
    $tok = $tokenOn($http('GET', '/login')['body']);
    $http('POST', '/login', ['csrf_token' => $tok, 'username' => $member['login'], 'password' => $member['pw']]);
    $answers = [];
    foreach (['real' => $real, 'made-up' => $fake] as $label => $id) {
        $t = $tokenOn($http('GET', '/')['body']);
        // a post that leaves out a count the real record holds, on the same type
        $r = $http('POST', '/attendance/record/save', [
            'csrf_token' => $t, 'action' => 'update', 'sessionID' => (string) $id, 'serviceTypeID' => (string) $T['ss'],
            'sessionDate' => $qD('04-20'), 'sessionTime' => '10:00', 'notes' => '', 'groups' => ['Visitors'], 'counts' => ['7'],
            'classCount' => [(string) $T['youth'] => '22'],
        ]);
        $follow = $r['location'] !== '' ? $http('GET', preg_replace('~^https?://[^/]+~', '', $r['location']))['body'] : '';
        $answers[$label] = [$r['status'], $r['location'], str_contains($qText($follow), 'holds a count')];
    }
    $state['jar'] = $adminJar;
    return [
        'a member without totals: a real and a made-up session get the identical answer' => $answers['real'] === $answers['made-up'],
        'and neither says the record holds a count' => $answers['real'][2] === false && $answers['made-up'][2] === false,
    ];
};

/** Finding 4: three levels, the middle one a one-session service; moving the record up keeps every count. */
$qScenarioMoveUp = static function () use ($qD, $post, $editPage, $serialiseForm, $http, $db, $siteId, $T, $qType, &$qMade, $qRaw, $qTotal, $qText, $tag): array {
    static $tree = null;
    if ($tree === null) {
        $top = $qType('Move top', null, 'adult');
        $db->query("UPDATE tblAttendanceServiceTypes SET recordingMode = 'one-session', parentID = NULL WHERE serviceTypeID = {$top}");
        $mid = $qType('Move middle', $top, 'children');
        $db->query("UPDATE tblAttendanceServiceTypes SET recordingMode = 'one-session' WHERE serviceTypeID = {$mid}");
        $c1 = $qType('Move one', $mid, 'children');
        $c2 = $qType('Move two', $mid, 'children');
        $tree = [$top, $mid, $c1, $c2];
        array_push($qMade, ...$tree);
    }
    [$top, $mid, $c1, $c2] = $tree;
    $post([
        'action' => 'create', 'serviceTypeID' => (string) $mid, 'sessionDate' => $qD('05-01'), 'sessionTime' => '09:00', 'notes' => '',
        'groups' => ['Visitors'], 'counts' => ['2'], 'classCount' => [(string) $c1 => '11', (string) $c2 => '4'],
    ]);
    $s = (int) $db->query("SELECT MAX(sessionID) FROM tblAttendanceSessions WHERE serviceTypeID = {$mid}")->fetch_row()[0];
    $before = $qRaw($s);
    // a post made by hand that names the new type and none of the held counts
    $t = $http('GET', '/')['body'];
    $hand = $serialiseForm($editPage($s));
    unset($hand['classCount']);
    $hand['serviceTypeID'] = (string) $top;
    $r = $http('POST', '/attendance/record/save', $hand);
    $page = $editPage($s);
    $refused = str_contains($qText($page), 'has no box for') && (int) $db->query("SELECT serviceTypeID FROM tblAttendanceSessions WHERE sessionID = {$s}")->fetch_row()[0] === $mid;
    // the real page, the type chosen in the list
    $moved = $serialiseForm($page, $top);
    $http('POST', '/attendance/record/save', $moved);
    $type = (int) $db->query("SELECT serviceTypeID FROM tblAttendanceSessions WHERE sessionID = {$s}")->fetch_row()[0];
    return [
        'a post naming the new type but none of the held counts is refused with a sentence' => $refused,
        'moved up with the page as drawn: the type changed' => $type === $top,
        'moved up with the page as drawn: 11 + 4 + 2 are all still there' => $qTotal($s) === 17 && $qRaw($s) === $before,
    ];
};

/** Finding 5: split switched off since; only the kinds the record holds are drawn, and saving what is drawn works. */
$qScenarioKinds = static function () use ($qD, $post, $lastSession, $editPage, $serialiseForm, $http, $counts, $setSplit, $T): array {
    $post([
        'action' => 'create', 'serviceTypeID' => (string) $T['ss'], 'sessionDate' => $qD('05-08'), 'sessionTime' => '10:00', 'notes' => '',
        'groups' => [], 'counts' => [], 'classWho' => [(string) $T['kinder'] => ['members' => '4', 'leaders' => '5']],
    ]);
    $s = $lastSession('ss');
    $setSplit('kinder', 0);
    $page = $editPage($s);
    $drawn = [
        str_contains($page, 'name="classWho[' . $T['kinder'] . '][members]"'),
        str_contains($page, 'name="classWho[' . $T['kinder'] . '][leaders]"'),
        str_contains($page, 'name="classWho[' . $T['kinder'] . '][helpers]"'),
    ];
    $fields = $serialiseForm($page);
    $fields['notes'] = 'kinds';
    $r = $http('POST', '/attendance/record/save', $fields);
    $kept = $counts($s) === ['kinder|members' => 4, 'kinder|leaders' => 5];
    $setSplit('kinder', 1);
    return [
        'only the two kinds the record holds are drawn' => $drawn === [true, true, false],
        'saving the page as drawn is accepted and keeps both' => $r['status'] === 302 && $kept === true,
    ];
};

/** Finding 6: the API cannot move a by-who count to a class that does not count by who. */
$qScenarioApiMove = static function () use ($qD, $post, $http, $db, $tokenOn, $api, &$apiToken, $setSplit, $T, $qRaw): array {
    $post([
        'action' => 'create', 'serviceTypeID' => (string) $T['ownCls'], 'sessionDate' => $qD('05-15'), 'sessionTime' => '',
        'notes' => '', 'groups' => [], 'counts' => [], 'ownWho' => ['members' => '3'],
    ]);
    $s = (int) $db->query("SELECT MAX(sessionID) FROM tblAttendanceSessions WHERE serviceTypeID = {$T['ownCls']}")->fetch_row()[0];
    $setSplit('ownCls', 0);
    $apiToken = $tokenOn($http('GET', '/')['body']);
    $r = $api('/api/attendance/update?id=' . $s, ['serviceTypeID' => $T['youth'], 'counts' => [['who' => 'members', 'headcount' => 3]]]);
    $row = $db->query("SELECT serviceTypeID FROM tblAttendanceSessions WHERE sessionID = {$s}")->fetch_row();
    $label = (string) ($db->query("SELECT groupLabel FROM tblAttendanceCounts WHERE sessionID = {$s} LIMIT 1")->fetch_row()[0] ?? '');
    $setSplit('ownCls', 1);
    return [
        'moving a by-who count to a class that does not count by who is refused (422)' => $r['status'] === 422,
        'the session keeps its type and its own words' => (int) $row[0] === $T['ownCls'] && str_contains($label, 'Own Class'),
    ];
};

/** Round 4 finding 1: after ANY earlier refusal the redrawn page still carries the OLD version, so the next Save is refused for somebody else's changes. */
$qScenarioTwoEditors = static function () use ($qD, $base, $post, $lastSession, $editPage, $serialiseForm, $http, $T, $qRaw, $qTotal, $qText, $freshToken): array {
    $out = [];
    foreach (['token' => 'two tabs: the other tab is refused for its token first', 'slip' => 'a typing slip in one count', 'date' => 'an empty date', 'type' => 'a wrong service type picked, then changed back'] as $way => $label) {
        $post($base($qD('05-1' . count($out))));
        $s = $lastSession('ss');
        $aPage = $serialiseForm($editPage($s));                 // A opens the record
        $b = $serialiseForm($editPage($s));                     // B opens it too and saves boxes A's page already drew
        $b['classCount'][(string) $T['primary']] = '44';
        $b['classCount'][(string) $T['youth']] = '99';
        $b['counts'][0] = '70';
        $http('POST', '/attendance/record/save', $b);
        $bTotal = $qTotal($s);
        $bLines = $qRaw($s);
        $first = $aPage;
        $first['csrf_token'] = $way === 'token' ? $first['csrf_token'] : $freshToken();   // the old token is dead after B's save
        if ($way === 'slip') {
            $first['classCount'][(string) $T['primary']] = 'abc';
        } elseif ($way === 'date') {
            $first['sessionDate'] = '';
        } elseif ($way === 'type') {
            $first['serviceTypeID'] = (string) $T['otherSvc'];
        }
        $http('POST', '/attendance/record/save', $first);
        $page = $editPage($s);                                  // the redrawn form
        $second = $serialiseForm($page, $way === 'type' ? $T['ss'] : null);
        if ($way === 'type') {
            $second['serviceTypeID'] = (string) $T['ss'];
        } elseif ($way === 'slip') {
            $second['classCount'][(string) $T['primary']] = '12';       // A corrects the slip and presses Save
        } elseif ($way === 'date') {
            $second['sessionDate'] = $qD('05-28');                      // A fills the date in and presses Save
        }
        $http('POST', '/attendance/record/save', $second);
        $after = $editPage($s);
        $out["{$way}: B's changes (184 here) are still stored after A's second press"] = $bTotal > 0 && $qTotal($s) === $bTotal && $qRaw($s) === $bLines;
        $out["{$way}: A is told somebody else changed the record"] = str_contains($qText($after), 'This record was changed after you opened it');
    }
    return $out;
};

/** Round 4 finding 4: a box emptied on purpose stays empty on the redraw after a refusal (token). */
$qScenarioEmptied = static function () use ($qD, $base, $post, $lastSession, $editPage, $serialiseForm, $http, $T): array {
    $post($base($qD('05-30')));
    $s = $lastSession('ss');
    $f = $serialiseForm($editPage($s));
    $f['classCount'][(string) $T['primary']] = '';
    $f['csrf_token'] = 'not-a-real-token';
    $http('POST', '/attendance/record/save', $f);
    $box = $serialiseForm($editPage($s))['classCount'][(string) $T['primary']] ?? 'missing';
    return ['a box emptied on purpose is not filled again on the redraw' => $box === ''];
};

/** Round 4 finding 2: the "somebody else changed this" page shows the STORED service type. */
$qScenarioStoredType = static function () use ($qD, $post, $db, $siteId, $editPage, $serialiseForm, $http, $qType, &$qMade, $freshToken): array {
    $p1 = $qType('Plain one', null);
    $p2 = $qType('Plain two', null);
    $qMade[] = $p1;
    $qMade[] = $p2;
    $post(['action' => 'create', 'serviceTypeID' => (string) $p1, 'sessionDate' => $qD('06-01'), 'sessionTime' => '10:00', 'notes' => '', 'groups' => ['Visitors'], 'counts' => ['7']]);
    $s = (int) $db->query("SELECT MAX(sessionID) FROM tblAttendanceSessions WHERE serviceTypeID = {$p1}")->fetch_row()[0];
    $a = $serialiseForm($editPage($s));
    $b = $serialiseForm($editPage($s));
    $b['serviceTypeID'] = (string) $p2;
    $http('POST', '/attendance/record/save', $b);
    $a['csrf_token'] = $freshToken();
    $a['notes'] = 'from the older page';
    $http('POST', '/attendance/record/save', $a);
    $shown = $serialiseForm($editPage($s))['serviceTypeID'] ?? '';
    return ['after the refusal the page offers the stored service type, not the older one' => $shown === (string) $p2];
};

/** Round 4 finding 4: counts typed under a refused wrong service type are said to be reset. */
$qScenarioNotice = static function () use ($qD, $base, $post, $lastSession, $editPage, $serialiseForm, $http, $T, $freshToken): array {
    $post($base($qD('06-10')));
    $s = $lastSession('ss');
    $f = $serialiseForm($editPage($s));
    $f['serviceTypeID'] = (string) $T['otherSvc'];
    $f['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $f);
    $page = $editPage($s);
    $g = $serialiseForm($editPage($s));
    $g['csrf_token'] = 'not-a-real-token';
    $http('POST', '/attendance/record/save', $g);
    $plain = $editPage($s);
    return [
        'the redraw after a refused type says the typed counts were not carried over' => str_contains($page, 'data-typed-for-other-type'),
        'and an ordinary token refusal does not say it' => str_contains($plain, 'data-typed-for-other-type') === false,
    ];
};

// Events made by the round-5 scenarios, removed at the end and on any exit.
$qEvents = [];
register_shutdown_function(static function () use ($db, &$qEvents): void {
    if (count($qEvents) > 0) {
        $ids = implode(',', array_map('intval', $qEvents));
        $db->query("UPDATE tblAttendanceSessions SET eventID = NULL WHERE eventID IN ({$ids})");
        $db->query("DELETE FROM tblEvents WHERE eventID IN ({$ids})");
    }
});
$qEvent = static function (int $daysFromToday, string $status = 'published', int $isPublic = 1) use ($db, $siteId, $tag, &$qEvents): int {
    static $n = 0;
    $n++;
    $start = date('Y-m-d 10:00:00', time() + $daysFromToday * 86400);
    $slug = 'qev-' . $tag . '-' . $n;
    $db->query("INSERT INTO tblEvents (siteID, eventSlug, eventName, description, startDateTime, endDateTime, timezone, status, isPublic, isDeleted) "
        . "VALUES ({$siteId}, '{$slug}', 'Round5 Event {$n}', 'x', '{$start}', '{$start}', 'UTC', '{$status}', {$isPublic}, 0)");
    $qEvents[] = (int) $db->insert_id;
    return (int) $db->insert_id;
};

/** Round 5 finding 1: a stored event outside the "nearby" list is still drawn, selected, and one edit does not delete the link. */
$qScenarioEventLink = static function () use ($qD, $base, $post, $lastSession, $editPage, $serialiseForm, $http, $db, $qEvent, $qText, $freshToken): array {
    $out = [];
    $cases = ['60 days past' => [-60, 'published', 1], '45 days ahead' => [45, 'published', 1], '5 days past' => [-5, 'published', 1],
        'unpublished, 60 days past' => [-60, 'draft', 1], 'members-only, 60 days past' => [-60, 'published', 0]];
    $i = 0;
    foreach ($cases as $label => [$days, $status, $pub]) {
        $i++;
        $ev = $qEvent($days, $status, $pub);
        $post($base($qD('07-0' . $i)));
        $s = $lastSession('ss');
        $db->query("UPDATE tblAttendanceSessions SET eventID = {$ev} WHERE sessionID = {$s}");
        $page = $editPage($s);
        $drawn = preg_match('/<option value="' . $ev . '"\s+selected/', $page) === 1;
        $f = $serialiseForm($page);
        $f['notes'] = 'one edit';
        $f['csrf_token'] = $freshToken();
        $http('POST', '/attendance/record/save', $f);
        $kept = (int) $db->query("SELECT COALESCE(eventID, 0) FROM tblAttendanceSessions WHERE sessionID = {$s}")->fetch_row()[0];
        $out["{$label}: the stored event is drawn, selected"] = $drawn;
        $out["{$label}: one edit keeps the link"] = $kept === $ev;
    }
    // Two editors: B links an old event; A's page is older.
    $ev = $qEvent(-60);
    $post($base($qD('07-09')));
    $s = $lastSession('ss');
    $a = $serialiseForm($editPage($s));
    $b = $serialiseForm($editPage($s));
    $b['eventID'] = (string) $ev;
    $http('POST', '/attendance/record/save', $b);
    $a['notes'] = 'older page';
    $a['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $a);
    $page = $editPage($s);
    $drawn = preg_match('/<option value="' . $ev . '"\s+selected/', $page) === 1;
    $second = $serialiseForm($page);
    $second['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $second);
    $kept = (int) $db->query("SELECT COALESCE(eventID, 0) FROM tblAttendanceSessions WHERE sessionID = {$s}")->fetch_row()[0];
    $out['two editors: A is refused, the page shows B\'s event, and A\'s next Save keeps it'] = $drawn === true && $kept === $ev;
    return $out;
};

/** Round 5 finding 2: the "not carried over" notice appears only when typed counts really have no box. */
$qScenarioNoticeTrue = static function () use ($qD, $post, $db, $editPage, $serialiseForm, $http, $qType, &$qMade, $T, $freshToken): array {
    $p1 = $qType('Plain three', null);
    $p2 = $qType('Plain four', null);
    $qMade[] = $p1;
    $qMade[] = $p2;
    $post(['action' => 'create', 'serviceTypeID' => (string) $p1, 'sessionDate' => $qD('07-10'), 'sessionTime' => '10:00', 'notes' => '', 'groups' => ['Visitors'], 'counts' => ['7']]);
    $s = (int) $db->query("SELECT MAX(sessionID) FROM tblAttendanceSessions WHERE serviceTypeID = {$p1}")->fetch_row()[0];
    // plain record, pick Sabbath School, Primary 13, empty date: the box shows 13, so no notice
    $f = $serialiseForm($editPage($s), $T['ss']);
    $f['serviceTypeID'] = (string) $T['ss'];
    $f['classCount'][(string) $T['primary']] = '13';
    $f['sessionDate'] = '';
    $f['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $f);
    $page = $editPage($s);
    $box = preg_match('/name="classCount\[' . $T['primary'] . '\]"\s+value="13"/', $page) === 1;
    $noNotice = str_contains($page, 'data-typed-for-other-type') === false;
    // somebody else moves the record, this person typed nothing and picked nothing: no notice
    $a = $serialiseForm($editPage($s));
    $b = $serialiseForm($editPage($s));
    $b['serviceTypeID'] = (string) $p2;
    $http('POST', '/attendance/record/save', $b);
    $a['sessionDate'] = '';
    $a['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $a);
    $page2 = $editPage($s);
    return [
        'carried over: Sabbath School chosen, Primary 13 still in its box' => $box === true,
        'carried over: so the notice is not shown' => $noNotice === true,
        'somebody else moved the record and nothing was typed: no notice' => str_contains($page2, 'data-typed-for-other-type') === false,
    ];
};

/** Round 5 finding 5: a post that carried no version is redrawn with no version either. */
$qScenarioNoVersion = static function () use ($qD, $base, $post, $lastSession, $editPage, $serialiseForm, $http, $freshToken): array {
    $post($base($qD('07-11')));
    $s = $lastSession('ss');
    $f = $serialiseForm($editPage($s));
    unset($f['loadedVersion']);
    $f['sessionDate'] = '';
    $f['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $f);
    $page = $editPage($s);
    $shown = preg_match('/name="loadedVersion"\s+value="([^"]*)"/', $page, $m) === 1 ? $m[1] : 'missing';
    return ['a refusal of a post with no version is redrawn with an empty version' => $shown === ''];
};

/** Round 5: the "somebody else" page shows ALL stored fields, never the older page's. */
$qScenarioStoredFields = static function () use ($qD, $post, $db, $editPage, $serialiseForm, $http, $qType, &$qMade, $qEvent, $freshToken): array {
    $p1 = $qType('Plain five', null);
    $p6 = $qType('Plain six', null);
    $qMade[] = $p1;
    $qMade[] = $p6;
    $ev = $qEvent(1);
    $post(['action' => 'create', 'serviceTypeID' => (string) $p1, 'sessionDate' => $qD('07-12'), 'sessionTime' => '10:00', 'notes' => 'orig', 'groups' => ['Visitors'], 'counts' => ['7']]);
    $s = (int) $db->query("SELECT MAX(sessionID) FROM tblAttendanceSessions WHERE serviceTypeID = {$p1}")->fetch_row()[0];
    $a = $serialiseForm($editPage($s));
    $b = $serialiseForm($editPage($s));
    $b['sessionDate'] = $qD('07-13');
    $b['sessionTime'] = '11:30';
    $b['eventID'] = (string) $ev;
    $b['notes'] = 'from B';
    $b['serviceTypeID'] = (string) $p6;
    $http('POST', '/attendance/record/save', $b);
    $a['sessionDate'] = $qD('07-14');
    $a['sessionTime'] = '12:45';
    $a['eventID'] = '';
    $a['notes'] = 'from A';
    $a['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $a);
    $shown = $serialiseForm($editPage($s));
    return [
        'the page shows the stored date' => ($shown['sessionDate'] ?? '') === $qD('07-13'),
        'the page shows the stored time' => substr((string) ($shown['sessionTime'] ?? ''), 0, 5) === '11:30',
        'the page shows the stored event' => ($shown['eventID'] ?? '') === (string) $ev,
        'the page shows the stored notes' => ($shown['notes'] ?? '') === 'from B',
        'the page shows the stored type' => ($shown['serviceTypeID'] ?? '') === (string) $p6,
    ];
};

/** Choosing "no event" really removes a record's link: with one editor, after a refused save, after a stale refusal, and when the event was deleted. */
$qScenarioEventRemove = static function () use ($qD, $base, $post, $lastSession, $editPage, $serialiseForm, $http, $db, $qEvent, $freshToken): array {
    $stored = static fn (int $s): int => (int) $db->query("SELECT COALESCE(eventID, 0) FROM tblAttendanceSessions WHERE sessionID = {$s}")->fetch_row()[0];
    $link = static function () use ($qD, $base, $post, $lastSession, $db, $qEvent): array {
        static $n = 0;
        $n++;
        $ev = $qEvent(-3);
        $post($base($qD('08-0' . $n)));
        $s = $lastSession('ss');
        $db->query("UPDATE tblAttendanceSessions SET eventID = {$ev} WHERE sessionID = {$s}");
        return [$s, $ev];
    };
    $out = [];
    // One editor, choose none, save.
    [$s, $ev] = $link();
    $f = $serialiseForm($editPage($s));
    $out['one editor: the linked event is drawn selected first'] = ($f['eventID'] ?? '') === (string) $ev;
    $f['eventID'] = '';
    $f['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $f);
    $out['one editor: choosing none removes the link'] = $stored($s) === 0;
    // A refused save in between (no date), then none again.
    [$s, $ev] = $link();
    $f = $serialiseForm($editPage($s));
    $f['eventID'] = '';
    $f['sessionDate'] = '';
    $f['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $f);
    $out['refused save: nothing changes, the link is still there'] = $stored($s) === $ev;
    $g = $serialiseForm($editPage($s));
    $g['eventID'] = '';
    $g['sessionDate'] = $qD('08-20');
    $g['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $g);
    $out['after a refused save: choosing none removes the link'] = $stored($s) === 0;
    // Somebody else saved first (stale refusal), then none again on the page shown.
    [$s, $ev] = $link();
    $a = $serialiseForm($editPage($s));
    $b = $serialiseForm($editPage($s));
    $b['notes'] = 'from B';
    $http('POST', '/attendance/record/save', $b);
    $a['eventID'] = '';
    $a['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $a);
    $out['stale refusal: the link is still there'] = $stored($s) === $ev;
    $c = $serialiseForm($editPage($s));
    $c['eventID'] = '';
    $c['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $c);
    $out['after a stale refusal: choosing none removes the link'] = $stored($s) === 0;
    // The event was deleted: the next save drops the link.
    [$s, $ev] = $link();
    $db->query("UPDATE tblEvents SET isDeleted = 1 WHERE eventID = {$ev}");
    $d = $serialiseForm($editPage($s));
    $d['notes'] = 'event is gone';
    $d['csrf_token'] = $freshToken();
    $http('POST', '/attendance/record/save', $d);
    $out['a deleted event: the next save drops the link'] = $stored($s) === 0;
    return $out;
};

$qScenarios = [
    'back' => $qScenarioBackAgain, 'refused' => $qScenarioRefusedOnce, 'member' => $qScenarioMember,
    'up' => $qScenarioMoveUp, 'kinds' => $qScenarioKinds, 'api' => $qScenarioApiMove,
    'twotab' => $qScenarioTwoEditors, 'emptied' => $qScenarioEmptied, 'storedtype' => $qScenarioStoredType, 'notice' => $qScenarioNotice,
    'eventlink' => $qScenarioEventLink, 'noticetrue' => $qScenarioNoticeTrue, 'noversion' => $qScenarioNoVersion, 'fields' => $qScenarioStoredFields, 'eventremove' => $qScenarioEventRemove,
];
echo "Q. Round 3 findings: a refused form never drops a count, and the answers match D-109\n";
$qGood = [];
foreach ($qScenarios as $key => $fn) {
    $qRun++;
    foreach ($fn() as $label => $ok) {
        $qGood[$key][$label] = $ok;
        check("Q {$key}: {$label}", $ok, true);
    }
}

// Planted faults for Q: each is put in the copy of web/, the server restarted, the
// same scenarios run again, and the named one must turn red; then byte-identical.
$qPlants = [
    'Q-P1 a box is drawn empty unless its type is the chosen one' => ['_apps/attendance/record.php',
        "value=\"<?php echo htmlspecialchars((string) (\$prefill['class'][\$cid] ?? ''), ENT_QUOTES, 'UTF-8'); ?>\"",
        "value=\"<?php echo htmlspecialchars((string) (\$active === true ? (\$prefill['class'][\$cid] ?? '') : ''), ENT_QUOTES, 'UTF-8'); ?>\"", 'back'],
    'Q-P2 a refused edit is redrawn from the old post alone' => ['_apps/attendance/record.php',
        "if (\$editSession !== null) {\n    foreach (\$editCounts as \$ec) {", "if (\$editSession !== null && \$old === null) {\n    foreach (\$editCounts as \$ec) {", 'refused'],
    'Q-P3 a type change skips the "was it sent" test' => ['_apps/attendance/record/save.php',
        "if (\$existing !== null) {\n    \$typeChanged", "if (\$existing !== null && \$existing['typeId'] === \$serviceTypeID) {\n    \$typeChanged", 'up'],
    'Q-P4 the "changed since you opened it" test never fires' => ['_apps/attendance/record/save.php',
        "hash_equals(\$seenVersion, (string) \$_POST['loadedVersion']) === false", 'false', 'refused'],
    'Q-P5 the permission test no longer runs first' => ['_apps/attendance/record/save.php',
        "\$siteId, App::isAdmin(), App::isRootAdmin()) === false) {\n        \$_SESSION['flash_msg']  = 'Attendance session not found.';",
        "\$siteId, App::isAdmin(), App::isRootAdmin()) === false && false) {\n        \$_SESSION['flash_msg']  = 'Attendance session not found.';", 'member'],
    'Q-P6 every kind of person is drawn again' => ['_apps/attendance/record.php',
        "if (\$drawSplit === true && \$c['split'] === false) {", "if (false) {", 'kinds'],
    'Q-P7 a stored by-who line licenses another type' => ['_core/AttendanceClasses.php',
        "\$sameType = \$existing !== null && (int) \$existing['typeId'] === \$sessionTypeId;", "\$sameType = \$existing !== null;", 'api'],
    'Q-P8 a refusal does not keep the version the refused page carried' => ['_apps/attendance/record/save.php',
        "'loadedVersion' => (string) (\$_POST['loadedVersion'] ?? ''),", "'loadedVersion' => '',", 'twotab'],
    'Q-P9 a box emptied on purpose is filled again on the redraw' => ['_apps/attendance/record.php',
        "        \$prefill['class'][(int) \$k] = (string) \$v;", "        if ((string) \$v !== '') { \$prefill['class'][(int) \$k] = (string) \$v; }", 'emptied'],
    'Q-P10 the older page\'s service type is kept after a "somebody else" refusal' => ['_apps/attendance/record.php',
        "if (\$old !== null && (\$old['stale'] ?? false) !== true) {", "if (\$old !== null) {", 'storedtype'],
    'Q-P11 the "typed counts not carried over" notice is never shown' => ['_apps/attendance/record.php',
        "<?php if (\$typedForOtherType === true): ?>", "<?php if (false): ?>", 'notice'],
    'Q-P12 the record\'s own stored event is not added to the list' => ['_apps/attendance/record.php',
        "if (\$storedEventId > 0) {", "if (false) {", 'eventlink'],
    'Q-P13 the notice is shown for any other type, typed counts or not' => ['_apps/attendance/record.php',
        "\$typedForOtherType = false;\nif (\$old !== null && \$refusedAsStale === false && \$editSession !== null) {",
        "\$typedForOtherType = \$old !== null && \$refusedAsStale === false && \$editSession !== null && (int) \$old['serviceTypeID'] !== (int) \$editSession['serviceTypeID'];\nif (false) {", 'noticetrue'],
    'Q-P14 a refusal of a post with no version prints today\'s version' => ['_apps/attendance/record.php',
        "\$shownVersion = (string) (\$old['loadedVersion'] ?? '');", "\$shownVersion = \$pageVersion;", 'noversion'],
    'Q-P15b the stale page shows the older page\'s sessionDate' => ['_apps/attendance/record.php',
        "\$formValues = \$editSession ?? [];", "\$formValues = \$old !== null ? ['serviceTypeID' => \$editSession['serviceTypeID'], 'sessionDate' => \$old['sessionDate'], 'sessionTime' => \$editSession['sessionTime'], 'eventID' => \$editSession['eventID'], 'notes' => \$editSession['notes']] : (\$editSession ?? []);", 'fields'],
    'Q-P15c the stale page shows the older page\'s sessionTime' => ['_apps/attendance/record.php',
        "\$formValues = \$editSession ?? [];", "\$formValues = \$old !== null ? ['serviceTypeID' => \$editSession['serviceTypeID'], 'sessionDate' => \$editSession['sessionDate'], 'sessionTime' => \$old['sessionTime'], 'eventID' => \$editSession['eventID'], 'notes' => \$editSession['notes']] : (\$editSession ?? []);", 'fields'],
    'Q-P15d the stale page shows the older page\'s eventID' => ['_apps/attendance/record.php',
        "\$formValues = \$editSession ?? [];", "\$formValues = \$old !== null ? ['serviceTypeID' => \$editSession['serviceTypeID'], 'sessionDate' => \$editSession['sessionDate'], 'sessionTime' => \$editSession['sessionTime'], 'eventID' => \$old['eventID'], 'notes' => \$editSession['notes']] : (\$editSession ?? []);", 'fields'],
    'Q-P15e the stale page shows the older page\'s notes' => ['_apps/attendance/record.php',
        "\$formValues = \$editSession ?? [];", "\$formValues = \$old !== null ? ['serviceTypeID' => \$editSession['serviceTypeID'], 'sessionDate' => \$editSession['sessionDate'], 'sessionTime' => \$editSession['sessionTime'], 'eventID' => \$editSession['eventID'], 'notes' => \$old['notes']] : (\$editSession ?? []);", 'fields'],
    'Q-P16 saving with no event leaves the old link in place' => ['_apps/attendance/record/save.php',
        "serviceTypeID = ?, eventID = ?, sessionDate = ?, sessionTime = ?, notes = ?, updatedByID = ? '", "serviceTypeID = ?, eventID = COALESCE(?, eventID), sessionDate = ?, sessionTime = ?, notes = ?, updatedByID = ? '", 'eventremove'],
    'Q-P15a the stale page shows the older page\'s serviceTypeID' => ['_apps/attendance/record.php',
        "\$formValues = \$editSession ?? [];", "\$formValues = \$old !== null ? ['serviceTypeID' => \$old['serviceTypeID'], 'sessionDate' => \$editSession['sessionDate'], 'sessionTime' => \$editSession['sessionTime'], 'eventID' => \$editSession['eventID'], 'notes' => \$editSession['notes']] : (\$editSession ?? []);", 'fields'],
];
foreach ($qPlants as $name => [$rel, $find, $replace, $key]) {
    $file = $targetOf($rel);
    $orig = (string) file_get_contents($file);
    if (substr_count($orig, $find) !== 1) {
        refuse("plant {$name}: the text to change is not there exactly once (" . substr_count($orig, $find) . ')');
    }
    file_put_contents($file, str_replace($find, $replace, $orig));
    $startServer();
    $waitForServer();
    $keep = [$passed, $failed];
    ob_start();
    $qRun++;
    $res = $qScenarios[$key]();
    ob_end_clean();
    [$passed, $failed] = $keep;
    check("{$name}: turns scenario \"{$key}\" red", in_array(false, $res, true), true);
    file_put_contents($file, $orig);
    check("{$name}: put back byte for byte", md5_file($file), md5_file($repo . $sep . 'web' . $sep . str_replace('/', $sep, $rel)));
}
$startServer();
$waitForServer();
$again = [];
foreach ($qScenarios as $key => $fn) {
    $qRun++;
    $again[$key] = in_array(false, $fn(), true) === false;
}
check('Q restored: every scenario is green again', $again, ['back' => true, 'refused' => true, 'member' => true, 'up' => true, 'kinds' => true, 'api' => true, 'twotab' => true, 'emptied' => true, 'storedtype' => true, 'notice' => true, 'eventlink' => true, 'noticetrue' => true, 'noversion' => true, 'fields' => true, 'eventremove' => true]);

// Source-text pins for what one worker cannot reach by timing (two requests never overlap here).
$recSrc = (string) file_get_contents($repo . $sep . 'web' . $sep . '_apps' . $sep . 'attendance' . $sep . 'record.php');
$updSrc = (string) file_get_contents($repo . $sep . 'web' . $sep . '_apps' . $sep . 'attendance' . $sep . 'api' . $sep . 'update.php');
check('Q round 5: the page reads the version before the session row (a save between the two reads is then detected)',
    strpos($recSrc, 'AttendanceClasses::versionOf(') !== false && strpos($recSrc, 'AttendanceClasses::versionOf(') < strpos($recSrc, 'SELECT s.*'), true);
check('Q round 5: the API answers 404 when its lock finds no row, and judges the lines again under the lock',
    str_contains($updSrc, '$lockedRow === null') && str_contains($updSrc, "throw new \\DomainException('Attendance session not found', 404)") && str_contains($updSrc, '$linesNow = AttendanceClasses::existingLines('), true);
check('Q round 5: the API\'s lock is read after the transaction starts and before any write',
    strpos($updSrc, 'App::beginTransaction()') < strpos($updSrc, 'FOR UPDATE') && strpos($updSrc, 'FOR UPDATE') < strpos($updSrc, 'UPDATE tblAttendanceSessions SET'), true);

echo "K. Planted faults: each must turn its check red, then be put back byte for byte\n";
$plants = [
    // name => [file under web/, find, replace, the check that must go red (a label prefix)]
    'P1 the edit forgets class and who' => ['_apps/attendance/record/save.php', "\$stmtCount->bind_param('isiiis', \$sessionID, \$g['label'], \$g['count'], \$g['sort'], \$g['class'], \$g['who']);", "\$g['class'] = null; \$g['who'] = null; \$stmtCount->bind_param('isiiis', \$sessionID, \$g['label'], \$g['count'], \$g['sort'], \$g['class'], \$g['who']);", 'B'],
    'P2 the organisation test on a class is gone' => ['_core/AttendanceClasses.php', "if (isset(\$map[\$classId]) === false) {\n                \$errors[] = \"{\$where}: that class is not one of yours.\";", "if (false) {\n                \$errors[] = \"{\$where}: that class is not one of yours.\";", 'C'],
    'P3 the API 409 is gone' => ['_apps/attendance/api/update.php', "(\$body['replaceClassLines'] ?? false) !== true", 'false', 'J'],
    'P4 copy from last copies class lines too' => ['_apps/attendance/record.php', ' AND classTypeID IS NULL AND who IS NULL ORDER BY sortOrder, countID', ' ORDER BY sortOrder, countID', 'E'],
    'P5 an empty box is stored as 0' => ['_apps/attendance/record/save.php', "if (\$raw === '') {\n        return null;", "if (\$raw === '') {\n        return 0;", 'B'],
    'P6 a class of another service is accepted' => ['_core/AttendanceClasses.php', "if (\$classId === \$sessionTypeId || self::isBelow(\$map, \$classId, \$sessionTypeId) === false) {", "if (\$classId === \$sessionTypeId) {", 'C'],
];
$plantNo = 0;
foreach ($plants as $name => [$rel, $find, $replace, $mustBeRed]) {
    $plantNo++;
    $file = $targetOf($rel);
    $orig = (string) file_get_contents($file);
    if (substr_count($orig, $find) !== 1) {
        refuse("plant {$name}: the text to change is not there exactly once (" . substr_count($orig, $find) . ')');
    }
    file_put_contents($file, str_replace($find, $replace, $orig));
    $startServer();
    $waitForServer();
    // Re-sign in after the restart (the session files survive, the cookie jar too).
    $before = $failed;
    ob_start();
    $planted = [];
    // Run the checks again quietly: only the ones named by the plant are looked at.
    $rerun = static function () use ($plantNo, $post, $base, $T, $counts, $lastSession, $allSessions, $db, $http, $tokenOn, $flash, $editPage, $lines, $tag): array {
        $got = [];
        // B: edit keeps; and an empty box stores nothing
        $f = $base('2025-0' . $plantNo . '-01');
        $post($f);
        $s = $lastSession('ss');
        $f['action'] = 'update';
        $f['sessionID'] = (string) $s;
        $f['notes'] = 'x';
        $f['classCount'][(string) $T['adult']] = '';
        $post($f);
        $c = $counts($s);
        $got['B'] = ($c['primary|'] ?? null) === 11 && ($c['kinder|members'] ?? null) === 4 && isset($c['adult|']) === false;
        // C: another organisation's / another service's class refused
        $before = $allSessions();
        $g = $base('2025-0' . $plantNo . '-02');
        $g['classCount'][(string) $T['foreignCls']] = '3';
        $post($g);
        $refusedOrg = str_contains($flash(), 'that class is not one of yours');
        $g2 = $base('2025-0' . $plantNo . '-03');
        $g2['classCount'][(string) $T['otherCls']] = '3';
        $post($g2);
        $got['C'] = $allSessions() === $before && $refusedOrg === true && str_contains($flash(), 'is not a class of this service type');
        // E: copy from last
        $page = $http('GET', '/attendance/record?copyFrom=last&serviceTypeID=' . $T['ss'])['body'];
        preg_match_all('/name="groups\[\]"[^>]*?value="([^"]*)"/s', $page, $m);
        $got['E'] = $m[1] === ['Visitors'];
        $got['Edump'] = json_encode($m[1]);
        return $got;
    };
    $got = $rerun();
    ob_end_clean();
    $failed = $before;
    // J needs the API; checked directly for P3.
    $red = ($mustBeRed === 'J') ? false : ($got[$mustBeRed] === false);
    if ($mustBeRed === 'J') {
        $apiToken = $tokenOn($http('GET', '/')['body']);
        $s = $lastSession('ss');
        $rr = $api('/api/attendance/create', ['serviceTypeID' => $T['ss'], 'sessionDate' => '2025-0' . $plantNo . '-04', 'counts' => [['classTypeID' => $T['primary'], 'headcount' => 5]]]);
        $s = $lastSession('ss');
        $rr = $api('/api/attendance/update?id=' . $s, ['counts' => [['groupLabel' => 'Adults', 'headcount' => 99]]]);
        $red = $rr['status'] !== 409;
    }
    check("{$name}: turns check {$mustBeRed} red", $red, true);
    if ($red === false && $mustBeRed === 'E') { echo '      copied: ' . ($got['Edump'] ?? '?') . "\n"; }
    file_put_contents($file, $orig);
    check("{$name}: put back byte for byte", md5_file($file), md5_file($GLOBALS['repo'] . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel)));
}
$startServer();
$waitForServer();
$r = $post($base('2025-05-05'));
check('K restored: the same save works again', [$r['status'], count($counts($lastSession('ss')))], [302, 7]);

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
