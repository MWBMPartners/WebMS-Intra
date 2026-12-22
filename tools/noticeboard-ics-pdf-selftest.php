<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-ics-pdf-selftest.php
 *
 * A notice's calendar file and PDF, over HTTP against a real database (#1257,
 * batch B1; D-280).
 *
 * WHY: /noticeboard/ics and /noticeboard/pdf hand a signed-in member a file made
 * from a notice. The one thing that must never happen is a file for a notice the
 * person may not see (a draft, an ended notice, the "nothing else on" fallback,
 * another organisation's, one on a board closed to them), or a different answer
 * for each reason, which would let a stranger learn which notices exist.
 *
 * WHAT IT CANNOT DO: the public door's own copies of the same files are in
 * tools/public-door-selftest.php. It needs dompdf: set SELFTEST_DOMPDF_DIR to a
 * folder made by bash tools/download-dompdf.sh <folder>; it refuses without it.
 *
 * Usage: SELFTEST_DB_NAME=selftest_nbfiles SELFTEST_DOMPDF_DIR=/path php tools/noticeboard-ics-pdf-selftest.php
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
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
$child = sys_get_temp_dir() . $sep . 'nb-files-' . bin2hex(random_bytes(6));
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
$dompdfDir = (string) getenv('SELFTEST_DOMPDF_DIR');
if ($dompdfDir === '' || is_readable($dompdfDir . $sep . 'autoload.inc.php') === false) {
    refuse('set SELFTEST_DOMPDF_DIR to a folder holding dompdf (bash tools/download-dompdf.sh <folder>)');
}
$cpDir = static function (string $from, string $to) use (&$cpDir, $sep): void {
    @mkdir($to, 0700, true);
    foreach (scandir($from) ?: [] as $f) {
        if ($f === '.' || $f === '..') { continue; }
        is_dir($from . $sep . $f) === true ? $cpDir($from . $sep . $f, $to . $sep . $f) : copy($from . $sep . $f, $to . $sep . $f);
    }
};
$cpDir($dompdfDir, $child . $sep . 'web' . $sep . '_libraries' . $sep . 'dompdf');
@mkdir($child . $sep . 'web' . $sep . '_auth_keys', 0700);
mkdir($child . $sep . 'sessions', 0700);
file_put_contents(
    $child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php',
    "<?php\n// Written by tools/noticeboard-ics-pdf-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/noticeboard-ics-pdf-selftest.php for ONE run. Test only.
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

// ── Notices of this organisation, and a second organisation ─────────────────
$tomorrow = (new DateTimeImmutable('today', new DateTimeZone('UTC')))->modify('+3 days')->format('Y-m-d');
$yesterday = (new DateTimeImmutable('today', new DateTimeZone('UTC')))->modify('-5 days')->format('Y-m-d');
$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` = {$siteId}");
$put = static function (array $f) use ($db, $siteId): int {
    $f += ['siteID' => $siteId, 'title' => 'N', 'scheduleType' => 'once', 'eventDate' => null, 'eventTime' => '19:30:00', 'isFallback' => 0, 'isDraft' => 0];
    $st = $db->prepare('INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`, `scheduleType`, `eventDate`, `eventTime`, `isFallback`, `isDraft`, `showOnWebsite`) VALUES (?,?,?,?,?,?,?,0)');
    $st->bind_param('issssii', $f['siteID'], $f['title'], $f['scheduleType'], $f['eventDate'], $f['eventTime'], $f['isFallback'], $f['isDraft']);
    $st->execute();
    $id = (int) $db->insert_id;
    $st->close();
    return $id;
};
$db->query("INSERT INTO `tblSites` (`siteName`, `siteKey`) VALUES ('Other org {$tag}', 'other{$tag}')");
$otherSite = (int) $db->insert_id;
$good   = $put(['title' => 'Good <b>notice</b>', 'eventDate' => $tomorrow]);
$draft  = $put(['title' => 'Draft', 'eventDate' => $tomorrow, 'isDraft' => 1]);
$ended  = $put(['title' => 'Ended', 'eventDate' => $yesterday]);
$fallb  = $put(['title' => 'Fallback', 'eventDate' => $tomorrow, 'isFallback' => 1]);
$other  = $put(['title' => 'Other org', 'eventDate' => $tomorrow, 'siteID' => $otherSite]);
$undated = $put(['title' => 'Undated', 'scheduleType' => 'once', 'eventDate' => null, 'eventTime' => null]);

