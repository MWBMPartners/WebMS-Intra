<?php
// Path: tools/db-session-zone-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The database speaks UTC; the pages speak the organisation's clock 🕰️🧪 (#1232)
 * -----------------------------------------------------------------------------
 * WHY IT EXISTS: on DreamHost the MySQL server's own zone is
 * America/Los_Angeles. The portal took the server's zone for its session, so
 * `NOW()` wrote Californian times and every page printed them raw: a UK
 * organisation's activity log said 14:32 at 22:32. Every other test here runs
 * on a server set to UTC, where the fault cannot happen, so none could see it.
 *
 * So this test makes the server's GLOBAL zone America/Los_Angeles for the run
 * (and puts it back), which is what a new connection to such a host is handed,
 * and then checks, on the real classes and the real pages:
 *
 *   A  A plain connection is on Californian time (the control: without it the
 *      rest could pass on a UTC server), and DbServer::connect() is on +00:00.
 *   B  A Europe/London organisation's Activity page shows 22:32 for a moment at
 *      22:32 UTC in December and for one at 21:32 UTC in July, never 14:32;
 *      and a row the database stamps itself shows the London time now.
 *   C  Both clock-change nights of 2026 (29 March, 25 October), on the page.
 *   D  Moments PHP makes: an invitation's expiry for a Sydney organisation is
 *      right to the minute, and an announcement's "expires at", typed as 19:00
 *      on the Sydney clock, is stored as 08:00 UTC and offered back as 19:00.
 *   E  Site::forceContext() changes the zone a moment is shown in.
 *   F  A wall-clock event time of 19:00 is still 19:00 on both connections.
 *   G  A backup and a whole restore leave every stored moment identical.
 *
 * WHAT IT CANNOT PROVE: the other pages that print a moment (they use the same
 * I18n::formatMoment(), but only the Activity page is driven here); MariaDB.
 *
 * NEEDS a server that knows zones by name (the official MySQL image does) and
 * an account that may SET GLOBAL time_zone (root may). It refuses otherwise.
 * It changes the server's GLOBAL zone while it runs, so nothing else should
 * use that server at the same time.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… [SELFTEST_DB_PASS=…] \
 *         [SELFTEST_WEB_PORT=9979] php tools/db-session-zone-selftest.php
 *         The database must already hold web/_sql/full_schema.sql.
 * Exit:   0 only when every check ran and passed; 1 on a failure; 2 refused.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1232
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


