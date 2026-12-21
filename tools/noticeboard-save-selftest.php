<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-save-selftest.php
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
$child = sys_get_temp_dir() . $sep . 'nb-save-' . bin2hex(random_bytes(6));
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
// $token is always the latest the server handed back, as the host keeps it.
$token = $tokenOn($http('GET', '/noticeboard')['body']);
$save = static function (array $payload, string $path = '/api/noticeboard/save') use ($send, &$token): array {
    $r = $send($path, $token, $payload);
    $next = (string) ($r['json']['meta']['csrfToken'] ?? '');
    if ($next !== '') {
        $token = $next;
    }
    return $r;
};

echo "A. Two saves in one visit, each carrying the token the last answer returned\n";
check('A0 the board page carries a form token (premise)', $token !== '', true);
$t1  = $token;
$one = $save(['poster' => ['title' => 'First ' . $tag]]);
check('A1 the first save is accepted', [$one['status'], $one['json']['status'] ?? null], [200, 'ok']);
check('A2 the answer carries a REPLACEMENT token (the host reads this)', $token !== $t1, true);
$t2  = $token;
$two = $save(['poster' => ['title' => 'Second ' . $tag]]);
check('A3 the second save, with the replacement, is accepted', [$two['status'], $two['json']['status'] ?? null], [200, 'ok']);
check('A4 the second answer carries another replacement', $token !== $t2, true);
check('A5 BOTH notices are stored', $titles(), ['First ' . $tag, 'Second ' . $tag]);

echo "B. The old host: the page-load token used again (proves A could fail)\n";
$signIn();
$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` = {$siteId}");
$loadToken = $tokenOn($http('GET', '/noticeboard')['body']);
$b1 = $send('/api/noticeboard/save', $loadToken, ['poster' => ['title' => 'Old host first ' . $tag]]);
$b2 = $send('/api/noticeboard/save', $loadToken, ['poster' => ['title' => 'Old host second ' . $tag]]);
check('B1 the first save with the page-load token works', $b1['status'], 200);
check('B2 the SECOND save with the same token is refused', $b2['status'] !== 200, true);
check('B3 and its notice was never stored', $titles(), ['Old host first ' . $tag]);

echo "C. The served page's host script follows the rule (its text)\n";
$html = $http('GET', '/noticeboard')['body'];
check('C1 the host reads the live token at post time', str_contains($html, 'window.Portal.csrf()'), true);
check('C2 the host hands every answer to Portal.rememberCsrf', str_contains($html, 'window.Portal.rememberCsrf(answer)'), true);
check('C3 the host sends one write at a time (a queue: save, remove, upload and Undo)', substr_count($html, 'return host.enqueue(async function ()'), 4);
check('C4 the host says so when a load fails', str_contains($html, 'could not be loaded just now'), true);
check('C5 the post uses the live token, not the load-time copy', str_contains($html, "'X-CSRF-Token': host.liveToken()"), true);
$token = $tokenOn($html);

$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` = {$siteId}");

echo "D. Add, change, and a stale change (#1162)\n";
$add = $save(['poster' => ['id' => 'new1234', 'title' => 'Harvest ' . $tag, 'link' => 'https://example.org/h']]);
$poster = $add['json']['data']['poster'] ?? [];
$id  = (string) ($poster['id'] ?? '');
check('D1 an add answers with the real id p<number>', preg_match('/^p\d{1,9}$/', $id), 1);
check('D2 the answer gives back the browser\'s temporary id as clientId', $add['json']['data']['clientId'] ?? null, 'new1234');
check('D3 a new notice is at revision 1', $poster['revision'] ?? null, 1);
$list = json_decode($http('GET', '/api/noticeboard/list')['body'], true);
// The list adds the notice's share address (#1257), which a save's answer does not carry.
$listed = array_map(static function (array $one): array { unset($one['share']); return $one; }, is_array($list['data'] ?? null) ? $list['data'] : []);
check('D4 the list gives the same notice, in the same shape, with its revision', $listed, [$poster]);
// 🎬 A YouTube link (#1257, D-271) saved through the real handler comes back as a player with a picture.
$yv = $save(['poster' => ['id' => 'new5555', 'title' => 'Film ' . $tag, 'image' => 'https://youtu.be/wFhlwVMb9wY?si=a', 'mediaType' => 'image']]);
$yp = $yv['json']['data']['poster'] ?? [];
check('D4a a YouTube link is stored and sent back as a player with YouTube\'s picture', [$yp['mediaType'] ?? null, $yp['canva'] ?? null, $yp['thumb'] ?? null, $yp['videoSite'] ?? null],
    ['canva', 'https://www.youtube-nocookie.com/embed/wFhlwVMb9wY?rel=0&playsinline=1', 'https://i.ytimg.com/vi/wFhlwVMb9wY/hqdefault.jpg', 'YouTube']);
