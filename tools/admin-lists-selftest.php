<?php
// Path: tools/admin-lists-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Self-test: the admin lists (History, its CSV export, Error log, Users, Integrations hub,
 * Admin "Jump to", Roles filter), over HTTP (#1263, A12-A18) 📋🧪
 * -----------------------------------------------------------------------------
 * REAL database and PHP's built-in web server driving the real pages from a COPY of web/.
 * Proves: the export is a POST that honours the page's filters, holds exactly what the page
 * lists (never another organisation's records, never the records with no organisation) and
 * leaves the form token usable; the History date, words and person filters work and the
 * person box lists this organisation's members only; the error log resolves one error, or a
 * ticked batch, only for the viewer's own organisation; the Integrations hub links every
 * page in the folder (both ways); Users filters by role and sign-in method; the Admin page
 * "Jump to" hides tiles; the Roles filter narrows the list but never the doors below it.
 * Then PLANTS faults in the copy and shows each is caught.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… [SELFTEST_WEB_PORT=9947] php tools/admin-lists-selftest.php
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);


const U_ADMIN = 983001;
const U_MEMBER = 983002;
const U_OTHER = 983003;
const U_PASS = 983004;
const OTHER_SITE = 7771;

$sep  = DIRECTORY_SEPARATOR;
$repo = dirname(__DIR__);
$passed = 0;
$failed = 0;
function check(string $what, bool $ok, string $saw = ''): void
{
    global $passed, $failed;
    if ($ok === true) {
        $passed++;
        echo "  ok    $what\n";

        return;
    }
    $failed++;
    echo "  FAIL  $what\n" . ($saw !== '' ? '        saw: ' . substr($saw, 0, 300) . "\n" : '');
}
function refuse(string $why): never
{
    fwrite(STDERR, "REFUSED: $why\n");
    exit(2);
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_[a-z0-9_]+$/', $dbName) !== 1) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '$dbName'). This test writes rows.");
}
$dbHost = getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1';
$dbUser = getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root';
$dbPass = getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '';
$dbPort = getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
} catch (\Throwable $e) {
    refuse("could not reach $dbName on $dbHost:$dbPort");
}
function q(mysqli $db, string $sql): void
{
    $db->query($sql);
}
function val(mysqli $db, string $sql): string
{
    $r = $db->query($sql)->fetch_row();

    return $r === null ? '' : (string) $r[0];
}

// 🏗️ A copy of web/
$child = sys_get_temp_dir() . $sep . 'admin-lists-' . bin2hex(random_bytes(6));
$state = ['proc' => null];
$siteUrlBeforeRow = $db->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'site.url' AND siteID IS NULL")->fetch_row();
$siteUrlBefore = $siteUrlBeforeRow === null ? null : (string) $siteUrlBeforeRow[0];
$cleanDb = static function () use ($db): void {
    $db->query("DELETE FROM tblActivityLogs WHERE activityType IN ('ALtest', 'ALBulk') OR userID BETWEEN 983001 AND 983099");
    $db->query("DELETE FROM tblErrors WHERE errorTitle LIKE 'AL-%'");
    $db->query('DELETE FROM tblUsers WHERE userID BETWEEN 983001 AND 983099');
    $db->query('DELETE FROM tblSites WHERE siteID = ' . OTHER_SITE);
};
register_shutdown_function(static function () use (&$state, $child, $cleanDb, $db, $siteUrlBefore): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
    }
    try {
        $cleanDb();
        $db->query("DELETE FROM tblSettings WHERE settingKey = 'site.url' AND siteID IS NULL");
        if ($siteUrlBefore !== null) {
            $stmt = $db->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'site.url', ?, '', 0)");
            $stmt->bind_param('s', $siteUrlBefore);
            $stmt->execute();
        }
    } catch (\Throwable $e) {
    }
    if (is_file($child . DIRECTORY_SEPARATOR . 'admin-lists.marker') === true) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $entry) {
            $entry->isDir() === true ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($child);
    }
});

