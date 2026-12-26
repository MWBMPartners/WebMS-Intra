<?php
// Path: tools/organisation-logo-selftest.php
/**
 * -----------------------------------------------------------------------------
 * An organisation's logo, and its name typed once 🖼️🧪
 * -----------------------------------------------------------------------------
 * REAL MySQL and PHP's built-in web server, driving Admin, Organisations, the
 * sign-in page and the public address `brand/logo`.
 *
 *  A. A PNG uploaded there is stored, shown on the sign-in page to somebody
 *     who is not signed in, and served to them byte for byte.
 *  B. An SVG, a text file named .png and a file over 2 MB are refused with the
 *     reason, nothing is stored, and what was typed comes back.
 *  C. A made-up name, a file lying in the folder that no organisation names,
 *     and a path are all "not found".
 *  D. A save that does not touch the logo keeps it (an uploaded one and a path
 *     typed before uploads existed); "Use the standard logo" clears it.
 *  E. One organisation: a changed name is written to `site.name` too, and a
 *     save that does not change the name leaves `site.name` alone.
 *  F. Two organisations: a changed name leaves `site.name` alone, and each
 *     organisation's logo works signed out at that organisation's address.
 *  G. "Logo only" in the top bar: stored only as one of its two values, kept
 *     by a save that does not send it, and drawn only while the organisation
 *     has a logo of its own. (What the browser does when the picture fails to
 *     load is script, and this test does not run script.)
 *  H. The copyright line in the footer (#1225): the organisation's name while
 *     no copyright name has been typed (empty, or the word the install script
 *     used to store), following a rename; a typed one is always kept.
 *
 * The harness is the one tools/last-admin-selftest.php uses.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… [SELFTEST_DB_PASS=…] \
 *         [SELFTEST_WEB_PORT=9978] php tools/organisation-logo-selftest.php
 *         The database must already hold web/_sql/full_schema.sql. It changes
 *         organisation 1, `site.name` and the two multisite settings, and puts
 *         them back. Its made-up person is number 971801.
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

const OL_ADA = 971801; // a global administrator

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
$child = sys_get_temp_dir() . $sep . 'organisation-logo-' . bin2hex(random_bytes(6));
$state['child'] = $child;
register_shutdown_function(static function () use (&$state): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
    }
    if ($state['child'] !== null && is_file($state['child'] . DIRECTORY_SEPARATOR . 'organisation-logo.marker') === true) {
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
file_put_contents($child . $sep . 'organisation-logo.marker', 'made by tools/organisation-logo-selftest.php');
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
// Written by tools/organisation-logo-selftest.php for ONE run. Test only.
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

$port = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9978;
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
        '-d', 'upload_max_filesize=8M', '-d', 'post_max_size=10M', '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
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
$http = static function (string $method, string $path, array $post = [], array $headers = []) use ($port, $jar): array {
    $handle = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 90, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        // With a file in it the form is sent as multipart, the way a browser sends it.
        $hasFile = array_filter($post, static fn ($v): bool => $v instanceof CURLFile) !== [];
        curl_setopt($handle, CURLOPT_POSTFIELDS, $hasFile === true ? $post : http_build_query($post));
    }
    $raw = curl_exec($handle);
    if ($raw === false) {
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($handle)];
    }
    $headSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);

    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S+)\s*$/mi', substr((string) $raw, 0, $headSize), $mm) === 1 ? $mm[1] : '',
        'headers'  => substr((string) $raw, 0, $headSize),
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
$siteBefore = rows($db, 'SELECT * FROM `tblSites` WHERE `siteID` = 1')[0] ?? null;
if ($siteBefore === null) {
    refuse('there is no organisation 1');
}
$settingKeys = ['site.name', 'multisite.enabled', 'multisite.detectionMode'];
$settingsBefore = [];
foreach ($settingKeys as $key) {
    $settingsBefore[$key] = rows($db, 'SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key])[0]['settingValue'] ?? null;
}
$setting = static function (string $key, ?string $value) use ($db): void {
    if ($value === null) {
        run($db, 'DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);

        return;
    }
    run($db, 'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, ?, ?, ?, 0) '
        . 'ON DUPLICATE KEY UPDATE `settingValue` = ?', 'ssss', [$key, $value, $value, $value]);
};
$portalName = static function () use ($db): string {
    return (string) (rows($db, "SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'site.name' AND `siteID` IS NULL")[0]['settingValue'] ?? '');
};
$otherSite = 0;
$wipe = static function () use ($db): void {
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach (rows($db, "SELECT c.`TABLE_NAME` AS `t` FROM `information_schema`.`COLUMNS` c JOIN `information_schema`.`TABLES` t "
            . "ON t.`TABLE_SCHEMA` = c.`TABLE_SCHEMA` AND t.`TABLE_NAME` = c.`TABLE_NAME` AND t.`TABLE_TYPE` = 'BASE TABLE' "
            . "WHERE c.`TABLE_SCHEMA` = DATABASE() AND c.`COLUMN_NAME` = 'userID'") as $row) {
            run($db, 'DELETE FROM `' . $row['t'] . '` WHERE `userID` = ' . OL_ADA);
        }
        run($db, "DELETE FROM `tblLocalAccounts` WHERE `username` = 'ol-ada'");
        run($db, "DELETE FROM `tblSites` WHERE `siteKey` = 'ol-other'");
    } finally {
        $db->query('SET FOREIGN_KEY_CHECKS = 1');
    }
};
register_shutdown_function(static function () use ($db, $wipe, $setting, $settingsBefore, $siteBefore): void {
    try {
        $wipe();
        foreach ($settingsBefore as $key => $value) {
            $setting($key, $value);
        }
        run($db, 'UPDATE `tblSites` SET `headerLogoOnly` = ? WHERE `siteID` = 1', 'i', [(int) $siteBefore['headerLogoOnly']]);
        run($db, 'UPDATE `tblSites` SET `logoDarkPath` = NULL WHERE `siteID` = 1');
        run($db, 'UPDATE `tblSites` SET `siteName` = ?, `logoPath` = ?, `copyrightOrg` = ?, `timezone` = ?, `faviconPath` = ?, `primaryColor` = ? WHERE `siteID` = 1',
            'ssssss', [$siteBefore['siteName'], $siteBefore['logoPath'], $siteBefore['copyrightOrg'], $siteBefore['timezone'], $siteBefore['faviconPath'], $siteBefore['primaryColor']]);
    } catch (Throwable $e) {
        echo "  ! the clean-up could not finish ({$e->getMessage()})\n";
    }
});
$wipe();
$setting('multisite.enabled', 'false');
$setting('site.name', 'Before The Test');
run($db, "UPDATE `tblSites` SET `siteName` = 'Before The Test', `timezone` = 'Europe/London', `logoPath` = '/assets/images/logo.svg', `logoDarkPath` = NULL, `headerLogoOnly` = 0 WHERE `siteID` = 1");

$password = 'Ol' . bin2hex(random_bytes(8)) . '!9x';
run($db, "INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`, `createdAt`) VALUES (?, 'Selftest ada', 'ada@ol.invalid', 1, 1, 1, NOW())", 'i', [OL_ADA]);
run($db, 'INSERT INTO `tblUserSites` (`siteID`, `userID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (1, ?, 1, 1, 0)', 'i', [OL_ADA]);
run($db, "INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, 'ol-ada', ?, 1)", 'is', [OL_ADA, password_hash($password, PASSWORD_DEFAULT)]);

$signIn = static function () use ($http, $tokenOn, $jar, $password): void {
    @unlink($jar);
    $token = $tokenOn($http('GET', '/login')['body']);
    $in = $http('POST', '/login', ['csrf_token' => $token, 'username' => 'ol-ada', 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("signing in did not answer a redirect (HTTP {$in['status']})");
    }
};
/** Ask as somebody who is not signed in, without losing the administrator's session. */
$signedOut = static function (string $path) use ($http, $jar): array {
    $kept = is_file($jar) === true ? (string) file_get_contents($jar) : null;
    @unlink($jar);
    $answer = $http('GET', $path);
    @unlink($jar);
    if ($kept !== null) {
        file_put_contents($jar, $kept);
    }

    return $answer;
};
$row = static function (int $id) use ($db): array {
    return rows($db, 'SELECT `siteName`, `logoPath`, `copyrightOrg` FROM `tblSites` WHERE `siteID` = ?', 'i', [$id])[0] ?? [];
};
/** Post the Edit box for one organisation; returns the Organisations page as it is shown afterwards. */
$save = static function (int $id, array $fields, ?CURLFile $file = null) use ($http, $tokenOn, $db): string {
    $now  = rows($db, 'SELECT `siteName`, `siteKey`, `copyrightOrg` FROM `tblSites` WHERE `siteID` = ?', 'i', [$id])[0];
    $csrf = $tokenOn($http('GET', '/admin/sites')['body']);
    $post = $fields + ['csrf_token' => $csrf, 'siteID' => (string) $id, 'siteName' => (string) $now['siteName'], 'siteKey' => (string) $now['siteKey'],
        'hostPattern' => '', 'faviconPath' => '', 'primaryColor' => '#5e6ad2', 'copyrightOrg' => (string) $now['copyrightOrg'],
        'timezone' => 'Europe/London', 'isActive' => '1'];
    if ($file !== null) {
        $post['logoFile'] = $file;
    }
    $http('POST', '/admin/sites/save', $post);

    return html_entity_decode($http('GET', '/admin/sites')['body'], ENT_QUOTES, 'UTF-8');
};
$folder = $child . $sep . 'web' . $sep . '_uploads' . $sep . 'brand';
$stored = static function () use ($folder): array {
    return is_dir($folder) === true ? array_values(array_diff(scandir($folder) ?: [], ['.', '..'])) : [];
};
$fixture = static function (string $name, string $bytes) use ($child, $sep): CURLFile {
    file_put_contents($child . $sep . $name, $bytes);

    // The type claimed here is deliberately the same innocent one every time:
    // the portal must read the file, not believe the sender.
    return new CURLFile($child . $sep . $name, 'image/png', $name);
};
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$nameOf = static function (string $logoPath): string {
    return preg_match('/\Aupload:([a-f0-9]{32}\.(png|jpg|webp))\z/', $logoPath, $m) === 1 ? $m[1] : '';
};

