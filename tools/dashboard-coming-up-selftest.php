<?php
// Path: tools/dashboard-coming-up-selftest.php
/**
 * -----------------------------------------------------------------------------
 * What the home page shows, and the two History tabs 🏠🧪 (#1238, package B)
 * -----------------------------------------------------------------------------
 * REAL MySQL and PHP's built-in web server. The home page lists the next three
 * events the signed-in person may see (not a draft, not one that is over, not
 * one from a paused outside calendar), its RSVP buttons really store an
 * answer, the latest notice is shown, the welcome tour waits while the set-up
 * checklist is on screen, and History's two tabs show only this
 * organisation's records.
 *
 * WHAT IT CANNOT PROVE: how any of it looks, at 390px or in dark mode; and
 * that answering brings the person back to the home page (`back=home` is read
 * by calendar/rsvp.php, which has its own tests).
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… [SELFTEST_DB_PASS=…] \
 *         [SELFTEST_WEB_PORT=9938] php tools/dashboard-coming-up-selftest.php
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
$child = sys_get_temp_dir() . $sep . 'dashboard-coming-up-' . bin2hex(random_bytes(6));
$state['child'] = $child;
register_shutdown_function(static function () use (&$state): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
    }
    if ($state['child'] !== null && is_file($state['child'] . DIRECTORY_SEPARATOR . 'dashboard-coming-up.marker') === true) {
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
file_put_contents($child . $sep . 'dashboard-coming-up.marker', 'made by tools/dashboard-coming-up-selftest.php');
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
// Written by tools/dashboard-coming-up-selftest.php for ONE run. Test only.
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

$port = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9938;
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
    $ids = array_map(static fn (array $r): int => (int) $r['userID'], rows($db, "SELECT `userID` FROM `tblUsers` WHERE `emailAddress` LIKE '%@dcu.invalid'"));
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
        run($db, "DELETE FROM `tblInvitation` WHERE `email` LIKE '%@dcu.invalid'");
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

$password = 'Fp' . bin2hex(random_bytes(8)) . '!9x';
$make = static function (string $name, int $admin) use ($db, $site, $password): int {
    run($db, 'INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`, `createdAt`) VALUES (?, ?, 1, ?, ?, NOW())', 'ssii', ['Selftest ' . $name, $name . '@dcu.invalid', $admin, $admin]);
    $id = (int) $db->insert_id;
    run($db, 'INSERT INTO `tblUserSites` (`siteID`, `userID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$site, $id, $admin]);
    run($db, 'DELETE FROM `tblLocalAccounts` WHERE `username` = ?', 's', ['dcu-' . $name]);
    run($db, 'INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$id, 'dcu-' . $name, password_hash($password, PASSWORD_DEFAULT)]);

    return $id;
};
$signIn = static function (?string $who) use ($http, $tokenOn, $jar, $password): void {
    @unlink($jar);
    if ($who === null) {
        return;
    }
    $token = $tokenOn($http('GET', '/login')['body']);
    $in = $http('POST', '/login', ['csrf_token' => $token, 'username' => 'dcu-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("signing in as {$who} did not answer a redirect (HTTP {$in['status']})");
    }
};

$member = $make('member', 0);
$orgAdmin = $make('orgadmin', 0);
run($db, 'UPDATE `tblUsers` SET `isAdmin` = 1 WHERE `userID` = ?', 'i', [$orgAdmin]);
run($db, 'UPDATE `tblUserSites` SET `isSiteAdmin` = 1 WHERE `userID` = ?', 'i', [$orgAdmin]);

$set = static function (string $key, string $value) use ($db): void {
    run($db, 'DELETE FROM `tblSettings` WHERE `siteID` IS NULL AND `settingKey` = ?', 's', [$key]);
    run($db, "INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, ?, ?, '', 0)", 'ss', [$key, $value]);
};
$set('calendar.enabled', 'true');
$set('announcements.enabled', 'true');
$set('portal.first_run.dismissed', '0');

$clean = static function () use ($db): void {
    run($db, "DELETE FROM `tblEventRSVPs` WHERE `eventID` IN (SELECT `eventID` FROM `tblEvents` WHERE `eventSlug` LIKE 'dcu-%')");
    run($db, "DELETE FROM `tblEvents` WHERE `eventSlug` LIKE 'dcu-%'");
    run($db, "DELETE FROM `tblExternalFeeds` WHERE `name` = 'DCU paused'");
    run($db, "DELETE FROM `tblAnnouncements` WHERE `slug` LIKE 'dcu-%'");
    run($db, "DELETE FROM `tblTours` WHERE `version` = 'dcu'");
    run($db, "DELETE FROM `tblActivityLogs` WHERE `activityType` LIKE 'Dcu%'");
    run($db, "DELETE FROM `tblAuditTrail` WHERE `tableName` LIKE 'tblDcu%'");
    run($db, "DELETE FROM `tblSites` WHERE `siteKey` = 'dcu-other'");
};
$clean();
register_shutdown_function(static function () use ($clean, $wipe): void {
    try {
        $clean();
        $wipe();
    } catch (Throwable $e) {
        echo "  ! the clean-up could not finish ({$e->getMessage()})\n";
    }
});

$event = static function (string $key, int $days, string $status, ?int $feed = null) use ($db, $site): int {
    $start = (new DateTimeImmutable('now', new DateTimeZone('Europe/London')))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d') . ' 10:00:00';
    $end   = substr($start, 0, 10) . ' 11:00:00';
    run($db, "INSERT INTO `tblEvents` (`siteID`, `externalFeedID`, `importLevel`, `eventSlug`, `eventName`, `startDateTime`, `endDateTime`, `timezone`, `status`, `isPublic`, `isDeleted`) "
        . "VALUES (?, ?, 'public', ?, ?, ?, ?, 'Europe/London', ?, 0, 0)", 'iisssss', [$site, $feed, 'dcu-' . $key, 'Event ' . $key, $start, $end, $status]);

    return (int) $db->insert_id;
};
run($db, "INSERT INTO `tblExternalFeeds` (`siteID`, `name`, `url`, `audienceLevel`, `isActive`) VALUES (?, 'DCU paused', 'https://feed.invalid/x.ics', 'public', 0)", 'i', [$site]);
$feed   = (int) $db->insert_id;
$over   = $event('over', -2, 'published');
$draft  = $event('draft', 1, 'draft');
$paused = $event('paused', 1, 'published', $feed);
$first  = $event('first', 2, 'published');
$second = $event('second', 3, 'published');
$third  = $event('third', 4, 'published');
$fourth = $event('fourth', 5, 'published');

$shown = static function (string $body): array {
    preg_match_all('/data-coming-up-event="(\d+)"/', $body, $m);

    return array_map('intval', $m[1]);
};

head('A. What is coming up');
$signIn('member');
$home = $http('GET', '/dashboard')['body'];
check('A1 the page finished', str_contains($home, '</html>'));
check('A2 exactly the next three events this member may see, soonest first', $shown($home) === [$first, $second, $third], json_encode($shown($home)));
check('A3 a draft is left out', in_array($draft, $shown($home), true) === false);
check('A4 an event that is over is left out', in_array($over, $shown($home), true) === false);
check('A5 an event from a paused outside calendar is left out', in_array($paused, $shown($home), true) === false);
run($db, 'UPDATE `tblExternalFeeds` SET `isActive` = 1 WHERE `feedID` = ?', 'i', [$feed]);
check('A6 and is listed once its calendar is on, so it was the rule that hid it', in_array($paused, $shown($http('GET', '/dashboard')['body']), true));
run($db, 'UPDATE `tblExternalFeeds` SET `isActive` = 0 WHERE `feedID` = ?', 'i', [$feed]);

head('B. Answering from the home page');
$home = $http('GET', '/dashboard')['body'];
check('B1 the buttons post to the RSVP address, asking to come back home', preg_match('#<form method="post" action="/calendar/rsvp" data-coming-up-rsvp>.*?name="back" value="home"#s', $home) === 1);
$http('POST', '/calendar/rsvp', ['csrf_token' => $tokenOn($home), 'eventID' => (string) $first, 'slug' => 'dcu-first', 'back' => 'home', 'response' => 'going']);
check('B2 Going is stored', (rows($db, 'SELECT `response` FROM `tblEventRSVPs` WHERE `eventID` = ? AND `userID` = ?', 'ii', [$first, $member])[0]['response'] ?? '') === 'going');
$home = $http('GET', '/dashboard')['body'];
check('B3 and the button shows it as chosen', preg_match('/value="going" class="btn flex-fill btn-success" aria-pressed="true"/', $home) === 1);
$http('POST', '/calendar/rsvp', ['csrf_token' => $tokenOn($home), 'eventID' => (string) $first, 'slug' => 'dcu-first', 'back' => 'home', 'response' => 'not_going']);
check('B4 Can\'t go is stored', (rows($db, 'SELECT `response` FROM `tblEventRSVPs` WHERE `eventID` = ? AND `userID` = ?', 'ii', [$first, $member])[0]['response'] ?? '') === 'not_going');

head('C. The latest notice');
$notice = static function (string $key, int $pinned, int $published) use ($db, $site): void {
    run($db, "INSERT INTO `tblAnnouncements` (`siteID`, `title`, `slug`, `body`, `isPinned`, `isPublished`) VALUES (?, ?, ?, 'Body', ?, ?)", 'issii', [$site, 'Notice ' . $key, 'dcu-' . $key, $pinned, $published]);
};
run($db, 'UPDATE `tblAnnouncements` SET `isPublished` = 0');
$notice('plain', 0, 1);
$notice('unpublished', 0, 0);
$home = $http('GET', '/dashboard')['body'];
check('C1 the newest published announcement is shown', str_contains($home, 'data-latest-notice') && str_contains($home, 'Notice plain'));
check('C2 an unpublished one is not', str_contains($home, 'Notice unpublished') === false);
$notice('pinned', 1, 1);
$home = $http('GET', '/dashboard')['body'];
check('C3 a pinned one comes first', str_contains($home, 'Notice pinned') && str_contains($home, 'Notice plain') === false);

head('D. One welcome, and the tour');
run($db, "UPDATE `tblTours` SET `isActive` = 0 WHERE `tourKey` = 'welcome'");
run($db, "INSERT INTO `tblTours` (`tourKey`, `version`, `title`, `steps`) VALUES ('welcome', 'dcu', 'DCU tour', ?)", 's', [json_encode([['title' => 'Hi', 'body' => 'There']])]);
$tour = static function (string $query) use ($http): string {
    $json = json_decode($http('GET', '/api/tours/active' . $query)['body'], true);

    return (string) ($json['data']['version'] ?? '');
};
$home = $http('GET', '/dashboard')['body'];
check('D1 a member has no checklist', str_contains($home, 'portal-first-run') === false);
check('D2 and is offered the welcome tour by itself', $tour('') === 'dcu');
$signIn('orgadmin');
$home = $http('GET', '/dashboard')['body'];
check('D3 an administrator sees the checklist', str_contains($home, 'portal-first-run'));
check('D4 which does not say welcome a second time', substr_count(html_entity_decode($home, ENT_QUOTES, 'UTF-8'), 'Get your portal ready') === 1 && preg_match('#<h2[^>]*>(?:(?!</h2>).)*Welcome to#s', $home) === 0);
check('D5 and offers the tour as a button', str_contains($home, 'id="portal-take-tour"'));
check('D6 the tour does not start by itself while the checklist is showing', $tour('') !== 'dcu');
check('D7 the button gets it', $tour('?take=1') === 'dcu');
// Dismissing is a global administrator's press; what it stores is set here.
$set('portal.first_run.dismissed', '1');
$http('GET', '/dashboard');
check('D8 with the checklist dismissed it starts by itself again', $tour('') === 'dcu');

head('E. History, and the admin home page');
run($db, "INSERT INTO `tblSites` (`siteName`, `siteKey`) VALUES ('DCU other', 'dcu-other')");
$other = (int) $db->insert_id;
foreach ([[$site, 'Ours'], [$other, 'Theirs']] as [$org, $whose]) {
    run($db, 'INSERT INTO `tblActivityLogs` (`siteID`, `userID`, `activityType`, `activityDescription`) VALUES (?, ?, ?, ?)', 'iiss', [$org, $orgAdmin, 'Dcu' . $whose, 'dcu record ' . $whose]);
    run($db, "INSERT INTO `tblAuditTrail` (`siteID`, `userID`, `tableName`, `recordID`, `action`) VALUES (?, ?, ?, 1, 'update')", 'iis', [$org, $orgAdmin, 'tblDcu' . $whose]);
}
$act = $http('GET', '/admin/activity')['body'];
$aud = $http('GET', '/admin/audit')['body'];
foreach (['activity' => $act, 'changes' => $aud] as $name => $page) {
    check("E1 {$name}: the page finished and has both tabs", str_contains($page, '</html>') && str_contains($page, 'data-history-tabs') && str_contains($page, 'Who did what') && str_contains($page, 'Changes made'));
}
check('E2 Who did what shows this organisation\'s record', str_contains($act, 'DcuOurs'));
check('E3 and not another organisation\'s', str_contains($act, 'DcuTheirs') === false);
check('E4 Changes made shows this organisation\'s record', str_contains($aud, 'Ours'));
check('E5 and not another organisation\'s', str_contains($aud, 'Theirs') === false);
$adminPage = $http('GET', '/admin')['body'];
// Only the page's own content: the top bar is a separate piece of work.
$adminHome = (string) strstr($adminPage, 'id="main-content"');
check('E6 the admin home page finished', str_contains($adminHome, '</html>'));
check('E7 it has no "Old Settings" tile', str_contains($adminHome, 'Old Settings') === false);
check('E8 it has one History tile and a Technical section', str_contains($adminHome, 'History') && str_contains($adminHome, 'data-admin-technical') && str_contains($adminHome, 'Audit Trail') === false, json_encode([str_contains($adminHome, 'History'), str_contains($adminHome, 'data-admin-technical'), preg_match('/.{200}Audit Trail.{200}/s', $adminHome, $mm) === 1 ? $mm[0] : '']));

echo "\n" . ($failed === 0 ? "PASS — {$passed} passed, 0 failed\n" : "FAIL — {$passed} passed, {$failed} failed\n");
exit($failed === 0 ? 0 : 1);
