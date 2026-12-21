<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-manage-pages-selftest.php
 *
 * The noticeboard MANAGE section, over HTTP against a real database
 * (#1257, packages P3 and P4): /noticeboard/manage and every page under it.
 *
 * WHAT IT PROVES
 *   A  who may reach each page: an administrator reaches all of them; a person
 *      named a manager of board A reaches A's notices and categories and
 *      nothing else (not board B, not settings, managers, "new" or archive);
 *      a plain member, and a board number from another organisation, get the
 *      same 404; a signed-out visitor is sent to sign in.
 *   B  a post needs the form token; board A's manager cannot change board B's
 *      notice, nor name a B notice on board A's address.
 *   C  pinning, the order of pinned notices, first and last day, the marks,
 *      and the website tick (refused for somebody who may not publish).
 *   D  removing a notice through its confirm page: wrong version refused;
 *      the notice goes off the board and the website, version moved.
 *   E  the notice form: add, change, a stale version refused, a repeat kept.
 *   F  categories: add, duplicate refused, rename rewrites the notices,
 *      archive refused while in use and for the last category.
 *   G  boards: make, archive (the default cannot be), bring back; settings
 *      (audience, roles, at-least-one-role); managers (add, remove, the
 *      "no named managers" notice).
 *   H  RIGHTS ARE ASKED AGAIN UNDER THE LOCK (#647): a manager is removed
 *      while their press waits on the board's lock; the press is refused.
 *
 * WHAT IT CANNOT DO: it does not run the board's JavaScript (see
 * tools/noticeboard-board-browser-selftest.mjs), and one web worker cannot
 * show two simultaneous presses; section H holds the lock from the database
 * side instead, which shows the order that matters.
 *
 * Usage: SELFTEST_DB_NAME=selftest_nbmanage SELFTEST_DB_USER=... SELFTEST_DB_PASS=... \
 *        php tools/noticeboard-manage-pages-selftest.php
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
$child = sys_get_temp_dir() . $sep . 'nb-manage-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/noticeboard-manage-pages-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/noticeboard-manage-pages-selftest.php for ONE run. Test only.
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

// ===== A. Who may reach each page =====
echo "A. Who may reach each page\n";
$addresses = [
    'index'      => $M,
    'board A'    => "{$M}/board?board={$boardA}",
    'notice A'   => "{$M}/notice?board={$boardA}",
    'categories' => "{$M}/categories?board={$boardA}",
    'remove A'   => "{$M}/remove?board={$boardA}&notice={$a1}",
    'board B'    => "{$M}/board?board={$boardB}",
    'notice B'   => "{$M}/notice?board={$boardB}",
    'cats B'     => "{$M}/categories?board={$boardB}",
    'new'        => "{$M}/new",
    'settings A' => "{$M}/settings?board={$boardA}",
    'managers A' => "{$M}/managers?board={$boardA}",
    'archive B'  => "{$M}/archive?board={$boardB}",
    'other org'  => "{$M}/board?board={$boardX}",
    'no such'    => "{$M}/board?board=999999",
    'not number' => "{$M}/board?board=1%27",
];
$expect = [
    'admin' => ['index' => 200, 'board A' => 200, 'notice A' => 200, 'categories' => 200, 'remove A' => 200, 'board B' => 200, 'notice B' => 200, 'cats B' => 200, 'new' => 200,
                'settings A' => 200, 'managers A' => 200, 'archive B' => 200, 'other org' => 404, 'no such' => 404, 'not number' => 404],
    'mgra'  => ['index' => 200, 'board A' => 200, 'notice A' => 200, 'categories' => 200, 'remove A' => 200, 'board B' => 404, 'notice B' => 404, 'cats B' => 404, 'new' => 404,
                'settings A' => 404, 'managers A' => 404, 'archive B' => 404, 'other org' => 404, 'no such' => 404, 'not number' => 404],
    'plain' => array_fill_keys(array_keys($addresses), 404),
];
foreach ($expect as $who => $wants) {
    $signInAs($people[$who]);
    $got = [];
    foreach ($addresses as $k => $path) {
        $got[$k] = $status($path);
    }
    check("A1 {$who}: every address answers as it should", $got, $wants);
}
@unlink($jar);
$anon = $http('GET', "{$M}/board?board={$boardA}", [], [], false);
check('A2 a signed-out visitor is sent to sign in, and sees no notice', [in_array($anon['status'], [302, 303], true), str_contains($anon['body'], 'A one')], [true, false]);
$signInAs($mgrA);
$plainBoard = $http('GET', "{$M}/board?board={$boardA}")['body'];
check('A3 a manager sees the notices of their board, including the one with no board number, and not the other board\'s', [str_contains($plainBoard, 'A one'), str_contains($plainBoard, 'A two'), str_contains($plainBoard, 'B one')], [true, true, false]);
$idx = $http('GET', $M)['body'];
check('A4 a manager\'s index lists only their board and offers no "Make a noticeboard"', [str_contains($idx, 'data-board="' . $boardA . '"'), str_contains($idx, 'data-board="' . $boardB . '"'), str_contains($idx, 'Make a noticeboard')], [true, false, false]);

// ===== B. A post needs its token, and stays on its own board =====
echo "B. Tokens and boards\n";
$before = $fingerprint();
$r = $post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'pin'], false);
check('B1 no form token: nothing changes and the person is told', [$fingerprint() === $before, str_contains($r['after'] ?? '', 'expired') || $r['status'] === 302], [true, true]);
$r = $post("{$M}/act", ['board' => $boardA, 'notice' => $b1, 'do' => 'pin']);
check('B2 board A\'s manager cannot pin B\'s notice by naming it on A\'s address', [(int) $row($b1)['isPinned'], $fingerprint() === $before], [0, true]);
$r = $post("{$M}/act", ['board' => $boardB, 'notice' => $b1, 'do' => 'pin']);
check('B3 board A\'s manager cannot act on board B at all (404, nothing changed)', [$r['status'], (int) $row($b1)['isPinned']], [404, 0]);
$r = $post("{$M}/act", ['board' => $boardX, 'notice' => $a1, 'do' => 'pin']);
check('B4 another organisation\'s board number is the same 404', [$r['status'], (int) $row($a1)['isPinned']], [404, 0]);
$g = $http('GET', "{$M}/act?board={$boardA}");
check('B5 the act address is for posting only: a GET goes back to the index and changes nothing', [$g['status'] >= 300 && $g['status'] < 400, $fingerprint() === $before], [true, true]);