$signIn();

head('A. An uploaded logo, shown to somebody who is not signed in');
$page = $http('GET', '/admin/sites')['body'];
// The logo boxes moved to their own Logos page (D-252); the list now only links to it.
check('A0 the list links to the Logos page and has no typed Logo Path box', str_contains($page, '/admin/sites/logos')
    && str_contains($page, 'name="logoPath"') === false);
check('A1 the favicon box is under Advanced', preg_match('#<summary>Advanced</summary>.*?name="faviconPath".*?</details>#s', $page) === 1);
check('A2 with one organisation the page says the name is also the portal\'s name', str_contains($page, 'you only type it once'));
$page = $save(1, [], $fixture('our logo.png', $png));
$name = $nameOf((string) $row(1)['logoPath']);
check('A3 the organisation now holds an uploaded logo under a random name', $name !== '' && str_contains($page, 'updated successfully'), (string) json_encode($row(1)));
check('A4 the file is in _uploads/brand, unchanged', $name !== '' && $stored() === [$name] && file_get_contents($folder . $sep . $name) === $png);
check('A5 the Organisations page has its address for the preview', $name !== '' && str_contains($page, $name));
$login = $signedOut('/login');
check('A6 the sign-in page, signed out, shows it', $login['status'] === 200 && $name !== '' && str_contains($login['body'], 'brand/logo?f=' . $name), substr($login['body'], 0, 300));
$pic = $signedOut('/brand/logo?f=' . $name);
check('A7 and its address answers signed out with the same bytes', $pic['status'] === 200 && $pic['body'] === $png, $pic['status'] . ' ' . $pic['location']);
check('A8 as a PNG, with nosniff', preg_match('#^Content-Type:\s*image/png\s*$#mi', $pic['headers']) === 1
    && preg_match('#^X-Content-Type-Options:\s*nosniff\s*$#mi', $pic['headers']) === 1, $pic['headers']);

