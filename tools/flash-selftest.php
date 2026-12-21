<?php
// Path: tools/flash-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The message a form leaves is shown, once 💬🧪 (people sweep P3)
 * -----------------------------------------------------------------------------
 * REAL MySQL and PHP's built-in web server. Saves and refusals that used to
 * answer with a page saying nothing are driven, and the page that follows is
 * read: the words must be there once, and gone on the next load. A page that
 * prints its own copy must still show one copy.
 *
 * WHAT IT CANNOT PROVE: every one of the pages that set a message. It drives
 * four handlers, and (section D) a sample of the pages that used to print their
 * own copy: each is handed a waiting message and must show it once, in the
 * shared box, with a role. The printing is in one template for all of them;
 * tools/audit-checks/check_shared_flash.py is what reads every page.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… [SELFTEST_DB_PASS=…] \
 *         [SELFTEST_WEB_PORT=9973] php tools/flash-selftest.php
 *         The database must already hold web/_sql/full_schema.sql.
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
$child = sys_get_temp_dir() . $sep . 'flash-' . bin2hex(random_bytes(6));
$state['child'] = $child;
register_shutdown_function(static function () use (&$state): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
    }
    if ($state['child'] !== null && is_file($state['child'] . DIRECTORY_SEPARATOR . 'flash.marker') === true) {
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
file_put_contents($child . $sep . 'flash.marker', 'made by tools/flash-selftest.php');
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
// Written by tools/flash-selftest.php for ONE run. Test only.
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

$port = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9973;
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

$wipe = static function () use ($db): void {
    $ids = array_map(static fn (array $r): int => (int) $r['userID'], rows($db, "SELECT `userID` FROM `tblUsers` WHERE `emailAddress` LIKE '%@flt.invalid'"));
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach (rows($db, "SELECT c.`TABLE_NAME` AS `t` FROM `information_schema`.`COLUMNS` c JOIN `information_schema`.`TABLES` t "
            . "ON t.`TABLE_SCHEMA` = c.`TABLE_SCHEMA` AND t.`TABLE_NAME` = c.`TABLE_NAME` AND t.`TABLE_TYPE` = 'BASE TABLE' "
            . "WHERE c.`TABLE_SCHEMA` = DATABASE() AND c.`COLUMN_NAME` = 'userID'") as $row) {
            foreach ($ids as $id) {
                run($db, 'DELETE FROM `' . $row['t'] . '` WHERE `userID` = ?', 'i', [$id]);
            }
        }
        foreach ($ids as $id) {
            run($db, 'DELETE FROM `tblUsers` WHERE `userID` = ?', 'i', [$id]);
        }
        run($db, "DELETE FROM `tblInvitation` WHERE `email` LIKE '%@flt.invalid'");
    } finally {
        $db->query('SET FOREIGN_KEY_CHECKS = 1');
    }
};
$siteUrlBefore = rows($db, "SELECT * FROM `tblSettings` WHERE `settingKey` = 'site.url' AND `siteID` IS NULL");
register_shutdown_function(static function () use ($db, $wipe, $siteUrlBefore): void {
    try {
        $wipe();
        run($db, "DELETE FROM `tblSettings` WHERE `settingKey` = 'site.url' AND `siteID` IS NULL");
        foreach ($siteUrlBefore as $r) {
            run($db, "INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, 'site.url', ?, '', 0)", 's', [$r['settingValue']]);
        }
    } catch (Throwable $e) {
        echo "  ! the clean-up could not finish ({$e->getMessage()})\n";
    }
});
$wipe();
run($db, "DELETE FROM `tblSettings` WHERE `settingKey` = 'site.url' AND `siteID` IS NULL");
run($db, "INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, 'site.url', ?, '', 0)", 's', ['http://127.0.0.1:' . $port]);

