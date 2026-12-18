<?php
// Path: tools/sso-gate-pages-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Self-test: the "Who may sign in with Microsoft" page and handler, over HTTP 🚪🧪
 * -----------------------------------------------------------------------------
 * REAL MySQL/MariaDB and PHP's built-in web server driving the real page from a
 * COPY of web/. A member is refused the page and the handler; a signed-out
 * visitor cannot open it; an ordinary administrator can list a group (stored
 * lower-case), cannot switch the list on while it is empty, can then switch it
 * on for this organisation only, cannot remove the last group while it is on,
 * and can switch it off; a post without the form token is refused; the Tenant ID
 * warning shows while none is set. The rules themselves are proved in
 * tools/sso-group-gate-selftest.php; this proves the page and handler carry them.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… [SELFTEST_WEB_PORT=9942] php tools/sso-gate-pages-selftest.php
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

const EXPECTED_CHECKS = 19;
const SP_GLOBAL = 982001;
const SP_ADMIN  = 982002;
const SP_MEMBER = 982003;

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
$child = sys_get_temp_dir() . $sep . 'sso-setup-' . bin2hex(random_bytes(6));
$state = ['proc' => null];
$siteUrlBeforeRow = $db->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'site.url' AND siteID IS NULL")->fetch_row();
$siteUrlBefore = $siteUrlBeforeRow === null ? null : (string) $siteUrlBeforeRow[0];
$cleanDb = static function () use ($db): void {
    foreach (['tblActivityLogs', 'tblAuditTrail'] as $t) {
        try {
            $db->query("DELETE FROM `$t` WHERE userID BETWEEN 982001 AND 982099");
        } catch (\Throwable $e) {
        }
    }
    $db->query('DELETE FROM tblUsers WHERE userID BETWEEN 982001 AND 982099');
    $db->query("DELETE FROM tblSettings WHERE settingKey LIKE 'auth.sso.groupRoles.%' AND siteID IS NOT NULL");
    $db->query("DELETE FROM tblSettings WHERE settingKey IN ('auth.ms365.enduser.clientID','auth.ms365.enduser.clientSecret','auth.ms365.enduser.redirectURI','auth.ms365.tenantID')");
    $db->query('DELETE FROM tblSsoGroupRoleMap WHERE siteID = 1');
    $db->query('DELETE FROM tblSsoGroupAllow WHERE siteID = 1');
    $db->query("DELETE FROM tblSettings WHERE settingKey = 'auth.sso.groupGate.enabled' AND siteID IS NOT NULL");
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
    if (is_file($child . DIRECTORY_SEPARATOR . 'sso-setup.marker') === true) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $entry) {
            $entry->isDir() === true ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($child);
    }
});

mkdir($child, 0700, true);
file_put_contents($child . $sep . 'sso-setup.marker', 'made by tools/sso-gate-pages-selftest.php');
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
// Written by tools/sso-gate-pages-selftest.php for ONE run. Test only.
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

$port = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9942;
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

// 👥 People
$cleanDb();
$siteId = 1;
$password = 'Sp' . bin2hex(random_bytes(8)) . '!9x';
$make = static function (int $id, string $name, int $admin, int $root) use ($db, $siteId, $password): void {
    q($db, "INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES ($id, 'Selftest $name', '$name@sp.invalid', 1, $root, $root, NOW())");
    q($db, "INSERT INTO tblUserSites (siteID, userID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES ($siteId, $id, 1, $admin, $root)");
    q($db, "DELETE FROM tblLocalAccounts WHERE username = 'sp-$name'");
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
    $user = 'sp-' . $name;
    $stmt->bind_param('iss', $id, $user, $hash);
    $stmt->execute();
};
$make(SP_GLOBAL, 'global', 1, 1);
$make(SP_ADMIN, 'orgadmin', 1, 0);
$make(SP_MEMBER, 'member', 0, 0);
$base = 'http://127.0.0.1:' . $port;
q($db, "DELETE FROM tblSettings WHERE settingKey = 'site.url' AND siteID IS NULL");
$stmt = $db->prepare("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'site.url', ?, '', 0)");
$stmt->bind_param('s', $base);
$stmt->execute();