head('B. Files that cannot be a logo');
$svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>';
$before = $row(1);
$page = $save(1, ['copyrightOrg' => 'Typed And Kept'], $fixture('evil.svg', $svg));
check('B1 an SVG is refused with the reason', str_contains($page, 'An SVG file cannot be used as the logo'), substr(strip_tags($page), 0, 400));
check('B2 nothing was stored or changed', $row(1) === $before && $stored() === [$name]);
check('B3 and the box comes back with what was typed', str_contains($page, 'id="formRefusal"') && str_contains($page, '"copyrightOrg":"Typed And Kept"'));
$page = $http('GET', '/admin/sites')['body'];
check('B4 once only: the next visit does not reopen it', str_contains($page, 'Typed And Kept') === false);
// Two tabs: the second holds the token the first tab's save has used up.
$stale = $tokenOn($http('GET', '/admin/sites')['body']);
$save(1, ['copyrightOrg' => 'Saved From The First Tab']);
$http('POST', '/admin/sites/save', ['csrf_token' => $stale, 'siteID' => '1', 'copyrightOrg' => 'Typed In The Second Tab']);
$page = $http('GET', '/admin/sites')['body'];
check('B4b a save from a second tab changes nothing and keeps what was typed (#1227)', str_contains($page, '"copyrightOrg":"Typed In The Second Tab"')
    && str_contains($page, 'What you typed is still in the box; press Save again.') && $row(1)['copyrightOrg'] === 'Saved From The First Tab');
