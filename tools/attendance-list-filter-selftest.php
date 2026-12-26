<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/attendance-list-filter-selftest.php
 *
 * The Attendance list's Service Type filter on the nested tree (package B-4),
 * over real HTTP.
 *
 * WHY: the filter listed top-level types and matched exactly, so choosing
 * "Sabbath School" hid every class record and a class could not be chosen.
 * Now a type finds its own sessions and every descendant's, a class finds only
 * its own, and a session that carries a count line for a class is found when
 * that class is chosen.
 *
 * WHAT IT CANNOT DO: one worker, so two saves at the very same moment are not tested.
 *
 * Usage: SELFTEST_DB_NAME=selftest_attlistfilter SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/attendance-list-filter-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9187). The database must already hold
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
$child = sys_get_temp_dir() . $sep . 'attendance-listfilter-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/attendance-list-filter-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/attendance-list-filter-selftest.php for ONE run. Test only.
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

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9187;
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
    return ['id' => $userId, 'name' => $name, 'signIn' => $signIn, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'at-' . $tag . $label . '.txt'];
};
$admin  = $makePerson('admin', 1);
$member = $makePerson('member', 0);

// A second organisation, whose types an administrator of the first must never reach.
$otherKey = 'o' . bin2hex(random_bytes(4));
$db->query("INSERT INTO tblSites (siteName, siteKey, isActive) VALUES ('Other {$tag}', '{$otherKey}', 1)");
$otherSite = (int) $db->insert_id;
$types = [];
$addType = static function (string $name, ?int $parent, ?string $code = null, ?int $site = null) use ($db, $siteId, $tag, &$types): int {
    $site ??= $siteId;
    $slug = 'st-' . $tag . '-' . count($types) . '-' . bin2hex(random_bytes(2));
    $stmt = $db->prepare('INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug, shortCode) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('iisss', $site, $parent, $name, $slug, $code);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $stmt->close();
    $types[] = $id;
    return $id;
};
$ss      = $addType('Sabbath School', null, 'SS');
$youth   = $addType('Youth / Young Adult', $ss);
$kids    = $addType('Children', $ss);
$primary = $addType('Primary', $kids);
$plain   = $addType('Prayer Meeting', null);
$one     = $addType('Worship', null);
$tricky  = $addType('<b>Odd</b> "Class"', $ss);
$foreign = $addType('Foreign Parent', null, 'FP', $otherSite);
$people  = [$admin, $member];

register_shutdown_function(static function () use ($db, $people, &$types, $otherSite): void {
    if (count($types) > 0) {
        $in = implode(',', array_map('intval', $types));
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
$codeOf = static function (int $id) use ($db): ?string {
    $r = $db->query("SELECT shortCode FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$id}")->fetch_row();
    return $r === null ? 'MISSING' : $r[0];
};
$sessionOn = static function (int $typeId, string $date, int $site = 0) use ($db, $siteId, $admin): int {
    $site = $site > 0 ? $site : $siteId;
    $db->query("INSERT INTO tblAttendanceSessions (siteID, serviceTypeID, sessionDate, createdByID) VALUES ({$site}, {$typeId}, '{$date}', {$admin['id']})");
    return (int) $db->insert_id;
};
$line = static function (int $sessionId, int $classId, int $n) use ($db): void {
    $db->query("INSERT INTO tblAttendanceCounts (sessionID, groupLabel, headcount, classTypeID) VALUES ({$sessionId}, 'Class line', {$n}, {$classId})");
};
/** The session numbers a listing page shows (read from the Edit links), sorted. */
$idsOn = static function (string $body): array {
    preg_match_all('/record\?edit=(\d+)/', $body, $m);
    $ids = array_map('intval', $m[1]);
    sort($ids);
    return $ids;
};
$list = static function (array $q) use ($http): string {
    return $http('GET', '/attendance' . ($q === [] ? '' : '?' . http_build_query($q)))['body'];
};
$sorted = static function (array $a): array { sort($a); return $a; };

$signInAs($admin);

// The sessions. Dates are all in 2026 and distinct, so a date filter can pick one.
$sSs      = $sessionOn($ss, '2026-03-07');                 // recorded for the parent
$sYouth   = $sessionOn($youth, '2026-03-14');              // recorded for a class
$sKids    = $sessionOn($kids, '2026-03-21');               // a middle level
$sPrimary = $sessionOn($primary, '2026-03-28');            // three levels down
$sLineY   = $sessionOn($ss, '2026-04-04');                 // parent session carrying a Youth line
$line($sLineY, $youth, 7);
$sLineP   = $sessionOn($ss, '2026-04-11');                 // parent session carrying a Primary line
$line($sLineP, $primary, 9);
$sPlain   = $sessionOn($plain, '2026-04-18');
$sTricky  = $sessionOn($tricky, '2026-04-25');
$sForeignOwn = $sessionOn($foreign, '2026-05-02', $otherSite);   // really the other organisation's
$sBadLink = $sessionOn($foreign, '2026-05-09');                  // this organisation's session wrongly pointing at a foreign type
$mine = [$sSs, $sYouth, $sKids, $sPrimary, $sLineY, $sLineP, $sPlain, $sTricky];

echo "A. No filter\n";
$all = $idsOn($list(['perPage' => 100]));
check('A every one of this organisation\'s sessions is listed, the foreign one is not', array_values(array_intersect($all, array_merge($mine, [$sForeignOwn]))), $sorted($mine));

echo "B. A parent shows its own, every class's, and sessions carrying a class line\n";
check('B Sabbath School finds the whole tree, both shapes',
    array_values(array_intersect($idsOn($list(['type' => (string) $ss])), $mine)),
    $sorted([$sSs, $sYouth, $sKids, $sPrimary, $sLineY, $sLineP, $sTricky]));
check('B the other top-level type is not in it', in_array($sPlain, $idsOn($list(['type' => (string) $ss])), true), false);

echo "C. A class shows only that class\n";
check('C Youth: its own sessions and the one carrying a Youth line',
    array_values(array_intersect($idsOn($list(['type' => (string) $youth])), $mine)), $sorted([$sYouth, $sLineY]));
check('C Youth does not show its parent\'s own session or a sibling', array_intersect($idsOn($list(['type' => (string) $youth])), [$sSs, $sKids, $sTricky]), []);

echo "D. Three levels\n";
check('D Children (middle) finds itself, Primary below it and the Primary line',
    array_values(array_intersect($idsOn($list(['type' => (string) $kids])), $mine)), $sorted([$sKids, $sPrimary, $sLineP]));
check('D Primary (bottom) finds its own and the line', array_values(array_intersect($idsOn($list(['type' => (string) $primary])), $mine)), $sorted([$sPrimary, $sLineP]));
check('D a type with no sessions below shows only itself', array_values(array_intersect($idsOn($list(['type' => (string) $plain])), $mine)), [$sPlain]);

echo "E. The drop-down\n";
$page = $list([]);
preg_match('/<select name="type".*?<\/select>/s', $page, $sel);
$select = $sel[0] ?? '';
check('E the select was found', $select !== '', true);
preg_match_all('/<option value="(\d*)"[^>]*>\s*((?:&nbsp;)*)(.*?)\s*<\/option>/s', $select, $opts, PREG_SET_ORDER);
$optionOf = [];
foreach ($opts as $o) { $optionOf[$o[1]] = ['depth' => substr_count($o[2], '&nbsp;&nbsp;&nbsp;'), 'text' => $o[3]]; }
check('E a class can be chosen (it is an option)', isset($optionOf[(string) $youth]), true);
check('E a third-level class can be chosen', isset($optionOf[(string) $primary]), true);
check('E indentation follows the depth', [$optionOf[(string) $ss]['depth'] ?? -1, $optionOf[(string) $youth]['depth'] ?? -1, $optionOf[(string) $primary]['depth'] ?? -1], [0, 1, 2]);
check('E labels are the short-code ones', [$optionOf[(string) $youth]['text'] ?? '', $optionOf[(string) $primary]['text'] ?? ''], ['SS: Youth / Young Adult', 'SS: CHI: Primary']);
$order = array_keys($optionOf);
$posOf = static fn (int $id): int => (int) array_search($id, $order, true);
check('E every class sits below its parent, and Primary directly after Children', [$posOf($ss) < $posOf($youth), $posOf($ss) < $posOf($kids), $posOf($kids) < $posOf($primary), $posOf($primary) === $posOf($kids) + 1, $posOf($ss) < $posOf($tricky)], [true, true, true, true, true]);
check('E another organisation\'s type is never listed', [isset($optionOf[(string) $foreign]), str_contains($select, 'Foreign Parent')], [false, false]);
check('E the chosen type is the selected option', preg_match('/<option value="' . $youth . '"[^>]*selected/s', $list(['type' => (string) $youth])), 1);
check('E markup in a name is escaped', [str_contains($select, '<b>Odd</b>'), str_contains($select, '&lt;b&gt;Odd&lt;/b&gt;')], [false, true]);

echo "F. Another organisation's type, and rubbish\n";
$fp = $http('GET', '/attendance?type=' . $foreign);
check('F a foreign type shows nothing and no error', [$fp['status'], $idsOn($fp['body'])], [200, []]);
check('F ...and nothing says whether the type exists', [str_contains($fp['body'], 'Foreign Parent'), stripos($fp['body'], 'not found') !== false || stripos($fp['body'], 'exception') !== false], [false, false]);
foreach (['abc', '0', '-1', '1 OR 1=1', '99999999999999999999', $ss . 'x'] as $junk) {
    $r = $http('GET', '/attendance?type=' . rawurlencode($junk));
    check("F junk type '{$junk}' shows nothing and the page still opens", [$r['status'], $idsOn($r['body'])], [200, []]);
}
check('F an array sent as the type is harmless (page opens, no filter)', $http('GET', '/attendance?type[]=1')['status'], 200);
check('F the foreign session wrongly pointing at a foreign type never shows for a foreign type', in_array($sBadLink, $idsOn($list(['type' => (string) $foreign])), true), false);

echo "G. Dates and the type together\n";
check('G type + from', array_values(array_intersect($idsOn($list(['type' => (string) $ss, 'from' => '2026-04-01'])), $mine)), $sorted([$sLineY, $sLineP, $sTricky]));
check('G type + to', array_values(array_intersect($idsOn($list(['type' => (string) $ss, 'to' => '2026-03-14'])), $mine)), $sorted([$sSs, $sYouth]));
check('G class + both dates', array_values(array_intersect($idsOn($list(['type' => (string) $youth, 'from' => '2026-04-01', 'to' => '2026-04-30'])), $mine)), [$sLineY]);
check('G the total-sessions card counts the filtered set', (bool) preg_match('/<h3 class="mb-1">7<\/h3>\s*<small class="text-muted">Total Sessions/', $list(['type' => (string) $ss, 'from' => '2026-03-01', 'to' => '2026-04-30'])), true);

echo "H. Pagination keeps the filter\n";
$bulk = [];
for ($i = 0; $i < 27; $i++) {
    $bulk[] = $sessionOn($youth, '2025-' . str_pad((string) (1 + intdiv($i, 28)), 2, '0', STR_PAD_LEFT) . '-' . str_pad((string) (1 + $i % 28), 2, '0', STR_PAD_LEFT));
}
$p1 = $http('GET', '/attendance?type=' . $ss . '&from=2025-01-01&to=2025-12-31')['body'];
check('H page one holds 25', count($idsOn($p1)), 25);
check('H the page links carry type, dates and the page number', (bool) preg_match('/href="[^"]*type=' . $ss . '&amp;from=2025-01-01&amp;to=2025-12-31&amp;page=2"/', $p1), true);
$p2 = $http('GET', '/attendance?type=' . $ss . '&from=2025-01-01&to=2025-12-31&page=2')['body'];
check('H page two holds the last 2 and no overlap', [count($idsOn($p2)), array_intersect($idsOn($p1), $idsOn($p2))], [2, []]);
check('H the CSV link is still on the page', str_contains($p1, 'attendance/export?csrf_token='), true);
check('H and so are the Event column and the badges', [str_contains($p1, 'Event</div>'), str_contains($p1, 'badge bg-secondary')], [true, true]);
$db->query('DELETE FROM tblAttendanceSessions WHERE sessionID IN (' . implode(',', $bulk) . ')');

echo "I. A loop in the tree cannot hang the page\n";
$db->query("UPDATE tblAttendanceServiceTypes SET parentID = {$primary} WHERE serviceTypeID = {$ss}");
$loop = $http('GET', '/attendance?type=' . $ss);
check('I the page still answers with a loop in the data', $loop['status'], 200);
$db->query("UPDATE tblAttendanceServiceTypes SET parentID = NULL WHERE serviceTypeID = {$ss}");

echo "J. Planted faults: each must turn its named checks red\n";
$childIndex = $child . $sep . 'web' . $sep . '_apps' . $sep . 'attendance' . $sep . 'index.php';
$childClasses = $child . $sep . 'web' . $sep . '_core' . $sep . 'AttendanceClasses.php';
$plant = static function (string $file, string $from, string $to): string {
    $orig = (string) file_get_contents($file);
    if (substr_count($orig, $from) !== 1) {
        refuse('a planted fault could not be applied (' . substr_count($orig, $from) . ' matches of ' . $from . ')');
    }
    file_put_contents($file, str_replace($from, $to, $orig));
    return $orig;
};
$probe = static function () use ($list, $idsOn, $ss, $youth, $foreign, $mine, $sorted): array {
    return [
        'parent' => array_values(array_intersect($idsOn($list(['type' => (string) $ss])), $mine)),
        'class'  => array_values(array_intersect($idsOn($list(['type' => (string) $youth])), $mine)),
        'foreign' => $list(['type' => (string) $foreign]),
        'menu'   => (preg_match('/<select name="type".*?<\/select>/s', $list([]), $mm) === 1 ? $mm[0] : ''),
    ];
};
// Fault 1: exact match only (the old behaviour).
$orig = $plant($childIndex, '$inTree       = array_merge([$chosenId], AttendanceClasses::descendantIds($classMap, $chosenId));', '$inTree       = [$chosenId];');
$r = $probe();
file_put_contents($childIndex, $orig);
check('J1 exact match only: the parent no longer finds its classes (B goes red)', $r['parent'] === $sorted([$sSs, $sYouth, $sKids, $sPrimary, $sLineY, $sLineP, $sTricky]), false);
// Fault 2: the tree is read across organisations.
$orig = $plant($childClasses, "WHERE `siteID` = ?'\n        );\n        if (\$stmt === false) {\n            return \$map;", "WHERE (`siteID` = ? OR 1 = 1)'\n        );\n        if (\$stmt === false) {\n            return \$map;");
$r = $probe();
file_put_contents($childClasses, $orig);
check('J2 organisation scope dropped: the foreign type shows in the menu (E/F go red)', str_contains($r['menu'], 'Foreign Parent'), true);
check('J2 ...and choosing it lists the wrongly-linked session (F goes red)', in_array($sBadLink, $idsOn($r['foreign']), true), true);
// Restored byte-identically, and green again.
check('J restored: the page file is identical to the repository\'s', md5_file($childIndex), md5_file($repo . $sep . 'web' . $sep . '_apps' . $sep . 'attendance' . $sep . 'index.php'));
check('J restored: the class file is identical to the repository\'s', md5_file($childClasses), md5_file($repo . $sep . 'web' . $sep . '_core' . $sep . 'AttendanceClasses.php'));
$r = $probe();
check('J restored: the parent finds its classes again', count($r['parent']), 7);
check('J restored: the foreign type shows nothing again', [str_contains($r['menu'], 'Foreign Parent'), $idsOn($r['foreign'])], [false, []]);

echo "\nPassed: {$passed}  Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