$password = 'Fl' . bin2hex(random_bytes(8)) . '!9x';
$make = static function (string $name, int $admin) use ($db, $site, $password): int {
    run($db, 'INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`, `createdAt`) VALUES (?, ?, 1, ?, ?, NOW())', 'ssii', ['Selftest ' . $name, $name . '@flt.invalid', $admin, $admin]);
    $id = (int) $db->insert_id;
    run($db, 'INSERT INTO `tblUserSites` (`siteID`, `userID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$site, $id, $admin]);
    run($db, 'DELETE FROM `tblLocalAccounts` WHERE `username` = ?', 's', ['flt-' . $name]);
    run($db, 'INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$id, 'flt-' . $name, password_hash($password, PASSWORD_DEFAULT)]);

    return $id;
};
$signIn = static function (?string $who) use ($http, $tokenOn, $jar, $password): void {
    @unlink($jar);
    if ($who === null) {
        return;
    }
    $token = $tokenOn($http('GET', '/login')['body']);
    $in = $http('POST', '/login', ['csrf_token' => $token, 'username' => 'flt-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("signing in as {$who} did not answer a redirect (HTTP {$in['status']})");
    }
};

$make('admin', 1);
$signIn('admin');
$shown = static function (string $body, string $words): int {
    return substr_count(html_entity_decode($body, ENT_QUOTES, 'UTF-8'), $words);
};
$post = static function (string $form, string $to, array $fields) use ($http, $tokenOn): void {
    $csrf = $tokenOn($http('GET', $form)['body']);
    $http('POST', $to, ['csrf_token' => $csrf] + $fields);
};

head('A. A page that printed nothing before');
$post('/announcements/manage', '/announcements/save', ['title' => 'Selftest flash', 'body' => 'Words.', 'priority' => 'normal', 'isPublished' => '1']);
$page = $http('GET', '/announcements/manage')['body'];
check('A1 a saved announcement says so', $shown($page, 'Announcement created.') === 1);
check('A2 and not again on the next load', $shown($http('GET', '/announcements/manage')['body'], 'Announcement created.') === 0);
$post('/announcements/manage', '/announcements/save', ['title' => '', 'body' => '', 'priority' => 'normal']);
$page = $http('GET', '/announcements/manage')['body'];
check('A3 a refused announcement says why', $shown($page, 'Title and body are required.') === 1);

head('A (continued). Announcements: what is typed, and what a list shows (P9)');
$post('/announcements/manage', '/announcements/save', ['title' => '', 'body' => 'Words I spent an hour on.', 'priority' => 'normal']);
$page = $http('GET', '/announcements/manage?edit=0')['body'];
check('A4 a refused announcement comes back with the words still in it', str_contains($page, 'Words I spent an hour on.</textarea>'));
check('A5 and only once', str_contains($http('GET', '/announcements/manage?edit=0')['body'], 'Words I spent an hour on.') === false);
$post('/announcements/manage', '/announcements/save', ['title' => 'Selftest flash', 'body' => '**Join us** at 6pm.', 'priority' => 'normal', 'isPublished' => '1']);
$list = $http('GET', '/announcements')['body'];
check('A6 the list shows the words without the markdown marks', str_contains($list, 'Join us at 6pm.') && str_contains($list, '**Join') === false);

head('B. A page that prints its own copy');
$post('/directory/my-settings', '/directory/save', ['displayBio' => 'Selftest']);
$page = $http('GET', '/directory/my-settings')['body'];
check('B1 a saved directory entry says so, once', $shown($page, 'Your directory entry was saved.') === 1);
$post('/directory/my-settings', '/directory/save', ['latitude' => 'not a number', 'longitude' => 'x']);
$page = $http('GET', '/directory/my-settings')['body'];
$alerts = preg_match_all('#class="alert alert-danger#', $page);
check('B2 a refused one shows one message, not two', $alerts === 1, (string) $alerts);

head('C. The invitations list');
$csrf = $tokenOn($http('GET', '/invites/new')['body']);
$http('POST', '/invites/save', ['csrf_token' => $csrf, 'emails' => 'not-an-address', 'role' => 'user', 'expiryDays' => '7']);
$page = $http('GET', '/invites/new')['body'] . $http('GET', '/invites')['body'];
check('C1 an invitation refusal is shown once across the pages that follow', preg_match_all('#alert alert-(danger|warning)#', $page) === 1);

// =============================================================================
// D. A sample of the pages that used to print their own copy (#1263, A11 and M22)
// =============================================================================
head('D. Converted pages: one message, with a role');
$sessionDir = $child . $sep . 'sessions';
/**
 * Leaves a message in the signed-in browser's session file, the way a handler
 * does before it redirects. The server runs with the default session format,
 * which is "name|serialised value" one after another, so an entry can be added
 * to the end of the file between two requests.
 */
$leave = static function (string $text, string $type) use ($jar, $sessionDir): bool {
    if (is_file($jar) === false || preg_match('/PHPSESSID\s+(\S+)/', (string) file_get_contents($jar), $mm) !== 1) {
        return false;
    }
    $file = $sessionDir . DIRECTORY_SEPARATOR . 'sess_' . $mm[1];
    if (is_file($file) === false) {
        return false;
    }
    $add = 'flash_msg|' . serialize($text) . 'flash_type|' . serialize($type);
    // Take any message the file already holds out first, so there is only one.
    $old = preg_replace('/flash_msg\|s:\d+:"(?:[^"\\\\]|\\\\.)*";flash_type\|s:\d+:"[^"]*";/', '', (string) file_get_contents($file));

    return file_put_contents($file, $old . $add) !== false;
};
$boxesIn = static function (string $body): array {
    preg_match_all('#<div class="alert alert-(\w+)" data-portal-flash role="(\w+)">#', $body, $m, PREG_SET_ORDER);

    return $m;
};
$samples = [
    '/assets/categories', '/giving/give', '/admin/hymns', '/small-groups', '/leadership', '/newsletter',
    '/expenses/submit', '/admin/settings/attendance', '/admin/integrations/zoom', '/admin/photos/albums',
    '/admin/departments', '/admin/groups', '/admin/translation', '/venues/settings', '/projects/manage',
    '/tasks', '/discipleship', '/admin/discipleship/pathways', '/admin/integrations/webhooks', '/assets',
    '/account/sms', '/admin/sms', '/invites', '/attendance/manage', '/admin/erasure',
];
$words = 'Selftest message ' . bin2hex(random_bytes(3));
$checked = 0;
$skipped = [];
foreach ($samples as $path) {
    $leave($words, 'success');
    $res = $http('GET', $path);
    if ($res['status'] !== 200) {
        $skipped[] = $path . ' (' . $res['status'] . ')';
        continue;
    }
    $checked++;
    $boxes = $boxesIn($res['body']);
    check('D1 ' . $path . ' shows the message exactly once, in the shared box',
        $shown($res['body'], $words) === 1 && count($boxes) === 1, 'words ' . $shown($res['body'], $words) . ', boxes ' . count($boxes));
    check('D2 ' . $path . ' good news is a status', count($boxes) === 1 && $boxes[0][2] === 'status', json_encode($boxes));
}
check('D3 enough of the sample answered to mean something (' . $checked . ' of ' . count($samples) . ')', $checked >= 14, implode(', ', $skipped));
if ($skipped !== []) {
    echo '      not reached: ' . implode(', ', $skipped) . "\n";
}
$leave($words, 'danger');
$res = $http('GET', '/assets/categories');
$boxes = $boxesIn($res['body']);
check('D4 a refusal is an alert', count($boxes) === 1 && $boxes[0][1] === 'danger' && $boxes[0][2] === 'alert', json_encode($boxes));
check('D5 and it is gone on the next load', $shown($http('GET', '/assets/categories')['body'], $words) === 0);

head('D (continued). The test can see a second copy (planted in the throwaway copy of web/)');
$planted = $child . $sep . 'web' . $sep . '_apps' . $sep . 'assets' . $sep . 'categories.php';
$original = (string) file_get_contents($planted);
// A page that prints its OWN copy as well: it reads the message after the
// header has printed the shared one would be the old shape, so read it BEFORE.
$twin = str_replace(
    "require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';",
    "\$ownCopy = (string) (\$_SESSION['flash_msg'] ?? '');\nrequire PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';\n"
    . "if (\$ownCopy !== '') { echo '<div class=\"alert alert-info\">' . htmlspecialchars(\$ownCopy, ENT_QUOTES, 'UTF-8') . '</div>'; }",
    $original,
    $replaced
);
check('D6 the plant went in', $replaced === 1 && $twin !== $original);
file_put_contents($planted, $twin);
$leave($words, 'success');
$res = $http('GET', '/assets/categories');
$count = $shown($res['body'], $words);
// The same measure D1 uses: it must read this as TWO and so fail a real page.
check('D7 the measure sees two copies of the words', $count === 2, (string) $count);
check('D8 so the test D1 asks of every page would fail on it, and the second copy has no role',
    ($count === 1 && count($boxesIn($res['body'])) === 1) === false && str_contains($res['body'], '<div class="alert alert-info">') === true);
file_put_contents($planted, $original);
$leave($words, 'success');
check('D9 the plant is out again and the page is back to one', $shown($http('GET', '/assets/categories')['body'], $words) === 1);

run($db, "DELETE FROM `tblAnnouncements` WHERE `title` = 'Selftest flash'");

echo "\n" . ($failed === 0 ? "PASS — {$passed} passed, 0 failed\n" : "FAIL — {$passed} passed, {$failed} failed\n");
exit($failed === 0 ? 0 : 1);