$http('POST', '/admin/sites/save', ['csrf_token' => 'wrong', 'siteID' => '1', 'copyrightOrg' => 'Planted By Another Website'], ['Sec-Fetch-Site: cross-site']);
$page = $http('GET', '/admin/sites')['body'];
check('B4c a request another website sent fills nothing into the box', str_contains($page, 'Planted By Another Website') === false);
$before = $row(1);
$page = $save(1, [], $fixture('notes.png', "just some words, not a picture\n"));
check('B5 a text file called .png is refused', str_contains($page, 'is not a PNG, JPEG or WebP picture') && $row(1) === $before && $stored() === [$name]);
$page = $save(1, [], $fixture('huge.png', $png . str_repeat("\0", 2097153)));
check('B6 a file over 2 MB is refused', str_contains($page, 'too big') && $row(1) === $before && $stored() === [$name]);
$page = $save(1, ['useStandardLogo' => '1'], $fixture('both.png', $png));
check('B7 a file AND "use the standard logo" is refused', str_contains($page, 'Do one or the other') && $row(1) === $before && $stored() === [$name]);
$page = $save(1, ['timezone' => 'Nowhere/Nothing'], $fixture('good.png', $png));
check('B8 a refusal for another reason leaves no orphan file behind', str_contains($page, 'Nothing was saved') && $row(1) === $before && $stored() === [$name]);

head('C. Only a logo an organisation really holds is served');
check('C1 a made-up name is not found', $signedOut('/brand/logo?f=' . str_repeat('a', 32) . '.png')['status'] === 404);
$stray = str_repeat('b', 32) . '.png';
file_put_contents($folder . $sep . $stray, $png);
check('C2 a file lying in the folder that no organisation names is not found', $signedOut('/brand/logo?f=' . $stray)['status'] === 404);
unlink($folder . $sep . $stray);
check('C3 a path is not found', $signedOut('/brand/logo?f=' . rawurlencode('../../_auth_keys/enc.key'))['status'] === 404);
check('C4 a list instead of a name is not found', $signedOut('/brand/logo?f[]=' . $name)['status'] === 404);
check('C5 no name at all is not found', $signedOut('/brand/logo')['status'] === 404);

