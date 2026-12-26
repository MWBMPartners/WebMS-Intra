<?php
// Path: tools/find-things-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Find things: booking day list, search, photo neighbours and uploads (#1263)
 * -----------------------------------------------------------------------------
 * Drives the REAL pages over HTTP (one worker, a scratch copy of web/, the same
 * shape as geo-token-selftest.php):
 *   A  M16  resources/book lists the day's taken times as TEXT; by default no
 *           purpose, name or note; the wider settings (D-276) and the
 *           installation's cap; clock-change morning; midnight; bad dates.
 *   B  M17  ?q= on documents and groups: % and _ match only themselves, the
 *           page's own visibility rule still applies, arrays do not fail.
 *   C  M18  photo previous/next skips what the viewer may not see; several
 *           files in one post, one bad file leaves the good ones; the
 *           member's own waiting photos.
 * FIND_THINGS_PLANT=percent|neighbour|strtotime|mode|follow|cap|keep plants one fault
 * in the SCRATCH copy so a section can be seen to go red.
 *
 * Needs SELFTEST_DB_NAME (starting selftest_), SELFTEST_WEB_DIR, SELFTEST_WEB_PORT.
 * Run it alone. A MariaDB or MySQL database loaded from full_schema.sql.
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

const ADMIN = 935001;
const ADMIN2 = 935002;
const MEMBER = 935003;

/** A JPEG holding GPS position, a phone make and (optionally) an orientation mark, built by hand into EXIF. */
function ft_jpeg_with_exif(int $w, int $h, int $orientation = 1): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefilledrectangle($img, 0, 0, $w, $h, imagecolorallocate($img, 200, 30, 30));
    imagefilledrectangle($img, 0, 0, intdiv($w, 2), $h, imagecolorallocate($img, 30, 30, 200)); // left half blue
    ob_start();
    imagejpeg($img, null, 90);
    $jpeg = (string) ob_get_clean();

    // TIFF block: IFD0 (Make, Orientation, GPS pointer) + GPS IFD (latitude ref/value, longitude ref/value).
    $le  = static fn (int $n, int $len): string => substr(pack('V', $n), 0, $len);
    $ent = static fn (int $tag, int $type, int $count, string $val): string => $le($tag, 2) . $le($type, 2) . $le($count, 4) . str_pad($val, 4, "\0");
    $make = "SecretPhone\0";                         // 12 bytes
    $ifd0Count = 3;
    $ifd0Size = 2 + $ifd0Count * 12 + 4;
    $makeOffset = 8 + $ifd0Size;
    $gpsOffset  = $makeOffset + strlen($make);
    $ifd0  = $le($ifd0Count, 2)
        . $ent(0x010F, 2, strlen($make), $le($makeOffset, 4))
        . $ent(0x0112, 3, 1, $le($orientation, 2))
        . $ent(0x8825, 4, 1, $le($gpsOffset, 4))
        . $le(0, 4);
    $gpsCount = 4;
    $gpsDataOffset = $gpsOffset + 2 + $gpsCount * 12 + 4;
    $latRational = $le(51, 4) . $le(1, 4) . $le(30, 4) . $le(1, 4) . $le(0, 4) . $le(1, 4);   // 51 30 0
    $lonRational = $le(0, 4) . $le(1, 4) . $le(7, 4) . $le(1, 4) . $le(0, 4) . $le(1, 4);     // 0 7 0
    $gps = $le($gpsCount, 2)
        . $ent(0x0001, 2, 2, "N\0")
        . $ent(0x0002, 5, 3, $le($gpsDataOffset, 4))
        . $ent(0x0003, 2, 2, "W\0")
        . $ent(0x0004, 5, 3, $le($gpsDataOffset + 24, 4))
        . $le(0, 4);
    $tiff = "II*\0" . $le(8, 4) . $ifd0 . $make . $gps . $latRational . $lonRational;
    $app1 = "\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\0\0" . $tiff;

    return substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2);
}

function refuse(string $why): never
{
    echo "REFUSED — {$why}. Nothing more was checked, and this run fails.\n";
    exit(1);
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes rows");
}
foreach (['curl_init', 'proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this PHP has no {$needed}()");
    }
}
$sep       = DIRECTORY_SEPARATOR;
$repo      = (string) realpath(dirname(__DIR__));
$webSrc    = $repo . $sep . 'web';
$parentRaw = getenv('SELFTEST_WEB_DIR');
$parent    = realpath(($parentRaw === false || $parentRaw === '') ? sys_get_temp_dir() : (string) $parentRaw);
if ($parent === false || is_dir($parent) === false) {
    refuse('the scratch parent folder (SELFTEST_WEB_DIR) does not exist');
}
if (str_starts_with($repo . $sep, $parent . $sep) === true || str_starts_with($parent . $sep, $repo . $sep) === true) {
    refuse('the scratch parent folder and the repository must not contain each other');
}
$portRaw = getenv('SELFTEST_WEB_PORT');
$port    = ($portRaw === false || $portRaw === '') ? 9667 : (int) $portRaw;
if ($port < 1024 || $port > 65535) {
    refuse('SELFTEST_WEB_PORT must be between 1024 and 65535');
}
$plant = (string) getenv('FIND_THINGS_PLANT');

mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
$env0 = static fn (string $k, string $d): string => getenv($k) !== false ? (string) getenv($k) : $d;
$db   = new mysqli($env0('SELFTEST_DB_HOST', '127.0.0.1'), $env0('SELFTEST_DB_USER', 'root'), $env0('SELFTEST_DB_PASS', ''), $dbName, (int) $env0('SELFTEST_DB_PORT', '3306'));
$db->set_charset('utf8mb4');

