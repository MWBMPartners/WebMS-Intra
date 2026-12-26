<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/denominations-selftest.php
 *
 * Admin, Settings, Denomination (D-294, D-295, package A-1), over real HTTP on a
 * real database: choosing, changing and clearing a denomination, the offers
 * ("What we can set up for you": preview, then apply), organisation isolation,
 * non-church organisations, the form token, who may use the page, escaping and
 * the general settings editor's refusal of the two keys.
 *
 * WHY: choosing a denomination must change NOTHING but one stored word; every
 * offer only ever ADDS what is missing; another organisation is never touched;
 * and an organisation that chooses nothing sees no difference at all.
 *
 * WHAT IT CANNOT DO: one worker, so two administrators pressing "add" at the
 * very same moment are not tested (the transaction and the lock are the guard).
 *
 * Usage: SELFTEST_DB_NAME=selftest_denominations SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/denominations-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9201). The database must already hold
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
$child = sys_get_temp_dir() . $sep . 'denominations-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/denominations-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/denominations-selftest.php for ONE run. Test only.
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

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9201;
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
$tag = 'dn' . bin2hex(random_bytes(4));
$password = 'Dn' . bin2hex(random_bytes(8)) . '!9x';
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
    return ['id' => $userId, 'name' => $name, 'signIn' => $signIn, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dn-' . $tag . $label . '.txt'];
};
$admin  = $makePerson('admin', 1);
$member = $makePerson('member', 0);

// A second organisation: a choice made by the first must never reach it.
$otherKey = 'o' . bin2hex(random_bytes(4));
$db->query("INSERT INTO tblSites (siteName, siteKey, isActive) VALUES ('Other {$tag}', '{$otherKey}', 1)");
$otherSite = (int) $db->insert_id;
$people = [$admin, $member];

// What the installation's industry was, so the run can put it back.
$industryRow = $db->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'portal.industry' AND siteID IS NULL")->fetch_assoc();
$industryWas = $industryRow === null ? null : (string) $industryRow['settingValue'];
$sabbathRow  = $db->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'portal.sabbath.enabled' AND siteID IS NULL")->fetch_assoc();
$sabbathWas  = $sabbathRow === null ? null : (string) $sabbathRow['settingValue'];

$idsOf = static function (string $table, string $col) use ($db, $siteId): array {
    $o = [];
    $r = $db->query("SELECT {$col} FROM {$table} WHERE siteID = {$siteId}");
    while ($row = $r->fetch_row()) { $o[] = (int) $row[0]; }
    return $o;
};
$attIdsAtStart = $idsOf('tblAttendanceServiceTypes', 'serviceTypeID');
$evtIdsAtStart = $idsOf('tblEventTypes', 'typeID');

$setIndustry = static function (?string $value) use ($db): void {
    $db->query("DELETE FROM tblSettings WHERE settingKey = 'portal.industry' AND siteID IS NULL");
    if ($value !== null) {
        $stmt = $db->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'portal.industry', ?, '', 0)");
        $stmt->bind_param('s', $value);
        $stmt->execute();
        $stmt->close();
    }
};

