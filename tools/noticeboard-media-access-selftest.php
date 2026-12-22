<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-media-access-selftest.php
 *
 * Who may fetch a notice's picture or video (#1257, D-285), DRIVEN over HTTP against a real database
 * (D-065: "does it refuse" is behaviour, so it is measured, never read out of the source):
 *   A  a members board's file: a signed-in member of the organisation 200; signed out 404 (the same 404 an unknown
 *      file gets); another organisation's member 404; and every 200 carries `Cache-Control: private, no-store` and
 *      `Referrer-Policy: no-referrer`.
 *   B  a managers-only board's and a chosen-roles board's file; a combined board's shared notice; the default board
 *      (a notice with no board number); an archived board's.
 *   C  drafts, notices outside their days and removed notices: a member 404, the board's managers 200 (removed ones
 *      within the 30 days only); a member's own returned suggestion.
 *   D  a file no notice names yet (staged in the editor): its uploader, board managers and administrators only.
 *   E  the share link: on (a real post of the manage form), signed-out 200 with it, wrong file 404, off 404 at once,
 *      on again gives a NEW link (the old one stays dead), the picture file of a video notice too, a dead link falls
 *      back to the viewer rules, a pending suggestion's file is never opened by a link, removing the notice kills the
 *      link, a notice with no upload of its own cannot have one, a person outside the board's managers is refused,
 *      a post with no form token is refused, and the activity log holds numbers only.
 *   F  the foyer screen's link: opens only what that screen lists; replaced, the old one is dead; the foyer page
 *      itself writes the link onto its pictures.
 *
 * WHAT IT CANNOT DO: run JavaScript, or press two buttons at once (one web worker). Not driven: a database
 * from before migration 505 (the audience rule is asked of the code only).
 * Usage: SELFTEST_DB_NAME=selftest_nbmedia php tools/noticeboard-media-access-selftest.php   Refuses, never skips.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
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
$child = sys_get_temp_dir() . $sep . 'nb-media-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/noticeboard-media-access-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/noticeboard-media-access-selftest.php for ONE run. Test only.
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

$port     = 9790 + random_int(0, 30);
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
$plain = $makePerson('plain', false);   // the member who suggests
$other = $makePerson('other', false);   // a second ordinary member
$pub   = $makePerson('pub', false);     // holds only 'Choose what appears on the public website'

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

// ── More of the world ────────────────────────────────────────────────────────
// An ordinary member of ANOTHER organisation only.
$foreign = $makePerson('foreign', false);
$q("DELETE FROM tblUserSites WHERE userID = {$foreign['id']}");
$q("INSERT INTO tblUserSites (siteID, userID, isActive) VALUES ({$otherSite}, {$foreign['id']}, 1)");
// The website publisher: the Website Editor role and nothing else.
$editorRole = (int) $scalar("SELECT roleID FROM tblRoles WHERE siteID = {$siteId} AND roleKey = 'website_editor'");
if ($editorRole <= 0) {
    refuse('the database has no website_editor role for this organisation');
}
$q("INSERT INTO tblUserRoles (userID, roleID, siteID) VALUES ({$pub['id']}, {$editorRole}, {$siteId})");
// A third board, open to managers only and with nobody named: only administrators may open it.
$q("INSERT INTO tblNoticeboards (siteID, name, kind, isDefault, audience, onPublicDoor) VALUES ({$siteId}, 'Board C {$tag}', 'board', 0, 'managers', 0)");
$boardC = (int) $db->insert_id;
$q("INSERT IGNORE INTO tblNoticeboardCategories (boardID, siteID, name, sortOrder) VALUES ({$boardC}, {$siteId}, 'Other', 1)");
// Members may suggest (the installation's limit already allows it).
$q("DELETE FROM tblSettings WHERE settingKey = 'noticeboard.suggestRule' AND siteID = {$siteId}");
$q("UPDATE tblSettings SET settingValue = 'members' WHERE settingKey = 'noticeboard.suggestRule' AND siteID IS NULL");

