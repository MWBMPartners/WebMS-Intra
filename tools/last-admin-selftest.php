<?php
// Path: tools/last-admin-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Never remove the last way to administer the portal 🔐🧪 (people sweep P1)
 * -----------------------------------------------------------------------------
 * REAL MySQL and PHP's built-in web server, driving the real pages, plus two
 * real processes for the simultaneous case.
 *
 *  A. User management: an administrator cannot switch their own account off or
 *     take their own Admin or Global tick away; the row is unchanged.
 *  B. User management: a second global administrator CAN demote the first.
 *  C. The rule itself refuses taking the last global administrator away.
 *  D. Several organisations: the only administrator of an organisation cannot
 *     lose the flag, be removed from it or be offboarded; with a second
 *     administrator in place the same press works.
 *  E. Two processes each switch off one of the only two administrators at the
 *     same moment: the second waits for the first and is refused, so one is left.
 *
 * The harness is the one tools/invite-roles-selftest.php uses.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… [SELFTEST_DB_PASS=…] \
 *         [SELFTEST_WEB_PORT=9971] php tools/last-admin-selftest.php
 *         The database must already hold web/_sql/full_schema.sql, and no
 *         administrator of its own. It switches `multisite.enabled` on for part D
 *         and puts it back. Made-up people are numbered 9716xx.
 * Exit:   0 only when every check ran and passed; 1 on a failure; 2 refused.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

const LA_ADA = 971601; // the first administrator
const LA_BEN = 971602; // a second global administrator
const LA_DEE = 971603; // the only administrator of a second organisation
const LA_EVE = 971604; // joins the second organisation as its second administrator

$sep    = DIRECTORY_SEPARATOR;
$repo   = dirname(__DIR__);
$passed = 0;
$failed = 0;
$state  = ['proc' => null, 'child' => null];

function refuse(string $why): never
{
    echo "REFUSED: {$why}.\nA skipped test reads exactly like a passing one, so this refuses.\n";
    exit(2);
}

function check(string $name, bool $ok, string $detail = ''): bool
{
    global $passed, $failed;
    if ($ok === true) {
        $passed++;
        echo "  ✓ {$name}\n";

        return true;
    }
    $failed++;
    echo "  ✗ {$name}\n";
    if ($detail !== '') {
        echo '      ' . substr($detail, 0, 400) . "\n";
    }

    return false;
}

function head(string $text): void
{
    echo "\n{$text}\n";
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}')");
}
foreach (['curl_init', 'proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("PHP's {$needed}() is missing");
    }
}
$dbHost = getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1';
$dbUser = getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root';
$dbPass = getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '';
$dbPort = getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$db->set_charset('utf8mb4');
if ((int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetch_row()[0] < 100) {
    refuse('load web/_sql/full_schema.sql first');
}

/** @param list<mixed> $params @return list<array<string,mixed>> */
function rows(mysqli $db, string $sql, string $types = '', array $params = []): array
{
    $stmt = $db->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $out    = $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $out;
}

/** @param list<mixed> $params */
function run(mysqli $db, string $sql, string $types = '', array $params = []): int
{
    $stmt = $db->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $n = $stmt->affected_rows;
    $stmt->close();

    return $n;
}

function one(mysqli $db, string $sql, string $types = '', array $params = []): int
{
    $r = rows($db, $sql, $types, $params);

    return $r === [] ? 0 : (int) array_values($r[0])[0];
}

spl_autoload_register(static function (string $class) use ($repo, $sep): void {
    if (str_starts_with($class, 'Portal\\Core\\') === false) {
        return;
    }
    $file = $repo . $sep . 'web' . $sep . '_core' . $sep . substr($class, strlen('Portal\\Core\\')) . '.php';
    if (is_file($file) === true) {
        require_once $file;
    }
});

// =============================================================================
// 🏗️ A copy of web/, so a planted fault never touches the repository
// =============================================================================
$child = sys_get_temp_dir() . $sep . 'last-admin-' . bin2hex(random_bytes(6));
$state['child'] = $child;
register_shutdown_function(static function () use (&$state): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
    }
    if ($state['child'] !== null && is_file($state['child'] . DIRECTORY_SEPARATOR . 'last-admin.marker') === true) {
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
file_put_contents($child . $sep . 'last-admin.marker', 'made by tools/last-admin-selftest.php');
$copied = 0;
$walk = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($repo . $sep . 'web', FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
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
    refuse("the copy of web/ holds only {$copied} files");
}
@mkdir($child . $sep . 'web' . $sep . '_auth_keys', 0700);
mkdir($child . $sep . 'sessions', 0700);
file_put_contents(
    $child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php',
    "<?php\nreturn " . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true) . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));
