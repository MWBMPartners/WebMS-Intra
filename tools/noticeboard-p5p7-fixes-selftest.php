<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-p5p7-fixes-selftest.php
 *
 * Two page checks for the noticeboard door/share package (#1257, P5 to P7),
 * over HTTP against a real database. The world and server are the manage-pages
 * test's own (copied, so a planted fault never touches the repository).
 *
 *   S1  the share page does not say "N notices are on the public website
 *       today" while the organisation's public website is switched off.
 *   S2  the colours form: a picker moved away from the value the page drew
 *       wins over a still-ticked "Keep the usual colour" box; an untouched
 *       picker with the box ticked still keeps the usual colour.
 *
 * Usage: SELFTEST_DB_NAME=selftest_nbfix php tools/noticeboard-p5p7-fixes-selftest.php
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
$child = sys_get_temp_dir() . $sep . 'nb-p5p7fix-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/noticeboard-p5p7-fixes-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/noticeboard-p5p7-fixes-selftest.php for ONE run. Test only.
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

$port     = 9400 + random_int(0, 30);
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

// ── The world: two boards in this organisation, one in another, four kinds of person ─
$siteId = (int) ($db->query('SELECT MIN(siteID) AS s FROM tblSites')->fetch_assoc()['s'] ?? 0);
if ($siteId <= 0) {
    refuse('the database has no organisation');
}
$tag = 'nm' . bin2hex(random_bytes(4));
$q = static function (string $sql) use ($db): void {
    $db->query($sql);
};
$scalar = static function (string $sql) use ($db) {
    $r = $db->query($sql)->fetch_row();
    return $r === null ? null : $r[0];
};

/** One person: an account, a membership, a local sign-in. */
$people = [];
$makePerson = static function (string $label, bool $admin) use ($db, $siteId, $tag, &$people): array {
    $email = $label . $tag . '@selftest.invalid';
    $name  = 'NM ' . $label . ' ' . $tag;
    $adm   = $admin ? 1 : 0;
    $st = $db->prepare('INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES (?, ?, 1, ?, ?, NOW())');
    $st->bind_param('ssii', $name, $email, $adm, $adm);
    $st->execute();
    $id = (int) $db->insert_id;
    $st->close();
    $db->query("INSERT IGNORE INTO tblUserSites (siteID, userID, isSiteAdmin, isSiteRootAdmin, isActive) VALUES ({$siteId}, {$id}, {$adm}, {$adm}, 1)");
    $pw   = 'Nm' . bin2hex(random_bytes(8)) . '!9x';
    $user = 'selftest-' . $label . '-' . $tag;
    $hash = password_hash($pw, PASSWORD_DEFAULT);
    $acc  = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
    $acc->bind_param('iss', $id, $user, $hash);
    $acc->execute();
    $acc->close();
    return $people[$label] = ['id' => $id, 'user' => $user, 'pw' => $pw, 'name' => $name];
};
$admin = $makePerson('admin', true);
$mgrA  = $makePerson('mgra', false);
$mgrB  = $makePerson('mgrb', false);
$plain = $makePerson('plain', false);

// The default board is A (made on first use); B is a second board of this organisation.
$q("DELETE FROM tblNoticeboardPosters WHERE siteID = {$siteId}");
$db->query("INSERT IGNORE INTO tblNoticeboards (siteID, name, kind, isDefault, audience, onPublicDoor) SELECT {$siteId}, 'Noticeboard', 'board', 1, 'members', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM tblNoticeboards WHERE siteID = {$siteId} AND isDefault = 1)");
$boardA = (int) $scalar("SELECT boardID FROM tblNoticeboards WHERE siteID = {$siteId} AND isDefault = 1");
$q("INSERT INTO tblNoticeboards (siteID, name, kind, isDefault, audience, onPublicDoor) VALUES ({$siteId}, 'Board B {$tag}', 'board', 0, 'members', 0)");
$boardB = (int) $db->insert_id;
foreach ([$boardA, $boardB] as $bid) {
    foreach (['Music', 'Community', 'Other'] as $i => $c) {
        $q("INSERT IGNORE INTO tblNoticeboardCategories (boardID, siteID, name, sortOrder) VALUES ({$bid}, {$siteId}, '{$c}', " . ($i + 1) . ')');
    }
}
$q("INSERT INTO tblNoticeboardManagers (boardID, siteID, userID, grantedAtUtc) VALUES ({$boardA}, {$siteId}, {$mgrA['id']}, UTC_TIMESTAMP())");
$q("INSERT INTO tblNoticeboardManagers (boardID, siteID, userID, grantedAtUtc) VALUES ({$boardB}, {$siteId}, {$mgrB['id']}, UTC_TIMESTAMP())");
// Another organisation with a board of its own: its number must read as "not here".
$q("INSERT INTO tblSites (siteName, siteKey) VALUES ('NM other {$tag}', 'nm-other-{$tag}')");
$otherSite = (int) $db->insert_id;
$q("INSERT INTO tblNoticeboards (siteID, name, kind, isDefault, audience, onPublicDoor) VALUES ({$otherSite}, 'Other org board', 'board', 1, 'members', 0)");
$boardX = (int) $db->insert_id;

$signInAs = static function (array $who) use ($http, $tokenOn, $jar): void {
    @unlink($jar);
    $page  = $http('GET', '/login');
    $token = $tokenOn($page['body']);
    if ($token === '') {
        refuse('the sign-in page carried no form token');
    }
    $in = $http('POST', '/login', ['csrf_token' => $token, 'username' => $who['user'], 'password' => $who['pw']]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse('signing ' . $who['user'] . ' in did not redirect (status ' . $in['status'] . ')');
    }
};
$fresh = static function (string $page = '/') use ($http, $tokenOn): string {
    $t = $tokenOn($http('GET', $page)['body']);
    if ($t === '') {
        refuse("no form token on {$page}");
    }
    return $t;
};
/** POST with a fresh token; returns the answer and, when it redirected, the page it redirected to. */
$post = static function (string $path, array $fields, bool $withToken = true, string $tokenPage = '/') use ($http, $fresh): array {
    if ($withToken === true) {
        $fields['csrf_token'] = $fresh($tokenPage);
    }
    $r = $http('POST', $path, $fields);
    $r['after'] = ($r['status'] >= 300 && $r['status'] < 400 && $r['location'] !== '')
        ? $http('GET', (string) parse_url($r['location'], PHP_URL_PATH) . (str_contains($r['location'], '?') ? '?' . parse_url($r['location'], PHP_URL_QUERY) : ''))['body']
        : '';
    return $r;
};
$M = '/noticeboard/manage';
$status = static fn (string $path) => $http('GET', $path)['status'];

/** A notice row straight into the database. */
$put = static function (array $f) use ($db, $siteId, $tag): int {
    $f += ['title' => 'N', 'board' => null, 'category' => 'Community', 'scheduleType' => 'once', 'eventDate' => null, 'eventTime' => null, 'scheduleRule' => null,
           'isPinned' => 0, 'sortOrder' => 0, 'showOnWebsite' => 0, 'revision' => 1];
    $st = $db->prepare('INSERT INTO `tblNoticeboardPosters` (`siteID`, `boardID`, `title`, `category`, `scheduleType`, `eventDate`, `eventTime`, `scheduleRule`, `isPinned`, `sortOrder`, `showOnWebsite`, `revision`) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $t = $f['title'] . ' ' . $tag;
    $st->bind_param('iissssssiiii', $siteId, $f['board'], $t, $f['category'], $f['scheduleType'], $f['eventDate'], $f['eventTime'], $f['scheduleRule'], $f['isPinned'], $f['sortOrder'], $f['showOnWebsite'], $f['revision']);
    $st->execute();
    $id = (int) $db->insert_id;
    $st->close();
    return $id;
};
$row = static function (int $id) use ($db): array {
    return $db->query("SELECT * FROM tblNoticeboardPosters WHERE posterID = {$id}")->fetch_assoc() ?? [];
};
$fingerprint = static function () use ($db): string {
    $rs = $db->query('SELECT * FROM `tblNoticeboardPosters` ORDER BY `posterID`');
    $cs = $db->query('SELECT * FROM `tblNoticeboardCategories` ORDER BY `categoryID`');
    return md5(json_encode([$rs->fetch_all(MYSQLI_ASSOC), $cs->fetch_all(MYSQLI_ASSOC)]));
};
$today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
$ymd   = static fn (int $d): string => $today->modify(($d >= 0 ? '+' : '') . $d . ' days')->format('Y-m-d');

// Notices: two on A (one with NO board number: the default board), two on B.
$a1 = $put(['title' => 'A one', 'board' => null, 'eventDate' => $ymd(10), 'eventTime' => '10:00:00']);
$a2 = $put(['title' => 'A two', 'board' => $boardA, 'eventDate' => $ymd(11), 'eventTime' => '11:00:00', 'category' => 'Music']);
$b1 = $put(['title' => 'B one', 'board' => $boardB, 'eventDate' => $ymd(12), 'eventTime' => '12:00:00']);
$b2 = $put(['title' => 'B two', 'board' => $boardB, 'eventDate' => $ymd(13), 'eventTime' => '13:00:00']);


// ===== S1. The share page and a switched-off public website =====
echo "S. The share page and the colours form\n";
$signInAs($people['admin']);
$sharePage = $http('GET', "{$M}/share?board={$boardA}")['body'];
check('S1 with the public website off the page says so and gives no "on the public website today" count', [str_contains($sharePage, 'data-share-note="door-off"'), str_contains($sharePage, 'data-share-count')], [true, false]);

// ===== S2. The colours form =====
$colourPage = "{$M}/settings?board={$boardA}";
$q("UPDATE tblNoticeboards SET colourWall = NULL, colourHeading = NULL, colourAccent = NULL, colourText = NULL WHERE boardID = {$boardA}");
$drawn = $http('GET', $colourPage)['body'];
preg_match('/name="was\[wall\]" value="(#[0-9a-fA-F]{6})"/', $drawn, $wm);
check('S2a the form carries the value each picker was drawn with', isset($wm[1]), true);
$was = ['wall' => $wm[1] ?? '#000000', 'heading' => '#000000', 'accent' => '#000000', 'text' => '#000000'];
foreach (['heading', 'accent', 'text'] as $k) {
    preg_match('/name="was\[' . $k . '\]" value="(#[0-9a-fA-F]{6})"/', $drawn, $m2);
    $was[$k] = $m2[1] ?? '#000000';
}
$set = static fn (string $accent) => ['board' => $boardA, 'form' => 'colours', 'usual' => ['wall' => '1', 'heading' => '1', 'accent' => '1', 'text' => '1'],
    'was' => $was, 'colour' => ['wall' => $was['wall'], 'heading' => $was['heading'], 'accent' => $accent, 'text' => $was['text']]];
$post($colourPage, $set($was['accent']), true, $colourPage);
check('S2b nothing touched and every box ticked: no colour of its own is stored', $scalar("SELECT colourAccent FROM tblNoticeboards WHERE boardID = {$boardA}"), null);
$moved = strtolower($was['accent']) === '#ffffff' ? '#eeeeee' : '#ffffff';
$rr = $post($colourPage, $set($moved), true, $colourPage);
if (getenv('NBDEBUG')) { preg_match('/<div class="alert[^>]*>(.*?)<\/div>/s', $rr['after'], $mm); echo '   ', trim(strip_tags($mm[1] ?? 'no flash')), "\n"; }
check('S2c a picker moved away from what was drawn wins over its still-ticked box', $scalar("SELECT colourAccent FROM tblNoticeboards WHERE boardID = {$boardA}"), $moved);
$q("UPDATE tblNoticeboards SET colourWall = NULL, colourHeading = NULL, colourAccent = NULL, colourText = NULL WHERE boardID = {$boardA}");

$phpErrors = is_file($phpLog) ? (string) file_get_contents($phpLog) : '';
check('Z no PHP warning, notice or deprecation was logged', preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)/', $phpErrors) === 1 ? substr($phpErrors, 0, 400) : '', '');
$db->query("DELETE FROM tblNoticeboardPosters WHERE siteID = {$siteId}");
$db->query("DELETE FROM tblSites WHERE siteID = {$otherSite}");
echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