$putFull = static function (array $f) use ($db, $siteId, $tag): int {
    $f += ['title' => 'N', 'board' => null, 'draft' => 0, 'state' => null, 'by' => null];
    $st = $db->prepare("INSERT INTO tblNoticeboardPosters (siteID, boardID, title, category, scheduleType, eventDate, eventTime, isDraft, suggestedByID, suggestState, revision, sortOrder) VALUES (?,?,?,?, 'once', ?, '10:00:00', ?, ?, ?, 1, 0)");
    $t = $f['title'] . ' ' . $tag;
    $cat = 'Community';
    $date = date('Y-m-d', strtotime('+20 days'));
    $st->bind_param('iisssiis', $siteId, $f['board'], $t, $cat, $date, $f['draft'], $f['by'], $f['state']);
    $st->execute();
    $id = (int) $db->insert_id;
    $st->close();
    return $id;
};
$titleOf = static fn (string $t): string => $t . ' ' . $tag;
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$webDir = $child . $sep . 'web';

// ── The boards: members (A default, B), managers only (C), chosen roles (D), archived (E), combined (F) ─
$mkBoard = static function (string $name, string $audience, string $kind = 'board', int $archived = 0) use ($db, $siteId, $q): int {
    $q("INSERT INTO tblNoticeboards (siteID, name, kind, isDefault, audience, onPublicDoor, isArchived) VALUES ({$siteId}, '{$name}', '{$kind}', 0, '{$audience}', 0, {$archived})");
    $id = (int) $db->insert_id;
    $q("INSERT IGNORE INTO tblNoticeboardCategories (boardID, siteID, name, sortOrder) VALUES ({$id}, {$siteId}, 'Other', 1)");
    return $id;
};
$boardD = $mkBoard('Board D ' . $tag, 'roles');
$q("INSERT INTO tblNoticeboardAudienceRoles (boardID, siteID, roleKey) VALUES ({$boardD}, {$siteId}, 'website_editor')");
$boardE = $mkBoard('Board E ' . $tag, 'members', 'board', 1);
$boardF = $mkBoard('Board F ' . $tag, 'members', 'aggregate');
$q("INSERT INTO tblNoticeboardManagers (boardID, siteID, userID, grantedAtUtc) VALUES ({$boardE}, {$siteId}, {$mgrB['id']}, UTC_TIMESTAMP())");
// Tick "on the public door" for the default board, which the foyer screen needs.
$q("UPDATE tblNoticeboards SET onPublicDoor = 1 WHERE boardID = {$boardA}");

// ── Files and the notices that name them ─────────────────────────────────────
@mkdir($webDir . $sep . '_uploads' . $sep . 'noticeboard', 0700, true);
$uploadDir = $webDir . $sep . '_uploads' . $sep . 'noticeboard';
$fileOf = static function (string $ext, string $mime, ?int $forSite, ?int $by, int $pending, ?int $posterId) use ($db, $uploadDir, $sep, $png, $siteId): string {
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    file_put_contents($uploadDir . $sep . $name, $ext === 'png' ? $png : 'MEDIA-BYTES-' . $name);
    $site = $forSite ?? $siteId;
    $sz = 10;
    $st = $db->prepare('INSERT INTO tblNoticeboardUploads (siteID, posterID, storedName, mimeType, fileSize, createdByID, isPending) VALUES (?,?,?,?,?,?,?)');
    $st->bind_param('iissiii', $site, $posterId, $name, $mime, $sz, $by, $pending);
    $st->execute();
    $st->close();
    return $name;
};
/**
 * One notice with a picture (or a video and its picture), as the rows the portal writes. Options: board (id or null for the default
 * board), site, draft, deleted ('recent'|'old'), showFrom, showUntil, shared, by (suggester), state, pending, web (showOnWebsite), type.
 *
 * @return array{id:int, file:string, thumb:?string}
 */