$pass = 0;
$fail = 0;
function ok(string $label, bool $passed, string $detail = ''): void
{
    global $pass, $fail;
    if ($passed === true) {
        $pass++;
        echo 'PASS — ' . $label . "\n";

        return;
    }
    $fail++;
    echo 'FAIL — ' . $label . ($detail === '' ? '' : "\n        " . $detail) . "\n";
}
function head(string $t): void
{
    echo "\n=== {$t} ===\n";
}
/** @param list<mixed> $params @return list<array<string,mixed>> */
function q(string $sql, string $types = '', array $params = []): array
{
    global $db;
    $stmt = $db->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $r    = $stmt->get_result();
    $rows = $r === false ? [] : $r->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

function portAnswers(int $port): bool
{
    $s = @fsockopen('127.0.0.1', $port, $en, $et, 0.5);
    if (is_resource($s) === true) {
        fclose($s);

        return true;
    }

    return false;
}

$state = ['started' => false, 'cleaned' => false, 'proc' => null, 'child' => '', 'token' => bin2hex(random_bytes(16)), 'settings' => [], 'siteTouched' => []];

function removeUser(): void
{
    q('SET FOREIGN_KEY_CHECKS = 0');
    foreach ([ADMIN, ADMIN2, MEMBER] as $u) {
        foreach (['tblLocalAccounts', 'tblUserSites', 'tblUsers'] as $t) {
            q("DELETE FROM `{$t}` WHERE userID = " . $u);
        }
        q('DELETE FROM tblPhoto WHERE uploadedByUserID = ' . $u);
        q('DELETE FROM tblResourceBooking WHERE bookedByID = ' . $u);
    }
    q("DELETE FROM tblResource WHERE name LIKE 'FT-%'");
    q("DELETE FROM tblDocuments WHERE title LIKE 'FT-%'");
    q("DELETE FROM tblSmallGroups WHERE groupName LIKE 'FT-%'");
    q("DELETE FROM tblPhoto WHERE caption LIKE 'FT-%'");
    q("DELETE FROM tblPhotoAlbum WHERE name LIKE 'FT-%'");
    q("DELETE FROM tblSettings WHERE settingKey IN ('resources.dayList.orgMode') AND siteID IS NOT NULL");
    q('SET FOREIGN_KEY_CHECKS = 1');
}

function cleanup(): void
{
    global $state;
    if ($state['started'] === false || $state['cleaned'] === true) {
        return;
    }
    $state['cleaned'] = true;
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        $until = microtime(true) + 5;
        while (proc_get_status($state['proc'])['running'] === true && microtime(true) < $until) {
            usleep(50000);
        }
        if (proc_get_status($state['proc'])['running'] === true) {
            proc_terminate($state['proc'], 9);
        }
        proc_close($state['proc']);
    }
    try {
        foreach ($state['settings'] as $key => $value) {
            q('UPDATE tblSettings SET settingValue = ? WHERE siteID IS NULL AND settingKey = ?', 'ss', [$value, $key]);
        }
        if (isset($state['zone']) === true) {
            q('UPDATE tblSites SET timezone = ? WHERE siteID = ?', 'si', [$state['zone'][1], $state['zone'][0]]);
        }
        removeUser();
        clearSignInThrottle();
    } catch (Throwable $e) {
        echo 'FAIL — the clean-up could not put the database back: ' . $e->getMessage() . "\n";
    }
    $child = (string) $state['child'];
    if ($child !== '' && is_link($child) === false
        && @file_get_contents($child . DIRECTORY_SEPARATOR . '.find-things-selftest-owner') === $state['token']) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
}
register_shutdown_function('cleanup');

/**
 * One real HTTP request. Redirects are not followed. An answer without this
 * run's header is status -1.
 *
 * @param array<string,mixed>|null $post
 *
 * @return array{status:int, location:string, body:string}
 */
function req(string $jar, string $method, string $path, ?array $post = null): array
{
    global $port, $state;
    $h = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($h, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_HTTPHEADER => ['Expect:', 'Accept-Language: en'],
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
    ]);
    if ($method === 'POST') {
        curl_setopt($h, CURLOPT_POST, true);
        $hasFile = false;
        foreach ($post ?? [] as $v) {
            if ($v instanceof CURLFile) {
                $hasFile = true;
            }
        }
        // A form with files is sent as multipart, exactly as a browser would.
        curl_setopt($h, CURLOPT_POSTFIELDS, $hasFile === true ? ($post ?? []) : http_build_query($post ?? []));
    }
    $raw = curl_exec($h);
    if ($raw === false) {
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($h)];
    }
    $size = (int) curl_getinfo($h, CURLINFO_HEADER_SIZE);
    $head = substr((string) $raw, 0, $size);
    if (preg_match('/^X-Find-Things-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
        return ['status' => -1, 'location' => '', 'body' => 'an answer from a server this run did not start'];
    }

    return [
        'status'   => (int) curl_getinfo($h, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S*)\s*$/mi', $head, $l) === 1 ? $l[1] : '',
        'body'     => substr((string) $raw, $size),
    ];
}
function token(string $html): string
{
    return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $m) === 1 ? $m[1] : '';
}
/** @return array<string,mixed> */
function json(array $answer): array
{
    $d = json_decode($answer['body'], true);

    return is_array($d) === true ? $d : [];
}
function newJar(): string
{
    global $child, $sep;

    return $child . $sep . 'jar-' . bin2hex(random_bytes(4)) . '.txt';
}

// =============================================================================
// 🏗️ The world, the scratch copy and the server
// =============================================================================
$state['started'] = true;
removeUser();
$site = (int) (q('SELECT MIN(siteID) AS s FROM tblSites WHERE isActive = 1')[0]['s'] ?? 0);
if ($site <= 0) {
    refuse('the database has no organisation: load web/_sql/full_schema.sql first');
}
$password = bin2hex(random_bytes(12)) . 'Aa1!';
$hash     = password_hash($password, PASSWORD_DEFAULT);
foreach ([[ADMIN, 'FT Admin', 'ft-admin', 1, 1], [ADMIN2, 'FT Admin Two', 'ft-admin2', 1, 0], [MEMBER, 'FT Secret Booker', 'ft-member', 0, 0]] as [$uid, $nm, $login, $adm, $root]) {
    q('INSERT INTO tblUsers (userID, fullName, emailAddress, isActive, isAdmin, isRootAdmin) VALUES (?, ?, ?, 1, ?, ?)', 'issii',
        [$uid, $nm, $login . '@find-things.selftest.invalid', $adm, $root]);
    q('INSERT INTO tblUserSites (userID, siteID, isActive, isSiteAdmin, isSiteRootAdmin) VALUES (?, ?, 1, ?, ?)', 'iiii', [$uid, $site, $adm, $root]);
    q('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)', 'iss', [$uid, $login, $hash]);
}

/** Set an installation-wide setting for this run; the old value is put back at the end. */
function setSetting(string $key, string $value): void
{
    global $state;
    $old = q('SELECT settingValue FROM tblSettings WHERE siteID IS NULL AND settingKey = ?', 's', [$key]);
    if ($old === []) {
        refuse("the setting {$key} is not seeded");
    }
    if (isset($state['settings'][$key]) === false) {
        $state['settings'][$key] = (string) $old[0]['settingValue'];
    }
    q('UPDATE tblSettings SET settingValue = ? WHERE siteID IS NULL AND settingKey = ?', 'ss', [$value, $key]);
}
setSetting('small-groups.enabled', '1');
setSetting('small-groups.directory_visible', '1');

$child = $parent . $sep . 'find-things-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse('could not make a NEW scratch folder');
}
$state['child'] = $child;
file_put_contents($child . $sep . '.find-things-selftest-owner', $state['token']);
mkdir($child . $sep . 'web', 0700);
$tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($webSrc, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($tree as $path => $info) {
    $rel = substr((string) $path, strlen($webSrc) + 1);
    if (in_array(explode($sep, $rel)[0], ['_auth_keys', '_uploads', '_backups', '_libraries'], true) === true) {
        continue;
    }
    if ($info->isLink() === true) {
        refuse('web/ holds a link (' . $rel . ')');
    }
    $info->isDir() === true ? mkdir($child . $sep . 'web' . $sep . $rel, 0700) : copy((string) $path, $child . $sep . 'web' . $sep . $rel);
}
mkdir($child . $sep . 'web' . $sep . '_auth_keys', 0700);
mkdir($child . $sep . 'sessions', 0700);
$creds = [
    'db_host' => $env0('SELFTEST_DB_HOST', '127.0.0.1'), 'db_user' => $env0('SELFTEST_DB_USER', 'root'),
    'db_pass' => $env0('SELFTEST_DB_PASS', ''), 'db_name' => $dbName, 'db_port' => (int) $env0('SELFTEST_DB_PORT', '3306'),
];
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));