$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `posterID` = " . (int) substr((string) ($yp['id'] ?? 'p0'), 1));
$stale = $save(['poster' => ['id' => 'p99999999', 'revision' => 1, 'title' => 'No such notice']]);
check('D5 a number that is on no board is 404', [$stale['status'], $stale['json']['message'] ?? null], [404, 'That notice is not on this board.']);
$chg = $save(['poster' => ['id' => $id, 'revision' => 1, 'title' => 'Harvest supper ' . $tag, 'link' => 'https://example.org/h']]);
check('D6 a change naming the right revision is stored and bumps it', [$chg['status'], $chg['json']['data']['poster']['revision'] ?? null], [200, 2]);
check('D7 and it is the same row, not a second one', $titles(), ['Harvest supper ' . $tag]);
$before = $everyRow();
$old = $save(['poster' => ['id' => $id, 'revision' => 1, 'title' => 'From a stale tab']]);
check('D8 a change naming the old revision is refused with 409 and says why', [$old['status'], str_contains((string) ($old['json']['message'] ?? ''), 'Someone else changed this notice')], [409, true]);
check('D9 and nothing at all was written', $everyRow(), $before);
check('D10 the refusal still carries the replacement token', ($old['json']['meta']['csrfToken'] ?? '') !== '', true);
$norev = $save(['poster' => ['id' => $id, 'title' => 'No revision named']]);
check('D11 a change that names no revision is refused', [$norev['status'], $everyRow()], [422, $before]);

echo "E. Removing names one notice\n";
// "The stale tab" is a browser holding only the first notice; another is added after it loaded.
$other = $save(['poster' => ['title' => 'Added later by somebody else ' . $tag]]);
$otherId = (string) ($other['json']['data']['poster']['id'] ?? '');
$db->query("UPDATE `tblNoticeboardPosters` SET `showOnWebsite` = 1 WHERE `posterID` = " . (int) substr($id, 1));
$db->query("UPDATE `tblNoticeboardPosters` SET `showOnWebsite` = 1 WHERE `posterID` = " . (int) substr($otherId, 1));
$un = $save(['poster' => ['title' => 'Unrelated add ' . $tag]]);
$unId = (string) ($un['json']['data']['poster']['id'] ?? '');
check('E1 a website tick survives an unrelated add, and does not move the revision', [$rows()['Harvest supper ' . $tag][0], $rows()['Harvest supper ' . $tag][1]], [2, 1]);
$save(['poster' => ['id' => $unId, 'revision' => 1, 'title' => 'Unrelated changed ' . $tag]]);
check('E2 a website tick survives an unrelated change', $rows()['Added later by somebody else ' . $tag][1], 1);
$before = $everyRow();
$rmStale = $save(['remove' => $id, 'revision' => 1]);
check('E3 a removal naming the old revision is refused, nothing written', [$rmStale['status'], $everyRow()], [409, $before]);
$rm = $save(['remove' => $id, 'revision' => 2]);
check('E4 a removal naming the right revision is accepted', [$rm['status'], $rm['json']['data']['removed'] ?? null], [200, $id]);
check('E5 only that notice left the board', $titles(), ['Added later by somebody else ' . $tag, 'Unrelated changed ' . $tag]);
$gone = $db->query('SELECT `isDeleted`, `showOnWebsite`, `deletedAt` IS NOT NULL AS `stamped`, TIMESTAMPDIFF(MINUTE, `deletedAt`, UTC_TIMESTAMP()) AS `age` FROM `tblNoticeboardPosters` WHERE `posterID` = ' . (int) substr($id, 1))->fetch_assoc();
check('E6 it is off the public website and the moment of removal is recorded in UTC', [(int) $gone['isDeleted'], (int) $gone['showOnWebsite'], (int) $gone['stamped'], abs((int) $gone['age']) < 5], [1, 0, 1, true]);
$again = $save(['poster' => ['id' => $id, 'revision' => 3, 'title' => 'Bring it back']]);
check('E7 a change to a removed notice is refused: it was removed, and is not revived', [$again['status'], $again['json']['message'] ?? null, $titles()], [409, 'This notice was removed by someone else since you opened the board.', ['Added later by somebody else ' . $tag, 'Unrelated changed ' . $tag]]);

echo "F. The old whole-board shape is refused\n";
$before = $everyRow();
foreach ([
    'F1 posters with a list' => ['posters' => [['title' => 'x']]],
    'F2 posters empty (which used to hide the whole board)' => ['posters' => []],
    'F3 neither poster nor remove' => ['something' => 1],
    'F4 both at once' => ['poster' => ['title' => 'x'], 'remove' => 'p1'],
] as $label => $payload) {
    $r = $save($payload);
    check($label . ' is 422 and writes nothing', [$r['status'], str_contains((string) ($r['json']['message'] ?? ''), 'no longer accepted'), $everyRow()], [422, true, $before]);
}

