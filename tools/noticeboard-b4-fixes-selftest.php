<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-b4-fixes-selftest.php
 *
 * Fixes from the independent check of noticeboard batch B4 (#1257, D-274, D-275, D-281), over HTTP against a real database:
 *   W  /noticeboard/website lists only what the viewer may see: never somebody's unapproved suggestion, a draft or a restricted
 *      board's notice to a person who cannot manage it; a posted tick on one is refused (the page AND the manager's own save).
 *   V  a video FILE is accepted on a suggestion as D-283 says (a link works too), and the rule and limit are asked BEFORE any file is stored.
 *   M  a pending picture is served only to its sender and its board's managers: 404 to another member, a signed-out visitor and
 *      another organisation's member; 200 once approved.
 *   P  the four B4 pages (suggest, manage/suggestions, manage/rules, alerts): who is let in, the form token, a sent-back
 *      suggestion editable and resendable by its own member only.
 *   X  a suggestion a manager removed is still in the member's data copy, marked as removed.
 *
 * WHAT IT CANNOT DO: run JavaScript, or send real mail or push. One web worker, so no two presses at once.
 * Usage: SELFTEST_DB_NAME=selftest_b4fix php tools/noticeboard-b4-fixes-selftest.php   Refuses, never skips.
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
$child = sys_get_temp_dir() . $sep . 'nb-b4fix-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/noticeboard-b4-fixes-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/noticeboard-b4-fixes-selftest.php for ONE run. Test only.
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

$port     = 9750 + random_int(0, 30);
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

// ===== W. The website page =====
echo "W. /noticeboard/website shows only what the viewer may see\n";
$liveA = $putFull(['title' => 'WebLive', 'board' => $boardA]);
$draftA = $putFull(['title' => 'WebDraft', 'board' => $boardA, 'draft' => 1]);
$sugA  = $putFull(['title' => 'WebSuggestion', 'board' => $boardA, 'draft' => 1, 'state' => 'waiting', 'by' => $plain['id']]);
$liveC = $putFull(['title' => 'WebRestricted', 'board' => $boardC]);
$liveB = $putFull(['title' => 'WebOtherBoard', 'board' => $boardB]);
$W = '/noticeboard/website';
$sees = static function (array $who) use ($signInAs, $http, $titleOf, $W): array {
    $signInAs($who);
    $r = $http('GET', $W);
    $out = ['status' => $r['status']];
    foreach (['WebLive', 'WebDraft', 'WebSuggestion', 'WebRestricted', 'WebOtherBoard'] as $t) {
        $out[$t] = str_contains($r['body'], $titleOf($t));
    }
    return $out;
};
$m = $sees($plain);
check('W1 a member sees a live notice of an open board', [$m['status'], $m['WebLive'], $m['WebOtherBoard']], [200, true, true]);
check('W2 ...but not a draft, a suggestion (not even their own) or a restricted board\'s notice', [$m['WebDraft'], $m['WebSuggestion'], $m['WebRestricted']], [false, false, false]);
$o = $sees($other);
check('W3 another member cannot read the first member\'s unapproved suggestion\'s title', $o['WebSuggestion'], false);
$a = $sees($mgrA);
check('W4 the manager of board A sees A\'s draft but not the suggestion, nor a board they do not manage that is restricted', [$a['WebLive'], $a['WebDraft'], $a['WebSuggestion'], $a['WebRestricted']], [true, true, false, false]);
$p = $sees($pub);
check('W5 a publisher who manages nothing sees live notices only', [$p['WebLive'], $p['WebDraft'], $p['WebSuggestion'], $p['WebRestricted']], [true, false, false, false]);
$ad = $sees($admin);
check('W6 an administrator sees drafts and the restricted board, still not a suggestion', [$ad['WebDraft'], $ad['WebRestricted'], $ad['WebSuggestion']], [true, true, false]);