// 🌱 A planted fault, in the SCRATCH copy only; the repository is never touched.
$plantEdits = [
    'percent'   => ['_core/ListSearch.php', '/return \'%\' \. str_replace\([^;]*;/', 'return \'%\' . $term . \'%\';'],
    'neighbour' => ['_core/Photos.php', '/self::canView\(\$row, \$album\) === true \|\| /', 'true || '],
    'strtotime' => ['_apps/resources/book.php', '/I18n::formatClockDateTime\(\$b\[\'startAt\'\], \'H:i\'\)/', 'date(\'H:i\', strtotime($b[\'startAt\']))'],
    'mode'      => ['_core/BookingDayList.php', '/\$purposeSql = [^;]*;/', '$purposeSql = \'b.`purpose`\';'],
    'follow'    => ['_core/BookingDayList.php', '/if \(\$own === \'\'\) \{\s*return \'times\';/', 'if ($own === \'\') { return $installation;'],
    'cap'       => ['_core/BookingDayList.php', '/return self::rank\(\$own\) <= self::rank\(\$installation\) \? \$own : \$installation;/', 'return $own;'],
    'keep'      => ['_core/BookingDayList.php', '/\$stmt->bind_param\(\'iss\', \$resourceId, \$window\[1\], \$window\[0\]\);/', '$stmt->bind_param(\'iss\', $resourceId, $window[0], $window[1]);'],
];
if ($plant !== '') {
    if (isset($plantEdits[$plant]) === false) {
        refuse('FIND_THINGS_PLANT must be one of: ' . implode(', ', array_keys($plantEdits)));
    }
    [$rel, $re, $with] = $plantEdits[$plant];
    $f   = $child . $sep . 'web' . $sep . str_replace('/', $sep, $rel);
    $cut = preg_replace($re, $with, (string) file_get_contents($f), -1, $n);
    if ($n < 1) {
        refuse("the plant '{$plant}' matched nothing");
    }
    file_put_contents($f, $cut);
    echo "PLANT '{$plant}' applied to the scratch copy.\n";
}

$router = <<<'ROUTER'
<?php
declare(strict_types=1);
header('X-Find-Things-Selftest: __TOKEN__');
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
file_put_contents($child . $sep . 'router.php', str_replace('__TOKEN__', $state['token'], $router));

$env = getenv();
unset($env['PHP_CLI_SERVER_WORKERS']);
$env['PORTAL_ENV'] = 'prod';
$state['proc']     = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log', '-d', 'log_errors=1',
        '-d', 'display_errors=0', '-d', 'max_file_uploads=100', '-d', 'memory_limit=128M', '-d', 'upload_max_filesize=20M', '-d', 'post_max_size=40M', '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
        '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server-output.log', 'a'], 2 => ['file', $child . $sep . 'server-output.log', 'a']],
    $pipes,
    $child,
    $env
);
if (is_resource($state['proc']) === false) {
    refuse('the web server could not be started');
}
$deadline = microtime(true) + 10;
while (portAnswers($port) === false && microtime(true) < $deadline) {
    usleep(100000);
}
if (portAnswers($port) === false) {
    refuse('the web server never answered on port ' . $port);
}
/**
 * The sign-in page refuses an address after a few failed tries, counted from
 * the activity log. This run fails a sign-in ON PURPOSE (C03, and the planted
 * runs), so the scratch database's records for the test machine's own address
 * are cleared before each sign-in: nothing here is about that limit.
 */
function clearSignInThrottle(): void
{
    q("DELETE FROM tblActivityLogs WHERE visitorIP = '127.0.0.1'");
}

/** Sign in through the real page; returns the jar. */
function signIn(string $login = 'ft-admin'): string
{
    global $password;
    clearSignInThrottle();
    $jar = newJar();
    $a   = req($jar, 'POST', '/login', ['csrf_token' => token(req($jar, 'GET', '/login')['body']), 'username' => $login, 'password' => $password]);
    if ($a['status'] !== 302 || str_contains($a['location'], '/login') === true) {
        refuse('signing in did not work (HTTP ' . $a['status'] . ' ' . $a['location'] . ')');
    }

    return $jar;
}

echo "\nFind things (M16, M17, M18) — self-test\n";
echo 'PHP ' . PHP_VERSION . ', database ' . (string) q('SELECT VERSION() AS v')[0]['v'] . ', port ' . $port . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";

// The organisation's clock is London, so the change morning of 2027-03-28 is real.
$zoneRow = q('SELECT timezone FROM tblSites WHERE siteID = ?', 'i', [$site]);
$state['zone'] = [$site, (string) ($zoneRow[0]['timezone'] ?? '')];
q('UPDATE tblSites SET timezone = ? WHERE siteID = ?', 'si', ['Europe/London', $site]);

/** The list of existing bookings on the page, as plain text, or null when the page has none. */
function dayList(string $html): ?string
{
    if (preg_match('/<ul[^>]*data-day-list[^>]*>(.*?)<\/ul>/s', $html, $m) !== 1) {
        return null;
    }

    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')) ?? '');
}
function setMode(string $mode): void
{
    q("UPDATE tblSettings SET settingValue = ? WHERE siteID IS NULL AND settingKey = 'resources.dayList.mode'", 's', [$mode]);
}
function setOwn(?string $mode): void
{
    global $site;
    q("DELETE FROM tblSettings WHERE settingKey = 'resources.dayList.orgMode' AND siteID = ?", 'i', [$site]);
    if ($mode !== null) {
        q("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (?, 'resources.dayList.orgMode', ?, ?, 0)", 'iss', [$site, $mode, $mode]);
    }
}
// Seeded rows the world needs (the migration's own seeds, so a missing one fails here).
$seeded = q("SELECT COUNT(*) AS c FROM tblSettings WHERE siteID IS NULL AND settingKey IN ('resources.dayList.mode','resources.dayList.orgMode')")[0]['c'];

$jarA = signIn('ft-admin');
$jarM = signIn('ft-member');

// =============================================================================
head('A. M16 — the booking form lists the day (D-276)');
// =============================================================================
ok('A00 premise: both settings are seeded installation-wide, and the default is times only', (int) $seeded === 2
    && q("SELECT settingValue FROM tblSettings WHERE siteID IS NULL AND settingKey = 'resources.dayList.mode'")[0]['settingValue'] === 'times');
