<?php
// Path: tools/profile-photo-selftest.php
/**
 * -----------------------------------------------------------------------------
 * A member's own profile photo 📷🧪 (#798)
 * -----------------------------------------------------------------------------
 * REAL MySQL and PHP's built-in web server, on a throwaway copy of web/.
 * Uploads real pictures through the page and then looks at the file that was
 * stored, asks for it as each kind of person, and checks that replacing,
 * removing and erasing really delete the file.
 *
 * WHAT IT CANNOT PROVE: that the pages look right in a browser; that a real
 * web server's own upload limit behaves as PHP's here does; that a phone's
 * picture in a format this test did not make is cleaned.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… [SELFTEST_DB_PASS=…] \
 *         [SELFTEST_WEB_PORT=8990] php tools/profile-photo-selftest.php
 *         The database must already hold web/_sql/full_schema.sql. Needs gd
 *         and php-cgi.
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
foreach (['curl_init', 'proc_open', 'imagecreatetruecolor', 'imagejpeg', 'imagepng', 'imagewebp', 'finfo_open'] as $needed) {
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
$child = sys_get_temp_dir() . $sep . 'profile-photo-' . bin2hex(random_bytes(6));
$state['child'] = $child;
register_shutdown_function(static function () use (&$state): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
    }
    if ($state['child'] !== null && is_file($state['child'] . DIRECTORY_SEPARATOR . 'profile-photo.marker') === true) {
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
file_put_contents($child . $sep . 'profile-photo.marker', 'made by tools/profile-photo-selftest.php');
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
// Written by tools/profile-photo-selftest.php for ONE run. Test only.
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

$port = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 8990;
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
        '-d', 'upload_max_filesize=1M', '-d', 'post_max_size=8M', '-d', 'memory_limit=256M',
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
        // A file in the post must go as multipart, which curl does for an array.
        $hasFile = false;
        foreach ($post as $value) {
            $hasFile = $hasFile || $value instanceof CURLFile;
        }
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
        'body'     => substr((string) $raw, $headSize),
        'headers'  => substr((string) $raw, 0, $headSize),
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
    $ids = array_map(static fn (array $r): int => (int) $r['userID'], rows($db, "SELECT `userID` FROM `tblUsers` WHERE `emailAddress` LIKE '%@pph.invalid'"));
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
        run($db, "DELETE FROM `tblInvitation` WHERE `email` LIKE '%@pph.invalid'");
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

$password = 'Dc' . bin2hex(random_bytes(8)) . '!9x';
$make = static function (string $name, int $admin) use ($db, $site, $password): int {
    run($db, 'INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`, `createdAt`) VALUES (?, ?, 1, ?, ?, NOW())', 'ssii', ['Selftest ' . $name, $name . '@pph.invalid', $admin, $admin]);
    $id = (int) $db->insert_id;
    run($db, 'INSERT INTO `tblUserSites` (`siteID`, `userID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$site, $id, $admin]);
    run($db, 'DELETE FROM `tblLocalAccounts` WHERE `username` = ?', 's', ['pph-' . $name]);
    run($db, 'INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$id, 'pph-' . $name, password_hash($password, PASSWORD_DEFAULT)]);

    return $id;
};
$signIn = static function (?string $who) use ($http, $tokenOn, $jar, $password): void {
    @unlink($jar);
    if ($who === null) {
        return;
    }
    $token = $tokenOn($http('GET', '/login')['body']);
    $in = $http('POST', '/login', ['csrf_token' => $token, 'username' => 'pph-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("signing in as {$who} did not answer a redirect (HTTP {$in['status']})");
    }
};

// 🏢 A second organisation, so "somebody I share nothing with" can be made.
$otherSite = 9798;
run($db, 'DELETE FROM `tblSites` WHERE `siteID` = ?', 'i', [$otherSite]);
run($db, "INSERT INTO `tblSites` (`siteID`, `siteKey`, `siteName`, `hostPattern`, `isActive`) VALUES (?, 'pph-other', 'Selftest other', 'pph.invalid', 1)", 'i', [$otherSite]);
register_shutdown_function(static function () use ($db, $otherSite): void {
    run($db, 'DELETE FROM `tblSites` WHERE `siteID` = ?', 'i', [$otherSite]);
});

$boss  = $make('boss', 1);
$amy   = $make('amy', 0);
$ben   = $make('ben', 0);
$far   = $make('far', 0);
$both  = $make('both', 0);
run($db, 'UPDATE `tblUserSites` SET `siteID` = ? WHERE `userID` = ?', 'ii', [$otherSite, $far]);
run($db, 'INSERT INTO `tblUserSites` (`siteID`, `userID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, 0, 0)', 'ii', [$otherSite, $both]);
// An ordinary administrator of the organisation, not a global one.
$clerk = $make('clerk', 0);
run($db, 'UPDATE `tblUserSites` SET `isSiteAdmin` = 1 WHERE `userID` = ?', 'i', [$clerk]);
run($db, "UPDATE `tblUsers` SET `visibilityName` = 'members' WHERE `userID` IN (?, ?, ?, ?)", 'iiii', [$amy, $ben, $far, $both]);
$enabled = rows($db, "SELECT `settingValue` FROM `tblSettings` WHERE `siteID` IS NULL AND `settingKey` = 'directory.enabled'");
register_shutdown_function(static function () use ($db, $enabled): void {
    foreach ($enabled as $r) {
        run($db, "UPDATE `tblSettings` SET `settingValue` = ? WHERE `siteID` IS NULL AND `settingKey` = 'directory.enabled'", 's', [$r['settingValue']]);
    }
});
run($db, "UPDATE `tblSettings` SET `settingValue` = '1' WHERE `siteID` IS NULL AND `settingKey` = 'directory.enabled'");

$folder = $child . $sep . 'web' . $sep . '_uploads' . $sep . 'profile-photos';
/** The files in the photo folder. */
$files = static function () use ($folder): array {
    clearstatcache();

    return is_dir($folder) === true ? array_values(array_diff(scandir($folder), ['.', '..'])) : [];
};
$of = static function (int $id) use ($db): array {
    return rows($db, 'SELECT `displayPhoto`, `visibilityPhoto`, `avatarPath` FROM `tblUsers` WHERE `userID` = ?', 'i', [$id])[0];
};
$fileOf = static fn (int $id): string => $folder . $sep . basename((string) $of($id)['displayPhoto']);