head('D. A save that does not touch the logo keeps it');
$save(1, ['copyrightOrg' => 'Something Else']);
check('D1 an unrelated save keeps the uploaded logo', $row(1)['copyrightOrg'] === 'Something Else' && $nameOf((string) $row(1)['logoPath']) === $name);
$save(1, ['logoPath' => '/assets/images/somebody-else.svg']);
check('D2 a posted logoPath is not believed', $nameOf((string) $row(1)['logoPath']) === $name);
run($db, "UPDATE `tblSites` SET `logoPath` = '/assets/images/typed-long-ago.svg' WHERE `siteID` = 1");
$save(1, ['copyrightOrg' => 'Third']);
check('D3 an unrelated save keeps a path typed before uploads existed', $row(1)['logoPath'] === '/assets/images/typed-long-ago.svg');
check('D4 and the sign-in page still shows that path', str_contains($signedOut('/login')['body'], '/assets/images/typed-long-ago.svg'));
check('D5 a replaced logo is no longer served', $signedOut('/brand/logo?f=' . $name)['status'] === 404);
$page = $save(1, ['useStandardLogo' => '1']);
check('D6 "Use the standard logo" puts the standard logo back', $row(1)['logoPath'] === '/assets/images/logo.svg' && str_contains($page, 'updated successfully'));
run($db, "UPDATE `tblSites` SET `logoPath` = ? WHERE `siteID` = 1", 's', ['upload:' . str_repeat('c', 32) . '.png']);
$login = $signedOut('/login')['body'];
check('D7 a stored logo whose file has gone shows the standard logo, not a broken picture', str_contains($login, str_repeat('c', 32)) === false && str_contains($login, '<img src="/assets/'));
run($db, "UPDATE `tblSites` SET `logoPath` = '/assets/images/logo.svg' WHERE `siteID` = 1");

head('E. One organisation: the name is typed once');
$setting('site.name', 'Set On Purpose');
$save(1, ['copyrightOrg' => 'Fourth']);
check('E1 a save that does not change the name leaves the portal\'s name alone', $portalName() === 'Set On Purpose');
$save(1, ['siteName' => 'St Selftest Church']);
check('E2 a changed name changes the organisation', $row(1)['siteName'] === 'St Selftest Church');
check('E3 and the portal\'s name with it', $portalName() === 'St Selftest Church', $portalName());
check('E4 which the sign-in page then shows', str_contains($signedOut('/login')['body'], 'St Selftest Church'));

head('G. Logo only, or logo and name, in the top bar');
$brand = static function () use ($http): string {
    preg_match('#<a class="navbar-brand.*?</a>#s', $http('GET', '/admin/sites')['body'], $m);

    return $m[0] ?? '';
};
$choice = static fn (): int => one($db, 'SELECT `headerLogoOnly` FROM `tblSites` WHERE `siteID` = 1');
$box = $http('GET', '/admin/sites')['body'];
check('G0 the Logos page offers the uploads for every shape and look', str_contains($http('GET', '/admin/sites/logos?site=1')['body'], 'name="logo[square][normal]"'));
check('G1 logo and name is the default', $choice() === 0 && str_contains($brand(), 'alt=""') && str_contains($brand(), ' hidden>') === false);
$save(1, ['headerBrand' => 'logo']);
check('G2 "Logo only" is stored', $choice() === 1);
check('G3 with no logo of its own the name still shows', $brand() !== '' && str_contains($brand(), 'logo-only') === false && str_contains($brand(), ' hidden>') === false, $brand());
$save(1, [], $fixture('header.png', $png));
$html = $brand();
check('G4 with a logo the bar shows the picture, named by its alt text', str_contains($html, 'portal-navbar-brand-logo-only') && str_contains($html, 'alt="St Selftest Church"'), $html);
check('G5 and the visible name is hidden, so it is not read twice', preg_match('#<span class="portal-navbar-name[^"]*" hidden>#', $html) === 1, $html);
check('G6 a save that does not send the choice keeps it', $choice() === 1);
$page = $save(1, ['headerBrand' => 'name-only', 'copyrightOrg' => 'Must Not Land']);
check('G7 any other value is refused and nothing is saved', str_contains($page, 'Nothing was saved') && $choice() === 1 && $row(1)['copyrightOrg'] !== 'Must Not Land');
run($db, "UPDATE `tblSites` SET `logoPath` = ? WHERE `siteID` = 1", 's', ['upload:' . str_repeat('d', 32) . '.png']);
check('G8 an uploaded logo whose file has gone shows the name', str_contains($brand(), 'logo-only') === false && str_contains($brand(), ' hidden>') === false);
run($db, "UPDATE `tblSites` SET `logoPath` = '/assets/images/logo.svg' WHERE `siteID` = 1");
$save(1, ['headerBrand' => 'both']);
check('G9 "Logo and name" puts it back', $choice() === 0);