// ===== C. Pin, order, days, marks, website =====
echo "C. Pin, order, days, marks and the website tick\n";
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'pin']);
$post("{$M}/act", ['board' => $boardA, 'notice' => $a2, 'do' => 'pin']);
check('C1 pinning puts a notice last among the pinned ones', [(int) $row($a1)['isPinned'], (int) $row($a2)['isPinned'], (int) $row($a1)['sortOrder'] < (int) $row($a2)['sortOrder']], [1, 1, true]);
$post("{$M}/act", ['board' => $boardA, 'notice' => $a2, 'do' => 'up']);
check('C2 up swaps the two pinned notices', (int) $row($a2)['sortOrder'] < (int) $row($a1)['sortOrder'], true);
$pinsBefore = [$row($a2)['sortOrder'], $row($a1)['sortOrder']];
$post("{$M}/act", ['board' => $boardA, 'notice' => $a2, 'do' => 'up']);
check('C3 the first pinned notice cannot move up (nothing changes)', [$row($a2)['sortOrder'], $row($a1)['sortOrder']], $pinsBefore);
$pg = $http('GET', "{$M}/board?board={$boardA}")['body'];
check('C3b the board page lists the pinned notices first, in their order', strpos($pg, 'A two') < strpos($pg, 'A one'), true);
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'unpin']);
check('C4 unpin', (int) $row($a1)['isPinned'], 0);
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'down']);
check('C5 an unpinned notice cannot be moved (nothing changes)', (int) $row($a1)['isPinned'], 0);
$from = $ymd(3);
$until = $ymd(20);
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'save', 'drawn' => '1', 'showFrom' => $from, 'showUntil' => $until, 'shared' => '1', 'draft' => '1']);
$r1 = $row($a1);
check('C6 "Save these" sets the days and the marks', [$r1['showFrom'], $r1['showUntil'], (int) $r1['sharedOut'], (int) $r1['isDraft'], (int) $r1['isFallback']], [$from, $until, 1, 1, 0]);
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'save', 'drawn' => '1', 'showFrom' => $until, 'showUntil' => $from]);
$r1 = $row($a1);
check('C7 a last day before the first day is refused and the marks are unchanged by it', [$r1['showFrom'], (int) $r1['sharedOut']], [$from, 0]);
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'save', 'drawn' => '1', 'showFrom' => '2027-02-31', 'showUntil' => '']);
check('C8 an impossible date is refused', $row($a1)['showFrom'], $from);
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'save', 'drawn' => '1', 'draft' => '1', 'showFrom' => $from, 'showUntil' => $until]);
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'save', 'showFrom' => '', 'showUntil' => '']);
$r1 = $row($a1);
check('C9 a post that does not say it drew the ticks leaves them alone, and empty days clear the limits', [(int) $r1['isDraft'], $r1['showFrom'], $r1['showUntil']], [1, null, null]);
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'save', 'drawn' => '1', 'showFrom' => '', 'showUntil' => '', 'websiteDrawn' => '1', 'website' => '1']);
check('C10 a manager who may not choose what is on the website cannot tick it (refused, still off)', [(int) $row($a1)['showOnWebsite'], (int) $row($a1)['isDraft']], [0, 0]);
$signInAs($admin);
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'save', 'drawn' => '1', 'showFrom' => '', 'showUntil' => '', 'websiteDrawn' => '1', 'website' => '1']);
check('C11 an administrator ticks it', (int) $row($a1)['showOnWebsite'], 1);
$tick = $http('GET', "{$M}/board?board={$boardA}")['body'];
check('C12 the administrator\'s page draws the website tick', str_contains($tick, 'name="website"'), true);
$signInAs($mgrA);
check('C13 a manager\'s page does not draw it', str_contains($http('GET', "{$M}/board?board={$boardA}")['body'], 'name="website"'), false);

// ---- C14-C18: a stale "Save these" never undoes another manager's change; Up/Down count only the visible pinned group ----
$signInAs($mgrA);
$q("UPDATE tblNoticeboardPosters SET isDraft = 0, showFrom = NULL, showUntil = NULL, sharedOut = 0, isFallback = 0, isPinned = 0 WHERE posterID = {$a1}");
$q("UPDATE tblNoticeboardPosters SET isDraft = 1 WHERE posterID = {$a1}");      // manager B makes it a draft after A's page was drawn
$d1 = $ymd(5);
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'save', 'drawn' => '1', 'wasDrawn' => '1',
    'was' => ['shared' => '0', 'fallback' => '0', 'draft' => '0', 'showFrom' => '', 'showUntil' => ''],
    'showFrom' => '', 'showUntil' => $d1]);
$r1 = $row($a1);
check('C14 a stale page that only changed "Show until" does not publish a draft another manager made, and the day is saved', [(int) $r1['isDraft'], $r1['showUntil']], [1, $d1]);
$q("UPDATE tblNoticeboardPosters SET showFrom = '{$ymd(1)}' WHERE posterID = {$a1}");   // manager B sets the first day
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'save', 'drawn' => '1', 'wasDrawn' => '1', 'draft' => '1',
    'was' => ['shared' => '0', 'fallback' => '0', 'draft' => '1', 'showFrom' => '', 'showUntil' => $d1],
    'showFrom' => '', 'showUntil' => $ymd(9)]);