// A tick on a suggestion, a draft they cannot see and a restricted notice is refused for the publisher; a live one works.
$signInAs($pub);
$tick = static function (int $id) use ($post, $W): void {
    $post($W, ['posterID' => (string) $id, 'websiteFields' => '1', 'showOnWebsite' => '1'], true, $W);
};
$tick($sugA);
$tick($draftA);
$tick($liveC);
check('W7 a publisher\'s tick on a suggestion, an unseen draft and a restricted notice changes nothing', [(int) $row($sugA)['showOnWebsite'], (int) $row($draftA)['showOnWebsite'], (int) $row($liveC)['showOnWebsite']], [0, 0, 0]);
$tick($liveA);
check('W8 ...while the same tick on a live notice of an open board is saved', (int) $row($liveA)['showOnWebsite'], 1);
// The manager's own save (manage/act) refuses a suggestion too, even for an administrator.
$signInAs($admin);
$post('/noticeboard/manage/act', ['board' => (string) $boardA, 'notice' => (string) $sugA, 'do' => 'save', 'websiteDrawn' => '1', 'website' => '1'], true, $M . "/board?board={$boardA}");
check('W9 the manager\'s save cannot put a suggestion on the public website', (int) $row($sugA)['showOnWebsite'], 0);

// ===== M. A pending picture =====
echo "M. A pending picture is private\n";
$uploadDir = $webDir . $sep . '_uploads' . $sep . 'noticeboard';
@mkdir($uploadDir, 0700, true);
$pending  = bin2hex(random_bytes(16)) . '.png';
$approved = bin2hex(random_bytes(16)) . '.png';
foreach ([$pending, $approved] as $f) {
    file_put_contents($uploadDir . $sep . $f, $png);
}
$sugM = $putFull(['title' => 'MediaSuggestion', 'board' => $boardA, 'draft' => 1, 'state' => 'waiting', 'by' => $plain['id']]);
$ins = $db->prepare("INSERT INTO tblNoticeboardUploads (siteID, posterID, storedName, mimeType, fileSize, createdByID, isPending) VALUES (?, ?, ?, 'image/png', ?, ?, ?)");
$sz = strlen($png);
foreach ([[$pending, 1], [$approved, 0]] as [$name, $isP]) {
    $ins->bind_param('iisiii', $siteId, $sugM, $name, $sz, $plain['id'], $isP);
    $ins->execute();
}
$ins->close();
$media = static fn (string $f): int => $http('GET', '/noticeboard/media?f=' . $f)['status'];
$asWho = static function (?array $who, string $f) use ($signInAs, $media, $jar): int {
    if ($who === null) {
        @unlink($jar);
    } else {
        $signInAs($who);
    }
    return $media($f);
};
check('M1 the sender can fetch their pending picture', $asWho($plain, $pending), 200);
check('M2 the manager of that board can', $asWho($mgrA, $pending), 200);
check('M3 an administrator can', $asWho($admin, $pending), 200);
check('M4 another member gets the same 404 an unknown file gets', [$asWho($other, $pending), $asWho($other, bin2hex(random_bytes(16)) . '.png')], [404, 404]);
check('M5 the manager of ANOTHER board gets 404', $asWho($mgrB, $pending), 404);
check('M6 a signed-out visitor gets 404', $asWho(null, $pending), 404);
check('M7 a member of another organisation does not get it', $asWho($foreign, $pending) === 200, false);
// D-285: approved is no longer "open to anybody who has the name". A signed-out visitor now gets the same 404; the file's
// own notice's SHARE LINK (a token in the address) opens it again. (Who may fetch what is tested in full by
// tools/noticeboard-media-access-selftest.php.)
check('M8 an approved (not pending) picture is NOT open to a signed-out visitor any more (404)', $asWho(null, $approved), 404);
$shareTok = bin2hex(random_bytes(24));
$q("UPDATE tblNoticeboardPosters SET mediaShareToken = '{$shareTok}', mediaType = 'image', mediaUrl = '/noticeboard/media?f={$approved}' WHERE posterID = {$sugM}");
@unlink($jar);
check('M8b ...but with that notice\'s share link it is open to a signed-out visitor', $http('GET', '/noticeboard/media?f=' . $approved . '&token=' . $shareTok)['status'], 200);
$q("UPDATE tblNoticeboardPosters SET mediaUrl = '/noticeboard/media?f={$pending}' WHERE posterID = {$sugM}");
check('M8c ...and a link on a notice that names a PENDING file does not open that file', $http('GET', '/noticeboard/media?f=' . $pending . '&token=' . $shareTok)['status'], 404);
$q("UPDATE tblNoticeboardPosters SET mediaShareToken = NULL WHERE posterID = {$sugM}");

