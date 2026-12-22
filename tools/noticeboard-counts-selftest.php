<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-counts-selftest.php
 *
 * The noticeboard's view counts, over HTTP against a real database (#1257, B3, D-279).
 *
 * WHY: the owner agreed to count how often each notice is looked at on one
 * condition: daily totals per notice and NOTHING about the person. This proves
 * that (the table has no column that could hold a person, a device, an address,
 * a cookie or a referrer), and that the endpoint counts only what a reader may
 * see right now: another organisation's notice and a removed notice give the
 * one answer "not here", an API key counts nothing, and a day is the
 * ORGANISATION's day. It also proves the 13-month clear-out deletes old totals
 * and keeps recent ones, per organisation, and that only the board's managers
 * are shown the totals.
 *
 * WHAT IT CANNOT DO: it does not run the board's JavaScript (that is
 * tools/noticeboard-board-browser-selftest.mjs) and a public-page / QR-scan count
 * is driven in tools/public-door-selftest.php. One worker, so two simultaneous
 * counts are untested (the write is one upsert, `total = total + 1`).
 *
 * Usage: SELFTEST_DB_NAME=selftest_nbcounts SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/noticeboard-counts-selftest.php
 * The database must already hold web/_sql/full_schema.sql. Refuses rather than
 * skipping when anything is missing.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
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
$child = sys_get_temp_dir() . $sep . 'nb-counts-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/noticeboard-counts-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/noticeboard-counts-selftest.php for ONE run. Test only.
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
    . "VALUES ('Noticeboard Counts Admin', ?, 1, 1, 1, NOW())"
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

/** One POST of a JSON body. $headers replaces the session token header when given. */
$send = static function (string $path, string $token, array $payload, ?array $headers = null) use ($port, $jar): array {
    $h = curl_init('http://127.0.0.1:' . $port . $path);
    $opts = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_HTTPHEADER => $headers ?? ['Content-Type: application/json', 'X-CSRF-Token: ' . $token],
        CURLOPT_POSTFIELDS => json_encode($payload),
    ];
    if ($headers === null) {
        $opts[CURLOPT_COOKIEJAR]  = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    curl_setopt_array($h, $opts);
    $raw    = (string) curl_exec($h);
    $status = (int) curl_getinfo($h, CURLINFO_HTTP_CODE);
    return ['status' => $status, 'json' => json_decode($raw, true)];
};
/** A setting row, replaced (the cron address wants a token). */
$put = static function (string $key, ?string $value) use ($db): void {
    $del = $db->prepare('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL');
    $del->bind_param('s', $key); $del->execute(); $del->close();
    $ins = $db->prepare("INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, ?, ?, '', 0)");
    $ins->bind_param('ss', $key, $value); $ins->execute(); $ins->close();
};