head('H. Whose name is in the copyright line');
$foot = static function () use ($http): string {
    preg_match('#<footer class="portal-footer">.*?</footer>#s', $http('GET', '/admin/sites')['body'], $m);

    return preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($m[0] ?? '', ENT_QUOTES, 'UTF-8'))) ?? '';
};
$holds = static function (?string $value) use ($db): void {
    run($db, 'UPDATE `tblSites` SET `copyrightOrg` = ? WHERE `siteID` = 1', 's', [$value]);
};
$schema = (string) file_get_contents($repo . $sep . 'web' . $sep . '_sql' . $sep . 'full_schema.sql');
check('H0 the install script seeds no copyright name for the first organisation', str_contains($schema, "SELECT 1, 'Portal', 'default', NULL, 'UTC'"));
$holds(null);
check('H1 with none stored the footer names the organisation', str_contains($foot(), 'St Selftest Church.'), $foot());
$holds('Organisation');
check('H2 with the old placeholder stored it names the organisation', str_contains($foot(), 'St Selftest Church.') && str_contains($foot(), 'Organisation.') === false, $foot());
$holds('');
check('H3 with an empty one it names the organisation, not the publisher', str_contains($foot(), 'St Selftest Church.') && str_contains($foot(), 'MWBM') === false, $foot());
$holds(null);
$save(1, ['siteName' => 'St Renamed Church', 'copyrightOrg' => '']);
check('H4 a rename is followed', str_contains($foot(), 'St Renamed Church.'), $foot());
$save(1, ['copyrightOrg' => 'Renamed Trustees Ltd']);
check('H5 a typed copyright name is shown', str_contains($foot(), 'Renamed Trustees Ltd.'), $foot());
$save(1, ['siteName' => 'St Selftest Church']);
check('H6 and kept through a rename', str_contains($foot(), 'Renamed Trustees Ltd.'), $foot());
$migration = (string) file_get_contents($repo . $sep . 'web' . $sep . '_sql' . $sep . '330_copyright_placeholder.sql');
$runMigration = static function () use ($db, $migration): void {
    $db->multi_query($migration);
    do {
        $r = $db->store_result();
        if ($r instanceof mysqli_result) {
            $r->free();
        }
    } while ($db->more_results() && $db->next_result());
};
$runMigration();
check('H7 the upgrade leaves a typed name alone', $row(1)['copyrightOrg'] === 'Renamed Trustees Ltd');
$holds('Organisation');
$runMigration();
$once = $row(1)['copyrightOrg'];
$runMigration();
check('H8 the upgrade empties the placeholder, and is safe to run twice', $once === null && $row(1)['copyrightOrg'] === null);

head('I. The logo in dark mode');
$images = $repo . $sep . 'web' . $sep . 'public_html' . $sep . 'assets' . $sep . 'images';
$builtIn = array_merge([$images . $sep . 'logo.svg'], glob($images . $sep . 'brandkit' . $sep . 'assets' . $sep . '*' . $sep . 'logo.svg') ?: []);
$wrong = [];
$withoutColours = static fn (string $svg): string => (string) preg_replace('/stop-color="#[0-9a-f]{6}"/', '', $svg);
foreach ($builtIn as $file) {
    $dark = substr($file, 0, -4) . '-dark.svg';
    $made = is_file($dark) === true ? (string) file_get_contents($dark) : '';
    if ($made === '' || $withoutColours($made) !== $withoutColours((string) file_get_contents($file))
        || preg_match('/stop-color="#(23263a|8b90a0)"/', $made) === 1) {
        $wrong[] = $dark;
    }
}
check('I0 every built-in logo has a dark copy that differs only in its colours, with no dark lettering left', count($builtIn) >= 7 && $wrong === [], implode(', ', $wrong));
$login = $signedOut('/login')['body'];
check('I1 the sign-in page has the built-in logo for each theme',
    preg_match('#<img src="(/assets/images/[^"]*)logo\.svg" alt="[^"]+" class="portal-logo portal-logo-light mb-2"[^>]*><img src="\1logo-dark\.svg" alt="[^"]+" class="portal-logo portal-logo-dark mb-2"#', $login) === 1, substr($login, (int) strpos($login, '<img'), 500));
