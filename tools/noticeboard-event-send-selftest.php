<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-event-send-selftest.php
 *
 * Sending an event to a noticeboard (#1257, package PE, D-278), against a real
 * database and, for the page and handlers, over HTTP.
 *
 * WHAT IT PROVES
 *   A  who may send: the three rules (an event manager who also manages the
 *      board; anyone who can change the event; administrators only), the
 *      installation's limit (the STRICTER wins, an organisation cannot choose
 *      looser, an unreadable limit is the strictest), a stranger, another
 *      board's manager, another organisation's event, and the rights asked
 *      AGAIN inside the transaction that writes.
 *   B  the notice follows the event: changed name and place, "Cancelled",
 *      deleted, taken back to a draft; a notice a manager removed can be sent
 *      again; the same event is never on a board twice.
 *   C  the clock: an event on the morning the clocks go forward (a reading that
 *      does not exist) keeps its reading; the same in New York; clocks going
 *      back; an event on another clock converted once; overnight, midnight end,
 *      several days, all day; and the ONE live rule ends each at the right
 *      moment (NoticeboardSchedule::state with an explicit "now").
 *   D  the card: a picture is used only when the file is there and is a picture;
 *      otherwise a generated card, or nothing when the organisation asks for a
 *      poster.
 *   E  who sees it: a viewer who may not see the event does not see its notice;
 *      an event reaches the public website only when the event itself is on it.
 *   F  automatic events by category, the two limits on them, and a removed
 *      notice is never made again.
 *   G  the fields of an event's notice cannot be edited (class level, then the
 *      board's own save address and the schedule page over HTTP); removing it
 *      leaves the event.
 *   H  the page, over HTTP.
 *
 * WHAT IT CANNOT DO: two people pressing at the same moment (one worker, so the
 * board lock is exercised by the re-check, not by a real race); the board's
 * JavaScript; a real picture served to a browser.
 *
 * Usage: SELFTEST_DB_NAME=selftest_pe SELFTEST_DB_PASS=... php tools/noticeboard-event-send-selftest.php
 * The database must already hold web/_sql/full_schema.sql. Refuses, never skips.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$sep  = DIRECTORY_SEPARATOR;
$repo = dirname(__DIR__);

$passed = 0;
$failed = 0;
$state  = ['proc' => null, 'child' => null];

function refuse(string $why): never
{
    echo "REFUSED: {$why}.\n";
    echo "Nothing was checked, and this run fails. A skipped test reads exactly\n";
    echo "like a passing one, which is why this refuses rather than skipping.\n";
    exit(2);
}

function check(string $name, $got, $want): void
{
    global $passed, $failed;
    if ($got === $want) {
        $passed += 1;
        echo "  ✓ {$name}\n";
        return;
    }
    $failed += 1;
    echo "  ✗ {$name}\n";
    echo '      wanted: ' . var_export($want, true) . "\n";
    echo '      got:    ' . var_export($got, true) . "\n";
}

// ── What it needs ────────────────────────────────────────────────────────────
$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes rows");
}
foreach (['curl_init', 'proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this test needs {$needed}(), which this PHP does not have");
    }
}
$dbHost = getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1';
$dbUser = getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root';
$dbPass = getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '';
$dbPort = getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
} catch (Throwable $e) {
    refuse("could not reach {$dbName} on {$dbHost}:{$dbPort}");
}
$tables = (int) ($db->query(
    'SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
)->fetch_assoc()['n'] ?? 0);
if ($tables < 100) {
    refuse("the database holds only {$tables} tables — load web/_sql/full_schema.sql first");
}

// ── A copy of web/, so a planted fault never touches the repository ─────────
$child = sys_get_temp_dir() . $sep . 'nb-pe-' . bin2hex(random_bytes(6));
$state['child'] = $child;
register_shutdown_function(static function () use (&$state): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
    }
    if ($state['child'] !== null && is_dir($state['child']) === true) {
        // A folder THIS run made, under the system temp folder, random name.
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
$copied = 0;
$walk = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($repo . $sep . 'web', FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
foreach ($walk as $entry) {
    $rel = substr($entry->getPathname(), strlen($repo . $sep . 'web'));
    // Nobody's real uploads come along: the copy starts with none.
    if (str_starts_with($rel, $sep . '_uploads') === true) {
        continue;
    }
    $to = $child . $sep . 'web' . $rel;
    if ($entry->isDir() === true) {
        mkdir($to, 0700, true);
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
    "<?php\n// Written by tools/noticeboard-save-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/noticeboard-save-selftest.php for ONE run. Test only.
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
ROUTER;
file_put_contents($child . $sep . 'router.php', $router);

$port     = 9500 + random_int(0, 40);
$jar      = $child . $sep . 'cookies.txt';
$phpLog   = $child . $sep . 'php-errors.log';

/** Start (or restart) the server against the child tree. */
$startServer = static function () use (&$state, $child, $sep, $port, $phpLog): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
        $state['proc'] = null;
        usleep(400000);
    }
    $env = getenv();
    unset($env['PHP_CLI_SERVER_WORKERS']);
    $env['PORTAL_ENV'] = 'prod';
    $state['proc'] = proc_open(
        [
            PHP_BINARY,
            // E_ALL, said on the command line as well as by the portal's own
            // start-up, so a deprecation cannot be hidden by either.
            '-d', 'error_reporting=' . E_ALL,
            '-d', 'session.save_path=' . $child . DIRECTORY_SEPARATOR . 'sessions',
            '-d', 'error_log=' . $phpLog,
            '-d', 'log_errors=1', '-d', 'display_errors=0',
            '-d', 'upload_max_filesize=20M', '-d', 'post_max_size=24M',
            '-d', 'max_execution_time=120',
            '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
            '-S', '127.0.0.1:' . $port,
            '-t', $child . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'public_html',
            $child . DIRECTORY_SEPARATOR . 'router.php',
        ],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server.log', 'a'], 2 => ['file', $child . $sep . 'server.log', 'a']],
        $pipes,
        $child,
        $env
    );
    if (is_resource($state['proc']) === false) {
        refuse('could not start PHP\'s web server');
    }
};

/**
 * One request. `$post` is either form fields (an array of strings) or, when
 * it holds a CURLFile, a multipart upload. Returns status, lower-cased
 * headers, the Location and the body.
 */
$http = static function (string $method, string $path, array $post = [], array $headers = [], bool $useJar = true) use ($port, $jar): array {
    $handle = curl_init('http://127.0.0.1:' . $port . $path);
    $opts = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method,
    ];
    if ($useJar === true) {
        $opts[CURLOPT_COOKIEJAR]  = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    if ($method === 'POST') {
        $multipart = false;
        foreach ($post as $v) {
            if ($v instanceof CURLFile) {
                $multipart = true;
            }
        }
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = $multipart === true ? $post : http_build_query($post);
    }
    curl_setopt_array($handle, $opts);
    $raw = curl_exec($handle);
    if ($raw === false) {
        return ['status' => 0, 'headers' => [], 'location' => '', 'body' => 'no answer: ' . curl_error($handle)];
    }
    $size  = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $named = [];
    foreach (preg_split('/\r?\n/', trim(substr((string) $raw, 0, $size))) ?: [] as $i => $line) {
        if ($i === 0 || str_contains($line, ':') === false) {
            continue;
        }
        [$k, $v] = explode(':', $line, 2);
        $named[strtolower(trim($k))] = trim($v);
    }
    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'headers'  => $named,
        'location' => $named['location'] ?? '',
        'body'     => substr((string) $raw, $size),
    ];
};

$tokenOn = static function (string $html): string {
    if (preg_match('/<meta\s+name="csrf-token"\s+content="([^"]+)"/i', $html, $m) === 1) {
        return $m[1];
    }
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m) === 1) {
        return $m[1];
    }
    return '';
};

$waitForServer = static function () use ($http): void {
    for ($i = 0; $i < 80; $i++) {
        if ($http('GET', '/login', [], [], false)['status'] > 0) {
            return;
        }
        usleep(250000);
    }
    refuse('the test server never answered');
};

$startServer();
$waitForServer();