// ===== P. The four pages =====
echo "P. The pages and their rules\n";
$S = '/noticeboard/suggest';
$q("DELETE FROM tblNoticeboardPosters WHERE suggestedByID = {$plain['id']}");
$q("DELETE FROM tblNoticeboardUploads WHERE createdByID = {$plain['id']}");
$suggestFields = static fn (string $title): array => ['board' => (string) $boardA, 'title' => $title, 'schedule' => 'once', 'date' => date('Y-m-d', strtotime('+30 days')), 'time' => '19:00', 'category' => 'Community', 'location' => 'Hall', 'details' => 'Come along'];
$countMine = static fn (): int => (int) $scalar("SELECT COUNT(*) FROM tblNoticeboardPosters WHERE suggestedByID = {$plain['id']} AND isDeleted = 0");
$uploadsMine = static fn (): int => (int) $scalar("SELECT COUNT(*) FROM tblNoticeboardUploads WHERE createdByID = {$plain['id']}");
$filesOnDisk = static fn (): int => count(glob($uploadDir . $sep . '*') ?: []);

@unlink($jar);
check('P1 a signed-out visitor is sent to sign in', $http('GET', "{$S}?board={$boardA}")['status'], 302);
$signInAs($foreign);
check('P2 a member of another organisation does not get the suggest page', $http('GET', "{$S}?board={$boardA}")['status'] === 200, false);
$signInAs($plain);
$pg = $http('GET', "{$S}?board={$boardA}");
check('P3 a member gets the form, which accepts pictures and video files (D-283)', [$pg['status'], str_contains($pg['body'], 'name="media"'), str_contains($pg['body'], 'video/mp4')], [200, true, true]);
$t1 = $post($S, $suggestFields('Pt one'), false);
check('P4 a post without the form token creates nothing', $countMine(), 0);
$post($S, $suggestFields('Pt one'), true, "{$S}?board={$boardA}");
$one = $db->query("SELECT * FROM tblNoticeboardPosters WHERE suggestedByID = {$plain['id']} ORDER BY posterID DESC LIMIT 1")->fetch_assoc() ?? [];
check('P5 a suggestion is saved as a waiting draft of that member', [(int) ($one['isDraft'] ?? 0), $one['suggestState'] ?? '', (int) ($one['boardID'] ?? 0)], [1, 'waiting', $boardA]);

// V. a video file is refused; a link is not
$mp4 = $child . $sep . 'clip.mp4';
file_put_contents($mp4, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 2000));
$finfo = finfo_open(FILEINFO_MIME_TYPE);
check('V0 premise: the sample file is seen as a video', str_starts_with((string) finfo_file($finfo, $mp4), 'video/'), true);
$before = [$countMine(), $uploadsMine(), $filesOnDisk()];
$f = $suggestFields('Pt video');
$f['media'] = new CURLFile($mp4, 'video/mp4', 'clip.mp4');
$r = $post($S, $f, true, "{$S}?board={$boardA}");
check('V1 a video file is accepted (D-283): one suggestion, one upload row', [$countMine(), $uploadsMine()], [$before[0] + 1, $before[1] + 1]);
check('V2 ...and it is not refused with the old video wording', str_contains($r['after'], 'video file cannot be sent'), false);
$before = [$countMine(), $uploadsMine(), $filesOnDisk()];
$f = $suggestFields('Pt link');
$f['video'] = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
$post($S, $f, true, "{$S}?board={$boardA}");
check('V3 a YouTube link is accepted', $countMine(), $before[0] + 1);
$pngFile = $child . $sep . 'pic.png';
file_put_contents($pngFile, $png);
$f = $suggestFields('Pt picture');
$f['media'] = new CURLFile($pngFile, 'image/png', 'pic.png');
$post($S, $f, true, "{$S}?board={$boardA}");
check('V4 the picture is kept as a PENDING upload beside the video one (D-283)', [(int) $scalar("SELECT COUNT(*) FROM tblNoticeboardUploads WHERE createdByID = {$plain['id']} AND isPending = 1")], [2]);