$mk = static function (string $label, array $o = []) use ($db, $siteId, $tag, $ymd, $fileOf): array {
    $o += ['board' => null, 'site' => $siteId, 'draft' => 0, 'deleted' => null, 'showFrom' => null, 'showUntil' => null, 'shared' => 0,
           'by' => null, 'state' => null, 'pending' => 0, 'web' => 0, 'type' => 'image', 'external' => false];
    $video = $o['type'] === 'video';
    $file  = $o['external'] === true ? '' : $fileOf($video ? 'mp4' : 'png', $video ? 'video/mp4' : 'image/png', $o['site'], $o['by'], $o['pending'], null);
    $thumb = $video && $o['external'] === false ? $fileOf('png', 'image/png', $o['site'], $o['by'], $o['pending'], null) : null;
    $url   = $o['external'] === true ? 'https://example.org/pic.png' : '/noticeboard/media?f=' . $file;
    $thumbUrl = $thumb !== null ? '/noticeboard/media?f=' . $thumb : '';
    $deletedAt = $o['deleted'] === 'recent' ? gmdate('Y-m-d H:i:s') : ($o['deleted'] === 'old' ? gmdate('Y-m-d H:i:s', time() - 40 * 86400) : null);
    $isDel = $o['deleted'] === null ? 0 : 1;
    $title = $label . ' ' . $tag;
    $date  = $ymd(20);
    $st = $db->prepare("INSERT INTO tblNoticeboardPosters (siteID, boardID, title, category, scheduleType, eventDate, eventTime, mediaType, mediaUrl, thumbUrl, isDraft, isDeleted, deletedAt, showFrom, showUntil, sharedOut, showOnWebsite, suggestedByID, suggestState, revision, sortOrder) VALUES (?,?,?,'Community','once',?, '10:00:00',?,?,?,?,?,?,?,?,?,?,?,?,1,0)");
    $st->bind_param('iisssssiisssiiis', $o['site'], $o['board'], $title, $date, $o['type'], $url, $thumbUrl, $o['draft'], $isDel, $deletedAt, $o['showFrom'], $o['showUntil'], $o['shared'], $o['web'], $o['by'], $o['state']);
    $st->execute();
    $id = (int) $db->insert_id;
    $st->close();
    foreach (array_filter([$file, $thumb]) as $f) {
        $db->query("UPDATE tblNoticeboardUploads SET posterID = {$id} WHERE storedName = '{$f}'");
    }
    return ['id' => $id, 'file' => $file, 'thumb' => $thumb];
};

// ── Fetching ─────────────────────────────────────────────────────────────────
$badHeaders = [];   // every 200 that did not carry the two headers D-285 asks for
$fetch = static function (string $file, ?string $token = null) use ($http, &$badHeaders): array {
    $r = $http('GET', '/noticeboard/media?f=' . $file . ($token !== null ? '&token=' . $token : ''));
    if ($r['status'] === 200 || $r['status'] === 206) {
        if (($r['headers']['cache-control'] ?? '') !== 'private, no-store' || ($r['headers']['referrer-policy'] ?? '') !== 'no-referrer') {
            $badHeaders[] = $file . ' => ' . ($r['headers']['cache-control'] ?? '(none)') . ' / ' . ($r['headers']['referrer-policy'] ?? '(none)');
        }
    }
    return $r;
};
/** Statuses of several files for one person, signed in once. Null = signed out. */
$asWho = static function (?array $who, array $files, ?string $token = null) use ($signInAs, $fetch, $jar): array {
    if ($who === null) {
        @unlink($jar);
    } else {
        $signInAs($who);
    }
    $out = [];
    foreach ($files as $k => $f) {
        $out[$k] = $fetch($f, $token)['status'];
    }
    return $out;
};
$code = static fn (int $status): string => $status === 200 ? '2' : ($status === 404 ? '4' : 'n');
/** Compare a person's answers with a spec string, one char per file: 2 = 200, 4 = 404, n = anything but 200. */
$spec = static function (array $got, string $want) use ($code): array {
    $keys = array_keys($got);
    $seen = '';
    $exp  = '';
    foreach ($keys as $i => $k) {
        $c = $want[$i];
        $g = $code($got[$k]);
        $exp  .= $c;
        $seen .= ($c === 'n' && $g === '4') ? 'n' : $g;
    }
    return [$seen, $exp];
};

