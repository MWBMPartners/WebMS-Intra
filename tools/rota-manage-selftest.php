<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/rota-manage-selftest.php
 *
 * The administrator's side of the Duty Roster, over real HTTP: role types and
 * duties (slots).
 *
 * WHY: deleting a role type used to delete every duty that used it, past and
 * future, with their swap requests (the foreign keys cascade), and "Add slot"
 * failed without saying so. This drives the real pages with a real form token
 * and reads the rows back.
 *
 * WHAT IT CANNOT DO: one worker, so two requests never overlap. The row locks
 * in role-types.php and slot-save.php are not proved by it.
 *
 * Usage: SELFTEST_DB_NAME=selftest_rotamanage SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/rota-manage-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9174). The database must already hold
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
$child = sys_get_temp_dir() . $sep . 'rota-manage-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/rota-manage-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/rota-manage-selftest.php for ONE run. Test only.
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

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9174;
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
// An administrator and two members of this organisation, plus a second
// organisation with a role type and a person of its own, which this one must
// never be able to use.
$siteId = (int) ($db->query('SELECT MIN(siteID) AS s FROM tblSites')->fetch_assoc()['s'] ?? 0);
if ($siteId <= 0) {
    refuse('the database has no organisation');
}
$tag = 'rm' . bin2hex(random_bytes(4));
$password = 'Rm' . bin2hex(random_bytes(8)) . '!9x';
$hash = password_hash($password, PASSWORD_DEFAULT);