$r1 = $row($a1);
check('C15 changing only the last day leaves a first day another manager set exactly as stored', [$r1['showFrom'], $r1['showUntil']], [$ymd(1), $ymd(9)]);
$q("UPDATE tblNoticeboardPosters SET showUntil = '{$ymd(12)}' WHERE posterID = {$a1}");   // manager B changes the last day too
$post("{$M}/act", ['board' => $boardA, 'notice' => $a1, 'do' => 'save', 'drawn' => '1', 'wasDrawn' => '1', 'draft' => '1',
    'was' => ['shared' => '0', 'fallback' => '0', 'draft' => '1', 'showFrom' => $ymd(1), 'showUntil' => $ymd(9)],
    'showFrom' => $ymd(1), 'showUntil' => $ymd(15)]);
check('C16 a last day somebody else changed meanwhile is refused, not overwritten', $row($a1)['showUntil'], $ymd(12));
// Another group: a pinned FALLBACK notice is listed elsewhere, so it must not take part in Up/Down.
$q("UPDATE tblNoticeboardPosters SET isDraft = 0, showFrom = NULL, showUntil = NULL, isPinned = 1, isFallback = 1, sortOrder = 1 WHERE posterID = {$a1}");
$q("UPDATE tblNoticeboardPosters SET isPinned = 1, isFallback = 0, sortOrder = 2 WHERE posterID = {$a2}");
$post("{$M}/act", ['board' => $boardA, 'notice' => $a2, 'do' => 'up']);
check('C17 Up on the only visibly pinned notice does not swap with a pinned fallback listed in another group', [(int) $row($a1)['sortOrder'], (int) $row($a2)['sortOrder']], [1, 2]);
$pg = $http('GET', "{$M}/board?board={$boardA}")['body'];
$posA2 = strpos($pg, 'data-notice="' . $a2 . '"');
$formA2 = substr($pg, (int) $posA2, 2200);
check('C18 and its Up and Down buttons are both disabled (it is alone in the Pinned group)', [str_contains($formA2, 'aria-label="Move up" disabled'), str_contains($formA2, 'aria-label="Move down" disabled')], [true, true]);
$q("UPDATE tblNoticeboardPosters SET isPinned = 0, isFallback = 0 WHERE posterID IN ({$a1}, {$a2})");

// ===== D. Remove, after asking =====
echo "D. Remove\n";
$d1 = $put(['title' => 'To go', 'board' => $boardA, 'showOnWebsite' => 1, 'revision' => 4]);
$pgRemove = $http('GET', "{$M}/remove?board={$boardA}&notice={$d1}");
check('D1 the confirm page names the notice and asks', [$pgRemove['status'], str_contains($pgRemove['body'], 'To go'), str_contains($pgRemove['body'], 'Yes, remove it'), str_contains($pgRemove['body'], 'name="revision" value="4"')], [200, true, true, true]);
$post("{$M}/remove", ['board' => $boardA, 'notice' => $d1, 'revision' => '3']);
check('D2 the wrong version is refused and nothing is removed', [(int) $row($d1)['isDeleted'], (int) $row($d1)['revision']], [0, 4]);
$post("{$M}/remove", ['board' => $boardA, 'notice' => $d1, 'revision' => '4'], false);
check('D3 with no form token nothing is removed', (int) $row($d1)['isDeleted'], 0);
$post("{$M}/remove", ['board' => $boardA, 'notice' => $d1, 'revision' => '4']);
$rd = $row($d1);
check('D4 removal soft-deletes, takes it off the website, notes the time and moves the version', [(int) $rd['isDeleted'], (int) $rd['showOnWebsite'], $rd['deletedAt'] !== null, (int) $rd['revision']], [1, 0, true, 5]);
$pgAfter = $http('GET', "{$M}/board?board={$boardA}")['body'];
$liveHalf = explode('data-recently-removed', $pgAfter, 2);
check('D5 a removed notice is not listed among the live notices any more', str_contains($liveHalf[0], 'To go'), false);
check('D5b it is under "Recently removed" with a Put back button (#1257, B3)', [count($liveHalf), str_contains($liveHalf[1] ?? '', 'To go'), str_contains($liveHalf[1] ?? '', 'Put back')], [2, true, true]);
$signInAs($mgrB);
$r = $post("{$M}/remove", ['board' => $boardB, 'notice' => $a2, 'revision' => (string) $row($a2)['revision']]);
check('D6 board B\'s manager cannot remove A\'s notice (named on their own board)', [(int) $row($a2)['isDeleted']], [0]);
$r = $post("{$M}/remove", ['board' => $boardA, 'notice' => $a2, 'revision' => (string) $row($a2)['revision']]);
check('D7 nor by naming A', [$r['status'], (int) $row($a2)['isDeleted']], [404, 0]);
// ↩️ Put back (#1257, B3, item 18)
$r = $post("{$M}/act", ['board' => $boardA, 'notice' => $d1, 'do' => 'restore']);
check('D8 board B\'s manager cannot put back A\'s notice', (int) $row($d1)['isDeleted'], 1);
$signInAs($mgrA);
$post("{$M}/act", ['board' => $boardA, 'notice' => $d1, 'do' => 'restore'], false);
check('D9 with no form token nothing is put back', (int) $row($d1)['isDeleted'], 1);
$post("{$M}/act", ['board' => $boardA, 'notice' => $d1, 'do' => 'restore']);
$rb = $row($d1);
check('D10 the board\'s own manager puts it back: live, no removal moment, NOT on the website, one version on', [(int) $rb['isDeleted'], $rb['deletedAt'] === null, (int) $rb['showOnWebsite'], (int) $rb['revision']], [0, true, 0, 6]);
$gone30 = $put(['title' => 'Too old', 'board' => $boardA, 'revision' => 2]);
$q("UPDATE tblNoticeboardPosters SET isDeleted = 1, deletedAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY) WHERE posterID = {$gone30}");
$post("{$M}/act", ['board' => $boardA, 'notice' => $gone30, 'do' => 'restore']);
check('D11 a notice removed 40 days ago is not put back, and is not offered', [(int) $row($gone30)['isDeleted'], str_contains($http('GET', "{$M}/board?board={$boardA}")['body'], 'Too old')], [1, false]);