echo "G. Every field is checked before anything is written, and the refusal names it\n";
$bad = [
    'G01 no title'             => [['title' => '   '], 'Give the notice a title.'],
    'G02 title too long'       => [['title' => str_repeat('a', 256)], 'The title is too long: at most 255 characters.'],
    'G03 sub-label too long'   => [['kicker' => str_repeat('a', 121)], 'The sub-label is too long: at most 120 characters.'],
    'G04 location too long'    => [['location' => str_repeat('a', 256)], 'The location is too long: at most 255 characters.'],
    'G05 category'             => [['category' => 'Cheese'], 'Choose a category from the list'],
    'G06 schedule'             => [['schedule' => 'fortnightly'], 'Choose either a one-off date or a weekly day.'],
    'G07 impossible date'      => [['date' => '2027-02-31'], 'The date is not a real date.'],
    'G08 date as words'        => [['date' => 'next Sunday'], 'The date is not a real date.'],
    'G09 weekday 7'            => [['schedule' => 'weekly', 'weekday' => 7], 'Choose the day of the week'],
    'G10 time 24:00'           => [['time' => '24:00'], 'The time must be hours and minutes'],
    'G11 time 19:60'           => [['time' => '19:60'], 'The time must be hours and minutes'],
    'G12 shape'                => [['aspect' => 'sideways'], 'Choose a shape from the list.'],
    'G13 colour 8'             => [['colorIndex' => 8], 'Choose one of the eight colours.'],
    'G14 javascript link'      => [['link' => 'javascript:alert(1)'], 'The link must be a web address starting with https://.'],
    'G15 link too long'        => [['link' => 'https://example.org/' . str_repeat('a', 1020)], 'The link is too long: at most 1024 characters.'],
    'G16 data: picture'        => [['image' => 'data:image/png;base64,AAAA'], 'data: URIs are not accepted'],
    'G17 picture too long'     => [['image' => 'https://example.org/' . str_repeat('a', 1020)], 'The picture or video address is too long'],
];
foreach ($bad as $label => [$fields, $words]) {
    $r = $save(['poster' => array_merge(['title' => 'Checked ' . $tag], $fields)]);
    check("{$label} is 422, says so, and writes nothing", [$r['status'], str_contains((string) ($r['json']['message'] ?? ''), $words), $everyRow()], [422, true, $before]);
}
$ok = $save(['poster' => ['title' => str_repeat('b', 255), 'kicker' => str_repeat('c', 120), 'location' => str_repeat('d', 255), 'date' => '2027-02-28', 'time' => '23:59', 'aspect' => '1.7778', 'colorIndex' => 7]]);
check('G18 the same fields AT their limits are accepted (and a Canva ratio)', $ok['status'], 200);
$lk = $save(['poster' => ['title' => 'Bare host ' . $tag, 'link' => 'www.x.example/a']]);
check('G19 a bare host is stored as https://', $lk['json']['data']['poster']['link'] ?? null, 'https://www.x.example/a');
$wk = $save(['poster' => ['title' => 'Weekly ' . $tag, 'schedule' => 'weekly', 'weekday' => 0, 'date' => '2027-01-01']]);
check('G20 a weekly notice keeps its day and no date', [$wk['json']['data']['poster']['weekday'] ?? null, $wk['json']['data']['poster']['date'] ?? null], [0, '']);

echo "H. The overlay tick is stored\n";
$ov = $save(['poster' => ['title' => 'Overlay ' . $tag, 'overlay' => true, 'image' => 'https://example.org/p.jpg']]);
$ovP = $ov['json']['data']['poster'] ?? [];
check('H1 the answer says it is on', $ovP['overlay'] ?? null, true);
check('H2 and the column holds it', $rows()['Overlay ' . $tag][3], 1);
$ovOff = $save(['poster' => ['id' => $ovP['id'] ?? '', 'revision' => 1, 'title' => 'Overlay ' . $tag, 'overlay' => false, 'image' => 'https://example.org/p.jpg']]);
check('H3 and it can be switched off again', [$ovOff['json']['data']['poster']['overlay'] ?? null, $rows()['Overlay ' . $tag][3]], [false, 0]);

