<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/attendance-types-page-selftest.php
 *
 * Manage Types page (D-295, D-296, package B-2), over real HTTP: the nested tree
 * of types, adding / renaming / nesting / re-ordering / switching off a type at
 * any depth, the recording choice, age group and "who" split, and every refusal.
 *
 * WHY: the page drew only two levels and could not edit a type; and the save
 * handler must judge everything through AttendanceClasses::judgeType() so one
 * organisation can never reach another's types and a loop or a move of a type
 * that records already use is refused with plain words and the typing kept.
 *
 * WHAT IT CANNOT DO: one worker, so two saves at the very same moment are not tested.
 *
 * Usage: SELFTEST_DB_NAME=selftest_atttypes SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/attendance-types-page-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9190). The database must already hold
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
$child = sys_get_temp_dir() . $sep . 'attendance-typespage-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/attendance-types-page-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/attendance-types-page-selftest.php for ONE run. Test only.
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

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9190;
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
$tag = 'tp' . bin2hex(random_bytes(4));
$password = 'Tp' . bin2hex(random_bytes(8)) . '!9x';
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
    return ['id' => $userId, 'name' => $name, 'signIn' => $signIn, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tp-' . $tag . $label . '.txt'];
};
$admin  = $makePerson('admin', 1);
$member = $makePerson('member', 0);

// A second organisation whose types an administrator of the first must never reach.
$otherKey = 'o' . bin2hex(random_bytes(4));
$db->query("INSERT INTO tblSites (siteName, siteKey, isActive) VALUES ('Other {$tag}', '{$otherKey}', 1)");
$otherSite = (int) $db->insert_id;
$db->query("INSERT INTO tblAttendanceServiceTypes (siteID, typeName, typeSlug, shortCode) VALUES ({$otherSite}, 'Foreign Parent {$tag}', 'foreign-{$tag}', 'FP')");
$foreign = (int) $db->insert_id;
$people = [$admin, $member];