mkdir($child, 0700, true);
file_put_contents($child . $sep . 'admin-lists.marker', 'made by tools/admin-lists-selftest.php');
$copied = 0;
$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . $sep . 'web', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($walk as $entry) {
    $relative = substr($entry->getPathname(), strlen($repo . $sep . 'web'));
    if (str_starts_with($relative, $sep . '_auth_keys') === true) {
        continue;
    }
    $to = $child . $sep . 'web' . $relative;
    if ($entry->isDir() === true) {
        @mkdir($to, 0700, true);
        continue;
    }
    copy($entry->getPathname(), $to);
    $copied++;
}
if ($copied < 100) {
    refuse("the copy of web/ holds only $copied files");
}
@mkdir($child . $sep . 'web' . $sep . '_auth_keys', 0700);
mkdir($child . $sep . 'sessions', 0700);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php',
    "<?php\nreturn " . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));
file_put_contents($child . $sep . 'router.php', <<<'ROUTER'
<?php
// Written by tools/admin-lists-selftest.php for ONE run. Test only.
declare(strict_types=1);
$root = (string) realpath(__DIR__ . '/web/public_html');
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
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
ROUTER);

$port = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9947;
$probe = @fsockopen('127.0.0.1', $port, $errNo, $errText, 0.5);
if (is_resource($probe) === true) {
    fclose($probe);
    refuse("something already answers on port $port");
}
$jar = $child . $sep . 'cookies.txt';
$env = getenv();
unset($env['PHP_CLI_SERVER_WORKERS']);
$env['PORTAL_ENV'] = 'prod';
$state['proc'] = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log',
        '-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'max_execution_time=120', '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
        '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server.log', 'a'], 2 => ['file', $child . $sep . 'server.log', 'a']],
    $pipes,
    $child,
    $env
);
if (is_resource($state['proc']) === false) {
    refuse("could not start PHP's web server");
}

/** One request; redirects are NOT followed. @return array{status:int, location:string, body:string} */
$http = static function (string $method, string $path, array $post = []) use ($port, $jar): array {
    $h = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 120,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($method === 'POST') {
        curl_setopt($h, CURLOPT_POST, true);
        curl_setopt($h, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = curl_exec($h);
    if ($raw === false) {
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($h)];
    }
    $hs = (int) curl_getinfo($h, CURLINFO_HEADER_SIZE);

    return ['status' => (int) curl_getinfo($h, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S+)\s*$/mi', substr((string) $raw, 0, $hs), $mm) === 1 ? $mm[1] : '',
        'body' => substr((string) $raw, $hs)];
};
$tokenOn = static function (string $html): string {
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $mm) === 1 || preg_match('/<meta\s+name="csrf-token"\s+content="([^"]+)"/i', $html, $mm) === 1) {
        return html_entity_decode($mm[1], ENT_QUOTES, 'UTF-8');
    }

    return '';
};
$answered = false;
for ($i = 0; $i < 80; $i++) {
    if ($http('GET', '/login')['status'] > 0) {
        $answered = true;
        break;
    }
    usleep(250000);
}
if ($answered === false) {
    refuse('the test server never answered');
}

// 👥 People and data
$cleanDb();
$password = 'Sp' . bin2hex(random_bytes(8)) . '!9x';
q($db, 'INSERT INTO tblSites (siteID, siteName, siteKey) VALUES (' . OTHER_SITE . ", 'Selftest Other Org', 'alother')");
$make = static function (int $id, string $name, int $site, int $siteAdmin, bool $withPassword) use ($db, $password): void {
    q($db, "INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES ($id, 'Selftest $name', '$name@al.invalid', 1, 0, 0, NOW())");
    q($db, "INSERT INTO tblUserSites (siteID, userID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES ($site, $id, 1, $siteAdmin, 0)");
    if ($withPassword === true) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
        $user = 'al-' . $name;
        $stmt->bind_param('iss', $id, $user, $hash);
        $stmt->execute();
    }
};
$make(U_ADMIN, 'orgadmin', 1, 1, true);
$make(U_MEMBER, 'plainmember', 1, 0, true);
$make(U_OTHER, 'othermember', OTHER_SITE, 0, true);
$make(U_PASS, 'nopassword', 1, 0, false);
$roleId = (int) val($db, 'SELECT roleID FROM tblRoles WHERE siteID = 1 ORDER BY roleID LIMIT 1');
q($db, 'INSERT INTO tblUserRoles (userID, roleID, siteID) VALUES (' . U_MEMBER . ", $roleId, 1)");

