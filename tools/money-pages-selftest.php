<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/money-pages-selftest.php
 *
 * The money pages, over real HTTP (money sweep, 16 December 2026): an expense
 * claim cannot be deleted through the API, a large claim needs a treasurer,
 * Gift Aid covers what the declaration says it covers, a gift goes to the
 * right person and leaves a trail, a project pledge is members-only until a
 * robot check is set up, and a refunded gift leaves the books.
 *
 * WHY IT DRIVES THE PAGES: every fault it guards was in a handler's own
 * statements or its own gate, so a test of the classes alone would pass on
 * the broken code.
 *
 * WHAT IT CANNOT DO: one worker, so no two requests overlap (a lock being
 * deleted is not caught here), one organisation, no e-mail is delivered and
 * no payment provider is contacted.
 *
 * Usage: SELFTEST_DB_NAME=selftest_money SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/money-pages-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9172). The database must already hold
 * web/_sql/full_schema.sql and nothing else may use it while this runs.
 * Refuses rather than skipping when anything is missing.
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
$child = sys_get_temp_dir() . $sep . 'money-pages-' . bin2hex(random_bytes(6));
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
// A stand-in for dompdf, which is never committed: it writes the HTML after a
// PDF-looking first line, so the real ExpensePdf and Pdf code run and write
// their real files. It shows nothing about dompdf itself.
$standIn = $child . $sep . 'web' . $sep . '_libraries' . $sep . 'dompdf';
if (is_dir($standIn) === false) {
    mkdir($standIn, 0700, true);
}
file_put_contents($standIn . $sep . 'autoload.inc.php', <<<'STANDIN'
<?php
declare(strict_types=1);
namespace Dompdf;
final class Options { public function set(string $key, mixed $value): void {} }
final class Dompdf {
    private string $html = '';
    public function __construct(?Options $options = null) {}
    public function loadHtml(string $html): void { $this->html = $html; }
    public function setPaper(string $size, string $orientation): void {}
    public function render(): void {}
    public function output(): string { return "%PDF-1.4\n% STAND-IN for tools/money-pages-selftest.php\n" . $this->html; }
}
STANDIN);
mkdir($child . $sep . 'sessions', 0700);
file_put_contents(
    $child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php',
    "<?php\n// Written by tools/money-pages-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/money-pages-selftest.php for ONE run. Test only.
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

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9172;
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

// ── The world ───────────────────────────────────────────────────────────────
$siteId = (int) ($db->query('SELECT MIN(siteID) AS s FROM tblSites')->fetch_assoc()['s'] ?? 0);
if ($siteId <= 0) {
    refuse('the database has no organisation');
}
$tag = 'mp' . bin2hex(random_bytes(4));
$password = 'Mp' . bin2hex(random_bytes(8)) . '!9x';
$hash = password_hash($password, PASSWORD_DEFAULT);
$people = [];

/** Run one statement with bound values; give back the rows of a SELECT. */
$q = static function (string $sql, array $args = []) use ($db): array {
    $st = $db->prepare($sql);
    if ($args !== []) {
        $types = '';
        foreach ($args as $a) {
            $types .= is_int($a) ? 'i' : 's';
        }
        $st->bind_param($types, ...$args);
    }
    $st->execute();
    $res  = $st->get_result();
    $rows = $res === false ? [] : $res->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
};
$val = static function (string $sql, array $args = []) use ($q): string {
    $rows = $q($sql, $args);
    return $rows === [] ? '(no row)' : (string) (array_values($rows[0])[0] ?? 'NULL');
};
$setting = static function (string $key, string $value) use ($q): void {
    $q('DELETE FROM tblSettings WHERE settingKey = ? AND siteID IS NULL', [$key]);
    $q('INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, ?, ?, ?, 0)', [$key, $value, $value]);
};

$makePerson = static function (string $label, bool $admin, string $name = '') use ($db, $q, $siteId, $tag, $hash, &$people): array {
    $email = $tag . $label . '@selftest.invalid';
    $name  = $name !== '' ? $name : 'Money Test ' . $label;
    $flag  = $admin === true ? 1 : 0;
    $q('INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin, isRootAdmin, createdAt) VALUES (?, ?, 1, ?, ?, NOW())', [$name, $email, $flag, $flag]);
    $userId = (int) $db->insert_id;
    $q('INSERT IGNORE INTO tblUserSites (siteID, userID, isSiteAdmin, isSiteRootAdmin, isActive) VALUES (?, ?, ?, ?, 1)', [$siteId, $userId, $flag, $flag]);
    $signIn = 'selftest-' . $tag . $label;
    $q('INSERT INTO tblLocalAccounts (userID, username, passwordHash, isVerified) VALUES (?, ?, ?, 1)', [$userId, $signIn, $hash]);
    $who = ['id' => $userId, 'signIn' => $signIn, 'name' => $name, 'email' => $email, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mp-' . $tag . $label . '.txt'];
    $people[] = $who;
    return $who;
};
$giveRole = static function (array $who, string $roleKey) use ($q, $val, $siteId): void {
    $roleId = $val('SELECT roleID FROM tblRoles WHERE siteID = ? AND roleKey = ? LIMIT 1', [$siteId, $roleKey]);
    if ($roleId === '(no row)') {
        refuse('this organisation has no ' . $roleKey . ' role');
    }
    $q('INSERT INTO tblUserRoles (userID, roleID, siteID) VALUES (?, ?, ?)', [$who['id'], (int) $roleId, $siteId]);
};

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
/** POST a form as the person signed in, with a fresh form token. */
$send = static function (string $path, array $fields) use ($http, $freshToken): array {
    return $http('POST', $path, ['csrf_token' => $freshToken()] + $fields);
};
/** The page a handler sent the person to, as text. */
$landing = static function (array $answer) use ($http): string {
    if ($answer['location'] === '') {
        return 'HTTP ' . $answer['status'] . ', sent nowhere: ' . substr($answer['body'], 0, 300);
    }
    $path = preg_replace('#^https?://[^/]+#', '', $answer['location']);
    return html_entity_decode($http('GET', (string) $path)['body'], ENT_QUOTES, 'UTF-8');
};
$visitor = ['jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mp-' . $tag . 'visitor.txt'];
$asVisitor = static function () use (&$state, $visitor): void {
    $state['jar'] = $visitor['jar'];
    @unlink($visitor['jar']);
};
register_shutdown_function(static function () use (&$people, $visitor): void {
    foreach ($people as $p) {
        @unlink($p['jar']);
    }
    @unlink($visitor['jar']);
});

foreach (['expenses', 'giving', 'projects'] as $app) {
    $setting($app . '.enabled', '1');
}
$setting('org.currency', 'GBP');
$setting('org.address.countryCode', 'GB');

$admin     = $makePerson('admin', true);
$member    = $makePerson('member', false);
$lead      = $makePerson('lead', false);
$treasurer = $makePerson('treasurer', false);
$giveRole($treasurer, 'treasurer');

$q('INSERT INTO tblDepts (siteID, deptName, deptCode, isActive) VALUES (?, ?, ?, 1)', [$siteId, 'Money test ' . $tag, substr($tag, 0, 8)]);
$deptId = (int) $db->insert_id;
$q('INSERT INTO tblUserDepts (userID, deptID, siteID, isDeptLead) VALUES (?, ?, ?, 1)', [$lead['id'], $deptId, $siteId]);

$makeClaim = static function (array $by, string $total, string $status = 'Pending', string $currency = 'GBP') use ($db, $q, $siteId, $deptId, $tag): int {
    $q('INSERT INTO tblExpenseClaims (siteID, userID, deptID, claimTitle, claimDate, totalAmount, status, `currency`) VALUES (?, ?, ?, ?, CURDATE(), ?, ?, ?)', [$siteId, $by['id'], $deptId, 'claim ' . $tag, $total, $status, $currency]);
    return (int) $db->insert_id;
};
$statusOf = static fn (int $id): string => $val('SELECT status FROM tblExpenseClaims WHERE claimID = ?', [$id]);

// =============================================================================
echo "A. The API's delete withdraws a claim and destroys nothing (F1)\n";
// =============================================================================
$apiDelete = static function (int $id) use ($http, $freshToken): array {
    return $http('POST', '/api/expenses/delete?id=' . $id, [], ['X-CSRF-Token: ' . $freshToken()]);
};
$claim = $makeClaim($member, '40.00');
$q("INSERT INTO tblExpenseClaimApprovals (claimID, userID, decision, approverRole) VALUES (?, ?, 'Approved', 'dept_lead')", [$claim, $lead['id']]);
$q("INSERT INTO tblExpenseClaimItems (claimID, itemName, unitCost, quantity, lineTotal) VALUES (?, 'item', 40.00, 1, 40.00)", [$claim]);
$q("INSERT INTO tblExpenseClaimFiles (claimID, fileLabel, storedFilename) VALUES (?, 'Claim_x_Pending.pdf', ?)", [$claim, 'claim_' . $claim . '.pdf']);
$other = $makePerson('other', false);
$signInAs($other);
$r = $apiDelete($claim);
check('A another member is answered as for a claim that does not exist', $r['status'], 404);
check('A ...and the claim is untouched', $statusOf($claim), 'Pending');
$signInAs($admin);
$r = $apiDelete($claim);
check('A an administrator is refused', $r['status'], 409);
check('A ...and the claim is untouched', $statusOf($claim), 'Pending');
$signInAs($member);
$r = $apiDelete($claim);
check('A the claimant is answered 200', $r['status'], 200);
check('A the claim still exists, as Withdrawn', $statusOf($claim), 'Withdrawn');
check('A the approval already given is kept', $val('SELECT COUNT(*) FROM tblExpenseClaimApprovals WHERE claimID = ?', [$claim]), '1');
check('A the line items are kept', $val('SELECT COUNT(*) FROM tblExpenseClaimItems WHERE claimID = ?', [$claim]), '1');
check('A the PDF is still pointed at by the claim', $val('SELECT COUNT(*) FROM tblExpenseClaimFiles WHERE claimID = ?', [$claim]), '1');
$r = $apiDelete($claim);
check('A asking again is refused: it is no longer waiting', $r['status'], 409);
foreach (['Approved', 'Reimbursed', 'Rejected'] as $done) {
    $c = $makeClaim($member, '10.00', $done);
    $r = $apiDelete($c);
    check("A a claim that is {$done} is refused and kept", [$r['status'], $statusOf($c)], [409, $done]);
}

// =============================================================================
echo "B. A claim above the threshold needs a treasurer as well as its department (F2)\n";
// =============================================================================
$decide = static function (array $who, int $id, string $decision = 'Approved') use ($signInAs, $send, $landing): string {
    $signInAs($who);
    return $landing($send('/expenses/approve/save', ['claimID' => (string) $id, 'decision' => $decision]));
};
$big = $makeClaim($member, '600.00');
$said = $decide($lead, $big);
check('B the department lead approving a 600 claim leaves it Pending', $statusOf($big), 'Pending');
check('B ...and is told it waits for a treasurer', str_contains($said, 'waiting for a treasurer'), true);
$decide($admin, $big);
check('B an administrator who is not a treasurer does not finish it either', $statusOf($big), 'Pending');
$signInAs($treasurer);
$list = $http('GET', '/expenses/approve')['body'];
check('B the treasurer is offered it on the approvals page', str_contains($list, 'data-claim-link="' . $big . '"'), true);
check('B ...marked as needing a treasurer', str_contains($list, 'data-needs-treasurer'), true);
check('B the claim page says what is still needed', str_contains($http('GET', '/expenses/view?id=' . $big)['body'], 'needs-treasurer-note'), true);
$decide($treasurer, $big);
check('B the treasurer approving it finishes it', $statusOf($big), 'Approved');
check('B ...recorded as a treasurer\'s approval', $val('SELECT approverRole FROM tblExpenseClaimApprovals WHERE claimID = ? AND userID = ?', [$big, $treasurer['id']]), 'treasury');

$first = $makeClaim($member, '600.00');
$decide($treasurer, $first);
check('B a treasurer approving FIRST does not stand in for the department', $statusOf($first), 'Pending');
$decide($lead, $first);
check('B ...and the department then finishes it', $statusOf($first), 'Approved');

$own = $makeClaim($treasurer, '600.00');
$said = $decide($treasurer, $own);
check('B a treasurer cannot approve their own claim', [$statusOf($own), $val('SELECT COUNT(*) FROM tblExpenseClaimApprovals WHERE claimID = ?', [$own])], ['Pending', '0']);

$no = $makeClaim($member, '600.00');
$decide($treasurer, $no, 'Rejected');
check('B a treasurer may reject a claim that waits for one', $statusOf($no), 'Rejected');

$small = $makeClaim($member, '500.00');
$signInAs($treasurer);
check('B a claim AT the threshold is not offered to a treasurer with no department', str_contains($http('GET', '/expenses/approve')['body'], 'data-claim-link="' . $small . '"'), false);
$decide($treasurer, $small);
check('B ...and they cannot decide it by hand', [$statusOf($small), $val('SELECT COUNT(*) FROM tblExpenseClaimApprovals WHERE claimID = ?', [$small])], ['Pending', '0']);
$decide($lead, $small);
check('B ...while the department alone finishes it, as before', $statusOf($small), 'Approved');

$foreign = $makeClaim($member, '20.00', 'Pending', 'USD');
$decide($lead, $foreign);
check('B a claim in another currency waits for a treasurer', $statusOf($foreign), 'Pending');

$q('INSERT INTO tblUserDepts (userID, deptID, siteID, isDeptLead) VALUES (?, ?, ?, 0)', [$member['id'], $deptId, $siteId]);
$both = $makePerson('leadtreasurer', false);
$giveRole($both, 'treasurer');
$q('INSERT INTO tblUserDepts (userID, deptID, siteID, isApprover) VALUES (?, ?, ?, 1)', [$both['id'], $deptId, $siteId]);
$q('UPDATE tblUserDepts SET isDeptLead = 0, isApprover = 1 WHERE userID = ? AND deptID = ?', [$lead['id'], $deptId]);
$mix = $makeClaim($member, '600.00');
$decide($both, $mix);
check('B somebody who is both a department approver and a treasurer finishes it in one', $statusOf($mix), 'Approved');
check('B ...recorded as both', $val('SELECT approverRole FROM tblExpenseClaimApprovals WHERE claimID = ?', [$mix]), 'dept_approver+treasury');
$q('UPDATE tblUserDepts SET isDeptLead = 1, isApprover = 0 WHERE userID = ? AND deptID = ?', [$lead['id'], $deptId]);
$q('DELETE FROM tblUserDepts WHERE userID IN (?, ?) AND deptID = ?', [$member['id'], $both['id'], $deptId]);

$setting('expenses.requireTreasuryApproval', 'false');
$off = $makeClaim($member, '600.00');
$decide($lead, $off);
check('B with the setting off, the department alone finishes a large claim', $statusOf($off), 'Approved');
$setting('expenses.requireTreasuryApproval', 'true');

// =============================================================================
echo "C. Gift Aid covers what the declaration says it covers (F3)\n";
// =============================================================================
$q('INSERT INTO tblGivingCategory (siteID, `name`, isActive) VALUES (?, ?, 1)', [$siteId, 'cat ' . $tag]);
$catId = (int) $db->insert_id;
$gift = static function (array $who, string $day, int $pence) use ($q, $db, $siteId, $catId): int {
    $q("INSERT INTO tblGivingEntry (siteID, donorID, categoryID, amountPence, `currency`, donatedAt) VALUES (?, ?, ?, ?, 'GBP', ?)", [$siteId, $who['id'], $catId, $pence, $day]);
    return (int) $db->insert_id;
};
$today   = date('Y-m-d');
$ago     = static fn (string $by): string => (new DateTimeImmutable($today))->modify($by)->format('Y-m-d');
$giver   = $makePerson('giver', false, 'Gina Giver ' . $tag);
$gift($giver, $ago('-9 months'), 5000);
$gift($giver, $ago('-5 years'), 7777);
$csv = static function () use ($signInAs, $treasurer, $http, $ago, $today): string {
    $signInAs($treasurer);
    return $http('GET', '/giving/hmrc-export?from=' . $ago('-6 years') . '&to=' . $ago('+1 year') . '&format=csv')['body'];
};
check('C with no declaration nothing is claimed (premise)', str_contains($csv(), '50.00'), false);
$signInAs($giver);
$send('/giving/gad-save', ['action' => 'accept', 'address' => '1 Old Road', 'postcode' => 'CB1 1AA']);
check('C a declaration made today is stored as covering from four years ago', $val('SELECT validFrom FROM tblGiftAidDeclaration WHERE donorID = ?', [$giver['id']]), $ago('-4 years'));
$file = $csv();
check('C a gift made nine months before it is in the claim file', str_contains($file, '50.00'), true);
check('C a gift made five years before it is not', str_contains($file, '77.77'), false);
$signInAs($giver);
$said = $landing($send('/giving/gad-save', ['action' => 'accept', 'address' => '1 Old Road', 'postcode' => 'CB1 1AA']));
check('C a second declaration while one is in force is refused', $val('SELECT COUNT(*) FROM tblGiftAidDeclaration WHERE donorID = ?', [$giver['id']]), '1');
$send('/giving/gad-save', ['action' => 'accept', 'replace' => '1', 'address' => '2 New Road', 'postcode' => 'CB2 2BB']);
check('C a new address ends the old declaration and makes a new one', $q('SELECT status, address FROM tblGiftAidDeclaration WHERE donorID = ? ORDER BY declarationID', [$giver['id']]), [['status' => 'lapsed', 'address' => '1 Old Road'], ['status' => 'active', 'address' => '2 New Road']]);
$decl = (int) $val("SELECT declarationID FROM tblGiftAidDeclaration WHERE donorID = ? AND status = 'active'", [$giver['id']]);
$stranger = $makePerson('stranger', false);
$signInAs($stranger);
$send('/giving/gad-save', ['action' => 'cancel', 'declarationID' => (string) $decl]);
check('C another member cannot stop it', $val('SELECT status FROM tblGiftAidDeclaration WHERE declarationID = ?', [$decl]), 'active');
$send('/giving/gad-save', ['action' => 'withdraw', 'declarationID' => (string) $decl]);
check('C ...nor withdraw it', $val('SELECT status FROM tblGiftAidDeclaration WHERE declarationID = ?', [$decl]), 'active');
$signInAs($giver);
$send('/giving/gad-save', ['action' => 'cancel', 'declarationID' => (string) $decl]);
check('C the donor can stop their own', $val('SELECT status FROM tblGiftAidDeclaration WHERE declarationID = ?', [$decl]), 'lapsed');
// Move the end of both into the past, so "after it ended" has a date to use.
$q('UPDATE tblGiftAidDeclaration SET validTo = ? WHERE donorID = ?', [$ago('-1 month'), $giver['id']]);
$gift($giver, $ago('-3 days'), 3333);
$file = $csv();
check('C a gift made while the declaration stood is still claimed after it was stopped', str_contains($file, '50.00'), true);
check('C a gift made after it was stopped is not', str_contains($file, '33.33'), false);
$signInAs($giver);
$mine = $http('GET', '/giving/my-statement?from=' . $ago('-6 years') . '&to=' . $today)['body'];
$stmtCsvSays = $val("SELECT COALESCE(SUM(e.amountPence), 0) FROM tblGivingEntry e WHERE e.donorID = ? AND EXISTS (SELECT 1 FROM tblGiftAidDeclaration d WHERE d.donorID = e.donorID AND d.status = 'lapsed' AND d.validFrom <= e.donatedAt AND d.validTo >= e.donatedAt)", [$giver['id']]);
check('C (premise) exactly the 50.00 gift is covered', $stmtCsvSays, '5000');
// #614: with the PDF library taken away, the member gets a page that says what
// to do, and the health page says the library is missing.
$loader = $standIn . $sep . 'autoload.inc.php';
rename($loader, $loader . '.away');
$noPdf = $http('GET', '/giving/my-statement');
check('C #614 without the PDF library a member gets a whole page that says what to do', [$noPdf['status'], str_contains($noPdf['body'], 'Statements cannot be made at the moment. Nothing is wrong with your gifts.'), str_contains($noPdf['body'], 'Please tell an administrator'), str_contains($noPdf['body'], '</html>')], [503, true, true, true]);
$signInAs($admin);
$health = $http('GET', '/admin/maintenance/health')['body'];
check('C #614 ...and the health page shows the PDF library as missing', [str_contains($health, 'PDF library'), str_contains($health, 'Upload the dompdf library')], [true, true]);
rename($loader . '.away', $loader);
$health = $http('GET', '/admin/maintenance/health')['body'];
check('C #614 ...and as installed once it is back', [str_contains($health, 'PDF files can be made.'), str_contains($health, 'Upload the dompdf library')], [true, false]);
$signInAs($giver);
// The statement's own words, built by the portal's class in a child process of the scratch copy.
$q('UPDATE tblGiftAidDeclaration SET status = ? WHERE donorID = ?', ['withdrawn', $giver['id']]);
check('C a declaration withdrawn as never valid claims nothing, past gifts included', str_contains($csv(), '50.00'), false);
$q('UPDATE tblGiftAidDeclaration SET status = ?, validTo = NULL WHERE donorID = ?', ['lapsed', $giver['id']]);
check('C a stopped declaration with no end date claims nothing', str_contains($csv(), '50.00'), false);
$q("UPDATE tblGiftAidDeclaration SET status = 'active', validTo = NULL WHERE declarationID = ?", [$decl]);
$signInAs($treasurer);
$send('/giving/gad-save', ['action' => 'end', 'declarationID' => (string) $decl]);
check('C a treasurer can record that the donor stopped it', $val('SELECT CONCAT(status, " ", validTo) FROM tblGiftAidDeclaration WHERE declarationID = ?', [$decl]), 'lapsed ' . $today);
$q("UPDATE tblGiftAidDeclaration SET status = 'active', validTo = NULL WHERE declarationID = ?", [$decl]);
$signInAs($treasurer);
$preview = $http('GET', '/giving/statements?from=' . $ago('-6 years') . '&to=' . $today)['body'];
check('C the statements preview shows the same eligible total as the claim file (50.00 + 33.33)', str_contains($preview, '83.33'), true);
$file = $csv();
check('C ...and the claim file holds both', [str_contains($file, '50.00'), str_contains($file, '33.33'), str_contains($file, '77.77')], [true, true, false]);

// =============================================================================
echo "D. A gift goes to the right person, and a change or deletion leaves a trail (F4, F5, F8)\n";
// =============================================================================
$mia1 = $makePerson('mia1', false, 'Mia Same ' . $tag);
$mia2 = $makePerson('mia2', false, 'Mia Same ' . $tag);
$record = static function (array $fields) use ($signInAs, $treasurer, $send, $landing, $catId): string {
    $signInAs($treasurer);
    return $landing($send('/giving/entry-save', $fields + ['categoryID' => (string) $catId, 'amount' => '12.34', 'donatedAt' => date('Y-m-d'), 'method' => 'cash']));
};
$entries = static fn (): string => $val('SELECT COUNT(*) FROM tblGivingEntry');
$n = $entries();
$said = $record(['donorName' => 'Mia Same ' . $tag]);
check('D a name two members share is refused', [$entries(), str_contains($said, 'More than one member has that name')], [$n, true]);
check('D ...and what was typed is still in the form', str_contains($said, 'value="12.34"'), true);
$record(['donorName' => 'Mia Same ' . $tag . ' [#' . $mia2['id'] . ']']);
check('D the second Mia, picked by her number, gets her gift', $val('SELECT donorID FROM tblGivingEntry ORDER BY entryID DESC LIMIT 1'), (string) $mia2['id']);
$record(['donorName' => $member['name']]);
check('D a name only one member has is still enough', $val('SELECT donorID FROM tblGivingEntry ORDER BY entryID DESC LIMIT 1'), (string) $member['id']);
$n = $entries();
$said = $record(['donorName' => 'Nobody Atall ' . $tag]);
check('D a name no member has is not recorded without saying so', [$entries(), str_contains($said, 'No member has that name')], [$n, true]);
$record(['donorName' => 'Nobody Atall ' . $tag, 'nonMember' => '1']);
check('D ...and is recorded once the treasurer says they are not a member', $val('SELECT CONCAT(COALESCE(donorID, "none"), "|", donorName) FROM tblGivingEntry ORDER BY entryID DESC LIMIT 1'), 'none|Nobody Atall ' . $tag);
$record(['donorName' => 'Somebody [#99999999]']);
check('D a number that is no member here is refused', $val('SELECT donorName FROM tblGivingEntry ORDER BY entryID DESC LIMIT 1'), 'Nobody Atall ' . $tag);
foreach (['2026-02-31' => 'does not exist', 'next monday' => 'does not exist', '1900-01-05' => 'before 1990', date('Y-m-d', strtotime('+2 days')) => 'in the future'] as $day => $words) {
    $signInAs($treasurer);
    $n = $entries();
    $r = $send('/giving/entry-save', ['donorName' => '', 'categoryID' => (string) $catId, 'amount' => '5.00', 'donatedAt' => (string) $day, 'method' => 'cash']);
    check("D a gift dated {$day} is refused with words, not a 500", [in_array($r['status'], [302, 303], true), $entries(), str_contains($landing($r), $words)], [true, $n, true]);
}

$record(['donorName' => 'Mia Same ' . $tag . ' [#' . $mia1['id'] . ']', 'notes' => 'private words ' . $tag]);
$entry = (int) $val('SELECT MAX(entryID) FROM tblGivingEntry');
$signInAs($treasurer);
check('D the change link opens the gift in the form', str_contains($http('GET', '/giving/manage?edit=' . $entry)['body'], 'Change entry #' . $entry), true);
$record(['entryID' => (string) $entry, 'donorName' => 'Mia Same ' . $tag . ' [#' . $mia2['id'] . ']', 'amount' => '21.00', 'notes' => 'private words ' . $tag]);
check('D a gift can be changed, to another member and amount', $val('SELECT CONCAT(donorID, "|", amountPence) FROM tblGivingEntry WHERE entryID = ?', [$entry]), $mia2['id'] . '|2100');
$audit = $val("SELECT CONCAT_WS('|', COALESCE(oldValue, ''), COALESCE(newValue, ''), COALESCE(changeSet, '')) FROM tblAuditTrail WHERE tableName = 'tblGivingEntry' AND recordID = ? ORDER BY 1 DESC LIMIT 1", [$entry]);
check('D ...and the change history holds the old and the new figures', [str_contains($audit, '1234'), str_contains($audit, '2100')], [true, true]);
$signInAs($member);
$r = $send('/giving/entry-save', ['entryID' => (string) $entry, 'categoryID' => (string) $catId, 'amount' => '1.00', 'donatedAt' => date('Y-m-d')]);
check('D an ordinary member cannot change a gift', [$r['status'], $val('SELECT amountPence FROM tblGivingEntry WHERE entryID = ?', [$entry])], [403, '2100']);
$r = $send('/giving/entry-delete', ['entryID' => (string) $entry]);
check('D ...nor delete one', [$r['status'], $val('SELECT COUNT(*) FROM tblGivingEntry WHERE entryID = ?', [$entry])], [403, '1']);
$signInAs($treasurer);
$send('/giving/entry-delete', ['entryID' => (string) $entry]);
check('D a treasurer can delete it', $val('SELECT COUNT(*) FROM tblGivingEntry WHERE entryID = ?', [$entry]), '0');
$hist = $q("SELECT * FROM tblAuditTrail WHERE tableName = 'tblGivingEntry' AND recordID = ?", [$entry]);
$all  = (string) json_encode($hist);
check('D ...and the change history says what was deleted', [count($hist) > 0, str_contains($all, '2100'), str_contains($all, (string) $mia2['id'])], [true, true, true]);
check('D ...without the free-text notes', str_contains($all, 'private words'), false);
check('D ...and the activity line names the amount', str_contains($val("SELECT activityDescription FROM tblActivityLogs WHERE activityDescription LIKE ? ORDER BY 1 DESC LIMIT 1", ['Deleted entry #' . $entry . ':%']), '21'), true);

// =============================================================================
echo "E. Project pledges (F6)\n";
// =============================================================================
$mkProject = static function (string $slug, ?string $ends) use ($q, $siteId, $admin): int {
    $q("INSERT INTO `tblProject` (`siteID`, `slug`, `title`, `targetAmountPence`, `status`, `isPublic`, `createdByID`, `currency`, `endsAt`) VALUES (?, ?, ?, 100000, 'active', 1, ?, 'GBP', ?)", [$siteId, $slug, 'Roof ' . $slug, $admin['id'], $ends]);
    return (int) $q('SELECT MAX(`projectID`) AS n FROM `tblProject`')[0]['n'];
};
$pid   = $mkProject('roof-' . $tag, null);
$oldId = $mkProject('old-' . $tag, $ago('-3 days'));
$pledges = static fn (): string => $val('SELECT COUNT(*) FROM tblProjectPledge');
$slugOf = 'roof-' . $tag;

$asVisitor();
$page = $http('GET', '/projects/view?slug=' . $slugOf);
check('E with no captcha set up, a visitor is asked to sign in', [$page['status'], str_contains($page['body'], 'data-sign-in-to-pledge'), str_contains($page['body'], 'name="amount"')], [200, true, false]);
$n = $pledges();
$r = $http('POST', '/projects/pledge', ['csrf_token' => $tokenOn($http('GET', '/login')['body']), 'slug' => $slugOf, 'amount' => '25.00', 'donorName' => 'Spam Bot', 'message' => 'buy pills']);
check('E ...and a visitor who posts anyway pledges nothing, and is told why', [$pledges(), str_contains($landing($r), 'Please sign in to pledge')], [$n, true]);

$signInAs($member);
$page = $http('GET', '/projects/view?slug=' . $slugOf);
check('E a member gets the form, with Anonymous ticked and who can see the list said', [preg_match('/name="isAnonymous" value="1" checked/', $page['body']), str_contains($page['body'], 'This list can be seen by anyone')], [1, true]);
$send('/projects/pledge', ['slug' => $slugOf, 'amount' => '25.00', 'message' => 'rude words ' . $tag]);
$pl = (int) $val('SELECT COALESCE(MAX(pledgeID), 0) FROM tblProjectPledge WHERE projectID = ?', [$pid]);
check('E a member can pledge', $pl > 0, true);

$page = $http('GET', '/projects/view?slug=old-' . $tag);
check('E an appeal past its end date shows no form', [str_contains($page['body'], 'data-pledges-closed'), str_contains($page['body'], 'name="amount"')], [true, false]);
$n = $pledges();
$send('/projects/pledge', ['slug' => 'old-' . $tag, 'amount' => '25.00']);
check('E ...and takes no pledge', $pledges(), $n);

$r = $send('/projects/fulfil', ['pledgeID' => (string) $pl, 'action' => 'cancel']);
check('E a member cannot cancel a pledge', [$r['status'], $val('SELECT COUNT(*) FROM tblProjectPledge WHERE pledgeID = ? AND cancelledAt IS NULL', [$pl])], [403, '1']);
$signInAs($admin);
$send('/projects/fulfil', ['pledgeID' => (string) $pl, 'action' => 'cancel']);
check('E an administrator can, and the row is kept and marked', $val('SELECT CONCAT(cancelledByID, "|", cancelledAt IS NOT NULL) FROM tblProjectPledge WHERE pledgeID = ?', [$pl]), $admin['id'] . '|1');
check('E ...it is logged', $val("SELECT COUNT(*) FROM tblActivityLogs WHERE activityDescription = ?", ['Cancelled pledge #' . $pl]), '1');
$page = $http('GET', '/projects/contributors?slug=' . $slugOf);
check('E ...gone from the public list, message and all', [$page['status'], str_contains($page['body'], 'rude words ' . $tag)], [200, false]);
$page = $http('GET', '/projects/view?slug=' . $slugOf);
check('E ...and out of the totals', [str_contains($page['body'], '0 pledges'), str_contains($page['body'], 'pending')], [true, false]);
$signInAs($admin);
$send('/projects/fulfil', ['pledgeID' => (string) $pl]);
check('E a cancelled pledge cannot be marked paid', $val('SELECT COUNT(*) FROM tblProjectPledge WHERE pledgeID = ? AND fulfilledAt IS NULL', [$pl]), '1');

$signInAs($admin);
$n = $val('SELECT COUNT(*) FROM tblProject');
$r = $send('/projects/manage-save', ['title' => 'Backwards ' . $tag, 'targetAmount' => '100.00', 'status' => 'active', 'startedAt' => $today, 'endsAt' => $ago('-10 days')]);
check('E an end date before the start date is refused', [$val('SELECT COUNT(*) FROM tblProject'), str_contains($landing($r), 'end date is before the start date')], [$n, true]);

// =============================================================================
echo "F. Submitting a claim from a phone (F9, F14)\n";
// =============================================================================
$signInAs($member);
$token  = $freshToken();
$fields = ['csrf_token' => $token, 'deptID' => (string) $deptId, 'claimTitle' => 'Phone claim ' . $tag, 'itemDesc' => ['Taxi'], 'itemQty' => ['1'], 'itemUnit' => ['8.50']];
$count  = static fn (): string => $val('SELECT COUNT(*) FROM tblExpenseClaims WHERE claimTitle = ?', ['Phone claim ' . $tag]);
$http('POST', '/expenses/submit/save', $fields);
check('F a claim is submitted', $count(), '1');
$phoneId = $val('SELECT claimID FROM tblExpenseClaims WHERE claimTitle = ?', ['Phone claim ' . $tag]);
$r = $http('POST', '/expenses/submit/save', $fields);
check('F a second press of the same form says it was already submitted, and makes no second claim', [$count(), str_contains($landing($r), 'Your claim #' . $phoneId . ' was already submitted')], ['1', true]);
$stale = ['csrf_token' => 'stale', 'claimTitle' => 'Kept typing ' . $tag] + $fields;
$r    = $http('POST', '/expenses/submit/save', $stale, ['Sec-Fetch-Site: same-origin']);
$said = $landing($r);
check('F a stale form from this site says it had expired and keeps the typing', [str_contains($said, 'This form had expired'), str_contains($said, 'Kept typing ' . $tag)], [true, true]);
$r    = $http('POST', '/expenses/submit/save', ['claimTitle' => 'Planted ' . $tag] + $stale, ['Sec-Fetch-Site: cross-site']);
$said = $landing($r);
check('F ...but a post from another website keeps nothing', [str_contains($said, 'Invalid CSRF token.'), str_contains($said, 'Planted ' . $tag)], [true, false]);
$page = $http('GET', '/expenses/submit')['body'];
check('F the form has the jump button, the tap wording and the one-press script', [str_contains($page, 'id="new-claim-jump"'), str_contains($page, 'Tap to choose files or take a photo'), str_contains($page, 'claimSubmit.disabled = true')], [true, true, true]);
check('F amounts ask a phone for the number pad', str_contains($page, 'inputmode="decimal" name="itemUnit[]"'), true);

$q("UPDATE `tblExpenseClaims` SET `status` = 'Reimbursed' WHERE `claimID` = ?", [(int) $phoneId]);
$q('INSERT INTO `tblExpenseClaimPayments` (`claimID`, `payReference`, `paidByID`) VALUES (?, ?, ?)', [(int) $phoneId, 'BACS-' . $tag, $treasurer['id']]);
$q("INSERT INTO `tblExpenseClaimFiles` (`claimID`, `fileLabel`, `storedFilename`, `fileSize`) VALUES (?, 'tiny.pdf', 'tiny.pdf', 312), (?, 'photo.jpg', 'photo.jpg', 4928307)", [(int) $phoneId, (int) $phoneId]);
$page = $http('GET', '/expenses/view?id=' . $phoneId)['body'];
check('F a payment with no amount of its own shows the claim total', preg_match('/Amount: <\/span>\s*[^<]*8\.50/', $page), 1);
check('F file sizes read as bytes and MB', [str_contains($page, '312 bytes'), str_contains($page, '4.7 MB')], [true, true]);

// =============================================================================
echo "G. Who is told about a claim, and each stage's own PDF (F10, F12)\n";
// =============================================================================
$setting('expenses.emailNotifications', 'true');
$setting('mail.defaultFromAddress', 'portal@selftest.invalid');
$setting('expenses.requireTreasuryApproval', 'false');
// One message goes to each person (#1222), so "who was told" is every send-log
// line with this subject. The lines are joined by " | ": a comma inside ONE
// line would mean two people shared a To: line.
$sentTo = static function (string $subjectLike) use ($q): string {
    $rows = $q('SELECT `toRecipients` FROM `tblEmailLog` WHERE `subject` LIKE ? ORDER BY `emailLogID`', [$subjectLike]);
    return $rows === [] ? '(no message)' : implode(' | ', array_column($rows, 'toRecipients'));
};
$has = static fn (string $list, array $who): bool => str_contains($list, $who['email']);
$submitTo = static function (int $dept, string $title) use ($signInAs, $member, $send, $landing, $val): array {
    $signInAs($member);
    $r = $send('/expenses/submit/save', ['deptID' => (string) $dept, 'claimTitle' => $title, 'itemDesc' => ['Paper'], 'itemQty' => ['1'], 'itemUnit' => ['12.00']]);
    return [(int) $val('SELECT COALESCE(MAX(claimID), 0) FROM tblExpenseClaims WHERE claimTitle = ?', [$title]), $landing($r)];
};
[$told, $said] = $submitTo($deptId, 'Told claim ' . $tag);
$to = $sentTo('%New Expense Claim #' . $told . ' %');
check('G a new claim goes to the department lead and the treasurer, not the claimant', [$has($to, $lead), $has($to, $treasurer), $has($to, $member)], [true, true, false]);
check('G ...in one message each, so neither sees the other\'s address', [str_contains($to, ','), count(explode(' | ', $to)) >= 2], [false, true]);
check('G ...and a department with an approver gets no "no approver" sentence', str_contains($said, 'no approver yet'), false);
$q('INSERT INTO `tblDepts` (`siteID`, `deptName`, `isActive`) VALUES (?, ?, 1)', [$siteId, 'Orphan ' . $tag]);
$orphan = (int) $val('SELECT MAX(deptID) FROM tblDepts');
[$lonely, $said] = $submitTo($orphan, 'Lonely claim ' . $tag);
check('G a claim for a department with no approver goes to the administrators', $has($sentTo('%New Expense Claim #' . $lonely . ' %'), $admin), true);
check('G ...and the claimant is told it waits for an administrator', str_contains($said, 'This department has no approver yet'), true);

$signInAs($member);
$send('/expenses/edit/save', ['claimID' => (string) $told, 'deptID' => (string) $deptId, 'claimTitle' => 'Told claim ' . $tag, 'itemDesc' => ['Paper'], 'itemQty' => ['2'], 'itemUnit' => ['12.00']]);
$to = $sentTo('%Expense Claim #' . $told . ' was changed%');
check('G changing the claim tells the approvers again', [$has($to, $lead), $has($to, $member)], [true, false]);
check('G ...with the new PDF attached', $val('SELECT attachmentCount FROM tblEmailLog WHERE subject LIKE ? ORDER BY emailLogID DESC LIMIT 1', ['%#' . $told . ' was changed%']) !== '(no row)', true);

$pdfDir  = $child . $sep . 'web' . $sep . '_uploads' . $sep . 'pdfs' . $sep;
$pending = $pdfDir . 'claim_' . $told . '_pending.pdf';
$before  = is_file($pending) ? (string) hash_file('sha256', $pending) : '(missing)';
check('G the pending form has its own file', $before !== '(missing)', true);
$decide($lead, $told, 'Rejected');
check('G the claim is rejected', $statusOf($told), 'Rejected');
$rejected = $pdfDir . 'claim_' . $told . '_not-approved.pdf';
check('G the decision made a second file', is_file($rejected), true);
check('G ...and left the pending one exactly as it was', is_file($pending) ? hash_file('sha256', $pending) : '(missing)', $before);
check('G ...and the two differ', is_file($rejected) && hash_file('sha256', $rejected) !== $before, true);
$to = $sentTo('%Expense Claim #' . $told . ' Not Approved%');
check('G a rejection goes to the claimant and the approvers', [$has($to, $member), $has($to, $lead)], [true, true]);
$signInAs($member);
$dl = $http('GET', '/expenses/claim-pdf?claim=' . $told);
check('G the claim page\'s link serves the newest version', [$dl['status'], hash('sha256', $dl['body'])], [200, is_file($rejected) ? hash_file('sha256', $rejected) : '']);

// =============================================================================
echo "H. A refunded online gift is no longer counted (F7)\n";
// =============================================================================
$secret = 'whsec_selftest_' . $tag;
$setting('payments.enabled', '1');
$setting('payments.stripe.webhookSecret', $secret);
$payer = $makePerson('payer', false);
$mkPaid = static function (string $intent, int $pence, string $purpose, string $ref) use ($q, $val, $siteId, $payer): int {
    $q("INSERT INTO `tblPayment` (`siteID`, `userID`, `provider`, `providerRef`, `amountPence`, `currency`, `status`, `purpose`, `purposeRef`) VALUES (?, ?, 'stripe', ?, ?, 'GBP', 'succeeded', ?, ?)", [$siteId, $payer['id'], $intent, $pence, $purpose, $ref]);
    return (int) $val('SELECT MAX(paymentID) FROM tblPayment');
};
$refundNotice = static function (string $intent, bool $full, string $with) use ($http, $port): array {
    $body = (string) json_encode(['id' => 'evt_' . bin2hex(random_bytes(6)), 'type' => 'charge.refunded', 'data' => ['object' => ['payment_intent' => $intent, 'refunded' => $full]]]);
    $t    = time();
    $ch   = curl_init('http://127.0.0.1:' . $port . '/payments/webhook?provider=stripe');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Stripe-Signature: t=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $body, $with)]]);
    $out = (string) curl_exec($ch);
    return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $out];
};
$p1 = $mkPaid('pi_full_' . $tag, 3131, 'giving', (string) $catId);
$q("INSERT INTO `tblGivingEntry` (`siteID`, `donorID`, `categoryID`, `amountPence`, `currency`, `donatedAt`, `method`, `reference`) VALUES (?, ?, ?, 3131, 'GBP', CURDATE(), 'card', ?)", [$siteId, $payer['id'], $catId, 'payment:' . $p1]);
$g1 = (int) $val('SELECT MAX(entryID) FROM tblGivingEntry');
$p2 = $mkPaid('pi_part_' . $tag, 4242, 'giving', (string) $catId);
$q("INSERT INTO `tblGivingEntry` (`siteID`, `donorID`, `categoryID`, `amountPence`, `currency`, `donatedAt`, `method`, `reference`) VALUES (?, ?, ?, 4242, 'GBP', CURDATE(), 'card', ?)", [$siteId, $payer['id'], $catId, 'payment:' . $p2]);
$g2 = (int) $val('SELECT MAX(entryID) FROM tblGivingEntry');
$q("INSERT INTO `tblGiftAidDeclaration` (`siteID`, `donorID`, `validFrom`, `status`) VALUES (?, ?, '2000-01-01', 'active')", [$siteId, $payer['id']]);
$refunded = static fn (int $id): string => $val('SELECT refundedAt IS NOT NULL FROM tblGivingEntry WHERE entryID = ?', [$id]);
[$code] = $refundNotice('pi_full_' . $tag, true, 'not-the-secret');
check('H a notice with the wrong signature changes nothing', [$code, $refunded($g1)], [401, '0']);
[$code] = $refundNotice('pi_full_' . $tag, true, $secret);
check('H a full refund marks the gift refunded', [$code, $refunded($g1)], [200, '1']);
$refundNotice('pi_part_' . $tag, false, $secret);
check('H a part refund leaves the gift counted', $refunded($g2), '0');
check('H ...and is logged for a treasurer to check', $val("SELECT COUNT(*) FROM tblActivityLogs WHERE activityDescription LIKE ?", ['Payment #' . $p2 . ' was refunded in part%']), '1');
$signInAs($treasurer);
$csv = $http('GET', '/giving/hmrc-export?from=' . $ago('-1 month') . '&to=' . $ago('+1 day') . '&format=csv')['body'];
check('H the Gift Aid claim file leaves the refunded gift out and keeps the other', [str_contains($csv, '31.31'), str_contains($csv, '42.42')], [false, true]);
$page = $http('GET', '/giving/reports?from=' . $ago('-1 month') . '&to=' . $today)['body'];
check('H the treasurer\'s reports leave it out of the donor\'s total', [str_contains($page, '73.73'), str_contains($page, '42.42')], [false, true]);
$page = $http('GET', '/giving/manage')['body'];
check('H the gift is still listed, marked Refunded', str_contains($page, 'data-entry-refunded="' . $g1 . '"'), true);
$signInAs($payer);
$page = $http('GET', '/giving')['body'];
check('H the giver\'s own page does not show it as giving', [str_contains($page, '31.31'), str_contains($page, '42.42')], [false, true]);