echo "I. Another organisation's notice\n";
$db->query("INSERT INTO `tblSites` (`siteName`, `siteKey`, `timezone`, `isActive`) VALUES ('Other {$tag}', 'other{$tag}', 'UTC', 1)");
$otherSite = (int) $db->insert_id;
$db->query("INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`) VALUES ({$otherSite}, 'Theirs {$tag}')");
$theirs = 'p' . (int) $db->insert_id;
$before = $everyRow();
$x1 = $save(['poster' => ['id' => $theirs, 'revision' => 1, 'title' => 'Defaced']]);
$x2 = $save(['remove' => $theirs, 'revision' => 1]);
check('I1 a change to it is 404', [$x1['status'], $x1['json']['message'] ?? null], [404, 'That notice is not on this board.']);
check('I2 a removal of it is 404', [$x2['status'], $x2['json']['message'] ?? null], [404, 'That notice is not on this board.']);
check('I3 and it is untouched', $everyRow(), $before);

echo "J. An API key with noticeboard:write, and the v1 address\n";
$plain = 'wbms_' . bin2hex(random_bytes(16));
$hashK = hash('sha256', $plain);
$pre   = substr($plain, 0, 9);
$ks = $db->prepare("INSERT INTO `tblApiKeys` (`siteID`, `name`, `keyHash`, `keyPrefix`, `scopes`) VALUES (?, 'selftest', ?, ?, 'noticeboard:write')");
$ks->bind_param('iss', $siteId, $hashK, $pre);
$ks->execute();
$ks->close();
$bearer = ['Content-Type: application/json', 'Authorization: Bearer ' . $plain];
$k1 = $send('/api/noticeboard/save', '', ['poster' => ['title' => 'From a key ' . $tag]], $bearer);
check('J1 a key adds a notice', [$k1['status'], isset($k1['json']['data']['poster']['id'])], [200, true]);
$k2 = $send('/api/v1/noticeboard', '', ['remove' => $k1['json']['data']['poster']['id'] ?? '', 'revision' => 1], $bearer);
check('J2 and removes it through the v1 address', [$k2['status'], array_key_exists('From a key ' . $tag, $rows())], [200, false]);
$k3 = $send('/api/v1/noticeboard', '', ['posters' => []], $bearer);
check('J3 a key cannot use the whole-board shape either', $k3['status'], 422);

echo "K. Pictures: a removed notice's file is kept for 30 days, an unclaimed one for a day\n";
$dir = $child . $sep . 'web' . $sep . '_uploads' . $sep . 'noticeboard';
@mkdir($dir, 0755, true);
$mk = static function (string $name, ?int $posterId, string $createdExpr) use ($db, $siteId, $dir, $sep, $tag): string {
    // Unique per run, so a second run against the same database does not clash.
    $stored = md5($name . $tag) . '.png';
    file_put_contents($dir . $sep . $stored, 'x');
    $p = $posterId === null ? 'NULL' : (string) $posterId;
    $db->query("INSERT INTO `tblNoticeboardUploads` (`siteID`, `posterID`, `storedName`, `mimeType`, `createdAt`) VALUES ({$siteId}, {$p}, '{$stored}', 'image/png', {$createdExpr})");
    return $stored;
};
$gonePoster = static function (string $title, string $deletedExpr) use ($db, $siteId): int {
    $db->query("INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`, `isDeleted`, `deletedAt`) VALUES ({$siteId}, '{$title}', 1, {$deletedExpr})");
    return (int) $db->insert_id;
};
$f29   = $mk('a29', $gonePoster('gone29 ' . $tag, 'UTC_TIMESTAMP() - INTERVAL 29 DAY'), 'NOW() - INTERVAL 90 DAY');
$f31   = $mk('a31', $gonePoster('gone31 ' . $tag, 'UTC_TIMESTAMP() - INTERVAL 31 DAY'), 'NOW() - INTERVAL 90 DAY');
$fOld  = $mk('aold', $gonePoster('goneold ' . $tag, 'NULL'), 'NOW() - INTERVAL 900 DAY');
$fNew  = $mk('a23h', null, 'NOW() - INTERVAL 23 HOUR');
$fDay  = $mk('a25h', null, 'NOW() - INTERVAL 25 HOUR');
$trig  = $save(['poster' => ['title' => 'Triggers the clean-up ' . $tag]]);
check('K0 a save runs (premise)', $trig['status'], 200);
check('K1 removed 29 days ago: the file is kept', is_file($dir . $sep . $f29), true);
check('K2 removed 31 days ago: the file is gone', is_file($dir . $sep . $f31), false);
check('K3 removed before anybody recorded when: the file is kept', is_file($dir . $sep . $fOld), true);
check('K4 unclaimed for 23 hours: the file is kept', is_file($dir . $sep . $fNew), true);
check('K5 unclaimed for 25 hours: the file is gone', is_file($dir . $sep . $fDay), false);