// ── The notices ──────────────────────────────────────────────────────────────
$nA      = $mk('A live', ['board' => $boardA]);
$nB      = $mk('B live', ['board' => $boardB]);
$nC      = $mk('C live', ['board' => $boardC]);
$nD      = $mk('D live', ['board' => $boardD]);
$nDef    = $mk('Default no board', ['board' => null]);
$nE      = $mk('E archived', ['board' => $boardE]);
$nF      = $mk('F shared', ['board' => $boardB, 'shared' => 1]);
$nCsh    = $mk('C shared', ['board' => $boardC, 'shared' => 1]);
$nDraft  = $mk('A draft', ['board' => $boardA, 'draft' => 1]);
$nFuture = $mk('A future', ['board' => $boardA, 'showFrom' => $ymd(5)]);
$nOver   = $mk('A expired', ['board' => $boardA, 'showUntil' => $ymd(-3)]);
$nRemNew = $mk('A removed recently', ['board' => $boardA, 'deleted' => 'recent']);
$nRemOld = $mk('A removed long ago', ['board' => $boardA, 'deleted' => 'old']);
$nRet    = $mk('A returned suggestion', ['board' => $boardA, 'draft' => 1, 'by' => $plain['id'], 'state' => 'returned']);
$staged  = $fileOf('png', 'image/png', null, $plain['id'], 0, null);   // uploaded in the editor, on no notice yet
$nForeign = $mk('Other organisation', ['board' => $boardX, 'site' => $otherSite]);
$nVideo  = $mk('A video', ['board' => $boardA, 'type' => 'video']);
$nPend   = $mk('A pending suggestion', ['board' => $boardA, 'draft' => 1, 'by' => $plain['id'], 'state' => 'waiting', 'pending' => 1, 'type' => 'image']);
$nExt    = $mk('A notice with an outside picture', ['board' => $boardA, 'external' => true]);

$people = ['out' => null, 'plain' => $plain, 'other' => $other, 'foreign' => $foreign, 'mgrA' => $mgrA, 'mgrB' => $mgrB, 'pub' => $pub, 'admin' => $admin];
$files = [
    'A' => $nA['file'], 'B' => $nB['file'], 'C' => $nC['file'], 'D' => $nD['file'], 'dflt' => $nDef['file'], 'E' => $nE['file'],
    'Fsh' => $nF['file'], 'Csh' => $nCsh['file'], 'draft' => $nDraft['file'], 'future' => $nFuture['file'], 'over' => $nOver['file'],
    'remNew' => $nRemNew['file'], 'remOld' => $nRemOld['file'], 'ret' => $nRet['file'], 'staged' => $staged, 'xorg' => $nForeign['file'],
];
//                          A B C D dflt E Fsh Csh draft future over remNew remOld ret staged xorg
$want = [
    'out'     => '4 4 4 4 4    4 4   4   4     4      4    4      4      4   4      4',
    'plain'   => '2 2 4 4 2    4 2   4   4     4      4    4      4      2   2      4',
    'other'   => '2 2 4 4 2    4 2   4   4     4      4    4      4      4   4      4',
    'foreign' => 'n n n n n    n n   n   n     n      n    n      n      n   n      n',
    'mgrA'    => '2 2 4 4 2    4 2   4   2     2      2    2      4      2   4      4',
    'mgrB'    => '2 2 4 4 2    4 2   4   4     4      4    4      4      4   4      4',
    'pub'     => '2 2 4 2 2    4 2   4   4     4      4    4      4      4   4      4',
    'admin'   => '2 2 2 2 2    2 2   2   2     2      2    2      4      2   2      4',
];
echo "A. Who may fetch a file: members board, managers board, roles board, default board, archived, combined, drafts, removed, staged\n";
$columns = 'A B C D dflt E Fsh Csh draft future over remNew remOld ret staged xorg';
$matrixOk = [];
foreach ($people as $label => $who) {
    $w = preg_replace('/\s+/', '', $want[$label]);
    $got = $asWho($who, $files);
    [$seen, $exp] = $spec($got, (string) $w);
    $matrixOk[$label] = $seen === $exp;
    check("A-{$label} fetches [{$columns}] and gets", $seen, $exp);
}
check('A-hdr every 200 in this run carried Cache-Control: private, no-store and Referrer-Policy: no-referrer', $badHeaders, []);
check('A-404 a refusal is the SAME 404 an unknown file gets (same body)', (function () use ($asWho, $plain, $files, $http, $signInAs): bool {
    $signInAs($plain);
    $a = $http('GET', '/noticeboard/media?f=' . $files['C']);
    $b = $http('GET', '/noticeboard/media?f=' . bin2hex(random_bytes(16)) . '.png');
    // The page carries a fresh nonce and form token each time: those are noise, everything else must match.
    $plainBody = static fn (string $h): string => (string) preg_replace('/(nonce|content|value)="[^"]*"/', '$1=""', $h);
    return $a['status'] === 404 && $b['status'] === 404 && $plainBody($a['body']) === $plainBody($b['body']);
})(), true);

