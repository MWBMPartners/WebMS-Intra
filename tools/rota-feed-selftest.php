<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/rota-feed-selftest.php
 *
 * A member's secret duties calendar link (#1263 M19, D-272).
 *
 * WHAT IT HOLDS IN PLACE: only a fingerprint of the link is stored and the link
 * is shown once, in the answer that makes it; a new link stops the old one at
 * once; stopping it ends it; and every fetch asks again whether the person may
 * still be served: switched off, erased, merged away, or no longer a member
 * of the organisation all get the SAME answer as a made-up link. The file
 * lists only that person's duties in that organisation, carries the time as it
 * was typed with the organisation's zone beside it (a duty at 01:30 on the day
 * the clocks go forward stays 01:30), and the link appears on no page, the
 * administrator's pages included.
 *
 * It drives the real pages over HTTP against a COPY of web/ (so a planted fault
 * never touches the repository) and a real database. Section P plants each
 * named fault in the copy and requires the matching check to go red.
 *
 * WHAT IT CANNOT DO: one worker (two people making a link at the same moment is
 * untested; the one-statement replace is what covers it), and it cannot drive
 * a real Google, Apple or Outlook calendar reading the file.
 *
 * Usage: SELFTEST_DB_NAME=selftest_rotafeed SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/rota-feed-selftest.php     (optional SELFTEST_WEB_PORT, default 9181)
 * The database must already hold web/_sql/full_schema.sql.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1263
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
$child = sys_get_temp_dir() . $sep . 'rota-feed-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/rota-feed-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/rota-feed-selftest.php for ONE run. Test only.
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

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9181;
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
$freshToken = static function () use ($http, $tokenOn): string {
    $t = $tokenOn($http('GET', '/')['body']);
    if ($t === '') {
        refuse('no form token on the dashboard');
    }
    return $t;
};


// ── The world ────────────────────────────────────────────────────────────────
$siteId = (int) ($db->query('SELECT MIN(siteID) AS s FROM tblSites')->fetch_assoc()['s'] ?? 0);
if ($siteId <= 0) {
    refuse('the database has no organisation');
}
$tag      = 'rf' . bin2hex(random_bytes(4));
$password = 'Rf' . bin2hex(random_bytes(8)) . '!9x';
$hash     = password_hash($password, PASSWORD_DEFAULT);
$db->query("UPDATE tblSites SET timezone = 'Europe/London' WHERE siteID = {$siteId}");
$db->query("INSERT INTO tblSites (siteKey, siteName, timezone) VALUES ('{$tag}', 'Other {$tag}', 'Asia/Tokyo')");
$otherSite = (int) $db->insert_id;

