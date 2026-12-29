<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/attendance-record-selftest.php
 *
 * Recording a head count, over real HTTP: the warning when the same service is
 * recorded twice, what a refusal keeps, and what a malformed post gets.
 *
 * WHY: two stewards on two phones could record one service twice and double
 * every total with no warning, and every refusal threw away what had been typed.
 * tools/attendance-access-selftest.php covers WHO may do what and needs no
 * database; this one drives the form's handler.
 *
 * WHAT IT CANNOT DO: one worker, so two presses at the very same moment (which
 * can both pass the duplicate look-up) are not tested.
 *
 * Usage: SELFTEST_DB_NAME=selftest_attendrecord SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/attendance-record-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9175). The database must already hold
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
$child = sys_get_temp_dir() . $sep . 'attendance-record-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/attendance-record-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/attendance-record-selftest.php for ONE run. Test only.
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

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9175;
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
// Two plain members of the organisation and one service type.
$siteId = (int) ($db->query('SELECT MIN(siteID) AS s FROM tblSites')->fetch_assoc()['s'] ?? 0);
if ($siteId <= 0) {
    refuse('the database has no organisation');
}
$tag = 'at' . bin2hex(random_bytes(4));
$password = 'At' . bin2hex(random_bytes(8)) . '!9x';
$hash = password_hash($password, PASSWORD_DEFAULT);

$makePerson = static function (string $label) use ($db, $siteId, $tag, $hash): array {
    $email = $tag . $label . '@selftest.invalid';
    $name  = 'Steward ' . $label . ' ' . $tag;
    $ins = $db->prepare('INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES (?, ?, 1, 0, 0, NOW())');
    $ins->bind_param('ss', $name, $email);
    $ins->execute();
    $userId = (int) $db->insert_id;
    $ins->close();
    $db->query("INSERT IGNORE INTO tblUserSites (siteID, userID, isActive) VALUES ({$siteId}, {$userId}, 1)");
    $signIn = 'selftest-' . $tag . $label;
    $acc = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
    $acc->bind_param('iss', $userId, $signIn, $hash);
    $acc->execute();
    $acc->close();
    return ['id' => $userId, 'name' => $name, 'signIn' => $signIn, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'at-' . $tag . $label . '.txt'];
};
$first  = $makePerson('one');
$second = $makePerson('two');
$db->query("INSERT INTO tblAttendanceServiceTypes (siteID, typeName, typeSlug) VALUES ({$siteId}, 'Service {$tag}', 'service-{$tag}')");
$typeId = (int) $db->insert_id;