// ===== E. The share link =====
echo "E. The share link (switched on and off with the manage form)\n";
$act = $M . '/act';
$boardPage = static fn (int $b): string => $M . "/board?board={$b}";
$tokenOf = static fn (int $id): ?string => ($v = $scalar("SELECT mediaShareToken FROM tblNoticeboardPosters WHERE posterID = {$id}")) === null ? null : (string) $v;
// `$tokenFrom` is a page this person can open, to take a fresh form token from (a manager of another board cannot open this board's page).
$shareOn  = static fn (int $b, int $id, ?int $tokenFrom = null) => $post($act, ['board' => (string) $b, 'notice' => (string) $id, 'do' => 'mediashareon'], true, $boardPage($tokenFrom ?? $b));
$shareOff = static fn (int $b, int $id, ?int $tokenFrom = null) => $post($act, ['board' => (string) $b, 'notice' => (string) $id, 'do' => 'mediashareoff'], true, $boardPage($tokenFrom ?? $b));
$st = static fn (?string $file, ?string $tok) => $fetch((string) $file, $tok)['status'];
$nShare = $mk('Shared by link', ['board' => $boardC]);   // a managers-only board, so the link is the ONLY way for a member in
$nOther = $mk('Another notice', ['board' => $boardC]);

$signInAs($admin);
check('E1 before any link, the notice has none', $tokenOf($nShare['id']), null);
$shareOn($boardC, $nShare['id']);
$t1 = $tokenOf($nShare['id']);
check('E2 pressing "switch on" stores a 48-character link', $t1 !== null && preg_match('/^[a-f0-9]{48}$/', (string) $t1) === 1, true);
@unlink($jar);
check('E3 signed out with the link: the picture opens', $st($nShare['file'], $t1), 200);
check('E4 the SAME link on another notice\'s file does not open it', $st($nOther['file'], $t1), 404);
check('E5 a link of the wrong shape (or in another parameter) opens nothing', [$st($nShare['file'], str_repeat('A', 48)), $http('GET', '/noticeboard/media?f=' . $nShare['file'] . '&key=' . $t1)['status'], $http('GET', '/noticeboard/media?f=' . $nShare['file'] . '&token[]=' . $t1)['status']], [404, 404, 404]);
check('E6 signed out WITHOUT the link: 404', $st($nShare['file'], null), 404);
check('E7 another organisation\'s link-less member cannot', $asWho($foreign, ['x' => $nShare['file']])['x'] === 200, false);
$signInAs($admin);
$page = $http('GET', $M . "/notice?board={$boardC}&notice={$nShare['id']}")['body'];
check('E8 the manage page shows the link to copy', str_contains($page, $t1 . ''), true);
$shareOff($boardC, $nShare['id']);
check('E9 switched off: the column is empty and the old link is dead AT ONCE', [$tokenOf($nShare['id']), $asWho(null, ['x' => $nShare['file']], $t1)['x']], [null, 404]);
$signInAs($admin);
$shareOn($boardC, $nShare['id']);
$t2 = $tokenOf($nShare['id']);
check('E10 switched on again: a NEW link; the first stays dead, the new one works', [$t2 !== null && $t2 !== $t1, $asWho(null, ['x' => $nShare['file']], $t1)['x'], $st($nShare['file'], $t2)], [true, 404, 200]);
check('E11 a dead link falls back to the viewer\'s own rules (a member of a managers-only board still gets 404; the administrator 200)', [$asWho($plain, ['x' => $nShare['file']], $t1)['x'], $asWho($admin, ['x' => $nShare['file']], $t1)['x']], [404, 200]);

// A video notice: the link opens its picture file too.
$nVidShare = $mk('Video by link', ['board' => $boardC, 'type' => 'video']);
$signInAs($admin);
$shareOn($boardC, $nVidShare['id']);
$tv = $tokenOf($nVidShare['id']);
check('E12 a video notice\'s link opens the video AND its picture file', [$asWho(null, ['v' => $nVidShare['file'], 'p' => (string) $nVidShare['thumb']], $tv)], [['v' => 200, 'p' => 200]]);