echo "L. Boards (#1257): the board number is carried through\n";
$bdef = (int) ($db->query("SELECT `boardID` FROM `tblNoticeboards` WHERE `siteID` = {$siteId} AND `isDefault` = 1")->fetch_assoc()['boardID'] ?? 0);
$db->query("INSERT INTO `tblNoticeboards` (`siteID`, `name`) VALUES ({$siteId}, 'Youth {$tag}')");
$byouth = (int) $db->insert_id;
$lp = $save(['board' => (string) $byouth, 'poster' => ['title' => 'Youth notice ' . $tag]]);
check('L1 a save naming a board is accepted', $lp['status'], 200);
check('L2 the notice is stored on that board', (int) ($db->query("SELECT `boardID` FROM `tblNoticeboardPosters` WHERE `siteID` = {$siteId} AND `title` = 'Youth notice {$tag}'")->fetch_assoc()['boardID'] ?? -1), $byouth);
$ld = $save(['poster' => ['title' => 'Default notice ' . $tag]]);
check('L3 a save naming no board is stored on the default board', (int) ($db->query("SELECT `boardID` FROM `tblNoticeboardPosters` WHERE `siteID` = {$siteId} AND `title` = 'Default notice {$tag}'")->fetch_assoc()['boardID'] ?? -1), $bdef);
$ly = json_decode($http('GET', '/api/noticeboard/list?board=' . $byouth)['body'], true);
check('L4 the list for that board holds only its own notice', array_column($ly['data'] ?? [], 'title'), ['Youth notice ' . $tag]);
$lall = json_decode($http('GET', '/api/noticeboard/list')['body'], true);
check('L5 the list with no board is the default board and does not show the youth notice', in_array('Youth notice ' . $tag, array_column($lall['data'] ?? [], 'title'), true), false);
check('L6 a board that does not exist is 404 on the list', $http('GET', '/api/noticeboard/list?board=999999999')['status'], 404);
check('L7 and 404 on a save', $save(['board' => '999999999', 'poster' => ['title' => 'Nowhere ' . $tag]])['status'], 404);
$lyid = (string) ($lp['json']['data']['poster']['id'] ?? '');
$lyrev = (int) ($lp['json']['data']['poster']['revision'] ?? 0);
$cross = $save(['remove' => $lyid, 'revision' => $lyrev]);
check('L8 removing the youth notice through the DEFAULT board finds nothing (board isolation)', $cross['status'], 404);
$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` = {$siteId}");
$db->query("DELETE FROM `tblNoticeboardPosters` WHERE `boardID` = {$byouth}");
$db->query("DELETE FROM `tblNoticeboards` WHERE `boardID` = {$byouth}");

echo "M. Link length after the https upgrade, picture description, details and the save's notes (#1257 B1)\n";
$pad = static fn (string $head, int $total): string => $head . str_repeat('a', $total - strlen($head));
// 1023 characters as typed with http:// are 1024 once upgraded: they fit the column, and the manager is told.
$m1 = $save(['poster' => ['title' => 'Long link ' . $tag, 'link' => $pad('http://example.org/', 1023)]]);
check('M1 an http:// link that is 1024 long once upgraded is stored', [$m1['status'], strlen((string) ($m1['json']['data']['poster']['link'] ?? ''))], [200, 1024]);
check('M2 the answer names the change in plain words, as a list', [count($m1['json']['data']['notes'] ?? []), str_contains((string) ($m1['json']['data']['notes'][0] ?? ''), 'changed to https://')], [1, true]);
$before = $everyRow();
// 1024 typed with http:// become 1025: refused with the reason (never a database error), nothing written.
$m3 = $save(['poster' => ['title' => 'Too long link ' . $tag, 'link' => $pad('http://example.org/', 1024)]]);
check('M3 an http:// link that is 1025 long once upgraded is refused with 422 and the reason', [$m3['status'], $m3['json']['message'] ?? null], [422, 'The link is too long: at most 1024 characters.']);
check('M4 and nothing was written', $everyRow(), $before);
$m5 = $save(['poster' => ['title' => 'Plain ' . $tag, 'link' => 'https://example.org/ok']]);
check('M5 a link needing no change comes back with an empty list of notes', [$m5['status'], $m5['json']['data']['notes'] ?? null], [200, []]);

$mid  = (string) ($m5['json']['data']['poster']['id'] ?? '');
$text = "Line one <b>bold</b> & \"quoted\"\nLine two";
$m6 = $save(['poster' => ['id' => $mid, 'revision' => 1, 'title' => 'Plain ' . $tag, 'altText' => 'Two children <i>planting</i> bulbs', 'details' => $text]]);
$mp = $m6['json']['data']['poster'] ?? [];
check('M6 the description and details are stored and handed back exactly as typed (text, never HTML)', [$m6['status'], $mp['altText'] ?? null, $mp['details'] ?? null], [200, 'Two children <i>planting</i> bulbs', $text]);
$stored = $db->query('SELECT `altText`, `details` FROM `tblNoticeboardPosters` WHERE `posterID` = ' . (int) substr($mid, 1))->fetch_assoc();
check('M7 the same two values are in the database', [$stored['altText'], $stored['details']], ['Two children <i>planting</i> bulbs', $text]);
$ml = json_decode($http('GET', '/api/noticeboard/list')['body'], true);
$listedOne = array_values(array_filter($ml['data'] ?? [], static fn (array $o): bool => ($o['id'] ?? '') === $mid))[0] ?? [];
check('M8 the list carries them too', [$listedOne['altText'] ?? null, $listedOne['details'] ?? null], ['Two children <i>planting</i> bulbs', $text]);
$m9 = $save(['poster' => ['id' => $mid, 'revision' => 2, 'title' => 'Plain renamed ' . $tag]]);
check('M9 a save from a form that does not send them leaves them alone', [$m9['json']['data']['poster']['altText'] ?? null, $m9['json']['data']['poster']['details'] ?? null], ['Two children <i>planting</i> bulbs', $text]);
$before = $everyRow();
$m10 = $save(['poster' => ['id' => $mid, 'revision' => 3, 'title' => 'x', 'altText' => str_repeat('a', 256)]]);
check('M10 a description of 256 characters is refused with 422 and nothing written', [$m10['status'], $everyRow()], [422, $before]);
$m11 = $save(['poster' => ['id' => $mid, 'revision' => 3, 'title' => 'x', 'details' => str_repeat('a', 2001)]]);
check('M11 details of 2001 characters are refused with 422 and nothing written', [$m11['status'], $everyRow()], [422, $before]);
$m12 = $save(['poster' => ['id' => $mid, 'revision' => 3, 'title' => 'Plain renamed ' . $tag, 'altText' => str_repeat('é', 255), 'details' => str_repeat('d', 2000)]]);
check('M12 the longest allowed values are stored (255 and 2000 characters)', [$m12['status'], mb_strlen((string) ($m12['json']['data']['poster']['altText'] ?? '')), mb_strlen((string) ($m12['json']['data']['poster']['details'] ?? ''))], [200, 255, 2000]);
$m13 = $save(['poster' => ['id' => $mid, 'revision' => 4, 'title' => 'Plain renamed ' . $tag, 'altText' => '', 'details' => '']]);
$empty = $db->query('SELECT `altText`, `details` IS NULL AS `n` FROM `tblNoticeboardPosters` WHERE `posterID` = ' . (int) substr($mid, 1))->fetch_assoc();
check('M13 empty values clear them (the details to none)', [$m13['status'], $empty['altText'], (int) $empty['n']], [200, '', 1]);
$m14 = $save(['poster' => ['title' => 'Fresh with words ' . $tag, 'altText' => 'A hall', 'details' => 'Bring a dish']]);
check('M14 a NEW notice can carry them too', [$m14['status'], $m14['json']['data']['poster']['altText'] ?? null, $m14['json']['data']['poster']['details'] ?? null], [200, 'A hall', 'Bring a dish']);
$m15 = $save(['poster' => ['title' => 'Bad text ' . $tag, 'altText' => ['a']]]);
check('M15 a description that is not text is refused with 422', $m15['status'], 422);

echo "N. Drafts and the activity record (#1257 B2)\n";
$db->query("UPDATE `tblApiKeys` SET `scopes` = 'noticeboard:write,noticeboard:read' WHERE `keyPrefix` = '{$pre}'");
$logCount = static function (string $type) use ($db, $siteId): int {
    return (int) ($db->query("SELECT COUNT(*) AS c FROM `tblActivityLogs` WHERE `siteID` = {$siteId} AND `activityType` = '" . $db->real_escape_string($type) . "'")->fetch_assoc()['c'] ?? 0);
};
$n0 = ['add' => $logCount('NoticeboardNoticeAdded'), 'chg' => $logCount('NoticeboardNoticeChanged'), 'rem' => $logCount('NoticeboardNoticeRemoved'), 'drf' => $logCount('NoticeboardNoticeDrafted')];
$n1 = $save(['poster' => ['title' => 'Secret draft ' . $tag, 'details' => 'PRIVATE-DETAILS-' . $tag, 'location' => 'PRIVATE-PLACE-' . $tag, 'link' => 'https://example.org/private-' . $tag, 'draft' => true]]);
$nid = (string) ($n1['json']['data']['poster']['id'] ?? '');
check('N1 a notice saved as a draft is stored as one and the answer says so', [$n1['status'], $n1['json']['data']['poster']['draft'] ?? null], [200, true]);
check('N2 the column says draft', (int) ($db->query('SELECT `isDraft` FROM `tblNoticeboardPosters` WHERE `posterID` = ' . (int) substr($nid, 1))->fetch_assoc()['isDraft'] ?? -1), 1);
$mine = json_decode($http('GET', '/api/noticeboard/list')['body'], true);
check('N3 the manager sees the draft, marked', array_values(array_filter($mine['data'] ?? [], static fn (array $o): bool => ($o['id'] ?? '') === $nid))[0]['draft'] ?? null, true);
$asReader = json_decode($http('GET', '/api/noticeboard/list', [], ['Authorization: Bearer ' . $plain], false)['body'], true);
check('N4 a reader (an API key, not a signed-in manager) is never shown the draft', in_array($nid, array_column($asReader['data'] ?? [], 'id'), true), false);
check('N4b premise: that reader request really worked and saw the other notices', is_array($asReader['data'] ?? null), true);
$n5 = $save(['poster' => ['id' => $nid, 'revision' => (int) $n1['json']['data']['poster']['revision'], 'title' => 'Secret draft ' . $tag, 'draft' => false]]);
$asReader = json_decode($http('GET', '/api/noticeboard/list', [], ['Authorization: Bearer ' . $plain], false)['body'], true);
check('N5 publishing the draft makes it visible to a reader', [$n5['status'], in_array($nid, array_column($asReader['data'] ?? [], 'id'), true)], [200, true]);
$n6 = $save(['poster' => ['id' => $nid, 'revision' => (int) $n5['json']['data']['poster']['revision'], 'title' => 'Secret draft ' . $tag]]);
check('N6 a save that does not mention draft leaves it as it was (published)', $n6['json']['data']['poster']['draft'] ?? null, false);
$n7 = $save(['poster' => ['id' => $nid, 'revision' => (int) $n6['json']['data']['poster']['revision'], 'title' => 'Secret draft ' . $tag, 'draft' => true]]);
$asReader = json_decode($http('GET', '/api/noticeboard/list', [], ['Authorization: Bearer ' . $plain], false)['body'], true);
check('N7 putting it back to a draft hides it from readers again', [$n7['status'], in_array($nid, array_column($asReader['data'] ?? [], 'id'), true)], [200, false]);
$n8 = $save(['remove' => $nid, 'revision' => (int) $n7['json']['data']['poster']['revision']]);
check('N8 a draft can be removed', $n8['status'], 200);
$n9 = ['add' => $logCount('NoticeboardNoticeAdded'), 'chg' => $logCount('NoticeboardNoticeChanged'), 'rem' => $logCount('NoticeboardNoticeRemoved'), 'drf' => $logCount('NoticeboardNoticeDrafted')];
check('N9 each kind of change left one record: drafted twice (new draft, back to draft), changed once (publish), removed once',
    [$n9['drf'] - $n0['drf'], $n9['chg'] - $n0['chg'], $n9['rem'] - $n0['rem']], [2, 2, 1]);
$logTexts = [];
$lr = $db->query("SELECT `activityDescription` FROM `tblActivityLogs` WHERE `siteID` = {$siteId} AND `activityType` LIKE 'NoticeboardNotice%' ORDER BY `logID` DESC LIMIT 12");
while ($lr !== false && ($lrow = $lr->fetch_assoc()) !== null) { $logTexts[] = (string) $lrow['activityDescription']; }
check('N10 the records carry the notice number and nothing from the details, place or link',
    [$logTexts !== [], preg_grep('/PRIVATE-/', $logTexts) === [], preg_grep('/#' . (int) substr($nid, 1) . '\b/', $logTexts) !== []], [true, true, true]);
$n11 = $save(['poster' => ['title' => 'Notes check ' . $tag, 'link' => 'http://example.org/x', 'draft' => true]]);
check('N11 the answer still carries the plain-words notes next to a draft', [$n11['status'], count($n11['json']['data']['notes'] ?? [])], [200, 1]);
$n12 = $save(['poster' => ['title' => 'Bad draft ' . $tag, 'draft' => 'yes']]);
check('N12 a draft flag that is not true or false is refused', $n12['status'], 422);


echo "O. Put a removed notice back (#1257, B3, item 18)\n";
$oState = static function (string $pid) use ($db): array {
    $r = $db->query('SELECT `isDeleted`, `deletedAt`, `showOnWebsite`, `isDraft`, `revision` FROM `tblNoticeboardPosters` WHERE `posterID` = ' . (int) substr($pid, 1))->fetch_assoc();
    return [(int) $r['isDeleted'], $r['deletedAt'] === null, (int) $r['showOnWebsite'], (int) $r['isDraft'], (int) $r['revision']];
};
$o1 = $save(['poster' => ['title' => 'Undo me ' . $tag]]);
$oid = (string) ($o1['json']['data']['poster']['id'] ?? '');
$db->query('UPDATE `tblNoticeboardPosters` SET `showOnWebsite` = 1 WHERE `posterID` = ' . (int) substr($oid, 1));
$oRev = (int) $db->query('SELECT `revision` FROM `tblNoticeboardPosters` WHERE `posterID` = ' . (int) substr($oid, 1))->fetch_assoc()['revision'];
$o2 = $save(['remove' => $oid, 'revision' => $oRev]);
check('O1 a removal answers with the version it left, for Undo to name', [$o2['status'], $o2['json']['data']['revision'] ?? null], [200, $oRev + 1]);
check('O1b premise: it is removed, off the website, with a removal moment', $oState($oid), [1, false, 0, 0, $oRev + 1]);
$logBefore = $logCount('NoticeboardNoticeRestored');
$o3 = $save(['restore' => $oid, 'revision' => $oRev]);
check('O2 an Undo naming an OLD version is refused (409) and changes nothing', [$o3['status'], $oState($oid)], [409, [1, false, 0, 0, $oRev + 1]]);
$o4 = $save(['restore' => $oid]);
check('O3 an Undo with no version is refused (422)', $o4['status'], 422);
$o5 = $save(['restore' => 'new1234', 'revision' => 1]);
check('O4 an Undo naming something that is not a notice number is refused (422)', $o5['status'], 422);
$o6 = $send('/api/v1/noticeboard', '', ['restore' => $oid, 'revision' => $oRev + 1], ['Content-Type: application/json', 'Authorization: Bearer ' . $plain]);
check('O5 an API key cannot put a notice back (403) and nothing changes', [$o6['status'], $oState($oid)], [403, [1, false, 0, 0, $oRev + 1]]);
// A person who is signed in but manages nothing.
$db->query("UPDATE `tblUsers` SET `isAdmin` = 0, `isRootAdmin` = 0 WHERE `userID` = {$userId}");
$db->query("UPDATE `tblUserSites` SET `isSiteAdmin` = 0, `isSiteRootAdmin` = 0 WHERE `userID` = {$userId}");
$o7 = $save(['restore' => $oid, 'revision' => $oRev + 1]);
check('O6 a signed-in person who manages nothing is refused and nothing changes', [in_array($o7['status'], [403, 404], true), $oState($oid)], [true, [1, false, 0, 0, $oRev + 1]]);
$db->query("UPDATE `tblUsers` SET `isAdmin` = 1, `isRootAdmin` = 1 WHERE `userID` = {$userId}");
$db->query("UPDATE `tblUserSites` SET `isSiteAdmin` = 1, `isSiteRootAdmin` = 1 WHERE `userID` = {$userId}");
// A removed row that somehow still carries the website tick (an old row, a restore from a backup): putting it back must still not put it on the website.
$db->query('UPDATE `tblNoticeboardPosters` SET `showOnWebsite` = 1 WHERE `posterID` = ' . (int) substr($oid, 1));
$token = $freshToken('/noticeboard');
$o8 = $save(['restore' => $oid, 'revision' => $oRev + 1]);
check('O7 the manager\'s Undo puts it back: live, no removal moment, OFF the website, one version on', [$o8['status'], $oState($oid)], [200, [0, true, 0, 0, $oRev + 2]]);
check('O8 the answer carries the notice and says what happened', [$o8['json']['data']['poster']['id'] ?? null, ($o8['json']['data']['restored'] ?? null)], [$oid, $oid]);
check('O9 it left one activity record', $logCount('NoticeboardNoticeRestored') - $logBefore, 1);
$o9 = $save(['restore' => $oid, 'revision' => $oRev + 2]);
check('O10 putting back a notice that is already back is refused', [$o9['status'], $oState($oid)], [409, [0, true, 0, 0, $oRev + 2]]);
// A draft comes back a draft.
$d1 = $save(['poster' => ['title' => 'Draft undo ' . $tag, 'draft' => true]]);
$did = (string) ($d1['json']['data']['poster']['id'] ?? '');
$d2 = $save(['remove' => $did, 'revision' => 1]);
$d3 = $save(['restore' => $did, 'revision' => 2]);
check('O11 a draft that was removed comes back as a draft', [$d3['status'], $oState($did)], [200, [0, true, 0, 1, 3]]);
// Too old: the 30 days.
$db->query('UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1, `deletedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 31 DAY), `revision` = 9 WHERE `posterID` = ' . (int) substr($did, 1));
$d4 = $save(['restore' => $did, 'revision' => 9]);
check('O12 a notice removed more than 30 days ago is not put back', [$d4['status'], str_contains((string) ($d4['json']['message'] ?? ''), '30 days'), $oState($did)[0]], [409, true, 1]);
// Another organisation's notice.
$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1, `deletedAt` = UTC_TIMESTAMP() WHERE `posterID` = " . (int) substr($theirs, 1));
$before = $everyRow();
$x3 = $save(['restore' => $theirs, 'revision' => 1]);
check('O13 another organisation\'s removed notice cannot be put back (404) and is untouched', [$x3['status'], $everyRow()], [404, $before]);

$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` = {$siteId}");
echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
