<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-b6-selftest.php
 *
 * Noticeboard batch B6 (#1257, D-283): a manager deciding on a suggestion that carries an uploaded VIDEO FILE is shown what the file
 * itself says about where and when it was filmed, and cannot approve a video that holds a place without ticking that they understand
 * it will be public. Over HTTP against a real database; the video files are tiny MP4s built here.
 *   H  the Suggestions page: the "Hidden details in this video" box, its warning and tick-box for a located video; no box for a picture;
 *      "none were read" wording for a video with no place; a non-manager sees none of it.
 *   A  approval: refused without the tick for a located video (and the notice stays waiting), allowed with it; allowed without it
 *      for a video with no place and for a picture; the refusal is judged by the server, not by the page.
 *   P  no map host appears on the page (numbers only), and every printed value is escaped.
 *
 * WHAT IT CANNOT DO: run JavaScript, or read a real phone's file. One web worker, so no two presses at once.
 * Usage: SELFTEST_DB_NAME=selftest_b6 php tools/noticeboard-b6-selftest.php   Refuses, never skips.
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
$child = sys_get_temp_dir() . $sep . 'nb-b6-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/noticeboard-b6-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/noticeboard-b6-selftest.php for ONE run. Test only.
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

$port     = 9870 + random_int(0, 30);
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

// ===== The world for B6 =====
$upDir  = $webDir . $sep . '_uploads' . $sep . 'noticeboard';
@mkdir($webDir . $sep . '_uploads', 0700);
@mkdir($upDir, 0700);

/** One MP4 atom, and the few pieces the reader needs. */
$atom = static fn (string $type, string $body): string => pack('N', 8 + strlen($body)) . $type . $body;
$mp4  = static function (?string $place, string $make = '') use ($atom): string {
    $mvhd = $atom('mvhd', "\0\0\0\0" . pack('N', 1750000000 + 2082844800) . pack('N', 0) . pack('N', 1000) . pack('N', 7500) . str_repeat("\0", 80));
    $udta = '';
    if ($place !== null) {
        $udta .= $atom("\xA9xyz", pack('n', strlen($place)) . pack('n', 0x15C7) . $place);
    }
    if ($make !== '') {
        $udta .= $atom("\xA9mak", pack('n', strlen($make)) . pack('n', 0x15C7) . $make);
    }
    return $atom('ftyp', 'isom' . pack('N', 512) . 'isomiso2mp41') . $atom('moov', $mvhd . ($udta === '' ? '' : $atom('udta', $udta))) . $atom('mdat', 'xx');
};
/** A waiting suggestion by $plain on board A, carrying a stored file (or a bare address). */
$suggestWith = static function (string $title, string $mediaType, string $mediaUrl, ?string $bytes, string $ext) use ($db, $siteId, $tag, $boardA, $plain, $upDir, $sep): array {
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    if ($bytes !== null) {
        file_put_contents($upDir . $sep . $stored, $bytes);
        $mediaUrl = '/noticeboard/media?f=' . $stored;
    }
    $date = date('Y-m-d', strtotime('+20 days'));
    $t    = $title . ' ' . $tag;
    $st = $db->prepare("INSERT INTO tblNoticeboardPosters (siteID, boardID, title, category, scheduleType, eventDate, eventTime, isDraft, suggestedByID, suggestState, revision, sortOrder, mediaType, mediaUrl) VALUES (?,?,?, 'Community', 'once', ?, '10:00:00', 1, ?, 'waiting', 1, 0, ?, ?)");
    $st->bind_param('iississ', $siteId, $boardA, $t, $date, $plain['id'], $mediaType, $mediaUrl);
    $st->execute();
    $id = (int) $db->insert_id;
    $st->close();
    if ($bytes !== null) {
        $mime = $ext === 'mp4' ? 'video/mp4' : ($ext === 'webm' ? 'video/webm' : 'image/png');
        $up = $db->prepare('INSERT INTO tblNoticeboardUploads (siteID, storedName, mimeType, fileSize, createdByID, isPending, posterID) VALUES (?,?,?,?,?,1,?)');
        $sz = strlen($bytes);
        $up->bind_param('issiii', $siteId, $stored, $mime, $sz, $plain['id'], $id);
        $up->execute();
        $up->close();
    }
    return ['id' => $id, 'stored' => $stored, 'title' => $t];
};
$vLoc   = $suggestWith('VidLoc', 'video', '', $mp4('+51.50740-000.12780/', 'Acme<b>'), 'mp4');
$vNone  = $suggestWith('VidNone', 'video', '', $mp4(null), 'mp4');
$vWebm  = $suggestWith('VidWebm', 'video', '', "\x1A\x45\xDF\xA3" . str_repeat("\0", 200), 'webm');
$vPic   = $suggestWith('PicOnly', 'image', '', $png, 'png');
$vLink  = $suggestWith('VidLink', 'video', 'https://www.youtube.com/watch?v=abc', null, 'mp4');
$vSwap  = $suggestWith('VidSwap', 'video', '', $mp4(null), 'mp4');
$vWord  = $suggestWith('VidWord', 'video', '', $mp4('+10.00000+020.00000/'), 'mp4');
$vTrunc = $suggestWith('VidTrunc', 'video', '', substr($mp4('+14.00000+024.00000/'), 0, -60), 'mp4');   // header section cut short
$vBigMoov = $suggestWith('VidBigMoov', 'video', '', $atom('ftyp', 'isom' . pack('N', 512) . 'isomiso2mp41') . pack('N', 8 + 4194304 + 1) . 'moov' . str_repeat("\0", 4194304 + 1), 'mp4');   // header section over the bound
$vUnreadPlant = $suggestWith('VidUnreadPlant', 'video', '', "\x1A\x45\xDF\xA3" . str_repeat("\0", 200), 'webm');
$vPlant = $suggestWith('VidPlant', 'video', '', $mp4('+11.00000+021.00000/'), 'mp4');

$S = "{$M}/suggestions?board={$boardA}";
/** The part of the page that is one suggestion's card. */
$card = static function (string $html, string $title): string {
    foreach (explode('<div class="card mb-3">', $html) as $part) {
        if (str_contains($part, htmlspecialchars($title, ENT_QUOTES, 'UTF-8')) === true) {
            return $part;
        }
    }
    return '';
};

// ===== H. The page =====
echo "H. The manager's Suggestions page\n";
$signInAs($mgrA);
$page = $http('GET', $S);
check('H0 the manager of the board opens the page', $page['status'], 200);
$c = $card($page['body'], $vLoc['title']);
check('H1 a located video: the "Hidden details in this video" box', [str_contains($c, 'Hidden details in this video'), str_contains($c, 'data-hidden-location')], [true, true]);
check('H2 ...with the numbers to five places, west as a minus', [str_contains($c, 'latitude 51.50740'), str_contains($c, 'longitude -0.12780')], [true, true]);
check('H3 ...when it was filmed, the length and the device', [str_contains($c, '2025-06-15 15:06 UTC'), str_contains($c, '7.5 seconds'), str_contains($c, 'Acme')], [true, true, true]);
check('H4 ...the plain warning above Approve', str_contains($c, 'Approving makes this video, including where it was filmed, public on the board.'), true);
check('H5 ...and the tick-box the manager must tick', [str_contains($c, 'name="locationOk"'), str_contains($c, 'I understand the filming location will be public')], [true, true]);
check('H5b ...the warning comes before the Approve button', strpos($c, 'data-hidden-warning') < strpos($c, 'value="approve"'), true);
check('H6 what the file says is escaped (a make of "Acme<b>" cannot add markup)', [str_contains($c, 'Acme&lt;b&gt;'), str_contains($c, 'Acme<b>')], [true, false]);
// 🗺️ D-284 (B7): the map host may appear in ONE place only, the href of the "View this place on a map" link, and nowhere as something
//    the page loads by itself (no picture, script, frame, stylesheet or tile address).
$c = $card($page['body'], $vLoc['title']);
$withoutHref = preg_replace('/<a [^>]*data-hidden-location-map[^>]*>/', '<a>', $c);
check('H7 no map is built and no map company is named anywhere in the page except inside that one link', preg_match('/openstreetmap|maps\.google|google\.com\/maps|bing\.com\/maps|mapbox|tile\./i', (string) $withoutHref), 0);
check('H7b nothing in the card loads from outside by itself (no src, srcset, poster, stylesheet, frame or CSS url pointing at another host)', preg_match('#(src|srcset|poster|data)\s*=\s*["\']?https?://|<link[^>]+https?://|<iframe|url\(\s*["\']?https?://#i', (string) $c), 0);
$c = $card($page['body'], $vNone['title']);
check('H8 a video with no place: the box says none was READ, not that none exist', [str_contains($c, 'No hidden location found'), str_contains($c, 'does not prove there is none')], [true, true]);
check('H9 ...and has no tick-box and no warning', [str_contains($c, 'locationOk'), str_contains($c, 'data-hidden-warning')], [false, false]);
$c = $card($page['body'], $vWebm['title']);
check('H10 a WebM: "No hidden details found" with the plain reason that none were checked', [str_contains($c, 'No hidden details found'), str_contains($c, 'none were checked')], [true, true]);
check('H10b ...and now the plain warning and a tick-box, because a place cannot be ruled out', [str_contains($c, 'This video could not be fully read, so it may hold a filming location. Approving makes whatever it holds public.'), str_contains($c, 'name="locationOk"'), str_contains($c, 'I understand what this video holds will be public')], [true, true, true]);
foreach ([$vTrunc, $vBigMoov] as $unreadable) {
    $c = $card($page['body'], $unreadable['title']);
    check('H10c a video whose header is cut short or too large is treated the same way: warning and tick-box', [str_contains($c, 'data-hidden-unread-warning'), str_contains($c, 'name="locationOk"')], [true, true]);
}
$c = $card($page['body'], $vPic['title']);
check('H11 a picture: no box at all', [$c !== '', str_contains($c, 'data-hidden-details')], [true, false]);
$c = $card($page['body'], $vLink['title']);
check('H12 a video LINK (nothing of ours to read): no box', [$c !== '', str_contains($c, 'data-hidden-details')], [true, false]);
check('H13 the box offers the video itself to open', str_contains($card($page['body'], $vLoc['title']), '/noticeboard/media?f=' . $vLoc['stored']), true);
// Who may not see it.
foreach (['plain' => $plain, 'other' => $other, 'foreign' => $foreign, 'mgrB (manages another board)' => $mgrB] as $label => $who) {
    $signInAs($who);
    $r = $http('GET', $S);
    check("H14 {$label}: 404 and none of the details", [$r['status'], str_contains($r['body'], 'Hidden details in this video'), str_contains($r['body'], '51.50740')], [404, false, false]);
}
@unlink($jar);
$r = $http('GET', $S);
check('H15 signed out: not the page, and none of the details', [$r['status'] === 200, str_contains($r['body'], '51.50740')], [false, false]);
$signInAs($admin);
check('H16 an administrator sees the box too', str_contains($http('GET', $S)['body'], 'data-hidden-location'), true);

// ===== M. The map link (B7, D-284) =====
echo "M. 'View this place on a map'\n";
$signInAs($mgrA);
$page = $http('GET', $S);
$c    = $card($page['body'], $vLoc['title']);
preg_match('/<a ([^>]*data-hidden-location-map[^>]*)>View this place on a map<\/a>/', $c, $mm);
$attrs = $mm[1] ?? '';
check('M1 a located video, maps allowed for this manager: the link is there with its words', $attrs !== '', true);
preg_match('/href="([^"]*)"/', $attrs, $hm);
$href = html_entity_decode($hm[1] ?? '', ENT_QUOTES, 'UTF-8');
check('M2 ...it opens https://www.openstreetmap.org with the two numbers and nothing else of the video or member', $href, 'https://www.openstreetmap.org/?mlat=51.50740&mlon=-0.12780#map=17/51.50740/-0.12780');
check('M3 ...in a new tab, with noopener and noreferrer', [str_contains($attrs, 'target="_blank"'), preg_match('/rel="([^"]*)"/', $attrs, $rm) === 1 && in_array('noopener', explode(' ', $rm[1]), true) && in_array('noreferrer', explode(' ', $rm[1]), true)], [true, true]);
check('M4 ...and the host is in no other attribute or text of the card', substr_count(strtolower($c), 'openstreetmap'), 1);
check('M4b ...no member name, title, e-mail or file name is in the address', [str_contains($href, $vLoc['stored']), str_contains($href, 'VidLoc'), str_contains($href, '@')], [false, false, false]);
foreach ([['picture' => $vPic], ['link' => $vLink], ['video with no place' => $vNone]] as $one) {
    $label = array_key_first($one);
    check("M5 a {$label}: no map link", str_contains($card($page['body'], $one[$label]['title']), 'data-hidden-location-map'), false);
}
check('M5b a video that could not be read (WebM): no map link', str_contains($card($page['body'], $vWebm['title']), 'data-hidden-location-map'), false);
// The rule says no: the installation switches maps off. The numbers stay, the link goes, and the page says no map company is contacted.
$mapKey = 'privacy.outside.memberMap';
$instOrig = (string) $scalar("SELECT settingValue FROM tblSettings WHERE siteID IS NULL AND settingKey = '{$mapKey}'");
$setInstallation = static function (string $value) use ($db, $mapKey): void {
    $st = $db->prepare('UPDATE tblSettings SET settingValue = ? WHERE siteID IS NULL AND settingKey = ?');
    $st->bind_param('ss', $value, $mapKey);
    $st->execute();
    $st->close();
};
check('M5c the premise: the installation holds a maps row to switch off', $instOrig !== '', true);
$setInstallation('no');
$page = $http('GET', $S);
$c    = $card($page['body'], $vLoc['title']);
check('M6 maps switched off by the installation: no link and no host anywhere, the numbers are still shown', [str_contains($c, 'data-hidden-location-map'), preg_match('/openstreetmap/i', $c), str_contains($c, 'latitude 51.50740')], [false, 0, true]);
$setInstallation($instOrig);
$page = $http('GET', $S);
check('M7 setting put back as it was: the link is back (the page asks the rule each time)', str_contains($card($page['body'], $vLoc['title']), 'data-hidden-location-map'), true);
// The organisation switches maps off.
$db->query("DELETE FROM tblSettings WHERE siteID = {$siteId} AND settingKey = '{$mapKey}'");
$db->query("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue) VALUES ({$siteId}, '{$mapKey}', 'no', 'no')");
$page = $http('GET', $S);
check('M8 maps switched off by the organisation: no link', str_contains($card($page['body'], $vLoc['title']), 'data-hidden-location-map'), false);
$db->query("DELETE FROM tblSettings WHERE siteID = {$siteId} AND settingKey = '{$mapKey}'");
// The page asks the rule: the rule planted out (in the copy) shows the link although maps are off.
$sf = $child . $sep . 'web' . $sep . '_apps' . $sep . 'noticeboard' . $sep . 'manage' . $sep . 'suggestions.php';
$sorig = (string) file_get_contents($sf);
$sneedle = 'OutsideServices::allowsVideoPlaceLink() === true';
check('M9 the premise: the page asks the rule', str_contains($sorig, $sneedle), true);
file_put_contents($sf, str_replace($sneedle, 'true', $sorig));
$setInstallation('no');
$page = $http('GET', $S);
check('M10 with the rule planted out and maps off, the link shows (the test can fail)', str_contains($card($page['body'], $vLoc['title']), 'data-hidden-location-map'), true);
file_put_contents($sf, $sorig);
check('M11 restored byte-for-byte', md5((string) file_get_contents($sf)), md5($sorig));
$page = $http('GET', $S);
check('M12 restored: maps off, no link again', str_contains($card($page['body'], $vLoc['title']), 'data-hidden-location-map'), false);
$setInstallation($instOrig);

// ===== A. Approval =====
echo "A. Approving\n";
$signInAs($mgrA);
$approve = static function (array $s, array $extra = []) use ($post, $S, $boardA, $row): array {
    return $post('/noticeboard/manage/suggestions', array_merge(['board' => (string) $boardA, 'posterID' => (string) $s['id'], 'revision' => '1', 'action' => 'approve'], $extra), true, $S);
};
$r = $approve($vLoc);
$now = $row($vLoc['id']);
check('A1 a located video: approval refused without the tick, and it is still waiting and still a draft', [$now['suggestState'], (int) $now['isDraft']], ['waiting', 1]);
check('A2 ...the manager is told why, in plain words', str_contains($r['after'], 'This video holds the place it was filmed'), true);
check('A2b ...and its file is still private (pending)', (int) $db->query("SELECT isPending FROM tblNoticeboardUploads WHERE storedName = '{$vLoc['stored']}'")->fetch_assoc()['isPending'], 1);
foreach (['0', 'yes', 'on', ''] as $odd) {
    $approve($vLoc, ['locationOk' => $odd]);
}
check('A3 a tick that is not exactly "1" does not count', $row($vLoc['id'])['suggestState'], 'waiting');
$approve($vLoc, ['locationOk' => '1']);
$now = $row($vLoc['id']);
check('A4 with the tick: approved, live, no longer a suggestion', [$now['suggestState'], (int) $now['isDraft']], [null, 0]);
check('A4b ...and its file is public now', (int) $db->query("SELECT isPending FROM tblNoticeboardUploads WHERE storedName = '{$vLoc['stored']}'")->fetch_assoc()['isPending'], 0);
$approve($vNone);
check('A5 a video with no place approves without any tick', $row($vNone['id'])['suggestState'], null);
$approve($vPic);
check('A6 a picture approves without any tick', $row($vPic['id'])['suggestState'], null);
$approve($vLink);
check('A7 a video link approves without any tick', $row($vLink['id'])['suggestState'], null);
$r = $approve($vWebm);
check('A8 a WebM (not read) is refused without the tick, in the plain words, and stays waiting', [$row($vWebm['id'])['suggestState'], str_contains($r['after'], 'This video could not be fully read, so it may hold a filming location. Approving makes whatever it holds public.')], ['waiting', true]);
$approve($vWebm, ['locationOk' => '1']);
check('A8b ...and approves with it', $row($vWebm['id'])['suggestState'], null);
foreach ([$vTrunc, $vBigMoov] as $k => $unreadable) {
    $approve($unreadable);
    check('A8c a video header cut short / over the size bound (' . $k . ') is refused without the tick', $row($unreadable['id'])['suggestState'], 'waiting');
    $approve($unreadable, ['locationOk' => '1']);
    check('A8d ...and approves with it (' . $k . ')', $row($unreadable['id'])['suggestState'], null);
}
// The refusal is the server's: the file is swapped for a located one AFTER the manager's page was drawn, no tick posted.
$signInAs($mgrA);
$http('GET', $S);
file_put_contents($upDir . $sep . $vSwap['stored'], $mp4('+33.00000+044.00000/'));
$approve($vSwap);
check('A9 a file that gained a place after the page was drawn is still refused (judged under the lock, from the file as it is now)', $row($vSwap['id'])['suggestState'], 'waiting');
// The word posted by a hand-made request without ever loading the page.
$signInAs($mgrA);
$approve($vWord);
check('A10 a hand-made post that never loaded the page is refused the same way', $row($vWord['id'])['suggestState'], 'waiting');

// ===== Q. Planting the refusal out =====
echo "Q. The server-side refusal is what stops it (planted out, then restored)\n";
$copyFile = $child . $sep . 'web' . $sep . '_core' . $sep . 'NoticeboardSuggestions.php';
$orig = (string) file_get_contents($copyFile);
$needle = "if (\$locationAccepted === false) {";
check('Q0 the premise: the refusal is in the copy of the file', str_contains($orig, $needle), true);
file_put_contents($copyFile, str_replace($needle, "if (false && \$locationAccepted === false) {", $orig));
$signInAs($mgrA);
$approve($vPlant);
check('Q1 with the refusal switched off, an untick approval of a located video goes through (the test can fail)', $row($vPlant['id'])['suggestState'], null);
file_put_contents($copyFile, $orig);
check('Q2 restored byte-for-byte', md5((string) file_get_contents($copyFile)), md5($orig));
$vAgain = $suggestWith('VidAgain', 'video', '', $mp4('+12.00000+022.00000/'), 'mp4');
$signInAs($mgrA);
$approve($vAgain);
check('Q3 restored: refused again', $row($vAgain['id'])['suggestState'], 'waiting');
// The second branch: a video that could not be read. Planted out alone, an unread video goes through untick.
$needle2 = "if (\$hid['needsTick'] === true) {";
check('Q4 the premise: the unread-video refusal is in the copy of the file', str_contains($orig, $needle2), true);
file_put_contents($copyFile, str_replace($needle2, "if (false && \$hid['needsTick'] === true) {", $orig));
$signInAs($mgrA);
$approve($vUnreadPlant);
check('Q5 with the unread-video refusal switched off, an untick approval goes through (the test can fail)', $row($vUnreadPlant['id'])['suggestState'], null);
file_put_contents($copyFile, $orig);
check('Q6 restored byte-for-byte', md5((string) file_get_contents($copyFile)), md5($orig));
$vUnreadAgain = $suggestWith('VidUnreadAgain', 'video', '', "\x1A\x45\xDF\xA3" . str_repeat("\0", 200), 'webm');
$signInAs($mgrA);
$approve($vUnreadAgain);
check('Q7 restored: an unread video is refused again', $row($vUnreadAgain['id'])['suggestState'], 'waiting');

$log = is_file($phpLog) === true ? (string) file_get_contents($phpLog) : '';
$own = array_values(array_filter(explode("\n", $log), static fn (string $l): bool => preg_match('/PHP (Warning|Notice|Fatal|Deprecated|Parse)/', $l) === 1 && preg_match('#noticeboard|Noticeboard|VideoMetadata#', $l) === 1));
check('Z no PHP warning, notice or error was logged by a noticeboard file or the reader during the run', $own, []);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
