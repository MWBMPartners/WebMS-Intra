<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/denominations-offers-selftest.php
 *
 * The places that LISTEN to the denomination choice (D-294, D-295, package A-2),
 * over real HTTP on a real database:
 *   - Attendance, Manage Types: the offer to add the missing Sabbath School
 *     classes (preview first, adds only what is missing, once, never renames or
 *     switches on, only for an organisation that chose it).
 *   - Service plans, New: the starting day and words follow the organisation's
 *     own day of worship; with none chosen the page is exactly what it was.
 *   - Small groups, New group: a denomination's template is a link that fills
 *     two boxes of the new form and writes nothing.
 *
 * WHY: an organisation that has chosen nothing must see no difference; another
 * organisation must never be touched; and an offer must add, never change.
 *
 * WHAT IT CANNOT DO: one worker, so two administrators pressing the button at
 * the very same moment are not tested (the lock inside the one implementation,
 * AttendanceClasses::addDefaults(), is the guard, and its own test covers it).
 *
 * Usage: SELFTEST_DB_NAME=selftest_denoffers SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/denominations-offers-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9202). Refuses rather than skipping.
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
$child = sys_get_temp_dir() . $sep . 'denoffers-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/denominations-offers-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/denominations-offers-selftest.php for ONE run. Test only.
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

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9202;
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

$setIndustry = static function (?string $value) use ($db): void {
    $db->query("DELETE FROM tblSettings WHERE settingKey = 'portal.industry' AND siteID IS NULL");
    if ($value !== null) {
        $stmt = $db->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'portal.industry', ?, '', 0)");
        $stmt->bind_param('s', $value);
        $stmt->execute();
        $stmt->close();
    }
};