$signIn = static function (string $who) use ($http, $tokenOn, $jar, $password): void {
    @unlink($jar);
    $t = $tokenOn($http('GET', '/login')['body']);
    $in = $http('POST', '/login', ['csrf_token' => $t, 'username' => 'sp-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("signing in as $who did not redirect (HTTP {$in['status']}): " . substr($in['body'], 0, 200));
    }
};

$page   = '/admin/integrations/sso-gate';
$handle = '/admin/integrations/sso-gate/save';
const GATE_GRP = '77777777-7777-4777-8777-77777777777a';
$gateRows = static fn (string $w): string => val($GLOBALS['db'], "SELECT COUNT(*) FROM tblSsoGroupAllow WHERE siteID = 1 $w");
$on = static fn (): string => val($GLOBALS['db'], "SELECT COALESCE(MAX(settingValue), '') FROM tblSettings WHERE settingKey = 'auth.sso.groupGate.enabled' AND siteID = 1");

echo "== Who may open it ==\n";
$signIn('member');
check('a member is refused the page', $http('GET', $page)['status'] === 403);
$tok = $tokenOn($http('GET', '/dashboard')['body']);
$r = $http('POST', $handle, ['action' => 'add', 'groupKey' => GATE_GRP, 'csrf_token' => $tok]);
check("a member's post is refused and stores nothing", ($r['status'] === 403 || $r['status'] === 400) && $gateRows('') === '0', (string) $r['status']);
@unlink($jar);
check('signed out, the page does not open', $http('GET', $page)['status'] !== 200);

echo "== An administrator ==\n";
// The page's own forms must post actions the handler accepts (a hand-written post cannot show that).
$signIn('orgadmin');
preg_match_all('/name="action" value="([A-Za-z]+)"/', $http('GET', $page)['body'], $drawn);
$handlerSrc = (string) file_get_contents(__DIR__ . '/../web/_apps/admin/integrations/sso-gate/save.php');
$allDrawnKnown = $drawn[1] !== [];
foreach ($drawn[1] as $a) { if (!str_contains($handlerSrc, "'" . $a . "'")) { $allDrawnKnown = false; } }
check('every action the page draws is one the handler accepts', $allDrawnKnown, implode(',', $drawn[1]));
$signIn('orgadmin');
$groups = $page;
$post = static fn (array $f) => $http('POST', $handle, $f + ['csrf_token' => $tokenOn($http('GET', $groups)['body'])]);
$r = $http('GET', $page);
check('an ordinary administrator opens it, off', $r['status'] === 200 && str_contains($r['body'], 'data-gate-state="off"'), (string) $r['status']);
check('...and sees the Tenant ID warning while none is set', str_contains($r['body'], 'data-gate-tenant-warning'));
check('a post without the form token is refused', $http('POST', $handle, ['action' => 'enabled', 'choice' => '1'])['status'] === 400);
$post(['action' => 'enabled', 'choice' => '1']);
check('it cannot be switched on with no group listed', $on() !== '1');
$post(['action' => 'add', 'groupKey' => 'not a group', 'groupLabel' => '']);
check('a group that is not an ID is refused', $gateRows('') === '0');
$post(['action' => 'add', 'groupKey' => strtoupper(GATE_GRP), 'groupLabel' => 'Portal people']);
check('a group can be listed (stored lower-case)', $gateRows("AND groupKey = '" . GATE_GRP . "'") === '1');
check('...and the page lists it', str_contains($http('GET', $page)['body'], 'Portal people'));
$post(['action' => 'enabled', 'choice' => '1']);
check('it can then be switched on for this organisation', $on() === '1');
check('...and not for the installation', val($db, "SELECT COALESCE(MAX(settingValue), '0') FROM tblSettings WHERE settingKey = 'auth.sso.groupGate.enabled' AND siteID IS NULL") === '0');
check('...and the page says so', str_contains($http('GET', $page)['body'], 'data-gate-state="on"'));
$post(['action' => 'remove', 'allowID' => val($db, 'SELECT allowID FROM tblSsoGroupAllow WHERE siteID = 1 LIMIT 1')]);
check('the last group cannot be removed while it is on', $gateRows('') === '1');
$post(['action' => 'enabled', 'choice' => '0']);
check('it can be switched off again', $on() === '0');
$post(['action' => 'remove', 'allowID' => val($db, 'SELECT allowID FROM tblSsoGroupAllow WHERE siteID = 1 LIMIT 1')]);
check('...and then the group can be removed', $gateRows('') === '0');
$logs = $db->query("SELECT activityDescription FROM tblActivityLogs WHERE activityType LIKE 'SsoGroupGate%'")->fetch_all(MYSQLI_NUM);
$clean = count($logs) >= 3;
foreach ($logs as [$d]) {
    if (preg_match('/@|Selftest|Portal people|[0-9a-f]{8}-/', (string) $d) === 1) {
        $clean = false;
    }
}
check('the changes were logged with numbers only', $clean === true);

$errors = is_file($child . $sep . 'php-errors.log') === true ? (string) file_get_contents($child . $sep . 'php-errors.log') : '';
check('PHP logged no error or warning for these pages', preg_match('/PHP (Warning|Fatal|Notice|Deprecated)[^\n]*(SsoGroupGate|sso-gate)/', $errors) !== 1,
    substr($errors, 0, 400));

echo "\n$passed passed, $failed failed\n";
if ($passed + $failed !== EXPECTED_CHECKS) {
    echo 'FAIL: ran ' . ($passed + $failed) . ' checks, expected ' . EXPECTED_CHECKS . "\n";
    exit(1);
}
exit($failed > 0 ? 1 : 0);