// ===== E. The notice form =====
echo "E. The notice form\n";
$signInAs($mgrA);
$form = $http('GET', "{$M}/notice?board={$boardA}&notice={$a2}")['body'];
check('E1 the edit form is filled in', [str_contains($form, 'value="A two ' . $tag . '"'), str_contains($form, 'name="revision" value="' . $row($a2)['revision'] . '"')], [true, true]);
$n = $post("{$M}/notice", ['board' => $boardA, 'notice' => '0', 'revision' => '0', 'title' => 'Fresh ' . $tag, 'category' => 'Music', 'schedule' => 'once', 'date' => $ymd(30), 'weekday' => '6', 'time' => '19:30',
    'location' => 'Hall', 'link' => '', 'media' => '', 'colorIndex' => '2', 'aspect' => '4/5', 'draft' => '1']);
$new = $db->query("SELECT * FROM tblNoticeboardPosters WHERE siteID = {$siteId} AND title = 'Fresh {$tag}'")->fetch_assoc() ?? [];
check('E2 a new notice lands on THIS board with a real board number, as a draft, last in line', [(int) ($new['boardID'] ?? 0), (int) ($new['isDraft'] ?? 0), $new['eventTime'] ?? '', (int) ($new['createdByID'] ?? 0)], [$boardA, 1, '19:30:00', $mgrA['id']]);
$stale = $post("{$M}/notice", ['board' => $boardA, 'notice' => (string) $new['posterID'], 'revision' => '99', 'title' => 'Stale ' . $tag, 'category' => 'Music', 'schedule' => 'once', 'date' => $ymd(30), 'weekday' => '6', 'time' => '19:30', 'colorIndex' => '2', 'aspect' => '4/5']);
check('E3 a stale version is refused: the old words stay', [$row((int) $new['posterID'])['title'], str_contains($stale['body'], 'Someone else changed')], ['Fresh ' . $tag, true]);
$ok = $post("{$M}/notice", ['board' => $boardA, 'notice' => (string) $new['posterID'], 'revision' => (string) $new['revision'], 'title' => 'Changed ' . $tag, 'category' => 'Music', 'schedule' => 'weekly', 'date' => '', 'weekday' => '3', 'time' => '', 'colorIndex' => '2', 'aspect' => '4/5']);
$cn = $row((int) $new['posterID']);
check('E4 a change saves, moves the version, and "weekly" replaces the one-off', [$cn['title'], (int) $cn['revision'], $cn['scheduleType'], (int) $cn['weekday'], (int) $cn['isDraft']], ['Changed ' . $tag, (int) $new['revision'] + 1, 'weekly', 3, 0]);
$bad = $post("{$M}/notice", ['board' => $boardA, 'notice' => '0', 'revision' => '0', 'title' => 'Wrong word ' . $tag, 'category' => 'Underwater', 'schedule' => 'once', 'colorIndex' => '0', 'aspect' => '4/5']);
check('E5 a category the board does not offer is refused (the board\'s own list, not the nine)', [$db->query("SELECT COUNT(*) FROM tblNoticeboardPosters WHERE title = 'Wrong word {$tag}'")->fetch_row()[0], str_contains($bad['body'], 'Choose a category')], ['0', true]);
$rule = json_encode(['v' => 1, 'kind' => 'repeat', 'startDate' => $ymd(-30), 'frequency' => 'weekly', 'interval' => 1, 'weekdays' => [2], 'endType' => 'never', 'skipDates' => []]);
$rich = $put(['title' => 'Rich', 'board' => $boardA, 'scheduleType' => 'rule', 'eventTime' => '09:00:00', 'scheduleRule' => $rule, 'category' => 'Music']);
$post("{$M}/notice", ['board' => $boardA, 'notice' => (string) $rich, 'revision' => '1', 'title' => 'Rich renamed ' . $tag, 'category' => 'Music', 'schedule' => 'keep', 'date' => '', 'weekday' => '1', 'time' => '', 'colorIndex' => '0', 'aspect' => '4/5']);
$rr = $row($rich);
check('E6 editing only the title of a repeating notice keeps its repeat exactly', [$rr['title'], $rr['scheduleType'], $rr['scheduleRule'] === null ? null : json_decode((string) $rr['scheduleRule'], true)['frequency'], $rr['eventTime']], ['Rich renamed ' . $tag, 'rule', 'weekly', '09:00:00']);
$post("{$M}/notice", ['board' => $boardA, 'notice' => (string) $rich, 'revision' => (string) $rr['revision'], 'title' => 'Rich renamed ' . $tag, 'category' => 'Music', 'schedule' => 'once', 'date' => $ymd(40), 'weekday' => '1', 'time' => '', 'colorIndex' => '0', 'aspect' => '4/5']);
$rr = $row($rich);
check('E7 choosing a one-off date replaces the repeat and clears its rule', [$rr['scheduleType'], $rr['scheduleRule']], ['once', null]);
$other = $http('GET', "{$M}/notice?board={$boardA}&notice={$b1}");
check('E8 a notice of another board is "not found" even on board A\'s address', $other['status'], 404);