file_put_contents($child . $sep . 'router.php', <<<'ROUTER'
<?php
// Written by tools/last-admin-selftest.php for ONE run. Test only.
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
ROUTER);

$port = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9971;
$probe = @fsockopen('127.0.0.1', $port, $errNo, $errText, 0.5);
if (is_resource($probe) === true) {
    fclose($probe);
    refuse("something already answers on port {$port}");
}
$jar = $child . $sep . 'cookies.txt';
$env = getenv();
unset($env['PHP_CLI_SERVER_WORKERS']);
$env['PORTAL_ENV'] = 'prod';
$state['proc'] = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log',
        '-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'max_execution_time=120',
        '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
        '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server.log', 'a'], 2 => ['file', $child . $sep . 'server.log', 'a']],
    $pipes,
    $child,
    $env
);
if (is_resource($state['proc']) === false) {
    refuse('could not start PHP\'s web server');
}

/** One request: status, Location and body. Redirects are NOT followed. */
$http = static function (string $method, string $path, array $post = []) use ($port, $jar): array {
    $handle = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 90, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
    ]);
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = curl_exec($handle);
    if ($raw === false) {
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($handle)];
    }
    $headSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);

    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S+)\s*$/mi', substr((string) $raw, 0, $headSize), $mm) === 1 ? $mm[1] : '',
        'body'     => substr((string) $raw, $headSize),
    ];
};
$tokenOn = static function (string $html): string {
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $mm) === 1
        || preg_match('/<meta\s+name="csrf-token"\s+content="([^"]+)"/i', $html, $mm) === 1) {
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

$site = \Portal\Core\Site::preDetect($db);
if (\Portal\Core\Site::detectionFailed() === true) {
    refuse('Site::preDetect() failed');
}


// =============================================================================
// 🧹 Setup and clean-up
// =============================================================================
$ids = [LA_ADA, LA_BEN, LA_DEE, LA_EVE];
if (one($db, 'SELECT COUNT(*) FROM `tblUsers` WHERE (`isAdmin` = 1 OR `isRootAdmin` = 1) AND `userID` NOT BETWEEN 971600 AND 971699') > 0
    || one($db, 'SELECT COUNT(*) FROM `tblUserSites` WHERE (`isSiteAdmin` = 1 OR `isSiteRootAdmin` = 1) AND `userID` NOT BETWEEN 971600 AND 971699') > 0) {
    refuse('this database already has administrators; the counts would mean nothing');
}
$multiBefore = rows($db, "SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'multisite.enabled' AND `siteID` IS NULL");
$otherSite = 0;
$wipe = static function () use ($db, $ids): void {
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach (rows($db, "SELECT c.`TABLE_NAME` AS `t` FROM `information_schema`.`COLUMNS` c JOIN `information_schema`.`TABLES` t "
            . "ON t.`TABLE_SCHEMA` = c.`TABLE_SCHEMA` AND t.`TABLE_NAME` = c.`TABLE_NAME` AND t.`TABLE_TYPE` = 'BASE TABLE' "
            . "WHERE c.`TABLE_SCHEMA` = DATABASE() AND c.`COLUMN_NAME` = 'userID'") as $row) {
            run($db, 'DELETE FROM `' . $row['t'] . '` WHERE `userID` BETWEEN 971600 AND 971699');
        }
        run($db, 'DELETE FROM `tblUsers` WHERE `userID` BETWEEN 971600 AND 971699');
        run($db, "DELETE FROM `tblLocalAccounts` WHERE `username` LIKE 'la-%'");
    } finally {
        $db->query('SET FOREIGN_KEY_CHECKS = 1');
    }
};
register_shutdown_function(static function () use ($db, $wipe, $multiBefore, &$otherSite): void {
    try {
        $wipe();
        if ($multiBefore === []) {
            run($db, "DELETE FROM `tblSettings` WHERE `settingKey` = 'multisite.enabled' AND `siteID` IS NULL");
        } else {
            run($db, "UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = 'multisite.enabled' AND `siteID` IS NULL", 's', [$multiBefore[0]['settingValue']]);
        }
        if ($otherSite > 0) {
            $db->query('SET FOREIGN_KEY_CHECKS = 0');
            run($db, 'DELETE FROM `tblSites` WHERE `siteID` = ?', 'i', [$otherSite]);
            $db->query('SET FOREIGN_KEY_CHECKS = 1');
        }
    } catch (Throwable $e) {
        echo "  ! the clean-up could not finish ({$e->getMessage()})\n";
    }
});
$wipe();