echo "A. The member's calendar file and PDF\n";
$ics = $http('GET', '/noticeboard/ics?notice=p' . $good);
check('A1 a live notice gives a calendar file as an attachment', [$ics['status'], str_contains($ics['headers']['content-type'] ?? '', 'text/calendar'), str_contains($ics['headers']['content-disposition'] ?? '', 'attachment'), str_contains($ics['headers']['cache-control'] ?? '', 'no-store')], [200, true, true, true]);
check('A2 the file is a real calendar with the date, the 19:30 time and the notice-page address', [str_starts_with($ics['body'], 'BEGIN:VCALENDAR'), str_contains($ics['body'], 'DTSTART'), str_contains($ics['body'], str_replace('-', '', $tomorrow) . 'T193000'), str_contains($ics['body'], 'END:VEVENT')], [true, true, true, true]);
check('A3 the plain number works as well as p<number>', $http('GET', '/noticeboard/ics?notice=' . $good)['status'], 200);
$pdf = $http('GET', '/noticeboard/pdf?notice=p' . $good);
check('A4 a live notice gives a real PDF file', [$pdf['status'], str_starts_with($pdf['body'], '%PDF-'), str_contains($pdf['headers']['content-type'] ?? '', 'application/pdf'), str_contains($pdf['headers']['content-disposition'] ?? '', 'attachment')], [200, true, true, true]);
check('A5 the PDF ends properly (not cut short)', str_contains(substr($pdf['body'], -64), '%%EOF'), true);

echo "B. Every refusal is the SAME answer\n";
// Per-request noise (form token, script nonce) is taken out; every other byte must match.
$norm = static fn (string $b): string => (string) preg_replace('/[0-9a-f]{32,}/', 'X', $b);
$refusals = [];
foreach (['ics', 'pdf'] as $kind) {
    foreach ([
        'a draft' => 'p' . $draft, 'an ended notice' => 'p' . $ended, 'the fallback' => 'p' . $fallb,
        "another organisation's" => 'p' . $other, 'a number that names nothing' => 'p99999999',
        'a malformed number' => 'abc', 'a negative number' => '-1', 'no number' => '',
    ] as $why => $q) {
        $r = $http('GET', "/noticeboard/{$kind}?notice={$q}");
        $refusals[$kind][$why] = [$r['status'], md5($norm($r['body'])), isset($r['headers']['content-disposition'])];
    }
}
$first = reset($refusals['ics']);
$same = true;
foreach ($refusals as $set) {
    // Within one address every reason must match (the two addresses may name themselves).
    foreach ($set as $one) {
        if ($one !== reset($set)) { $same = false; }
    }
}
// A live notice with no date has no calendar entry (404 for the file) but still has a poster-style PDF.
check('B0 an undated live notice: no calendar file (the usual 404), but its PDF is made', [$http('GET', '/noticeboard/ics?notice=p' . $undated)['status'], str_starts_with($http('GET', '/noticeboard/pdf?notice=p' . $undated)['body'], '%PDF-')], [404, true]);
check('B1 a draft, an ended notice, the fallback, another organisation\'s, an unknown and a malformed number all give one identical 404, for both files', [$same ?: $refusals, $first[0], $first[2]], [true, 404, false]);
$signedOut = $http('GET', '/noticeboard/ics?notice=p' . $good, [], [], false);
check('B2 a visitor who is not signed in gets no file', [$signedOut['status'] === 200, str_contains($signedOut['body'], 'BEGIN:VCALENDAR')], [false, false]);