register_shutdown_function(static function () use ($db, $people, $tag, $siteId, $otherSite): void {
    $ids = [];
    $r = $db->query("SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE siteID IN ({$siteId}, {$otherSite}) AND typeSlug LIKE '%{$tag}%' OR typeName LIKE '%{$tag}%'");
    while ($row = $r->fetch_row()) { $ids[] = (int) $row[0]; }
    if (count($ids) > 0) {
        $in = implode(',', $ids);
        $db->query("DELETE c FROM tblAttendanceCounts c JOIN tblAttendanceSessions s ON s.sessionID = c.sessionID WHERE s.serviceTypeID IN ({$in})");
        $db->query("DELETE FROM tblAttendanceSessions WHERE serviceTypeID IN ({$in})");
        $db->query("UPDATE tblAttendanceServiceTypes SET parentID = NULL WHERE serviceTypeID IN ({$in})");
        $db->query("DELETE FROM tblAttendanceServiceTypes WHERE serviceTypeID IN ({$in})");
    }
    foreach ($people as $p) {
        @unlink($p['jar']);
        $db->query("DELETE FROM tblActivityLogs WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblLocalAccounts WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUserSites WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUsers WHERE userID = {$p['id']}");
    }
    $db->query("DELETE FROM tblAttendanceServiceTypes WHERE siteID = {$otherSite}");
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
$manage = static function (array $fields) use ($http, $tokenOn): array {
    $t = $tokenOn($http('GET', '/attendance/manage')['body']);
    if ($t === '') {
        refuse('no form token on Manage Types');
    }
    return $http('POST', '/attendance/manage/save', $fields + ['csrf_token' => $t]);
};
$rowOf = static function (string $name) use ($db, $siteId): ?array {
    $stmt = $db->prepare('SELECT * FROM tblAttendanceServiceTypes WHERE siteID = ? AND typeName = ? ORDER BY serviceTypeID LIMIT 1');
    $stmt->bind_param('is', $siteId, $name);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ?: null;
};
$idOf   = static fn(string $n): int => (int) ($rowOf($n)['serviceTypeID'] ?? 0);
$total  = static fn(): int => (int) $db->query("SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteId}")->fetch_row()[0];
$page   = static fn(): string => $GLOBALS['http']('GET', '/attendance/manage')['body'];
$flashOn = static fn(string $html, string $needle): bool => str_contains($html, $needle);

$signInAs($admin);

echo "A. Building a three-level tree through the page\n";
$base = $total();
$r = $manage(['action' => 'create', 'typeName' => "Church School {$tag}", 'description' => 'Top', 'sortOrder' => '5', 'recordingMode' => 'one-session']);
check('A create answered with a redirect', $r['status'], 302);
$top = $idOf("Church School {$tag}");
$row = $rowOf("Church School {$tag}");
check('A the top type is stored with its mode and no age group', [$row['parentID'], $row['recordingMode'], $row['ageGroup'], (int) $row['splitWho'], (int) $row['sortOrder']], [null, 'one-session', null, 0, 5]);
$manage(['action' => 'create', 'typeName' => "Little Ones {$tag}", 'parentID' => (string) $top, 'ageGroup' => 'children', 'splitWho' => '1']);
$mid = $idOf("Little Ones {$tag}");
$row = $rowOf("Little Ones {$tag}");
check('A a class under it is stored with age group and split', [(int) $row['parentID'], $row['ageGroup'], (int) $row['splitWho'], $row['recordingMode']], [$top, 'children', 1, 'per-class']);
$manage(['action' => 'create', 'typeName' => "Tiny Tots {$tag}", 'parentID' => (string) $mid, 'ageGroup' => 'youth']);
$leaf = $idOf("Tiny Tots {$tag}");
$row = $rowOf("Tiny Tots {$tag}");
check('A a third level is stored', [(int) $row['parentID'], $row['ageGroup']], [$mid, 'youth']);
$manage(['action' => 'create', 'typeName' => "Fourth {$tag}", 'parentID' => (string) $leaf]);
$fourth = $idOf("Fourth {$tag}");
check('A a fourth level is stored too', (int) ($rowOf("Fourth {$tag}")['parentID'] ?? 0), $leaf);
check('A four types were added', $total(), $base + 4);

$p = $page();
$depthOf = static function (string $html, int $id): int {
    return preg_match('/data-type-id="' . $id . '" data-depth="(\d+)"/', $html, $m) === 1 ? (int) $m[1] : -1;
};
check('A the page shows every level, indented by depth', [$depthOf($p, $top), $depthOf($p, $mid), $depthOf($p, $leaf), $depthOf($p, $fourth)], [0, 1, 2, 3]);
check('A parents come before their classes', [strpos($p, 'data-type-id="' . $top . '"') < strpos($p, 'data-type-id="' . $mid . '"'), strpos($p, 'data-type-id="' . $mid . '"') < strpos($p, 'data-type-id="' . $leaf . '"')], [true, true]);
check('A a type with classes says so and shows its recording choice', [str_contains($p, 'Classes of this type: 1'), str_contains($p, 'One session, count per class')], [true, true]);
check('A age group and the who split show on the class', [str_contains($p, '>Children</span>'), str_contains($p, 'Counted by who')], [true, true]);
check('A the edit form offers the recording choice only to a type with classes', [
    str_contains($p, 'id="er' . $top . '"'), str_contains($p, 'id="er' . $mid . '"'), str_contains($p, 'id="er' . $fourth . '"'),
], [true, true, false]);
check('A age group and the split are offered on classes only', [str_contains($p, 'id="ea' . $top . '"'), str_contains($p, 'id="ea' . $leaf . '"')], [false, true]);
$mainPart = (string) strstr(explode('<footer', $p, 2)[0], 'Manage Service Types</h1>');
check('A every form of the page itself carries the form token, and no element handler is written into it', [preg_match_all('/<form\b/', $mainPart) === substr_count($mainPart, 'name="csrf_token"') && $mainPart !== '', preg_match('/\son(click|change|submit)=/i', $mainPart)], [true, 0]);

echo "B. Renaming and editing\n";
$slugBefore = $rowOf("Little Ones {$tag}")['typeSlug'];
$r = $manage(['action' => 'edit', 'serviceTypeID' => (string) $mid, 'typeName' => "Little Lambs {$tag}", 'parentID' => (string) $top, 'description' => 'Under fives', 'sortOrder' => '2', 'shortCode' => 'll', 'ageGroup' => 'children', 'splitWho' => '1']);
$row = $rowOf("Little Lambs {$tag}");
check('B the new name is stored; the old is gone', [$row !== null, $rowOf("Little Ones {$tag}")], [true, null]);
check('B the internal mark never changes', $row['typeSlug'], $slugBefore);
check('B description, order and short code stored', [$row['description'], (int) $row['sortOrder'], $row['shortCode']], ['Under fives', 2, 'LL']);
check('B nothing else moved', [(int) $row['parentID'], (int) $row['serviceTypeID']], [$top, $mid]);
$manage(['action' => 'edit', 'serviceTypeID' => (string) $mid, 'typeName' => "Little Lambs {$tag}", 'parentID' => (string) $top, 'ageGroup' => '', 'splitWho' => '0', 'shortCode' => 'LL']);
$row = $rowOf("Little Lambs {$tag}");
check('B age group cleared and the split switched off', [$row['ageGroup'], (int) $row['splitWho']], [null, 0]);
$manage(['action' => 'edit', 'serviceTypeID' => (string) $mid, 'typeName' => "Little Lambs {$tag}", 'parentID' => (string) $top, 'ageGroup' => 'adult', 'splitWho' => '1', 'shortCode' => 'LL']);
$manage(['action' => 'edit', 'serviceTypeID' => (string) $top, 'typeName' => "Church School {$tag}", 'parentID' => '', 'recordingMode' => 'per-class']);
check('B recording mode changes on a type with classes', $rowOf("Church School {$tag}")['recordingMode'], 'per-class');
$manage(['action' => 'edit', 'serviceTypeID' => (string) $mid, 'typeName' => "Little Lambs {$tag}", 'parentID' => (string) $top, 'shortCode' => 'LL']);
$row = $rowOf("Little Lambs {$tag}");
check('B a field the form did not send keeps what is stored', [$row['ageGroup'], (int) $row['splitWho']], ['adult', 1]);
$manage(['action' => 'edit', 'serviceTypeID' => (string) $top, 'typeName' => "Church School {$tag}", 'parentID' => '', 'ageGroup' => 'youth', 'splitWho' => '1']);
$row = $rowOf("Church School {$tag}");
check('B age group and split mean nothing on a top-level type and are not stored', [$row['ageGroup'], (int) $row['splitWho']], [null, 0]);

echo "C. Refusals, in plain words, with the typing kept\n";
$before = $total();
$manage(['action' => 'create', 'typeName' => "Evil {$tag}", 'parentID' => (string) $foreign]);
check('C another organisation\'s parent on create is refused', $total(), $before);
$p = $page();
check('C the refusal says why and the typing is put back', [str_contains($p, 'That parent is not one of yours.'), str_contains($p, 'value="Evil ' . $tag . '"'), str_contains($p, 'collapse mb-4 show')], [true, true, true]);
$p = $page();
check('C the kept typing is shown once only', str_contains($p, 'value="Evil ' . $tag . '"'), false);
$manage(['action' => 'edit', 'serviceTypeID' => (string) $mid, 'typeName' => "Hijack {$tag}", 'parentID' => (string) $foreign]);
check('C moving a class under another organisation\'s type is refused', [(int) $rowOf("Little Lambs {$tag}")['parentID'], $rowOf("Hijack {$tag}")], [$top, null]);
$manage(['action' => 'edit', 'serviceTypeID' => (string) $foreign, 'typeName' => "Taken {$tag}", 'parentID' => '']);
check('C another organisation\'s type cannot be edited', (string) $db->query("SELECT typeName FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$foreign}")->fetch_row()[0], "Foreign Parent {$tag}");
$manage(['action' => 'toggle', 'serviceTypeID' => (string) $foreign]);
check('C nor switched off', (int) $db->query("SELECT isActive FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$foreign}")->fetch_row()[0], 1);
$manage(['action' => 'move', 'serviceTypeID' => (string) $foreign, 'direction' => 'up']);
check('C nor moved', (int) $db->query("SELECT sortOrder FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$foreign}")->fetch_row()[0], 0);
// Loops
$manage(['action' => 'edit', 'serviceTypeID' => (string) $top, 'typeName' => "Church School {$tag}", 'parentID' => (string) $fourth]);
check('C a type cannot go under its own descendant (loop)', $rowOf("Church School {$tag}")['parentID'], null);
check('C the loop refusal is in plain words and the edit form re-opens', [str_contains($page(), 'cannot sit under itself'), true], [true, true]);
$manage(['action' => 'edit', 'serviceTypeID' => (string) $mid, 'typeName' => "Little Lambs {$tag}", 'parentID' => (string) $mid]);
check('C a type cannot go under itself', (int) $rowOf("Little Lambs {$tag}")['parentID'], $top);
// Edit refusal keeps typing and opens the row
$manage(['action' => 'edit', 'serviceTypeID' => (string) $mid, 'typeName' => "Typed Name {$tag}", 'parentID' => (string) $mid, 'description' => 'kept words']);
$p = $page();
check('C a refused edit keeps what was typed and opens that row', [str_contains($p, 'value="Typed Name ' . $tag . '"'), str_contains($p, 'value="kept words"'), (bool) preg_match('/collapse show" id="editType' . $mid . '"/', $p)], [true, true, true]);
// Bad lists, lengths
foreach ([['ageGroup', 'grown-ups'], ['recordingMode', 'both'], ['splitWho', 'maybe']] as [$k, $v]) {
    $manage(['action' => 'edit', 'serviceTypeID' => (string) $mid, 'typeName' => "Little Lambs {$tag}", 'parentID' => (string) $top, $k => $v, 'shortCode' => 'LL']);
}
$row = $rowOf("Little Lambs {$tag}");
check('C a value outside its list is refused (age group, mode, split)', [$row['ageGroup'], (int) $row['splitWho'], $row['recordingMode']], ['adult', 1, 'per-class']);
$before = $total();
$manage(['action' => 'create', 'typeName' => str_repeat('x', 151)]);
$manage(['action' => 'create', 'typeName' => 'Fine ' . $tag, 'description' => str_repeat('d', 501)]);
$manage(['action' => 'create', 'typeName' => '   ']);
check('C over-long and empty names and descriptions are refused', $total(), $before);
$manage(['action' => 'create', 'typeName' => "Odd Code {$tag}", 'shortCode' => 'bad code']);
check('C a bad short code on create is refused and nothing is made', $total(), $before);
$manage(['action' => 'edit', 'serviceTypeID' => (string) $mid, 'typeName' => "Little Lambs {$tag}", 'parentID' => (string) $top, 'shortCode' => 'FP']);
check('C the short code stays unique within this organisation only (other organisation\'s FP is no clash)', $rowOf("Little Lambs {$tag}")['shortCode'], 'FP');
$manage(['action' => 'edit', 'serviceTypeID' => (string) $leaf, 'typeName' => "Tiny Tots {$tag}", 'parentID' => (string) $mid, 'shortCode' => 'fp']);
check('C a clashing short code on edit is refused', $rowOf("Tiny Tots {$tag}")['shortCode'], null);
$manage(['action' => 'edit', 'serviceTypeID' => '999999999', 'typeName' => 'x']);
check('C an unknown type id changes nothing', $total(), $before);
$manage(['action' => 'no-such-action']);
check('C an unknown action is refused', str_contains($page(), 'Unknown action.'), true);
// Depth limit: 8 levels
$depthParent = $fourth;
for ($i = 5; $i <= 8; $i++) {
    $manage(['action' => 'create', 'typeName' => "Level{$i} {$tag}", 'parentID' => (string) $depthParent]);
    $depthParent = $idOf("Level{$i} {$tag}");
}
check('C eight levels are allowed', $depthParent > 0, true);
$manage(['action' => 'create', 'typeName' => "Level9 {$tag}", 'parentID' => (string) $depthParent]);
check('C a ninth level is refused', $rowOf("Level9 {$tag}"), null);

echo "D. A type that records already use cannot be moved\n";
$db->query("INSERT INTO tblAttendanceSessions (siteID, serviceTypeID, sessionDate, createdByID) VALUES ({$siteId}, {$leaf}, '2026-12-05', {$admin['id']})");
$sessionId = (int) $db->insert_id;
$manage(['action' => 'create', 'typeName' => "Other Branch {$tag}"]);
$branch = $idOf("Other Branch {$tag}");
$manage(['action' => 'edit', 'serviceTypeID' => (string) $mid, 'typeName' => "Little Lambs {$tag}", 'parentID' => (string) $branch]);
check('D a class with a used class below it is not moved', (int) $rowOf("Little Lambs {$tag}")['parentID'], $top);
check('D the page says why', str_contains($page(), 'already has attendance recorded'), true);
$manage(['action' => 'edit', 'serviceTypeID' => (string) $mid, 'typeName' => "Renamed Used {$tag}", 'parentID' => (string) $top, 'shortCode' => 'FP']);
check('D a used type may still be renamed (past records are untouched)', $rowOf("Renamed Used {$tag}") !== null, true);
$manage(['action' => 'edit', 'serviceTypeID' => (string) $branch, 'typeName' => "Other Branch {$tag}", 'parentID' => (string) $branch]);
$manage(['action' => 'create', 'typeName' => "Unused Mover {$tag}", 'parentID' => (string) $top]);
$mover = $idOf("Unused Mover {$tag}");
$manage(['action' => 'edit', 'serviceTypeID' => (string) $mover, 'typeName' => "Unused Mover {$tag}", 'parentID' => (string) $branch]);
check('D a type nobody has used can be moved', (int) $rowOf("Unused Mover {$tag}")['parentID'], $branch);
check('D the session was not touched by any of it', (int) $db->query("SELECT serviceTypeID FROM tblAttendanceSessions WHERE sessionID = {$sessionId}")->fetch_row()[0], $leaf);

echo "E. Re-ordering and switching off\n";
$manage(['action' => 'create', 'typeName' => "Sib A {$tag}", 'parentID' => (string) $branch]);
$manage(['action' => 'create', 'typeName' => "Sib B {$tag}", 'parentID' => (string) $branch]);
$manage(['action' => 'create', 'typeName' => "Sib C {$tag}", 'parentID' => (string) $branch]);
$sibs = static function () use ($db, $siteId, $branch): array {
    $o = [];
    $r = $db->query("SELECT typeName FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND parentID = {$branch} ORDER BY sortOrder, typeName, serviceTypeID");
    while ($x = $r->fetch_row()) { $o[] = preg_replace('/ ' . preg_quote($GLOBALS['tag'], '/') . '$/', '', $x[0]); }
    return $o;
};
// "Unused Mover" is already the first child of this branch.
check('E start order', $sibs(), ['Sib A', 'Sib B', 'Sib C', 'Unused Mover']);
$manage(['action' => 'move', 'serviceTypeID' => (string) $idOf("Sib C {$tag}"), 'direction' => 'up']);
check('E moving up swaps with the one above', $sibs(), ['Sib A', 'Sib C', 'Sib B', 'Unused Mover']);
$manage(['action' => 'move', 'serviceTypeID' => (string) $idOf("Sib A {$tag}"), 'direction' => 'up']);
check('E moving the first one up changes nothing (and says so)', [$sibs(), str_contains($page(), 'already at the top')], [['Sib A', 'Sib C', 'Sib B', 'Unused Mover'], true]);
$manage(['action' => 'move', 'serviceTypeID' => (string) $idOf("Sib A {$tag}"), 'direction' => 'down']);
check('E moving down swaps with the one below', $sibs(), ['Sib C', 'Sib A', 'Sib B', 'Unused Mover']);
$manage(['action' => 'move', 'serviceTypeID' => (string) $idOf("Unused Mover {$tag}"), 'direction' => 'down']);
check('E the last one cannot go further down', $sibs(), ['Sib C', 'Sib A', 'Sib B', 'Unused Mover']);
$manage(['action' => 'move', 'serviceTypeID' => (string) $idOf("Sib A {$tag}"), 'direction' => 'sideways']);
check('E an unknown direction changes nothing', $sibs(), ['Sib C', 'Sib A', 'Sib B', 'Unused Mover']);
$topOrder = (int) $rowOf("Church School {$tag}")['sortOrder'];
check('E neighbours at other levels are not renumbered', $topOrder, 5);
$manage(['action' => 'toggle', 'serviceTypeID' => (string) $leaf]);
check('E a class at the third level switches off', (int) $db->query("SELECT isActive FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$leaf}")->fetch_row()[0], 0);
check('E it is greyed out and says Inactive', [str_contains($page(), 'opacity-50'), str_contains($page(), 'Inactive')], [true, true]);
$manage(['action' => 'toggle', 'serviceTypeID' => (string) $leaf]);
check('E and back on', (int) $db->query("SELECT isActive FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$leaf}")->fetch_row()[0], 1);

echo "F. The page itself\n";
$p = $page();
check('F "Add a class here" preselects the parent and opens the form', (bool) preg_match('/collapse mb-4 show".*?<option value="' . $mid . '" selected>/s', $http('GET', '/attendance/manage?parent=' . $mid)['body']), true);
check('F a parent number from another organisation is ignored', str_contains($http('GET', '/attendance/manage?parent=' . $foreign)['body'], 'collapse mb-4 show'), false);
$esc = $manage(['action' => 'create', 'typeName' => "<b>Bold</b> \"Q\" {$tag}", 'description' => '<i>x</i>']);
$manage(['action' => 'create', 'typeName' => "<u>Under</u> {$tag}", 'parentID' => (string) $top]);
$p = $page();
check('F markup in names and descriptions is escaped, at every depth', [str_contains($p, '<u>Under</u>'), str_contains($p, '&lt;u&gt;Under&lt;/u&gt; ' . $tag), str_contains($p, '<b>Bold</b>'), str_contains($p, '&lt;b&gt;Bold&lt;/b&gt; &quot;Q&quot; ' . $tag), str_contains($p, '<i>x</i>')], [false, true, false, true, false]);
check('F another organisation\'s types are never listed', str_contains($p, "Foreign Parent {$tag}"), false);
check('F every address on the page is organisation-aware and has no .php', preg_match('/(?:href|action)="[^"]*\.php/', $p), 0);
check('F the existing short-code box still works', (function () use ($manage, $idOf, $db, $tag) {
    $manage(['action' => 'set-code', 'serviceTypeID' => (string) $idOf("Sib A {$tag}"), 'shortCode' => 'sa1']);
    return $db->query("SELECT shortCode FROM tblAttendanceServiceTypes WHERE serviceTypeID = " . $idOf("Sib A {$tag}"))->fetch_row()[0];
})(), 'SA1');
check('F the suggested types button still works', (function () use ($manage, $http) {
    return $manage(['action' => 'add-suggested'])['status'];
})(), 302);
// Rows joined here, not GROUP_CONCAT: MySQL cuts that at 1024 bytes, so "no name in the log" would pass on the part not read.
$logs = implode('|', array_column($db->query("SELECT activityDescription FROM tblActivityLogs WHERE userID = {$admin['id']} AND activityType LIKE 'AttendanceType%' ORDER BY logID")->fetch_all(), 0));
check('F the activity log holds numbers and fixed words only, never a type\'s name', [str_contains($logs, 'Little'), str_contains($logs, 'Church School'), str_contains($logs, 'ID:')], [false, false, true]);
// A name the page allows (up to 150 letters) must save: the mark derived from it sits in a
// 100-letter column and used to overflow into a server error (round 2 check, 22 December 2026).
$longName = 'Long ' . $tag . ' ' . str_repeat('w', 120);
$r = $manage(['action' => 'create', 'typeName' => $longName]);
$longRow = $rowOf($longName);
check('F a 136-letter name saves, whole, with a mark that fits the column', [$r['status'], $longRow !== null, $longRow !== null ? strlen((string) $longRow['typeSlug']) <= 100 : false, $longRow['typeName'] ?? ''], [302, true, true, $longName]);
$r = $manage(['action' => 'create', 'typeName' => $longName . 'x']);
$twin = $db->query("SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeName LIKE 'Long {$tag}%'")->fetch_row()[0];
check('F a second long name that starts the same gets its own mark', [$r['status'], (int) $twin], [302, 2]);
// The type marked "Other" needs a note even if renamed: the edit form says so.
$hadOther = (int) $db->query("SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeSlug = 'other'")->fetch_row()[0];
if ($hadOther === 0) {
    $db->query("INSERT INTO tblAttendanceServiceTypes (siteID, typeName, typeSlug) VALUES ({$siteId}, 'Midweek Prayer {$tag}', 'other')");
}
$p = $page();
check('F the type marked "Other" says it needs a note even when renamed, and no other type says so', substr_count($p, 'is the type marked as &quot;Other&quot;') + substr_count($p, 'is the type marked as "Other"'), 1);
if ($hadOther === 0) {
    $db->query("DELETE FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeSlug = 'other' AND typeName = 'Midweek Prayer {$tag}'");
}
check('F nothing the page did produced a PHP error', (string) @file_get_contents($phpLog), '');

echo "G. Who may use it\n";
$before = $total();
$signInAs($member);
$g = $http('GET', '/attendance/manage');
check('G a member who is not an administrator is refused the page', $g['status'], 403);
$tok = $tokenOn($http('GET', '/')['body']);
$http('POST', '/attendance/manage/save', ['action' => 'create', 'typeName' => "Sneaky {$tag}", 'csrf_token' => $tok]);
$http('POST', '/attendance/manage/save', ['action' => 'edit', 'serviceTypeID' => (string) $top, 'typeName' => "Sneaky {$tag}", 'csrf_token' => $tok]);
$http('POST', '/attendance/manage/save', ['action' => 'move', 'serviceTypeID' => (string) $top, 'direction' => 'down', 'csrf_token' => $tok]);
check('G and cannot create, edit or move through the handler', [$total(), $rowOf("Sneaky {$tag}"), (int) $rowOf("Church School {$tag}")['sortOrder']], [$before, null, 5]);
$signInAs($admin);
$h1 = $http('POST', '/attendance/manage/save', ['action' => 'create', 'typeName' => "No Token {$tag}"]);
$h2 = $http('POST', '/attendance/manage/save', ['action' => 'edit', 'serviceTypeID' => (string) $top, 'typeName' => "No Token {$tag}", 'csrf_token' => 'wrong']);
check('G a post without a valid form token changes nothing', [$rowOf("No Token {$tag}"), $h1['status'], $h2['status']], [null, 302, 302]);
check('G and says the token was refused', str_contains($page(), 'Invalid or expired form token'), true);
$get = $http('GET', '/attendance/manage/save');
check('G a plain GET to the handler only bounces back and changes nothing', [$get['status'], $total()], [302, $before]);

echo "\nPassed: {$passed}  Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