$password = 'La' . bin2hex(random_bytes(8)) . '!9x';
$make = static function (int $id, string $name, int $isAdmin, int $isRoot, int $siteId, int $siteAdmin) use ($db, $password): void {
    run($db, 'INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`, `createdAt`) VALUES (?, ?, ?, 1, ?, ?, NOW())',
        'issii', [$id, 'Selftest ' . $name, $name . '@la.invalid', $isAdmin, $isRoot]);
    run($db, 'INSERT INTO `tblUserSites` (`siteID`, `userID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$siteId, $id, $siteAdmin]);
    run($db, 'INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)',
        'iss', [$id, 'la-' . $name, password_hash($password, PASSWORD_DEFAULT)]);
};
$signIn = static function (string $who) use ($http, $tokenOn, $jar, $password): void {
    @unlink($jar);
    $token = $tokenOn($http('GET', '/login')['body']);
    $in = $http('POST', '/login', ['csrf_token' => $token, 'username' => 'la-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("signing in as {$who} did not answer a redirect (HTTP {$in['status']})");
    }
};
$flags = static function (int $id) use ($db): array {
    $r = rows($db, 'SELECT `isActive`, `isAdmin`, `isRootAdmin` FROM `tblUsers` WHERE `userID` = ?', 'i', [$id])[0] ?? [];

    return array_map('intval', $r);
};
/** Post User management's Edit dialog for one account; returns the message on the page it lands on. */
$edit = static function (int $id, string $name, array $ticks) use ($http, $tokenOn): string {
    $csrf = $tokenOn($http('GET', '/admin/users')['body']);
    $http('POST', '/admin/users/save', $ticks + ['csrf_token' => $csrf, 'action' => 'update', 'userID' => (string) $id,
        'fullName' => 'Selftest ' . $name, 'emailAddress' => $name . '@la.invalid', 'phoneNumber' => '']);

    return html_entity_decode($http('GET', '/admin/users')['body'], ENT_QUOTES, 'UTF-8');
};

$make(LA_ADA, 'ada', 1, 1, $site, 1);

head('A. User management refuses taking your own way in away');
$signIn('ada');
$full = ['isActive' => '1', 'isAdmin' => '1', 'isRootAdmin' => '1'];
foreach (['everything unticked' => [], 'Active unticked' => ['isAdmin' => '1', 'isRootAdmin' => '1'],
    'Admin unticked' => ['isActive' => '1', 'isRootAdmin' => '1'], 'Global unticked' => ['isActive' => '1', 'isAdmin' => '1']] as $label => $ticks) {
    $page = $edit(LA_ADA, 'ada', $ticks);
    check("A {$label}: refused with the reason, and the row is unchanged",
        $flags(LA_ADA) === ['isActive' => 1, 'isAdmin' => 1, 'isRootAdmin' => 1] && str_contains($page, 'Ask another administrator to do it'),
        json_encode($flags(LA_ADA)) ?: '');
    if ($flags(LA_ADA) !== ['isActive' => 1, 'isAdmin' => 1, 'isRootAdmin' => 1]) {
        run($db, 'UPDATE `tblUsers` SET `isActive` = 1, `isAdmin` = 1, `isRootAdmin` = 1 WHERE `userID` = ?', 'i', [LA_ADA]);
        $signIn('ada');
    }
}

head('B. Another administrator can');
$make(LA_BEN, 'ben', 1, 1, $site, 1);
$signIn('ben');
$edit(LA_ADA, 'ada', ['isActive' => '1']);
check('B1 a second global administrator takes the first one\'s Admin and Global ticks away', $flags(LA_ADA) === ['isActive' => 1, 'isAdmin' => 0, 'isRootAdmin' => 0], json_encode($flags(LA_ADA)) ?: '');

head('C. The last global administrator');
$single = new ReflectionProperty(\Portal\Core\AccountGuard::class, 'singleOrgCache');
$single->setValue(null, true);
$ask = static function (int $id, array $change) use ($db): ?string {
    $db->begin_transaction();
    try {
        return \Portal\Core\AccountGuard::whyWouldLeaveNoAdministrator($db, $id, $change);
    } finally {
        $db->rollback();
    }
};
check('C1 taking the Global tick from the only global administrator is refused', str_contains((string) $ask(LA_BEN, ['isRootAdmin' => 0]), 'only switched-on global administrator'));
check('C2 switching the only global administrator off is refused', str_contains((string) $ask(LA_BEN, ['isActive' => 0]), 'only switched-on global administrator'));
check('C3 a change that takes nothing away is allowed', $ask(LA_BEN, ['isActive' => 1]) === null);
run($db, 'UPDATE `tblUsers` SET `isRootAdmin` = 1 WHERE `userID` = ?', 'i', [LA_ADA]);
check('C4 with a second global administrator the same change is allowed', $ask(LA_BEN, ['isRootAdmin' => 0]) === null);

head('D. An organisation keeps an administrator of its own');
run($db, "INSERT INTO `tblSites` (`siteName`, `siteKey`, `isActive`) VALUES ('Selftest second organisation', 'la-other', 1)");
$otherSite = (int) $db->insert_id;
$make(LA_DEE, 'dee', 0, 0, $otherSite, 1);
if ($multiBefore === []) {
    run($db, "INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, 'multisite.enabled', 'true', 'false', 0)");
} else {
    run($db, "UPDATE `tblSettings` SET `settingValue` = 'true' WHERE `settingKey` = 'multisite.enabled' AND `siteID` IS NULL");
}
$signIn('ben');
$csrf = $tokenOn($http('GET', '/site/choose')['body']);
$http('POST', '/site/switch', ['csrf_token' => $csrf, 'site_id' => (string) $site]);
$orgPage = static function (string $action, int $userId) use ($http, $tokenOn, $otherSite): string {
    $path = '/admin/sites/users?site=' . $otherSite;
    $got = $http('GET', $path);
    if (getenv('LA_DEBUG') !== false) { echo "   [debug] GET {$path} -> {$got['status']} {$got['location']} " . substr(strip_tags($got['body']), 0, 300) . "\n"; }
    $csrf = $tokenOn($got['body']);
    $http('POST', $path, ['csrf_token' => $csrf, 'action' => $action, 'userID' => (string) $userId]);

    return html_entity_decode($http('GET', $path)['body'], ENT_QUOTES, 'UTF-8');
};
$deeIs = static fn (): array => array_map('intval', rows($db, 'SELECT `isSiteAdmin` FROM `tblUserSites` WHERE `userID` = ? AND `siteID` = ?', 'ii', [LA_DEE, $otherSite])[0] ?? []);
$page = $orgPage('toggle_admin', LA_DEE);
check('D1 switching off the only administrator of an organisation is refused', $deeIs() === ['isSiteAdmin' => 1] && str_contains($page, 'only switched-on administrator of'), json_encode($deeIs()) ?: '');
$page = $orgPage('remove', LA_DEE);
check('D2 removing them from the organisation is refused', $deeIs() === ['isSiteAdmin' => 1] && str_contains($page, 'only switched-on administrator of'));
$appWas = rows($db, "SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'offboarding.enabled' AND `siteID` IS NULL")[0]['settingValue'] ?? '0';
run($db, "UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingKey` = 'offboarding.enabled' AND `siteID` IS NULL");
$csrf = $tokenOn($http('GET', '/admin/users')['body']);
$answer = $http('POST', '/offboarding/do', ['csrf_token' => $csrf, 'userID' => (string) LA_DEE, 'reason' => 'selftest', 'dataDisposition' => 'retain']);
if (getenv('LA_DEBUG') !== false) { echo "   [debug] offboard -> {$answer['status']} {$answer['location']} " . substr(strip_tags($answer['body']), 0, 300) . "\n"; }
$page = html_entity_decode($http('GET', '/offboarding')['body'], ENT_QUOTES, 'UTF-8');
check('D3 offboarding them is refused, and nothing was changed', $flags(LA_DEE)['isActive'] === 1
    && one($db, 'SELECT COUNT(*) FROM `tblOffboarding` WHERE `userID` = ?', 'i', [LA_DEE]) === 0 && str_contains($page, 'only switched-on administrator of'));
run($db, "UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = 'offboarding.enabled' AND `siteID` IS NULL", 's', [$appWas]);
$make(LA_EVE, 'eve', 0, 0, $otherSite, 1);
$orgPage('toggle_admin', LA_DEE);
check('D4 with a second administrator in the organisation the same press works', $deeIs() === ['isSiteAdmin' => 0], json_encode($deeIs()) ?: '');
// #1129: "Add" brings back a membership that is switched off, without its old administrator rights.
run($db, "INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`) VALUES (?, 'selftest_revived', 'Revived Treasurer')", 'i', [$otherSite]);
run($db, "INSERT INTO `tblUserRoles` (`userID`, `roleID`, `siteID`) SELECT ?, `roleID`, `siteID` FROM `tblRoles` WHERE `siteID` = ? AND `roleKey` = 'selftest_revived'", 'ii', [LA_EVE, $otherSite]);
run($db, 'UPDATE `tblUserSites` SET `isActive` = 0, `isSiteAdmin` = 1, `leftAtUtc` = UTC_TIMESTAMP() WHERE `userID` = ? AND `siteID` = ?', 'ii', [LA_EVE, $otherSite]);
$offered = $http('GET', '/admin/sites/users?site=' . $otherSite)['body'];
check('D5 a person whose membership is switched off is offered in the Add list', str_contains($offered, '<option value="' . LA_EVE . '"'));
run($db, "INSERT INTO `tblCapabilityUserGrant` (`siteID`, `capabilityKey`, `userID`, `grantedAtUtc`) VALUES (?, 'settings.topic.church', ?, UTC_TIMESTAMP())", 'ii', [$otherSite, LA_EVE]);
run($db, "INSERT INTO `tblNoticeboards` (`siteID`, `name`) VALUES (?, 'Selftest board')", 'i', [$otherSite]);
run($db, "INSERT INTO `tblNoticeboardManagers` (`boardID`, `siteID`, `userID`, `grantedAtUtc`) SELECT `boardID`, `siteID`, ?, UTC_TIMESTAMP() FROM `tblNoticeboards` WHERE `siteID` = ? AND `name` = 'Selftest board'", 'ii', [LA_EVE, $otherSite]);
$said = $orgPage('add', LA_EVE);
check('D7 adding a switched-off member back says which earlier roles apply again', str_contains($said,
    'Added again. Their earlier roles in this organisation apply again: Revived Treasurer. '
    . 'Also back in this organisation: pages of Settings given to them by name; noticeboards they manage. Remove any they should no longer have.'));
$eveRow = rows($db, 'SELECT `isActive`, `isSiteAdmin`, `leftAtUtc` FROM `tblUserSites` WHERE `userID` = ? AND `siteID` = ?', 'ii', [LA_EVE, $otherSite])[0] ?? [];
check('D6 Add switches it on, empties the leaving date and gives no administrator rights',
    (int) ($eveRow['isActive'] ?? 0) === 1 && (int) ($eveRow['isSiteAdmin'] ?? 1) === 0 && $eveRow['leftAtUtc'] === null, json_encode($eveRow) ?: '');
if ($multiBefore === []) {
    run($db, "DELETE FROM `tblSettings` WHERE `settingKey` = 'multisite.enabled' AND `siteID` IS NULL");
} else {
    run($db, "UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = 'multisite.enabled' AND `siteID` IS NULL", 's', [$multiBefore[0]['settingValue']]);
}

head('E. Two at once');
run($db, 'UPDATE `tblUserSites` SET `isSiteAdmin` = 0, `isSiteRootAdmin` = 0 WHERE `userID` BETWEEN 971600 AND 971699');
run($db, 'UPDATE `tblUsers` SET `isAdmin` = IF(`userID` IN (?, ?), 1, 0), `isRootAdmin` = 0, `isActive` = 1 WHERE `userID` BETWEEN 971600 AND 971699', 'ii', [LA_ADA, LA_BEN]);
$worker = $child . $sep . 'worker.php';
file_put_contents($worker, '<?php' . "\n" . 'mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);' . "\n"
    . 'foreach ([\'App\', \'Site\', \'AccountGuard\'] as $c) { require ' . var_export($repo . $sep . 'web' . $sep . '_core' . $sep, true) . ' . $c . \'.php\'; }' . "\n"
    . '$p = (new ReflectionProperty(\Portal\Core\AccountGuard::class, \'singleOrgCache\'))->setValue(null, true);' . "\n"
    . '$db = new mysqli(' . implode(', ', array_map(static fn ($v): string => var_export($v, true), [$dbHost, $dbUser, $dbPass, $dbName, $dbPort])) . ');' . "\n"
    . '$db->begin_transaction();' . "\n"
    . '$why = \Portal\Core\AccountGuard::whyWouldLeaveNoAdministrator($db, ' . LA_ADA . ', [\'isActive\' => 0]);' . "\n"
    . 'if ($why !== null) { echo "REFUSED\n"; exit; }' . "\n"
    . '$db->query(\'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userID` = ' . LA_ADA . '\');' . "\n"
    . 'echo "HOLDING\n"; fflush(STDOUT); usleep(2500000); $db->commit(); echo "DONE\n";' . "\n");
$proc = proc_open([PHP_BINARY, $worker], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $workerPipes);
$first = trim((string) fgets($workerPipes[1]));
check('E0 the first administrator\'s switch-off is under way and holding its locks', $first === 'HOLDING', $first);
$started = microtime(true);
$db->begin_transaction();
$why = \Portal\Core\AccountGuard::whyWouldLeaveNoAdministrator($db, LA_BEN, ['isActive' => 0]);
$waited = microtime(true) - $started;
if ($why === null) {
    run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userID` = ?', 'i', [LA_BEN]);
    $db->commit();
} else {
    $db->rollback();
}
stream_get_contents($workerPipes[1]);
proc_close($proc);
check('E1 the second one waited for the first to finish', $waited > 1.0, sprintf('waited %.2fs', $waited));
check('E2 and was refused, so one administrator is left', str_contains((string) $why, 'only switched-on administrator')
    && one($db, 'SELECT COUNT(*) FROM `tblUsers` WHERE `userID` BETWEEN 971600 AND 971699 AND `isActive` = 1 AND `isAdmin` = 1') === 1, (string) $why);

echo "\n" . ($failed === 0 ? 'PASS' : 'FAIL') . " — {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