// Fix 9: rule and limit BEFORE a file is stored
$q("UPDATE tblNoticeboardPosters SET suggestState = 'waiting' WHERE suggestedByID = {$plain['id']} AND suggestState IS NOT NULL");
while ($countMine() < 5) {
    $putFull(['title' => 'Filler', 'board' => $boardA, 'draft' => 1, 'state' => 'waiting', 'by' => $plain['id']]);
}
$before = [$countMine(), $uploadsMine(), $filesOnDisk()];
$f = $suggestFields('Pt over limit');
$f['media'] = new CURLFile($pngFile, 'image/png', 'pic.png');
$r = $post($S, $f, true, "{$S}?board={$boardA}");
check('V5 at the limit of waiting suggestions: nothing is stored (no row, no upload row, no file)', [$countMine(), $uploadsMine(), $filesOnDisk()], $before);
check('V6 ...and the member is told the limit', str_contains($r['after'], 'suggestions waiting'), true);
$q("DELETE FROM tblNoticeboardPosters WHERE suggestedByID = {$plain['id']}");
$q("DELETE FROM tblNoticeboardUploads WHERE createdByID = {$plain['id']}");
foreach (glob($uploadDir . $sep . '*') ?: [] as $leftover) {
    if (basename($leftover) !== $pending && basename($leftover) !== $approved) {
        @unlink($leftover);
    }
}
// Nothing outside can tell "refused before storing" from "stored, then discarded after the refusal" (the page discards a stored file
// when the save is refused), so the ORDER is pinned as text: the whole condition, then the file.
$pageText = (string) file_get_contents($repo . $sep . 'web' . $sep . '_apps' . $sep . 'noticeboard' . $sep . 'suggest.php');
$posRule  = strpos($pageText, "if (\$notNow !== '') {");
$posStore = strpos($pageText, 'NoticeboardSuggestions::acceptFile(');
check('V5b the rule and limit are asked (live, not switched off) BEFORE the file is stored', $posRule !== false && $posStore !== false && $posRule < $posStore && str_contains($pageText, 'whyNotSendNow('), true);
$q("UPDATE tblSettings SET settingValue = 'nobody' WHERE settingKey = 'noticeboard.suggestRule' AND siteID IS NULL");
$before = [$countMine(), $uploadsMine(), $filesOnDisk()];
$f = $suggestFields('Pt rule off');
$f['media'] = new CURLFile($pngFile, 'image/png', 'pic.png');
$post($S, $f, true, "{$S}?board={$boardA}");
check('V7 when members may not suggest: nothing is stored, file included', [$countMine(), $uploadsMine(), $filesOnDisk()], $before);
$q("UPDATE tblSettings SET settingValue = 'members' WHERE settingKey = 'noticeboard.suggestRule' AND siteID IS NULL");

// The manager's page
$sg = $putFull(['title' => 'PgSuggestion', 'board' => $boardA, 'draft' => 1, 'state' => 'waiting', 'by' => $plain['id']]);
$SG = "/noticeboard/manage/suggestions?board={$boardA}";
@unlink($jar);
check('P6 suggestions page: a signed-out visitor is sent to sign in', $http('GET', $SG)['status'], 302);
$st = [];
foreach (['plain' => $plain, 'other' => $other, 'mgrB' => $mgrB, 'mgrA' => $mgrA, 'admin' => $admin] as $k => $w) {
    $signInAs($w);
    $st[$k] = $http('GET', $SG)['status'];
}
check('P7 suggestions page: members and another board\'s manager get 404, the board\'s manager and an administrator 200', $st, ['plain' => 404, 'other' => 404, 'mgrB' => 404, 'mgrA' => 200, 'admin' => 200]);
$signInAs($plain);
$post('/noticeboard/manage/suggestions', ['board' => (string) $boardA, 'posterID' => (string) $sg, 'revision' => '1', 'action' => 'approve'], true, '/');
check('P8 the suggesting member cannot approve their own suggestion', [(int) $row($sg)['isDraft'], $row($sg)['suggestState']], [1, 'waiting']);
$signInAs($mgrA);
$post('/noticeboard/manage/suggestions', ['board' => (string) $boardA, 'posterID' => (string) $sg, 'revision' => '1', 'action' => 'approve'], false);
check('P9 an approval without the form token changes nothing', [(int) $row($sg)['isDraft'], $row($sg)['suggestState']], [1, 'waiting']);
$post('/noticeboard/manage/suggestions', ['board' => (string) $boardA, 'posterID' => (string) $sg, 'revision' => '1', 'action' => 'return', 'note' => ''], true, $SG);
check('P10 sending back with no note is refused', $row($sg)['suggestState'], 'waiting');
$post('/noticeboard/manage/suggestions', ['board' => (string) $boardA, 'posterID' => (string) $sg, 'revision' => '1', 'action' => 'return', 'note' => 'Please add a time'], true, $SG);
check('P11 sending back with a note works', [$row($sg)['suggestState'], $row($sg)['suggestNote']], ['returned', 'Please add a time']);
// the member edits and resends; nobody else can
$signInAs($other);
$pg = $http('GET', "{$S}?board={$boardA}&notice={$sg}");
check('P12 another member opening the sent-back suggestion\'s edit link sees none of it', str_contains($pg['body'], $titleOf('PgSuggestion')), false);
$f = $suggestFields('Hijacked');
$f += ['posterID' => (string) $sg, 'revision' => (string) $row($sg)['revision']];
$post($S, $f, true, "{$S}?board={$boardA}");
check('P13 another member cannot resend it', [$row($sg)['title'], $row($sg)['suggestState']], [$titleOf('PgSuggestion'), 'returned']);
$signInAs($plain);
$pg = $http('GET', "{$S}?board={$boardA}&notice={$sg}");
check('P14 its own member sees it prefilled', str_contains($pg['body'], $titleOf('PgSuggestion')), true);
$f = $suggestFields('PgSuggestion resent');
$f += ['posterID' => (string) $sg, 'revision' => (string) $row($sg)['revision']];
$post($S, $f, true, "{$S}?board={$boardA}");
check('P15 its own member can change it and send it again', [$row($sg)['title'], $row($sg)['suggestState']], ['PgSuggestion resent', 'waiting']);
$signInAs($mgrA);
$post('/noticeboard/manage/suggestions', ['board' => (string) $boardA, 'posterID' => (string) $sg, 'revision' => (string) $row($sg)['revision'], 'action' => 'approve'], true, $SG);
check('P16 the board\'s manager approves it: it is an ordinary notice, no longer a suggestion', [(int) $row($sg)['isDraft'], $row($sg)['suggestState']], [0, null]);