// A notice with no upload of its own, and a person who is not a manager, and a missing form token.
$signInAs($admin);
$shareOn($boardA, $nExt['id']);
check('E13 a notice whose picture is not one of ours cannot have a link', $tokenOf($nExt['id']), null);
$signInAs($plain);
$r = $http('POST', $act, ['csrf_token' => $tokenOn($http('GET', '/')['body']), 'board' => (string) $boardA, 'notice' => (string) $nA['id'], 'do' => 'mediashareon']);
check('E14 an ordinary member\'s post is refused and changes nothing', [$r['status'], $tokenOf($nA['id'])], [404, null]);
$signInAs($mgrB);
$shareOn($boardA, $nA['id'], $boardB);
check('E15 the manager of ANOTHER board cannot switch a link on here', $tokenOf($nA['id']), null);
$signInAs($admin);
$post($act, ['board' => (string) $boardA, 'notice' => (string) $nA['id'], 'do' => 'mediashareon'], false);
check('E16 a post with no form token is refused', $tokenOf($nA['id']), null);
$signInAs($mgrA);
$shareOn($boardA, $nA['id']);
$tA = $tokenOf($nA['id']);
check('E17 the manager of the notice\'s own board can', $tA !== null, true);
check('E18 ...and the link opens the notice\'s file for a signed-out visitor, and ONLY that file', [$asWho(null, ['a' => $nA['file']], $tA)['a'], $asWho(null, ['b' => $nB['file']], $tA)['b']], [200, 404]);

// A pending suggestion's file is never opened by a link.
$q("UPDATE tblNoticeboardPosters SET mediaShareToken = '" . bin2hex(random_bytes(24)) . "' WHERE posterID = {$nPend['id']}");
$tp = $tokenOf($nPend['id']);
check('E19 a pending suggestion\'s file is NOT opened by a share link (signed out), but its sender still opens it', [$asWho(null, ['p' => $nPend['file']], $tp)['p'], $asWho($plain, ['p' => $nPend['file']])['p']], [404, 200]);

// Removing a notice switches its link off (and a put-back does not switch it on again).
$q("UPDATE tblNoticeboardPosters SET mediaShareToken = '" . bin2hex(random_bytes(24)) . "' WHERE posterID = {$nB['id']}");
$tb = $tokenOf($nB['id']);
check('E20 (premise) a link set on a live notice of an open board opens it', $asWho(null, ['b' => $nB['file']], $tb)['b'], 200);
$signInAs($mgrB);
$rev = (int) $scalar("SELECT revision FROM tblNoticeboardPosters WHERE posterID = {$nB['id']}");
$post($M . '/remove', ['board' => (string) $boardB, 'notice' => (string) $nB['id'], 'revision' => (string) $rev], true, $M . "/remove?board={$boardB}&notice={$nB['id']}");
check('E21 removing the notice empties its link and kills the address', [(int) $scalar("SELECT isDeleted FROM tblNoticeboardPosters WHERE posterID = {$nB['id']}"), $tokenOf($nB['id']), $asWho(null, ['b' => $nB['file']], $tb)['b']], [1, null, 404]);
$signInAs($mgrB);
$post($M . '/act', ['board' => (string) $boardB, 'notice' => (string) $nB['id'], 'do' => 'restore'], true, $boardPage($boardB));
check('E22 putting it back does not switch the link on again', [(int) $scalar("SELECT isDeleted FROM tblNoticeboardPosters WHERE posterID = {$nB['id']}"), $tokenOf($nB['id'])], [0, null]);

// The activity log: numbers only.
$rows = $db->query("SELECT activityDescription FROM tblActivityLogs WHERE activityType = 'NoticeboardNoticeChanged' AND activityDescription LIKE '%share link%'")->fetch_all(MYSQLI_ASSOC);
$allTokens = array_filter([$t1, $t2, $tv, $tA, $tp, $tb]);
$leaks = 0;
$shapeOk = 0;
foreach ($rows as $r) {
    $d = (string) $r['activityDescription'];
    $shapeOk += preg_match('/^Notice #\d+ on board #\d+: picture share link switched (on|off)\.$/', $d) === 1 ? 1 : 0;
    foreach ($allTokens as $tk) {
        $leaks += str_contains($d, (string) $tk) ? 1 : 0;
    }
    $leaks += preg_match('/[a-f0-9]{32}\.(png|mp4)/', $d) === 1 ? 1 : 0;
}
check('E23 the activity log holds a line per switch, in numbers only, never the link or a file name', [count($rows) === 5, $shapeOk === count($rows), $leaks], [true, true, 0]);