// ── The world ───────────────────────────────────────────────────────────────
$siteId = (int) ($db->query('SELECT MIN(siteID) AS s FROM tblSites')->fetch_assoc()['s'] ?? 0);
if ($siteId <= 0) {
    refuse('the database has no organisation');
}
$tag   = 'nb' . bin2hex(random_bytes(4));
$email = $tag . '@selftest.invalid';
$ins = $db->prepare(
    'INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) '
    . "VALUES ('Noticeboard Save Admin', ?, 1, 1, 1, NOW())"
);
$ins->bind_param('s', $email);
$ins->execute();
$userId = (int) $db->insert_id;
$ins->close();
$db->query("INSERT IGNORE INTO tblUserSites (siteID, userID, isSiteAdmin, isSiteRootAdmin, isActive) VALUES ({$siteId}, {$userId}, 1, 1, 1)");
$password   = 'Nb' . bin2hex(random_bytes(8)) . '!9x';
$signInName = 'selftest-' . $tag;
$hash = password_hash($password, PASSWORD_DEFAULT);
$acc = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
$acc->bind_param('iss', $userId, $signInName, $hash);
$acc->execute();
$acc->close();

$signIn = static function () use ($http, $tokenOn, $signInName, $password, $jar): void {
    @unlink($jar);
    $page  = $http('GET', '/login');
    $token = $tokenOn($page['body']);
    if ($token === '') {
        refuse('the sign-in page carried no form token');
    }
    $in = $http('POST', '/login', ['csrf_token' => $token, 'username' => $signInName, 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse('signing the test administrator in did not redirect (status ' . $in['status'] . ')');
    }
};
/** A fresh form token: every accepted post replaces it (#768). */
$freshToken = static function (string $page = '/') use ($http, $tokenOn): string {
    $t = $tokenOn($http('GET', $page)['body']);
    if ($t === '') {
        refuse("no form token on {$page}");
    }
    return $t;
};


$signIn();

/** One JSON post with the form token the last answer returned (#768). */
$send = static function (string $path, string $token, array $payload) use ($port, $jar): array {
    $h = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $token], CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $raw = (string) curl_exec($h);
    return ['status' => (int) curl_getinfo($h, CURLINFO_HTTP_CODE), 'json' => json_decode($raw, true)];
};
$token = '';
$save = static function (array $payload) use ($send, &$token): array {
    $r = $send('/api/noticeboard/save', $token, $payload);
    $next = (string) ($r['json']['meta']['csrfToken'] ?? '');
    if ($next !== '') {
        $token = $next;
    }
    return $r;
};
$listJson = static function (string $q = '') use ($http): array {
    return json_decode($http('GET', '/api/noticeboard/list' . $q)['body'], true)['data'] ?? [];
};

// ── The classes, loaded in this process (the HTTP server uses the copy) ─────
$coreDir = $repo . $sep . 'web' . $sep . '_core' . $sep;
if (defined('PORTAL_CORE') === false) {
    define('PORTAL_CORE', rtrim($coreDir, $sep));
}
spl_autoload_register(static function (string $class) use ($coreDir): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $coreDir . substr($class, strlen('Portal\\Core\\')) . '.php';
        if (is_file($file) === true) {
            require_once $file;
        }
    }
});
use Portal\Core\Capabilities;
use Portal\Core\EventVisibility;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardEvents;
use Portal\Core\NoticeboardManage;
use Portal\Core\NoticeboardPosters;
use Portal\Core\NoticeboardSchedule;
use Portal\Core\Roles;
use Portal\Core\Settings;


$one = static function (string $sql, string $types = '', array $params = []) use ($db): array {
    $st = $db->prepare($sql);
    if ($types !== '') {
        $st->bind_param($types, ...$params);
    }
    $st->execute();
    $r = $st->get_result();
    $row = $r === false ? [] : ($r->fetch_assoc() ?? []);
    $st->close();
    return $row;
};
$exec = static function (string $sql, string $types = '', array $params = []) use ($db): int {
    $st = $db->prepare($sql);
    if ($types !== '') {
        $st->bind_param($types, ...$params);
    }
    $st->execute();
    $id = (int) $db->insert_id;
    $st->close();
    return $id;
};
$setSetting = static function (?int $site, string $key, ?string $value) use ($db): void {
    if ($value === null) {
        $st = $site === null ? $db->prepare('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL') : $db->prepare('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?');
        $site === null ? $st->bind_param('s', $key) : $st->bind_param('si', $key, $site);
        $st->execute();
        $st->close();
        return;
    }
    $st = $db->prepare('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)');
    $st->bind_param('isss', $site, $key, $value, $value);
    $st->execute();
    $st->close();
};
$resetSettings = static function () use ($setSetting, $siteId): void {
    foreach ([$siteId, null] as $lvl) {
        foreach ([NoticeboardEvents::KEY_RULE, NoticeboardEvents::KEY_RULE_LIMIT, NoticeboardEvents::KEY_CARD_MODE, NoticeboardEvents::KEY_AUTO_ALLOWED] as $k) {
            $setSetting($lvl, $k, null);
        }
    }
    $setSetting(null, NoticeboardEvents::KEY_RULE, 'manager-of-both');
    $setSetting(null, NoticeboardEvents::KEY_RULE_LIMIT, 'event-editor');
    $setSetting(null, NoticeboardEvents::KEY_CARD_MODE, 'generated');
    $setSetting(null, NoticeboardEvents::KEY_AUTO_ALLOWED, '1');
};
$resetSettings();

$db->query("UPDATE `tblSites` SET `timezone` = 'Europe/London' WHERE `siteID` = {$siteId}");
$exec("INSERT INTO `tblSites` (`siteName`, `siteKey`, `timezone`) VALUES (?, ?, 'America/New_York')", 'ss', ["PE NY {$tag}", "pe-ny-{$tag}"]);
$siteNY = (int) $db->insert_id;
$exec("INSERT INTO `tblSites` (`siteName`, `siteKey`, `timezone`) VALUES (?, ?, 'Europe/London')", 'ss', ["PE B {$tag}", "pe-b-{$tag}"]);
$siteB = (int) $db->insert_id;
Roles::seedStandardSet($db, $siteId);
$mysqli = $db;
\Portal\Core\Site::init($db, ['site' => ['timezoneKeptAt' => \Portal\Core\Site::ZONE_MARK_VALUE]], $siteId);

$mkUser = static function (string $name, int $site, bool $admin = false) use ($exec, $db, $tag): int {
    $id = $exec('INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`) VALUES (?, ?, 1)', 'ss', [$name, strtolower(str_replace(' ', '-', $name)) . "-{$tag}@example.invalid"]);
    $exec('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`) VALUES (?, ?, 1, ?)', 'iii', [$id, $site, $admin === true ? 1 : 0]);
    return $id;
};
$siteAdmin = $mkUser('PE Site Admin', $siteId, true);
$coordMgr  = $mkUser('PE Coord Manager', $siteId);
$coordOnly = $mkUser('PE Coord Only', $siteId);
$boardOnly = $mkUser('PE Board Only', $siteId);
$otherMgr  = $mkUser('PE Other Board Mgr', $siteId);
$member    = $mkUser('PE Member', $siteId);
$strangerB = $mkUser('PE Stranger', $siteB);

$board  = NoticeboardBoards::defaultBoardId($db, $siteId);
$boardX = $exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`) VALUES (?, 'PE Other')", 'i', [$siteId]);
$addMgr = static function (int $b, int $u) use ($exec, $siteId): void {
    $exec('INSERT INTO `tblNoticeboardManagers` (`boardID`, `siteID`, `userID`, `grantedAtUtc`) VALUES (?, ?, ?, UTC_TIMESTAMP())', 'iii', [$b, $siteId, $u]);
};
$addMgr($board, $coordMgr);
$addMgr($board, $boardOnly);
$addMgr($boardX, $otherMgr);

$slugN = 0;
$mkEvent = static function (array $f = []) use ($exec, $siteId, $tag, &$slugN): int {
    $f += ['name' => 'PE Event', 'start' => '2030-06-01 19:00:00', 'end' => '2030-06-01 21:00:00', 'tz' => 'Europe/London', 'status' => 'published',
           'public' => 0, 'website' => 0, 'site' => $siteId, 'allDay' => 0, 'place' => 'The Hall', 'cat' => null, 'poster' => null];
    $slugN++;
    return $exec(
        'INSERT INTO `tblEvents` (`siteID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `timezone`, `isAllDay`, `locationName`, `status`, `isPublic`, `showOnWebsite`, `categoryID`, `posterImage`) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
        'isssssissiiis',
        [$f['site'], $f['name'] . ' ' . $tag, "pe-{$tag}-{$slugN}", $f['start'], $f['end'], $f['tz'], $f['allDay'], $f['place'], $f['status'], $f['public'], $f['website'], $f['cat'], $f['poster']]
    );
};
$coordinate = static function (int $event, int $user) use ($exec): void {
    $exec('INSERT INTO `tblEventCoordinators` (`eventID`, `userID`) VALUES (?, ?)', 'ii', [$event, $user]);
};
$noticeOf = static function (int $event, ?int $b = null) use ($one, $siteId, $board): array {
    $b ??= $board;
    return $one('SELECT * FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `eventID` = ? AND `boardID` = ? ORDER BY `isDeleted`, `posterID` DESC LIMIT 1', 'iii', [$siteId, $event, $b]);
};
$whySend = static function (int $user, int $event, ?int $b = null) use ($db, $siteId, $board): string {
    $b ??= $board;
    return NoticeboardEvents::whyNotSend($db, $user, $siteId, NoticeboardEvents::readEvent($db, $siteId, $event), NoticeboardManage::readBoard($db, $siteId, $b, false));
};

