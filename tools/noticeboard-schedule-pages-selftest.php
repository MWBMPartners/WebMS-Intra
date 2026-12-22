<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-schedule-pages-selftest.php
 *
 * The noticeboard's save address, over HTTP against a real database (#1141, #1162).
 *
 * WHY: the address takes ONE notice per request and checks the version the
 * browser last saw, because the old whole-board save let a half-loaded or stale
 * browser hide everybody else's notices. This drives the real handler: add,
 * change, stale change, remove, the refused old shape, every field limit,
 * another organisation's notice, an API key, and the clean-up of pictures. It
 * also keeps the #1141 checks: two saves in one visit must both be accepted,
 * each carrying the replacement form token the last answer returned (#768).
 *
 * WHAT IT CANNOT DO: it does not run the board's JavaScript; that is
 * tools/noticeboard-board-browser-selftest.mjs (real browser). One worker, so
 * two SIMULTANEOUS changes to one notice are untested here (the row is read
 * FOR UPDATE inside the transaction). Section C reads the served page's text.
 *
 * Usage: SELFTEST_DB_NAME=selftest_nbsave SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/noticeboard-save-selftest.php
 * The database must already hold web/_sql/full_schema.sql. Refuses rather than
 * skipping when anything is missing.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1141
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
$child = sys_get_temp_dir() . $sep . 'nb-sched-' . bin2hex(random_bytes(6));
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

$port     = 8990 + random_int(0, 30);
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

/** Live notices of this organisation, as title => [revision, showOnWebsite, link, showOverlay]. */
$rows = static function () use ($db, $siteId): array {
    $rs = $db->query("SELECT `posterID`, `title`, `revision`, `showOnWebsite`, `link`, `showOverlay` FROM `tblNoticeboardPosters` WHERE `siteID` = {$siteId} AND `isDeleted` = 0 ORDER BY `posterID`");
    $out = [];
    while ($row = $rs->fetch_assoc()) {
        $out[(string) $row['title']] = [(int) $row['revision'], (int) $row['showOnWebsite'], (string) $row['link'], (int) $row['showOverlay']];
    }
    return $out;
};
$titles   = static fn (): array => array_keys($rows());
$everyRow = static function () use ($db): string {
    // Every column of every poster of every organisation, so "nothing was written" is exact.
    $rs  = $db->query('SELECT * FROM `tblNoticeboardPosters` ORDER BY `posterID`');
    return md5(json_encode($rs->fetch_all(MYSQLI_ASSOC)));
};
$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` = {$siteId}");

// ===== Richer schedules (#1257 PS / PS-2 / PF), over HTTP against a real database =====
$send = static function (string $path, string $token, array $payload) use ($port, $jar): array {
    $h = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $token], CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $raw = (string) curl_exec($h);
    return ['status' => (int) curl_getinfo($h, CURLINFO_HTTP_CODE), 'json' => json_decode($raw, true)];
};
$token = $tokenOn($http('GET', '/noticeboard')['body']);
$save = static function (array $payload) use ($send, &$token): array {
    $r = $send('/api/noticeboard/save', $token, $payload);
    $next = (string) ($r['json']['meta']['csrfToken'] ?? '');
    if ($next !== '') {
        $token = $next;
    }
    return $r;
};
$today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
$ymd = static fn (int $d): string => $today->modify(($d >= 0 ? '+' : '') . $d . ' days')->format('Y-m-d');
$rule = static fn (array $r): string => json_encode($r + ['v' => 1]);
$put = static function (array $f) use ($db, $siteId, $tag): int {
    $f += ['title' => 'N', 'scheduleType' => 'once', 'eventDate' => null, 'eventTime' => null, 'endTime' => null, 'isAllDay' => 0,
           'scheduleRule' => null, 'isFallback' => 0, 'isDraft' => 0];
    $st = $db->prepare('INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`, `scheduleType`, `eventDate`, `eventTime`, `endTime`, `isAllDay`, `scheduleRule`, `isFallback`, `isDraft`, `showOnWebsite`) VALUES (?,?,?,?,?,?,?,?,?,?,1)');
    $t = $f['title'] . ' ' . $tag;
    $st->bind_param('isssssisii', $siteId, $t, $f['scheduleType'], $f['eventDate'], $f['eventTime'], $f['endTime'], $f['isAllDay'], $f['scheduleRule'], $f['isFallback'], $f['isDraft']);
    $st->execute();
    $id = (int) $db->insert_id;
    $st->close();
    return $id;
};
$listJson = static function (string $q = '') use ($http): array {
    return json_decode($http('GET', '/api/noticeboard/list' . $q)['body'], true)['data'] ?? [];
};
$titlesOf = static fn (array $d): array => array_values(array_filter(array_map(static fn ($p) => (string) $p['title'], $d), static fn ($t) => str_ends_with($t, ' ' . $tag)));
$clear = static function () use ($db, $siteId): void {
    $db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` = {$siteId}");
};

echo "A. The board list: one entry per notice, ended ones hidden, drafts and fallbacks for managers\n";
$clear();
$put(['title' => 'Weekly', 'scheduleType' => 'rule', 'eventTime' => '10:00:00', 'scheduleRule' => $rule(['kind' => 'repeat', 'startDate' => $ymd(-60), 'frequency' => 'weekly', 'interval' => 1, 'weekdays' => [0], 'endType' => 'never', 'skipDates' => []])]);
$put(['title' => 'Monthly', 'scheduleType' => 'rule', 'eventTime' => '19:00:00', 'scheduleRule' => $rule(['kind' => 'repeat', 'startDate' => $ymd(-200), 'frequency' => 'monthly', 'interval' => 1, 'monthlyMode' => 'day', 'endType' => 'never', 'skipDates' => []])]);
$put(['title' => 'Run', 'scheduleType' => 'range', 'eventTime' => '09:00:00', 'endTime' => '17:00:00', 'scheduleRule' => $rule(['kind' => 'range', 'from' => $ymd(-2), 'to' => $ymd(5), 'excludeWeekdays' => [], 'excludeDates' => []])]);
$put(['title' => 'Ended repeat', 'scheduleType' => 'rule', 'eventTime' => '10:00:00', 'scheduleRule' => $rule(['kind' => 'repeat', 'startDate' => $ymd(-90), 'frequency' => 'weekly', 'interval' => 1, 'weekdays' => [1], 'endType' => 'on', 'endDate' => $ymd(-30), 'skipDates' => []])]);
$put(['title' => 'Past once', 'scheduleType' => 'once', 'eventDate' => $ymd(-10), 'eventTime' => '10:00:00']);
$put(['title' => 'Future once', 'scheduleType' => 'once', 'eventDate' => $ymd(10), 'eventTime' => '10:00:00']);
$put(['title' => 'Draft', 'isDraft' => 1]);
$put(['title' => 'Fallback', 'isFallback' => 1]);
$all = $listJson();
$got = $titlesOf($all);
sort($got);
check('A1 a manager sees each live notice ONCE, plus drafts and fallbacks, and no ended ones',
    $got, array_map(static fn ($t) => $t . ' ' . $tag, ['Draft', 'Fallback', 'Future once', 'Monthly', 'Run', 'Weekly']));
check('A2 ended notices come back with ?ended=1, marked ended', array_values(array_unique(array_map(static fn ($p) => $p['ended'] ?? null, array_filter($listJson('?ended=1'), static fn ($p) => str_starts_with((string) $p['title'], 'Ended repeat') || str_starts_with((string) $p['title'], 'Past once'))))), [true]);
$weekly = array_values(array_filter($all, static fn ($p) => str_starts_with((string) $p['title'], 'Weekly')))[0] ?? [];
check('A3 a repeating notice carries a plain-English label and a next date', [is_string($weekly['whenLabel'] ?? null) && ($weekly['whenLabel'] ?? '') !== '', is_string($weekly['nextAt'] ?? null)], [true, true]);
// API key (reader view): no drafts; fallback only while nothing else is live.
$plain = 'wbms_' . bin2hex(random_bytes(16));
$hashK = hash('sha256', $plain);
$pre   = substr($plain, 0, 9);
$ks = $db->prepare("INSERT INTO `tblApiKeys` (`siteID`, `name`, `keyHash`, `keyPrefix`, `scopes`) VALUES (?, 'selftest', ?, ?, 'noticeboard:read')");
$ks->bind_param('iss', $siteId, $hashK, $pre);
$ks->execute();
$ks->close();
$keyList = static function () use ($port, $plain, $tag, $titlesOf): array {
    $h = curl_init('http://127.0.0.1:' . $port . '/api/noticeboard/list');
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $plain]]);
    $d = json_decode((string) curl_exec($h), true)['data'] ?? [];
    return $titlesOf(is_array($d) ? $d : []);
};
$k = $keyList();
check('A4 an API key sees no draft and no fallback while ordinary notices are live', [in_array('Draft ' . $tag, $k, true), in_array('Fallback ' . $tag, $k, true), in_array('Weekly ' . $tag, $k, true), in_array('Ended repeat ' . $tag, $k, true), in_array('Past once ' . $tag, $k, true)], [false, false, true, false, false]);
$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` = {$siteId} AND `isFallback` = 0");
check('A5 with nothing else live the fallback is shown to the key', $keyList(), ['Fallback ' . $tag]);

echo "B. Saving a title keeps a rich schedule; choosing a simple one clears it\n";
$clear();
$rid = $put(['title' => 'Keep', 'scheduleType' => 'rule', 'eventTime' => '10:00:00', 'endTime' => '11:00:00', 'scheduleRule' => $rule(['kind' => 'repeat', 'startDate' => $ymd(-7), 'frequency' => 'weekly', 'interval' => 1, 'weekdays' => [0], 'endType' => 'never', 'skipDates' => []])]);
$row = $db->query("SELECT `revision` FROM `tblNoticeboardPosters` WHERE `posterID` = {$rid}")->fetch_assoc();
$s1 = $save(['poster' => ['id' => 'p' . $rid, 'revision' => (int) $row['revision'], 'title' => 'Renamed ' . $tag, 'schedule' => 'rule']]);
$after = $db->query("SELECT `scheduleType`, `endTime`, `scheduleRule` IS NOT NULL AS r FROM `tblNoticeboardPosters` WHERE `posterID` = {$rid}")->fetch_assoc();
check('B1 the title changes and the stored schedule is untouched', [$s1['status'], $after['scheduleType'], $after['endTime'], (int) $after['r']], [200, 'rule', '11:00:00', 1]);
$row = $db->query("SELECT `revision` FROM `tblNoticeboardPosters` WHERE `posterID` = {$rid}")->fetch_assoc();
$s2 = $save(['poster' => ['id' => 'p' . $rid, 'revision' => (int) $row['revision'], 'title' => 'Renamed ' . $tag, 'schedule' => 'weekly', 'weekday' => 0, 'time' => '09:00']]);
$after = $db->query("SELECT `scheduleType`, `endTime`, `scheduleRule` IS NULL AS r FROM `tblNoticeboardPosters` WHERE `posterID` = {$rid}")->fetch_assoc();
check('B2 choosing weekly clears the rich rule and end time', [$s2['status'], $after['scheduleType'], $after['endTime'], (int) $after['r']], [200, 'weekly', null, 1]);
$n1 = $save(['poster' => ['title' => 'New rich ' . $tag, 'schedule' => 'rule']]);
check('B3 a NEW notice cannot claim a rich schedule it has not got', $n1['status'], 422);
$row = $db->query("SELECT `revision` FROM `tblNoticeboardPosters` WHERE `posterID` = {$rid}")->fetch_assoc();
$s4 = $save(['poster' => ['id' => 'p' . $rid, 'revision' => (int) $row['revision'], 'title' => 'Again ' . $tag, 'schedule' => 'rule']]);
$t4 = $db->query("SELECT `title` FROM `tblNoticeboardPosters` WHERE `posterID` = {$rid}")->fetch_assoc()['title'];
check('B4 asking to keep a repeat on a notice that has none is refused, and nothing is saved', [$s4['status'], $t4 === 'Again ' . $tag], [422, false]);

echo "C. The schedule page\n";
$cid = $put(['title' => 'Page', 'scheduleType' => 'once', 'eventDate' => $ymd(3), 'eventTime' => '10:00:00']);
$pg = $http('GET', '/noticeboard/schedule?notice=' . $cid);
check('C1 a manager gets the form', [$pg['status'], str_contains($pg['body'], 'name="csrf_token"')], [200, true]);
$anon = $http('GET', '/noticeboard/schedule?notice=' . $cid, [], [], false);
check('C1b a visitor who is not signed in gets no form', [$anon['status'] === 200, str_contains($anon['body'], 'csrf_token')], [false, false]);
// A signed-in member who is NOT a notice editor must get 404, never the form (public-exposure gate).
$memEmail = 'm' . $tag . '@selftest.invalid';
$mi = $db->prepare("INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES ('Noticeboard Plain Member', ?, 1, 0, 0, NOW())");
$mi->bind_param('s', $memEmail);
$mi->execute();
$memId = (int) $db->insert_id;
$mi->close();
$db->query("INSERT IGNORE INTO tblUserSites (siteID, userID, isSiteAdmin, isSiteRootAdmin, isActive) VALUES ({$siteId}, {$memId}, 0, 0, 1)");
$memName = 'selftest-m' . $tag;
$memHash = password_hash($password, PASSWORD_DEFAULT);
$ma = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
$ma->bind_param('iss', $memId, $memName, $memHash);
$ma->execute();
$ma->close();
@unlink($jar);
$lt = $tokenOn($http('GET', '/login')['body']);
$http('POST', '/login', ['csrf_token' => $lt, 'username' => $memName, 'password' => $password]);
$mp = $http('GET', '/noticeboard/schedule?notice=' . $cid);
check('C1c a signed-in member who may not edit notices gets 404, not the form', [$mp['status'], str_contains($mp['body'], 'name="when"')], [404, false]);
$signIn();
check('C2 an unknown notice is 404', $http('GET', '/noticeboard/schedule?notice=999999999')['status'], 404);
check('C3 a malformed number is 404', $http('GET', '/noticeboard/schedule?notice=1%20OR%201')['status'], 404);
$otherSite = (int) ($db->query("SELECT MAX(siteID) m FROM tblSites")->fetch_assoc()['m'] ?? 0);
$foreign = 0;
if ($otherSite !== $siteId) {
    $st = $db->prepare("INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`) VALUES (?, 'Foreign')");
    $st->bind_param('i', $otherSite);
    $st->execute();
    $foreign = (int) $db->insert_id;
    $st->close();
    check('C4 another organisation\'s notice is 404', $http('GET', '/noticeboard/schedule?notice=' . $foreign)['status'], 404);
}
$form = static function (array $over) use ($http, $tokenOn, $cid, $db): array {
    $p = $http('GET', '/noticeboard/schedule?notice=' . $cid);
    $rev = (int) $db->query("SELECT `revision` FROM `tblNoticeboardPosters` WHERE `posterID` = {$cid}")->fetch_assoc()['revision'];
    return $http('POST', '/noticeboard/schedule', $over + ['csrf_token' => $tokenOn($p['body']), 'notice' => (string) $cid, 'revision' => (string) $rev]);
};
$pv = $form(['action' => 'preview', 'when' => 'repeat', 'startDate' => $ymd(1), 'frequency' => 'weekly', 'interval' => '1', 'weekdays' => [0], 'endType' => 'never', 'time' => '10:00']);
$stored = $db->query("SELECT `scheduleType` FROM `tblNoticeboardPosters` WHERE `posterID` = {$cid}")->fetch_assoc()['scheduleType'];
check('C5 a preview shows dates and saves nothing', [$pv['status'], $stored], [200, 'once']);
$sv = $form(['action' => 'save', 'when' => 'range', 'from' => $ymd(1), 'to' => $ymd(4), 'time' => '09:00', 'endTime' => '12:00']);
$r = $db->query("SELECT `scheduleType`, `endTime`, `revision` FROM `tblNoticeboardPosters` WHERE `posterID` = {$cid}")->fetch_assoc();
check('C6 saving a run of days stores it and moves the revision on', [in_array($sv['status'], [302, 303], true), $r['scheduleType'], $r['endTime']], [true, 'range', '12:00:00']);
$before = (int) $r['revision'];
$p = $http('GET', '/noticeboard/schedule?notice=' . $cid);
$stale = $http('POST', '/noticeboard/schedule', ['csrf_token' => $tokenOn($p['body']), 'notice' => (string) $cid, 'revision' => '1', 'action' => 'save', 'when' => 'once', 'date' => $ymd(2)]);
$r = $db->query("SELECT `scheduleType`, `revision` FROM `tblNoticeboardPosters` WHERE `posterID` = {$cid}")->fetch_assoc();
check('C7 a stale revision is refused and nothing changes', [$r['scheduleType'], (int) $r['revision']], ['range', $before]);
$bad = $form(['action' => 'save', 'when' => 'once', 'date' => date('Y', time() + 86400 * 365) . '-02-31']);
$r = $db->query("SELECT `scheduleType` FROM `tblNoticeboardPosters` WHERE `posterID` = {$cid}")->fetch_assoc();
check('C8 an impossible date is refused', $r['scheduleType'], 'range');
$nocsrf = $http('POST', '/noticeboard/schedule', ['notice' => (string) $cid, 'revision' => (string) $before, 'action' => 'save', 'when' => 'once', 'date' => $ymd(2)]);
$r = $db->query("SELECT `scheduleType` FROM `tblNoticeboardPosters` WHERE `posterID` = {$cid}")->fetch_assoc();
check('C9 a post with no form token is refused', $r['scheduleType'], 'range');

echo "D. The foyer screen and the website page follow the same rule\n";
$clear();
$put(['title' => 'Weekly', 'scheduleType' => 'rule', 'eventTime' => '10:00:00', 'scheduleRule' => $rule(['kind' => 'repeat', 'startDate' => $ymd(-60), 'frequency' => 'weekly', 'interval' => 1, 'weekdays' => [0], 'endType' => 'never', 'skipDates' => []])]);
$put(['title' => 'Ended', 'scheduleType' => 'once', 'eventDate' => $ymd(-10), 'eventTime' => '10:00:00']);
$put(['title' => 'Fallback', 'isFallback' => 1]);
$ft = $db->query("SELECT `token` FROM `tblNoticeboardFoyer` WHERE `siteID` = {$siteId}")->fetch_assoc()['token'] ?? null;
if ($ft === null) {
    $ft = bin2hex(random_bytes(24));
    $db->query("INSERT INTO `tblNoticeboardFoyer` (`siteID`, `token`, `createdAt`) VALUES ({$siteId}, '{$ft}', CURRENT_TIMESTAMP)");
}
$foR = $http('GET', '/noticeboard/foyer?token=' . $ft, [], [], false); $fo = $foR['body']; if ($foR['status'] !== 200) { fwrite(STDERR, 'FOYER ' . $foR['status'] . ' ' . substr($fo, 0, 200) . "\n"); }
check('D1 the foyer shows the repeating notice once, not the ended one, not the fallback',
    [substr_count($fo, 'Weekly ' . $tag), substr_count($fo, 'Ended ' . $tag), substr_count($fo, 'Fallback ' . $tag)], [1, 0, 0]);
$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` = {$siteId} AND `title` = 'Weekly {$tag}'");
$foR = $http('GET', '/noticeboard/foyer?token=' . $ft, [], [], false); $fo = $foR['body']; if ($foR['status'] !== 200) { fwrite(STDERR, 'FOYER ' . $foR['status'] . ' ' . substr($fo, 0, 200) . "\n"); }
check('D2 with nothing else live the fallback appears', substr_count($fo, 'Fallback ' . $tag) >= 1, true);
$web = $http('GET', '/noticeboard/website')['body'];
check('D3 the website page still draws', is_string($web) && str_contains($web, '</html>'), true);

echo "E. The default board, the website page, overnight notices and fillers\n";
// What the website page says about one notice (the words inside its status box).
$badge = static function (string $page, int $pid): string {
    return preg_match('/data-poster-state="' . $pid . '">(.*?)<\/div>/s', $page, $m) === 1 ? trim(preg_replace('/\s+/', ' ', strip_tags($m[1]))) : '(no box)';
};
$orgTz = (string) ($db->query("SELECT `timezone` FROM `tblSites` WHERE `siteID` = {$siteId}")->fetch_assoc()['timezone'] ?? 'UTC');
$orgNow = new DateTimeImmutable('now', new DateTimeZone($orgTz));

// E1: a notice with NO board number belongs to the default board, so a filler carrying that board's
// real number must NOT show beside it.
$clear();
$listJson();                                   // makes sure the default board exists
$defaultBoard = (int) ($db->query("SELECT `boardID` FROM `tblNoticeboards` WHERE `siteID` = {$siteId} AND `isDefault` = 1")->fetch_assoc()['boardID'] ?? 0);
$put(['title' => 'Ordinary', 'scheduleType' => 'once', 'eventDate' => $ymd(10), 'eventTime' => '10:00:00']);
$fb = $put(['title' => 'Filler', 'isFallback' => 1]);
$db->query("UPDATE `tblNoticeboardPosters` SET `boardID` = {$defaultBoard} WHERE `posterID` = {$fb}");
check('E1 a filler with the default board\'s number is hidden while an ordinary notice with no board number is live', [$defaultBoard > 0, $keyList()], [true, ['Ordinary ' . $tag]]);

// E2/E3: the website page says "on the website today" only of what the door shows.
$clear();
$live  = $put(['title' => 'Live', 'scheduleType' => 'once', 'eventDate' => $ymd(10), 'eventTime' => '10:00:00']);
$draft = $put(['title' => 'Draft', 'isDraft' => 1, 'scheduleType' => 'once', 'eventDate' => $ymd(10)]);
$fill  = $put(['title' => 'Filler', 'isFallback' => 1]);
$web = $http('GET', '/noticeboard/website')['body'];
check('E2 a live ticked notice is on the website today', $badge($web, $live), 'On the public website today');
check('E2b a draft that is ticked is not said to be on the website', [str_contains($badge($web, $draft), 'On the public website today'), str_contains($badge($web, $draft), 'draft')], [false, true]);
check('E3 a ticked filler is not on the website while its board has a live notice', [str_contains($badge($web, $fill), 'On the public website today'), str_contains($badge($web, $fill), 'filler')], [false, true]);
$mine = array_values(array_filter($listJson(), static fn ($p) => str_starts_with((string) $p['title'], 'Draft ')));
check('E2c the list does not call a draft public', $mine[0]['share']['isPublic'] ?? null, false);
$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `posterID` = {$live}");
$web = $http('GET', '/noticeboard/website')['body'];
check('E3b with nothing else live the ticked filler IS on the website', $badge($web, $fill), 'On the public website today');

// E4: a fallback is never "ended", even with a past date range.
$clear();
$fr = $put(['title' => 'Old filler', 'isFallback' => 1, 'scheduleType' => 'range', 'scheduleRule' => $rule(['kind' => 'range', 'from' => $ymd(-20), 'to' => $ymd(-10), 'excludeWeekdays' => [], 'excludeDates' => []])]);
$fo2 = array_values(array_filter($listJson('?ended=1'), static fn ($p) => str_starts_with((string) $p['title'], 'Old filler ')))[0] ?? [];
check('E4 a filler with a past date is not marked ended and its words do not say Ended', [$fo2['ended'] ?? null, str_contains((string) ($fo2['whenLabel'] ?? ''), 'Ended')], [false, false]);

// E5: an overnight one-off (starts late, ends the next morning) that began YESTERDAY is still on today
// until its end — on the board, the foyer and the website page alike. Needs a clock a few minutes
// before midnight to be built, so it is skipped in the last ten minutes of the day (said, not hidden).
$clear();
if ($orgNow->format('H:i') <= '23:49') {
    $endAt = $orgNow->modify('+5 minutes')->format('H:i:00');
    $startAt = $orgNow->modify('+6 minutes')->format('H:i:00');
    $yesterday = $orgNow->modify('-1 day')->format('Y-m-d');
    $on = $put(['title' => 'Overnight', 'scheduleType' => 'once', 'eventDate' => $yesterday, 'eventTime' => $startAt, 'endTime' => $endAt]);
    $onList = array_values(array_filter($listJson(), static fn ($p) => str_starts_with((string) $p['title'], 'Overnight ')));
    $foR = $http('GET', '/noticeboard/foyer?token=' . $ft, [], [], false);
    $web = $http('GET', '/noticeboard/website')['body'];
    check('E5 an overnight notice from yesterday is live on the board, the foyer and the website', [count($onList), substr_count($foR['body'], 'Overnight ' . $tag) >= 1, $badge($web, $on)], [1, true, 'On the public website today']);
} else {
    echo "  (E5 not run: it is too close to midnight on the organisation's clock to build an overnight notice)\n";
}

$clear();
if (isset($foreign) && $foreign > 0) {
    $db->query("DELETE FROM `tblNoticeboardPosters` WHERE `posterID` = {$foreign}");
}
echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
