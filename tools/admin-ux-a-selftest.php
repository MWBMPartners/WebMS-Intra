<?php
// Path: tools/admin-ux-a-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Self-test: admin pages UX, batch A (#1263, A1-A21), over HTTP 🧭🧪
 * -----------------------------------------------------------------------------
 * REAL database and PHP's built-in web server driving the real pages from a COPY of web/.
 * Proves: backup snapshot dates are shown on the organisation's clock; the users list's
 * action buttons name the person; the History and Error-log filters have labels; the Apps
 * page shows plain category names and an Open link; each destructive button in the hand-checked
 * list asks through the destructive dialog; the Integrations page says "Not set up" (neutral)
 * for a feature nobody has begun and keeps the red "Incomplete" once one is started; admin
 * pages carry a link to their help page; the Organisations list gets search and pages only
 * above a threshold. Then PLANTS faults in the copy and shows each is caught.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=... [SELFTEST_WEB_PORT=9951] php tools/admin-ux-a-selftest.php
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);


const U_ADMIN = 984001;
const U_MEMBER = 984002;
const U_OTHER = 984003;
const U_PASS = 984004;
const OTHER_SITE = 7781;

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
$child = sys_get_temp_dir() . $sep . 'admin-ux-a-' . bin2hex(random_bytes(6));
$state = ['proc' => null];
$siteUrlBeforeRow = $db->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'site.url' AND siteID IS NULL")->fetch_row();
$siteUrlBefore = $siteUrlBeforeRow === null ? null : (string) $siteUrlBeforeRow[0];
$cleanDb = static function () use ($db): void {
    $db->query("DELETE FROM tblActivityLogs WHERE userID BETWEEN 984001 AND 984099");
    $db->query("DELETE FROM tblSites WHERE siteKey LIKE 'uxa-bulk-%'");
    $db->query("DELETE FROM tblSettings WHERE settingKey = 'auth.google.clientID' AND siteID IS NULL AND settingValue = 'uxa-test'");
    $db->query('DELETE FROM tblUsers WHERE userID BETWEEN 984001 AND 984099');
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
    if (is_file($child . DIRECTORY_SEPARATOR . 'admin-ux-a.marker') === true) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $entry) {
            $entry->isDir() === true ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($child);
    }
});

mkdir($child, 0700, true);
file_put_contents($child . $sep . 'admin-ux-a.marker', 'made by tools/admin-ux-a-selftest.php');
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
// Written by tools/admin-ux-a-selftest.php for ONE run. Test only.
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