$cnt = static function (string $where = '1') use ($db): int {
    return (int) ($db->query("SELECT COALESCE(SUM(`total`), 0) AS n FROM `tblNoticeboardCounts` WHERE {$where}")->fetch_assoc()['n'] ?? 0);
};
$mkPoster = static function (int $site, string $title, string $extra = '') use ($db): int {
    $db->query("INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`) VALUES ({$site}, '" . $db->real_escape_string($title) . "')");
    $id = (int) $db->insert_id;
    if ($extra !== '') {
        $db->query("UPDATE `tblNoticeboardPosters` SET {$extra} WHERE `posterID` = {$id}");
    }
    return $id;
};
$post = static function (array $payload, ?array $headers = null) use ($send, &$token): array {
    $r = $send('/api/noticeboard/count', $token, $payload, $headers);
    $next = (string) ($r['json']['meta']['csrfToken'] ?? '');
    if ($next !== '' && $headers === null) {
        $token = $next;
    }
    return $r;
};
$token = $tokenOn($http('GET', '/noticeboard')['body']);
$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` = {$siteId}");
$db->query('DELETE FROM `tblNoticeboardCounts`');

echo "A. The table can hold nothing about a person\n";
$cols = [];
$rs = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardCounts' ORDER BY ORDINAL_POSITION");
while ($row = $rs->fetch_assoc()) { $cols[] = (string) $row['COLUMN_NAME']; }
check('A1 its columns are the organisation, the notice, the day, the kind and a number, and nothing else', $cols, ['siteID', 'posterID', 'day', 'kind', 'total']);
check('A2 no column name could carry a person, address, device, cookie or referrer', preg_grep('/user|ip|addr|agent|cookie|referer|referrer|session|device|email|name|token|account/i', $cols), []);
$kinds = (string) $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardCounts' AND COLUMN_NAME = 'kind'")->fetch_assoc()['COLUMN_TYPE'];
check('A3 the kinds are exactly open, page, scan, link and ics', $kinds, "enum('open','page','scan','link','ics')");

echo "B. Counting a notice a reader can see\n";
$pid  = $mkPoster($siteId, 'Counted ' . $tag);
$pidS = 'p' . $pid;
$b1 = $post(['poster' => $pidS, 'kind' => 'open']);
check('B1 an opening is counted (200, counted)', [$b1['status'], $b1['json']['data']['counted'] ?? null], [200, true]);
$b1b = $post(['poster' => $pidS, 'kind' => 'open']);
check('B1b the SAME session repeating the same look within a minute is quietly not counted (200, counted false)', [$b1b['status'], $b1b['json']['data']['counted'] ?? null], [200, false]);
$post(['poster' => $pidS, 'kind' => 'link']);
$post(['poster' => $pidS, 'kind' => 'ics']);
$rows = [];
$rs = $db->query("SELECT `kind`, `total` FROM `tblNoticeboardCounts` WHERE `posterID` = {$pid} ORDER BY `kind`");
while ($row = $rs->fetch_assoc()) { $rows[(string) $row['kind']] = (int) $row['total']; }
ksort($rows);
check('B2 two openings sent, one counted; one link and one calendar file: 1, 1 and 1 (one row per day and kind)', $rows, ['ics' => 1, 'link' => 1, 'open' => 1]);
$today = (new DateTimeImmutable('now', new DateTimeZone((string) $db->query("SELECT `timezone` FROM `tblSites` WHERE `siteID` = {$siteId}")->fetch_assoc()['timezone'])))->format('Y-m-d');
check('B3 the day is the organisation\'s own calendar day', (int) $db->query("SELECT COUNT(*) AS c FROM `tblNoticeboardCounts` WHERE `posterID` = {$pid} AND `day` = '{$today}'")->fetch_assoc()['c'], 3);
check('B4 the count belongs to the notice\'s organisation', (int) $db->query("SELECT COUNT(DISTINCT `siteID`) AS c FROM `tblNoticeboardCounts` WHERE `posterID` = {$pid} AND `siteID` = {$siteId}")->fetch_assoc()['c'], 1);
$replacement = (string) ($b1['json']['meta']['csrfToken'] ?? '');
check('B5 the answer hands back a replacement form token (the page keeps posting)', $replacement !== '', true);

echo "C. What is refused\n";
$total = $cnt();
$c1 = $post(['poster' => $pidS, 'kind' => 'page']);
check('C1 "page" and "scan" cannot be sent by a browser (422): the server counts those itself', $c1['status'], 422);
$c2 = $post(['poster' => $pidS, 'kind' => 'banana']);
check('C2 an unknown kind is refused (422)', $c2['status'], 422);
$c3 = $post(['poster' => 'seven', 'kind' => 'open']);
check('C3 something that is not a notice number is "not here" (404)', [$c3['status'], $c3['json']['message'] ?? null], [404, 'That notice is not here.']);
$db->query("INSERT INTO `tblSites` (`siteName`, `siteKey`, `timezone`, `isActive`) VALUES ('Other {$tag}', 'oth{$tag}', 'Pacific/Auckland', 1)");
$other = (int) $db->insert_id;
$theirs = $mkPoster($other, 'Theirs ' . $tag);
$c4 = $post(['poster' => 'p' . $theirs, 'kind' => 'open']);
check('C4 another organisation\'s notice is "not here" (404), word for word as a missing one', [$c4['status'], $c4['json']['message'] ?? null], [404, 'That notice is not here.']);
$gone = $mkPoster($siteId, 'Gone ' . $tag, '`isDeleted` = 1, `deletedAt` = UTC_TIMESTAMP()');
$c5 = $post(['poster' => 'p' . $gone, 'kind' => 'open']);
check('C5 a removed notice is not counted (404)', [$c5['status'], $cnt("`posterID` = {$gone}")], [404, 0]);
$draft = $mkPoster($siteId, 'Draft ' . $tag, '`isDraft` = 1');
$c6 = $post(['poster' => 'p' . $draft, 'kind' => 'open']);
check('C6 a draft is not counted (404)', [$c6['status'], $cnt("`posterID` = {$draft}")], [404, 0]);
$sug = $mkPoster($siteId, 'Suggested ' . $tag, "`isDraft` = 1, `suggestState` = 'waiting'");
$c7 = $post(['poster' => 'p' . $sug, 'kind' => 'open']);
check('C7 a waiting suggestion is not counted (404)', [$c7['status'], $cnt("`posterID` = {$sug}")], [404, 0]);
$plain = 'wbms_' . bin2hex(random_bytes(16));
$ks = $db->prepare("INSERT INTO `tblApiKeys` (`siteID`, `name`, `keyHash`, `keyPrefix`, `scopes`) VALUES (?, 'selftest', ?, ?, 'noticeboard:read,noticeboard:write')");
$kh = hash('sha256', $plain); $kp = substr($plain, 0, 9);
$ks->bind_param('iss', $siteId, $kh, $kp); $ks->execute(); $ks->close();
$c8 = $post(['poster' => $pidS, 'kind' => 'open'], ['Content-Type: application/json', 'Authorization: Bearer ' . $plain]);
check('C8 an API key counts nothing (404)', [$c8['status'], $cnt("`posterID` = {$pid}")], [404, 3]);
$c9 = $http('POST', '/api/noticeboard/count', [], [], false);
check('C9 a request with no sign-in and no form token counts nothing', [$c9['status'] >= 400, $cnt("`posterID` = {$pid}")], [true, 3]);
$c10 = $http('GET', '/api/noticeboard/count');
check('C10 a GET is refused', $c10['status'] >= 400, true);
check('C11 none of those refusals wrote a row anywhere', $cnt(), $total);

echo "D. The organisation's own day\n";
$db->query("UPDATE `tblSites` SET `timezone` = 'Pacific/Auckland' WHERE `siteID` = {$siteId}");
$nz = (new DateTimeImmutable('now', new DateTimeZone('Pacific/Auckland')))->format('Y-m-d');
$dpid = $mkPoster($siteId, 'Day ' . $tag);
$d1 = $post(['poster' => 'p' . $dpid, 'kind' => 'open']);
$dayStored = (string) ($db->query("SELECT `day` FROM `tblNoticeboardCounts` WHERE `posterID` = {$dpid}")->fetch_assoc()['day'] ?? '');
check('D1 an organisation in Auckland has its count put on Auckland\'s date, not the server\'s', [$d1['status'], $dayStored], [200, $nz]);
$db->query("UPDATE `tblSites` SET `timezone` = 'Pacific/Pago_Pago' WHERE `siteID` = {$siteId}");
$west = (new DateTimeImmutable('now', new DateTimeZone('Pacific/Pago_Pago')))->format('Y-m-d');
$dpid2 = $mkPoster($siteId, 'Day west ' . $tag);
$post(['poster' => 'p' . $dpid2, 'kind' => 'open']);
check('D2 and one on the far side of the date line has THAT date', (string) ($db->query("SELECT `day` FROM `tblNoticeboardCounts` WHERE `posterID` = {$dpid2}")->fetch_assoc()['day'] ?? ''), $west);
$db->query("UPDATE `tblSites` SET `timezone` = 'UTC' WHERE `siteID` = {$siteId}");
$today = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');

echo "D3. A calendar file the portal serves is counted ONCE, by the portal alone\n";
$icsPid = $mkPoster($siteId, 'Dated ' . $tag, "`scheduleType` = 'once', `eventDate` = '2099-03-01', `eventTime` = '19:00:00'");
$beforeIcs = $cnt("`posterID` = {$icsPid} AND `kind` = 'ics'");
$icsGet = $http('GET', '/noticeboard/ics?notice=p' . $icsPid);
check('D3a the member gets the calendar file', [$icsGet['status'], str_contains($icsGet['body'], 'BEGIN:VCALENDAR')], [200, true]);
check('D3b following that link leaves exactly one more on the day\'s calendar total (the page sends no second beacon: browser test T8)', $cnt("`posterID` = {$icsPid} AND `kind` = 'ics'") - $beforeIcs, 1);

echo "D4. The once-a-minute allowance belongs to a session, and forgets after the minute\n";
$throttleProbe = static function (string $code): string {
    $php = escapeshellarg(PHP_BINARY);
    $tmp = sys_get_temp_dir();
    return trim((string) shell_exec($php . ' -d session.save_path=' . escapeshellarg($tmp) . ' -r ' . escapeshellarg($code) . ' 2>&1'));
};
$probeCode = 'require ' . var_export($repo . '/web/_core/NoticeboardCountThrottle.php', true) . ';
use Portal\Core\NoticeboardCountThrottle as T; session_start(); $o = [];
$o[] = T::allow(7, "open", 1000) ? "y" : "n";
$o[] = T::allow(7, "open", 1030) ? "y" : "n";
$o[] = T::allow(7, "link", 1030) ? "y" : "n";
$o[] = T::allow(8, "open", 1030) ? "y" : "n";
$o[] = T::allow(7, "open", 1061) ? "y" : "n";
for ($i = 0; $i < 300; $i++) { T::allow(1000 + $i, "open", 5000); }
$o[] = T::allow(1, "open", 5100) ? "y" : "n";
$o[] = (string) count($_SESSION["noticeboardCountSeen"]);
echo implode(",", $o);';
check('D4 same look again: no; another kind: yes; another notice: yes; after the minute: yes; old entries are forgotten (list does not grow)', $throttleProbe($probeCode), 'y,n,y,y,y,y,1');
check('D4b the throttle is not part of the counting path: it passes nothing about the session to the count', [
    str_contains((string) file_get_contents($repo . '/web/_core/NoticeboardCounts.php'), 'Throttle'),
    str_contains((string) file_get_contents($repo . '/web/_core/NoticeboardCountThrottle.php'), 'NoticeboardCounts::'),
], [false, false]);

echo "D5. The clear-out's sentence on Admin, Maintenance, Retention\n";
$ret = (string) file_get_contents($repo . '/web/_apps/admin/maintenance/retention.php');
check('D5 a failed totals clear-out (-1) is worded as "could not be checked" and is never printed as a number', [
    str_contains($ret, "old noticeboard view totals could NOT be checked this time"),
    preg_match('/\(int\) \(\$result\[\'noticeCountsDeleted\'\] \?\? 0\) >= 0/', $ret),
], [true, 1]);

echo "E. A removed notice's own count is kept out of the managers' board but the row cascades with the notice\n";
$cascade = $mkPoster($siteId, 'Cascade ' . $tag);
$db->query("INSERT INTO `tblNoticeboardCounts` (`siteID`, `posterID`, `day`, `kind`, `total`) VALUES ({$siteId}, {$cascade}, '{$today}', 'open', 1)");
$db->query("DELETE FROM `tblNoticeboardPosters` WHERE `posterID` = {$cascade}");
check('E1 deleting a notice for good takes its totals with it (no orphan rows)', $cnt("`posterID` = {$cascade}"), 0);

echo "F. The 13-month clear-out\n";
$cronToken = bin2hex(random_bytes(16));
$put('maintenance.cronToken', $cronToken);
$old = $mkPoster($siteId, 'Old counts ' . $tag);
$fourteen = (new DateTimeImmutable($today))->modify('-14 months')->format('Y-m-d');
$twelve   = (new DateTimeImmutable($today))->modify('-12 months')->format('Y-m-d');
$twoYears = (new DateTimeImmutable($today))->modify('-24 months')->format('Y-m-d');
foreach ([$twoYears, $fourteen, $twelve, $today] as $d) {
    $db->query("INSERT INTO `tblNoticeboardCounts` (`siteID`, `posterID`, `day`, `kind`, `total`) VALUES ({$siteId}, {$old}, '{$d}', 'open', 5)");
}
$theirOld = $mkPoster($other, 'Their old ' . $tag);
$db->query("INSERT INTO `tblNoticeboardCounts` (`siteID`, `posterID`, `day`, `kind`, `total`) VALUES ({$other}, {$theirOld}, '{$fourteen}', 'open', 7)");
$ran = $http('GET', '/cron/retention-sweep?token=' . $cronToken, [], [], false);
check('F1 the real job ran', [$ran['status'], str_contains($ran['body'], '"status":"ok"')], [200, true]);
check('F2 it reported the three old days it deleted (24 and 14 months here, 14 months at the other organisation)',
    preg_match('/"noticeCountsDeleted":(-?\d+)/', $ran['body'], $m) === 1 ? (int) $m[1] : null, 3);
check('F3 and it kept the recent ones (12 months, today)', $cnt("`posterID` = {$old}"), 10);
check('F4 the other organisation\'s old total went by its own clock too', $cnt("`posterID` = {$theirOld}"), 0);
$ran2 = $http('GET', '/cron/retention-sweep?token=' . $cronToken, [], [], false);
check('F5 a second run finds nothing more', preg_match('/"noticeCountsDeleted":(-?\d+)/', $ran2['body'], $m) === 1 ? (int) $m[1] : null, 0);
$put('maintenance.cronToken', '');

echo "G. Only the board's managers are shown the totals\n";
$g = $http('GET', '/noticeboard/manage/board');
$all = $g['body'];
check('G1 the manager sees the counts strip with "rough figures" wording', [str_contains($all, 'data-notice-counts'), str_contains($all, 'rough figures')], [true, true]);
$db->query("UPDATE `tblUsers` SET `isAdmin` = 0, `isRootAdmin` = 0 WHERE `userID` = {$userId}");
$db->query("UPDATE `tblUserSites` SET `isSiteAdmin` = 0, `isSiteRootAdmin` = 0 WHERE `userID` = {$userId}");
$g2 = $http('GET', '/noticeboard/manage/board');
check('G2 a person who manages nothing is not shown them', [str_contains($g2['body'], 'data-notice-counts')], [false]);
$db->query("UPDATE `tblUsers` SET `isAdmin` = 1, `isRootAdmin` = 1 WHERE `userID` = {$userId}");
$db->query("UPDATE `tblUserSites` SET `isSiteAdmin` = 1, `isSiteRootAdmin` = 1 WHERE `userID` = {$userId}");
$board = (string) $http('GET', '/api/noticeboard/list')['body'];
check('G3 the members\' list carries no counts', [str_contains($board, 'total'), str_contains($board, 'looked')], [false, false]);

echo "H. The endpoint and the class read nothing about who is asking (the gate is the other half)\n";
$endpoint = (string) file_get_contents($repo . '/web/_apps/noticeboard/api/count.php');
$tokens = token_get_all($endpoint . "\n" . (string) file_get_contents($repo . '/web/_core/NoticeboardCounts.php'));
$bad = [];
foreach ($tokens as $t) {
    if (is_array($t) === true && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) === false && preg_match('/REMOTE_ADDR|HTTP_USER_AGENT|HTTP_REFERER|\$_COOKIE|session_id/', $t[1]) === 1) {
        $bad[] = $t[1];
    }
}
check('H1 no live token in either file names the address, browser, referrer, cookie or session id', $bad, []);

$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` IN ({$siteId}, {$other})");
$db->query('DELETE FROM `tblNoticeboardCounts`');
echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