register_shutdown_function(static function () use ($db, $people, $tag, $siteId, $otherSite, $setIndustry, $industryWas, $idsOf, $attIdsAtStart): void {
    $setIndustry($industryWas);
    $db->query("DELETE FROM tblSettings WHERE settingKey IN ('org.denomination','org.worshipDay') AND siteID IN ({$siteId}, {$otherSite})");
    $db->query("DELETE i FROM tblServicePlanItem i JOIN tblServicePlan p ON p.planID = i.planID WHERE p.title LIKE '%{$tag}%'");
    $db->query("DELETE FROM tblServicePlan WHERE title LIKE '%{$tag}%'");
    $db->query("DELETE FROM tblSmallGroups WHERE groupName LIKE '%{$tag}%'");
    $new = array_diff($idsOf('tblAttendanceServiceTypes', 'serviceTypeID'), $attIdsAtStart);
    if (count($new) > 0) {
        $in = implode(',', $new);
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
// This run starts from "no Sabbath School at all" on a fresh schema; if some are there, they are left alone and counted.
$signInAs($admin);

// Two apps ship switched off and the router refuses every address of an app that is off: without
// this every check on them would pass or fail for that reason. Put back at the end.
$appKeys = ['service_plans.enabled', 'small-groups.enabled'];
$appWas  = [];
foreach ($appKeys as $k) {
    $row = $db->query("SELECT settingValue FROM tblSettings WHERE settingKey = '{$k}' AND siteID IS NULL")->fetch_assoc();
    $appWas[$k] = $row === null ? null : (string) $row['settingValue'];
    $db->query("UPDATE tblSettings SET settingValue = '1' WHERE settingKey = '{$k}' AND siteID IS NULL");
}
register_shutdown_function(static function () use ($db, $appWas): void {
    foreach ($appWas as $k => $v) {
        if ($v !== null) {
            $db->query("UPDATE tblSettings SET settingValue = '" . $db->real_escape_string($v) . "' WHERE settingKey = '{$k}' AND siteID IS NULL");
        }
    }
});

$setRow = static function (string $key, ?string $value, int $site) use ($db): void {
    $stmt = $db->prepare('DELETE FROM tblSettings WHERE settingKey = ? AND siteID = ?');
    $stmt->bind_param('si', $key, $site);
    $stmt->execute();
    $stmt->close();
    if ($value !== null) {
        $stmt = $db->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (?, ?, ?, '', 0)");
        $stmt->bind_param('iss', $site, $key, $value);
        $stmt->execute();
        $stmt->close();
    }
};
$attTotal  = static fn(int $site): int => (int) $db->query("SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$site}")->fetch_row()[0];
$manage    = static fn(): string => $http('GET', '/attendance/manage')['body'];
$press     = static function (array $fields = ['action' => 'add-classes'], bool $withToken = true) use ($http, $tokenOn): array {
    $t = $tokenOn($http('GET', '/attendance/manage')['body']);
    if ($t === '') {
        refuse('no form token on the Manage Types page (status ' . $GLOBALS['http']('GET', '/attendance/manage')['status'] . ')');
    }
    return $http('POST', '/attendance/manage/save', $withToken === true ? $fields + ['csrf_token' => $t] : $fields);
};
$sabbathTypes = static fn(): int => (int) $db->query("SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND (typeSlug = 'sabbath-school' OR typeSlug LIKE 'ss-%')")->fetch_row()[0];

echo "G. Attendance, Manage Types: the offer to add the missing Sabbath School classes\n";
$setRow('org.denomination', null, $siteId);
check('G no choice made: the page offers nothing', str_contains($manage(), 'data-class-offer'), false);
$before = $counts();
$r = $press();
check('G ...and a posted "add classes" is refused, nothing added', [$r['status'], $changedTables($before, $counts())], [302, []]);
foreach (['catholic', 'other'] as $word) {
    $setRow('org.denomination', $word, $siteId);
    check("G {$word}: no offer on the page", str_contains($manage(), 'data-class-offer'), false);
    $before = $counts();
    $press();
    check("G {$word}: a posted add is refused, nothing changed", array_values(array_diff($changedTables($before, $counts()), ['tblActivityLogs'])), []);
}
$setRow('org.denomination', 'sda', $siteId);
$setIndustry('school');
check('G Adventist word stored but the organisation is not a church: no offer', str_contains($manage(), 'data-class-offer'), false);
$before = $counts();
$press();
check('G ...and a posted add is refused', array_values(array_diff($changedTables($before, $counts()), ['tblActivityLogs'])), []);
$setIndustry(null);

$otherBefore = $attTotal($otherSite);
$sabbathBefore = $sabbathTypes();
$before = $counts();
$p = $manage();
check('G Adventist: the offer is shown, and lists what will be added', [str_contains($p, 'data-class-offer'), str_contains($p, 'Will be added:'), str_contains($p, 'Already there:')], [$sabbathBefore < 11, true, true]);
check('G looking at the page (the preview) wrote nothing', array_values(array_diff($changedTables($before, $counts()), ['tblActivityLogs'])), []);
$r = $press(['action' => 'add-classes'], false);
check('G a post without the form token adds nothing', $sabbathTypes(), $sabbathBefore);
$r = $press();
check('G pressing the button answers with a redirect', $r['status'], 302);
check('G the Sabbath School type and its ten classes now exist', $sabbathTypes(), 11);
check('G another organisation got nothing', $attTotal($otherSite), $otherBefore);
check('G the offer is gone once nothing is missing', str_contains($manage(), 'data-class-offer'), false);
$total = $attTotal($siteId);
$press();
check('G a second press adds nothing', $attTotal($siteId), $total);

// Delete one class, rename one, switch one off: only the deleted one comes back.
$parent = (int) $db->query("SELECT serviceTypeID FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeSlug = 'sabbath-school' AND parentID IS NULL LIMIT 1")->fetch_row()[0];
$kids = [];
$res = $db->query("SELECT serviceTypeID, typeSlug FROM tblAttendanceServiceTypes WHERE parentID = {$parent} ORDER BY serviceTypeID");
while ($row = $res->fetch_assoc()) { $kids[] = $row; }
[$gone, $renamed, $off] = [$kids[0], $kids[1], $kids[2]];
$db->query("DELETE FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$gone['serviceTypeID']}");
$db->query("UPDATE tblAttendanceServiceTypes SET typeName = 'Alive in Jesus {$tag}' WHERE serviceTypeID = {$renamed['serviceTypeID']}");
$db->query("UPDATE tblAttendanceServiceTypes SET isActive = 0 WHERE serviceTypeID = {$off['serviceTypeID']}");
$p = $manage();
check('G one missing class: the offer lists just that one as to be added', [str_contains($p, 'data-class-offer'), $sabbathTypes() === 10], [true, true]);
$press();
check('G only the deleted class came back', [
    $sabbathTypes(),
    (string) $db->query("SELECT typeName FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$renamed['serviceTypeID']}")->fetch_row()[0],
    (int) $db->query("SELECT isActive FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$off['serviceTypeID']}")->fetch_row()[0],
], [11, 'Alive in Jesus ' . $tag, 0]);
$state['jar'] = $member['jar'];
$signInAs($member);
check('G an ordinary member is refused the page and the add', [$http('GET', '/attendance/manage')['status'], $http('POST', '/attendance/manage/save', ['action' => 'add-classes'])['status']], [403, 403]);
$signInAs($admin);

echo "H. Service plans, New: day and words follow the organisation's own day of worship\n";
$setRow('org.denomination', null, $siteId);
$setRow('org.worshipDay', null, $siteId);
$page = static fn(): string => $http('GET', '/service-plans/new')['body'];
$p = $page();
$nextSat = date('Y-m-d', strtotime('next Saturday'));
check('H nothing chosen: exactly the old page (Saturday, Sabbath words)', [
    str_contains($p, 'value="' . $nextSat . '"'), str_contains($p, 'Standard Sabbath service (9 sections)'), str_contains($p, 'e.g. Sabbath Service'),
], [true, true, true]);
check('H the template keeps its stored value', str_contains($p, 'value="sabbath-service" selected'), true);
$setRow('org.worshipDay', '7', $siteId);
$p = $page();
check('H Sunday chosen: next Sunday, plain words, no Sabbath wording in the form', [
    str_contains($p, 'value="' . date('Y-m-d', strtotime('next Sunday')) . '"'), str_contains($p, 'Standard service (9 sections)'),
    str_contains($p, 'e.g. Sunday service'), str_contains($p, 'Sabbath Service'), str_contains($p, 'Standard Sabbath'),
], [true, true, true, false, false]);
$setRow('org.worshipDay', '6', $siteId);
$p = $page();
check('H Saturday chosen on purpose: next Saturday and plain words', [str_contains($p, 'value="' . $nextSat . '"'), str_contains($p, 'Standard service (9 sections)')], [true, true]);
$setRow('org.worshipDay', '9', $siteId);
check('H a stored day that is not 1 to 7 reads as none chosen', str_contains($page(), 'Standard Sabbath service (9 sections)'), true);
$setRow('org.worshipDay', null, $otherSite);
$setRow('org.worshipDay', '7', $otherSite);
$setRow('org.worshipDay', null, $siteId);
check('H another organisation\'s day does not reach this one', str_contains($page(), 'Standard Sabbath service (9 sections)'), true);
$setRow('org.worshipDay', '7', $siteId);
$t = $tokenOn($page());
$title = 'Plan ' . $tag;
$r = $http('POST', '/service-plans/new', ['csrf_token' => $t, 'title' => $title, 'serviceDate' => '2030-01-06', 'template' => 'sabbath-service']);
$planId = (int) ($db->query("SELECT planID FROM tblServicePlan WHERE title = '{$title}'")->fetch_row()[0] ?? 0);
check('H saving a plan with the standard template still seeds its nine sections', [$r['status'], (int) $db->query("SELECT COUNT(*) FROM tblServicePlanItem WHERE planID = {$planId}")->fetch_row()[0]], [302, 9]);
$setRow('org.worshipDay', null, $siteId);

echo "I. Small groups, New group: the denomination's template is a link that fills two boxes\n";
$groupsBefore = (int) $db->query('SELECT COUNT(*) FROM tblSmallGroups')->fetch_row()[0];
$setRow('org.denomination', null, $siteId);
$n = static fn(): string => $http('GET', '/small-groups/manage')['body'];
check('I nothing chosen: no template link, and ?template=1 fills nothing', [
    str_contains($n(), 'data-group-template-offer'),
    str_contains($http('GET', '/small-groups/manage?template=1')['body'], 'list="groupTypeOptions" value="sabbath-school"'),
], [false, false]);
$setRow('org.denomination', 'sda', $siteId);
$p = $n();
check('I Adventist: the link is offered and nothing is filled in until it is pressed', [
    str_contains($p, 'data-group-template-offer'), str_contains($p, 'Start from the Sabbath School class template'),
    str_contains($p, 'id="groupType" class="form-control" maxlength="50" list="groupTypeOptions" value="small-group"'), str_contains($p, 'A Sabbath School class.'),
], [true, true, true, false]);
$p = $http('GET', '/small-groups/manage?template=1')['body'];
check('I pressed: type and description are filled, and the link is gone', [
    str_contains($p, 'list="groupTypeOptions" value="sabbath-school"'), str_contains($p, 'A Sabbath School class. Add the age group'), str_contains($p, 'data-group-template-offer'),
], [true, true, false]);
check('I opening the template wrote no group', (int) $db->query('SELECT COUNT(*) FROM tblSmallGroups')->fetch_row()[0], $groupsBefore);
$setRow('org.denomination', 'catholic', $siteId);
check('I Catholic gets its own template', str_contains($n(), 'sacramental preparation group template'), true);
$setRow('org.denomination', 'other', $siteId);
check('I "Another church" has none', str_contains($n(), 'data-group-template-offer'), false);
$setRow('org.denomination', 'sda', $siteId);
$setIndustry('school');
check('I not a church: no link, no fill', [str_contains($n(), 'data-group-template-offer'), str_contains($http('GET', '/small-groups/manage?template=1')['body'], 'list="groupTypeOptions" value="sabbath-school"')], [false, false]);
$setIndustry(null);
$gname = 'Group ' . $tag;
$db->query("INSERT INTO tblSmallGroups (siteID, groupName, groupSlug, groupType, description) VALUES ({$siteId}, '{$gname}', 'g-{$tag}', 'bible-study', 'my own words')");
$gid = (int) $db->insert_id;
$p = $http('GET', '/small-groups/manage?id=' . $gid . '&template=1')['body'];
check('I editing an existing group: no link, and its own words are never replaced', [
    str_contains($p, 'data-group-template-offer'), str_contains($p, 'my own words'), str_contains($p, 'value="bible-study"'),
], [false, true, true]);
$setRow('org.denomination', null, $siteId);

echo "J. Nothing leaks\n";
check('J no installation-wide denomination or worship-day row was written', $installationRows(), 0);
check('J the page run reported no PHP error', is_file($phpLog) === true ? trim((string) file_get_contents($phpLog)) : '', '');

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