// ===== F. Categories =====
echo "F. Categories\n";
$catId = static fn (int $board, string $name): int => (int) $db->query("SELECT categoryID FROM tblNoticeboardCategories WHERE boardID = {$board} AND name = '" . $db->real_escape_string($name) . "'")->fetch_row()[0];
$post("{$M}/categories", ['board' => $boardA, 'action' => 'add', 'name' => 'Youth ' . $tag]);
check('F1 add a category', (int) $db->query("SELECT COUNT(*) FROM tblNoticeboardCategories WHERE boardID = {$boardA} AND name = 'Youth {$tag}'")->fetch_row()[0], 1);
$dup = $post("{$M}/categories", ['board' => $boardA, 'action' => 'add', 'name' => 'youth ' . $tag]);
check('F2 the same word in other capitals is refused', [(int) $db->query("SELECT COUNT(*) FROM tblNoticeboardCategories WHERE boardID = {$boardA} AND name LIKE 'youth {$tag}'")->fetch_row()[0], str_contains($dup['after'], 'already has a category')], [1, true]);
$post("{$M}/categories", ['board' => $boardA, 'action' => 'add', 'name' => "bad\nname"]);
check('F3 a name with a line break is refused', (int) $db->query("SELECT COUNT(*) FROM tblNoticeboardCategories WHERE boardID = {$boardA} AND name LIKE 'bad%'")->fetch_row()[0], 0);
$revMusicA = (int) $row($a2)['revision'];
$bMusic = $put(['title' => 'B music', 'board' => $boardB, 'category' => 'Music']);
$post("{$M}/categories", ['board' => $boardA, 'action' => 'archive', 'category' => (string) $catId($boardA, 'Music')]);
check('F4 a category a notice still uses cannot be archived', (int) $db->query("SELECT isArchived FROM tblNoticeboardCategories WHERE categoryID = " . $catId($boardA, 'Music'))->fetch_row()[0], 0);
$post("{$M}/categories", ['board' => $boardA, 'action' => 'rename', 'category' => (string) $catId($boardA, 'Music'), 'name' => 'Sounds ' . $tag]);
$na = $row($a2);
check('F5 renaming rewrites the notices that carry the word (board A\'s), moves their version, and leaves board B\'s "Music" alone',
    [$na['category'], (int) $na['revision'] > $revMusicA, $row($bMusic)['category'], (int) $db->query("SELECT COUNT(*) FROM tblNoticeboardCategories WHERE boardID = {$boardB} AND name = 'Music'")->fetch_row()[0]], ['Sounds ' . $tag, true, 'Music', 1]);
$post("{$M}/categories", ['board' => $boardA, 'action' => 'rename', 'category' => (string) $catId($boardA, 'Community'), 'name' => 'Sounds ' . $tag]);
check('F6 renaming onto an existing name is refused and changes no notice', [(int) $db->query("SELECT COUNT(*) FROM tblNoticeboardCategories WHERE boardID = {$boardA} AND name = 'Community'")->fetch_row()[0]], [1]);
$post("{$M}/categories", ['board' => $boardA, 'action' => 'archive', 'category' => (string) $catId($boardA, 'Youth ' . $tag)]);
check('F7 an unused category can be archived', (int) $db->query("SELECT isArchived FROM tblNoticeboardCategories WHERE boardID = {$boardA} AND name = 'Youth {$tag}'")->fetch_row()[0], 1);
check('F8 an archived category is no longer offered on the notice form', str_contains($http('GET', "{$M}/notice?board={$boardA}")['body'], 'value="Youth ' . $tag . '"'), false);
$post("{$M}/categories", ['board' => $boardA, 'action' => 'restore', 'category' => (string) $catId($boardA, 'Youth ' . $tag)]);
check('F9 it can be brought back', (int) $db->query("SELECT isArchived FROM tblNoticeboardCategories WHERE boardID = {$boardA} AND name = 'Youth {$tag}'")->fetch_row()[0], 0);
$x = $post("{$M}/categories", ['board' => $boardB, 'action' => 'rename', 'category' => (string) $catId($boardB, 'Music'), 'name' => 'Hijack']);
check('F10 board A\'s manager cannot rename board B\'s category', [$x['status'], (int) $db->query("SELECT COUNT(*) FROM tblNoticeboardCategories WHERE name = 'Hijack'")->fetch_row()[0]], [404, 0]);
// Only one category left unarchived on a scratch board: the last one cannot go.
$signInAs($admin);
$q("INSERT INTO tblNoticeboards (siteID, name, kind, isDefault, audience, onPublicDoor) VALUES ({$siteId}, 'Scratch {$tag}', 'board', 0, 'members', 0)");
$boardS = (int) $db->insert_id;
$q("INSERT INTO tblNoticeboardCategories (boardID, siteID, name, sortOrder) VALUES ({$boardS}, {$siteId}, 'Only', 1)");
$post("{$M}/categories", ['board' => $boardS, 'action' => 'archive', 'category' => (string) $catId($boardS, 'Only')]);
check('F11 the last category of a board cannot be archived', (int) $db->query("SELECT isArchived FROM tblNoticeboardCategories WHERE boardID = {$boardS}")->fetch_row()[0], 0);