echo "C. A notice on a board the person cannot open\n";
$db->query("INSERT INTO `tblNoticeboards` (`siteID`, `name`, `audience`) VALUES ({$siteId}, 'Managers {$tag}', 'managers')");
$bid = (int) $db->insert_id;
$closed = $put(['title' => 'On managers board', 'eventDate' => $tomorrow]);
$db->query("UPDATE `tblNoticeboardPosters` SET `boardID` = {$bid} WHERE `posterID` = {$closed}");
check('C1 an administrator may open every board, so the file is served', $http('GET', '/noticeboard/ics?notice=p' . $closed)['status'], 200);
// The same person as an ordinary member: the managers-only board is closed to them.
$db->query("UPDATE `tblUsers` SET `isAdmin` = 0, `isRootAdmin` = 0 WHERE `userID` = {$userId}");
$db->query("UPDATE `tblUserSites` SET `isSiteAdmin` = 0, `isSiteRootAdmin` = 0 WHERE `userID` = {$userId} AND `siteID` = {$siteId}");
$signIn();
$cMember = $http('GET', '/noticeboard/ics?notice=p' . $closed);
$cPdf = $http('GET', '/noticeboard/pdf?notice=p' . $closed);
$cNone = $http('GET', '/noticeboard/ics?notice=p99999999');
check('C2 an ordinary member is refused both files for a notice on a managers-only board, with the very same answer as for a notice that does not exist', [$cMember['status'], $cPdf['status'], $norm($cMember['body']) === $norm($cNone['body']), isset($cMember['headers']['content-disposition'])], [404, 404, true, false]);
check('C3 the same member still gets the file for a notice on the open board', [$http('GET', '/noticeboard/ics?notice=p' . $good)['status'], str_starts_with($http('GET', '/noticeboard/pdf?notice=p' . $good)['body'], '%PDF-')], [200, true]);
check('C4 ...and is still refused a draft', $http('GET', '/noticeboard/ics?notice=p' . $draft)['status'], 404);

echo "D. The details text is text, never markup\n";
$cols = $db->query("SHOW COLUMNS FROM `tblNoticeboardPosters` LIKE 'details'")->num_rows;
if ($cols === 1) {
    $db->query("UPDATE `tblNoticeboardPosters` SET `details` = '<script>alert(1)</script> Bring a coat' WHERE `posterID` = {$good}");
    $ics2 = $http('GET', '/noticeboard/ics?notice=p' . $good);
    check('D1 the calendar file carries the details as plain words', [str_contains($ics2['body'], 'Bring a coat'), $ics2['status']], [true, 200]);
    $pdf2 = $http('GET', '/noticeboard/pdf?notice=p' . $good);
    check('D2 a notice with markup in its details still makes a PDF', [$pdf2['status'], str_starts_with($pdf2['body'], '%PDF-')], [200, true]);
}

// A title is a visitor-controlled string that ends up on a line of the file. A line break inside it must not be able to end
// the event and start another (or add a line of its own): it has to be escaped on the one SUMMARY line.
$evil = $put(['title' => "Fake\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nSUMMARY:Injected, with; marks", 'eventDate' => $tomorrow]);
$icsEvil = $http('GET', '/noticeboard/ics?notice=p' . $evil);
$unfolded = (string) preg_replace('/\r\n[ \t]/', '', $icsEvil['body']);
$icsLines = explode("\r\n", $unfolded);
$summaryLines = array_values(array_filter($icsLines, static fn (string $l): bool => str_starts_with($l, 'SUMMARY')));
check('D3 a title holding line breaks and "END:VEVENT" cannot start a second event: exactly one event, and the title escaped on one SUMMARY line',
    [$icsEvil['status'], count(array_keys($icsLines, 'BEGIN:VEVENT', true)), count(array_keys($icsLines, 'END:VEVENT', true)), count($summaryLines),
     str_contains((string) ($summaryLines[0] ?? ''), 'Fake\\nEND:VEVENT\\nBEGIN:VEVENT\\nSUMMARY:Injected\\, with\\; marks')],
    [200, 1, 1, 1, true]);