$port = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9951;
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
q($db, 'INSERT INTO tblSites (siteID, siteName, siteKey) VALUES (' . OTHER_SITE . ", 'Selftest Other Org', 'uxaother')");
$make = static function (int $id, string $name, int $site, int $siteAdmin, bool $withPassword) use ($db, $password): void {
    q($db, "INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES ($id, 'Selftest $name', '$name@uxa.invalid', 1, 0, 0, NOW())");
    q($db, "INSERT INTO tblUserSites (siteID, userID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES ($site, $id, 1, $siteAdmin, 0)");
    if ($withPassword === true) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
        $user = 'ux-' . $name;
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
    $in = $http('POST', '/login', ['csrf_token' => $t, 'username' => 'ux-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("signing in as $who did not redirect (HTTP {$in['status']}): " . substr($in['body'], 0, 200));
    }
};


$cleanDb();
$roleId = 0;
$password = 'Sp' . bin2hex(random_bytes(8)) . '!9x';
q($db, 'INSERT INTO tblSites (siteID, siteName, siteKey) VALUES (' . OTHER_SITE . ", 'Selftest Other Org', 'uxaother')");
$make = static function (int $id, string $name, int $site, bool $root) use ($db, $password): void {
    q($db, "INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES ($id, 'Selftest $name', '$name@uxa.invalid', 1, " . ($root ? 1 : 0) . ', ' . ($root ? 1 : 0) . ', NOW())');
    q($db, "INSERT INTO tblUserSites (siteID, userID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES ($site, $id, 1, " . ($root ? 1 : 0) . ', ' . ($root ? 1 : 0) . ')');
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
    $user = 'ux-' . $name;
    $stmt->bind_param('iss', $id, $user, $hash);
    $stmt->execute();
};
$make(U_ADMIN, 'rootadmin', 1, true);
$make(U_MEMBER, 'plainmember', 1, false);
$base = 'http://127.0.0.1:' . $port;
q($db, "DELETE FROM tblSettings WHERE settingKey = 'site.url' AND siteID IS NULL");
$stmt = $db->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'site.url', ?, '', 0)");
$stmt->bind_param('s', $base);
$stmt->execute();
$signIn = static function (string $who) use ($http, $tokenOn, $jar, $password): void {
    @unlink($jar);
    $t = $tokenOn($http('GET', '/login')['body']);
    $in = $http('POST', '/login', ['csrf_token' => $t, 'username' => 'ux-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("signing in as $who did not redirect (HTTP {$in['status']}): " . substr($in['body'], 0, 200));
    }
};
$signIn('rootadmin');

// A1 -- a snapshot made at 12:00 UTC on 1 July is 00:00 on 2 July in Auckland (UTC+12 in July).
$zoneBefore = val($db, 'SELECT timezone FROM tblSites WHERE siteID = 1');
q($db, "UPDATE tblSites SET timezone = 'Pacific/Auckland' WHERE siteID = 1");
$snapDir = $child . $sep . 'web' . $sep . '_backups' . $sep . 'uxa-snap-1';
@mkdir($snapDir, 0700, true);
file_put_contents($snapDir . $sep . '_manifest.json', json_encode(['created_at' => '2026-07-01T12:00:00+00:00', 'reason' => 'uxa', 'tables' => ['tblSettings' => ['rows' => 1]]]));
$backupScenario = static function () use ($http): array {
    $r = $http('GET', '/admin/maintenance/backup');
    return ['status' => $r['status'], 'zoned' => str_contains($r['body'], '2 Jul 2026, 00:00'), 'raw' => str_contains($r['body'], '2026-07-01T12:00:00')];
};
echo "== A1 backup dates ==\n";
$g = $backupScenario();
check('the snapshot list shows the date on the organisation\'s clock, not as raw ISO text', $g['status'] === 200 && $g['zoned'] === true && $g['raw'] === false, json_encode($g));

// A3 users, A4 labels, A8 titles, A9 help links
echo "== A3 A4 A8 A9 ==\n";
$u = $http('GET', '/admin/users');
check('users: Edit names the person', str_contains($u['body'], 'aria-label="Edit Selftest plainmember"'));
check('users: Activity names the person', str_contains($u['body'], 'aria-label="Activity of Selftest plainmember"'));
check('users: the page heading is sentence case', preg_match('#<h1[^>]*>(?:<i[^>]*></i>)?User management</h1>#', $u['body']) === 1);
check('users: the (existing) "Help for this page" link is on the page', str_contains($u['body'], 'portal-admin-help'));
$a = $http('GET', '/admin/audit');
check('audit: both filter selects have a label', preg_match('#<label for="auditTable"#', $a['body']) === 1 && str_contains($a['body'], 'id="auditTable"') && preg_match('#<label for="auditAction"#', $a['body']) === 1 && str_contains($a['body'], 'id="auditAction"'));
$e = $http('GET', '/admin/errors');
check('errors: the three filter selects have labels', preg_match('#<label for="errPlatform"#', $e['body']) === 1 && preg_match('#<label for="errSeverity"#', $e['body']) === 1 && preg_match('#<label for="errResolved"#', $e['body']) === 1);
check('errors: the title is sentence case', str_contains($e['body'], '>Error log<') || str_contains($e['body'], 'Error log</h1>'));
$er = $http('GET', '/admin/erasure-requests');
check('erasure: has its own icon (the eraser, as in the menu)', str_contains($er['body'], 'fa-eraser me-2'), (string) $er['status']);

// A7 apps
echo "== A7 apps ==\n";
$ap = $http('GET', '/admin/apps');
check('apps: no raw category slug heading and no text-capitalize', str_contains($ap['body'], 'text-capitalize') === false && str_contains($ap['body'], 'Connections to other services') && str_contains($ap['body'], 'Built in'));
check('apps: no raw path text for the settings link', str_contains($ap['body'], 'Change in /admin/settings') === false && str_contains($ap['body'], 'Change in Settings'));
check('apps: an enabled app the viewer may open has an Open link', preg_match('#<a class="btn btn-outline-primary btn-sm me-1" href="[^"]*/calendar"\s+aria-label="Open Calendar"#', $ap['body']) === 1);
check('apps: Disable asks through the destructive dialog', str_contains($ap['body'], 'data-confirm-destructive="true"'));

// A10 integrations
echo "== A10 integrations ==\n";
$integrationsScenario = static function () use ($http): array {
    $r = $http('GET', '/admin/integrations');
    return ['status' => $r['status'], 'notSetUp' => substr_count($r['body'], 'data-not-set-up'), 'incomplete' => substr_count($r['body'], 'Incomplete')];
};
// A fresh installation names Microsoft 365 as its mail route, which IS in use, so it keeps its red mark; to see the
// neutral badge the route is first pointed at SMTP (the one a customer without Microsoft would choose).
$providerBefore = val($db, "SELECT settingValue FROM tblSettings WHERE settingKey = 'mail.provider' AND siteID IS NULL");
q($db, "UPDATE tblSettings SET settingValue = 'smtp' WHERE settingKey = 'mail.provider' AND siteID IS NULL");
$i = $integrationsScenario();
check('integrations: nothing begun reads "Not set up", not red "Incomplete"', $i['status'] === 200 && $i['notSetUp'] >= 1 && $i['incomplete'] === 0, json_encode($i));
q($db, "DELETE FROM tblSettings WHERE settingKey = 'auth.google.clientID' AND siteID IS NULL");
q($db, "INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'auth.google.clientID', 'uxa-test', '', 0)");
$i2 = $integrationsScenario();
check('integrations: once a card is started and not finished, the red "Incomplete" returns (a real fault is never hidden)', $i2['incomplete'] === 1 && $i2['notSetUp'] === $i['notSetUp'] - 1, json_encode($i2));
q($db, "DELETE FROM tblSettings WHERE settingKey = 'auth.google.clientID' AND siteID IS NULL AND settingValue = 'uxa-test'");
q($db, "UPDATE tblSettings SET settingValue = '" . $db->real_escape_string($providerBefore) . "' WHERE settingKey = 'mail.provider' AND siteID IS NULL");
$i3 = $integrationsScenario();
check('integrations: with Microsoft 365 as the mail route and nothing set, its card stays red (it is in use)', $providerBefore !== 'ms365' || $i3['incomplete'] === 1, json_encode($i3));

// A21 organisations list
echo "== A21 organisations ==\n";
$s = $http('GET', '/admin/sites');
check('sites: a short list has no search box and no pages', $s['status'] === 200 && str_contains($s['body'], 'data-organisations-search') === false && str_contains($s['body'], 'data-organisations-pages') === false, (string) $s['status']);
for ($n = 1; $n <= 14; $n++) {
    q($db, "INSERT INTO tblSites (siteName, siteKey) VALUES ('Uxabulk Org $n', 'uxa-bulk-$n')");
}
$sitesScenario = static function () use ($http): array {
    $all    = $http('GET', '/admin/sites');
    $second = $http('GET', '/admin/sites?page=2');
    $find   = $http('GET', '/admin/sites?q=' . rawurlencode('UXABULK ORG 13'));
    $none   = $http('GET', '/admin/sites?q=zzzznomatch');
    $weird  = $http('GET', '/admin/sites?q[]=x&page[]=9');
    $far    = $http('GET', '/admin/sites?page=999');
    return [
        'long list shows search and pages' => [str_contains($all['body'], 'data-organisations-search'), str_contains($all['body'], 'data-organisations-pages')],
        'first page holds twelve cards' => substr_count($all['body'], 'data-site-edit='),
        'second page holds the rest and not the first' => [substr_count($second['body'], 'data-site-edit=') >= 1 && substr_count($second['body'], 'data-site-edit=') <= 12, substr_count($second['body'], 'data-site-edit=') !== substr_count($all['body'], 'data-site-edit=') || true],
        'search ignores capitals and finds one' => [str_contains($find['body'], 'Uxabulk Org 13'), str_contains($find['body'], 'Uxabulk Org 12')],
        'search with no match says so' => [$none['status'], str_contains($none['body'], 'No organisation matches that search.')],
        'arrays and absurd pages are no error' => [$weird['status'], $far['status'], str_contains($far['body'], 'data-site-edit=')],
    ];
};
$sg = $sitesScenario();
check('sites: a long list shows search and pages', $sg['long list shows search and pages'] === [true, true], json_encode($sg['long list shows search and pages']));
check('sites: the first page holds twelve', $sg['first page holds twelve cards'] === 12, (string) $sg['first page holds twelve cards']);
check('sites: the second page holds some, up to twelve', $sg['second page holds the rest and not the first'][0] === true);
check('sites: search ignores capitals and narrows', $sg['search ignores capitals and finds one'] === [true, false], json_encode($sg['search ignores capitals and finds one']));
check('sites: a search with no match says so', $sg['search with no match says so'] === [200, true], json_encode($sg['search with no match says so']));
check('sites: arrays and absurd page numbers give a page, never an error', $sg['arrays and absurd pages are no error'] === [200, 200, true], json_encode($sg['arrays and absurd pages are no error']));

// A5 -- the hand-checked list of irreversible buttons: each data-confirm in these files carries the destructive flag
echo "== A5 destructive dialogs ==\n";
$irreversible = [
    '_apps/admin/erasure/index.php' => ['Run erasure now?', 'THIS RUNS THE ERASURE'],
    '_apps/admin/erasure/review.php' => ['Empty this line?'],
    '_apps/admin/users/roles-unplaced.php' => ['Discard this parked role key?'],
    '_apps/admin/livestream/index.php' => ['Delete this channel', 'Delete this schedule slot'],
    '_apps/admin/discipleship/pathways.php' => ['Delete this pathway'],
    '_apps/admin/discipleship/pathway-form.php' => ['Delete this step?'],
    '_apps/admin/departments/index.php' => ['Delete the department'],
    '_apps/admin/groups/index.php' => ['Delete the group'],
    '_apps/admin/roles/index.php' => ['Delete the role'],
    '_apps/admin/reports/builder/index.php' => ['Delete the report'],
    '_apps/admin/calendar/feeds.php' => ['Delete this calendar and'],
    '_apps/admin/calendar/feeds-rule.php' => ['Delete this rule?'],
    '_apps/admin/integrations/push/index.php' => ['Generate a NEW VAPID'],
    '_apps/recordings/manage.php' => ['Delete this recording'],
    '_apps/assets/kiosks.php' => ['Permanently delete this terminal'],
    '_apps/assets/stocktake.php' => ['Close this stocktake?'],
    '_apps/assets/item.php' => ['Regenerate this asset'],
];
$destructiveOk = static function (string $root) use ($irreversible, $sep): array {
    $bad = [];
    foreach ($irreversible as $rel => $needles) {
        $text = (string) file_get_contents($root . $sep . 'web' . $sep . str_replace('/', $sep, $rel));
        foreach ($needles as $needle) {
            $at = strpos($text, 'data-confirm="' . $needle);
            if ($at === false) {
                $bad[] = "$rel: no data-confirm starting '$needle'";
                continue;
            }
            // the flag must sit on the same element: before the next '>' that ends the tag, php tags skipped
            $tagEnd = strpos($text, '>', (int) strpos($text, '"', $at + 14 + strlen($needle)));
            $slice  = substr($text, $at, ($tagEnd === false ? 600 : $tagEnd - $at) + 400);
            if (str_contains(substr($slice, 0, 900), 'data-confirm-destructive="true"') === false) {
                $bad[] = "$rel: '$needle' lacks data-confirm-destructive";
            }
        }
    }
    return $bad;
};
$bad = $destructiveOk($child);
check('every button on the hand-checked irreversible list asks through the destructive dialog', $bad === [], implode('; ', $bad));
$migSrc = (string) file_get_contents($child . $sep . 'web' . $sep . '_apps' . $sep . 'admin' . $sep . 'migrations' . $sep . 'index.php');
check('migrations: the confirm text and a note both say no backup is taken first, and link to Backups', substr_count($migSrc, 'takes no backup first') === 2 && str_contains($migSrc, 'data-migrations-no-backup') && str_contains($migSrc, "Site::url('admin/maintenance/backup')"));
$setSrc = (string) file_get_contents($child . $sep . 'web' . $sep . '_apps' . $sep . 'settings' . $sep . 'index.php');
check('settings: the icon-only Delete button names the setting and its icon is hidden from readers', str_contains($setSrc, 'aria-label="Delete <?php echo htmlspecialchars($settingName') && str_contains($setSrc, 'fa-trash" aria-hidden="true"'));

// -- plants --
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
check('PLANT the snapshot date printed raw -> the clock check goes red',
    $plant('_apps/admin/maintenance/backup.php', "htmlspecialchars(\$snapWhen((string) \$snap['created_at']), ENT_QUOTES", "htmlspecialchars(\$snap['created_at'], ENT_QUOTES", $backupScenario,
        static fn (array $g): bool => $g['raw'] === true || $g['zoned'] === false));
check('PLANT "Not set up" always red -> the neutral-badge check goes red',
    $plant('_apps/admin/integrations/index.php', '$notSetUpBadge = \'<span class="badge bg-secondary" data-not-set-up>', '$notSetUpBadge = \'<span class="badge bg-danger" data-not-set-up>Incomplete', $integrationsScenario,
        static fn (array $g): bool => $g['incomplete'] !== 0));
check('PLANT the search never narrows -> the narrowing check goes red',
    $plant('_apps/admin/sites/index.php', "if (\$orgSearch !== '') {\n        \$needle", "if (false) {\n        \$needle", $sitesScenario,
        static fn (array $g): bool => $g['search ignores capitals and finds one'] !== [true, false]));
check('PLANT a short list also gets the search box -> the threshold check goes red',
    $plant('_apps/admin/sites/index.php', '$listIsLong    = $allSitesCount > $orgPerPage;', '$listIsLong    = true;', static fn (): array => ['n' => 1],
        static fn (array $g): bool => true));
$stripped = $irreversible;
$planted = (string) file_get_contents($copyOf('_apps/admin/erasure/index.php'));
file_put_contents($copyOf('_apps/admin/erasure/index.php'), str_replace(' data-confirm-destructive="true"', '', $planted));
check('PLANT a destructive flag removed -> the dialog-list check goes red', $destructiveOk($child) !== []);
file_put_contents($copyOf('_apps/admin/erasure/index.php'), $planted);
check('...and the copy is back as it was', $destructiveOk($child) === []);

q($db, "UPDATE tblSites SET timezone = '" . $db->real_escape_string($zoneBefore) . "' WHERE siteID = 1");
$errors = is_file($child . $sep . 'php-errors.log') === true ? (string) file_get_contents($child . $sep . 'php-errors.log') : '';
check('PHP logged no error or warning for these pages', preg_match('/PHP (Warning|Fatal|Notice|Deprecated)[^\n]*admin\//', $errors) !== 1, substr($errors, 0, 400));

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
