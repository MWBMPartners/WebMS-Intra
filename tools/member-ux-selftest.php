<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/member-ux-selftest.php
 *
 * Member-app wording and safety fixes from the UX review (#1263): M1, M12, M20.
 *
 * M1  A prayer request that needs a leader's review now shows a thank-you
 *     message when the member is sent back to the list (it used to say nothing).
 * M12 The prayer-request form is sent back with a short fixed CODE, never a
 *     sentence, and the page prints only the fixed words for a known code, so
 *     nobody can put their own words on the page through ?err=.
 * M20 "My pledges" lists only the pledges made to the open organisation.
 *
 * Each check is written to FAIL on the code before the fix: without it the
 * redirect carries a sentence, ?err=<anything> is printed, the thank-you is
 * absent and another organisation's pledge is listed.
 *
 * WHAT IT CANNOT DO: one worker, one signed-in person; it does not judge
 * whether the wording reads well.
 *
 * Usage: SELFTEST_DB_NAME=selftest_memberux SELFTEST_DB_PASS=... php tools/member-ux-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9181). Refuses rather than skipping.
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
$child = sys_get_temp_dir() . $sep . 'member-ux-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/member-ux-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/member-ux-selftest.php for ONE run. Test only.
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

// ── The world: one member, a second organisation, a pledge in each ──────────
$siteId = (int) ($db->query('SELECT MIN(siteID) AS s FROM tblSites')->fetch_assoc()['s'] ?? 0);
if ($siteId <= 0) {
    refuse('the database has no organisation');
}
$tag = 'mx' . bin2hex(random_bytes(4));
$password = 'Mx' . bin2hex(random_bytes(8)) . '!9x';
$hash = password_hash($password, PASSWORD_DEFAULT);
$email = $tag . 'member@selftest.invalid';
$name  = 'Member UX ' . $tag;
$ins = $db->prepare('INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES (?, ?, 1, 0, 0, NOW())');
$ins->bind_param('ss', $name, $email);
$ins->execute();
$userId = (int) $db->insert_id;
$ins->close();
$db->query("INSERT IGNORE INTO tblUserSites (siteID, userID, isSiteAdmin, isSiteRootAdmin, isActive) VALUES ({$siteId}, {$userId}, 0, 0, 1)");
$signInName = 'selftest-' . $tag;
$acc = $db->prepare('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)');
$acc->bind_param('iss', $userId, $signInName, $hash);
$acc->execute();
$acc->close();
$member = ['id' => $userId, 'signIn' => $signInName, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mx-' . $tag . '.txt'];
register_shutdown_function(static function () use ($member): void { @unlink($member['jar']); });

$db->query("INSERT INTO tblSites (siteName, siteKey) VALUES ('Other church {$tag}', 'other{$tag}')");
$otherSite = (int) $db->insert_id;
$mkProject = static function (int $site, string $title) use ($db, $tag): int {
    $slug = strtolower($tag . '-' . preg_replace('/[^a-z0-9]+/i', '-', $title));
    $st = $db->prepare("INSERT INTO tblProject (siteID, slug, title, targetAmountPence, currency, status) VALUES (?, ?, ?, 100000, 'GBP', 'active')");
    $st->bind_param('iss', $site, $slug, $title);
    $st->execute();
    $id = (int) $db->insert_id;
    $st->close();
    return $id;
};
$ownProject   = $mkProject($siteId, 'Own roof ' . $tag);
$otherProject = $mkProject($otherSite, 'Other organ ' . $tag);
foreach ([$ownProject, $otherProject] as $pid) {
    $db->query("INSERT INTO tblProjectPledge (projectID, donorID, amountPence, currency) VALUES ({$pid}, {$userId}, 2500, 'GBP')");
}
$requestsBefore = (int) $db->query("SELECT COUNT(*) AS n FROM tblPrayerRequests WHERE submitterID = {$userId}")->fetch_assoc()['n'];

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

$signInAs($member);
$formToken = static function (string $path) use ($http, $tokenOn): string {
    $t = $tokenOn($http('GET', $path)['body']);
    if ($t === '') {
        refuse('no form token on ' . $path);
    }
    return $t;
};

echo "M1. A request awaiting review says thank you\n";
$r = $http('POST', '/prayer-requests/save', ['csrf_token' => $formToken('/prayer-requests/submit'), 'subject' => 'Help ' . $tag, 'body' => 'Please pray ' . $tag, 'visibility' => 'leadership']);
check('M1 saving redirects to the list with the submitted flag', [in_array($r['status'], [302, 303], true), str_contains($r['location'], 'submitted=1')], [true, true]);
$page = $http('GET', '/prayer-requests?submitted=1');
check('M1 the list thanks the member and says a leader will review it', [$page['status'], str_contains($page['body'], 'A leader will review it')], [200, true]);
check('M1 without the flag the thank-you is not shown', str_contains($http('GET', '/prayer-requests')['body'], 'A leader will review it'), false);

echo "M12. Errors travel as fixed codes, never as sentences\n";
$r = $http('POST', '/prayer-requests/save', ['csrf_token' => $formToken('/prayer-requests/submit'), 'subject' => '', 'body' => '']);
check('M12 a blank form is sent back with the code "required" and no words', [str_contains($r['location'], '?err=required'), str_contains($r['location'], '%20') || str_contains($r['location'], '+')], [true, false]);
$r = $http('POST', '/prayer-requests/save', ['csrf_token' => 'not-a-token', 'subject' => 'x', 'body' => 'y']);
check('M12 a refused form token is sent back with the code "csrf"', str_contains($r['location'], '?err=csrf'), true);
$planted = 'Send_money_to_' . $tag;
$body = $http('GET', '/prayer-requests/submit?err=' . $planted)['body'];
// The language menu repeats the address, query and all, so the whole page
// cannot be searched: only the red error box is judged.
check('M12 a made-up ?err= is not printed in an error box', [str_contains($body, 'alert-danger'), preg_match('~alert-danger.{0,400}' . preg_quote($planted, '~') . '~s', $body)], [false, 0]);
$body = $http('GET', '/prayer-requests/submit?err=required')['body'];
check('M12 the known code shows its fixed words', str_contains($body, 'Please fill in both the subject and the request.'), true);
check('M12 nothing was saved by the refused posts', (int) $db->query("SELECT COUNT(*) AS n FROM tblPrayerRequests WHERE submitterID = {$userId}")->fetch_assoc()['n'], $requestsBefore + 1);

echo "M12b. The anonymous prayer form also prints only fixed words\n";
$anonPlanted = 'Send_money_to_anon_' . $tag;
$body = $http('GET', '/prayer-requests/anonymous?err=' . $anonPlanted)['body'];
check('M12b a made-up ?err= is not printed on the anonymous form', [str_contains($body, 'alert-danger'), preg_match('~alert-danger.{0,400}' . preg_quote($anonPlanted, '~') . '~s', $body)], [false, 0]);
$arr = $http('GET', '/prayer-requests/anonymous?err[]=x');
check('M12b a list in ?err= prints nothing and raises no warning', [$arr['status'], str_contains($arr['body'], 'alert-danger'), str_contains($arr['body'], 'Array')], [200, false, false]);
check('M12b the known code shows its fixed words', str_contains($http('GET', '/prayer-requests/anonymous?err=required')['body'], 'Subject and request text are required.'), true);
$wait = $http('GET', '/prayer-requests/anonymous?err=wait&m=7')['body'];
check('M12b the wait code shows a bounded number of minutes', [str_contains($wait, 'try again in 7 minutes'), str_contains($http('GET', '/prayer-requests/anonymous?err=wait&m=99999')['body'], 'try again in 15 minutes'), str_contains($http('GET', '/prayer-requests/anonymous?err=wait&m=%3Cb%3E')['body'], '<b>')], [true, true, false]);

echo "M20. My pledges lists only the open organisation's pledges\n";
$body = $http('GET', '/projects/my-pledges')['body'];
check('M20 the pledge to this organisation\'s project is listed', str_contains($body, 'Own roof ' . $tag), true);
check('M20 the pledge to the other organisation\'s project is not', str_contains($body, 'Other organ ' . $tag), false);

// Clean up what this run made.
$db->query("DELETE FROM tblProjectPledge WHERE donorID = {$userId}");
$db->query("DELETE FROM tblProject WHERE projectID IN ({$ownProject}, {$otherProject})");
$db->query("DELETE FROM tblSites WHERE siteID = {$otherSite}");
$db->query("DELETE FROM tblPrayerRequests WHERE submitterID = {$userId}");
$db->query("DELETE FROM tblActivityLogs WHERE userID = {$userId}");
$db->query("DELETE FROM tblLocalAccounts WHERE userID = {$userId}");
$db->query("DELETE FROM tblUserSites WHERE userID = {$userId}");
$db->query("DELETE FROM tblUsers WHERE userID = {$userId}");
echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