$html = $brand();
check('I2 the top of every page, with the name, shows the square emblem and not the wordmark', substr_count($html, '<img') === 1
    && preg_match('#<img src="/assets/images/[^"]*icon\.svg" alt="" width="28" height="28">#', $html) === 1
    && str_contains($html, 'logo.svg') === false && str_contains($html, 'logo-dark.svg') === false, $html);
$css = (string) file_get_contents($repo . $sep . 'web' . $sep . 'public_html' . $sep . 'assets' . $sep . 'css' . $sep . 'portal.css');
check('I3 the stylesheet picks between them by the theme in force', str_contains($css, '.portal-logo-dark { display: none !important; }')
    && str_contains($css, '[data-bs-theme="dark"] .portal-logo-light { display: none !important; }')
    && str_contains($css, '[data-bs-theme="dark"] .portal-logo-dark { display: inline-block !important; }')
    && str_contains($css, '[data-bs-theme="dark"] img.portal-logo-backing'));
check('I4 the Logos page offers a logo for dark backgrounds', str_contains($http('GET', '/admin/sites/logos?site=1')['body'], '[dark]'));
$darkOf = static function () use ($db): ?string {
    $v = rows($db, 'SELECT `logoDarkPath` FROM `tblSites` WHERE `siteID` = 1')[0]['logoDarkPath'];

    return $v === null ? null : (string) $v;
};
$save(1, [], $fixture('ours.png', $png));
$lightName = $nameOf((string) $row(1)['logoPath']);
$login = $signedOut('/login')['body'];
check('I5 an uploaded logo with no dark one is shown once, on the light backing', $lightName !== ''
    && substr_count($login, 'brand/logo?f=') === 1 && str_contains($login, 'portal-logo-backing') && str_contains($login, 'logo-dark.svg') === false);
$html = $brand();
check('I5b beside the name, an uploaded logo keeps its own shape', str_contains($html, 'brand/logo?f=' . $lightName) && str_contains($html, 'portal-navbar-logo-own')
    && str_contains($html, 'width="28"') === false
    && preg_match('#img\.portal-navbar-logo-own \{\s*height: 1\.75rem;\s*width: auto;\s*max-width: 6rem;\s*object-fit: contain;#', $css) === 1, $html);
$held = $stored();
$page = $save(1, ['logoDarkFile' => $fixture('evil-dark.svg', $svg), 'copyrightOrg' => 'Must Not Land']);
check('I6 an SVG as the dark logo is refused and nothing is saved', str_contains($page, 'The logo for dark backgrounds: ')
    && $darkOf() === null && $stored() === $held && $row(1)['copyrightOrg'] !== 'Must Not Land');
$page = $save(1, ['logoDarkFile' => $fixture('words-dark.png', "not a picture\n")]);
check('I7 so is a text file called .png', str_contains($page, 'is not a PNG, JPEG or WebP picture') && $darkOf() === null && $stored() === $held);
$page = $save(1, ['logoDarkFile' => $fixture('dark.png', $png), 'removeDarkLogo' => '1']);
check('I8 a file and "remove" together are refused', str_contains($page, 'Do one or the other') && $darkOf() === null && $stored() === $held);
$page = $save(1, ['logoDarkFile' => $fixture('dark.png', $png), 'timezone' => 'Nowhere/Nothing']);
check('I9 a refusal for another reason leaves no orphan file behind', str_contains($page, 'Nothing was saved') && $darkOf() === null && $stored() === $held);
$page = $save(1, ['logoDarkFile' => $fixture('dark.png', $png)]);
$darkName = $nameOf((string) $darkOf());
check('I10 a PNG is stored as the dark logo, and the ordinary logo is kept', $darkName !== '' && $darkName !== $lightName
    && $nameOf((string) $row(1)['logoPath']) === $lightName && in_array($darkName, $stored(), true));