$q("INSERT INTO `tblProjectPledge` (`projectID`, `donorID`, `amountPence`, `currency`, `fulfilledAt`) VALUES (?, ?, 5000, 'GBP', NOW())", [$pid, $payer['id']]);
$paidPledge = (int) $val('SELECT MAX(pledgeID) FROM tblProjectPledge');
$mkPaid('pi_pledge_' . $tag, 5000, 'pledge', (string) $paidPledge);
$refundNotice('pi_pledge_' . $tag, true, $secret);
check('H a pledge paid online and refunded is unpaid again', $val('SELECT fulfilledAt IS NULL FROM tblProjectPledge WHERE pledgeID = ?', [$paidPledge]), '1');


// ── J. Two fixes from the independent check ─────────────────────────────────
echo "\nJ. Withdrawing an ended declaration, and a claim nobody can approve\n";
$setting('org.address.countryCode', 'GB');
$jDonor = $makePerson('jdonor', false);
$jTreas = $makePerson('jtreasurer', false);
$giveRole($jTreas, 'treasurer');
$q("INSERT INTO `tblGiftAidDeclaration` (`siteID`, `donorID`, `status`, `validFrom`, `validTo`, `address`, `postcode`) VALUES (?, ?, 'lapsed', ?, ?, '9 Ended Road', 'CB9 9ZZ')", [$siteId, $jDonor['id'], $ago('-2 years'), $ago('-1 month')]);
$jDecl = (int) $db->insert_id;
$q("INSERT INTO `tblGivingEntry` (`siteID`, `categoryID`, `donorID`, `amountPence`, `currency`, `donatedAt`, `method`) SELECT ?, MIN(`categoryID`), ?, 98765, 'GBP', ?, 'cash' FROM `tblGivingCategory`", [$siteId, $jDonor['id'], $ago('-6 months')]);
$signInAs($jTreas);
$jExport = '/giving/hmrc-export?from=' . $ago('-1 year') . '&to=' . $today;
check('J01 an ended declaration\'s past gift is in the claim file (premise)', str_contains($http('GET', $jExport)['body'], '987.65'), true);
$jPage = $http('GET', '/giving/gift-aid')['body'];
check('J02 the treasurer is offered "It was never valid" on the ended row', preg_match('/value="withdraw">\s*<input type="hidden" name="declarationID" value="' . $jDecl . '"/', $jPage), 1);
check('J03 ...and not "Donor has stopped it"', preg_match('/value="end">\s*<input type="hidden" name="declarationID" value="' . $jDecl . '"/', $jPage), 0);
$signInAs($jDonor);
$send('/giving/gad-save', ['action' => 'withdraw', 'declarationID' => (string) $jDecl]);
check('J04 somebody who is not a treasurer cannot withdraw it', $val('SELECT `status` FROM `tblGiftAidDeclaration` WHERE `declarationID` = ?', [$jDecl]), 'lapsed');
$signInAs($jTreas);
$send('/giving/gad-save', ['action' => 'end', 'declarationID' => (string) $jDecl]);
check('J05 "end" does nothing to a row that has already ended', $val('SELECT CONCAT(`status`, " ", `validTo`) FROM `tblGiftAidDeclaration` WHERE `declarationID` = ?', [$jDecl]), 'lapsed ' . $ago('-1 month'));
$send('/giving/gad-save', ['action' => 'withdraw', 'declarationID' => (string) $jDecl]);
check('J06 the treasurer withdraws it, keeping the day it ended', $val('SELECT CONCAT(`status`, " ", `validTo`) FROM `tblGiftAidDeclaration` WHERE `declarationID` = ?', [$jDecl]), 'withdrawn ' . $ago('-1 month'));
check('J07 its gift has left the claim file', str_contains($http('GET', $jExport)['body'], '987.65'), false);