// ===== G. Boards, settings and managers =====
echo "G. Boards, settings and managers\n";
$post("{$M}/new", ['name' => 'Youth ' . $tag, 'audience' => 'members']);
$youth = (int) $scalar("SELECT boardID FROM tblNoticeboards WHERE siteID = {$siteId} AND name = 'Youth {$tag}'");
check('G1 an administrator makes a board, with the usual categories and no managers', [$youth > 0, (int) $scalar("SELECT COUNT(*) FROM tblNoticeboardCategories WHERE boardID = {$youth}"), (int) $scalar("SELECT COUNT(*) FROM tblNoticeboardManagers WHERE boardID = {$youth}")], [true, 9, 0]);
$post("{$M}/new", ['name' => 'YOUTH ' . $tag, 'audience' => 'members']);
check('G2 a second board with the same name (any capitals) is refused', (int) $scalar("SELECT COUNT(*) FROM tblNoticeboards WHERE siteID = {$siteId} AND LOWER(name) = 'youth {$tag}'"), 1);
$post("{$M}/new", ['name' => '   ', 'audience' => 'members']);
check('G3 an empty name is refused', (int) $scalar("SELECT COUNT(*) FROM tblNoticeboards WHERE siteID = {$siteId} AND name = ''"), 0);
$post("{$M}/archive", ['board' => $boardA, 'action' => 'archive']);
check('G4 the default board cannot be archived', (int) $scalar("SELECT isArchived FROM tblNoticeboards WHERE boardID = {$boardA}"), 0);
$conf = $http('GET', "{$M}/archive?board={$youth}");
check('G5 archiving asks first on its own page', [$conf['status'], str_contains($conf['body'], 'Yes, archive it')], [200, true]);
$post("{$M}/archive", ['board' => $youth, 'action' => 'archive']);
check('G6 archive hides the board from the board page (404) and keeps it', [(int) $scalar("SELECT isArchived FROM tblNoticeboards WHERE boardID = {$youth}"), $status("/noticeboard?board={$youth}")], [1, 404]);
$list = $http('GET', $M)['body'];
check('G7 the archived board is offered back in the index', str_contains($list, 'data-manage-archived'), true);
$post("{$M}/archive", ['board' => $youth, 'action' => 'restore']);
check('G8 it can be brought back', [(int) $scalar("SELECT isArchived FROM tblNoticeboards WHERE boardID = {$youth}"), $status("/noticeboard?board={$youth}")], [0, 200]);
// Settings
$post("{$M}/settings", ['board' => $youth, 'name' => 'Youth renamed ' . $tag, 'audience' => 'managers']);
check('G9 settings: name and audience change', [(string) $scalar("SELECT name FROM tblNoticeboards WHERE boardID = {$youth}"), (string) $scalar("SELECT audience FROM tblNoticeboards WHERE boardID = {$youth}")], ['Youth renamed ' . $tag, 'managers']);
$post("{$M}/settings", ['board' => $youth, 'name' => 'Youth renamed ' . $tag, 'audience' => 'roles']);
check('G10 "chosen roles" with no role chosen is refused (the audience stays)', (string) $scalar("SELECT audience FROM tblNoticeboards WHERE boardID = {$youth}"), 'managers');
$roleKey = (string) $scalar("SELECT roleKey FROM tblRoles WHERE siteID = {$siteId} ORDER BY roleID LIMIT 1");
$post("{$M}/settings", ['board' => $youth, 'name' => 'Youth renamed ' . $tag, 'audience' => 'roles', 'roles' => [$roleKey, 'not-a-role']]);
check('G11 chosen roles are stored, and a key that is not a role of this organisation is dropped', [(string) $scalar("SELECT audience FROM tblNoticeboards WHERE boardID = {$youth}"), (int) $scalar("SELECT COUNT(*) FROM tblNoticeboardAudienceRoles WHERE boardID = {$youth}"), (string) $scalar("SELECT roleKey FROM tblNoticeboardAudienceRoles WHERE boardID = {$youth}")], ['roles', 1, $roleKey]);
$post("{$M}/settings", ['board' => $youth, 'name' => 'Board B ' . $tag, 'audience' => 'members']);
check('G12 renaming onto another board\'s name is refused', (string) $scalar("SELECT name FROM tblNoticeboards WHERE boardID = {$youth}"), 'Youth renamed ' . $tag);
$post("{$M}/settings", ['board' => $youth, 'name' => 'Youth renamed ' . $tag, 'audience' => 'members', 'doorDrawn' => '1', 'onDoor' => '1']);
check('G13 the website switch is set by somebody who may choose what is on the website', (int) $scalar("SELECT onPublicDoor FROM tblNoticeboards WHERE boardID = {$youth}"), 1);
$post("{$M}/settings", ['board' => $youth, 'name' => 'Youth renamed ' . $tag, 'audience' => 'members']);
check('G14 a post that does not say it drew the switch leaves it alone', (int) $scalar("SELECT onPublicDoor FROM tblNoticeboards WHERE boardID = {$youth}"), 1);
$post("{$M}/settings", ['board' => $youth, 'name' => 'Youth renamed ' . $tag, 'audience' => 'managers', 'doorDrawn' => '1', 'onDoor' => '1']);
check('G15 a board that is not open to every member cannot go on the public website', [(string) $scalar("SELECT audience FROM tblNoticeboards WHERE boardID = {$youth}")], ['members']);
// Managers
$post("{$M}/managers", ['board' => $youth, 'action' => 'add', 'person' => (string) $plain['id']]);
check('G16 an administrator names a manager', (int) $scalar("SELECT COUNT(*) FROM tblNoticeboardManagers WHERE boardID = {$youth} AND userID = {$plain['id']}"), 1);
$post("{$M}/managers", ['board' => $youth, 'action' => 'add', 'person' => (string) $plain['id']]);
check('G17 naming the same person twice makes one row', (int) $scalar("SELECT COUNT(*) FROM tblNoticeboardManagers WHERE boardID = {$youth}"), 1);
$q("INSERT INTO tblUsers (fullName, emailAddress, isActive, createdAt) VALUES ('Outsider {$tag}', 'outsider{$tag}@selftest.invalid', 1, NOW())");
$outsider = (int) $db->insert_id;
$post("{$M}/managers", ['board' => $youth, 'action' => 'add', 'person' => (string) $outsider]);
check('G18 somebody who is not a member of this organisation cannot be named', (int) $scalar("SELECT COUNT(*) FROM tblNoticeboardManagers WHERE userID = {$outsider}"), 0);
$r = $post("{$M}/managers", ['board' => $youth, 'action' => 'remove', 'person' => (string) $plain['id']]);
check('G19 removing the last named manager works and the page SAYS nobody is named (administrators still can)', [(int) $scalar("SELECT COUNT(*) FROM tblNoticeboardManagers WHERE boardID = {$youth}"), str_contains($r['after'], 'no named managers'), str_contains($r['after'], 'still manage')], [0, true, true]);
$signInAs($mgrA);
foreach (['new' => ['name' => 'Sneaky ' . $tag, 'audience' => 'members'], 'managers' => ['board' => $boardA, 'action' => 'add', 'person' => (string) $plain['id']], 'settings' => ['board' => $boardA, 'name' => 'Hijacked', 'audience' => 'members'], 'archive' => ['board' => $boardA, 'action' => 'archive']] as $page => $fields) {
    $x = $post("{$M}/{$page}", $fields);
    check("G20 a board's own manager cannot post to {$page}", $x['status'], 404);
}
check('G21 and none of it happened', [(int) $scalar("SELECT COUNT(*) FROM tblNoticeboards WHERE name IN ('Sneaky {$tag}', 'Hijacked')"), (int) $scalar("SELECT COUNT(*) FROM tblNoticeboardManagers WHERE boardID = {$boardA} AND userID = {$plain['id']}")], [0, 0]);