// rules page
$RU = '/noticeboard/manage/rules';
@unlink($jar);
$rs = [];
check('P17 rules page: signed out is sent to sign in', $http('GET', $RU)['status'], 302);
foreach (['plain' => $plain, 'mgrA' => $mgrA, 'admin' => $admin] as $k => $w) {
    $signInAs($w);
    $rs[$k] = $http('GET', $RU)['status'];
}
check('P18 rules page: only an administrator gets it', $rs, ['plain' => 404, 'mgrA' => 404, 'admin' => 200]);
$ruleNow = static fn (): string => (string) ($scalar("SELECT settingValue FROM tblSettings WHERE settingKey = 'noticeboard.suggestRule' AND siteID = {$siteId}") ?? 'none');
$signInAs($mgrA);
$post($RU, ['card' => 'org-rule', 'rule' => 'nobody'], true, '/');
check('P19 a board manager\'s post to the rules page changes nothing', $ruleNow(), 'none');
$signInAs($admin);
$post($RU, ['card' => 'org-rule', 'rule' => 'nobody'], false);
check('P20 an administrator\'s post without the form token changes nothing', $ruleNow(), 'none');
$post($RU, ['card' => 'org-rule', 'rule' => 'nobody'], true, $RU);
check('P21 ...with the token, the organisation\'s own rule is saved', $ruleNow(), 'nobody');
$q("DELETE FROM tblSettings WHERE settingKey = 'noticeboard.suggestRule' AND siteID = {$siteId}");

// alerts page
$AL = '/noticeboard/alerts';
$alertRows = static fn (int $uid): int => (int) $scalar("SELECT COUNT(*) FROM tblNoticeboardAlerts WHERE userID = {$uid}");
$alertFields = ['board' => (string) $boardA, "nbAlertDrawn[{$boardA}]" => '1', "nbAlertEmail[{$boardA}]" => '1'];
@unlink($jar);
check('P22 alerts: a GET is a 404 and a signed-out post is sent to sign in', [$http('POST', $AL, $alertFields)['status']], [302]);
$signInAs($plain);
check('P23 alerts: a GET is a 404', $http('GET', $AL)['status'], 404);
$post($AL, $alertFields, false);
check('P24 alerts: a post without the form token saves nothing', $alertRows($plain['id']), 0);
$post($AL, $alertFields, true, '/');
check('P25 alerts: with the token the member\'s choice is saved', $alertRows($plain['id']), 1);
$signInAs($foreign);
$post($AL, $alertFields, true, '/');
check('P26 alerts: a member of another organisation cannot opt in to this organisation\'s board', $alertRows($foreign['id']), 0);