$jNote = static function (int $claimId) use ($http): string {
    $body = html_entity_decode($http('GET', '/expenses/view?id=' . $claimId)['body'], ENT_QUOTES, 'UTF-8');
    return preg_match('/id="no-treasurer-note">([^<]*)</', $body, $m) === 1 ? $m[1] : '(none)';
};
$setting('expenses.requireTreasuryApproval', 'true');
$jClaim = $makeClaim($member, '900.00');
$signInAs($admin);
check('J08 (premise) the claim waits for a treasurer', str_contains($http('GET', '/expenses/view?id=' . $jClaim)['body'], 'needs-treasurer-note'), true);
check('J08 with another treasurer in place, nothing is said', $jNote($jClaim), '(none)');
$q("DELETE ur FROM `tblUserRoles` ur JOIN `tblRoles` r ON r.`roleID` = ur.`roleID` WHERE r.`roleKey` = 'treasurer'");
$said = $jNote($jClaim);
check('J09 with no treasurer, the claim page says so', str_contains($said, 'nobody has the Treasurer role'), true);
check('J10 ...and what an administrator can do', str_contains($said, 'give somebody else the Treasurer role') && str_contains($said, 'switch off the rule'), true);
check('J11 ...and so does the approvals page', str_contains($http('GET', '/expenses/approve')['body'], 'data-no-treasurer'), true);
$jOwn = $makeClaim($jTreas, '900.00');
$giveRole($jTreas, 'treasurer');
check('J12 when the only treasurer is the claimant, the claim page says that', str_contains($jNote($jOwn), 'the only person with the Treasurer role is the person making this claim'), true);
check('J13 ...while a claim by somebody else can be approved, and says nothing', $jNote($jClaim), '(none)');