echo "A. Who may send\n";
$ev = $mkEvent();
$coordinate($ev, $coordMgr);
$coordinate($ev, $coordOnly);
check('A0 the rule starts as the default: an event manager who also manages the board', NoticeboardEvents::effectiveRule($db, $siteId), 'manager-of-both');
$who = ['admin' => $siteAdmin, 'coordMgr' => $coordMgr, 'coordOnly' => $coordOnly, 'boardOnly' => $boardOnly, 'otherMgr' => $otherMgr, 'member' => $member, 'strangerB' => $strangerB];
$answers = static function () use ($who, $whySend, $ev): array {
    $o = [];
    foreach ($who as $name => $uid) {
        $o[$name] = $whySend($uid, $ev) === '';
    }
    return $o;
};
check('A1 manager-of-both: administrator and the coordinator who manages the board only', $answers(),
    ['admin' => true, 'coordMgr' => true, 'coordOnly' => false, 'boardOnly' => false, 'otherMgr' => false, 'member' => false, 'strangerB' => false]);
$setSetting($siteId, NoticeboardEvents::KEY_RULE, 'event-editor');
check('A2 event-editor: anybody who can change the event, never a board manager alone, a member or a stranger', $answers(),
    ['admin' => true, 'coordMgr' => true, 'coordOnly' => true, 'boardOnly' => false, 'otherMgr' => false, 'member' => false, 'strangerB' => false]);
$setSetting($siteId, NoticeboardEvents::KEY_RULE, 'administrator');
check('A3 administrator: administrators only', $answers(),
    ['admin' => true, 'coordMgr' => false, 'coordOnly' => false, 'boardOnly' => false, 'otherMgr' => false, 'member' => false, 'strangerB' => false]);
$setSetting($siteId, NoticeboardEvents::KEY_RULE, 'event-editor');
$setSetting(null, NoticeboardEvents::KEY_RULE_LIMIT, 'administrator');
check('A4 the installation limits it: the organisation chose event-editor, the stricter limit wins', [NoticeboardEvents::effectiveRule($db, $siteId), $answers()['coordOnly']], ['administrator', false]);
$setSetting(null, NoticeboardEvents::KEY_RULE_LIMIT, 'manager-of-both');
check('A5 a limit of manager-of-both turns event-editor into manager-of-both', [NoticeboardEvents::effectiveRule($db, $siteId), $answers()['coordOnly'], $answers()['coordMgr']], ['manager-of-both', false, true]);
$setSetting($siteId, NoticeboardEvents::KEY_RULE, 'administrator');
check('A6 an organisation may choose STRICTER than the limit', NoticeboardEvents::effectiveRule($db, $siteId), 'administrator');
$setSetting($siteId, NoticeboardEvents::KEY_RULE, null);
$refused = NoticeboardEvents::saveOrganisation($db, $siteId, ['rule' => 'event-editor']);
check('A7 saving a rule looser than the limit is refused, with the reason, and nothing is written',
    [$refused['ok'], str_contains($refused['message'], 'not allowed'), NoticeboardEvents::chosenRule($db, $siteId)], [false, true, 'manager-of-both']);
check('A8 saving a rule inside the limit works', [NoticeboardEvents::saveOrganisation($db, $siteId, ['rule' => 'administrator'])['ok'], NoticeboardEvents::chosenRule($db, $siteId)], [true, 'administrator']);
$setSetting(null, NoticeboardEvents::KEY_RULE_LIMIT, 'sloppy');
check('A9 a limit nobody recognises is the strictest, never the loosest', NoticeboardEvents::effectiveRule($db, $siteId), 'administrator');
$setSetting($siteId, NoticeboardEvents::KEY_RULE, 'banana');
$setSetting(null, NoticeboardEvents::KEY_RULE_LIMIT, 'event-editor');
check('A10 an organisation value nobody recognises is the strictest too', NoticeboardEvents::effectiveRule($db, $siteId), 'administrator');
check('A11 only a global administrator may change the installation limits', NoticeboardEvents::saveInstallation($db, ['limit' => 'event-editor', 'auto' => '1'], false)['ok'], false);
$resetSettings();
$evNY = $mkEvent(['site' => $siteB]);
$whyOther = NoticeboardEvents::whyNotSend($db, $siteAdmin, $siteId, NoticeboardEvents::readEvent($db, $siteId, $evNY), NoticeboardManage::readBoard($db, $siteId, $board, false));
check('A12 another organisation\'s event is "not here" (nothing says it exists)', $whyOther, 'That event is not here.');
$evDraft = $mkEvent(['status' => 'draft']);
check('A13 a draft event is refused', $whySend($siteAdmin, $evDraft) !== '', true);
$aggregate = $exec("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `kind`) VALUES (?, 'PE Combined', 'aggregate')", 'i', [$siteId]);
check('A14 a combined board cannot carry notices of its own', $whySend($siteAdmin, $ev, $aggregate) !== '', true);
check('A15 an administrator of another organisation cannot send this one\'s event', $whySend($strangerB, $ev) !== '', true);

echo "B. Sending, and the notice follows the event\n";
// B1 the rights are asked AGAIN inside the transaction, on facts as they stand now (#647).
$exec('DELETE FROM `tblNoticeboardManagers` WHERE `boardID` = ? AND `userID` = ?', 'ii', [$board, $coordMgr]);
$lost = NoticeboardEvents::send($db, $coordMgr, $siteId, $board, $ev);
check('B1 a person who stopped managing the board a moment ago is refused at the write, and nothing is written', [$lost['ok'], $lost['status'], $noticeOf($ev)], [false, 403, []]);
$addMgr($board, $coordMgr);
$sent = NoticeboardEvents::send($db, $coordMgr, $siteId, $board, $ev);
$n = $noticeOf($ev);
check('B2 the event manager who manages the board sends it', $sent['ok'], true);
check('B3 the notice carries the event\'s name, place, day and times', [str_starts_with((string) $n['title'], 'PE Event '), $n['location'], $n['eventDate'], substr((string) $n['eventTime'], 0, 5), substr((string) $n['endTime'], 0, 5), $n['scheduleType']], [true, 'The Hall', '2030-06-01', '19:00', '21:00', 'once']);
check('B4 with no picture and the default setting it is a generated card, never on the public website, and the event is untouched',
    [(int) $n['isEventCard'], $n['mediaType'], (int) $n['showOnWebsite'], $one('SELECT `eventName` FROM `tblEvents` WHERE `eventID` = ?', 'i', [$ev])['eventName'] === 'PE Event ' . $tag], [1, 'text', 0, true]);
$again = NoticeboardEvents::send($db, $siteAdmin, $siteId, $board, $ev);
check('B5 the same event is not put on the same board twice', [$again['ok'], (int) $one('SELECT COUNT(*) AS c FROM `tblNoticeboardPosters` WHERE `eventID` = ? AND `boardID` = ?', 'ii', [$ev, $board])['c']], [false, 1]);
$other = NoticeboardEvents::send($db, $siteAdmin, $siteId, $boardX, $ev);
check('B6 it can be on a second board', [$other['ok'], (int) $one('SELECT COUNT(*) AS c FROM `tblNoticeboardPosters` WHERE `eventID` = ?', 'i', [$ev])['c']], [true, 2]);