$makePerson = static function (string $label, bool $admin) use ($db, $siteId, $tag, $hash): array {
    $email = $tag . $label . '@selftest.invalid';
    $name  = 'Rota Test ' . $label;
    $flag  = $admin === true ? 1 : 0;
    $ins = $db->prepare('INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES (?, ?, 1, ?, ?, NOW())');
    $ins->bind_param('ssii', $name, $email, $flag, $flag);
    $ins->execute();
    $userId = (int) $db->insert_id;
    $ins->close();
    $db->query("INSERT IGNORE INTO tblUserSites (siteID, userID, isSiteAdmin, isSiteRootAdmin, isActive) VALUES ({$siteId}, {$userId}, {$flag}, {$flag}, 1)");
    $signIn = 'selftest-' . $tag . $label;
    $acc = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
    $acc->bind_param('iss', $userId, $signIn, $hash);
    $acc->execute();
    $acc->close();
    return ['id' => $userId, 'signIn' => $signIn, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rf-' . $tag . $label . '.txt'];
};
$me    = $makePerson('me', false);
$other = $makePerson('other', false);
$admin = $makePerson('admin', true);
register_shutdown_function(static function () use ($me, $other, $admin): void {
    foreach ([$me, $other, $admin] as $p) {
        @unlink($p['jar']);
    }
});
// I belong to the other organisation too, to prove its duties are not in my link here.
$db->query("INSERT INTO tblUserSites (siteID, userID, isActive) VALUES ({$otherSite}, {$me['id']}, 1)");

$db->query("INSERT INTO tblRotaRoleType (siteID, name) VALUES ({$siteId}, 'Sound{$tag}'), ({$siteId}, 'Lights{$tag}'), ({$otherSite}, 'Choir{$tag}')");
$roleId = static function (string $name) use ($db): int {
    return (int) $db->query("SELECT roleTypeID FROM tblRotaRoleType WHERE name = '{$name}'")->fetch_assoc()['roleTypeID'];
};
$sound  = $roleId('Sound' . $tag);
$lights = $roleId('Lights' . $tag);
$choir  = $roleId('Choir' . $tag);

// 🕰️ A day the London clocks change within the window, and 01:30 on it: the
//    hour that does not exist in spring and happens twice in autumn.
$zone  = new DateTimeZone('Europe/London');
$moves = $zone->getTransitions(time() + 86400, time() + 86400 * 300);
$changeDay = '';
foreach (array_slice($moves, 1) as $t) {
    $changeDay = (new DateTimeImmutable('@' . $t['ts']))->setTimezone($zone)->format('Y-m-d');
    break;
}
if ($changeDay === '') {
    refuse('found no London clock change in the next 300 days');
}
$ordinary = (new DateTimeImmutable('now', $zone))->modify('+9 days')->format('Y-m-d');
$allDayOn = (new DateTimeImmutable('now', $zone))->modify('+11 days')->format('Y-m-d');
$addSlot = static function (int $role, int $site, ?int $who, string $date, ?string $start, ?string $end) use ($db): void {
    $stmt = $db->prepare('INSERT INTO tblRotaSlot (siteID, roleTypeID, slotDate, startTime, endTime, assignedToID) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('iisssi', $site, $role, $date, $start, $end, $who);
    $stmt->execute();
    $stmt->close();
};
$addSlot($sound, $siteId, $me['id'], $ordinary, '09:00:00', '10:30:00');
$addSlot($sound, $siteId, $me['id'], $changeDay, '01:30:00', '02:30:00');
$addSlot($sound, $siteId, $me['id'], $allDayOn, null, null);
$addSlot($lights, $siteId, $other['id'], $ordinary, '09:00:00', '10:00:00');   // somebody else's duty
$addSlot($choir, $otherSite, $me['id'], $ordinary, '11:00:00', '12:00:00');     // mine, in another organisation

$ourLink = static function (string $body): string {
    return preg_match('#rota\.ics\?token=([a-f0-9]{64})#', $body, $m) === 1 ? $m[1] : '';
};
/** Make (or replace) my link through the real page; returns the secret. */
$makeLink = static function () use ($http, $freshToken, $signInAs, $me, $ourLink, $state): string {
    $signInAs($me);
    $page = $http('GET', '/rota');
    $tok  = preg_match('/name="csrf_token"\s+value="([^"]+)"/', $page['body'], $m) === 1 ? $m[1] : '';
    $r    = $http('POST', '/rota/feed-save', ['csrf_token' => $tok, 'action' => 'make']);
    return $ourLink($r['body']);
};
/** The file for a secret, asked with NO sign-in. */
$fetch = static function (string $secret) use ($http): array {
    return $http('GET', '/rota.ics?token=' . rawurlencode($secret), [], [], false);
};
$setMe = static function (string $sql) use ($db, $me, $siteId): void {
    $db->query(str_replace(['{u}', '{s}'], [(string) $me['id'], (string) $siteId], $sql));
};

echo "A. Making a link\n";
$token = $makeLink();
check('A a 64-character secret is shown on the answer to the request', preg_match('/^[a-f0-9]{64}$/', $token), 1);
$rows = $db->query("SELECT tokenHash FROM tblRotaFeedToken WHERE userID = {$me['id']} AND siteID = {$siteId}")->fetch_all(MYSQLI_ASSOC);
check('A exactly one row, holding the SHA-256 of the secret', array_column($rows, 'tokenHash'), [hash('sha256', $token)]);
$anywhere = (int) $db->query("SELECT COUNT(*) AS n FROM tblRotaFeedToken WHERE tokenHash = '{$token}'")->fetch_assoc()['n'];
check('A the secret itself is stored nowhere in that table', $anywhere, 0);
$logged = (int) $db->query("SELECT COUNT(*) AS n FROM tblActivityLogs WHERE activityDescription LIKE '%{$token}%'")->fetch_assoc()['n'];
check('A the activity record does not hold the secret', $logged, 0);
$seen = $http('GET', '/rota');
check('A the Duty Roster page afterwards does not show the link', str_contains($seen['body'], $token), false);

echo "B. The calendar file\n";
$f = $fetch($token);
check('B answers 200 as a calendar with no sign-in', [$f['status'], str_starts_with($f['headers']['content-type'] ?? '', 'text/calendar')], [200, true]);
check('B holds my duty', str_contains($f['body'], 'SUMMARY:Duty: Sound' . $tag), true);
check('B holds no duty of anybody else\'s', str_contains($f['body'], 'Lights' . $tag), false);
check('B holds no duty of mine from another organisation', str_contains($f['body'], 'Choir' . $tag), false);
$compact = str_replace('-', '', $changeDay);
check('B a duty at 01:30 on the day the clocks change keeps the typed time, with the organisation\'s zone', str_contains($f['body'], 'DTSTART;TZID=Europe/London:' . $compact . 'T013000') && str_contains($f['body'], 'DTEND;TZID=Europe/London:' . $compact . 'T023000'), true);
check('B a duty with no time is an all-day entry', str_contains($f['body'], 'DTSTART;VALUE=DATE:' . str_replace('-', '', $allDayOn)), true);
check('B the link is not kept by shared caches', str_contains($f['headers']['cache-control'] ?? '', 'private'), true);
foreach (['', 'zz', str_repeat('0', 64), strtoupper($token)] as $bad) {
    $r = $fetch($bad);
    check('B a wrong secret ("' . substr($bad, 0, 6) . '…") answers 403 "Invalid link."', [$r['status'], trim($r['body'])], [403, 'Invalid link.']);
}
$r = $http('GET', '/rota.ics?token[]=x', [], [], false);
check('B a token sent as a list is refused, not an error', $r['status'], 403);

echo "C. Making a new link stops the old one\n";
$renewalWorks = static function () use ($makeLink, $fetch): bool {
    $old = $GLOBALS['token'];
    $new = $makeLink();
    $GLOBALS['token'] = $new;
    return $new !== '' && $new !== $old && $fetch($old)['status'] === 403 && $fetch($new)['status'] === 200;
};
check('C the old secret answers 403 and the new one 200', $renewalWorks(), true);
check('C still exactly one row', (int) $db->query("SELECT COUNT(*) AS n FROM tblRotaFeedToken WHERE userID = {$me['id']}")->fetch_assoc()['n'], 1);

echo "D. Every fetch asks again whether the person may be served\n";
$standing = static function (string $off, string $on) use ($setMe, $fetch): bool {
    $setMe($off);
    $refused = $fetch($GLOBALS['token']);
    $setMe($on);
    $back = $fetch($GLOBALS['token']);
    return $refused['status'] === 403 && trim($refused['body']) === 'Invalid link.' && $back['status'] === 200;
};
check('D a switched-off account is refused the same way, and served again when switched on', $standing('UPDATE tblUsers SET isActive = 0 WHERE userID = {u}', 'UPDATE tblUsers SET isActive = 1 WHERE userID = {u}'), true);
check('D an account emptied by an erasure is refused', (function () use ($setMe, $fetch, $db, $me): bool {
    $row = $db->query("SELECT fullName, emailAddress FROM tblUsers WHERE userID = {$me['id']}")->fetch_assoc();
    $setMe("UPDATE tblUsers SET isActive = 0, fullName = '[Deleted User]', emailAddress = 'deleted-{u}@example.invalid' WHERE userID = {u}");
    $refused = $fetch($GLOBALS['token'])['status'];
    $stmt = $db->prepare('UPDATE tblUsers SET isActive = 1, fullName = ?, emailAddress = ? WHERE userID = ?');
    $stmt->bind_param('ssi', $row['fullName'], $row['emailAddress'], $me['id']);
    $stmt->execute();
    return $refused === 403 && $fetch($GLOBALS['token'])['status'] === 200;
})(), true);
$membershipRefused = static function () use ($standing): bool {
    return $standing('UPDATE tblUserSites SET isActive = 0 WHERE userID = {u} AND siteID = {s}', 'UPDATE tblUserSites SET isActive = 1 WHERE userID = {u} AND siteID = {s}');
};
check('D a person who has left the organisation is refused', $membershipRefused(), true);
$mergedRefused = static function () use ($db, $me, $other, $siteId, $fetch): bool {
    $db->query("INSERT INTO tblAccountMergeRequest (siteID, requestedAtUtc, expiresAtUtc, notBeforeUtc, status) VALUES ({$siteId}, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), 'completed')");
    $req = (int) $db->insert_id;
    $db->query("INSERT INTO tblAccountMergeSide (requestID, userID, side) VALUES ({$req}, {$me['id']}, 'duplicate'), ({$req}, {$other['id']}, 'kept')");
    $refused = $fetch($GLOBALS['token'])['status'];
    $db->query("DELETE FROM tblAccountMergeRequest WHERE requestID = {$req}");
    return $refused === 403 && $fetch($GLOBALS['token'])['status'] === 200;
};
check('D a merged-away account is refused', $mergedRefused(), true);
$db->query("UPDATE tblSites SET isActive = 0 WHERE siteID = {$siteId}");
$siteOff = $fetch($token)['status'];
$db->query("UPDATE tblSites SET isActive = 1 WHERE siteID = {$siteId}");
check('D an organisation that is switched off is refused', $siteOff, 403);

echo "E. The link is on no page, administrators' pages included\n";
$pagesWithoutIt = static function () use ($http, $signInAs, $me, $admin, $token): bool {
    foreach ([[$me, ['/rota', '/account/my-data', '/account', '/account/data-export', '/account/data-export?format=print']],
              [$admin, ['/rota', '/admin', '/admin/activity', '/admin/users']]] as [$who, $paths]) {
        $signInAs($who);
        foreach ($paths as $path) {
            if (str_contains($http('GET', $path)['body'], $token) === true) {
                return false;
            }
        }
    }
    return true;
};
check('E not on any page of mine or an administrator\'s', $pagesWithoutIt(), true);

echo "F. Who can make or stop a link\n";
$signInAs($me);
$before = (int) $db->query('SELECT COUNT(*) AS n FROM tblRotaFeedToken')->fetch_assoc()['n'];
$r = $http('GET', '/rota/feed-save');
check('F opening the address with GET only goes back to the roster', [$r['status'], str_contains($r['location'], 'rota')], [303, true]);
$r = $http('POST', '/rota/feed-save', ['csrf_token' => 'wrong', 'action' => 'make']);
check('F a post with a wrong form token changes nothing', [$r['status'], str_contains($r['body'], 'rota.ics?token='), (int) $db->query('SELECT COUNT(*) AS n FROM tblRotaFeedToken')->fetch_assoc()['n']], [303, false, $before]);
$http('POST', '/rota/feed-save', ['csrf_token' => $freshToken(), 'action' => 'stop']);
check('F stopping deletes the row and the link stops', [(int) $db->query("SELECT COUNT(*) AS n FROM tblRotaFeedToken WHERE userID = {$me['id']}")->fetch_assoc()['n'], $fetch($token)['status']], [0, 403]);
$http('POST', '/rota/feed-save', ['csrf_token' => $freshToken(), 'action' => 'nonsense']);
check('F an unknown action makes nothing', (int) $db->query("SELECT COUNT(*) AS n FROM tblRotaFeedToken WHERE userID = {$me['id']}")->fetch_assoc()['n'], 0);
$anon = $http('POST', '/rota/feed-save', ['action' => 'make'], [], false);
check('F signed out, nothing is made', [in_array($anon['status'], [302, 303, 401, 403], true), (int) $db->query('SELECT COUNT(*) AS n FROM tblRotaFeedToken')->fetch_assoc()['n']], [true, $before - 1]);

echo "G. How many weeks to show\n";
$signInAs($me);
$w3 = $http('GET', '/rota?weeks=3')['body'];
check('G ?weeks=3 shows 3 weeks and marks it selected', [str_contains($w3, 'next 3 weeks'), (bool) preg_match('/<option value="3" selected>/', $w3)], [true, true]);
$w99 = $http('GET', '/rota?weeks=99');
check('G ?weeks=99 is held to 12', str_contains($w99['body'], 'next 12 weeks'), true);
$wl = $http('GET', '/rota?weeks[]=1');
check('G ?weeks[]=1 does not throw and shows the default 8', [$wl['status'], str_contains($wl['body'], 'next 8 weeks')], [200, true]);

echo "H. The printable copy of my data\n";
$signInAs($me);
$db->query("UPDATE tblUsers SET fullName = '<b>Rota</b> & Test' WHERE userID = {$me['id']}");
$json = $http('GET', '/account/data-export');
$payload = json_decode($json['body'], true);
check('H the JSON copy is still a download', [$json['status'], str_contains($json['headers']['content-type'] ?? '', 'application/json'), is_array($payload)], [200, true, true]);
$printed = static function () use ($http): array {
    return $http('GET', '/account/data-export?format=print');
};
$print = $printed();
check('H the printable copy is a page, never cached', [$print['status'], str_contains($print['headers']['content-type'] ?? '', 'text/html'), str_contains($print['headers']['cache-control'] ?? '', 'no-store')], [200, true, true]);
$keysJson = array_keys($payload['data'] ?? []);
preg_match_all('/data-copy-kind="([^"]+)"/', $print['body'], $mm);
$keysPrint = $mm[1];
sort($keysJson);
$sortedPrint = $keysPrint;
sort($sortedPrint);
check('H every kind in the JSON has a section in the print copy, and the reverse', $sortedPrint, $keysJson);
check('H the key list is not empty (proves the comparison could fail)', count($keysJson) > 50, true);
check('H values are escaped', [str_contains($print['body'], '&lt;b&gt;Rota&lt;/b&gt; &amp; Test'), str_contains($print['body'], '<b>Rota</b>')], [true, false]);
check('H no table name or data-table markup', [str_contains($print['body'], '<table'), str_contains($print['body'], 'tblUsers')], [false, false]);
$printKindsAll = static function () use ($printed, $keysJson): bool {
    preg_match_all('/data-copy-kind="([^"]+)"/', $printed()['body'], $m);
    $k = $m[1];
    sort($k);
    return $k === $keysJson;
};
$activity = (int) $db->query("SELECT COUNT(*) AS n FROM tblActivityLogs WHERE userID = {$me['id']} AND activityDescription = 'User opened a printable copy of their data'")->fetch_assoc()['n'];
check('H opening it is recorded as a printable copy', $activity >= 1, true);
check('H My data offers the printable copy', str_contains($http('GET', '/account/my-data')['body'], 'data-export?format=print'), true);

echo "I. A link for ANOTHER organisation (the address's own organisation is the default one)\n";
// A signed-out request resolves to the default organisation, so everything
// about the link's organisation has to come from the link itself.
$token = $makeLink(); // section F ended my link; the default organisation's own link is the control
check('I premise: a live link exists in the default organisation', $fetch($token)['status'], 200);
$otherName = 'Other Org ' . $tag;
$db->query("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES ({$otherSite}, 'site.name', '{$otherName}', '{$otherName}', 0)");
$otherSecret = bin2hex(random_bytes(32));
$db->query("INSERT INTO tblRotaFeedToken (siteID, userID, tokenHash, createdAtUtc) VALUES ({$otherSite}, {$me['id']}, '" . hash('sha256', $otherSecret) . "', UTC_TIMESTAMP())");
$siteOneName = trim((string) ($db->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'site.name' AND siteID = {$siteId}")->fetch_assoc()['settingValue'] ?? ''));
$fo = $fetch($otherSecret);
$titleOf = static function (string $body): string {
    return preg_match('/^X-WR-CALNAME:(.*)$/mi', $body, $m) === 1 ? trim($m[1]) : (preg_match('/^SUMMARY:|NAME:(.*)$/mi', $body, $n) === 1 ? trim($n[0]) : '');
};
check('I the other organisation\'s link answers 200 with ITS duty', [$fo['status'], str_contains($fo['body'], 'Choir' . $tag)], [200, true]);
check('I the calendar title uses the LINK\'s organisation\'s name, not the default organisation\'s',
    [str_contains($fo['body'], $otherName), $siteOneName === '' || str_contains($fo['body'], $siteOneName . ' — My duties') === false], [true, true]);
$otherLinkWorks = static function () use ($fetch, $otherSecret, $otherName): bool {
    $r = $fetch($otherSecret);
    return $r['status'] === 200 && str_contains($r['body'], $otherName);
};
$switch = static function (int $site, string $v) use ($db): void {
    $db->query("DELETE FROM tblSettings WHERE settingKey = 'rota.enabled' AND siteID = {$site}");
    $db->query("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES ({$site}, 'rota.enabled', '{$v}', '{$v}', 0)");
};
$rotaOffForOther = static function () use ($switch, $fetch, $otherSecret, $db, $otherSite, $siteId): bool {
    $switch($otherSite, '0');
    $refused = $fetch($otherSecret);
    $ownFine = $fetch($GLOBALS['token'])['status'];
    $db->query("DELETE FROM tblSettings WHERE settingKey = 'rota.enabled' AND siteID = {$otherSite}");
    return $refused['status'] === 403 && trim($refused['body']) === 'Invalid link.' && $ownFine === 200;
};
check('I Rota switched off for the LINK\'s organisation: refused like any bad link, and the default organisation\'s own links still work', $rotaOffForOther(), true);
$rotaOffForDefaultOnly = static function () use ($switch, $db, $siteId, $fetch, $otherSecret): bool {
    $switch($siteId, '0');
    $r = $fetch($otherSecret);
    $db->query("DELETE FROM tblSettings WHERE settingKey = 'rota.enabled' AND siteID = {$siteId}");
    return $r['status'] === 200;
};
check('I Rota off only for the default organisation does not stop another organisation\'s link', $rotaOffForDefaultOnly(), true);
check('I …and the link works again once Rota is back on for its organisation', $otherLinkWorks(), true);

// ── P. Plants ───────────────────────────────────────────────────────────────
echo "P. Each fault planted in the copy of web/ is caught by the check meant to\n";
// A live link to probe: section F ended mine, and a probe run with no link
// would read "refused" for the wrong reason (the premise comes first).
$token = $makeLink();
check('P premise: a live link exists before any fault is planted', $fetch($token)['status'], 200);
$edit = static function (string $rel, string $from, string $to) use ($child, $sep): string {
    $path = $child . $sep . 'web' . $sep . str_replace('/', $sep, $rel);
    $orig = (string) file_get_contents($path);
    if (substr_count($orig, $from) !== 1) {
        refuse("plant text for {$rel} found " . substr_count($orig, $from) . ' times, not once');
    }
    file_put_contents($path, str_replace($from, $to, $orig));
    return $orig;
};
$restore = static function (string $rel, string $orig) use ($child, $sep): void {
    file_put_contents($child . $sep . 'web' . $sep . str_replace('/', $sep, $rel), $orig);
};
$plants = [
    ['skip the membership re-check', '_core/RotaFeed.php', 'Site::isOwnOrganisation($userId, $siteId, $db) === false', 'false', $membershipRefused, 'D membership'],
    ['keep the old fingerprint on renewal', '_core/RotaFeed.php', '`tokenHash` = VALUES(`tokenHash`), `createdAtUtc`', '`createdAtUtc`', $renewalWorks, 'C renewal'],
    ['skip the merged-away check', '_core/RotaFeed.php', "'AND NOT ' . AccountMerge::mergedAwaySql('u') . ' LIMIT 1'", "'LIMIT 1'", $mergedRefused, 'D merged'],
    ['skip the Rota switch for the link\'s organisation', '_core/RotaFeed.php', 'AppRegistry::isEnabledForSite(\'rota\', $siteId) === false', 'false', $rotaOffForOther, 'I rota off'],
    ['router asks the address\'s organisation for rota.ics', '_core/AppRegistry.php', "        'rota.ics'          => 'rota',        // a member's duties calendar", "        // a member's duties calendar", $rotaOffForDefaultOnly, 'I default-only off'],
    ['title from the request\'s organisation', '_apps/rota/feed.php', 'App::settingForSite(\'site.name\', $siteId)', "(App::settings()['site']['name'] ?? '')", $otherLinkWorks, 'I title'],
    ['drop one kind from the print copy', '_core/templates/data-copy-print.php', '<?php foreach ($dcpData as $kind => $rows): ?>', '<?php foreach (array_slice($dcpData, 1, null, true) as $kind => $rows): ?>', $printKindsAll, 'H kinds'],
];
foreach ($plants as [$label, $rel, $from, $to, $probe, $named]) {
    $orig = $edit($rel, $from, $to);
    $signInAs($me);
    $caught = $probe() === false;
    $restore($rel, $orig);
    check("P plant \"{$label}\" turns {$named} red", $caught, true);
    $signInAs($me);
    check("P …and {$named} is green again once it is put back", $probe(), true);
}

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