// ── I. Gift Aid is offered only in the UK; unread settings are gone (P9) ────
echo "\nI. Gift Aid by country, and the statement label\n";
$iUser = $makePerson('igiver', false);
$signInAs($iUser);
$setting('org.address.countryCode', 'GB');
$pageGB = $http('GET', '/giving', [], []);
check('I01 in the UK the My Giving page offers Gift Aid', strpos($pageGB['body'], 'giving/gift-aid') !== false, true);
$setting('org.address.countryCode', 'FR');
$pageFR = $http('GET', '/giving', [], []);
check('I02 outside the UK it does not', strpos($pageFR['body'], '</html>') !== false && strpos($pageFR['body'], 'giving/gift-aid') === false, true);
$gaFR = $http('GET', '/giving/gift-aid', [], []);
check('I03 outside the UK the Gift Aid page has no acceptance form', strpos($gaFR['body'], 'data-gift-aid-not-offered') !== false && strpos($gaFR['body'], 'value="accept"') === false, true);
$send('/giving/gad-save', ['action' => 'accept', 'address' => '1 Rue Neuve', 'postcode' => '75001']);
check('I04 outside the UK a posted declaration is refused', (int) $val('SELECT COUNT(*) FROM `tblGiftAidDeclaration` WHERE `donorID` = ' . (int) $iUser['id']) === 0, true);
$q("INSERT INTO `tblGiftAidDeclaration` (`siteID`, `donorID`, `status`, `validFrom`, `address`, `postcode`) VALUES (" . (int) $siteId . ', ' . (int) $iUser['id'] . ", 'active', '2026-01-01', 'x', 'y')");
$pageFR2 = $http('GET', '/giving', [], []);
check('I05 somebody who already has a declaration can still reach it', strpos($pageFR2['body'], 'giving/gift-aid') !== false, true);
$iMgr = $makePerson('itreasurer', false);
$giveRole($iMgr, 'treasurer');
$signInAs($iMgr);
$mgFR = $http('GET', '/giving/manage', [], []);
check('I06 outside the UK Manage Giving has no HMRC link', strpos($mgFR['body'], '</html>') !== false && strpos($mgFR['body'], 'giving/hmrc-export') === false, true);
$setting('org.address.countryCode', 'GB');
$mgGB = $http('GET', '/giving/manage', [], []);
check('I07 in the UK it has', strpos($mgGB['body'], 'giving/hmrc-export') !== false, true);
$q('INSERT INTO `tblGivingEntry` (`siteID`, `categoryID`, `donorID`, `amountPence`, `currency`, `donatedAt`, `method`) SELECT ' . (int) $siteId . ', MIN(`categoryID`), ' . (int) $iUser['id'] . ", 2500, 'GBP', '" . $today . "', 'cash' FROM `tblGivingCategory`");
$stGB = $http('GET', '/giving/statements?from=' . $ago('-1 year') . '&to=' . $today, [], []);
check('I08 the statements list says the figure is the eligible amount', strpos($stGB['body'], 'Gift Aid eligible:') !== false, true);
check('I09 none of the seven unread settings is in a fresh database', (int) $val("SELECT COUNT(*) FROM `tblSettings` WHERE `settingKey` IN ('expenses.allowMultipleApprovers','expenses.autoGeneratePDF','expenses.showInlineLogsInDashboard','expenses.email.fromAddress','expenses.email.fromName','expenses.email.replyTo','expenses.replyToEmail')") === 0, true);