// ===== S. The board's own save cannot publish a suggestion =====
echo "S. The board's save address and a member's suggestion\n";
$apiPost = static function (array $payload) use ($signInAs, $http, $tokenOn): array {
    $tok = $tokenOn($http('GET', '/noticeboard')['body']);
    $h = curl_init('http://127.0.0.1:' . $GLOBALS['port'] . '/api/noticeboard/save');
    curl_setopt_array($h, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $tok],
        CURLOPT_POSTFIELDS => json_encode($payload), CURLOPT_COOKIEJAR => $GLOBALS['jar'], CURLOPT_COOKIEFILE => $GLOBALS['jar'],
    ]);
    $raw = (string) curl_exec($h);
    return ['status' => (int) curl_getinfo($h, CURLINFO_HTTP_CODE), 'json' => json_decode($raw, true)];
};
$q("DELETE FROM tblNoticeboardUploads WHERE storedName LIKE 'sv%'");
$sugS = $putFull(['title' => 'SaveSuggestion', 'board' => $boardA, 'draft' => 1, 'state' => 'waiting', 'by' => $plain['id']]);
$pendS = 'sv' . bin2hex(random_bytes(15)) . '.png';
$q("INSERT INTO tblNoticeboardUploads (siteID, posterID, storedName, mimeType, fileSize, createdByID, isPending) VALUES ({$siteId}, {$sugS}, '{$pendS}', 'image/png', 10, {$plain['id']}, 1)");
$signInAs($mgrA);
$r = $apiPost(['board' => $boardA, 'poster' => ['id' => 'p' . $sugS, 'revision' => (int) $row($sugS)['revision'], 'draft' => false, 'title' => $titleOf('SaveSuggestion')]]);
$after = $row($sugS);
check('S1 a manager posting draft:false for a suggestion is refused with 422', $r['status'], 422);
check('S2 ...and the suggestion is unchanged: still a draft, still waiting, picture still pending', [(int) $after['isDraft'], $after['suggestState'], (int) $after['revision'], (int) $scalar("SELECT isPending FROM tblNoticeboardUploads WHERE storedName = '{$pendS}'")], [1, 'waiting', 1, 1]);
$ordD = $putFull(['title' => 'SaveOrdinaryDraft', 'board' => $boardA, 'draft' => 1]);
$r = $apiPost(['board' => $boardA, 'poster' => ['id' => 'p' . $ordD, 'revision' => (int) $row($ordD)['revision'], 'draft' => false, 'title' => $titleOf('SaveOrdinaryDraft')]]);
check('S3 the same post publishes an ordinary draft', [$r['status'], (int) $row($ordD)['isDraft']], [200, 0]);
$r = $apiPost(['board' => $boardA, 'remove' => 'p' . $sugS, 'revision' => (int) $row($sugS)['revision']]);
check('S4 removing a suggestion through the save address is still allowed', [$r['status'], (int) $row($sugS)['isDeleted']], [200, 1]);

// ===== X. The data copy =====
echo "X. A removed suggestion is still in the member's data copy\n";
$gone = $putFull(['title' => 'RemovedSuggestion', 'board' => $boardA, 'draft' => 1, 'state' => 'waiting', 'by' => $plain['id']]);
$q("UPDATE tblNoticeboardPosters SET isDeleted = 1 WHERE posterID = {$gone}");
$signInAs($plain);
$exp = $http('GET', '/account/data-export');
$json = json_decode($exp['body'], true);
$findKey = static function ($node, string $key) use (&$findKey) {
    if (is_array($node) === false) {
        return null;
    }
    if (array_key_exists($key, $node) === true) {
        return $node[$key];
    }
    foreach ($node as $child) {
        $got = $findKey($child, $key);
        if ($got !== null) {
            return $got;
        }
    }
    return null;
};
$mine = $findKey($json, 'noticesYouSuggested') ?? [];
$found = array_values(array_filter($mine, static fn ($r): bool => is_array($r) && ($r['title'] ?? '') === $titleOf('RemovedSuggestion')));
check('X1 the data copy lists a suggestion a manager removed, marked as removed', [count($found), (int) ($found[0]['removedByManager'] ?? 0)], [1, 1]);

// The log must hold no PHP fault.
$log = is_file($phpLog) === true ? (string) file_get_contents($phpLog) : '';
// Only a fault in the noticeboard's own files counts: the test mail service is not set up (so "the e-mail to managers stopped" is
// expected, and is the never-throws path) and the dashboard has an older warning of its own.
$own = array_values(array_filter(explode("\n", $log), static fn (string $l): bool => preg_match('/PHP (Warning|Notice|Fatal|Deprecated|Parse)/', $l) === 1 && preg_match('#noticeboard|Noticeboard#', $l) === 1));
check('Z no PHP warning, notice or error was logged by a noticeboard file during the run', $own, []);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
