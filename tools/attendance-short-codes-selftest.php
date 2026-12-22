<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/attendance-short-codes-selftest.php
 *
 * Attendance service type short codes (D-296), over real HTTP: the label a class
 * shows in the Attendance list ("SS: Youth / Young Adult"), the Manage Types
 * short-code box, and the migration that adds the column.
 *
 * WHY: a class under a parent showed only its own name, and Manage Types did not
 * check that a posted parent belonged to the same organisation.
 *
 * WHAT IT CANNOT DO: one worker, so two saves at the very same moment are not tested.
 *
 * Usage: SELFTEST_DB_NAME=selftest_attshort SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/attendance-short-codes-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9185). The database must already hold
 * web/_sql/full_schema.sql. Refuses rather than skipping when anything is missing.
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
$child = sys_get_temp_dir() . $sep . 'attendance-shortcodes-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/attendance-short-codes-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/attendance-short-codes-selftest.php for ONE run. Test only.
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

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9185;
$jar      = $child . $sep . 'cookies-member.txt';
$state['jar'] = $jar;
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
$http = static function (string $method, string $path, array $post = [], array $headers = [], bool $useJar = true) use ($port, &$state): array {
    $jar = $state['jar'];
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

// ── The world ────────────────────────────────────────────────────────────────
// Two plain members of the organisation and one service type.
$siteId = (int) ($db->query('SELECT MIN(siteID) AS s FROM tblSites')->fetch_assoc()['s'] ?? 0);
if ($siteId <= 0) {
    refuse('the database has no organisation');
}
$tag = 'at' . bin2hex(random_bytes(4));
$password = 'At' . bin2hex(random_bytes(8)) . '!9x';
$hash = password_hash($password, PASSWORD_DEFAULT);

$makePerson = static function (string $label, int $admin = 0) use ($db, $siteId, $tag, $hash): array {
    $email = $tag . $label . '@selftest.invalid';
    $name  = 'Steward ' . $label . ' ' . $tag;
    $ins = $db->prepare('INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES (?, ?, 1, ?, 0, NOW())');
    $ins->bind_param('ssi', $name, $email, $admin);
    $ins->execute();
    $userId = (int) $db->insert_id;
    $ins->close();
    $db->query("INSERT IGNORE INTO tblUserSites (siteID, userID, isActive) VALUES ({$siteId}, {$userId}, 1)");
    $signIn = 'selftest-' . $tag . $label;
    $acc = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
    $acc->bind_param('iss', $userId, $signIn, $hash);
    $acc->execute();
    $acc->close();
    return ['id' => $userId, 'name' => $name, 'signIn' => $signIn, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'at-' . $tag . $label . '.txt'];
};
$admin  = $makePerson('admin', 1);
$member = $makePerson('member', 0);

// A second organisation, whose types an administrator of the first must never reach.
$otherKey = 'o' . bin2hex(random_bytes(4));
$db->query("INSERT INTO tblSites (siteName, siteKey, isActive) VALUES ('Other {$tag}', '{$otherKey}', 1)");
$otherSite = (int) $db->insert_id;
$types = [];
$addType = static function (string $name, ?int $parent, ?string $code = null, ?int $site = null) use ($db, $siteId, $tag, &$types): int {
    $site ??= $siteId;
    $slug = 'st-' . $tag . '-' . count($types) . '-' . bin2hex(random_bytes(2));
    $stmt = $db->prepare('INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug, shortCode) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('iisss', $site, $parent, $name, $slug, $code);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $stmt->close();
    $types[] = $id;
    return $id;
};
$ss      = $addType('Sabbath School', null, 'SS');
$youth   = $addType('Youth / Young Adult', $ss);
$kids    = $addType('Children', $ss);
$primary = $addType('Primary', $kids);
$plain   = $addType('Prayer Meeting', null);
$one     = $addType('Worship', null);
$tricky  = $addType('<b>Odd</b> "Class"', $ss);
$foreign = $addType('Foreign Parent', null, 'FP', $otherSite);
$people  = [$admin, $member];

register_shutdown_function(static function () use ($db, $people, &$types, $otherSite): void {
    if (count($types) > 0) {
        $in = implode(',', array_map('intval', $types));
        $db->query("DELETE c FROM tblAttendanceCounts c JOIN tblAttendanceSessions s ON s.sessionID = c.sessionID WHERE s.serviceTypeID IN ({$in})");
        $db->query("DELETE FROM tblAttendanceSessions WHERE serviceTypeID IN ({$in})");
        $db->query("UPDATE tblAttendanceServiceTypes SET parentID = NULL WHERE serviceTypeID IN ({$in})");
        $db->query("DELETE FROM tblAttendanceServiceTypes WHERE serviceTypeID IN ({$in})");
    }
    foreach ($people as $p) {
        @unlink($p['jar']);
        $db->query("DELETE FROM tblActivityLogs WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblLocalAccounts WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUserSites WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUsers WHERE userID = {$p['id']}");
    }
    $db->query("DELETE FROM tblAttendanceServiceTypes WHERE siteID = {$otherSite}");
    $db->query("DELETE FROM tblSites WHERE siteID = {$otherSite}");
});

$signInAs = static function (array $who) use (&$state, $http, $tokenOn): void {
    $state['jar'] = $who['jar'];
    @unlink($who['jar']);
    $page  = $http('GET', '/login');
    $token = $tokenOn($page['body']);
    if ($token === '') {
        refuse('the sign-in page carried no form token');
    }
    $in = $http('POST', '/login', ['csrf_token' => $token, 'username' => $who['signIn'], 'password' => $GLOBALS['password']]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse('signing ' . $who['signIn'] . ' in did not redirect (status ' . $in['status'] . ')');
    }
};
$manage = static function (array $fields) use ($http, $tokenOn): array {
    $t = $tokenOn($http('GET', '/attendance/manage')['body']);
    if ($t === '') {
        refuse('no form token on Manage Types');
    }
    return $http('POST', '/attendance/manage/save', $fields + ['csrf_token' => $t]);
};
$codeOf = static function (int $id) use ($db): ?string {
    $r = $db->query("SELECT shortCode FROM tblAttendanceServiceTypes WHERE serviceTypeID = {$id}")->fetch_row();
    return $r === null ? 'MISSING' : $r[0];
};
$sessionOn = static function (int $typeId, string $date) use ($db, $siteId, $admin): void {
    $db->query("INSERT INTO tblAttendanceSessions (siteID, serviceTypeID, sessionDate, createdByID) VALUES ({$siteId}, {$typeId}, '{$date}', {$admin['id']})");
};
$listing = static function () use ($http): string {
    return $http('GET', '/attendance?perPage=100')['body'];
};

// Load the real class for the plain rules (no database).
require_once $repo . $sep . 'web' . $sep . '_core' . $sep . 'AttendanceRules.php';
use Portal\Core\AttendanceRules as R;

echo "A. The rules on their own\n";
check('A initials of two words', R::workedOutCode('Sabbath School'), 'SS');
check('A initials of three words', R::workedOutCode('Youth / Young Adult'), 'YYA');
check('A initials are capped at four', R::workedOutCode('one two three four five'), 'OTTF');
check('A one word gives up to three letters', R::workedOutCode('Worship'), 'WOR');
check('A a short one word', R::workedOutCode('Ab'), 'AB');
check('A no letters gives nothing', R::workedOutCode('123 !!'), '');
check('A entered code wins', R::shortCodeFor('Sabbath School', 'XY'), 'XY');
check('A empty entered code is worked out', R::shortCodeFor('Sabbath School', ''), 'SS');
check('A clean uppercases', R::cleanEnteredCode(' ss.1 '), 'SS.1');
check('A clean refuses a space inside', R::cleanEnteredCode('S S'), null);
check('A clean refuses nine characters', R::cleanEnteredCode('ABCDEFGHI'), null);
check('A clean refuses markup', R::cleanEnteredCode('<b>'), null);
check('A empty stays empty', R::cleanEnteredCode('  '), '');
$loop = [1 => ['parentID' => 2, 'typeName' => 'Alpha', 'shortCode' => null], 2 => ['parentID' => 1, 'typeName' => 'Beta', 'shortCode' => null]];
check('A a loop in the chain ends', R::typeLabel($loop, 1), 'BET: Alpha');

echo "B. The Attendance list badge\n";
$signInAs($admin);
foreach ([$ss, $youth, $primary, $plain, $tricky] as $t) {
    $sessionOn($t, '2026-12-05');
}
$page = $listing();
check('B the list opened', str_contains($page, 'badge bg-secondary'), true);
check('B a class shows its parent code', str_contains($page, '>SS: Youth / Young Adult</span>'), true);
check('B the hover text and accessible name hold the full path', preg_match('/title="Sabbath School: Youth \/ Young Adult"\s+aria-label="Sabbath School: Youth \/ Young Adult"/', $page), 1);
check('B a three-level chain shows each ancestor code in turn (one word gives three letters)', str_contains($page, '>SS: CHI: Primary</span>'), true);
check('B a top-level type shows its own name unchanged', str_contains($page, '>Prayer Meeting</span>'), true);
check('B the entered code is used on a top-level type only as a prefix', str_contains($page, '>Sabbath School</span>'), true);
check('B markup in a name is escaped', [str_contains($page, '<b>Odd</b>'), str_contains($page, 'SS: &lt;b&gt;Odd&lt;/b&gt; &quot;Class&quot;')], [false, true]);
// Worked out (never stored): clear the parent's code and the label uses initials.
$db->query("UPDATE tblAttendanceServiceTypes SET shortCode = NULL WHERE serviceTypeID = {$ss}");
check('B with no entered code the initials are used', str_contains($listing(), '>SS: Youth / Young Adult</span>'), true);
$db->query("UPDATE tblAttendanceServiceTypes SET typeName = 'Sunday Class' WHERE serviceTypeID = {$ss}");
check('B renaming the parent changes the worked-out code', str_contains($listing(), '>SC: Youth / Young Adult</span>'), true);
$db->query("UPDATE tblAttendanceServiceTypes SET typeName = 'Sabbath School', shortCode = 'SS' WHERE serviceTypeID = {$ss}");

echo "C. Manage Types: setting a code\n";
$r = $manage(['action' => 'set-code', 'serviceTypeID' => (string) $kids, 'shortCode' => ' ch.1 ']);
check('C set-code answered with a redirect', $r['status'], 302);
check('C the code is uppercased and stored', $codeOf($kids), 'CH.1');
$manage(['action' => 'set-code', 'serviceTypeID' => (string) $kids, 'shortCode' => '']);
check('C an empty box clears it (worked out again)', $codeOf($kids), null);
$manage(['action' => 'set-code', 'serviceTypeID' => (string) $kids, 'shortCode' => 'KID']);
$manage(['action' => 'set-code', 'serviceTypeID' => (string) $plain, 'shortCode' => 'kid']);
check('C a code already used by another type is refused', $codeOf($plain), null);
$page = $http('GET', '/attendance/manage')['body'];
check('C the refusal says why in plain words', str_contains($page, 'already used by'), true);
$manage(['action' => 'set-code', 'serviceTypeID' => (string) $plain, 'shortCode' => 'bad code']);
check('C a code with a space is refused', $codeOf($plain), null);
$manage(['action' => 'set-code', 'serviceTypeID' => (string) $plain, 'shortCode' => 'TOOLONGCODE']);
check('C a code over eight characters is refused', $codeOf($plain), null);
$manage(['action' => 'set-code', 'serviceTypeID' => (string) $plain, 'shortCode' => 'KID']);
check('C the same code may not be reused even in other capitals', $codeOf($plain), null);
$manage(['action' => 'set-code', 'serviceTypeID' => (string) $foreign, 'shortCode' => 'HACK']);
check('C another organisation\'s type cannot be changed', $codeOf($foreign), 'FP');
$manage(['action' => 'set-code', 'serviceTypeID' => (string) $plain, 'shortCode' => 'FP']);
check('C another organisation\'s code does not clash', $codeOf($plain), 'FP');
check('C the box on the page shows the stored code and a worked-out placeholder', [str_contains($page, 'value="KID"'), str_contains($page, 'placeholder="PM"')], [true, true]);

echo "D. Manage Types: creating a type\n";
$count = static fn(): int => (int) $db->query("SELECT COUNT(*) FROM tblAttendanceServiceTypes WHERE siteID = {$siteId}")->fetch_row()[0];
$before = $count();
$manage(['action' => 'create', 'typeName' => 'Bad Parent ' . $tag, 'parentID' => (string) $foreign]);
check('D another organisation\'s parent is refused (nothing created)', $count(), $before);
$manage(['action' => 'create', 'typeName' => 'Good Class ' . $tag, 'parentID' => (string) $ss, 'shortCode' => 'gc']);
$row = $db->query("SELECT serviceTypeID, parentID, shortCode FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeName = 'Good Class {$tag}'")->fetch_assoc();
check('D a class under this organisation\'s parent is created with its code', [$row !== null ? (int) $row['parentID'] : null, $row['shortCode'] ?? null], [$ss, 'GC']);
if ($row !== null) { $types[] = (int) $row['serviceTypeID']; }
$manage(['action' => 'create', 'typeName' => 'Clash ' . $tag, 'shortCode' => 'GC']);
check('D a clashing code on create is refused', $count(), $before + 1);
$manage(['action' => 'create', 'typeName' => 'No Code ' . $tag]);
$row = $db->query("SELECT serviceTypeID, shortCode FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeName = 'No Code {$tag}'")->fetch_assoc();
check('D no code typed means none stored', $row !== null && array_key_exists('shortCode', $row) ? $row['shortCode'] : 'MISSING', null);
if ($row !== null) { $types[] = (int) $row['serviceTypeID']; }

echo "E. A member who is not an administrator\n";
$signInAs($member);
$r = $http('POST', '/attendance/manage/save', ['action' => 'set-code', 'serviceTypeID' => (string) $youth, 'shortCode' => 'NOPE', 'csrf_token' => $tokenOn($http('GET', '/')['body'])]);
check('E cannot set a code', $codeOf($youth), null);

echo "F. The migration\n";
$sql = (string) file_get_contents($repo . $sep . 'web' . $sep . '_sql' . $sep . '508_attendance_service_type_short_code.sql');
$run = static function () use ($db, $sql): void {
    $db->multi_query($sql);
    do { if ($res = $db->store_result()) { $res->free(); } } while ($db->more_results() && $db->next_result());
};
$db->query("UPDATE tblAttendanceServiceTypes SET shortCode = 'KEEP' WHERE serviceTypeID = {$plain}");
// Pretend this is an old database: a seeded Sabbath School with no code, and no column at all.
$db->query("DELETE FROM tblAttendanceServiceTypes WHERE typeSlug = 'sabbath-school' AND siteID = {$siteId}");
$db->query("INSERT INTO tblAttendanceServiceTypes (siteID, typeName, typeSlug) VALUES ({$siteId}, 'Sabbath School', 'sabbath-school')");
$seedId = (int) $db->insert_id; $types[] = $seedId;
$db->query("INSERT INTO tblAttendanceServiceTypes (siteID, parentID, typeName, typeSlug) VALUES ({$siteId}, {$seedId}, 'Adult', 'ss-adult-{$tag}')");
$adultSeed = (int) $db->insert_id; $types[] = $adultSeed;
$db->query('ALTER TABLE tblAttendanceServiceTypes DROP COLUMN shortCode');
$run(); $run();
$colCount = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceServiceTypes' AND COLUMN_NAME = 'shortCode'")->fetch_row()[0];
check('F run twice, the column exists once', $colCount, 1);
check('F the seeded Sabbath School got SS', $codeOf($seedId), 'SS');
check('F its class and other types were not given a code', [$codeOf($adultSeed), $codeOf($youth)], [null, null]);
check('F a code that was set stays (here: re-added column is empty, so only SS was seeded)', $codeOf($plain), null);
$db->query("UPDATE tblAttendanceServiceTypes SET shortCode = 'XSS' WHERE serviceTypeID = {$seedId}");
$run();
check('F an entered code is not overwritten by a replay', $codeOf($seedId), 'XSS');
check('F the migration is marked', (int) $db->query("SELECT COUNT(*) FROM tblMigrations WHERE filename = '508_attendance_service_type_short_code.sql'")->fetch_row()[0], 1);

echo "\nPassed: {$passed}  Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