register_shutdown_function(static function () use ($db, $people, $tag, $siteId, $otherSite, $setIndustry, $industryWas, $idsOf, $attIdsAtStart, $evtIdsAtStart): void {
    $setIndustry($industryWas);
    $db->query("DELETE FROM tblSettings WHERE settingKey IN ('org.denomination','org.worshipDay') AND siteID IN ({$siteId}, {$otherSite})");
    // Every type this run added (anything not there at the start), children first.
    foreach ([['tblAttendanceServiceTypes', 'serviceTypeID', $attIdsAtStart], ['tblEventTypes', 'typeID', $evtIdsAtStart]] as [$table, $col, $was]) {
        $new = array_diff($idsOf($table, $col), $was);
        if (count($new) > 0) {
            $in = implode(',', $new);
            if ($table === 'tblAttendanceServiceTypes') {
                $db->query("DELETE c FROM tblAttendanceCounts c JOIN tblAttendanceSessions s ON s.sessionID = c.sessionID WHERE s.serviceTypeID IN ({$in})");
                $db->query("DELETE FROM tblAttendanceSessions WHERE serviceTypeID IN ({$in})");
            }
            $db->query("UPDATE {$table} SET parentID = NULL WHERE {$col} IN ({$in})");
            $db->query("DELETE FROM {$table} WHERE {$col} IN ({$in})");
        }
    }
    foreach ($people as $p) {
        @unlink($p['jar']);
        $db->query("DELETE FROM tblActivityLogs WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblLocalAccounts WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUserSites WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUsers WHERE userID = {$p['id']}");
    }
    // Types made in the OTHER organisation (the same-name check in section C).
    $db->query("DELETE FROM tblAttendanceServiceTypes WHERE siteID = {$otherSite}");
    $db->query("DELETE FROM tblEventTypes WHERE siteID = {$otherSite}");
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
$pageBody = static fn(): string => $GLOBALS['http']('GET', '/admin/settings/denomination')['body'];
$post = static function (array $fields, bool $withToken = true) use ($http, $tokenOn): array {
    $t = $tokenOn($http('GET', '/admin/settings/denomination')['body']);
    if ($t === '') {
        refuse('no form token on the Denomination page');
    }
    return $http('POST', '/admin/settings/denomination/save', $withToken === true ? $fields + ['csrf_token' => $t] : $fields);
};
$stored = static function (string $key, int $site) use ($db): ?string {
    $stmt = $db->prepare('SELECT settingValue FROM tblSettings WHERE settingKey = ? AND siteID = ?');
    $stmt->bind_param('si', $key, $site);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r === null ? null : (string) $r['settingValue'];
};
$installationRows = static fn(): int => (int) $db->query("SELECT COUNT(*) FROM tblSettings WHERE settingKey IN ('org.denomination','org.worshipDay') AND siteID IS NULL")->fetch_row()[0];
$counts = static function () use ($db): array {
    $out = [];
    $r = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'");
    $names = [];
    while ($row = $r->fetch_row()) { $names[] = (string) $row[0]; }
    foreach ($names as $n) {
        $out[$n] = (int) $db->query("SELECT COUNT(*) FROM `{$n}`")->fetch_row()[0];
    }
    return $out;
};
$changedTables = static function (array $before, array $after): array {
    $c = [];
    foreach ($after as $t => $n) {
        if (($before[$t] ?? 0) !== $n) { $c[] = $t; }
    }
    sort($c);
    return $c;
};
$typeCount = static fn(string $table, ?string $like = null): int => (int) $db->query("SELECT COUNT(*) FROM {$table} WHERE siteID = {$siteId}" . ($like === null ? '' : " AND typeName LIKE '" . $db->real_escape_string($like) . "'"))->fetch_row()[0];

$setIndustry(null);
$db->query("DELETE FROM tblSettings WHERE settingKey IN ('org.denomination','org.worshipDay') AND siteID IN ({$siteId}, {$otherSite})");
$signInAs($admin);

echo "A. Choosing a denomination changes nothing but one stored word\n";
$before = $counts();
$sabbathBefore = $db->query("SELECT COUNT(*) FROM tblSettings WHERE settingKey = 'portal.sabbath.enabled'")->fetch_row()[0];
$r = $post(['action' => 'choose', 'denomination' => 'sda']);
check('A choose answered with a redirect', $r['status'], 302);
check('A the organisation\'s own row holds the word', $stored('org.denomination', $siteId), 'sda');
check('A another organisation has no row', $stored('org.denomination', $otherSite), null);
check('A there is no installation-wide row', $installationRows(), 0);
$after = $counts();
$changed = array_values(array_diff($changedTables($before, $after), ['tblActivityLogs', 'tblAuditTrail']));
check('A only tblSettings changed, by one row', [$changed, $after['tblSettings'] - $before['tblSettings']], [['tblSettings'], 1]);
check('A the Sabbath quiet-hours setting is untouched', [$stored('portal.sabbath.enabled', $siteId), (int) $db->query("SELECT COUNT(*) FROM tblSettings WHERE settingKey = 'portal.sabbath.enabled'")->fetch_row()[0]], [null, (int) $sabbathBefore]);
check('A the worship day is not set by choosing', $stored('org.worshipDay', $siteId), null);
$p = $pageBody();
check('A the page shows the four answers and none of the "later" ones', [
    str_contains($p, 'Seventh-day Adventist'), str_contains($p, 'Roman Catholic'), str_contains($p, 'Another church'), str_contains($p, 'Not specified'),
    str_contains($p, 'Lutheran'), str_contains($p, 'Methodist'),
], [true, true, true, true, false, false]);
check('A the stored choice is the ticked radio', preg_match('/id="den_sda"[^>]*checked/', $p), 1);
check('A no offer tick box is ticked by default', [preg_match('/name="offers\[\]"[^>]*checked/', $p), substr_count($p, 'name="offers[]"') > 0], [0, true]);
check('A the Sabbath quiet-hours note is a link only', [str_contains($p, 'never switched on from here'), str_contains($p, '/admin/settings/sabbath')], [true, true]);

echo "B. Changing, clearing and refusing a choice\n";
$post(['action' => 'choose', 'denomination' => 'catholic']);
check('B changed to Roman Catholic', $stored('org.denomination', $siteId), 'catholic');
$r = $post(['action' => 'choose', 'denomination' => 'anglican']);
check('B a researched-but-later word is refused and the choice kept', $stored('org.denomination', $siteId), 'catholic');
$post(['action' => 'choose', 'denomination' => '<script>alert(1)</script>']);
check('B a made-up word is refused and the choice kept', $stored('org.denomination', $siteId), 'catholic');
check('B the made-up word is never printed back', str_contains($pageBody(), '<script>alert(1)'), false);
$post(['action' => 'choose', 'denomination' => 'none']);
check('B Not specified removes the row', $stored('org.denomination', $siteId), null);
check('B no offers are shown with no choice', str_contains($pageBody(), 'data-denomination-offers'), false);
$beforeNone = $typeCount('tblAttendanceServiceTypes') + $typeCount('tblEventTypes');
$r = $post(['action' => 'apply', 'offers' => ['attendanceTypes']]);
check('B applying with no choice adds nothing', $typeCount('tblAttendanceServiceTypes') + $typeCount('tblEventTypes'), $beforeNone);
check('B the installation still holds no row', $installationRows(), 0);

echo "C. The offers: preview writes nothing; apply adds only what is missing\n";
$post(['action' => 'choose', 'denomination' => 'sda']);
$before = $counts();
$post(['action' => 'preview', 'offers' => ['attendanceClasses', 'worshipDay', 'attendanceTypes', 'eventTypes']]);
$p = $pageBody();
check('C the preview lists what is already there and what will be added', [
    str_contains($p, 'data-denomination-preview'), str_contains($p, 'Already there:'), str_contains($p, 'Will be added:'),
], [true, true, true]);
check('C the preview wrote nothing at all', $changedTables($before, $counts()), []);
check('C reloading the preview shows it gone', str_contains($pageBody(), 'data-denomination-preview'), false);

$sabbathTypes = static fn(): int => (int) $db->query("SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND (typeSlug = 'sabbath-school' OR typeSlug LIKE 'ss-%')")->fetch_row()[0];
$classesBefore = $sabbathTypes();
$r = $post(['action' => 'apply', 'offers' => ['attendanceClasses']]);
check('C apply answered with a redirect', $r['status'], 302);
check('C the Sabbath School type and ten classes were added (or were already there)', $sabbathTypes() - $classesBefore, $classesBefore === 0 ? 11 : 11 - $classesBefore);
$after1 = $sabbathTypes();
$post(['action' => 'apply', 'offers' => ['attendanceClasses']]);
check('C pressing it twice adds nothing the second time', $sabbathTypes(), $after1);
$parent = (int) $db->query("SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeSlug = 'sabbath-school' AND parentID IS NULL LIMIT 1")->fetch_row()[0];
check('C the classes sit under the Sabbath School type, with age groups', (int) $db->query("SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE parentID = {$parent} AND ageGroup IS NOT NULL")->fetch_row()[0], 10);

// A class typed by hand and switched off must not be duplicated or switched on.
$db->query("DELETE FROM tblAttendanceCounts WHERE sessionID IN (SELECT sessionID FROM tblAttendanceSessions WHERE serviceTypeID IN (SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeSlug = 'ss-realtime-faith'))");
$db->query("DELETE FROM tblAttendanceSessions WHERE serviceTypeID IN (SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeSlug = 'ss-realtime-faith')");
$db->query("DELETE FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeSlug = 'ss-realtime-faith'");
$db->query("INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug, isActive) VALUES ({$siteId}, {$parent}, 'Real-Time Faith', 'real-time-{$tag}', 0)");
$typed = (int) $db->insert_id;
$totalBefore = $typeCount('tblAttendanceServiceTypes');
$post(['action' => 'apply', 'offers' => ['attendanceClasses']]);
check('C a hand-typed, switched-off "Real-Time Faith" is not duplicated', $typeCount('tblAttendanceServiceTypes'), $totalBefore);
check('C ...and stays switched off', (int) $db->query("SELECT isActive FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$typed}")->fetch_row()[0], 0);

// Types and event types: added once, matched by name or mark, none renamed.
$db->query("INSERT INTO tblAttendanceServiceTypes (siteID, typeName, typeSlug, isActive) VALUES ({$siteId}, 'Prayer Meeting', 'pm-{$tag}', 0) ON DUPLICATE KEY UPDATE typeName = typeName");
$fw = $typeCount('tblAttendanceServiceTypes', 'Family Worship');
// ANOTHER organisation already has types of the same name and mark. They must not
// count as "already there" for this organisation: with the organisation test taken out
// of Denominations::existingTypes() this organisation would be offered nothing (22 Dec 2026).
$db->query("INSERT INTO tblAttendanceServiceTypes (siteID, typeName, typeSlug) VALUES ({$otherSite}, 'Family Worship', 'family-worship')");
check('C premise: this organisation has no Family Worship yet (the other one has)', $typeCount('tblAttendanceServiceTypes', 'Family Worship'), 0);
$post(['action' => 'apply', 'offers' => ['attendanceTypes', 'eventTypes', 'worshipDay']]);
check('C another organisation\'s type of the same name and mark does not stop this one being offered it', $typeCount('tblAttendanceServiceTypes', 'Family Worship'), 1);
check('C Family Worship and the hand-typed (switched-off) Prayer Meeting each exist once', [$typeCount('tblAttendanceServiceTypes', 'Family Worship'), $typeCount('tblAttendanceServiceTypes', 'Prayer Meeting')], [1, 1]);
check('C the day of worship is now Saturday', $stored('org.worshipDay', $siteId), '6');
check('C another organisation got no worship day', $stored('org.worshipDay', $otherSite), null);
$tot = $typeCount('tblAttendanceServiceTypes') + $typeCount('tblEventTypes');
$post(['action' => 'apply', 'offers' => ['attendanceTypes', 'eventTypes', 'worshipDay', 'attendanceClasses']]);
check('C a second apply of everything adds no type at all', $typeCount('tblAttendanceServiceTypes') + $typeCount('tblEventTypes'), $tot);
check('C Vespers, Divine Service and Sabbath School each appear once among event types', [
    $typeCount('tblEventTypes', 'Vespers'), $typeCount('tblEventTypes', 'Divine Service'),
], [1, 1]);

// A different choice offers its own things, and adds them once.
$db->query("INSERT INTO tblAttendanceServiceTypes (siteID, typeName, typeSlug) VALUES ({$siteId}, 'Eucharist {$tag}', 'vigil-mass')");
$post(['action' => 'choose', 'denomination' => 'catholic']);
$post(['action' => 'apply', 'offers' => ['attendanceTypes', 'eventTypes']]);
check('C Catholic: a type with the same mark but another name is left alone, not duplicated', [$typeCount('tblAttendanceServiceTypes', 'Vigil Mass'), $typeCount('tblAttendanceServiceTypes', 'Eucharist %')], [0, 1]);
check('C Catholic: Sunday Mass added once', $typeCount('tblAttendanceServiceTypes', 'Sunday Mass'), 1);
$tot = $typeCount('tblAttendanceServiceTypes') + $typeCount('tblEventTypes');
$post(['action' => 'apply', 'offers' => ['attendanceTypes', 'eventTypes']]);
check('C Catholic: a second apply adds nothing', $typeCount('tblAttendanceServiceTypes') + $typeCount('tblEventTypes'), $tot);
$post(['action' => 'apply', 'offers' => ['worshipDay']]);
check('C changing the choice never overwrote the worship day already set', $stored('org.worshipDay', $siteId), '6');
$classesNow = $sabbathTypes();
$post(['action' => 'apply', 'offers' => ['attendanceClasses']]);
check('C an offer the stored choice does not make is ignored (classes under Catholic)', $sabbathTypes(), $classesNow);
$post(['action' => 'choose', 'denomination' => 'none']);
check('C clearing the choice removed nothing that was added', [$typeCount('tblAttendanceServiceTypes', 'Sunday Mass'), $stored('org.worshipDay', $siteId)], [1, '6']);

echo "D. A church-type check, the form token and who may use it\n";
$setIndustry('school');
$p = $pageBody();
check('D a non-church organisation is told so and offered no choice', [str_contains($p, 'data-denomination-not-church'), str_contains($p, 'name="denomination"')], [true, false]);
$r = $post(['action' => 'choose', 'denomination' => 'sda']);
check('D a posted save is refused for a non-church organisation', $stored('org.denomination', $siteId), null);
$setIndustry('church');
$post(['action' => 'choose', 'denomination' => 'other']);
check('D an organisation whose type is church can choose', $stored('org.denomination', $siteId), 'other');
$setIndustry(null);
$post(['action' => 'choose', 'denomination' => 'sda'], false);
check('D a post without the form token changes nothing', $stored('org.denomination', $siteId), 'other');
$state['jar'] = $member['jar'];
$signInAs($member);
check('D an ordinary member gets the same refusal for the page and the save', [
    $http('GET', '/admin/settings/denomination')['status'],
    $http('POST', '/admin/settings/denomination/save', ['action' => 'choose', 'denomination' => 'sda'])['status'],
], [403, 403]);
check('D ...and nothing changed', $stored('org.denomination', $siteId), 'other');
$signInAs($admin);

echo "E. The general settings editor refuses both keys\n";
$stmt = $db->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (?, 'org.worshipDay', '3', '', 0) ON DUPLICATE KEY UPDATE settingValue = '3'");
$stmt->bind_param('i', $siteId);
$stmt->execute();
$stmt->close();
$sid = (int) $db->query("SELECT settingID FROM tblSettings WHERE settingKey = 'org.worshipDay' AND siteID = {$siteId}")->fetch_row()[0];
$tok = $tokenOn($http('GET', '/settings')['body']);
$http('POST', '/settings/save', ['csrf_token' => $tok, 'settingID' => (string) $sid, 'settingKey' => 'org.worshipDay', 'settingValue' => '5']);
check('E an edit of the day of worship is refused', $stored('org.worshipDay', $siteId), '3');
$db->query("DELETE FROM tblSettings WHERE settingKey = 'org.denomination' AND siteID = {$siteId}");
$tok = $tokenOn($http('GET', '/settings')['body']);
$http('POST', '/settings/save', ['csrf_token' => $tok, 'settingKey' => 'org.denomination', 'settingValue' => 'sda']);
check('E adding the denomination through the general editor (no row yet) is refused', $stored('org.denomination', $siteId), null);
$tok = $tokenOn($http('GET', '/settings')['body']);
$http('POST', '/settings/save', ['csrf_token' => $tok, 'settingKey' => 'org.denomination', 'settingValue' => 'sda', 'settingID' => '0']);
check('E (again, with an empty row number)', $stored('org.denomination', $siteId), null);

echo "F. Words\n";
$p = $pageBody();
$mainPart = (string) strstr(explode('<footer', $p, 2)[0], 'Denomination</h1>');
check('F every form of the page itself carries the form token, and no element handler is written into it', [
    $mainPart !== '' && preg_match_all('/<form\b/', $mainPart) === substr_count($mainPart, 'name="csrf_token"'), preg_match('/\son(click|change|submit)=/i', $mainPart),
], [true, 0]);
check('F the page reports no PHP error', is_file($phpLog) === true ? trim((string) file_get_contents($phpLog)) : '', '');

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