// ===== F. The foyer screen =====
echo "F. The foyer screen's link\n";
$foyerToken = bin2hex(random_bytes(24));
$q("DELETE FROM tblNoticeboardFoyer WHERE siteID = {$siteId}");
$q("INSERT INTO tblNoticeboardFoyer (siteID, boardID, token, createdAt) VALUES ({$siteId}, NULL, '{$foyerToken}', CURRENT_TIMESTAMP)");
$nFoyer = $mk('On the foyer screen', ['board' => $boardA, 'web' => 1]);
$nNoWeb = $mk('Not on the website', ['board' => $boardA, 'web' => 0]);
$nFoyerDraft = $mk('Foyer draft', ['board' => $boardA, 'web' => 1, 'draft' => 1]);
$nFoyerB = $mk('Foyer other board', ['board' => $boardB, 'web' => 1]);
@unlink($jar);
check('F1 the foyer link opens a picture its screen lists (signed out, no member)', $st($nFoyer['file'], $foyerToken), 200);
check('F2 ...but not one the screen does not list: not on the website, a draft, another board\'s', [$st($nNoWeb['file'], $foyerToken), $st($nFoyerDraft['file'], $foyerToken), $st($nFoyerB['file'], $foyerToken)], [404, 404, 404]);
check('F3 ...nor another organisation\'s file', $st($nForeign['file'], $foyerToken), 404);
check('F4 ...nor a pending suggestion\'s', $st($nPend['file'], $foyerToken), 404);
$screen = $http('GET', '/noticeboard/foyer?token=' . $foyerToken, [], [], false);
$body = html_entity_decode($screen['body'], ENT_QUOTES, 'UTF-8');
$gotSrc = preg_match('#src="(/noticeboard/media\?f=' . preg_quote($nFoyer['file'], '#') . '[^"]*)"#', $body, $m) === 1 ? $m[1] : '';
check('F5 the foyer page writes the screen\'s link onto its picture', str_contains($gotSrc, 'token=' . $foyerToken), true);
check('F6 ...and that exact address, as the screen would ask for it, answers 200 signed out', $gotSrc === '' ? 0 : $http('GET', $gotSrc, [], [], false)['status'], 200);
check('F7 a picture the screen does not list carries no link on its page', preg_match('#/noticeboard/media\?f=' . preg_quote($nNoWeb['file'], '#') . '#', $body) === 0, true);
$newFoyer = bin2hex(random_bytes(24));
$q("UPDATE tblNoticeboardFoyer SET token = '{$newFoyer}' WHERE siteID = {$siteId}");
check('F8 replace the foyer link: the old address is dead at once, the new one works', [$st($nFoyer['file'], $foyerToken), $st($nFoyer['file'], $newFoyer)], [404, 200]);
$foyerToken = $newFoyer;

// ===== The plants =====
echo "P. Planted faults: each must turn the check meant to catch it red, and be put back byte-identically\n";
$planted = 0;
$plant = static function (string $label, string $rel, string $find, string $replace, callable $correct) use ($webDir, $repo, $sep, &$planted): void {
    $copy = $webDir . $sep . str_replace('/', $sep, $rel);
    $orig = $repo . $sep . 'web' . $sep . str_replace('/', $sep, $rel);
    $before = (string) file_get_contents($copy);
    if (substr_count($before, $find) !== 1) {
        check("{$label}: the text to plant is there exactly once", substr_count($before, $find), 1);
        return;
    }
    $okBefore = $correct();
    file_put_contents($copy, str_replace($find, $replace, $before));
    $okPlanted = $correct();
    file_put_contents($copy, $before);
    $okAfter = $correct();
    $same = md5_file($copy) === md5_file($orig);
    $planted++;
    check("{$label}: right before, WRONG with the fault planted, right again after, file byte-identical", [$okBefore, $okPlanted, $okAfter, $same], [true, false, true, true]);
};

$signedOut404 = static fn (): bool => $asWho(null, ['a' => $nA['file']])['a'] === 404;
$plant('P1 mayServe() answers true at the top', '_core/NoticeboardMedia.php',
    "?string \$token): bool\n    {\n        try {\n            // 1️⃣", "?string \$token): bool\n    {\n        return true;\n        try {\n            // 1️⃣", $signedOut404);
$plant('P2 the organisation check removed', '_core/NoticeboardMedia.php',
    "(int) \$up['siteID'] !== \$siteId || \$siteId <= 0", 'false',
    static fn (): bool => $asWho($admin, ['x' => $nForeign['file']])['x'] === 404);