// ===== H. Rights are asked again under the lock =====
echo "H. A manager removed while their press waits for the lock\n";
$signInAs($mgrA);
$token = $fresh("{$M}/board?board={$boardA}");
$beforeH = $row($a2)['isPinned'];
$lockConn = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$lockConn->begin_transaction();
$lockConn->query("SELECT boardID FROM tblNoticeboards WHERE boardID = {$boardA} FOR UPDATE")->fetch_all();
$mh = curl_multi_init();
$ch = curl_init('http://127.0.0.1:' . $port . "{$M}/act");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 60,
    CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
    CURLOPT_POSTFIELDS => http_build_query(['csrf_token' => $token, 'board' => $boardA, 'notice' => $a2, 'do' => ((int) $beforeH === 1 ? 'unpin' : 'pin')])]);
curl_multi_add_handle($mh, $ch);
$running = 1;
$t0 = microtime(true);
while ($running > 0 && microtime(true) - $t0 < 1.5) {          // the press arrives and waits on the lock
    curl_multi_exec($mh, $running);
    usleep(50000);
}
$stillWaiting = $running > 0;
// Meanwhile somebody takes the manager away and lets go of the lock.
$lockConn->query("DELETE FROM tblNoticeboardManagers WHERE boardID = {$boardA} AND userID = {$mgrA['id']}");
$lockConn->commit();
$lockConn->close();
while ($running > 0 && microtime(true) - $t0 < 30) {
    curl_multi_exec($mh, $running);
    curl_multi_select($mh, 0.2);
}
curl_multi_remove_handle($mh, $ch);
curl_multi_close($mh);
check('H1 the press was really waiting for the board\'s lock (premise)', $stillWaiting, true);
check('H2 once the lock is free the press is REFUSED, because the right was asked again inside the transaction, and nothing changed', $row($a2)['isPinned'], $beforeH);
$q("INSERT INTO tblNoticeboardManagers (boardID, siteID, userID, grantedAtUtc) VALUES ({$boardA}, {$siteId}, {$mgrA['id']}, UTC_TIMESTAMP())");