// 🖼️ Pictures. Each carries a marker where a phone records the place.
$marker  = 'SELFTEST-HIDDEN-PLACE-51.5007';
$picture = static function (string $kind, int $shade = 90) use ($child, $sep, $marker): string {
    $image = imagecreatetruecolor(60, 40);
    imagefill($image, 0, 0, imagecolorallocate($image, $shade, 120, 200));
    $path = $child . $sep . 'pic-' . $shade . '.' . $kind;
    if ($kind === 'jpg') {
        imagejpeg($image, $path, 90);
        $raw  = (string) file_get_contents($path);
        $exif = "Exif\0\0MM\0*\0\0\0\x08\0\0\0\0\0\0" . $marker;
        file_put_contents($path, substr($raw, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($raw, 2));
    } elseif ($kind === 'png') {
        imagepng($image, $path);
        $raw   = (string) file_get_contents($path);
        $chunk = 'tEXt' . "Location\0" . $marker;
        $block = pack('N', strlen($chunk) - 4) . $chunk . pack('N', crc32($chunk));
        // After the signature and the header chunk (8 + 25 bytes).
        file_put_contents($path, substr($raw, 0, 33) . $block . substr($raw, 33));
    } else {
        imagewebp($image, $path, 90);
    }

    return $path;
};

$page  = static fn (string $path): string => $http('GET', $path)['body'];
$token = static fn (): string => $tokenOn($page('/account'));
$send  = static function (string $path, array $extra = []) use ($http, $token): array {
    return $http('POST', '/account/photo/save', ['csrf_token' => $token(), 'action' => 'upload'] + $extra
        + ['photo' => new CURLFile($path, 'application/octet-stream', 'photo.jpg')]);
};
$post = static function (array $fields) use ($http, $token): array {
    return $http('POST', '/account/photo/save', ['csrf_token' => $token()] + $fields);
};

head('A. The account page');
$signIn('amy');
$account = $page('/account');
preg_match('#<form[^>]*enctype="multipart/form-data"[^>]*>.*?</form>#s', $account, $m);
$form = $m[0] ?? '';
check('A1 the upload form asks "Who can see it?" next to the button', str_contains($form, 'Who can see it?') && str_contains($form, 'name="photo"'));
check('A2 and it starts at "Only me"', preg_match('#<option value="private" selected>Only me#', $form) === 1, $form);

head('B. Uploading');
$marked = $picture('jpg');
check('B0 the made-up picture really carries the marker', str_contains((string) file_get_contents($marked), $marker));
$r = $send($marked);
$after = $page('/account');
check('B1 the upload answers a redirect and says it was saved', $r['status'] === 302 && str_contains($after, 'Your photo has been saved'), $r['status'] . ' ' . $r['location']);
$amyFile = $fileOf($amy);
check('B2 the column names a random file in profile-photos', preg_match('#^profile-photos/[0-9a-f]{32}\.jpg$#', (string) $of($amy)['displayPhoto']) === 1 && is_file($amyFile));
check('B3 the hidden details are gone from the stored file', is_file($amyFile) && str_contains((string) file_get_contents($amyFile), $marker) === false
    && str_contains((string) file_get_contents($amyFile), 'Exif') === false);
check('B4 it starts as "Only me", and avatarPath is left alone', $of($amy)['visibilityPhoto'] === 'private' && $of($amy)['avatarPath'] === null);
// A page that draws no photo but the top bar's.
check('B5 the top bar now draws her own photo', str_contains($page('/help'), 'account/photo?id=' . $amy . '&amp;v='));
run($db, "UPDATE `tblUsers` SET `avatarPath` = 'https://lh3.googleusercontent.com/selftest-face' WHERE `userID` = ?", 'i', [$amy]);
$withSignInPicture = $page('/help');
check('B5b and her own photo is drawn instead of a sign-in picture', str_contains($withSignInPicture, 'account/photo?id=' . $amy . '&amp;v=') && str_contains($withSignInPicture, 'selftest-face') === false);
run($db, 'UPDATE `tblUsers` SET `avatarPath` = NULL WHERE `userID` = ?', 'i', [$amy]);

$kept = $of($amy)['displayPhoto'];
$script = $child . $sep . 'renamed.jpg';
file_put_contents($script, "<?php echo 'x'; ?>\n");
$send($script);
check('B6 a script renamed to .jpg is refused and nothing changes', str_contains($page('/account'), 'Only a JPEG, PNG or WebP') && $of($amy)['displayPhoto'] === $kept && count($files()) === 1);
$gif = $child . $sep . 'anim.gif';
imagegif(imagecreatetruecolor(5, 5), $gif);
$send($gif);
check('B7 a GIF is refused', str_contains($page('/account'), 'Only a JPEG, PNG or WebP') && $of($amy)['displayPhoto'] === $kept);
$broken = $child . $sep . 'broken.png';
file_put_contents($broken, substr((string) file_get_contents($picture('png', 33)), 0, 45));
$send($broken);
check('B8 a damaged picture that cannot be cleaned is refused', $of($amy)['displayPhoto'] === $kept && count($files()) === 1 && str_contains($page('/account'), 'Nothing was changed'));
$big = $child . $sep . 'big.jpg';
file_put_contents($big, (string) file_get_contents($marked) . str_repeat('z', 1536 * 1024));
$send($big);
check('B9 too large for the server is refused with the limit', str_contains($page('/account'), 'larger than 1 MB') && $of($amy)['displayPhoto'] === $kept);
$http('POST', '/account/photo/save', ['csrf_token' => 'wrong', 'action' => 'remove']);
check('B10 a wrong form token changes nothing', $of($amy)['displayPhoto'] === $kept && is_file($amyFile));
$r = $post(['action' => ['remove']]);
check('B11 a list posted as the action changes nothing', $r['status'] === 302 && $of($amy)['displayPhoto'] === $kept);

head('C. Replacing');
$send($picture('png', 40));
$png = $fileOf($amy);
check('C1 a PNG replaces it, with its hidden text removed', str_ends_with($png, '.png') && is_file($png) && str_contains((string) file_get_contents($png), $marker) === false);
check('C2 the old file is deleted', is_file($amyFile) === false && count($files()) === 1, implode(',', $files()));
$send($picture('webp', 70), ['seeWho' => 'members']);
$amyFile = $fileOf($amy);
check('C3 a WebP replaces it, and the choice sent with it is kept', str_ends_with($amyFile, '.webp') && is_file($amyFile) && count($files()) === 1 && $of($amy)['visibilityPhoto'] === 'members');
$send($marked);
$amyFile = $fileOf($amy);
check('C4 an upload that says nothing about who keeps the choice', $of($amy)['visibilityPhoto'] === 'members');
$post(['action' => 'visibility', 'seeWho' => 'public']);
check('C5 a posted "public" is stored as members', $of($amy)['visibilityPhoto'] === 'members');
$post(['action' => 'visibility', 'seeWho' => 'private']);
check('C6 "Only me" is saved', $of($amy)['visibilityPhoto'] === 'private');

// A big picture is stored small; one this server cannot open to shrink is refused.
$large = $child . $sep . 'large.jpg';
imagejpeg(imagecreatetruecolor(1600, 800), $large, 90);
$send($large);
$size = getimagesize($fileOf($amy));
check('C7 a large picture is stored with its longest side at 512', $size !== false && $size[0] === 512 && $size[1] === 256, json_encode($size));
check('C8 and the member is told it was made smaller', str_contains($page('/account'), 'made smaller, to 512'));
// Small as a file, but more pixels than the portal will open: the JPEG can
// still have its details left out, and cannot be shrunk.
$huge = $child . $sep . 'huge.jpg';
$raw  = (string) file_get_contents($large);
$sof  = (int) strpos($raw, "\xFF\xC0");
file_put_contents($huge, substr($raw, 0, $sof + 5) . pack('nn', 6000, 6000) . substr($raw, $sof + 9));
$before = $of($amy)['displayPhoto'];
$send($huge);
check('C9 a picture too large to shrink is refused, saying to choose a smaller one', $of($amy)['displayPhoto'] === $before && count($files()) === 1 && str_contains($page('/account'), 'Choose a smaller picture'));
// See-through parts survive the shrinking, in a palette PNG and a full-colour one.
$clearPng = static function (bool $palette) use ($child, $sep): string {
    $im = $palette === true ? imagecreate(1000, 200) : imagecreatetruecolor(1000, 200);
    if ($palette === true) {
        imagecolortransparent($im, imagecolorallocate($im, 0, 0, 0));
    } else {
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    }
    imagefilledrectangle($im, 0, 0, 499, 199, imagecolorallocate($im, 200, 0, 0));
    $path = $child . $sep . ($palette === true ? 'clear-palette.png' : 'clear-full.png');
    imagepng($im, $path);

    return $path;
};
/** [width, see-through on the empty half, see-through on the painted half] */
$alphas = static function (string $path): array {
    $im = imagecreatefrompng($path);
    $at = static fn (int $x): int => imagecolorsforindex($im, imagecolorat($im, $x, 50))['alpha'];

    return [imagesx($im), $at(450), $at(20)];
};
$send($clearPng(true));
check('C7b a see-through palette PNG stays see-through when made smaller', $alphas($fileOf($amy)) === [512, 127, 0], json_encode($alphas($fileOf($amy))));
$send($clearPng(false));
check('C7c as does a full-colour one', $alphas($fileOf($amy)) === [512, 127, 0], json_encode($alphas($fileOf($amy))));
// A server with no picture library says so, instead of blaming the picture.
$code = 'define("PORTAL_ROOT", ' . var_export($child . $sep . 'web', true) . ');'
    . 'spl_autoload_register(static function ($c) { require ' . var_export($child . $sep . 'web' . $sep . '_core' . $sep, true) . ' . substr($c, 12) . ".php"; });'
    . 'echo Portal\\Core\\ProfilePhoto::store(new mysqli(), 1, ' . var_export($marked, true) . ', 10, null)["message"];';
$noGd = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d disable_functions=imagecreatefromstring -r ' . escapeshellarg($code) . ' 2>&1');
check('C7d without a picture library the message says the server cannot process pictures', str_contains($noGd, 'this server cannot process pictures') && str_contains($noGd, 'Tell an administrator'), $noGd);

// A JPEG still carrying its "which way up" block was not redrawn, so drawing
// it now would store it on its side. Reaching that through the page needs a
// server short of memory, so the method is asked directly.
$shrink = new ReflectionMethod(\Portal\Core\ProfilePhoto::class, 'shrink');
check('C9b a JPEG still carrying a "which way up" block is not redrawn', $shrink->invoke(null, (string) file_get_contents($marked), 'image/jpeg') === null
    && $shrink->invoke(null, (string) file_get_contents($large), 'image/jpeg') !== null);
$send($marked);
$amyFile = $fileOf($amy);
$post(['action' => 'visibility', 'seeWho' => 'members']);
check('C10 choosing "Other members" says they can see it', str_contains($page('/account'), 'Other members can see your photo.'));
run($db, "UPDATE `tblUsers` SET `visibilityName` = 'private' WHERE `userID` = ?", 'i', [$amy]);
$post(['action' => 'visibility', 'seeWho' => 'members']);
$said = $page('/account');
check('C11 but not while the name is hidden', str_contains($said, 'Other members can see your photo.') === false && str_contains($said, 'other members do not see your photo'));
$mineHidden = $page('/directory/my-settings');
check('C12 nor does her directory page', str_contains($mineHidden, 'Other members can see your photo.') === false && str_contains($mineHidden, 'other members do not see your photo'));
check('C13 and the account card says why beside the question', str_contains($page('/account'), 'Your name is hidden in the Member Directory, so other members will not see your photo'));
$hiddenCopy = json_decode($page('/account/data-export'), true)['data']['profilePhoto']['whoCanSeeIt'] ?? '';
check('C14 nor does her data copy say others can see it', str_contains($hiddenCopy, 'other members do not see your photo'), $hiddenCopy);
run($db, "UPDATE `tblUsers` SET `visibilityName` = 'members' WHERE `userID` = ?", 'i', [$amy]);
check('C15 the hint goes when the name is shown', str_contains($page('/account'), 'Your name is hidden in the Member Directory') === false);
$post(['action' => 'visibility', 'seeWho' => 'private']);

head('D. Who is sent the file');
$address = '/account/photo?id=' . $amy;
$sent = static fn (): array => $http('GET', $address);
$own = $sent();
check('D1 the person is sent exactly the stored file', $own['status'] === 200 && $own['body'] === (string) file_get_contents($amyFile), (string) $own['status']);
check('D2 as private, not to be stored, with its type fixed',
    preg_match('/^Cache-Control:\s*private, no-store\s*$/mi', $own['headers']) === 1
    && preg_match('/^X-Content-Type-Options:\s*nosniff/mi', $own['headers']) === 1
    && preg_match('/^Content-Type:\s*image\/jpeg\s*$/mi', $own['headers']) === 1, $own['headers']);
$signIn(null);
$out = $sent();
$none = $http('GET', '/account/photo?id=999999999');
check('D3 signed out: sent to sign in, never the picture, the same as for no such person', $out['status'] === 302 && $none['status'] === 302 && str_contains($out['location'], 'login') && str_contains($out['body'], "\xFF\xD8") === false, $out['status'] . ' ' . $none['status']);
$signIn('ben');
check('D4 "Only me": another member is told not found', $sent()['status'] === 404);
check('D5 as is a number nobody holds, and a number that is not one', $http('GET', '/account/photo?id=999999999')['status'] === 404 && $http('GET', '/account/photo?id=abc')['status'] === 404 && $http('GET', '/account/photo?id[]=1')['status'] === 404);
$signIn('boss');
check('D6 an administrator may see it', $sent()['status'] === 200);
$signIn('clerk');
check('D6b so may the organisation\'s own administrator', $sent()['status'] === 200);
run($db, "UPDATE `tblUsers` SET `visibilityPhoto` = 'members' WHERE `userID` = ?", 'i', [$amy]);
$signIn('ben');
check('D7 "Other members": another member is sent it', $sent()['status'] === 200);
run($db, "UPDATE `tblUsers` SET `visibilityName` = 'private' WHERE `userID` = ?", 'i', [$amy]);
check('D8 but not while the name is hidden in the directory', $sent()['status'] === 404);
run($db, "UPDATE `tblUsers` SET `visibilityName` = 'members' WHERE `userID` = ?", 'i', [$amy]);
run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userID` = ?', 'i', [$amy]);
check('D9 a switched-off account shows none', $sent()['status'] === 404);
$signIn('boss');
check('D10 not even to an administrator', $sent()['status'] === 404);
run($db, 'UPDATE `tblUsers` SET `isActive` = 1 WHERE `userID` = ?', 'i', [$amy]);
// Removed from the organisation (the account itself stays on).
run($db, 'UPDATE `tblUserSites` SET `isActive` = 0 WHERE `userID` = ?', 'i', [$amy]);
$signIn('ben');
check('D15 removed from the organisation: not found for its members', $sent()['status'] === 404);
$signIn('clerk');
check('D16 and for its administrator', $sent()['status'] === 404);
run($db, 'UPDATE `tblUserSites` SET `isActive` = 1 WHERE `userID` = ?', 'i', [$amy]);
// Merged into another account, then switched back on by hand.
run($db, "INSERT INTO `tblAccountMergeRequest` (`siteID`, `requestedByID`, `requestedAtUtc`, `expiresAtUtc`, `notBeforeUtc`, `status`) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), 'completed')", 'ii', [$site, $boss]);
$merge = (int) $db->insert_id;
run($db, "INSERT INTO `tblAccountMergeSide` (`requestID`, `userID`, `side`) VALUES (?, ?, 'kept'), (?, ?, 'duplicate')", 'iiii', [$merge, $ben, $merge, $amy]);
$signIn('boss');
check('D17 a merged-away account shows none, even switched back on', $sent()['status'] === 404);
run($db, 'DELETE FROM `tblAccountMergeRequest` WHERE `requestID` = ?', 'i', [$merge]);
check('D18 premise: without the merge it is sent again', $sent()['status'] === 200);
// The stored name turned into a link to another file.
$real = $amyFile . '.kept';
rename($amyFile, $real);
symlink($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', $amyFile);
check('D19 a symbolic link is never followed', $sent()['status'] === 404);
unlink($amyFile);
rename($real, $amyFile);
// The same stored file named on people of the other organisation.
run($db, "UPDATE `tblUsers` SET `displayPhoto` = ?, `visibilityPhoto` = 'members' WHERE `userID` IN (?, ?)", 'sii', [$of($amy)['displayPhoto'], $far, $both]);
$signIn('ben');
check('D11 a member of another organisation only: not found', $http('GET', '/account/photo?id=' . $far)['status'] === 404);
check('D12 somebody who shares one organisation: sent', $http('GET', '/account/photo?id=' . $both)['status'] === 200);
$signIn('clerk');
check('D13 this organisation\'s administrator has no say over another organisation\'s person', $http('GET', '/account/photo?id=' . $far)['status'] === 404);
run($db, "UPDATE `tblUsers` SET `displayPhoto` = NULL, `visibilityPhoto` = 'private' WHERE `userID` IN (?, ?)", 'ii', [$far, $both]);
run($db, "UPDATE `tblUsers` SET `displayPhoto` = '../_auth_keys/enc.key' WHERE `userID` = ?", 'i', [$far]);
$signIn('boss');
check('D14 a stored path this portal did not write is never sent', $http('GET', '/account/photo?id=' . $far)['status'] === 404);
run($db, 'UPDATE `tblUsers` SET `displayPhoto` = NULL WHERE `userID` = ?', 'i', [$far]);

head('E. The pages that draw it');
$signIn('ben');
$mark = 'data-member-photo="' . $amy . '"';
check('E1 the directory list draws it when shared', str_contains($page('/directory'), $mark));
$profile = $page('/directory/profile?id=' . $amy);
check('E2 so does the profile, with no Remove button for a member', str_contains($profile, $mark) && str_contains($profile, 'Remove this photo') === false);
run($db, "UPDATE `tblUsers` SET `visibilityPhoto` = 'private' WHERE `userID` = ?", 'i', [$amy]);
check('E3 neither draws it when it is "Only me"', str_contains($page('/directory'), $mark) === false && str_contains($page('/directory/profile?id=' . $amy), $mark) === false);
$signIn('amy');
$mine = $page('/directory/my-settings');
check('E4 her own directory page shows it and says who sees it', str_contains($mine, 'data-own-photo') && str_contains($mine, 'account/photo?id=' . $amy));
$copy    = $page('/account/data-export');
$decoded = json_decode($copy, true);
$held    = $decoded['data']['profilePhoto'] ?? [];
$encoded = base64_encode((string) file_get_contents($amyFile));
check('E5 her data copy holds the picture itself', ($held['pictureBase64'] ?? '') === $encoded && ($held['whoCanSeeIt'] ?? '') === 'Only you (and administrators) can see your photo.', json_encode($held));
$print = $page('/account/data-export?format=print');
check('E6 the printable copy says it is in the download, without printing the letters', str_contains($print, 'Your photo is included in the downloaded file.') && str_contains($print, substr($encoded, 0, 60)) === false);

head('F. Removing');
// Shared first, so that going back to "Only me" is something Remove has to do.
run($db, "UPDATE `tblUsers` SET `visibilityPhoto` = 'members' WHERE `userID` = ?", 'i', [$amy]);
$post(['action' => 'remove']);
check('F1 Remove empties the column, deletes the file and goes back to "Only me"', $of($amy)['displayPhoto'] === null && is_file($amyFile) === false && $files() === [] && $of($amy)['visibilityPhoto'] === 'private');
$send($marked);
$amyFile = $fileOf($amy);
$signIn('ben');
$r = $post(['action' => 'remove', 'userID' => (string) $amy]);
check('F2 an ordinary member cannot remove somebody else\'s', $r['status'] === 403 && is_file($amyFile) && $of($amy)['displayPhoto'] !== null, (string) $r['status']);
$signIn('clerk');
check('F3 the organisation\'s administrator sees a Remove button', str_contains($page('/directory/profile?id=' . $amy), 'Remove this photo'));
$post(['action' => 'remove', 'userID' => (string) $amy]);
check('F4 and it removes the photo and the file', $of($amy)['displayPhoto'] === null && is_file($amyFile) === false);
check('F5 with a record naming the number only', one($db, "SELECT COUNT(*) FROM `tblActivityLogs` WHERE `activityType` = 'ProfilePhotoRemovedByAdmin' AND `activityDescription` LIKE ?", 's', ['%account #' . $amy . '%']) === 1);
$signIn('both');
$send($marked);
$bothFile = $fileOf($both);
$signIn('clerk');
$post(['action' => 'remove', 'userID' => (string) $both]);
check('F6 but not for an account that belongs to another organisation too', is_file($bothFile) && $of($both)['displayPhoto'] !== null && str_contains($page('/directory/profile?id=' . $both), 'global administrator'));
$signIn('boss');
$post(['action' => 'remove', 'userID' => (string) $both]);
check('F7 a global administrator can', is_file($bothFile) === false && $of($both)['displayPhoto'] === null);

head('G. An empty post, as a real web server hands on one that was too large');
$signIn('amy');
$token();
$cgi = trim((string) shell_exec('command -v php-cgi 2>/dev/null'));
if ($cgi === '') {
    refuse('this check needs php-cgi, which this machine does not have');
}
preg_match('/PHPSESSID\t(\S+)/', (string) file_get_contents($jar), $sid);
$bytes  = str_repeat('z', 1536 * 1024);
$envCgi = $env + ['REDIRECT_STATUS' => '200'];
foreach (['REQUEST_METHOD' => 'POST', 'SCRIPT_FILENAME' => $child . $sep . 'router.php', 'REQUEST_URI' => '/account/photo/save',
    'CONTENT_TYPE' => 'multipart/form-data; boundary=----pph', 'CONTENT_LENGTH' => (string) strlen($bytes),
    'HTTP_COOKIE' => 'PHPSESSID=' . ($sid[1] ?? ''), 'HTTP_HOST' => '127.0.0.1:' . $port, 'SERVER_NAME' => '127.0.0.1', 'REMOTE_ADDR' => '127.0.0.1'] as $k => $v) {
    $envCgi[$k] = $v;
}
$proc = proc_open(
    [$cgi, '-d', 'cgi.force_redirect=0', '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'session.serialize_handler=php',
        '-d', 'error_log=' . $child . $sep . 'php-errors.log', '-d', 'display_errors=0', '-d', 'post_max_size=1M',
        '-d', 'opcache.enable=0', '-d', 'session.gc_probability=0'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $child . $sep . 'server.log', 'a']],
    $cgiPipes,
    $child,
    $envCgi
);
@fwrite($cgiPipes[0], $bytes);
fclose($cgiPipes[0]);
$answer = (string) stream_get_contents($cgiPipes[1]);
fclose($cgiPipes[1]);
proc_close($proc);
check('G1 says it was too large, not "invalid token"', str_contains($answer, '/account') && str_contains($page('/account'), 'larger than'), substr($answer, 0, 300));

head('H. Erasure');
$send($marked, ['seeWho' => 'members']);
$amyFile = $fileOf($amy);
check('H0 there is a file to erase', is_file($amyFile));
run($db, "INSERT INTO `tblErasureRequest` (`siteID`, `userID`, `subjectEmail`, `subjectName`, `status`, `confirmedAt`, `dueBy`) VALUES (?, ?, 'amy@pph.invalid', 'Selftest amy', 'pending_review', NOW(), DATE_ADD(NOW(), INTERVAL 1 MONTH))", 'ii', [$site, $amy]);
$requestId = (int) $db->insert_id;
register_shutdown_function(static function () use ($db, $requestId): void {
    run($db, 'DELETE FROM `tblErasureAudit` WHERE `requestID` = ?', 'i', [$requestId]);
    run($db, 'DELETE FROM `tblErasureRequest` WHERE `requestID` = ?', 'i', [$requestId]);
});
$signIn('boss');
$list = $page('/admin/erasure-requests');
$http('POST', '/admin/erasure-requests/process', ['csrf_token' => $tokenOn($list), 'requestID' => $requestId, 'action' => 'execute']);
$status = rows($db, 'SELECT `status` FROM `tblErasureRequest` WHERE `requestID` = ?', 'i', [$requestId])[0]['status'];
check('H1 the erasure ran to the end', $status === 'completed', (string) $status);
check('H2 the file is gone from disk and the column is empty', is_file($amyFile) === false && $of($amy)['displayPhoto'] === null);
check('H3 and the address is "not found"', $sent()['status'] === 404);

$errors = is_file($child . $sep . 'php-errors.log') === true ? (string) file_get_contents($child . $sep . 'php-errors.log') : '';
// Section G sends more than the server takes on purpose; PHP says so itself.
$errors = (string) preg_replace('/^.*POST Content-Length of \d+ bytes exceeds the limit.*$/m', '', $errors);
check('Z1 no PHP warning or error was logged', preg_match('/PHP (Fatal|Warning|Parse|Deprecated|Notice)/', $errors) !== 1, substr($errors, 0, 400));

echo "\n" . ($failed === 0 ? "PASS — {$passed} passed, 0 failed\n" : "FAIL — {$passed} passed, {$failed} failed\n");
exit($failed === 0 ? 0 : 1);