// ── K. Treasurer e-mails follow the capability; approvers are reminded (#1222) ─
echo "\nK. Who the treasurer e-mails go to, and the reminder about an undecided claim\n";
$q('DELETE FROM `tblEmailLog`');
$q("DELETE ur FROM `tblUserRoles` ur JOIN `tblRoles` r ON r.`roleID` = ur.`roleID` WHERE r.`roleKey` = 'treasurer'");
$oldTreas = $makePerson('koldtreasurer', false);
$giveRole($oldTreas, 'treasurer');
$bursar = $makePerson('kbursar', false);
$q("INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`) VALUES (?, 'bursar', 'Bursar')", [$siteId]);
$giveRole($bursar, 'bursar');
$setting('expenses.requireTreasuryApproval', 'false');
[$kOne] = $submitTo($deptId, 'Shipped claim ' . $tag);
$to = $sentTo('%New Expense Claim #' . $kOne . ' %');
check('K01 with nothing chosen, the Treasurer role is told and the Bursar is not', [$has($to, $oldTreas), $has($to, $bursar)], [true, false]);
// The organisation gives the treasury to the Bursar role: the stored choice the Roles page writes.
$q("INSERT INTO `tblCapabilityMap` (`siteID`, `capabilityKey`, `decidedAtUtc`) VALUES (?, 'expenses.treasury', UTC_TIMESTAMP())", [$siteId]);
$q("INSERT INTO `tblCapabilityMapRole` (`mapID`, `siteID`, `roleKey`) SELECT `mapID`, `siteID`, 'bursar' FROM `tblCapabilityMap` WHERE `siteID` = ? AND `capabilityKey` = 'expenses.treasury'", [$siteId]);
[$kTwo] = $submitTo($deptId, 'Pointed claim ' . $tag);
$to = $sentTo('%New Expense Claim #' . $kTwo . ' %');
check('K02 once the organisation points the treasury at the Bursar, the Bursar is told and the Treasurer role is not', [$has($to, $bursar), $has($to, $oldTreas)], [true, false]);
$setting('expenses.requireTreasuryApproval', 'true');
$kBig = $makeClaim($member, '900.00');
$decide($lead, $kBig);
$to = $sentTo('%#' . $kBig . ' needs a treasurer%');
check('K03 ...and it is the Bursar who is asked to approve a large claim', [$has($to, $bursar), $has($to, $oldTreas), $has($to, $member)], [true, false, false]);
// A role of the same name in ANOTHER organisation gets nothing.
$q("INSERT INTO `tblSites` (`siteName`, `siteKey`) VALUES (?, ?)", ['Other ' . $tag, 'k' . substr($tag, 0, 10)]);
$kSite = (int) $val('SELECT MAX(siteID) FROM tblSites');
$away = $makePerson('kaway', false);
$q('INSERT INTO `tblUserSites` (`siteID`, `userID`, `isActive`) VALUES (?, ?, 1)', [$kSite, $away['id']]);
$q("INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`) VALUES (?, 'bursar', 'Bursar')", [$kSite]);
$q("INSERT INTO `tblUserRoles` (`userID`, `roleID`, `siteID`) SELECT ?, `roleID`, `siteID` FROM `tblRoles` WHERE `siteID` = ? AND `roleKey` = 'bursar'", [$away['id'], $kSite]);
[$kThree] = $submitTo($deptId, 'Scoped claim ' . $tag);
check('K04 ...and nobody holding that role in another organisation', $has($sentTo('%New Expense Claim #' . $kThree . ' %'), $away), false);