$base = 'http://127.0.0.1:' . $port;
q($db, "DELETE FROM tblSettings WHERE settingKey = 'site.url' AND siteID IS NULL");
$stmt = $db->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'site.url', ?, '', 0)");
$stmt->bind_param('s', $base);
$stmt->execute();

$signIn = static function (string $who) use ($http, $tokenOn, $jar, $password): void {
    @unlink($jar);
    $t = $tokenOn($http('GET', '/login')['body']);
    $in = $http('POST', '/login', ['csrf_token' => $t, 'username' => 'al-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("signing in as $who did not redirect (HTTP {$in['status']}): " . substr($in['body'], 0, 200));
    }
};

// Activity records: two of this organisation's, one of another's, one with no organisation at all.
$logRow = static function (?int $site, ?int $user, string $when, string $text) use ($db): void {
    $stmt = $db->prepare("INSERT INTO tblActivityLogs (siteID, userID, activityType, activityDescription, timestamp) VALUES (?, ?, 'ALtest', ?, ?)");
    $stmt->bind_param('iiss', $site, $user, $text, $when);
    $stmt->execute();
};
$logRow(1, U_MEMBER, '2026-03-10 12:00:00', 'AL-alpha-one');
$logRow(1, U_MEMBER, '2026-03-20 12:00:00', 'AL-alpha-two 50% done');
$logRow(OTHER_SITE, U_OTHER, '2026-03-10 12:00:00', 'AL-beta-secret');
$logRow(null, null, '2026-03-10 12:00:00', 'AL-null-orphan');

/** Add an error row; returns its number. */
$errRow = static function (?int $site, string $title) use ($db): int {
    $stmt = $db->prepare("INSERT INTO tblErrors (siteID, errorPlatform, errorSeverity, errorTitle) VALUES (?, 'PHP', 'Error', ?)");
    $stmt->bind_param('is', $site, $title);
    $stmt->execute();

    return (int) $db->insert_id;
};
$isResolved = static fn (int $id): string => val($GLOBALS['db'], "SELECT isResolved FROM tblErrors WHERE errorID = $id");
/** The hidden fields of the page's export form, as a browser would send them. */
$exportFields = static function (string $html): array {
    if (preg_match('#<form[^>]*data-activity-export.*?</form>#s', $html, $f) !== 1) {
        return [];
    }
    preg_match_all('#<input type="hidden" name="([^"]*)" value="([^"]*)">#', $f[0], $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $one) {
        $out[$one[1]] = html_entity_decode($one[2], ENT_QUOTES, 'UTF-8');
    }

    return $out;
};

// ── History and its export ───────────────────────────────────────────────────
$historyScenario = static function () use ($http, $signIn, $exportFields, $tokenOn, $errRow, $isResolved): array {
    $signIn('orgadmin');
    $out  = [];
    $page = $http('GET', '/admin/activity?type=ALtest');
    $out['page: own records only'] = [str_contains($page['body'], 'AL-alpha-one'), str_contains($page['body'], 'AL-beta-secret'), str_contains($page['body'], 'AL-null-orphan')];
    $out['page: no old token-in-address link'] = str_contains($page['body'], 'export?csrf_token') === false;
    $all = $http('GET', '/admin/activity');
    $get = $http('POST', '/admin/activity/export', $exportFields($all['body']));
    $out['export: what the page lists, nothing of others'] = [str_contains($get['body'], 'AL-alpha-one'), str_contains($get['body'], 'AL-beta-secret'), str_contains($get['body'], 'AL-null-orphan')];
    $words = $exportFields($http('GET', '/admin/activity?type=ALtest&q=alpha-two')['body']);
    $r = $http('POST', '/admin/activity/export', $words);
    $out['export: the words filter is honoured'] = [str_contains($r['body'], 'AL-alpha-two'), str_contains($r['body'], 'AL-alpha-one')];
    $dates = $exportFields($http('GET', '/admin/activity?type=ALtest&from=2026-03-15')['body']);
    $r = $http('POST', '/admin/activity/export', $dates);
    $out['export: the date filter is honoured'] = [str_contains($r['body'], 'AL-alpha-two'), str_contains($r['body'], 'AL-alpha-one')];
    // The export checks the token without spending it: the same token still works for a write on another page.
    $t = $tokenOn($http('GET', '/admin/activity')['body']);
    $http('POST', '/admin/activity/export', ['csrf_token' => $t]);
    $spare = $errRow(1, 'AL-spare-' . bin2hex(random_bytes(3)));
    $http('POST', '/admin/errors', ['csrf_token' => $t, 'action' => 'resolve_many', 'error_ids' => [(string) $spare]]);
    $out['export: leaves the token usable'] = $isResolved($spare);
    $g = $http('GET', '/admin/activity/export');
    $out['export: an address (GET) gives no file'] = [$g['status'], str_contains($g['body'], 'AL-alpha-one')];
    $bad = $http('POST', '/admin/activity/export', ['csrf_token' => 'wrong'] + $words);
    $out['export: a wrong token gives no file'] = [$bad['status'], str_contains($bad['body'], 'AL-alpha-one')];
    // Filters
    $r = $http('GET', '/admin/activity?type=ALtest&from=2026-03-15');
    $out['dates: from'] = [str_contains($r['body'], 'AL-alpha-two'), str_contains($r['body'], 'AL-alpha-one')];
    $r = $http('GET', '/admin/activity?type=ALtest&to=2026-03-12');
    $out['dates: to is included'] = [str_contains($r['body'], 'AL-alpha-one'), str_contains($r['body'], 'AL-alpha-two')];
    $r = $http('GET', '/admin/activity?type=ALtest&q=' . rawurlencode('50%'));
    $out['words: a percent sign is a letter'] = [str_contains($r['body'], 'AL-alpha-two'), str_contains($r['body'], 'AL-alpha-one')];
    $r = $http('GET', '/admin/activity?type=ALtest&from=2026-02-31&user[]=1&q[]=x');
    $out['bad values: a day that is not real and arrays are no filter, no error'] = [$r['status'], str_contains($r['body'], 'AL-alpha-one')];
    $out['person box: this organisation\'s members only'] = [str_contains($page['body'], 'Selftest plainmember'), str_contains($page['body'], 'Selftest othermember')];

    return $out;
};
$historyWant = [
    'page: own records only' => [true, false, false], 'page: no old token-in-address link' => true,
    'export: what the page lists, nothing of others' => [true, false, false],
    'export: the words filter is honoured' => [true, false], 'export: the date filter is honoured' => [true, false],
    'export: leaves the token usable' => '1', 'export: an address (GET) gives no file' => [302, false],
    'export: a wrong token gives no file' => [302, false],
    'dates: from' => [true, false], 'dates: to is included' => [true, false], 'words: a percent sign is a letter' => [true, false],
    'bad values: a day that is not real and arrays are no filter, no error' => [200, true],
    'person box: this organisation\'s members only' => [true, false],
];
echo "== History and its export ==\n";
$got = $historyScenario();
foreach ($historyWant as $k => $want) {
    check($k, ($got[$k] ?? null) === $want, json_encode($got[$k] ?? null));
}

// The cut: more than 5,000 rows are cut, and the file says so.
q($db, "INSERT INTO tblActivityLogs (siteID, activityType, activityDescription, timestamp) VALUES "
    . implode(',', array_fill(0, 5, "(1, 'ALBulk', 'bulk row', '2026-01-01 00:00:00')")));
for ($i = 0; $i < 10; $i++) {
    q($db, "INSERT INTO tblActivityLogs (siteID, activityType, activityDescription, timestamp) SELECT siteID, activityType, activityDescription, timestamp FROM tblActivityLogs WHERE activityType = 'ALBulk'");
}
$bulk = (int) val($db, "SELECT COUNT(*) FROM tblActivityLogs WHERE activityType = 'ALBulk'");
$signIn('orgadmin');
$bp = $http('GET', '/admin/activity?type=ALBulk');
$r = $http('POST', '/admin/activity/export', $exportFields($bp['body']));
$lines = substr_count($r['body'], "\n");
check('a cut export holds exactly 5,000 records and a last row saying it was cut', $bulk > 5000 && substr_count($r['body'], 'bulk row') === 5000 && str_contains($r['body'], 'This file was cut at 5,000 rows'), "bulk=$bulk lines=$lines");
check('the page says the file holds at most 5,000 rows', str_contains($bp['body'], 'at most 5,000 rows'));
q($db, "DELETE FROM tblActivityLogs WHERE activityType = 'ALBulk'");

// ── Error log ────────────────────────────────────────────────────────────────
$errorsScenario = static function () use ($http, $signIn, $tokenOn, $errRow, $isResolved, $db): array {
    $signIn('orgadmin');
    $tag  = bin2hex(random_bytes(3));
    $own1 = $errRow(1, "AL-own1-$tag");
    $own2 = $errRow(1, "AL-own2-$tag");
    $own3 = $errRow(1, "AL-own3-$tag");
    $own4 = $errRow(1, "AL-own4-$tag");
    $oth  = $errRow(OTHER_SITE, "AL-other-$tag");
    $post = static function (array $f) use ($http, $tokenOn): array {
        return $http('POST', '/admin/errors', $f + ['csrf_token' => $tokenOn($http('GET', '/admin/errors')['body'])]);
    };
    $out = [];
    $post(['action' => 'resolve', 'error_id' => (string) $oth]);
    $out['one: another organisation\'s error is not resolved'] = $isResolved($oth);
    $post(['action' => 'resolve', 'error_id' => (string) $own1]);
    $out['one: its own error is resolved, and by whom'] = [$isResolved($own1), val($db, "SELECT resolvedByID FROM tblErrors WHERE errorID = $own1")];
    $r = $post(['action' => 'resolve_many', 'error_ids' => [(string) $own2, (string) $own3, (string) $oth]]);
    $out['ticked: its own are resolved, the other organisation\'s is not'] = [$isResolved($own2), $isResolved($own3), $isResolved($oth)];
    $after = $http('GET', '/admin/errors');
    $out['ticked: the result is said once on the next page'] = str_contains($after['body'], '2 errors marked resolved.');
    q($db, "UPDATE tblErrors SET isResolved = 1 WHERE errorID = $oth");
    $post(['action' => 'unresolve', 'error_id' => (string) $oth]);
    $out['one: another organisation\'s error is not re-opened'] = $isResolved($oth);
    $page = $http('GET', '/admin/errors');
    $out['page: lists its own open error with a tick box, not the other\'s'] = [
        str_contains($page['body'], "AL-own4-$tag"), str_contains($page['body'], 'name="error_ids[]" form="errors-bulk" value="' . $own4 . '"'), str_contains($page['body'], "AL-other-$tag"),
    ];
    $out['dates: a range with nothing in it lists nothing'] = [str_contains($http('GET', '/admin/errors?from=2099-01-01')['body'], "AL-own4-$tag"), str_contains($http('GET', '/admin/errors?to=2000-01-01')['body'], "AL-own4-$tag")];
    $out['dates: today is inside a range that includes it'] = str_contains($http('GET', '/admin/errors?from=2020-01-01&to=2099-12-31')['body'], "AL-own4-$tag");
    $r = $http('GET', '/admin/errors?platform[]=x&resolved[]=1&from[]=1');
    $out['bad values: arrays are no filter, no error'] = [$r['status'], str_contains($r['body'], "AL-own4-$tag")];

    return $out;
};
$errorsWant = [
    'one: another organisation\'s error is not resolved' => '0', 'one: its own error is resolved, and by whom' => ['1', (string) U_ADMIN],
    'ticked: its own are resolved, the other organisation\'s is not' => ['1', '1', '0'],
    'ticked: the result is said once on the next page' => true, 'one: another organisation\'s error is not re-opened' => '1',
    'page: lists its own open error with a tick box, not the other\'s' => [true, true, false],
    'dates: a range with nothing in it lists nothing' => [false, false], 'dates: today is inside a range that includes it' => true,
    'bad values: arrays are no filter, no error' => [200, true],
];
echo "== Error log ==\n";
$got = $errorsScenario();
foreach ($errorsWant as $k => $want) {
    check($k, ($got[$k] ?? null) === $want, json_encode($got[$k] ?? null));
}
$resolveLog = (int) val($db, "SELECT COUNT(*) FROM tblActivityLogs WHERE activityType = 'ErrorResolved' AND userID = " . U_ADMIN);
check('resolving is logged with numbers only', $resolveLog >= 2 && (int) val($db, "SELECT COUNT(*) FROM tblActivityLogs WHERE activityType = 'ErrorResolved' AND activityDescription REGEXP 'AL-'") === 0);

// ── Integrations hub (A16), both ways ───────────────────────────────────────
echo "== Integrations hub ==\n";
$dir  = $repo . $sep . 'web' . $sep . '_apps' . $sep . 'admin' . $sep . 'integrations';
$pagesOnDisk = [];
foreach (glob($dir . $sep . '*', GLOB_ONLYDIR) ?: [] as $d) {
    $n = basename($d);
    if (is_file($d . $sep . 'index.php') === true) {
        $pagesOnDisk[] = 'admin/integrations/' . $n;
    }
}
foreach (['sso-guide/microsoft', 'sso-guide/google', 'api-keys', 'email', 'email-templates'] as $extra) {
    $pagesOnDisk[] = 'admin/integrations/' . $extra;
}
$hubSrc = (string) file_get_contents($dir . $sep . 'index.php');
preg_match_all("#'(admin/integrations/[a-z0-9/\-]+)'#", $hubSrc, $m);
$linked  = array_values(array_unique($m[1]));
$schema  = (string) file_get_contents($repo . $sep . 'web' . $sep . '_sql' . $sep . 'full_schema.sql');
$missing = array_values(array_diff($pagesOnDisk, $linked));
check('every page in the Integrations folder is linked from the hub', $missing === [], implode(', ', $missing));
$dead = [];
foreach ($linked as $address) {
    if (str_contains($schema, "'" . $address . "'") === false) {
        $dead[] = $address;
    }
}
check('every address the hub names is a real route', $dead === [], implode(', ', $dead));
check('the pages-on-disk list is the size the folder says (guards the test itself)', count($pagesOnDisk) >= 20, (string) count($pagesOnDisk));
$rendered = $http('GET', '/admin/integrations');
check('the hub draws the links', $rendered['status'] === 200 && str_contains($rendered['body'], 'data-integration-hub') && str_contains($rendered['body'], '/admin/integrations/zoom'), (string) $rendered['status']);

// ── Users (A15), Admin "Jump to" (A17), Roles filter (A18) ───────────────────
echo "== Users, Admin and Roles ==\n";
$u = $http('GET', '/admin/users?role=' . $roleId);
check('users: filtered by a role, only its holders', str_contains($u['body'], 'Selftest plainmember') && str_contains($u['body'], 'Selftest nopassword') === false);
$u = $http('GET', '/admin/users?method=no_password');
check('users: filtered by "no password"', str_contains($u['body'], 'Selftest nopassword') && str_contains($u['body'], 'Selftest plainmember') === false);
$u = $http('GET', '/admin/users?method=password');
check('users: filtered by "has a password"', str_contains($u['body'], 'Selftest plainmember') && str_contains($u['body'], 'Selftest nopassword') === false);
$u = $http('GET', '/admin/users?q[]=1&role[]=1&method[]=x&status[]=1');
check('users: arrays in the address are no filter, no error', $u['status'] === 200 && str_contains($u['body'], 'Selftest plainmember'), (string) $u['status']);
check('users: each row links to that person\'s activity', str_contains($u['body'], 'data-user-activity-link') && str_contains($u['body'], 'admin/activity?user=' . U_MEMBER));
$ad = $http('GET', '/admin?find=roles');
check('admin: "find" hides the tiles that do not match and keeps the one that does',
    $ad['status'] === 200 && preg_match('/data-admin-tile="roles">/', $ad['body']) === 1 && preg_match('/data-admin-tile="users" hidden>/', $ad['body']) === 1, (string) $ad['status']);
check('admin: with nothing typed no tile is hidden', preg_match('/data-admin-tile="[^"]*" hidden>/', $http('GET', '/admin')['body']) !== 1);
check('admin: an array is no filter', $http('GET', '/admin?find[]=x')['status'] === 200);
$all   = $http('GET', '/admin/roles');
$narrow = $http('GET', '/admin/roles?q=zzzznomatch');
check('roles: a word that matches nothing says so', str_contains($narrow['body'], 'No role matches'));
check('roles: narrowing the list never narrows the doors below it (same tick-boxes)', substr_count($narrow['body'], 'name="roleKeys[]"') === substr_count($all['body'], 'name="roleKeys[]"') && substr_count($all['body'], 'name="roleKeys[]"') > 0);
check('roles: each role says which doors it opens', str_contains($all['body'], 'data-role-opens'));
check('roles: an array is no filter', $http('GET', '/admin/roles?q[]=x')['status'] === 200);

// ── Plants: each fault goes in, the matching check goes red, and the file comes back byte for byte ──
echo "== Plants ==\n";
$copyOf = static fn (string $rel): string => $child . $sep . 'web' . $sep . str_replace('/', $sep, $rel);
$plant = static function (string $rel, string $from, string $to, callable $scenario, callable $isRed) use ($copyOf, $repo, $sep): bool {
    $path = $copyOf($rel);
    $orig = (string) file_get_contents($path);
    if (substr_count($orig, $from) !== 1) {
        return false;
    }
    file_put_contents($path, str_replace($from, $to, $orig));
    try {
        $red = $isRed($scenario());
    } finally {
        file_put_contents($path, $orig);
    }

    return $red === true && (string) file_get_contents($path) === (string) file_get_contents($repo . $sep . 'web' . $sep . str_replace('/', $sep, $rel));
};
check('PLANT export ignores the filters -> the filter checks go red',
    $plant('_apps/admin/activity/export.php', 'activityFilters($_POST)', 'activityFilters([])', $historyScenario,
        static fn (array $g): bool => ($g['export: the words filter is honoured'] ?? null) !== [true, false]));
check('PLANT export spends the token -> "leaves the token usable" goes red',
    $plant('_apps/admin/activity/export.php', 'Auth::verifyCsrfWithoutSpending($postedToken)', 'Auth::verifyCsrf($postedToken)', $historyScenario,
        static fn (array $g): bool => ($g['export: leaves the token usable'] ?? null) !== '1'));
check('PLANT history lists every organisation -> own-records-only goes red',
    $plant('_apps/admin/_list-rules.php', "if (\$isUmbrella === false) {\n            \$conditions[] = 'a.siteID = ?';", "if (false) {\n            \$conditions[] = 'a.siteID = ?';", $historyScenario,
        static fn (array $g): bool => ($g['page: own records only'] ?? null) !== [true, false, false]));
check('PLANT bulk and single resolve without the organisation clause -> another organisation\'s error is resolved',
    $plant('_apps/admin/_list-rules.php', "if (\$orgSql !== '') {\n            \$sql   .= ' AND ' . \$orgSql;", "if (false) {\n            \$sql   .= ' AND ' . \$orgSql;", $errorsScenario,
        static fn (array $g): bool => ($g['one: another organisation\'s error is not resolved'] ?? null) !== '0' && ($g['ticked: its own are resolved, the other organisation\'s is not'] ?? null) !== ['1', '1', '0']));
check('PLANT the person box unscoped -> another organisation\'s member is offered',
    $plant('_apps/admin/_list-rules.php', 'WHERE us.siteID = ? AND us.isActive = 1', 'WHERE ? > 0 AND us.isActive = 1', $historyScenario,
        static fn (array $g): bool => ($g['person box: this organisation\'s members only'] ?? null) !== [true, false]));

$errors = is_file($child . $sep . 'php-errors.log') === true ? (string) file_get_contents($child . $sep . 'php-errors.log') : '';
check('PHP logged no error or warning for these pages', preg_match('/PHP (Warning|Fatal|Notice|Deprecated)[^\n]*(admin\/(activity|errors|users|roles|integrations|index)|_list-rules)/', $errors) !== 1, substr($errors, 0, 400));

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