q("INSERT INTO tblResource (siteID, name, category, requiresApproval, bufferMinutes) VALUES (?, 'FT-Room', 'room', 0, 0)", 'i', [$site]);
q("INSERT INTO tblResource (siteID, name, category, requiresApproval, bufferMinutes) VALUES (?, 'FT-Other', 'room', 0, 0)", 'i', [$site]);
$rid  = (int) q("SELECT resourceID FROM tblResource WHERE name = 'FT-Room' AND siteID = ?", 'i', [$site])[0]['resourceID'];
$rid2 = (int) q("SELECT resourceID FROM tblResource WHERE name = 'FT-Other' AND siteID = ?", 'i', [$site])[0]['resourceID'];
$book = static function (int $res, string $from, string $to, string $status, ?string $purpose) use ($db): void {
    $by = MEMBER;
    $stmt = $db->prepare('INSERT INTO tblResourceBooking (resourceID, bookedByID, startAt, endAt, purpose, status, notes) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $notes = 'FT-PRIVATE-NOTE';
    $stmt->bind_param('iisssss', $res, $by, $from, $to, $purpose, $status, $notes);
    $stmt->execute();
    $stmt->close();
};
$book($rid, '2027-06-15 10:00:00', '2027-06-15 11:30:00', 'approved', 'FT-SECRET-PURPOSE');
$book($rid, '2027-06-15 14:00:00', '2027-06-15 15:00:00', 'pending', 'FT-PENDING-PURPOSE');
$book($rid, '2027-06-14 23:00:00', '2027-06-15 01:30:00', 'approved', 'FT-OVERNIGHT');
$book($rid, '2027-06-15 16:00:00', '2027-06-15 17:00:00', 'declined', 'FT-DECLINED');
$book($rid2, '2027-06-15 12:00:00', '2027-06-15 13:00:00', 'approved', 'FT-ELSEWHERE');
$book($rid, '2027-03-28 01:30:00', '2027-03-28 02:00:00', 'approved', 'FT-CLOCK');

$page = req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=2027-06-15');
$list = dayList($page['body']);
ok('A01 a signed-in member sees that day\'s taken times', $page['status'] === 200 && $list !== null && str_contains($list, '10:00 to 11:30, taken'), (string) $list);
ok('A02 a booking still waiting for approval says so', $list !== null && str_contains($list, '14:00 to 15:00, taken (waiting for approval)'), (string) $list);
ok('A03 by default NO purpose, name or note is anywhere in the answer', str_contains($page['body'], 'FT-SECRET-PURPOSE') === false
    && str_contains($page['body'], 'FT-PENDING-PURPOSE') === false && str_contains($page['body'], 'FT-PRIVATE-NOTE') === false
    && $list !== null && str_contains($list, 'FT Secret Booker') === false, (string) $list);
ok('A04 a booking that runs past midnight shows on the day it ends', $list !== null && str_contains($list, '01:30'), (string) $list);
$prev = dayList(req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=2027-06-14')['body']);
ok('A05 …and on the day it starts', $prev !== null && str_contains($prev, '23:00'), (string) $prev);
ok('A06 another resource\'s booking and a declined one never appear', $list !== null && str_contains($list, '12:00') === false && str_contains($list, '16:00') === false, (string) $list);
$clk = dayList(req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=2027-03-28')['body']);
ok('A07 on the morning the clocks go forward a 01:30 booking reads 01:30, not 02:30', $clk !== null && str_contains($clk, '01:30 to 02:00') && str_contains($clk, '02:30') === false, (string) $clk);
foreach (['2027-02-31', 'not-a-date', '2027-6-5', ''] as $bad) {
    $r = req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=' . rawurlencode($bad));
    ok('A08 date "' . $bad . '" shows no list and does not fail', $r['status'] === 200 && dayList($r['body']) === null, 'HTTP ' . $r['status']);
}
$r = req($jarM, 'GET', '/resources/book?id=' . $rid . '&date[]=x');
ok('A09 ?date[]=x is answered, not an error', $r['status'] === 200 && dayList($r['body']) === null, 'HTTP ' . $r['status']);

// The wider settings. The installation's choice is ONLY A CEILING (owner,
// 21 December 2026): an organisation that has chosen nothing stays times-only.
setMode('title');
$list = dayList(req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=2027-06-15')['body']);
ok('A10a installation "title" and the organisation chose nothing: STILL times only', $list !== null && str_contains($list, 'FT-SECRET-PURPOSE') === false && str_contains($list, 'taken'), (string) $list);
setOwn('title');
$list = dayList(req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=2027-06-15')['body']);
ok('A10 installation "title" and the organisation chose "title": the purpose is shown, the name is not', $list !== null && str_contains($list, 'FT-SECRET-PURPOSE') && str_contains($list, 'FT Secret Booker') === false, (string) $list);
setMode('who');
setOwn(null);
$list = dayList(req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=2027-06-15')['body']);
ok('A11a installation "who" and the organisation has NO row: still times only', $list !== null && str_contains($list, 'FT Secret Booker') === false && str_contains($list, 'FT-SECRET-PURPOSE') === false && str_contains($list, 'taken'), (string) $list);
setOwn('who');
$page = req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=2027-06-15');
$list = dayList($page['body']);
ok('A11 installation "who" and the organisation chose "who": the name is shown, the purpose is not', $list !== null && str_contains($list, 'booked by FT Secret Booker') && str_contains($list, 'FT-SECRET-PURPOSE') === false, (string) $list);
ok('A12 no setting ever shows the notes', str_contains($page['body'], 'FT-PRIVATE-NOTE') === false);
setOwn('times');
$list = dayList(req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=2027-06-15')['body']);
ok('A13 an organisation may choose narrower than the installation', $list !== null && str_contains($list, 'FT Secret Booker') === false && str_contains($list, 'taken'), (string) $list);
setMode('times');
setOwn('who');
$list = dayList(req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=2027-06-15')['body']);
ok('A14 an organisation can NEVER be wider than the installation, even with a stored row saying so', $list !== null && str_contains($list, 'FT Secret Booker') === false && str_contains($list, 'FT-SECRET-PURPOSE') === false, (string) $list);
// The installation NARROWED while the organisation's own row is wider: capped to the new ceiling.
setMode('who');
setOwn('who');
setMode('title');
$list = dayList(req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=2027-06-15')['body']);
ok('A14b installation narrowed to "title" while the organisation\'s own row says "who": the purpose shows, the name does not', $list !== null && str_contains($list, 'FT-SECRET-PURPOSE') && str_contains($list, 'FT Secret Booker') === false, (string) $list);
setMode('times');
$list = dayList(req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=2027-06-15')['body']);
ok('A14c installation narrowed to "times" while the organisation\'s own row says "who": times only', $list !== null && str_contains($list, 'FT-SECRET-PURPOSE') === false && str_contains($list, 'FT Secret Booker') === false, (string) $list);
setOwn(null);

// The settings card.
$jarA2 = signIn('ft-admin2');
$m = req($jarA2, 'GET', '/resources/manage');
ok('A15 the card is on the manage page for an administrator', $m['status'] === 200 && str_contains($m['body'], 'What the booking form shows about a day'), 'HTTP ' . $m['status']);
ok('A16 an administrator who is not global sees the installation\'s limit, not a box to change it', str_contains($m['body'], 'name="installationMode"') === false);
$a = req($jarA2, 'POST', '/resources/manage', ['csrf_token' => token($m['body']), 'action' => 'daylist', 'orgMode' => 'who']);
ok('A17 asking for wider than the installation allows is refused and nothing is stored', str_contains($a['body'], 'not wider')
    && (int) q("SELECT COUNT(*) AS c FROM tblSettings WHERE settingKey = 'resources.dayList.orgMode' AND siteID = ?", 'i', [$site])[0]['c'] === 0, substr(strip_tags($a['body']), 0, 100));
$m = req($jarA2, 'GET', '/resources/manage');
$a = req($jarA2, 'POST', '/resources/manage', ['csrf_token' => token($m['body']), 'action' => 'daylist', 'orgMode' => 'times', 'installationMode' => 'who']);
ok('A18 a non-global administrator cannot change the installation\'s choice', q("SELECT settingValue FROM tblSettings WHERE siteID IS NULL AND settingKey = 'resources.dayList.mode'")[0]['settingValue'] === 'times');
$mA = req($jarA, 'GET', '/resources/manage');
ok('A19 a global administrator gets the installation box', str_contains($mA['body'], 'name="installationMode"'));
$a = req($jarA, 'POST', '/resources/manage', ['csrf_token' => token($mA['body']), 'action' => 'daylist', 'installationMode' => 'title', 'orgMode' => 'title']);
ok('A20 a global administrator can widen the installation and choose for the organisation', q("SELECT settingValue FROM tblSettings WHERE siteID IS NULL AND settingKey = 'resources.dayList.mode'")[0]['settingValue'] === 'title'
    && q("SELECT settingValue FROM tblSettings WHERE settingKey = 'resources.dayList.orgMode' AND siteID = ?", 'i', [$site])[0]['settingValue'] === 'title');
$a = req($jarA, 'POST', '/resources/manage', ['csrf_token' => token(req($jarA, 'GET', '/resources/manage')['body']), 'action' => 'daylist', 'installationMode' => 'bogus']);
ok('A21 a made-up value is refused', q("SELECT settingValue FROM tblSettings WHERE siteID IS NULL AND settingKey = 'resources.dayList.mode'")[0]['settingValue'] === 'title' && str_contains($a['body'], 'not one of the choices'));
$a = req($jarM, 'POST', '/resources/manage', ['csrf_token' => token($page['body']), 'action' => 'daylist', 'orgMode' => 'title']);
ok('A22 an ordinary member cannot reach the card', $a['status'] === 403);
// The save judges both fields before writing either.
setMode('times');
setOwn(null);
$mA = req($jarA, 'GET', '/resources/manage');
$a = req($jarA, 'POST', '/resources/manage', ['csrf_token' => token($mA['body']), 'action' => 'daylist', 'installationMode' => 'title', 'orgMode' => 'bogus']);
ok('A23 a refused organisation choice stops the installation change too, and "Nothing was saved" is true', str_contains($a['body'], 'Nothing was saved')
    && q("SELECT settingValue FROM tblSettings WHERE siteID IS NULL AND settingKey = 'resources.dayList.mode'")[0]['settingValue'] === 'times', substr(strip_tags($a['body']), 0, 120));
$mA = req($jarA, 'GET', '/resources/manage');
$before = (int) q("SELECT COUNT(*) AS c FROM tblActivityLogs WHERE activityType = 'BookingDayListSaved'")[0]['c'];
$a = req($jarA, 'POST', '/resources/manage', ['csrf_token' => token($mA['body']), 'action' => 'daylist', 'installationMode' => 'title']);
ok('A24 changing only the installation\'s ceiling is saved and logged as its own record', q("SELECT settingValue FROM tblSettings WHERE siteID IS NULL AND settingKey = 'resources.dayList.mode'")[0]['settingValue'] === 'title'
    && (int) q("SELECT COUNT(*) AS c FROM tblActivityLogs WHERE activityType = 'BookingDayListSaved'")[0]['c'] === $before + 1 && str_contains($a['body'], 'Saved.'));
// The installation narrowed while the organisation's own row is wider.
setMode('who');
setOwn('who');
$mA = req($jarA, 'GET', '/resources/manage');
$a = req($jarA, 'POST', '/resources/manage', ['csrf_token' => token($mA['body']), 'action' => 'daylist', 'installationMode' => 'times']);
ok('A25 narrowing the installation leaves the organisation\'s wider row stored but capped', q("SELECT settingValue FROM tblSettings WHERE siteID IS NULL AND settingKey = 'resources.dayList.mode'")[0]['settingValue'] === 'times'
    && q("SELECT settingValue FROM tblSettings WHERE settingKey = 'resources.dayList.orgMode' AND siteID = ?", 'i', [$site])[0]['settingValue'] === 'who');
$list = dayList(req($jarM, 'GET', '/resources/book?id=' . $rid . '&date=2027-06-15')['body']);
ok('A26 …and the form then shows times only', $list !== null && str_contains($list, 'FT Secret Booker') === false && str_contains($list, 'FT-SECRET-PURPOSE') === false, (string) $list);
// A missing installation row is said, not "Saved".
setOwn(null);
$keep = q("SELECT settingValue, defaultValue FROM tblSettings WHERE siteID IS NULL AND settingKey = 'resources.dayList.mode'")[0];
q("DELETE FROM tblSettings WHERE siteID IS NULL AND settingKey = 'resources.dayList.mode'");
$mA = req($jarA, 'GET', '/resources/manage');
$a = req($jarA, 'POST', '/resources/manage', ['csrf_token' => token($mA['body']), 'action' => 'daylist', 'installationMode' => 'title']);
ok('A27 a missing installation row is reported honestly, not "Saved"', str_contains($a['body'], 'missing') && str_contains($a['body'], 'Saved.') === false
    && (int) q("SELECT COUNT(*) AS c FROM tblSettings WHERE siteID IS NULL AND settingKey = 'resources.dayList.mode'")[0]['c'] === 0, substr(strip_tags($a['body']), 0, 160));
q("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'resources.dayList.mode', ?, ?, 0)", 'ss', [$keep['settingValue'], $keep['defaultValue']]);
setMode('times');
setOwn(null);

// =============================================================================
head('B. M17 — search on groups and documents');
// =============================================================================
q("INSERT INTO tblDocCategories (siteID, categoryName) VALUES (?, 'FT-Cat')", 'i', [$site]);
$cat = (int) q("SELECT categoryID FROM tblDocCategories WHERE categoryName = 'FT-Cat' AND siteID = ? LIMIT 1", 'i', [$site])[0]['categoryID'];
foreach ([['FT-Alpha 100% done', 1, 0], ['FT-Alpha 100 percent', 1, 0], ['FT-Hidden 100% draft', 0, 0], ['FT-Gone 100% deleted', 1, 1], ['FT-Under_score', 1, 0], ['FT-UnderXscore', 1, 0]] as [$t, $pub, $del]) {
    q("INSERT INTO tblDocuments (siteID, categoryID, title, fileName, filePath, fileSize, isPublished, isDeleted) VALUES (?, ?, ?, 'x.pdf', 'x.pdf', 1, ?, ?)", 'iisii', [$site, $cat, $t, $pub, $del]);
}
$titles = static function (string $html): array {
    preg_match_all('/<strong>(FT-[^<]*)<\/strong>/', html_entity_decode($html, ENT_QUOTES, 'UTF-8'), $m);

    return $m[1];
};
$all = $titles(req($jarM, 'GET', '/documents')['body']);
ok('B01 premise: with no search every published document shows and unpublished or deleted ones do not', count($all) === 4 && in_array('FT-Hidden 100% draft', $all, true) === false, implode('|', $all));
$r = $titles(req($jarM, 'GET', '/documents?q=%25')['body']);
ok('B02 a search for % matches only a title with a real %', $r === ['FT-Alpha 100% done'], implode('|', $r));
$r = $titles(req($jarM, 'GET', '/documents?q=' . rawurlencode('t_s'))['body']);
ok('B03 _ matches only a real underscore', $r === [], implode('|', $r));
$r = $titles(req($jarM, 'GET', '/documents?q=' . rawurlencode('Under_'))['body']);
ok('B04 …and finds the one that has it', $r === ['FT-Under_score'], implode('|', $r));
$r = $titles(req($jarM, 'GET', '/documents?q=' . rawurlencode('100'))['body']);
sort($r);
ok('B05 a search never reaches an unpublished or deleted document', $r === ['FT-Alpha 100 percent', 'FT-Alpha 100% done'], implode('|', $r));
$r = req($jarM, 'GET', '/documents?q[]=x&cat[]=1');
ok('B06 an array in ?q or ?cat is answered, not an error', $r['status'] === 200, 'HTTP ' . $r['status']);
$r = $titles(req($jarM, 'GET', '/documents?cat=' . $cat . '&q=Alpha')['body']);
ok('B07 a search inside a category keeps the category', count($r) === 2);

foreach ([['FT-Fellowship 100%', 1], ['FT-Bible Study', 1], ['FT-Secret Hidden Group', 0]] as $i => [$gn, $act]) {
    q("INSERT INTO tblSmallGroups (siteID, groupName, groupSlug, groupType, isActive) VALUES (?, ?, ?, 'small-group', ?)", 'issi', [$site, $gn, 'ft-grp-' . $i, $act]);
}
$names = static function (string $html): array {
    preg_match_all('/class="fw-semibold text-decoration-none">\s*(FT-[^<]*?)\s*<\/a>/', html_entity_decode($html, ENT_QUOTES, 'UTF-8'), $m);

    return $m[1];
};
$r = $names(req($jarM, 'GET', '/small-groups')['body']);
ok('B08 premise: a member sees the two active groups and not the inactive one', $r === ['FT-Bible Study', 'FT-Fellowship 100%'] || $r === ['FT-Fellowship 100%', 'FT-Bible Study'], implode('|', $r));
$r = $names(req($jarM, 'GET', '/small-groups?q=%25')['body']);
ok('B09 a search for % finds only the group with a real %', $r === ['FT-Fellowship 100%'], implode('|', $r));
$r = $names(req($jarM, 'GET', '/small-groups?q=Hidden')['body']);
ok('B10 searching for a group a member may not see finds nothing', $r === [], implode('|', $r));
$r = $names(req($jarA, 'GET', '/small-groups?q=Hidden')['body']);
ok('B11 an administrator, who may see it anyway, does', $r === ['FT-Secret Hidden Group'], implode('|', $r));
$r = req($jarM, 'GET', '/small-groups?q[]=x');
ok('B12 ?q[]=x on groups is answered, not an error', $r['status'] === 200, 'HTTP ' . $r['status']);

// =============================================================================
head('C. M18 — photos: neighbours, several files, my waiting photos');
// =============================================================================
q("INSERT INTO tblPhotoAlbum (siteID, name, slug, visibility) VALUES (?, 'FT-Album', 'ft-album', 'public')", 'i', [$site]);
$alb = (int) q("SELECT albumID FROM tblPhotoAlbum WHERE name = 'FT-Album' AND siteID = ?", 'i', [$site])[0]['albumID'];
$mk = static function (string $cap, string $vis, string $status, string $taken) use ($site, $alb): int {
    q("INSERT INTO tblPhoto (siteID, albumID, uploadedByUserID, filePath, caption, visibility, status, takenAt) VALUES (?, ?, ?, 'queue/none.jpg', ?, ?, ?, ?)", 'iiissss', [$site, $alb, ADMIN, $cap, $vis, $status, $taken]);

    return (int) q('SELECT MAX(photoID) AS p FROM tblPhoto')[0]['p'];
};
$p1 = $mk('FT-one', 'public', 'approved', '2027-01-03 10:00:00');
$p2 = $mk('FT-two-private', 'admin_only', 'approved', '2027-01-02 10:00:00');
$p3 = $mk('FT-three', 'public', 'approved', '2027-01-01 10:00:00');
$p4 = $mk('FT-pending', 'public', 'pending_approval', '2026-12-31 10:00:00');
$near = static function (string $jar, int $id): array {
    $b = req($jar, 'GET', '/photos/view?id=' . $id)['body'];

    return [
        'prev' => preg_match('/rel="prev" href="[^"]*\?id=(\d+)"/', $b, $m1) === 1 ? (int) $m1[1] : null,
        'next' => preg_match('/rel="next" href="[^"]*\?id=(\d+)"/', $b, $m2) === 1 ? (int) $m2[1] : null,
    ];
};
$n = $near($jarM, $p1);
ok('C01 a member\'s "next" from the first photo skips the one they may not see', $n['prev'] === null && $n['next'] === $p3, json_encode($n));
$n = $near($jarM, $p3);
ok('C02 …and "previous" from the last skips it too', $n['prev'] === $p1 && $n['next'] === null, json_encode($n));
$n = $near($jarA, $p1);
ok('C03 an administrator, who may see it, is offered it', $n['next'] === $p2, json_encode($n));
$n = $near($jarA, $p3);
ok('C04 a photo still waiting for approval is never a neighbour', $n['next'] === null && $n['prev'] === $p2, json_encode($n));
ok('C05 the page of a photo the member may not see is still refused', req($jarM, 'GET', '/photos/view?id=' . $p2)['status'] === 403);

// Several files in one post.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$tmp = [];
$file = static function (string $name, string $bytes, string $type) use (&$tmp, $child, $sep): CURLFile {
    $p = $child . $sep . 'up-' . bin2hex(random_bytes(4));
    file_put_contents($p, $bytes);
    $tmp[] = $p;

    return new CURLFile($p, $type, $name);
};
$up = req($jarM, 'GET', '/photos/upload');
$before = (int) q('SELECT COUNT(*) AS c FROM tblPhoto WHERE uploadedByUserID = ?', 'i', [MEMBER])[0]['c'];
$a = req($jarM, 'POST', '/photos/upload', [
    'csrf_token' => token($up['body']), 'albumID' => (string) $alb, 'caption' => 'FT-batch', 'visibility' => 'inherit',
    'photo[0]' => $file('good-one.png', $png, 'image/png'),
    'photo[1]' => $file('not-a-photo.png', 'this is plain text', 'image/png'),
    'photo[2]' => $file('good-two.png', $png, 'image/png'),
]);
$after = (int) q('SELECT COUNT(*) AS c FROM tblPhoto WHERE uploadedByUserID = ?', 'i', [MEMBER])[0]['c'];
$res = req($jarM, 'GET', '/photos/upload');
$lines = preg_match('/data-upload-results>(.*?)<\/ul>/s', $res['body'], $m) === 1 ? trim(preg_replace('/\s+/', ' ', strip_tags($m[1])) ?? '') : '';
ok('C06 one bad file in a batch leaves the good ones stored', $a['status'] === 302 && $after - $before === 2, 'stored ' . ($after - $before));
ok('C07 there is one result line per file, and the bad one says why', substr_count($lines, '.') >= 3 && str_contains($lines, 'good-one.png: uploaded') && str_contains($lines, 'not-a-photo.png: only JPEG') && str_contains($lines, 'good-two.png: uploaded'), $lines);
$rows = q("SELECT status FROM tblPhoto WHERE uploadedByUserID = ? AND caption = 'FT-batch'", 'i', [MEMBER]);
ok('C08 every stored one is waiting for a moderator, never approved by itself', count($rows) === 2 && $rows[0]['status'] === 'pending_approval' && $rows[1]['status'] === 'pending_approval');
$too = [];
for ($i = 0; $i < 21; $i++) {
    $too['photo[' . $i . ']'] = $file('f' . $i . '.png', $png, 'image/png');
}
$b4 = (int) q('SELECT COUNT(*) AS c FROM tblPhoto')[0]['c'];
$a = req($jarM, 'POST', '/photos/upload', ['csrf_token' => token(req($jarM, 'GET', '/photos/upload')['body'])] + $too);
ok('C09 more than twenty files in one post stores none of them', (int) q('SELECT COUNT(*) AS c FROM tblPhoto')[0]['c'] === $b4);
$a = req($jarM, 'POST', '/photos/upload', ['csrf_token' => token(req($jarM, 'GET', '/photos/upload')['body']), 'photo' => $file('single.png', $png, 'image/png'), 'caption' => 'FT-single']);
ok('C10 the old single-file form field still works', (int) q("SELECT COUNT(*) AS c FROM tblPhoto WHERE caption = 'FT-single'")[0]['c'] === 1);
$a = req($jarM, 'POST', '/photos/upload', ['csrf_token' => token(req($jarM, 'GET', '/photos/upload')['body']), 'caption' => 'FT-none']);
ok('C11 a post with no file stores nothing and says so', (int) q("SELECT COUNT(*) AS c FROM tblPhoto WHERE caption = 'FT-none'")[0]['c'] === 0);
$a = req($jarM, 'POST', '/photos/upload', ['csrf_token' => 'wrong', 'photo[0]' => $file('x.png', $png, 'image/png')]);
ok('C12 a wrong form token is still refused', $a['status'] === 400);

$idx = req($jarM, 'GET', '/photos');
ok('C13 the photos page lists the member\'s own waiting photos', str_contains($idx['body'], 'My photos waiting for approval') && str_contains($idx['body'], 'FT-batch'), 'HTTP ' . $idx['status']);
$idx2 = req($jarA, 'GET', '/photos');
ok('C14 …and an administrator\'s page does not show somebody else\'s', str_contains($idx2['body'], 'FT-batch') === false);

// #1264: what a photo carries with it. A hand-built JPEG with a GPS position,
// a phone make and a "turn right" mark, sent through the real upload page.
$gpsJpeg  = ft_jpeg_with_exif(80, 40, 6);
$carries  = static fn (string $bytes): bool => str_contains($bytes, 'SecretPhone') || str_contains($bytes, "Exif\0\0");
$send     = static function (string $name, string $bytes, string $type, string $caption) use ($jarM, $file, $alb): string {
    req($jarM, 'POST', '/photos/upload', ['csrf_token' => token(req($jarM, 'GET', '/photos/upload')['body']), 'albumID' => (string) $alb, 'caption' => $caption, 'photo[0]' => $file($name, $bytes, $type)]);
    $page = req($jarM, 'GET', '/photos/upload')['body'];

    return preg_match('/data-upload-results>(.*?)<\/ul>/s', $page, $m) === 1 ? trim(preg_replace('/\s+/', ' ', strip_tags($m[1])) ?? '') : '';
};
$rowOf    = static fn (string $caption): ?array => q('SELECT * FROM tblPhoto WHERE caption = ?', 's', [$caption])[0] ?? null;
$onDisk   = static fn (array $row): string => $child . $sep . 'web' . $sep . '..' . $sep . '_uploads' . $sep . 'photos' . $sep . $row['filePath'];
$send('gps.jpg', $gpsJpeg, 'image/jpeg', 'FT-gps');
$row = $rowOf('FT-gps');
ok('C15 premise: the file sent really carries a position and a phone make', $carries($gpsJpeg) === true);
$found = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($row !== null && $f->getFilename() === basename($row['filePath'])) {
        $found[] = (string) $f->getPathname();
    }
}
$stored = count($found) === 1 ? (string) file_get_contents($found[0]) : '';
$size   = $stored === '' ? [0, 0] : getimagesizefromstring($stored);
ok('C16 what is stored carries none of it, and the picture is the right way up', $stored !== '' && $carries($stored) === false && [$size[0], $size[1]] === [40, 80], json_encode([count($found), $carries($stored), $size]));
$mine = req($jarM, 'GET', '/photos/serve?id=' . (int) ($row['photoID'] ?? 0));
ok('C17 the stored photo can be shown at all (its folder was thrown away until #1264)', $mine['status'] === 200 && str_starts_with($mine['body'], "\xFF\xD8"), 'HTTP ' . $mine['status']);

// A photo stored BEFORE this change: the file as sent, position and all.
$oldPath = count($found) === 1 ? $found[0] : '';
if ($oldPath !== '') {
    file_put_contents($oldPath, $gpsJpeg);
}
$id     = (int) ($row['photoID'] ?? 0);
$own    = req($jarM, 'GET', '/photos/serve?id=' . $id);
$other  = req($jarA, 'GET', '/photos/serve?id=' . $id);
ok('C18 an old photo: its uploader is sent the stored file', $own['status'] === 200 && $own['body'] === $gpsJpeg, 'HTTP ' . $own['status']);
ok('C19 an old photo: anybody else, an administrator included, is sent a copy with no position', $other['status'] === 200 && str_starts_with($other['body'], "\xFF\xD8") && $carries($other['body']) === false, 'HTTP ' . $other['status']);
ok('C20 and cannot download the stored file either', req($jarA, 'GET', '/photos/serve-raw?id=' . $id)['status'] === 403);
ok('C21 nor read its hidden details on the photo\'s page', str_contains(req($jarA, 'GET', '/photos/view?id=' . $id)['body'], 'SecretPhone') === false && str_contains(req($jarA, 'GET', '/photos/view?id=' . $id)['body'], 'Download the stored file') === false);
ok('C22 the stored file was not rewritten by serving it', $oldPath !== '' && file_get_contents($oldPath) === $gpsJpeg);
if ($oldPath !== '') {
    file_put_contents($oldPath, 'not a picture any more, but SecretPhone was here');
}
$other = req($jarA, 'GET', '/photos/serve?id=' . $id);
ok('C23 an old file that cannot be cleaned is not sent to anybody else at all', $other['status'] === 404 && str_contains($other['body'], 'SecretPhone') === false, 'HTTP ' . $other['status']);

$before = (int) q('SELECT COUNT(*) AS c FROM tblPhoto')[0]['c'];
$lines  = $send('broken.jpg', substr($gpsJpeg, 0, 300), 'image/jpeg', 'FT-broken');
ok('C24 a picture that cannot be cleaned is refused, in plain words, and nothing is kept', (int) q('SELECT COUNT(*) AS c FROM tblPhoto')[0]['c'] === $before && str_contains($lines, 'could not be removed'), $lines);

// Phone-sized photos on a 128 MB server (the usual shared host): each must be accepted.
$xmp = "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta>XMP-SECRET-PLACE</x:xmpmeta>";
foreach (['12' => [4032, 3024], '16' => [4624, 3468], '24' => [5712, 4284], '48' => [8064, 6048]] as $mp => [$w, $h]) {
    $j = ft_jpeg_with_exif($w, $h, 6);
    $j = substr($j, 0, 2) . "\xFF\xE1" . pack('n', strlen($xmp) + 2) . $xmp . substr($j, 2) . 'TRAILING-SECRET';
    $lines = $send('phone' . $mp . '.jpg', $j, 'image/jpeg', 'FT-phone' . $mp);
    $row   = $rowOf('FT-phone' . $mp);
    $path  = $row === null ? '' : dirname($oldPath) . $sep . basename($row['filePath']);
    $kept  = is_file($path) === true ? (string) file_get_contents($path) : '';
    ok('D01 a ' . $mp . ' megapixel phone photo is accepted at 128 MB', $row !== null && $kept !== '' && str_contains($lines, ': uploaded'), $lines);
    ok('D02 …and carries no position, make, XMP or trailing data (' . $mp . ' MP)', $kept !== '' && str_contains($kept, 'SecretPhone') === false && str_contains($kept, 'XMP-SECRET') === false && str_contains($kept, 'TRAILING-SECRET') === false && ((@exif_read_data($path, 'ANY_TAG', true))['GPS'] ?? null) === null);
}
$big = imagecreatetruecolor(4100, 4100);
ob_start();
imagepng($big);
$bigPng = (string) ob_get_clean();
unset($big);
$lines = $send('big.png', $bigPng, 'image/png', 'FT-bigpng');
ok('D03 a PNG too large to process is refused, suggesting a JPEG', $rowOf('FT-bigpng') === null && str_contains($lines, 'saving it as a JPEG'), $lines);

// A photo whose uploader has been erased (uploadedByUserID is NULL): nobody is "the uploader" of it.
$photoDir = dirname($oldPath); // the queue folder the upload page really writes to
file_put_contents($photoDir . $sep . 'ft-nobody.jpg', $gpsJpeg);
$anon = newJar();
foreach (['approved', 'pending_approval', 'rejected'] as $status) {
    q("INSERT INTO tblPhoto (siteID, albumID, uploadedByUserID, filePath, mimeType, caption, visibility, status) VALUES (?, ?, NULL, 'queue/ft-nobody.jpg', 'image/jpeg', ?, 'public', ?)", 'iiss', [$site, $alb, 'FT-nobody-' . $status, $status]);
    $nid   = (int) q('SELECT MAX(photoID) AS p FROM tblPhoto')[0]['p'];
    $serve = req($anon, 'GET', '/photos/serve?id=' . $nid);
    $view  = req($anon, 'GET', '/photos/view?id=' . $nid);
    $noExif = str_contains($view['body'], 'SecretPhone') === false && str_contains($view['body'], 'Download the stored file') === false;
    if ($status === 'approved') {
        ok('D04 erased uploader, approved: a signed-out visitor gets only a cleaned copy', $serve['status'] === 200 && $carries($serve['body']) === false, 'HTTP ' . $serve['status']);
        ok('D05 erased uploader, approved: no hidden details on the page', $noExif, 'HTTP ' . $view['status']);
    } else {
        ok('D06 erased uploader, ' . $status . ': the picture is not served to a signed-out visitor', $serve['status'] === 404, 'HTTP ' . $serve['status']);
        ok('D07 erased uploader, ' . $status . ': nor is its page', $view['status'] === 404 && $noExif, 'HTTP ' . $view['status']);
    }
}

// Approving: the album must be this organisation's, and a file that cannot be moved is not approved.
q("INSERT INTO tblSites (siteName, siteKey) VALUES ('FT-Other', 'ft-other')");
$otherSite = (int) q("SELECT siteID FROM tblSites WHERE siteKey = 'ft-other'")[0]['siteID'];
q("INSERT INTO tblPhotoAlbum (siteID, name, slug, visibility) VALUES (?, 'FT-Theirs', 'ft-theirs', 'public')", 'i', [$otherSite]);
$theirs = (int) q("SELECT albumID FROM tblPhotoAlbum WHERE slug = 'ft-theirs'")[0]['albumID'];
$approve = static function (string $caption, int $album) use ($jarA, $rowOf): array {
    req($jarA, 'POST', '/admin/photos/moderate', ['csrf_token' => token(req($jarA, 'GET', '/admin/photos/queue')['body']), 'photoID' => (string) $rowOf($caption)['photoID'], 'action' => 'approve', 'albumID' => (string) $album, 'visibility' => 'inherit']);

    return $rowOf($caption);
};
$send('approve.jpg', $gpsJpeg, 'image/jpeg', 'FT-approve');
$after = $approve('FT-approve', $theirs);
ok('D08 approving into another organisation\'s album changes nothing', $after['status'] === 'pending_approval' && str_starts_with(str_replace('\\', '/', $after['filePath']), 'queue/'), json_encode([$after['status'], $after['filePath']]));
$file1 = dirname($oldPath) . $sep . basename($after['filePath']);
rename($file1, $file1 . '.away');
$after = $approve('FT-approve', $alb);
ok('D09 a file that cannot be moved leaves the photo waiting', $after['status'] === 'pending_approval' && str_starts_with(str_replace('\\', '/', $after['filePath']), 'queue/'), json_encode([$after['status'], $after['filePath']]));
rename($file1 . '.away', $file1);
$after = $approve('FT-approve', $alb);
ok('D10 and into this organisation\'s album it is approved and moved', $after['status'] === 'approved' && str_replace('\\', '/', $after['filePath']) === 'album-' . $alb . '/' . basename($file1) && is_file(dirname($oldPath, 2) . $sep . 'album-' . $alb . $sep . basename($file1)), json_encode([$after['status'], $after['filePath']]));
q('DELETE FROM tblPhotoAlbum WHERE albumID = ?', 'i', [$theirs]);
q('DELETE FROM tblSites WHERE siteID = ?', 'i', [$otherSite]);
foreach ($tmp as $t) {
    @unlink($t);
}

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