$makePerson = static function (string $label, bool $admin, int $inSite) use ($db, $tag, $hash): array {
    $email = $tag . $label . '@selftest.invalid';
    $name  = 'Rota Test ' . $label;
    $flag  = $admin === true ? 1 : 0;
    $ins = $db->prepare('INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES (?, ?, 1, ?, ?, NOW())');
    $ins->bind_param('ssii', $name, $email, $flag, $flag);
    $ins->execute();
    $userId = (int) $db->insert_id;
    $ins->close();
    $db->query("INSERT IGNORE INTO tblUserSites (siteID, userID, isSiteAdmin, isSiteRootAdmin, isActive) VALUES ({$inSite}, {$userId}, {$flag}, {$flag}, 1)");
    $signIn = 'selftest-' . $tag . $label;
    $acc = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
    $acc->bind_param('iss', $userId, $signIn, $hash);
    $acc->execute();
    $acc->close();
    return ['id' => $userId, 'signIn' => $signIn, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rm-' . $tag . $label . '.txt'];
};
$db->query("INSERT INTO tblSites (siteKey, siteName) VALUES ('{$tag}', 'Other {$tag}')");
$otherSite = (int) $db->insert_id;
$admin    = $makePerson('admin', true, $siteId);
$alice    = $makePerson('alice', false, $siteId);
$bob      = $makePerson('bob', false, $siteId);
$outsider = $makePerson('outsider', false, $otherSite);

$db->query("INSERT INTO tblRotaRoleType (siteID, name) VALUES ({$siteId}, 'Used {$tag}'), ({$siteId}, 'Spare {$tag}'), ({$otherSite}, 'Foreign {$tag}')");
$roleId = static function (string $name) use ($db, $tag): int {
    return (int) ($db->query("SELECT roleTypeID FROM tblRotaRoleType WHERE name = '{$name} {$tag}'")->fetch_assoc()['roleTypeID'] ?? 0);
};
$used    = $roleId('Used');
$spare   = $roleId('Spare');
$foreign = $roleId('Foreign');
// Inside the twelve weeks Manage Rota lists, whenever this is run.
$soon = gmdate('Y-m-d', time() + 14 * 86400);
$db->query("INSERT INTO tblRotaSlot (siteID, roleTypeID, slotDate, assignedToID) VALUES ({$siteId}, {$used}, '2020-01-04', {$alice['id']}), ({$siteId}, {$used}, '{$soon}', {$alice['id']})");
$futureSlot = (int) $db->query("SELECT slotID FROM tblRotaSlot WHERE roleTypeID = {$used} AND slotDate = '{$soon}'")->fetch_assoc()['slotID'];
$db->query("INSERT INTO tblRotaSwapRequest (slotID, requestedByID, targetUserID) VALUES ({$futureSlot}, {$alice['id']}, {$bob['id']})");
$swapId = (int) $db->insert_id;

$people = [$admin, $alice, $bob, $outsider];
register_shutdown_function(static function () use ($db, $people, $siteId, $otherSite, $tag): void {
    foreach ($people as $p) {
        @unlink($p['jar']);
    }
    $db->query("DELETE s FROM tblRotaSlot s JOIN tblRotaRoleType r ON r.roleTypeID = s.roleTypeID WHERE r.name LIKE '%{$tag}%'");
    $db->query("DELETE FROM tblRotaRoleType WHERE name LIKE '%{$tag}%'");
    foreach ($people as $p) {
        $db->query("DELETE FROM tblActivityLogs WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblLocalAccounts WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUserSites WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUsers WHERE userID = {$p['id']}");
    }
    $db->query("DELETE FROM tblActivityLogs WHERE siteID = {$otherSite}");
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
$freshToken = static function () use ($http, $tokenOn): string {
    $t = $tokenOn($http('GET', '/')['body']);
    if ($t === '') {
        refuse('no form token on the dashboard');
    }
    return $t;
};
$post = static function (string $path, array $fields) use ($http, $freshToken): array {
    return $http('POST', $path, ['csrf_token' => $freshToken()] + $fields);
};
$count = static function (string $sql) use ($db): int {
    return (int) $db->query($sql)->fetch_row()[0];
};
$slotsOf = static function (int $role) use ($count): int {
    return $count("SELECT COUNT(*) FROM tblRotaSlot WHERE roleTypeID = {$role}");
};

$signInAs($admin);
if ($http('GET', '/rota/manage')['status'] !== 200) {
    refuse('the administrator could not open /rota/manage');
}

echo "A. A role type that duties use cannot be deleted\n";
$r = $post('/rota/role-types', ['action' => 'delete', 'roleTypeID' => (string) $used]);
check('A the role type is still there', $count("SELECT COUNT(*) FROM tblRotaRoleType WHERE roleTypeID = {$used}"), 1);
check('A both its duties, past and future, are still there', $slotsOf($used), 2);
check('A the swap request on the future duty is still there', $count("SELECT COUNT(*) FROM tblRotaSwapRequest WHERE swapID = {$swapId}"), 1);
check('A the page says how many duties use it', str_contains($r['body'], 'used by 2 duties'), true);
check('A ...and offers Retire', str_contains($r['body'], 'Retire it instead'), true);
$r = $post('/rota/role-types', ['action' => 'delete', 'roleTypeID' => (string) $foreign]);
check('A another organisation\'s role type cannot be deleted from here', $count("SELECT COUNT(*) FROM tblRotaRoleType WHERE roleTypeID = {$foreign}"), 1);

echo "B. Retiring keeps the history and stops the role being offered\n";
// Only the Add-slot role box is read: an account can have the same number.
$offered = static function (int $role) use ($http): bool {
    $html = $http('GET', '/rota/manage')['body'];
    if (preg_match('#<select name="roleTypeID" id="add-roleTypeID".*?</select>#s', $html, $m) !== 1) {
        return false;
    }
    return str_contains($m[0], '<option value="' . $role . '"');
};
check('B before: the role is offered under Add slot', $offered($used), true);
$r = $post('/rota/role-types', ['action' => 'retire', 'roleTypeID' => (string) $used]);
check('B the role is marked inactive', $count("SELECT isActive FROM tblRotaRoleType WHERE roleTypeID = {$used}"), 0);
check('B its duties are untouched', $slotsOf($used), 2);
check('B the page shows it as retired, with Bring back', [str_contains($r['body'], '>Retired<'), str_contains($r['body'], 'Bring back')], [true, true]);
$m = $http('GET', '/rota/manage')['body'];
check('B it is no longer offered under Add slot', $offered($used), false);
check('B its future duty is still listed on Manage Rota', str_contains($m, 'Used ' . $tag), true);
$r = $post('/rota/role-types', ['name' => 'Used ' . $tag]);
check('B typing the retired name again says so', str_contains($r['body'], 'A retired role type already has that name'), true);
check('B ...and does not make a second one or bring it back quietly', [$count("SELECT COUNT(*) FROM tblRotaRoleType WHERE name = 'Used {$tag}'"), $count("SELECT isActive FROM tblRotaRoleType WHERE roleTypeID = {$used}")], [1, 0]);
$post('/rota/role-types', ['action' => 'retire', 'roleTypeID' => (string) $foreign]);
check('B another organisation\'s role type cannot be retired from here', $count("SELECT isActive FROM tblRotaRoleType WHERE roleTypeID = {$foreign}"), 1);
$post('/rota/role-types', ['action' => 'restore', 'roleTypeID' => (string) $used]);
check('B Bring back makes it active again', $count("SELECT isActive FROM tblRotaRoleType WHERE roleTypeID = {$used}"), 1);
check('B ...and it is offered again', $offered($used), true);

echo "C. A role type no duty uses can still be deleted (proves A could fail)\n";
$r = $post('/rota/role-types', ['action' => 'delete', 'roleTypeID' => (string) $spare]);
check('C the unused role type is gone', $count("SELECT COUNT(*) FROM tblRotaRoleType WHERE roleTypeID = {$spare}"), 0);
check('C the page says so', str_contains($r['body'], 'Role type deleted'), true);

echo "D. Add slot says what happened, and refuses what it cannot store\n";
$total = static fn (): int => $count("SELECT COUNT(*) FROM tblRotaSlot");
$swapBefore = static fn (): string => (string) $db->query("SELECT status FROM tblRotaSwapRequest WHERE swapID = {$swapId}")->fetch_row()[0];
$good = ['roleTypeID' => (string) $used, 'slotDate' => $soon, 'startTime' => '09:30', 'endTime' => '11:00', 'assignedToID' => (string) $bob['id']];
$refusals = [
    'the date "tomorrow"'               => [['slotDate' => 'tomorrow'], 'real calendar date'],
    'the date 31 February'              => [['slotDate' => '2030-02-31'], 'real calendar date'],
    'a date sent as a list'             => [['slotDate' => ['x']], 'real calendar date'],
    'a start of 25:00'                  => [['startTime' => '25:00'], 'start time is not a time on a clock'],
    'an end of 10:75'                   => [['endTime' => '10:75'], 'end time is not a time on a clock'],
    'an end before the start'           => [['startTime' => '11:00', 'endTime' => '09:00'], 'end time must be after'],
    'an end equal to the start'         => [['startTime' => '11:00', 'endTime' => '11:00'], 'end time must be after'],
    'an end with no start'              => [['startTime' => ''], 'needs a start time'],
    'another organisation\'s role type' => [['roleTypeID' => (string) $foreign], 'one of the role types in the list'],
    'another organisation\'s person'    => [['assignedToID' => (string) $outsider['id']], 'a person from the list'],
];
foreach ($refusals as $label => [$change, $words]) {
    $before = $total();
    $r = $post('/rota/slot-save', array_merge($good, $change));
    check("D {$label}: redirected back", $r['status'], 302);
    check("D {$label}: said why", str_contains($http('GET', '/rota/manage')['body'], htmlspecialchars($words, ENT_QUOTES)), true);
    check("D {$label}: nothing written", $total(), $before);
}
$post('/rota/role-types', ['action' => 'retire', 'roleTypeID' => (string) $used]);
$before = $total();
$post('/rota/slot-save', $good);
check('D a retired role type cannot be given a new duty', $total(), $before);
$post('/rota/role-types', ['action' => 'restore', 'roleTypeID' => (string) $used]);
$before = $total();
$post('/rota/slot-save', $good);
check('D a good duty is added (proves the refusals could fail)', $total(), $before + 1);
check('D ...and the page says so', str_contains($http('GET', '/rota/manage')['body'], 'Duty added.'), true);
check('D the message is shown once', str_contains($http('GET', '/rota/manage')['body'], 'Duty added.'), false);

echo "E. A duty can be edited\n";
$db->query("UPDATE tblRotaSlot SET reminderSentAt = NOW() WHERE slotID = {$futureSlot}");
$slot = static fn (): array => $db->query("SELECT * FROM tblRotaSlot WHERE slotID = {$futureSlot}")->fetch_assoc();
$edit = ['action' => 'update', 'slotID' => (string) $futureSlot, 'roleTypeID' => (string) $used, 'slotDate' => $soon, 'startTime' => '10:00', 'endTime' => '11:30', 'assignedToID' => (string) $alice['id'], 'notes' => 'Bring keys ' . $tag];
$page = $http('GET', '/rota/manage?edit=' . $futureSlot);
check('E the edit form opens for the duty', str_contains($page['body'], 'name="slotID" value="' . $futureSlot . '"'), true);
$post('/rota/slot-save', $edit);
$now = $slot();
check('E times and notes are saved on the same row', [$now['startTime'], $now['endTime'], $now['notes']], ['10:00:00', '11:30:00', 'Bring keys ' . $tag]);
check('E with the same person, the waiting swap request stays', $swapBefore(), 'pending');
check('E ...and the reminder already sent stays sent', $now['reminderSentAt'] !== null, true);
$post('/rota/slot-save', array_merge($edit, ['endTime' => '08:00']));
check('E a refused edit changes nothing', [$slot()['startTime'], $slot()['endTime']], ['10:00:00', '11:30:00']);
$post('/rota/slot-save', array_merge($edit, ['assignedToID' => (string) $outsider['id']]));
check('E it cannot be given to another organisation\'s person', (int) $slot()['assignedToID'], $alice['id']);
check('E ...and the swap request was not cancelled by the refusal', $swapBefore(), 'pending');
$post('/rota/slot-save', array_merge($edit, ['assignedToID' => (string) $bob['id']]));
check('E it can be given to another member', (int) $slot()['assignedToID'], $bob['id']);
check('E the waiting swap request is cancelled', $swapBefore(), 'cancelled');
check('E the reminder is due again, for the new person', $slot()['reminderSentAt'], null);
check('E ...and the page says both', str_contains($http('GET', '/rota/manage')['body'], 'Duty saved. A swap request that was waiting on this duty has been cancelled.'), true);
$post('/rota/role-types', ['action' => 'retire', 'roleTypeID' => (string) $used]);
$post('/rota/slot-save', array_merge($edit, ['assignedToID' => (string) $bob['id'], 'notes' => 'Still editable']));
check('E a duty under a retired role can still be edited', $slot()['notes'], 'Still editable');
$db->query("INSERT INTO tblRotaSlot (siteID, roleTypeID, slotDate) VALUES ({$otherSite}, {$foreign}, '{$soon}')");
$foreignSlot = (int) $db->insert_id;
$post('/rota/slot-save', array_merge($edit, ['slotID' => (string) $foreignSlot, 'notes' => 'planted']));
check('E another organisation\'s duty cannot be edited from here', $db->query("SELECT notes FROM tblRotaSlot WHERE slotID = {$foreignSlot}")->fetch_row()[0], null);
$post('/rota/slot-save', ['delete' => (string) $foreignSlot]);
check('E ...or deleted from here', $count("SELECT COUNT(*) FROM tblRotaSlot WHERE slotID = {$foreignSlot}"), 1);

echo "F. What a member meets\n";
$post('/rota/role-types', ['action' => 'restore', 'roleTypeID' => (string) $used]);
$day = DateTimeImmutable::createFromFormat('!Y-m-d', $soon, new DateTimeZone('UTC'))->format('l, j F Y');
$signInAs($bob);
$mine = $http('GET', '/rota');
check('F /rota answers', $mine['status'], 200);
check('F their own duty is dated in words', preg_match('#<div class="col-md-3"><strong>' . preg_quote($day, '#') . '</strong></div>#', $mine['body']), 1);
check('F ...and not as a row of digits', str_contains($mine['body'], '<strong>' . $soon . '</strong>'), false);
foreach (['/rota/manage', '/rota/role-types', '/visitors', '/visitors/new', '/visitors/my-follow-ups', '/rota/swap?slot=999999'] as $path) {
    $r = $http('GET', $path);
    check("F {$path} is refused with 403", $r['status'], 403);
    check("F {$path} is refused with a whole page", str_contains(strtolower($r['body']), '<!doctype html') && str_contains($r['body'], '</html>'), true);
}
$r = $http('GET', '/worship');
check('F /worship opens the presentations list', [$r['status'], str_contains($r['body'], 'Worship presentations')], [200, true]);
check('F a member is not offered "New plan"', str_contains($r['body'], '?new=1'), false);
check('F with no service types the head-count form says so', str_contains($http('GET', '/attendance/record')['body'], 'No service types yet'), true);

$db->query("INSERT INTO tblEvents (siteID, eventName, eventSlug, startDateTime, timezone) VALUES ({$siteId}, 'Mine {$tag}', 'mine-{$tag}', NOW() + INTERVAL 7 DAY, 'Europe/London'), ({$siteId}, 'Theirs {$tag}', 'theirs-{$tag}', NOW() + INTERVAL 7 DAY, 'Europe/London')");
$myEvent = (int) $db->query("SELECT eventID FROM tblEvents WHERE eventSlug = 'mine-{$tag}'")->fetch_row()[0];
register_shutdown_function(static function () use ($db, $siteId, $tag): void {
    $db->query("DELETE FROM tblEvents WHERE siteID = {$siteId} AND eventSlug IN ('mine-{$tag}', 'theirs-{$tag}')");
});
$db->query("INSERT INTO tblEventCoordinators (eventID, userID) VALUES ({$myEvent}, {$bob['id']})");
$r = $http('GET', '/worship');
check('F a coordinator is offered "New plan" (proves the member check could fail)', str_contains($r['body'], '?new=1'), true);
$form = $http('GET', '/worship/plan?new=1')['body'];
check('F the new-plan form lists the event they coordinate, by name', str_contains($form, '<option value="' . $myEvent . '">Mine ' . $tag), true);
check('F ...and not an event they do not coordinate', str_contains($form, 'Theirs ' . $tag), false);
check('F ...and asks for no event number', str_contains($form, 'type="number" name="eventID"'), false);
$signInAs($admin);
check('F an administrator is offered both events', [str_contains($http('GET', '/worship/plan?new=1')['body'], 'Mine ' . $tag), str_contains($http('GET', '/worship/plan?new=1')['body'], 'Theirs ' . $tag)], [true, true]);

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