$plant('P3 the board-audience check replaced by "any member"', '_core/NoticeboardMedia.php',
    'NoticeboardBoards::maySee($db, $viewerId, $siteId, $board) === true', 'true',
    static fn (): bool => $asWho($plain, ['c' => $nC['file']])['c'] === 404);
$tokA = $tokenOf($nA['id']);
$plant('P4 the share link no longer checks the file is the notice\'s own', '_core/NoticeboardMedia.php',
    'return self::namesFile($row, $stored);', 'return true;',
    static fn (): bool => $asWho(null, ['b' => $nC['file']], $tokA)['b'] === 404);
$plant('P5 switching off leaves the link in place', '_core/NoticeboardManage.php',
    "SET `mediaShareToken` = ? WHERE `posterID` = ? AND `siteID` = ?'", "SET `mediaShareToken` = COALESCE(?, `mediaShareToken`) WHERE `posterID` = ? AND `siteID` = ?'",
    static function () use ($signInAs, $mgrA, $shareOn, $shareOff, $tokenOf, $boardA, $nA, $asWho): bool {
        $signInAs($mgrA);
        $shareOn($boardA, $nA['id']);
        $old = $tokenOf($nA['id']);
        $shareOff($boardA, $nA['id']);
        return $tokenOf($nA['id']) === null && $asWho(null, ['a' => $nA['file']], $old)['a'] === 404;
    });
$plant('P6 removing a notice leaves its link switched on', '_core/NoticeboardManage.php',
    "(NoticeboardMedia::hasShareColumn(\$db) === true ? '`mediaShareToken` = NULL, ' : '')", "''",
    static function () use ($mk, $boardB, $db, $signInAs, $mgrB, $post, $M, $tokenOf, $asWho): bool {
        $n = $mk('Plant six', ['board' => $boardB]);
        $tk = bin2hex(random_bytes(24));
        $db->query("UPDATE tblNoticeboardPosters SET mediaShareToken = '{$tk}' WHERE posterID = {$n['id']}");
        $signInAs($mgrB);
        $post($M . '/remove', ['board' => (string) $boardB, 'notice' => (string) $n['id'], 'revision' => '1'], true, $M . "/remove?board={$boardB}&notice={$n['id']}");
        return $tokenOf($n['id']) === null && $asWho(null, ['a' => $n['file']], $tk)['a'] === 404;
    });
$plant('P7 the year-long public cache header put back', '_apps/noticeboard/media.php',
    "header('Cache-Control: private, no-store');", "header('Cache-Control: public, max-age=31536000, immutable');",
    static function () use ($signInAs, $plain, $http, $nA): bool {
        $signInAs($plain);
        return ($http('GET', '/noticeboard/media?f=' . $nA['file'])['headers']['cache-control'] ?? '') === 'private, no-store';
    });
$plant('P8 the foyer page writes no link onto its pictures', '_apps/noticeboard/foyer.php',
    "return \$u . (str_contains(\$u, '?') === true ? '&' : '?') . 'token=' . rawurlencode(\$screenToken);", 'return $u;'
    ,
    static function () use ($http, $foyerToken, $nFoyer): bool {
        $b = html_entity_decode($http('GET', '/noticeboard/foyer?token=' . $foyerToken, [], [], false)['body'], ENT_QUOTES, 'UTF-8');
        return preg_match('#/noticeboard/media\\?f=' . preg_quote($nFoyer['file'], '#') . '&token=' . preg_quote($foyerToken, '#') . '#', $b) === 1;
    });
$plant('P9 a pending file is judged only when no link is in the address', '_core/NoticeboardMedia.php',
    "if (\$pr !== null && (int) \$pr['isPending'] === 1) {", "if (\$pr !== null && (int) \$pr['isPending'] === 1 && \$token === null) {",
    static fn (): bool => $asWho(null, ['p' => $nPend['file']], $tp)['p'] === 404);
check('P0 all nine faults were planted', $planted, 9);

// The log must hold no PHP fault from a noticeboard file.
$log = is_file($phpLog) === true ? (string) file_get_contents($phpLog) : '';
$own = array_values(array_filter(explode("\n", $log), static fn (string $l): bool => preg_match('/PHP (Warning|Notice|Fatal|Deprecated|Parse)/', $l) === 1 && preg_match('#noticeboard|Noticeboard#', $l) === 1));
check('Z no PHP warning, notice or error was logged by a noticeboard file during the run', $own, []);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