// The reminder, through the real scheduled job.
$cronKey = 'k' . bin2hex(random_bytes(12));
$setting('user_reminders.cron_token', $cronKey);
$run = static fn (): array => $http('GET', '/cron/user-reminders?key=' . $cronKey, [], [], false);
$remindersFor = static fn (int $id): string => $sentTo('Reminder: Expense Claim #' . $id . ' is waiting%');
$q("UPDATE `tblExpenseClaims` SET `status` = 'Withdrawn' WHERE `status` = 'Pending'");
$wait = $makeClaim($member, '15.00');
$young = $makeClaim($member, '16.00');
$decided = $makeClaim($member, '17.00');
$closed = $makeClaim($member, '18.00', 'Approved');
$q("INSERT INTO `tblExpenseClaimApprovals` (`claimID`, `userID`, `decision`, `approverRole`) VALUES (?, ?, 'Approved', 'dept_lead')", [$decided, $lead['id']]);
$q('UPDATE `tblExpenseClaims` SET `createdAt` = NOW() - INTERVAL 5 DAY, `updatedAt` = NOW() - INTERVAL 5 DAY WHERE `claimID` IN (?, ?, ?)', [$wait, $decided, $closed]);
check('K05 the setting is in a fresh database, at 48 hours', $val("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'expenses.reminder.throttleHours' AND `siteID` IS NULL"), '48');
$setting('expenses.emailNotifications', 'false');
$run();
check('K06 with expense e-mails off, nothing is sent and nothing is marked as reminded', [$remindersFor($wait), $val('SELECT COALESCE(`approverReminderAt`, "never") FROM `tblExpenseClaims` WHERE `claimID` = ?', [$wait])], ['(no message)', 'never']);
$setting('expenses.emailNotifications', 'true');
$setting('expenses.reminder.throttleHours', '0');
$run();
check('K07 at 0 hours the reminder is off', $remindersFor($wait), '(no message)');
$setting('expenses.reminder.throttleHours', '48');
$stamp = $val('SELECT `updatedAt` FROM `tblExpenseClaims` WHERE `claimID` = ?', [$wait]);
$run();
$to = $remindersFor($wait);
check('K08 a claim waiting five days is reminded about, to its approver only', [$has($to, $lead), $has($to, $member), $has($to, $bursar), count(explode(' | ', $to))], [true, false, false, 1]);
check('K09 a claim made just now is not', $remindersFor($young), '(no message)');
check('K10 a claim somebody has already approved in part is not', $remindersFor($decided), '(no message)');
check('K11 a claim that is no longer waiting is not', $remindersFor($closed), '(no message)');
check('K12 the reminder does not make the claim look changed', $val('SELECT `updatedAt` FROM `tblExpenseClaims` WHERE `claimID` = ?', [$wait]), $stamp);
$run();
check('K13 a second run straight away sends nothing more', count(explode(' | ', $remindersFor($wait))), 1);
$q('UPDATE `tblExpenseClaims` SET `approverReminderAt` = NOW() - INTERVAL 47 HOUR WHERE `claimID` = ?', [$wait]);
$run();
check('K14 nor does one 47 hours later', count(explode(' | ', $remindersFor($wait))), 1);
$q('UPDATE `tblExpenseClaims` SET `approverReminderAt` = NOW() - INTERVAL 49 HOUR WHERE `claimID` = ?', [$wait]);
$run();
check('K15 one 49 hours later does', count(explode(' | ', $remindersFor($wait))), 2);


echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