// ===== I. The share page, a combined board, stop-sharing and colours (#1257, P5 to P7) =====
echo "I. Share page, combined board, stop sharing, colours\n";
$S = "{$M}/share";
foreach (['admin' => [200, 200, 404], 'mgra' => [200, 404, 404], 'plain' => [404, 404, 404]] as $who => $wants) {
    $signInAs($people[$who]);
    check("I1 {$who}: the share page answers as it should (own board, other board, other organisation)", [$status("{$S}?board={$boardA}"), $status("{$S}?board={$boardB}"), $status("{$S}?board={$boardX}")], $wants);
}
$signInAs($people['admin']);
check('I2 a missing, malformed or unknown board number is 404', [$status("{$S}?board=999999"), $status("{$S}?board=1%27"), $status($S)], [404, 404, 404]);
$sharePage = $http('GET', "{$S}?board={$boardA}")['body'];
check('I3 the page says the public website is off when it is, and offers no script line', [str_contains($sharePage, 'data-share-note="door-off"'), str_contains($sharePage, 'data-board="' . $boardA . '" defer')], [true, false]);
check('I4 the page has the three cards', [str_contains($sharePage, 'data-share-website'), str_contains($sharePage, 'data-share-foyer'), str_contains($sharePage, 'data-share-notice')], [true, true, true]);
check('I5 the board manage page carries the "Put this board on a website or screen" button', str_contains($http('GET', "{$M}/board?board={$boardA}")['body'], 'data-share-button'), true);
$boardPageB = $http('GET', "{$S}?board={$boardB}")['body'];
check('I6 a board off the door offers no foyer link and no script line', [str_contains($boardPageB, 'only for a board that is open to every member'), str_contains($boardPageB, 'data-board="' . $boardB . '" defer')], [true, false]);
// The foyer link: made, then replaced only on a "yes".
$before = (string) $scalar("SELECT COUNT(*) FROM tblNoticeboardFoyer WHERE siteID = {$siteId} AND boardKey = 0");
$r = $post($S, ['board' => $boardA, 'action' => 'foyer-link'], true, "{$S}?board={$boardA}");
$tok1 = (string) $scalar("SELECT token FROM tblNoticeboardFoyer WHERE siteID = {$siteId} AND boardKey = 0");
check('I7 an administrator can make the foyer link', [$before, $tok1 !== ''], ['0', true]);
$r = $post($S, ['board' => $boardA, 'action' => 'foyer-link'], true, "{$S}?board={$boardA}");
check('I8 replacing it without the yes box changes nothing', (string) $scalar("SELECT token FROM tblNoticeboardFoyer WHERE siteID = {$siteId} AND boardKey = 0"), $tok1);
$r = $post($S, ['board' => $boardA, 'action' => 'foyer-link', 'confirmed' => '1'], true, "{$S}?board={$boardA}");
check('I9 with the yes box it is replaced', (string) $scalar("SELECT token FROM tblNoticeboardFoyer WHERE siteID = {$siteId} AND boardKey = 0") !== $tok1, true);
$tok2 = (string) $scalar("SELECT token FROM tblNoticeboardFoyer WHERE siteID = {$siteId} AND boardKey = 0");
$r = $post($S, ['board' => $boardB, 'action' => 'foyer-link'], true, "{$S}?board={$boardB}");
check('I10 a board off the door cannot be given a link', (int) $scalar("SELECT COUNT(*) FROM tblNoticeboardFoyer WHERE siteID = {$siteId} AND boardKey = {$boardB}"), 0);
$signInAs($people['mgra']);
$r = $post($S, ['board' => $boardA, 'action' => 'foyer-link', 'confirmed' => '1'], true, "{$S}?board={$boardA}");
check('I11 a board\'s own manager cannot make or replace the link', (string) $scalar("SELECT token FROM tblNoticeboardFoyer WHERE siteID = {$siteId} AND boardKey = 0"), $tok2);
$signInAs($people['admin']);
// A combined board: made by an administrator, no notices of its own, settings page reachable.
$r = $post("{$M}/new", ['name' => 'Everything ' . $tag, 'audience' => 'members', 'kind' => 'aggregate'], true, "{$M}/new");
$aggId = (int) $scalar("SELECT boardID FROM tblNoticeboards WHERE siteID = {$siteId} AND name = 'Everything {$tag}'");
check('I12 an administrator makes a combined board', [$aggId > 0, (string) $scalar("SELECT kind FROM tblNoticeboards WHERE boardID = {$aggId}")], [true, 'aggregate']);
check('I13 its settings page opens and offers the boards to draw from', [$status("{$M}/settings?board={$aggId}"), str_contains($http('GET', "{$M}/settings?board={$aggId}")['body'], 'sourcesDrawn')], [200, true]);
// Stop sharing: every shared notice of ONE board.
$s1 = $put(['title' => 'Shared A', 'board' => $boardA, 'eventDate' => $ymd(20), 'eventTime' => '10:00:00']);
$s2 = $put(['title' => 'Shared B', 'board' => $boardB, 'eventDate' => $ymd(21), 'eventTime' => '10:00:00']);
$q("UPDATE tblNoticeboardPosters SET sharedOut = 1 WHERE posterID IN ({$s1}, {$s2})");
$signInAs($people['mgra']);
$r = $post("{$M}/act", ['board' => $boardB, 'do' => 'stopsharing'], true, "{$M}/board?board={$boardA}");
check('I14 a manager of another board cannot stop sharing', [$r['status'], (int) $row($s2)['sharedOut']], [404, 1]);
$r = $post("{$M}/act", ['board' => $boardA, 'do' => 'stopsharing'], true, "{$M}/board?board={$boardA}");
check('I15 a board\'s manager stops sharing everything of THEIR board, and only theirs', [(int) $row($s1)['sharedOut'], (int) $row($s2)['sharedOut']], [0, 1]);
// Colours: strictly checked, contrast judged, reset puts today's back.
$signInAs($people['admin']);
$colourPage = "{$M}/settings?board={$boardA}";
$r = $post($colourPage, ['board' => $boardA, 'form' => 'colours', 'colour' => ['wall' => '#fff;}body{', 'heading' => '', 'accent' => '', 'text' => '']], true, $colourPage);
check('I16 a hostile colour is refused and nothing stored', $scalar("SELECT colourWall FROM tblNoticeboards WHERE boardID = {$boardA}"), null);
$r = $post($colourPage, ['board' => $boardA, 'form' => 'colours', 'colour' => ['wall' => '#241c14', 'heading' => '#2a2018', 'accent' => '', 'text' => ''], 'acceptLow' => '1'], true, $colourPage);
check('I17 a colour below 3 to 1 is refused even with the tick', $scalar("SELECT colourWall FROM tblNoticeboards WHERE boardID = {$boardA}"), null);
$r = $post($colourPage, ['board' => $boardA, 'form' => 'colours', 'colour' => ['wall' => '#ffffff', 'heading' => '#1a1a1a', 'accent' => '#1a4fa0', 'text' => '#333333']], true, $colourPage);
check('I18 a good set is stored', [$scalar("SELECT colourWall FROM tblNoticeboards WHERE boardID = {$boardA}"), $scalar("SELECT colourAccent FROM tblNoticeboards WHERE boardID = {$boardA}")], ['#ffffff', '#1a4fa0']);
$boardHtml = $http('GET', "/noticeboard")['body'];
check('I19 the board page hands the script exactly those colours', [str_contains($boardHtml, '"wall":"#ffffff"'), str_contains($boardHtml, '"accent":"#1a4fa0"'), str_contains($boardHtml, '#fff;}')], [true, true, false]);
$q("UPDATE tblNoticeboards SET colourWall = '#ABCDEF' WHERE boardID = {$boardA}");
$boardHtml = $http('GET', '/noticeboard')['body'];
check('I20 a hostile value written straight into the database never reaches the page', [str_contains($boardHtml, 'ABCDEF') || str_contains($boardHtml, 'abcdef'), str_contains($boardHtml, '"wall"')], [false, false]);
$r = $post($colourPage, ['board' => $boardA, 'form' => 'colours', 'resetColours' => '1'], true, $colourPage);
check('I21 reset puts today\'s colours back', [$scalar("SELECT colourWall FROM tblNoticeboards WHERE boardID = {$boardA}"), $scalar("SELECT colourAccent FROM tblNoticeboards WHERE boardID = {$boardA}")], [null, null]);
$q("DELETE FROM tblNoticeboards WHERE boardID = {$aggId}");

$db->query("DELETE FROM tblNoticeboardPosters WHERE siteID = {$siteId}");
$db->query("DELETE FROM tblSites WHERE siteID = {$otherSite}");
$phpErrors = is_file($phpLog) ? (string) file_get_contents($phpLog) : '';
// The dashboard page belongs to another package; only lines that are not from it count here.
$phpErrors = implode("\n", array_filter(explode("\n", $phpErrors), static fn (string $l): bool => !str_contains($l, '/_apps/dashboard/index.php')));
check('Z no PHP warning, notice or deprecation was logged while all of this ran', preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)/', $phpErrors) === 1 ? substr($phpErrors, 0, 400) : '', '');
echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