check('I11 its address answers somebody who is not signed in', $signedOut('/brand/logo?f=' . $darkName)['status'] === 200);
$login = $signedOut('/login')['body'];
check('I12 the sign-in page has both, and no backing', preg_match('#f=' . preg_quote($lightName, '#') . '" alt="[^"]+" class="portal-logo portal-logo-light#', $login) === 1
    && preg_match('#f=' . preg_quote((string) $darkName, '#') . '" alt="[^"]+" class="portal-logo portal-logo-dark#', $login) === 1
    && str_contains($login, 'portal-logo-backing') === false);
$save(1, ['headerBrand' => 'logo']);
$html = $brand();
check('I13 "Logo only" has both pictures, each named, and the name hidden', str_contains($html, 'portal-navbar-brand-logo-only')
    && substr_count($html, 'alt="St Selftest Church"') === 2 && str_contains($html, 'portal-logo-dark')
    && preg_match('#<span class="portal-navbar-name[^"]*" hidden>#', $html) === 1, $html);
check('I14 an unrelated save kept the dark logo', $nameOf((string) $darkOf()) === $darkName);
$save(1, ['removeDarkLogo' => '1', 'headerBrand' => 'both']);
check('I15 "Remove the logo for dark backgrounds" removes it and nothing else', $darkOf() === null && $nameOf((string) $row(1)['logoPath']) === $lightName);
check('I16 and its address stops answering', $signedOut('/brand/logo?f=' . $darkName)['status'] === 404);
$save(1, ['logoDarkFile' => $fixture('dark2.png', $png)]);
$save(1, ['useStandardLogo' => '1']);
check('I17 "Use the standard logo" clears the dark one too', $darkOf() === null && $row(1)['logoPath'] === '/assets/images/logo.svg');
$migration = (string) file_get_contents($repo . $sep . 'web' . $sep . '_sql' . $sep . '331_logo_for_dark_backgrounds.sql');
$threw = '';
try {
    $runMigration();
    $runMigration();
} catch (Throwable $e) {
    $threw = $e->getMessage();
}
check('I18 the upgrade is safe to run where the column already exists', $threw === '', $threw);

head('F. Two organisations');
run($db, "INSERT INTO `tblSites` (`siteName`, `siteKey`, `timezone`, `isActive`) VALUES ('Selftest second organisation', 'ol-other', 'Europe/London', 1)");
$otherSite = (int) $db->insert_id;
run($db, 'INSERT INTO `tblUserSites` (`siteID`, `userID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, 1, 0)', 'ii', [$otherSite, OL_ADA]);
$setting('multisite.enabled', 'true');
$setting('multisite.detectionMode', 'session');
$setting('site.name', 'The Whole Installation');
$signIn();
$csrf = $tokenOn($http('GET', '/site/choose')['body']);
$http('POST', '/site/switch', ['csrf_token' => $csrf, 'site_id' => '1']);
check('F0 the page no longer says the name is also the portal\'s name', str_contains($http('GET', '/admin/sites')['body'], 'you only type it once') === false);
$save(1, ['siteName' => 'First Of Two']);
check('F1 a changed name changes the organisation', $row(1)['siteName'] === 'First Of Two');
check('F2 and leaves the portal\'s name alone', $portalName() === 'The Whole Installation', $portalName());
$save($otherSite, [], $fixture('second.png', $png));
$second = $nameOf((string) $row($otherSite)['logoPath']);
check('F3 the second organisation has a logo of its own', $second !== '');
check('F4 served signed out (sign-in session way)', $signedOut('/brand/logo?f=' . $second)['status'] === 200);
$setting('multisite.detectionMode', 'path');
$login = $signedOut('/ol-other/login');
check('F5 (address-prefix way) its sign-in page, signed out, shows it at its own address',
    $second !== '' && str_contains($login['body'], '/ol-other/brand/logo?f=' . $second), $login['status'] . ' ' . $login['location']);
$pic = $signedOut('/ol-other/brand/logo?f=' . $second);
check('F6 and that address answers signed out, past the members-only gate', $pic['status'] === 200 && $pic['body'] === $png, $pic['status'] . ' ' . $pic['location']);

echo "\n" . ($failed === 0 ? 'PASS' : 'FAIL') . " — {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