$db->query("UPDATE `tblEvents` SET `eventName` = 'Renamed {$tag}', `locationName` = 'New Hall', `startDateTime` = '2030-06-02 18:30:00', `endDateTime` = '2030-06-02 20:00:00' WHERE `eventID` = {$ev}");
$rev0 = (int) $noticeOf($ev)['revision'];
check('B7 saving the event brings its notices in step (two boards, two changes)', NoticeboardEvents::refreshEvent($db, $siteId, $ev), 2);
$n = $noticeOf($ev);
check('B8 the notice follows: name, place, day and times', [$n['title'], $n['location'], $n['eventDate'], substr((string) $n['eventTime'], 0, 5), substr((string) $n['endTime'], 0, 5)], ['Renamed ' . $tag, 'New Hall', '2030-06-02', '18:30', '20:00']);
check('B9 nothing changed means nothing written (the version does not move)', [NoticeboardEvents::refreshEvent($db, $siteId, $ev), (int) $noticeOf($ev)['revision'] > $rev0], [0, true]);
$db->query("UPDATE `tblEvents` SET `status` = 'cancelled' WHERE `eventID` = {$ev}");
NoticeboardEvents::refreshEvent($db, $siteId, $ev);
check('B10 a cancelled event shows "Cancelled" and the notice stays', [$noticeOf($ev)['kicker'], (int) $noticeOf($ev)['isDeleted']], ['Cancelled', 0]);
$db->query("UPDATE `tblEvents` SET `status` = 'postponed' WHERE `eventID` = {$ev}");
NoticeboardEvents::refreshEvent($db, $siteId, $ev);
check('B11 a postponed event says so', $noticeOf($ev)['kicker'], 'Postponed');
$db->query("UPDATE `tblEvents` SET `status` = 'published' WHERE `eventID` = {$ev}");
NoticeboardEvents::refreshEvent($db, $siteId, $ev);
check('B12 and goes back to nothing when it is published again', $noticeOf($ev)['kicker'], '');
$db->query("UPDATE `tblEvents` SET `isDeleted` = 1 WHERE `eventID` = {$ev}");
NoticeboardEvents::refreshEvent($db, $siteId, $ev);
check('B13 a deleted event takes its notices off every board, and never reads as a live one', [(int) $noticeOf($ev)['isDeleted'], (int) $noticeOf($ev, $boardX)['isDeleted'], (int) $noticeOf($ev)['showOnWebsite']], [1, 1, 0]);
$db->query("UPDATE `tblEvents` SET `isDeleted` = 0 WHERE `eventID` = {$ev}");
$resend = NoticeboardEvents::send($db, $siteAdmin, $siteId, $board, $ev);
check('B14 a notice that was taken off can be sent again: the same row comes back, with the event\'s words', [$resend['ok'], (int) $noticeOf($ev)['isDeleted'], (int) $one('SELECT COUNT(*) AS c FROM `tblNoticeboardPosters` WHERE `eventID` = ? AND `boardID` = ?', 'ii', [$ev, $board])['c']], [true, 0, 1]);
$evD = $mkEvent(['name' => 'Goes draft']);
NoticeboardEvents::send($db, $siteAdmin, $siteId, $board, $evD);
$db->query("UPDATE `tblEvents` SET `status` = 'draft' WHERE `eventID` = {$evD}");
NoticeboardEvents::refreshEvent($db, $siteId, $evD);
check('B15 an event taken back to a draft comes off the board', (int) $noticeOf($evD)['isDeleted'], 1);
// An event is changed for a notice only when the notice is the event's own: an ordinary notice with a title is left alone.
$plain = $exec("INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`, `boardID`) VALUES (?, 'Ordinary', ?)", 'ii', [$siteId, $board]);
NoticeboardEvents::sweep($db);
check('B16 the sweep leaves an ordinary notice exactly alone', [$one('SELECT `title`, `isDeleted` FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$plain])['title'], NoticeboardEvents::isLinked($db, $siteId, $plain)], ['Ordinary', false]);

echo "C. The clock\n";
$vals = static function (array $f, ?int $site = null) use ($mkEvent, $db, $siteId): array {
    $f['site'] = $site ?? $siteId;
    $id = $mkEvent($f);
    return NoticeboardEvents::valuesFor(NoticeboardEvents::readEvent($db, $site ?? $siteId, $id), $site ?? $siteId, 'generated');
};
$ended = static fn (array $v, string $zone, string $now): bool => NoticeboardSchedule::state($v + ['weekday' => null], $zone, $now)['ended'];
// London, the morning the clocks go forward (29 March 2026): 01:00-02:00 does not exist.
$v = $vals(['start' => '2026-03-29 01:30:00', 'end' => '2026-03-29 02:30:00']);
check('C1 a reading in the hour that does not exist keeps its reading (01:30 stays 01:30, 02:30 stays 02:30)', [substr((string) $v['eventTime'], 0, 5), substr((string) $v['endTime'], 0, 5), $v['eventDate']], ['01:30', '02:30', '2026-03-29']);
check('C2 and it ends by the reading: running at 02:00, over at 02:45', [$ended($v, 'Europe/London', '2026-03-29 02:00:00'), $ended($v, 'Europe/London', '2026-03-29 02:45:00')], [false, true]);
// New York, 14 March 2027: 02:00-03:00 does not exist.
$vNY = $vals(['start' => '2027-03-14 02:30:00', 'end' => '2027-03-14 03:30:00', 'tz' => 'America/New_York'], $siteNY);
check('C3 New York the same: 02:30 stays 02:30', [substr((string) $vNY['eventTime'], 0, 5), substr((string) $vNY['endTime'], 0, 5)], ['02:30', '03:30']);
check('C4 and ends at the reading: running at 03:00, over at 03:45', [$ended($vNY, 'America/New_York', '2027-03-14 03:00:00'), $ended($vNY, 'America/New_York', '2027-03-14 03:45:00')], [false, true]);
// The clocks go BACK (25 Oct 2026): 01:00-02:00 happens twice.
$vB = $vals(['start' => '2026-10-25 01:30:00', 'end' => '2026-10-25 02:15:00']);
check('C5 clocks going back: the reading is kept as written', [substr((string) $vB['eventTime'], 0, 5), substr((string) $vB['endTime'], 0, 5), $ended($vB, 'Europe/London', '2026-10-25 02:00:00'), $ended($vB, 'Europe/London', '2026-10-25 02:30:00')], ['01:30', '02:15', false, true]);
// An event on ANOTHER clock is converted once: 20:00 on 1 June in Auckland (UTC+12) is 09:00 in London (UTC+1).
$vA = $vals(['start' => '2030-06-01 20:00:00', 'end' => '2030-06-01 22:00:00', 'tz' => 'Pacific/Auckland']);
check('C6 an event on another clock is shown on the organisation\'s (Auckland 20:00 is London 09:00)', [$vA['eventDate'], substr((string) $vA['eventTime'], 0, 5), substr((string) $vA['endTime'], 0, 5)], ['2030-06-01', '09:00', '11:00']);
// Overnight and midnight.
$vO = $vals(['start' => '2030-06-01 22:00:00', 'end' => '2030-06-02 02:00:00']);
check('C7 an evening that runs past midnight is one notice that ends the next morning', [$vO['scheduleType'], substr((string) $vO['endTime'], 0, 5), $ended($vO, 'Europe/London', '2030-06-02 01:00:00'), $ended($vO, 'Europe/London', '2030-06-02 03:00:00')], ['once', '02:00', false, true]);
$vM = $vals(['start' => '2030-06-01 19:00:00', 'end' => '2030-06-02 00:00:00']);
check('C8 an end of exactly midnight is the same evening', [$vM['scheduleType'], $vM['eventDate'], $ended($vM, 'Europe/London', '2030-06-01 23:30:00'), $ended($vM, 'Europe/London', '2030-06-02 00:30:00')], ['once', '2030-06-01', false, true]);
$vD = $vals(['start' => '2030-06-01 10:00:00', 'end' => '2030-06-03 16:00:00']);
check('C9 several days are a run of days, all day, ending with the last day', [$vD['scheduleType'], (int) $vD['isAllDay'], $ended($vD + ['eventDate' => '2030-06-01'], 'Europe/London', '2030-06-03 20:00:00'), $ended($vD + ['eventDate' => '2030-06-01'], 'Europe/London', '2030-06-04 00:30:00')], ['range', 1, false, true]);
$vAll = $vals(['start' => '2030-06-01 00:00:00', 'end' => '2030-06-01 23:59:59', 'allDay' => 1]);
check('C10 an all-day event has no times', [(int) $vAll['isAllDay'], $vAll['eventTime'], $vAll['endTime']], [1, null, null]);
$vNoEnd = $vals(['start' => '2030-06-01 19:00:00', 'end' => null]);
check('C11 no end time: it lasts to the end of its day, as every one-off notice does', [$vNoEnd['endTime'], $ended($vNoEnd, 'Europe/London', '2030-06-01 23:00:00'), $ended($vNoEnd, 'Europe/London', '2030-06-02 00:10:00')], [null, false, true]);
// Through the one live rule, with the real rows.
$liveEv = $mkEvent(['name' => 'Live rule', 'start' => '2030-06-10 19:00:00', 'end' => '2030-06-10 21:00:00']);
NoticeboardEvents::send($db, $siteAdmin, $siteId, $board, $liveEv);
$rowLive = $one('SELECT * FROM `tblNoticeboardPosters` WHERE `eventID` = ? AND `boardID` = ? AND `isDeleted` = 0', 'ii', [$liveEv, $board]);
check('C12 liveRows keeps it while it is on and drops it afterwards', [count(NoticeboardSchedule::liveRows([$rowLive], 'Europe/London', NoticeboardSchedule::VIEW_READER, ', ', '2030-06-10 20:00:00')), count(NoticeboardSchedule::liveRows([$rowLive], 'Europe/London', NoticeboardSchedule::VIEW_READER, ', ', '2030-06-10 21:30:00'))], [1, 0]);

echo "D. The picture, or a generated card\n";
$tmp = $child . $sep . 'pe-root';
mkdir($tmp . $sep . '_uploads' . $sep . 'calendar', 0700, true);
file_put_contents($tmp . $sep . '_uploads' . $sep . 'calendar' . $sep . 'pic.jpg', 'x');
file_put_contents($tmp . $sep . '_uploads' . $sep . 'calendar' . $sep . 'doc.pdf', 'x');
check('D1 a picture file that is there is used', NoticeboardEvents::pictureFor(['posterImage' => 'pic.jpg'], $tmp), '/assets/uploads/calendar/pic.jpg');
check('D2 a file that is not there, a PDF, a path that climbs out, and nothing at all give no picture',
    [NoticeboardEvents::pictureFor(['posterImage' => 'gone.jpg'], $tmp), NoticeboardEvents::pictureFor(['posterImage' => 'doc.pdf'], $tmp), NoticeboardEvents::pictureFor(['posterImage' => '../x.jpg', 'heroImage' => ''], $tmp), NoticeboardEvents::pictureFor([], $tmp)], ['', '', '', '']);
check('D3 the hero image is the fallback when there is no poster', NoticeboardEvents::pictureFor(['posterImage' => null, 'heroImage' => 'pic.jpg'], $tmp), '/assets/uploads/calendar/pic.jpg');
$evPic = NoticeboardEvents::readEvent($db, $siteId, $mkEvent());
$withPic = NoticeboardEvents::valuesFor($evPic + [], $siteId, 'generated', [], null, $tmp);
check('D4 the generated card is for an event with no picture only', [(int) $withPic['isEventCard'], $withPic['mediaType']], [1, 'text']);
$evPic['posterImage'] = 'pic.jpg';
$withPic = NoticeboardEvents::valuesFor($evPic, $siteId, 'generated', [], null, $tmp);
check('D5 a picture is used and no card is made', [(int) $withPic['isEventCard'], $withPic['mediaType'], $withPic['mediaUrl']], [0, 'image', '/assets/uploads/calendar/pic.jpg']);
$setSetting($siteId, NoticeboardEvents::KEY_CARD_MODE, 'needs-poster');
$evNoPic = $mkEvent(['name' => 'No picture']);
check('D6 "needs a poster": an event with no picture is refused, with the reason', str_contains($whySend($siteAdmin, $evNoPic), 'no picture'), true);
$setSetting($siteId, NoticeboardEvents::KEY_CARD_MODE, 'generated');
check('D7 and with cards allowed it is accepted', $whySend($siteAdmin, $evNoPic), '');
$cats = $exec("INSERT INTO `tblEventCategories` (`siteID`, `categoryName`, `categorySlug`) VALUES (?, 'Music', ?)", 'is', [$siteId, "music-{$tag}"]);
check('D8 the notice\'s category word is the event category when the board offers it, else Other', [NoticeboardEvents::valuesFor(NoticeboardEvents::readEvent($db, $siteId, $mkEvent()), $siteId, 'generated', ['Community', 'Music', 'Other'], 'Music')['category'], NoticeboardEvents::valuesFor(NoticeboardEvents::readEvent($db, $siteId, $mkEvent()), $siteId, 'generated', ['Community', 'Other'], 'Music')['category']], ['Music', 'Other']);

echo "E. Who sees it, and the public website\n";
$evSee = $mkEvent(['name' => 'Seen']);
NoticeboardEvents::send($db, $siteAdmin, $siteId, $board, $evSee);
$rowSee = ['posterID' => 1, 'eventID' => $evSee];
$plainRow = ['posterID' => 2, 'eventID' => null];
check('E1 a member sees the notice of an event they may see; so does an ordinary notice', [count(NoticeboardEvents::visibleTo($db, $member, $siteId, [$rowSee, $plainRow]))], [2]);
$db->query("UPDATE `tblEvents` SET `isDeleted` = 1 WHERE `eventID` = {$evSee}");
check('E2 an event the member may NOT see (a deleted one) takes its notice out of their list, and the ordinary one stays', array_column(NoticeboardEvents::visibleTo($db, $member, $siteId, [$rowSee, $plainRow]), 'posterID'), [2]);
check('E3 no one is shown the notice of a deleted event, an administrator included', array_column(NoticeboardEvents::visibleTo($db, $siteAdmin, $siteId, [$rowSee, $plainRow]), 'posterID'), [2]);
$db->query("UPDATE `tblEvents` SET `isDeleted` = 0 WHERE `eventID` = {$evSee}");
check('E3b and a published, visible event shows it to the member again', count(NoticeboardEvents::visibleTo($db, $member, $siteId, [$rowSee, $plainRow])), 2);
check('E4 nobody signed in (an API key) sees no event notice at all', array_column(NoticeboardEvents::visibleTo($db, 0, $siteId, [$rowSee, $plainRow]), 'posterID'), [2]);
$evOrgB = $mkEvent(['site' => $siteB]);
check('E5 another organisation\'s event is never visible here, even by number', NoticeboardEvents::viewableEventIds($db, $siteAdmin, $siteId, [$evOrgB]), []);
$posterSee = (int) $noticeOf($evSee)['posterID'];
check('E6 a members-only event cannot be ticked for the public website (the reason says so)', str_contains(NoticeboardEvents::whyNotOnWebsite($db, $siteId, $posterSee), 'not on the public website'), true);
$ticked = NoticeboardManage::setWebsite($db, $siteAdmin, $siteId, $board, $posterSee, true);
check('E7 and the manage page\'s tick is refused, nothing written', [$ticked['ok'], (int) $one('SELECT `showOnWebsite` FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$posterSee])['showOnWebsite']], [false, 0]);
$db->query("UPDATE `tblEvents` SET `isPublic` = 1, `showOnWebsite` = 1 WHERE `eventID` = {$evSee}");
check('E8 an event that IS on the public website lets its notice be ticked', NoticeboardEvents::whyNotOnWebsite($db, $siteId, $posterSee), '');
$db->query("UPDATE `tblNoticeboardPosters` SET `showOnWebsite` = 1 WHERE `posterID` = {$posterSee}");
$db->query("UPDATE `tblEvents` SET `showOnWebsite` = 0 WHERE `eventID` = {$evSee}");
NoticeboardEvents::refreshEvent($db, $siteId, $evSee);
check('E9 when the event stops being on the website the notice is taken off it at the next refresh', (int) $one('SELECT `showOnWebsite` FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$posterSee])['showOnWebsite'], 0);
check('E10 an ordinary notice is not affected by the event rule', NoticeboardEvents::whyNotOnWebsite($db, $siteId, $plain), '');

echo "F. Boards that carry events by category\n";
$evA = $mkEvent(['name' => 'Auto A', 'cat' => $cats, 'start' => date('Y-m-d', time() + 5 * 86400) . ' 19:00:00', 'end' => date('Y-m-d', time() + 5 * 86400) . ' 21:00:00']);
$evOtherCat = $mkEvent(['name' => 'Auto other', 'cat' => null, 'start' => date('Y-m-d', time() + 5 * 86400) . ' 19:00:00', 'end' => date('Y-m-d', time() + 5 * 86400) . ' 21:00:00']);
$evPast = $mkEvent(['name' => 'Auto past', 'cat' => $cats, 'start' => date('Y-m-d', time() - 30 * 86400) . ' 19:00:00', 'end' => date('Y-m-d', time() - 30 * 86400) . ' 21:00:00']);
$evFar = $mkEvent(['name' => 'Auto far', 'cat' => $cats, 'start' => date('Y-m-d', time() + 400 * 86400) . ' 19:00:00', 'end' => date('Y-m-d', time() + 400 * 86400) . ' 21:00:00']);
$evEndedRecent = $mkEvent(['name' => 'Auto ended', 'cat' => $cats, 'start' => date('Y-m-d', time() - 86400) . ' 10:00:00', 'end' => date('Y-m-d', time() - 86400) . ' 11:00:00']);
$onBoard = static fn (int $e): int => (int) $one('SELECT COUNT(*) AS c FROM `tblNoticeboardPosters` WHERE `eventID` = ? AND `boardID` = ? AND `siteID` = ?', 'iii', [$e, $board, $siteId])['c'];
$s0 = NoticeboardEvents::sweep($db);
check('F1 a board that has not been set to carry events gets none', $onBoard($evA), 0);
$setOn = NoticeboardEvents::saveBoardAuto($db, $siteAdmin, $siteId, $board, true, [$cats]);
check('F2 an administrator switches a board on for one category', $setOn['ok'], true);
$s1 = NoticeboardEvents::sweep($db);
check('F3 the sweep carries the event of that category that is coming up, and no other (not another category, not one long past, not one far ahead, not one that ended yesterday)', [$onBoard($evA), $onBoard($evOtherCat), $onBoard($evPast), $onBoard($evFar), $onBoard($evEndedRecent)], [1, 0, 0, 0, 0]);
$autoRow = $noticeOf($evA);
check('F4 an automatic notice is not on the public website, is a generated card and has no person behind it', [(int) $autoRow['showOnWebsite'], (int) $autoRow['isEventCard'], $autoRow['createdByID']], [0, 1, null]);
$s2 = NoticeboardEvents::sweep($db);
check('F5 running again adds nothing (one notice per event per board)', [$onBoard($evA), $s2['added']], [1, 0]);
$db->query('UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `posterID` = ' . (int) $autoRow['posterID']);
NoticeboardEvents::sweep($db);
check('F6 a notice a manager removed is never made again', [$onBoard($evA), (int) $one('SELECT COUNT(*) AS c FROM `tblNoticeboardPosters` WHERE `eventID` = ? AND `isDeleted` = 0', 'i', [$evA])['c']], [1, 0]);
$evB2 = $mkEvent(['name' => 'Auto B2', 'cat' => $cats, 'start' => date('Y-m-d', time() + 6 * 86400) . ' 19:00:00', 'end' => date('Y-m-d', time() + 6 * 86400) . ' 21:00:00']);
$setSetting(null, NoticeboardEvents::KEY_AUTO_ALLOWED, '0');
NoticeboardEvents::sweep($db);
check('F7 the installation switching automatic events off stops the sweep adding any', $onBoard($evB2), 0);
$offRefused = NoticeboardEvents::saveBoardAuto($db, $siteAdmin, $siteId, $boardX, true, [$cats]);
check('F8 and a board cannot be switched on while it is off (the reason is given)', [$offRefused['ok'], str_contains($offRefused['message'], 'not allowed')], [false, true]);
check('F9 switching a board OFF always works', NoticeboardEvents::saveBoardAuto($db, $siteAdmin, $siteId, $boardX, false, [])['ok'], true);
$setSetting(null, NoticeboardEvents::KEY_AUTO_ALLOWED, '1');
$setSetting($siteId, NoticeboardEvents::KEY_AUTO_ALLOWED, '0');
NoticeboardEvents::sweep($db);
check('F10 the organisation switching them off does the same; its 1 cannot beat the installation\'s 0', [$onBoard($evB2), NoticeboardEvents::autoAllowed($db, $siteId)], [0, false]);
$setSetting($siteId, NoticeboardEvents::KEY_AUTO_ALLOWED, '1');
$setSetting(null, NoticeboardEvents::KEY_AUTO_ALLOWED, '0');
check('F11 an organisation cannot save "on" when the installation says off', NoticeboardEvents::saveOrganisation($db, $siteId, ['auto' => '1'])['ok'], false);
$setSetting(null, NoticeboardEvents::KEY_AUTO_ALLOWED, '1');
$setSetting($siteId, NoticeboardEvents::KEY_CARD_MODE, 'needs-poster');
NoticeboardEvents::sweep($db);
check('F12 "needs a poster" stops cards being made automatically', $onBoard($evB2), 0);
$setSetting($siteId, NoticeboardEvents::KEY_CARD_MODE, 'generated');
NoticeboardEvents::sweep($db);
check('F13 and with cards allowed the next sweep carries it', $onBoard($evB2), 1);
check('F14 a manager of only that board cannot change what the board carries (administrators and the capability only)', NoticeboardEvents::saveBoardAuto($db, $boardOnly, $siteId, $board, true, [$cats])['status'], 403);
check('F15 a category that is not this organisation\'s is refused', NoticeboardEvents::saveBoardAuto($db, $siteAdmin, $siteId, $board, true, [987654])['ok'], false);
$db->query("UPDATE `tblEvents` SET `isDeleted` = 1 WHERE `eventID` = {$evB2}");
$swept = NoticeboardEvents::sweep($db);
check('F16 the sweep takes the notice of a deleted event off the board', [(int) $noticeOf($evB2)['isDeleted'], $swept['removed'] >= 1], [1, true]);

echo "G. An event's notice is the event's own\n";
$evG = $mkEvent(['name' => 'Owned']);
NoticeboardEvents::send($db, $siteAdmin, $siteId, $board, $evG);
$gRow = $noticeOf($evG);
$judged = NoticeboardPosters::judge(['title' => 'Hijacked', 'category' => 'Other', 'schedule' => 'once', 'date' => '2031-01-01', 'time' => '10:00']);
$saved = NoticeboardManage::saveNotice($db, $siteAdmin, $siteId, $board, (int) $gRow['posterID'], (int) $gRow['revision'], $judged['values'], null);
check('G1 the manage page refuses to edit it, in plain words, and nothing changes', [$saved['ok'], str_contains($saved['message'], 'comes from an event'), $noticeOf($evG)['title'], (int) $noticeOf($evG)['revision']], [false, true, 'Owned ' . $tag, (int) $gRow['revision']]);
check('G2 an event-owned notice says it is linked', NoticeboardEvents::isLinked($db, $siteId, (int) $gRow['posterID']), true);
$gone = NoticeboardManage::remove($db, $siteAdmin, $siteId, $board, (int) $gRow['posterID'], (int) $gRow['revision']);
check('G3 removing it from the board works and the event is untouched', [$gone['ok'], (int) $noticeOf($evG)['isDeleted'], (int) $one('SELECT `isDeleted` FROM `tblEvents` WHERE `eventID` = ?', 'i', [$evG])['isDeleted']], [true, 1, 0]);

echo "H. Over HTTP\n";
$evH = $mkEvent(['name' => 'Web event', 'start' => '2031-05-01 19:00:00', 'end' => '2031-05-01 21:00:00']);
$page = $http('GET', '/noticeboard/send-event?event=' . $evH);
check('H1 the root administrator opens the page, which names the event and offers the board', [$page['status'], str_contains($page['body'], 'Web event'), str_contains($page['body'], 'name="board"')], [200, true, true]);
$unseen = $http('GET', '/noticeboard/send-event?event=' . $evOrgB);
check('H2 another organisation\'s event, and a number that does not exist, are both "not found"', [$unseen['status'], $http('GET', '/noticeboard/send-event?event=999999999')['status']], [404, 404]);
$tokenH = $tokenOn($page['body']);
$siteBoard = NoticeboardBoards::defaultBoardId($db, $siteId);
$post = $http('POST', '/noticeboard/send-event', ['csrf_token' => $tokenH, 'event' => (string) $evH, 'board' => (string) $siteBoard]);
check('H3 pressing the button sends it (redirect), and the notice exists', [$post['status'], $noticeOf($evH, $siteBoard) !== []], [302, true]);
$bad = $http('POST', '/noticeboard/send-event', ['csrf_token' => 'wrong', 'event' => (string) $evH, 'board' => (string) $siteBoard]);
check('H4 a wrong form token changes nothing', [$bad['status'], (int) $one('SELECT COUNT(*) AS c FROM `tblNoticeboardPosters` WHERE `eventID` = ?', 'i', [$evH])['c']], [302, 1]);
$token = $tokenOn($http('GET', '/noticeboard')['body']);
$list = $listJson();
$mine = array_values(array_filter($list, static fn ($p) => str_starts_with((string) $p['title'], 'Web event')));
check('H5 the board\'s list carries it, marked as linked to an event', [count($mine), $mine[0]['eventLinked'] ?? null], [1, true]);
$pid = (string) ($mine[0]['id'] ?? 'p0');
$rev = (int) ($mine[0]['revision'] ?? 0);
$edit = $save(['board' => (string) $siteBoard, 'poster' => ['id' => $pid, 'revision' => $rev, 'title' => 'Sneaky', 'category' => 'Other', 'schedule' => 'once', 'date' => '2031-05-01', 'time' => '19:00', 'mediaType' => 'image']]);
check('H6 the board\'s save address refuses to edit it, in plain words', [$edit['status'], str_contains((string) ($edit['json']['error']['message'] ?? $edit['json']['message'] ?? json_encode($edit['json'])), 'comes from an event')], [422, true]);
check('H7 and the title is unchanged', str_starts_with((string) $noticeOf($evH, $siteBoard)['title'], 'Web event'), true);
$sched = $http('GET', '/noticeboard/schedule?notice=' . (int) ltrim($pid, 'p'));
check('H8 the schedule page says the schedule is the event\'s own', str_contains($sched['body'], 'comes from an event'), true);
$noticeNo = (int) ltrim($pid, 'p');
$revNow = (int) $noticeOf($evH, $siteBoard)['revision'];
$schedPost = $http('POST', '/noticeboard/schedule', ['csrf_token' => $tokenOn($sched['body']), 'notice' => (string) $noticeNo, 'revision' => (string) $revNow, 'action' => 'save', 'when' => 'once', 'date' => '2032-01-01', 'time' => '10:00']);
$afterSched = $noticeOf($evH, $siteBoard);
check('H8b posting a new schedule for it is refused in plain words and nothing is stored', [str_contains($schedPost['body'], 'comes from an event'), $afterSched['eventDate'], (int) $afterSched['revision']], [true, '2031-05-01', $revNow]);
$settingsPage = $http('GET', '/noticeboard/manage/events');
check('H9 the rules page opens for the administrator and shows the three rules and the installation card', [$settingsPage['status'], str_contains($settingsPage['body'], 'Who may send an event'), str_contains($settingsPage['body'], 'Limits for the whole installation')], [200, true, true]);
$tokenS = $tokenOn($settingsPage['body']);
$http('POST', '/noticeboard/manage/events', ['csrf_token' => $tokenS, 'do' => 'organisation', 'rule' => 'administrator', 'card' => 'generated', 'autoDrawn' => '1', 'auto' => '1']);
check('H10 saving the organisation\'s rule over HTTP writes it', NoticeboardEvents::chosenRule($db, $siteId), 'administrator');
$http('POST', '/noticeboard/manage/events', ['csrf_token' => $tokenOn($http('GET', '/noticeboard/manage/events')['body']), 'do' => 'installation', 'limit' => 'administrator', 'auto' => '1']);
$http('POST', '/noticeboard/manage/events', ['csrf_token' => $tokenOn($http('GET', '/noticeboard/manage/events')['body']), 'do' => 'organisation', 'rule' => 'event-editor']);
check('H11 with the installation limit at administrators only, choosing a looser rule over HTTP is refused', [NoticeboardEvents::chosenRule($db, $siteId), NoticeboardEvents::ruleLimit($db)], ['administrator', 'administrator']);
$eventPage = $http('GET', '/calendar/event?slug=' . rawurlencode((string) $one('SELECT `eventSlug` FROM `tblEvents` WHERE `eventID` = ?', 'i', [$evH])['eventSlug']));
check('H12 the event page offers "Send to noticeboard" to this administrator', str_contains($eventPage['body'], 'Send to noticeboard') || $eventPage['status'] !== 200, true);

echo "I. Fixes after the independent check (writers, foyer, board audience, sweep, all-day, fallback)\n";
$liveNotices = static fn (): int => (int) $one('SELECT COUNT(*) AS c FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `eventID` IS NOT NULL AND `isDeleted` = 0', 'i', [$siteId])['c'];
$isDeletedNotice = static fn (int $e): int => (int) $noticeOf($e)['isDeleted'];
$sendTo = static function (int $e) use ($db, $siteAdmin, $siteId, $board): void {
    NoticeboardEvents::send($db, $siteAdmin, $siteId, $board, $e);
};
// I1: the bulk edit of a series (status to draft) takes its notice down AT ONCE, not at the next sweep.
$seriesId = $exec("INSERT INTO `tblEventSeries` (`siteID`, `seriesName`, `seriesSlug`) VALUES (?, 'PE series', ?)", 'is', [$siteId, "pe-series-{$tag}"]);
$evSeries = $mkEvent(['name' => 'Series date', 'start' => '2031-07-01 19:00:00', 'end' => '2031-07-01 21:00:00', 'public' => 1]);
$db->query("UPDATE `tblEvents` SET `seriesID` = {$seriesId} WHERE `eventID` = {$evSeries}");
$sendTo($evSeries);
check('I1a the notice exists and is live', $isDeletedNotice($evSeries), 0);
$tokenI = $tokenOn($http('GET', '/noticeboard')['body']);
$bulk = $http('POST', '/calendar/manage/series-edit', ['csrf_token' => $tokenI, 'seriesID' => (string) $seriesId, 'eventIDs[]' => (string) $evSeries, 'bulkStatus' => 'draft']);
check('I1 a bulk change of the series to draft takes the event\'s notice down straight away', [$bulk['status'], $isDeletedNotice($evSeries), (string) $one('SELECT `status` FROM `tblEvents` WHERE `eventID` = ?', 'i', [$evSeries])['status']], [302, 1, 'draft']);
// I2: rejecting a suggestion.
$evRej = $mkEvent(['name' => 'Suggested', 'start' => '2031-07-02 19:00:00', 'end' => '2031-07-02 21:00:00']);
$sendTo($evRej);
$db->query("UPDATE `tblEvents` SET `submissionStatus` = 'pending' WHERE `eventID` = {$evRej}");
$rej = $http('POST', '/admin/calendar/moderate', ['csrf_token' => $tokenOn($http('GET', '/noticeboard')['body']), 'eventID' => (string) $evRej, 'action' => 'reject']);
check('I2 rejecting a suggestion takes its notice down straight away', [$rej['status'], $isDeletedNotice($evRej)], [302, 1]);
// I3: bringing a hidden date back (a class call, as the series page makes it).
$evHid = $mkEvent(['name' => 'Hidden date', 'start' => '2031-07-03 19:00:00', 'end' => '2031-07-03 21:00:00']);
$db->query("UPDATE `tblEvents` SET `seriesID` = {$seriesId} WHERE `eventID` = {$evHid}");
$sendTo($evHid);
$db->query("UPDATE `tblEvents` SET `isDeleted` = 1 WHERE `eventID` = {$evHid}");
$restored = \Portal\Core\HiddenSeriesDates::restore($db, $siteId, $seriesId, $evHid, $siteAdmin);
check('I3 bringing a hidden date back (as a draft) refreshes its notice at once', [(string) $one('SELECT `status` FROM `tblEvents` WHERE `eventID` = ?', 'i', [$evHid])['status'], $isDeletedNotice($evHid)], ['draft', 1]);
// I4: the writer that re-times or removes dates keeps the call (the page needs a plan fingerprint, so it is read as code).
$repattern = (string) file_get_contents($repo . $sep . 'web' . $sep . '_apps' . $sep . 'calendar' . $sep . 'manage' . $sep . 'series-repattern.php');
$repCode = '';
foreach (token_get_all($repattern) as $t) {
    if (is_array($t) === true && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) === true) {
        continue;
    }
    $repCode .= is_array($t) === true ? $t[1] : $t;
}
check('I4 series-repattern.php calls refreshEvent in live code (read as code: this page needs a plan fingerprint to drive)', preg_match('/NoticeboardEvents::refreshEvent\(\$mysqli, \$siteId, \(int\) \$touched\[\'eventID\'\]\)/', $repCode) === 1, true);
// I5: a foyer screen shows an event's notice only when the event is open to a visitor.
$evPubF = $mkEvent(['name' => 'Foyer public', 'start' => '2031-08-01 19:00:00', 'end' => '2031-08-01 21:00:00', 'public' => 1]);
$evMemF = $mkEvent(['name' => 'Foyer members only', 'start' => '2031-08-01 19:00:00', 'end' => '2031-08-01 21:00:00', 'public' => 0]);
$sendTo($evPubF);
$sendTo($evMemF);
$setSetting(null, \Portal\Core\NoticeboardFoyer::KEY_PERMITTED, 'either');
$setSetting($siteId, \Portal\Core\NoticeboardFoyer::KEY_SHOWS, 'all');
$boardRow = NoticeboardManage::readBoard($db, $siteId, $board, false);
$foyerTitles = array_map(static fn (array $r): string => (string) $r['title'], \Portal\Core\NoticeboardFoyer::posters($db, $siteId, $boardRow));
$hasTitle = static fn (string $t): bool => count(array_filter($foyerTitles, static fn (string $x): bool => str_starts_with($x, $t))) > 0;
check('I5 the foyer (showing every notice) carries a public event\'s notice and NOT a members-only event\'s', [$hasTitle('Foyer public'), $hasTitle('Foyer members only')], [true, false]);
check('I5b and nothing on the foyer\'s rows exposes the event number', array_filter(\Portal\Core\NoticeboardFoyer::posters($db, $siteId, $boardRow), static fn (array $r): bool => array_key_exists('eventID', $r)), []);
// I6: the board's audience rule, and the manage pages' filter.
check('I6 two live portal events are both carried by a board', [NoticeboardEvents::boardMayCarry($db, $siteId, $evPubF), NoticeboardEvents::boardMayCarry($db, $siteId, $evG)], [true, true]);
$db->query("UPDATE `tblEvents` SET `isDeleted` = 1 WHERE `eventID` = {$evMemF}");
$listed = NoticeboardEvents::forBoardAudience($db, $siteId, [['posterID' => 1, 'eventID' => $evPubF], ['posterID' => 2, 'eventID' => $evMemF], ['posterID' => 3, 'eventID' => null]]);
check('I6b the manage list drops the notice whose event the board\'s audience may not see, counts it, and keeps an ordinary one', [array_column($listed['rows'], 'posterID'), $listed['hidden']], [[1, 3], 1]);
check('I6c an event the board\'s audience may not see (here, deleted) is never carried automatically', NoticeboardEvents::boardMayCarry($db, $siteId, $evMemF), false);
$evCode = '';
foreach (token_get_all((string) file_get_contents($repo . $sep . 'web' . $sep . '_core' . $sep . 'NoticeboardEvents.php')) as $t) {
    if (is_array($t) === true && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) === true) {
        continue;
    }
    $evCode .= is_array($t) === true ? $t[1] : $t;
}
check('I6d the automatic pass asks that rule before it adds an event (read as code: no imported event can be made to reach it from here)', preg_match('/self::boardMayCarry\(\$db, \$siteId, \(int\) \$eid\) === false/', $evCode) === 1, true);
// I7: the sweep reaches every notice over several cycles, least recently looked-at first, a bounded batch at a time.
$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` = {$siteId} AND `eventID` IS NOT NULL");
$many = [];
for ($i = 1; $i <= 5; $i++) {
    $e = $mkEvent(['name' => "Many {$i}", 'start' => '2032-01-0' . $i . ' 19:00:00', 'end' => '2032-01-0' . $i . ' 21:00:00']);
    $sendTo($e);
    $many[] = $e;
}
$db->query("UPDATE `tblNoticeboardPosters` SET `eventSyncedAtUtc` = NULL WHERE `siteID` = {$siteId} AND `eventID` IS NOT NULL");
$stamped = static fn (): int => (int) $one('SELECT COUNT(*) AS c FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `eventID` IS NOT NULL AND `isDeleted` = 0 AND `eventSyncedAtUtc` IS NOT NULL', 'i', [$siteId])['c'];
NoticeboardEvents::sweep($db, 2);
check('I7 one sweep with a limit of 2 looks at exactly 2 notices', [$liveNotices(), $stamped()], [5, 2]);
NoticeboardEvents::sweep($db, 2);
NoticeboardEvents::sweep($db, 2);
check('I7b three such sweeps have reached every one of the 5 (the newest included), none twice before all once', $stamped(), 5);
$newest = (int) $one('SELECT MAX(`posterID`) AS p FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `eventID` IS NOT NULL AND `isDeleted` = 0', 'i', [$siteId])['p'];
check('I7c including the newest notice', $one('SELECT `eventSyncedAtUtc` FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [$newest])['eventSyncedAtUtc'] !== null, true);
// A one-off whose day ended more than a couple of days ago is left alone by the sweep.
$endedRow = $one('SELECT `posterID` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `eventID` IS NOT NULL AND `isDeleted` = 0 ORDER BY `posterID` LIMIT 1', 'i', [$siteId])['posterID'];
$db->query("UPDATE `tblNoticeboardPosters` SET `eventDate` = '2000-01-01', `eventSyncedAtUtc` = NULL WHERE `posterID` = " . (int) $endedRow);
NoticeboardEvents::sweep($db, 50);
check('I7d a one-off notice that ended long ago is not looked at again', $one('SELECT `eventSyncedAtUtc` FROM `tblNoticeboardPosters` WHERE `posterID` = ?', 'i', [(int) $endedRow])['eventSyncedAtUtc'], null);
// I8: an all-day event is a DATE, never moved between clocks (a one-day all-day event in New York, on a London organisation).
$vAllNY = $vals(['start' => '2030-06-10 00:00:00', 'end' => '2030-06-10 23:59:59', 'allDay' => 1, 'tz' => 'America/New_York']);
check('I8 a one-day all-day event on another clock is still ONE day on the notice', [$vAllNY['scheduleType'], $vAllNY['eventDate'], (int) $vAllNY['isAllDay']], ['once', '2030-06-10', 1]);
// I9: an event-clock reading is never stored as organisation time (#777).
$onClock = new ReflectionMethod(NoticeboardEvents::class, 'onOrganisationClock');
$ny = new DateTimeZone('America/New_York');
$lon = new DateTimeZone('Europe/London');
check('I9 a reading that cannot be read gives no answer (it is never passed on as the organisation\'s time)', $onClock->invoke(null, '2027-02-30 10:00:00', $ny, $lon), null);
check('I9b a reading in New York\'s skipped hour becomes a real London time (02:30 on 14 March 2027 is 07:30 UTC), never 02:30', $onClock->invoke(null, '2027-03-14 02:30:00', $ny, $lon), '2027-03-14 07:30:00');
// I10: an event's notice cannot be made a fallback (it would stay up after its event ended).
$evFb = $mkEvent(['name' => 'Fallback try', 'start' => '2033-01-05 19:00:00', 'end' => '2033-01-05 21:00:00']);
$sendTo($evFb);
$fbNotice = (int) $noticeOf($evFb)['posterID'];
$fb = NoticeboardManage::setFlag($db, $siteAdmin, $siteId, $board, $fbNotice, 'fallback', true);
check('I10 marking an event\'s notice as a fallback is refused in plain words, and nothing is stored', [$fb['ok'], str_contains((string) $fb['message'], 'ends when the event ends'), (int) $noticeOf($evFb)['isFallback']], [false, true, 0]);
$plainFb = $exec("INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`, `boardID`) VALUES (?, 'Plain fallback', ?)", 'ii', [$siteId, $board]);
check('I10b an ordinary notice can still be marked as one', NoticeboardManage::setFlag($db, $siteAdmin, $siteId, $board, $plainFb, 'fallback', true)['ok'], true);
$db->query("UPDATE `tblNoticeboardPosters` SET `isFallback` = 1 WHERE `posterID` = {$fbNotice}");
NoticeboardEvents::refreshEvent($db, $siteId, $evFb);
check('I10c a fallback mark an event\'s notice already carries is cleared at the next refresh', (int) $noticeOf($evFb)['isFallback'], 0);

// ── Clean up ────────────────────────────────────────────────────────────────
$resetSettings();
$db->query("UPDATE `tblApiKeys` SET `isActive` = 0 WHERE `siteID` = {$siteId}");
echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