$people = [$first, $second];
register_shutdown_function(static function () use ($db, $people, $typeId): void {
    $db->query("DELETE c FROM tblAttendanceCounts c JOIN tblAttendanceSessions s ON s.sessionID = c.sessionID WHERE s.serviceTypeID = {$typeId}");
    $db->query("DELETE FROM tblAttendanceSessions WHERE serviceTypeID = {$typeId}");
    $db->query("DELETE FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$typeId}");
    foreach ($people as $p) {
        @unlink($p['jar']);
        $db->query("DELETE FROM tblActivityLogs WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblLocalAccounts WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUserSites WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUsers WHERE userID = {$p['id']}");
    }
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
$post = static function (array $fields) use ($http, $tokenOn): array {
    $t = $tokenOn($http('GET', '/')['body']);
    if ($t === '') {
        refuse('no form token on the dashboard');
    }
    return $http('POST', '/attendance/record/save', $fields + ['csrf_token' => $t]);
};
$form = static function () use ($http): string {
    return $http('GET', '/attendance/record')['body'];
};
$sessions = static function () use ($db, $typeId): int {
    return (int) $db->query("SELECT COUNT(*) FROM tblAttendanceSessions WHERE serviceTypeID = {$typeId}")->fetch_row()[0];
};
$base = [
    'action' => 'create', 'serviceTypeID' => (string) $typeId, 'sessionDate' => '2026-12-12', 'sessionTime' => '11:00',
    'notes' => '', 'groups' => ['Adults', 'Children'], 'counts' => ['73', '19'],
];

echo "A. The first recording goes through\n";
$signInAs($first);
if (str_contains($form(), 'name="serviceTypeID"') === false) {
    refuse('a member could not open /attendance/record');
}
$post($base);
check('A one session is stored', $sessions(), 1);

echo "B. The same service a second time stops, names who, and shows no count\n";
$signInAs($second);
$mine = array_merge($base, ['counts' => ['61', '14']]);
$r = $post($mine);
check('B redirected back to the form', [$r['status'], str_contains($r['location'], 'attendance/record')], [302, true]);
check('B nothing was stored', $sessions(), 1);
$page = $form();
check('B the page says who recorded it', str_contains($page, 'already recorded by ' . $first['name']), true);
check('B the page offers "Record anyway"', str_contains($page, 'name="confirmDuplicate"'), true);
check('B the page does not hold the first headcounts', [preg_match('/value="73"|\b73\b.{0,20}(people|total)/i', $page), preg_match('/value="19"/', $page), str_contains($page, '92')  && preg_match('/total[^<]{0,40}92/i', $page) === 1], [0, 0, false]);
check('B what this steward typed is still in the boxes', [str_contains($page, 'value="61"'), str_contains($page, 'value="14"')], [true, true]);
check('B the typed values are offered once only', str_contains($form(), 'value="61"'), false);
$r = $post(array_merge($mine, ['confirmDuplicate' => '1', 'duplicateOf' => $typeId . '|2026-12-05|11:00']));
check('B a confirmation given about another date is not accepted', $sessions(), 1);
$r = $post(array_merge($mine, ['confirmDuplicate' => '1', 'duplicateOf' => $typeId . '|2026-12-12|11:00']));
check('B "Record anyway" stores it', $sessions(), 2);
$post(array_merge($mine, ['sessionTime' => '15:00']));
check('B another time on the same day needs no confirmation', $sessions(), 3);
$post(array_merge($mine, ['sessionTime' => '']));
check('B a session with no time is stored', $sessions(), 4);
$post(array_merge($mine, ['sessionTime' => '']));
check('B ...and a second with no time on that day is stopped', $sessions(), 4);
$form();

echo "C. A refusal keeps what was typed, and a bad count refuses the whole save\n";
$fresh = array_merge($base, ['sessionDate' => '2026-11-07', 'notes' => 'Guest speaker ' . $tag]);
foreach ([
    'a negative count'          => [['counts' => ['44', '-3']], 'The count for &quot;Children&quot; must be a whole number'],
    'a count that is words'     => [['counts' => ['44', 'lots']], 'The count for &quot;Children&quot; must be a whole number'],
    'an empty count'            => [['counts' => ['44', '']], 'The count for &quot;Children&quot; must be a whole number'],
    'every count negative'      => [['counts' => ['-44', '-3']], 'The count for &quot;Adults&quot; must be a whole number'],
    'a count with no name'      => [['groups' => ['Adults', ''], 'counts' => ['44', '3']], 'no group name beside it'],
    'a time that is no time'    => [['sessionTime' => '25:00', 'counts' => ['44', '3']], 'not a time on a clock'],
    'no date'                   => [['sessionDate' => '', 'counts' => ['44', '3']], 'Service type and date are required'],
] as $label => [$change, $words]) {
    $before = $sessions();
    $post(array_merge($fresh, $change));
    $page = $form();
    check("C {$label}: nothing stored", $sessions(), $before);
    check("C {$label}: said why", str_contains($page, $words), true);
    check("C {$label}: the notes are still in the form", str_contains($page, 'value="Guest speaker ' . $tag . '"'), true);
}
$before = $sessions();
$post(array_merge($fresh, ['counts' => ['44', '0']]));
check('C the same form with good counts, one of them 0, is stored (proves C could fail)', $sessions(), $before + 1);

echo "D. A field sent as a list is a 400, not a 500\n";
foreach (['sessionDate', 'sessionTime', 'notes', 'serviceTypeID', 'action', 'eventID', 'csrf_token'] as $field) {
    $before = $sessions();
    $r = $post(array_merge($fresh, ['sessionDate' => '2026-10-03'], [$field => ['x']]));
    if ($field === 'csrf_token') {
        $t = $tokenOn($http('GET', '/')['body']);
        $r = $http('POST', '/attendance/record/save', array_merge($fresh, ['csrf_token' => ['x']]));
    }
    check("D {$field}[] answers 400", $r['status'], 400);
    check("D {$field}[] stores nothing", $sessions(), $before);
}
$r = $post(array_merge($fresh, ['groups' => [['nested']]]));
check('D groups[0][] answers 400', $r['status'], 400);

// ── E. "Other" must say what it was, and the listing shows it as the Event ──
echo "E. The 'Other' type: Notes required, shown as the Event in the listing\n";
$otherRow = $db->query("SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeSlug = 'other'")->fetch_assoc();
$madeOther = false;
if ($otherRow === null) {
    $db->query("INSERT INTO tblAttendanceServiceTypes (siteID, typeName, typeSlug) VALUES ({$siteId}, 'Other', 'other')");
    $otherId   = (int) $db->insert_id;
    $madeOther = true;
} else {
    $otherId = (int) $otherRow['serviceTypeID'];
}
// A sub-type of the ordinary type, to prove sub-types are not affected.
$db->query("INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug) VALUES ({$siteId}, {$typeId}, 'Class {$tag}', 'class-{$tag}')");
$subId = (int) $db->insert_id;
// An administrator, for the API (a session write needs one).
$admin = $makePerson('adm');
$db->query("UPDATE tblUsers SET isAdmin = 1 WHERE userID = {$admin['id']}");
$people[] = $admin;
$db->query("INSERT INTO tblEvents (siteID, eventSlug, eventName, description, startDateTime, endDateTime, timezone, status, isPublic, isDeleted) "
    . "VALUES ({$siteId}, 'ev-{$tag}', 'Linked Event {$tag}', 'x', '2027-02-01 10:00:00', '2027-02-01 11:00:00', 'UTC', 'published', 1, 0)");
$eventId = (int) $db->insert_id;
register_shutdown_function(static function () use ($db, $otherId, $madeOther, $subId, $eventId, $admin): void {
    $db->query("DELETE c FROM tblAttendanceCounts c JOIN tblAttendanceSessions s ON s.sessionID = c.sessionID WHERE s.serviceTypeID IN ({$otherId}, {$subId}) AND s.notes LIKE '%atx%'");
    $db->query("DELETE FROM tblAttendanceSessions WHERE eventID = {$eventId}");
    $db->query("DELETE FROM tblAttendanceSessions WHERE serviceTypeID IN ({$otherId}, {$subId}) AND (notes LIKE '%atx%' OR notes IS NULL OR notes = '')");
    $db->query("DELETE FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$subId}");
    if ($madeOther === true) {
        $db->query("DELETE FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$otherId}");
    }
    $db->query("DELETE FROM tblEvents WHERE eventID = {$eventId}");
    @unlink($admin['jar']);
    $db->query("DELETE FROM tblActivityLogs WHERE userID = {$admin['id']}");
    $db->query("DELETE FROM tblLocalAccounts WHERE userID = {$admin['id']}");
    $db->query("DELETE FROM tblUserSites WHERE userID = {$admin['id']}");
    $db->query("DELETE FROM tblUsers WHERE userID = {$admin['id']}");
});
$otherCount = static function () use ($db, $otherId): int {
    return (int) $db->query("SELECT COUNT(*) FROM tblAttendanceSessions WHERE serviceTypeID = {$otherId}")->fetch_row()[0];
};
$otherBase = [
    'action' => 'create', 'serviceTypeID' => (string) $otherId, 'sessionDate' => '2027-01-03', 'sessionTime' => '',
    'notes' => '', 'groups' => ['Total'], 'counts' => ['12'],
];
$listing = static function () use ($http, $otherId): string {
    return $http('GET', '/attendance?type=' . $otherId)['body'];
};
/** JSON write through the API as the signed-in administrator. */
$api = static function (string $action, array $body, string $query = '') use (&$state, $port, $http, $tokenOn): array {
    $t = $tokenOn($http('GET', '/')['body']);
    $h = curl_init('http://127.0.0.1:' . $port . '/api/attendance/' . $action . $query);
    curl_setopt_array($h, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_POST => true,
        CURLOPT_COOKIEJAR => $state['jar'], CURLOPT_COOKIEFILE => $state['jar'],
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-TOKEN: ' . $t],
        CURLOPT_POSTFIELDS => json_encode($body),
    ]);
    $raw = (string) curl_exec($h);
    $out = ['status' => (int) curl_getinfo($h, CURLINFO_HTTP_CODE), 'json' => json_decode($raw, true)];
    return $out;
};

/** The page and API checks, reusable so a planted fault can be shown red. */
$phase1 = static function (string $label) use ($post, $form, $otherBase, $otherCount, $listing, $signInAs, $first, $http, $db, $otherId, $eventId, $typeId, $subId, $tag, $sessions): array {
    $r = [];
    $signInAs($first);
    $before = $otherCount();
    $post($otherBase);
    $r[$label . ' Other with empty Notes is refused on the page'] = $otherCount() === $before;
    $r[$label . ' ...and says why, in the page'] = str_contains($form(), 'Please say what this was in the Notes box.');
    $post(array_merge($otherBase, ['notes' => " \t "]));
    $r[$label . ' spaces alone count as empty'] = $otherCount() === $before;
    $form();
    $post(array_merge($otherBase, ['notes' => 'Small Groups Worship atx']));
    $r[$label . ' Other with Notes is saved'] = $otherCount() === $before + 1;
    $page = $listing();
    $r[$label . ' the listing shows the Notes as the Event'] = str_contains($page, 'Small Groups Worship atx');
    return $r;
};

$results = $phase1('E1');
foreach ($results as $name => $ok) {
    check($name, $ok, true);
}

// A linked event wins over the notes.
$signInAs($first);
$post(array_merge($otherBase, ['sessionDate' => '2027-01-04', 'notes' => 'Hidden behind event atx', 'eventID' => (string) $eventId]));
$page = $listing();
check('E2 a linked event shows its own name', str_contains($page, 'Linked Event ' . $tag), true);
check('E2 ...and the notes are not shown in its place', str_contains($page, 'Hidden behind event atx'), false);

// #1273: the number of a draft event is not stored, so its title never reaches the list.
$db->query("INSERT INTO tblEvents (siteID, eventSlug, eventName, description, startDateTime, endDateTime, timezone, status, isPublic, isDeleted) "
    . "VALUES ({$siteId}, 'dr-{$tag}', 'Draft Event {$tag}', 'x', '2027-02-01 10:00:00', '2027-02-01 11:00:00', 'UTC', 'draft', 1, 0)");
$draftId = (int) $db->insert_id;
register_shutdown_function(static function () use ($db, $draftId): void {
    $db->query("DELETE FROM tblEvents WHERE eventID = {$draftId}");
});
$heldBy = static fn (string $date): ?string => $db->query("SELECT eventID FROM tblAttendanceSessions WHERE serviceTypeID = {$typeId} AND sessionDate = '{$date}'")->fetch_row()[0] ?? null;
$before = $sessions();
$post(array_merge($base, ['sessionDate' => '2027-01-13', 'eventID' => (string) $draftId]));
check('E2b a posted draft event number is saved without the event', [$sessions(), $heldBy('2027-01-13')], [$before + 1, null]);
check('E2b ...and the draft title is not in the list', str_contains($http('GET', '/attendance')['body'], 'Draft Event ' . $tag), false);
// A session that already holds an event keeps it when edited, though the event is no longer published.
$post(array_merge($base, ['sessionDate' => '2027-01-14', 'eventID' => (string) $eventId]));
$heldSid = (int) $db->query("SELECT sessionID FROM tblAttendanceSessions WHERE serviceTypeID = {$typeId} AND sessionDate = '2027-01-14'")->fetch_row()[0];
$db->query("UPDATE tblEvents SET status = 'cancelled' WHERE eventID = {$eventId}");
$signInAs($admin);
$post(['action' => 'update', 'sessionID' => (string) $heldSid] + array_merge($base, ['sessionDate' => '2027-01-14', 'eventID' => (string) $eventId, 'counts' => ['70', '10']]));
check('E2c an edit keeps the event the session already holds, though it is now cancelled', $heldBy('2027-01-14'), (string) $eventId);
$db->query("UPDATE tblEvents SET status = 'published' WHERE eventID = {$eventId}");
$signInAs($first);

// Other types are unaffected.
$before = $sessions();
$post(array_merge($base, ['sessionDate' => '2027-01-05', 'notes' => '']));
check('E3 an ordinary type with empty Notes is still saved', $sessions(), $before + 1);
$subCount = static function () use ($db, $subId): int {
    return (int) $db->query("SELECT COUNT(*) FROM tblAttendanceSessions WHERE serviceTypeID = {$subId}")->fetch_row()[0];
};
$before = $subCount();
$post(array_merge($base, ['serviceTypeID' => (string) $subId, 'sessionDate' => '2027-01-06', 'notes' => '']));
check('E3 a sub-type with empty Notes is still saved', $subCount(), $before + 1);
$page = $http('GET', '/attendance')['body'];
check('E3 an ordinary type shows a dash, never notes', str_contains($page, '>—</small>'), true);

// The form marks Other as needing notes, and nothing else.
$page = $form();
check('E4 the form marks the Other option as needing Notes', preg_match('/<option value="' . $otherId . '"[^>]*data-needs-note="1"/', $page), 1);
check('E4 the form does not mark an ordinary option', preg_match('/<option value="' . $typeId . '"[^>]*data-needs-note/', $page), 0);
check('E4 the form can say "(required)" through its script', str_contains($page, "'(required)'") && str_contains($page, 'id="notesHint"'), true);

// Editing an Other session: the Notes cannot be emptied (an administrator sees the edit form).
$signInAs($admin);
$sid = (int) $db->query("SELECT sessionID FROM tblAttendanceSessions WHERE serviceTypeID = {$otherId} AND notes = 'Small Groups Worship atx' LIMIT 1")->fetch_row()[0];
$post(['action' => 'update', 'sessionID' => (string) $sid] + array_merge($otherBase, ['notes' => '']));
$kept = (string) $db->query("SELECT notes FROM tblAttendanceSessions WHERE sessionID = {$sid}")->fetch_row()[0];
check('E5 an edit that empties the Notes of an Other session is refused', $kept, 'Small Groups Worship atx');

// The API.
$ids0 = $otherCount();
$res = $api('create', ['serviceTypeID' => $otherId, 'sessionDate' => '2027-01-07']);
check('E6 API create: Other without notes is 422', [$res['status'], $res['json']['message'] ?? ''], [422, 'Please say what this was in the Notes box.']);
check('E6 API create: the refusal carries the next form token', is_string($res['json']['meta']['csrfToken'] ?? null), true);
$res = $api('create', ['serviceTypeID' => $otherId, 'sessionDate' => '2027-01-07', 'notes' => '   ']);
check('E6 API create: blank notes are 422', $res['status'], 422);
check('E6 API create: nothing stored', $otherCount(), $ids0);
$res = $api('create', ['serviceTypeID' => $otherId, 'sessionDate' => '2027-01-07', 'notes' => 'Api made atx']);
check('E6 API create: with notes is 201', $res['status'], 201);
$apiSid = (int) ($res['json']['data']['sessionID'] ?? 0);
$res = $api('create', ['serviceTypeID' => $typeId, 'sessionDate' => '2027-01-08']);
check('E6 API create: an ordinary type needs no notes', $res['status'], 201);
$res = $api('update', ['notes' => ''], '?id=' . $apiSid);
check('E7 API update: clearing the notes of an Other session is 422', $res['status'], 422);
$res = $api('update', ['sessionTime' => '10:30'], '?id=' . $apiSid);
check('E7 API update: changing only the time is allowed', $res['status'], 200);
$res = $api('update', ['serviceTypeID' => $otherId, 'notes' => 'Moved atx'], '?id=' . $apiSid);
check('E7 API update: with notes is allowed', $res['status'], 200);
// An older ordinary session moved to Other with no notes is refused.
$res = $api('create', ['serviceTypeID' => $typeId, 'sessionDate' => '2027-01-09']);
$ordSid = (int) ($res['json']['data']['sessionID'] ?? 0);
$res = $api('update', ['serviceTypeID' => $otherId], '?id=' . $ordSid);
check('E7 API update: changing an ordinary session to Other without notes is 422', $res['status'], 422);
// An old Other session with empty Notes still shows a dash and can have counts corrected.
$db->query("INSERT INTO tblAttendanceSessions (siteID, serviceTypeID, sessionDate, createdByID) VALUES ({$siteId}, {$otherId}, '2027-01-10', {$first['id']})");
$oldId = (int) $db->insert_id;
$res = $api('update', ['counts' => [['groupLabel' => 'Total', 'headcount' => 5]]], '?id=' . $oldId);
check('E8 an old Other session with empty Notes can still have its counts corrected', $res['status'], 200);
$signInAs($first);
check('E8 ...and shows a dash in the listing', str_contains($listing(), '>—</small>'), true);

// Hostile and long notes.
$post(array_merge($otherBase, ['sessionDate' => '2027-01-11', 'notes' => '<script>alert(1)</script> atx']));
$long = str_repeat('Long note ', 20) . 'atx';
$post(array_merge($otherBase, ['sessionDate' => '2027-01-12', 'notes' => $long]));
$page = $listing();
check('E9 markup in the Notes is escaped in the listing', [str_contains($page, '&lt;script&gt;alert(1)'), str_contains($page, '<script>alert(1)')], [true, false]);
check('E9 a long note is cut with an ellipsis, the whole text in the title', [str_contains($page, 'Long note Long note…'), str_contains($page, 'title="' . trim($long) . '"')], [true, true]);

// The anonymous export never carries Notes: read its source.
$anon = (string) file_get_contents($repo . $sep . 'web' . $sep . '_apps' . $sep . 'attendance' . $sep . 'export-anonymous.php');
check('E10 the anonymous export does not select notes', preg_match('/\bnotes\b/i', (string) preg_replace('~/\*.*?\*/|//[^\n]*|\*[^\n]*~s', '', $anon)), 0);

// ── Planted faults: each must turn the relevant checks red, then be put back ──
echo "F. Planted faults\n";
$webApps = $child . $sep . 'web' . $sep . '_apps' . $sep . 'attendance';
$plant = static function (string $file, string $from, string $to) use ($webApps, $sep): array {
    $path = $webApps . $sep . $file;
    $orig = (string) file_get_contents($path);
    if (substr_count($orig, $from) !== 1) {
        refuse("plant text not found exactly once in {$file}");
    }
    file_put_contents($path, str_replace($from, $to, $orig));
    return [$path, $orig];
};
// 1. The server check removed from the save handler.
[$path, $orig] = $plant('record' . $sep . 'save.php', 'AttendanceRules::noteIsMissing($notes) === true', 'false');
$signInAs($first);
$b = $otherCount();
$post(array_merge($otherBase, ['sessionDate' => '2027-02-02', 'notes' => '']));
check('F1 with the server check removed, an empty-Notes Other session IS stored (the test can fail)', $otherCount(), $b + 1);
file_put_contents($path, $orig);
check('F1 restored byte-identically', md5((string) file_get_contents($path)), md5($orig));
$db->query("DELETE FROM tblAttendanceSessions WHERE serviceTypeID = {$otherId} AND sessionDate = '2027-02-02'");
$b = $otherCount();
$post(array_merge($otherBase, ['sessionDate' => '2027-02-02', 'notes' => '']));
check('F1 after restoring it is refused again', $otherCount(), $b);
// 2. The listing fallback removed.
[$path, $orig] = $plant('index.php', 'AttendanceRules::typeNeedsNote((string) $sess[\'typeSlug\'])', 'false');
check('F2 with the listing fallback removed the Notes no longer show', str_contains($listing(), 'Small Groups Worship atx'), false);
file_put_contents($path, $orig);
check('F2 restored: they show again', str_contains($listing(), 'Small Groups Worship atx'), true);
// 3. The escape dropped.
[$path, $orig] = $plant('index.php', 'htmlspecialchars($evShown[\'text\'], ENT_QUOTES, \'UTF-8\')', '$evShown[\'text\']');
check('F3 with the escape dropped the markup reaches the page', str_contains($listing(), '<script>alert(1)'), true);
file_put_contents($path, $orig);
check('F3 restored: it is escaped again', str_contains($listing(), '<script>alert(1)'), false);
// 4. The API check removed.
[$path, $orig] = $plant('api' . $sep . 'create.php', 'AttendanceRules::noteIsMissing($notes) === true', 'false');
$signInAs($admin);
$res = $api('create', ['serviceTypeID' => $otherId, 'sessionDate' => '2027-02-03']);
check('F4 with the API check removed an empty-Notes Other session is created', $res['status'], 201);
file_put_contents($path, $orig);
$db->query("DELETE FROM tblAttendanceSessions WHERE serviceTypeID = {$otherId} AND sessionDate = '2027-02-03'");
$res = $api('create', ['serviceTypeID' => $otherId, 'sessionDate' => '2027-02-03']);
check('F4 restored: 422 again', $res['status'], 422);

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