// 🌉 Make the server what DreamHost's is, and put it back however the run ends.
//    THIS connection keeps UTC, so what the test writes and reads is UTC.
if ($db->query("SELECT CONVERT_TZ('2026-07-01 12:00:00', '+00:00', 'America/Los_Angeles')")->fetch_row()[0] === null) {
    refuse('the database server does not know time zones by name');
}
$globalWas = (string) $db->query('SELECT @@global.time_zone')->fetch_row()[0];
register_shutdown_function(static function () use ($db, $globalWas): void {
    try {
        $db->query("SET GLOBAL time_zone = '" . $db->real_escape_string($globalWas) . "'");
    } catch (Throwable $e) {
        echo "  ! the server's global time zone could not be put back to {$globalWas}\n";
    }
});
try {
    $db->query("SET GLOBAL time_zone = 'America/Los_Angeles'");
} catch (Throwable $e) {
    refuse('this account may not SET GLOBAL time_zone (' . $e->getMessage() . ')');
}
$db->query("SET time_zone = '+00:00'");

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
$child = sys_get_temp_dir() . $sep . 'db-session-zone-' . bin2hex(random_bytes(6));
$state['child'] = $child;
register_shutdown_function(static function () use (&$state): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
    }
    if ($state['child'] !== null && is_file($state['child'] . DIRECTORY_SEPARATOR . 'db-session-zone.marker') === true) {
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
file_put_contents($child . $sep . 'db-session-zone.marker', 'made by tools/db-session-zone-selftest.php');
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
// Written by tools/db-session-zone-selftest.php for ONE run. Test only.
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

$port = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9979;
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
    $ids = array_map(static fn (array $r): int => (int) $r['userID'], rows($db, "SELECT `userID` FROM `tblUsers` WHERE `emailAddress` LIKE '%@dsz.invalid'"));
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
        run($db, "DELETE FROM `tblInvitation` WHERE `email` LIKE '%@dsz.invalid'");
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

$password = 'Dz' . bin2hex(random_bytes(8)) . '!9x';
$make = static function (string $name, int $admin) use ($db, $site, $password): int {
    run($db, 'INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`, `createdAt`) VALUES (?, ?, 1, ?, ?, NOW())', 'ssii', ['Selftest ' . $name, $name . '@dsz.invalid', $admin, $admin]);
    $id = (int) $db->insert_id;
    run($db, 'INSERT INTO `tblUserSites` (`siteID`, `userID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$site, $id, $admin]);
    run($db, 'DELETE FROM `tblLocalAccounts` WHERE `username` = ?', 's', ['dsz-' . $name]);
    run($db, 'INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$id, 'dsz-' . $name, password_hash($password, PASSWORD_DEFAULT)]);

    return $id;
};
$signIn = static function (?string $who) use ($http, $tokenOn, $jar, $password): void {
    @unlink($jar);
    if ($who === null) {
        return;
    }
    $token = $tokenOn($http('GET', '/login')['body']);
    $in = $http('POST', '/login', ['csrf_token' => $token, 'username' => 'dsz-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("signing in as {$who} did not answer a redirect (HTTP {$in['status']})");
    }
};

$make('admin', 1);
$signIn('admin');

$zoneWas = rows($db, 'SELECT `timezone` FROM `tblSites` WHERE `siteID` = ?', 'i', [$site]);
$orgZone = static function (string $zone) use ($db, $site): void {
    run($db, 'UPDATE `tblSites` SET `timezone` = ? WHERE `siteID` = ?', 'si', [$zone, $site]);
};
$tidy = static function () use ($db): void {
    run($db, "DELETE FROM `tblActivityLogs` WHERE `activityType` = 'DbSessionZoneSelftest'");
    run($db, "DELETE FROM `tblAnnouncements` WHERE `title` = 'Selftest session zone'");
    run($db, "DELETE FROM `tblEvents` WHERE `eventSlug` = 'selftest-session-zone'");
    run($db, "DELETE FROM `tblSites` WHERE `siteKey` = 'selftest-session-zone'");
};
register_shutdown_function(static function () use ($db, $orgZone, $zoneWas, $tidy): void {
    try {
        $tidy();
        if ($zoneWas !== []) {
            $orgZone((string) $zoneWas[0]['timezone']);
        }
    } catch (Throwable $e) {
        echo "  ! the clean-up could not finish ({$e->getMessage()})\n";
    }
});
$tidy();

head('A. The session');
$plain = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$gap   = (int) $plain->query('SELECT TIMESTAMPDIFF(HOUR, NOW(), UTC_TIMESTAMP())')->fetch_row()[0];
check('A1 control: a plain connection to this server is 7 or 8 hours behind UTC', $gap === 7 || $gap === 8, (string) $gap);
$portalDb = \Portal\Core\DbServer::connect($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$zone = (string) $portalDb->query('SELECT @@session.time_zone')->fetch_row()[0];
check("A2 the portal's own connection is on +00:00", $zone === '+00:00', $zone);
$off = (int) $portalDb->query('SELECT ABS(TIMESTAMPDIFF(SECOND, NOW(), UTC_TIMESTAMP()))')->fetch_row()[0];
check('A3 and its NOW() is UTC', $off < 2, (string) $off);

head('B. The Activity page of a Europe/London organisation');
$orgZone('Europe/London');
$rowAt = static function (string $utc, string $mark) use ($db, $site): void {
    run($db, "INSERT INTO `tblActivityLogs` (`siteID`, `activityType`, `activityDescription`, `timestamp`) VALUES (?, 'DbSessionZoneSelftest', ?, ?)", 'iss', [$site, $mark, $utc]);
};
$rowAt('2026-12-16 22:32:00', 'winter');
$rowAt('2026-07-01 21:32:00', 'summer');
$rowAt('2026-03-29 00:59:00', 'spring before');
$rowAt('2026-03-29 01:01:00', 'spring after');
$rowAt('2026-10-25 00:30:00', 'autumn first');
$rowAt('2026-10-25 01:30:00', 'autumn second');
$rowAt('2026-10-25 02:30:00', 'autumn after');
$page = $http('GET', '/admin/activity?type=DbSessionZoneSelftest')['body'];
$has  = static function (string $clock) use ($page): bool {
    return str_contains($page, '<small>' . $clock . '</small>');
};
check('B1 22:32 UTC in December is shown as 22:32', $has('2026-12-16 22:32:00'), substr(strip_tags($page), 0, 300));
check('B2 21:32 UTC in July is shown as 22:32', $has('2026-07-01 22:32:00'));
check('B3 neither is shown as 14:32', str_contains($page, '14:32') === false);
check('B4 nor raw, an hour out, in summer', $has('2026-07-01 21:32:00') === false);
// A row the DATABASE stamps, through the portal's own connection: the write and the read together.
$portalDb->query("INSERT INTO `tblActivityLogs` (`siteID`, `activityType`, `activityDescription`, `timestamp`) VALUES (" . (int) $site . ", 'DbSessionZoneSelftest', 'stamped', NOW())");
$stamped = (int) $db->query("SELECT UNIX_TIMESTAMP(`timestamp`) FROM `tblActivityLogs` WHERE `activityDescription` = 'stamped'")->fetch_row()[0];
check('B5 a row stamped with NOW() holds the real moment', abs($stamped - time()) < 120, (string) ($stamped - time()));
// Judged against THIS machine's clock, not against what was stored: the column is a DATETIME, so a row
// stamped in Californian time reads back consistently and only a comparison with the real time can see it.
$freshPage = $http('GET', '/admin/activity?type=DbSessionZoneSelftest')['body'];
$londonNow = [];
for ($back = 0; $back <= 180; $back++) {
    $londonNow[] = '<small>' . (new DateTimeImmutable('@' . (time() - $back)))->setTimezone(new DateTimeZone('Europe/London'))->format('Y-m-d H:i:s') . '</small>';
}
$seen = false;
foreach ($londonNow as $cell) {
    if (str_contains($freshPage, $cell) === true) {
        $seen = true;
        break;
    }
}
check('B6 and the page shows it at the time on a London clock now', $seen, $londonNow[0]);

head('C. The nights the clocks change');
check('C1 00:59 UTC on 29 March is 00:59', $has('2026-03-29 00:59:00'));
check('C2 01:01 UTC on 29 March is 02:01', $has('2026-03-29 02:01:00'));
check('C3 00:30 UTC on 25 October is 01:30, still summer time', $has('2026-10-25 01:30:00'));
check('C4 01:30 UTC on 25 October is 01:30 again', substr_count($page, '<small>2026-10-25 01:30:00</small>') === 2);
check('C5 02:30 UTC on 25 October is 02:30', $has('2026-10-25 02:30:00'));

head('D. Moments PHP makes, for a Sydney organisation');
$orgZone('Australia/Sydney');
$csrf   = $tokenOn($http('GET', '/invites/new')['body']);
$before = time();
$sent   = $http('POST', '/invites/save', ['csrf_token' => $csrf, 'emails' => 'expiry@dsz.invalid', 'role' => 'user', 'expiryDays' => '7']);
$inv    = rows($db, "SELECT UNIX_TIMESTAMP(`expiresAt`) AS `e` FROM `tblInvitation` WHERE `email` = 'expiry@dsz.invalid'");
$want   = $before + 7 * 86400;
check('D1 an invitation for seven days expires seven days from now, to the minute', $inv !== [] && abs((int) $inv[0]['e'] - $want) < 60, $inv === [] ? 'no invitation: HTTP ' . $sent['status'] : (string) ((int) $inv[0]['e'] - $want) . ' seconds out');
$csrf = $tokenOn($http('GET', '/announcements/manage')['body']);
$http('POST', '/announcements/save', ['csrf_token' => $csrf, 'title' => 'Selftest session zone', 'body' => 'Words.', 'priority' => 'normal', 'isPublished' => '1', 'expiresAt' => '2030-01-10T19:00']);
$ann = rows($db, "SELECT `announcementID`, `expiresAt` FROM `tblAnnouncements` WHERE `title` = 'Selftest session zone'");
check('D2 "expires 19:00" typed on a Sydney clock is stored as 08:00 UTC', $ann !== [] && $ann[0]['expiresAt'] === '2030-01-10 08:00:00', json_encode($ann));
$edit = $ann === [] ? '' : $http('GET', '/announcements/manage?edit=' . (int) $ann[0]['announcementID'])['body'];
check('D3 and the edit form offers it back as 19:00', str_contains($edit, '2030-01-10T19:00'));

head('E. Another organisation, another clock');
$orgZone('Europe/London');
run($db, "INSERT INTO `tblSites` (`siteName`, `siteKey`, `timezone`, `isActive`) VALUES ('Selftest session zone', 'selftest-session-zone', 'Pacific/Auckland', 1)");
$other = (int) $db->insert_id;
$set = static function (string $class, string $name, mixed $value): void {
    (new ReflectionProperty($class, $name))->setValue(null, $value);
};
$set(\Portal\Core\App::class, 'db', $portalDb);
$set(\Portal\Core\Site::class, 'enabled', true);
$set(\Portal\Core\Site::class, 'zoneInRow', true);
\Portal\Core\Site::forceContext($site);
$first = \Portal\Core\I18n::formatMoment('2026-12-16 22:32:00', 'Y-m-d H:i');
\Portal\Core\Site::forceContext($other);
$second = \Portal\Core\I18n::formatMoment('2026-12-16 22:32:00', 'Y-m-d H:i');
check('E1 in the London organisation 22:32 UTC is 22:32', $first === '2026-12-16 22:32', $first);
check('E2 after forceContext to the Auckland one it is 11:32 the next day', $second === '2026-12-17 11:32', $second);
\Portal\Core\Site::forceContext($site);

head('F. A time on a clock is left alone');
run($db, "INSERT INTO `tblEvents` (`siteID`, `eventSlug`, `eventName`, `startDateTime`, `endDateTime`, `timezone`, `status`) VALUES (?, 'selftest-session-zone', 'Selftest session zone', '2030-01-10 19:00:00', '2030-01-10 20:00:00', 'Europe/London', 'published')", 'i', [$site]);
$q = "SELECT `startDateTime` FROM `tblEvents` WHERE `eventSlug` = 'selftest-session-zone'";
$onPortal = (string) $portalDb->query($q)->fetch_row()[0];
$onPlain  = (string) $plain->query($q)->fetch_row()[0];
check('F1 a 19:00 event reads back as 19:00 on the portal connection', $onPortal === '2030-01-10 19:00:00', $onPortal);
check('F2 and on a Californian one: it is not a moment and nothing converts it', $onPlain === '2030-01-10 19:00:00', $onPlain);
check('F3 and it is printed as 19:00', str_contains(\Portal\Core\I18n::formatClockDateTime($onPortal, 'H:i'), '19:00'));

head('G. A backup, and a whole restore of it');
$moments = static function () use ($db): string {
    return json_encode([
        rows($db, "SELECT `activityDescription`, `timestamp`, UNIX_TIMESTAMP(`timestamp`) AS `u` FROM `tblActivityLogs` WHERE `activityType` = 'DbSessionZoneSelftest' ORDER BY `logID`"),
        rows($db, "SELECT `expiresAt` FROM `tblAnnouncements` WHERE `title` = 'Selftest session zone'"),
        rows($db, "SELECT `startDateTime` FROM `tblEvents` WHERE `eventSlug` = 'selftest-session-zone'"),
    ]);
};
$was    = $moments();
$backup = new \Portal\Core\DbBackup($portalDb, $child . $sep . 'backups');
$snap   = $backup->snapshot('db-session-zone-selftest');
check('G1 a snapshot is taken', ($snap['success'] ?? false) === true, (string) ($snap['error'] ?? ''));
run($db, "UPDATE `tblActivityLogs` SET `timestamp` = '2020-01-01 00:00:00' WHERE `activityType` = 'DbSessionZoneSelftest'");
$dir      = (string) ($snap['directory'] ?? '');
$restored = $dir === '' ? ['success' => false, 'error' => 'no snapshot'] : $backup->restoreAll(str_contains($dir, $sep) === true ? $dir : $backup->pathOf($dir));
check('G2 the whole restore succeeds', ($restored['success'] ?? false) === true, (string) ($restored['error'] ?? ''));
check('G3 every stored moment, and the event time, is exactly what it was', $moments() === $was, $was . ' / ' . $moments());
$zone = (string) $portalDb->query('SELECT @@session.time_zone')->fetch_row()[0];
check('G4 and the connection is still on +00:00 afterwards', $zone === '+00:00', $zone);

echo "\n" . ($failed === 0 ? "PASS — {$passed} passed, 0 failed\n" : "FAIL — {$passed} passed, {$failed} failed\n");
exit($failed === 0 ? 0 : 1);