echo "E. The save address's judge: links, alt text, details\n";
spl_autoload_register(static function (string $c) use ($repo, $sep): void {
    if (str_starts_with($c, 'Portal\\Core\\') === true) {
        $f = $repo . $sep . 'web' . $sep . '_core' . $sep . substr($c, 12) . '.php';
        if (is_file($f) === true) { require_once $f; }
    }
});
$J = static fn (array $p): array => \Portal\Core\NoticeboardPosters::judge($p + ['title' => 'T', 'scheduleType' => 'once', 'eventDate' => $tomorrow]);
$j1 = $J(['link' => 'http://example.org/page']);
check('E1 an http:// link is stored as https:// and the person is told in plain words', [$j1['values']['link'] ?? null, count($j1['notes'] ?? []) >= 1], ['https://example.org/page', true]);
$j2 = $J(['link' => 'https://example.org/page']);
check('E2 an https:// link is kept as it is, with no note', [$j2['values']['link'] ?? null, $j2['notes'] ?? null], ['https://example.org/page', []]);
$j3 = $J(['altText' => str_repeat('a', 256)]);
check('E3 alt text over 255 characters is refused', isset($j3['error']), true);
$j4 = $J(['details' => str_repeat('a', 2001)]);
check('E4 details over 2000 characters are refused', isset($j4['error']), true);
$j5 = $J(['details' => "line one\r\nline two", 'altText' => 'A poster of a choir']);
check('E5 good details and alt text are stored, line breaks made plain', [$j5['values']['details'] ?? null, $j5['values']['altText'] ?? null], ["line one\nline two", 'A poster of a choir']);
$j6 = $J(['details' => "bad \x07 text"]);
check('E6 a control character in the details is refused', isset($j6['error']), true);
$j7 = $J([]);
check('E7 a post that does not mention them leaves them out (so a save cannot blank them)', [array_key_exists('details', $j7['values'] ?? []), array_key_exists('altText', $j7['values'] ?? [])], [false, false]);

echo "F. The foyer screen: seconds per slide and the corner QR code\n";
$tokenF = \Portal\Core\NoticeboardFoyer::replaceToken($db, $siteId, null);
$db->query("UPDATE `tblNoticeboardPosters` SET `isDeleted` = 1 WHERE `siteID` = {$siteId}");
$fPublic  = $put(['title' => 'Foyer public', 'eventDate' => $tomorrow]);
$fPrivate = $put(['title' => 'Foyer members only', 'eventDate' => $tomorrow]);
$db->query("UPDATE `tblNoticeboardPosters` SET `showOnWebsite` = 1 WHERE `posterID` = {$fPublic}");
$screen = static fn (): array => $http('GET', '/noticeboard/foyer?token=' . $tokenF, [], [], false);
$f0 = $screen();
check('F1 before anything is chosen the screen plays at the old pace (12 s) with no QR code', [$f0['status'], str_contains($f0['body'], 'var seconds = 12;'), str_contains($f0['body'], 'class="qr"')], [200, true, false]);
check('F2 judging: 5, 31, 12.5, text and empty are refused; 6 and 30 are fine', array_map(static fn ($v) => isset(\Portal\Core\NoticeboardFoyer::judgeSeconds($v)['error']), ['5', '31', '12.5', 'ten', '']) + array_map(static fn ($v) => isset(\Portal\Core\NoticeboardFoyer::judgeSeconds($v)['seconds']), [5 => '6', 6 => '30']), [true, true, true, true, true, true, true]);
\Portal\Core\NoticeboardFoyer::saveScreenSettings($db, $siteId, null, 20, true);
$f1 = $screen();
check('F3 after choosing 20 seconds and the QR code, the screen says 20', [str_contains($f1['body'], 'var seconds = 20;'), str_contains($f1['body'], 'var seconds = 12;')], [true, false]);
// This test copy has no public door switched on, so no notice has a public page to point at: no QR code may be drawn at all
// (a code for a members-only notice would hand its address to anybody who can see the screen). The public-only rule itself is
// pinned by the plant in the run notes; the door's own addresses are covered in tools/public-door-selftest.php.
check('F4 with the QR code on but no public page to point at, nothing is drawn, and the screen shows the public notice and not the members-only one', [substr_count($f1['body'], 'class="qr"'), str_contains($f1['body'], 'Foyer public'), str_contains($f1['body'], 'Foyer members only')], [0, true, false]);
\Portal\Core\NoticeboardFoyer::saveScreenSettings($db, $siteId, null, 20, false);
check('F5 with the QR code switched off no notice has one', substr_count($screen()['body'], 'class="qr"'), 0);
$db->query("UPDATE `tblNoticeboardFoyer` SET `slideSeconds` = 99 WHERE `siteID` = {$siteId}");
check('F6 a stored number outside 6 to 30 is read as 12, never obeyed', str_contains($screen()['body'], 'var seconds = 12;'), true);
check('F7 the screen respects reduced motion (no fade animation under prefers-reduced-motion)', str_contains($f1['body'], 'prefers-reduced-motion'), true);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
