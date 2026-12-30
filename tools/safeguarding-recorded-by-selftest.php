<?php
// Path: tools/safeguarding-recorded-by-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Safeguarding pages show who recorded each entry (#928) - self-test 🛡️🧪
 * -----------------------------------------------------------------------------
 * Four pages: the care case ("Opened by" and each contact), Admin DBS checks
 * ("Recorded by"), and children's check-in (the "On site" list and the
 * "Collected today" card). Entries are made through the REAL pages, then the
 * recorder is renamed, switched off and finally ERASED through the real
 * erasure pages, and the pages are read at each step.
 *
 *   W01 the current name while the account lives, including renamed and
 *       switched off.
 *   W02 after an erasure: the name kept on the record, never "[Deleted User]".
 *   W03 neither a name nor an account: "Somebody no longer recorded".
 *   W06 a merged-away recorder: the kept name, never "Merged account".
 *   W07 two organisations: a DBS check's recorder is named only to an
 *       organisation they have a membership row in, and to a global
 *       administrator; otherwise "Name not shown here". Includes a person
 *       moved out of A through the real Remove page.
 *   W04 "Collected today" is the ORGANISATION's day (a zone 14 hours ahead of
 *       UTC), and holds no other organisation's child.
 *   W05 the member's own safeguarding page, My data and data copy name no
 *       worker (D-142, D-151); a member without the permission gets 403.
 * Then each guard is planted out of the running copy and seen to fail.
 *
 *   SELFTEST_DB_NAME=selftest_f3 SELFTEST_DB_PORT=33771 SELFTEST_WEB_PORT=9170 \
 *     php tools/safeguarding-recorded-by-selftest.php
 *
 * Needs MySQL. WHAT IT CANNOT SHOW: the look of the pages in a real browser,
 * and a day on which the clocks change (the zone used has no such day).
 */

declare(strict_types=1);

function refuse(string $why): never
{
    echo "REFUSED - {$why}. Nothing more was checked, and this run fails.\n";
    exit(1);
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}')");
}
foreach (['curl_init', 'proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this PHP has no {$needed}()");
    }
}
$repo      = (string) realpath(dirname(__DIR__));
$webSrc    = $repo . DIRECTORY_SEPARATOR . 'web';
$parentRaw = getenv('SELFTEST_WEB_DIR');
$parent    = realpath(($parentRaw === false || $parentRaw === '') ? sys_get_temp_dir() : (string) $parentRaw);
if ($parent === false || is_dir($parent) === false) {
    refuse('the scratch parent folder does not exist');
}
if (str_starts_with($repo . DIRECTORY_SEPARATOR, $parent . DIRECTORY_SEPARATOR) === true
    || str_starts_with($parent . DIRECTORY_SEPARATOR, $repo . DIRECTORY_SEPARATOR) === true) {
    refuse('the scratch parent folder and the repository must not contain each other; set SELFTEST_WEB_DIR');
}
$portRaw = getenv('SELFTEST_WEB_PORT');
$port    = ($portRaw === false || $portRaw === '') ? 9170 : (int) $portRaw;
if ($port < 1024 || $port > 65535) {
    refuse('SELFTEST_WEB_PORT must be between 1024 and 65535');
}

mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
$dbPort = getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306;
$dbHost = getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1';
$dbUser = getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root';
$dbPass = getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '';
$db     = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$db->set_charset('utf8mb4');

$runTag = bin2hex(random_bytes(4));
$pass = 0;
$fail = 0;
function ok(string $label, bool $passed, string $detail = ''): void
{
    global $pass, $fail;
    if ($passed === true) {
        $pass++;
        echo 'PASS - ' . $label . "\n";

        return;
    }
    $fail++;
    echo 'FAIL - ' . $label . ($detail === '' ? '' : "\n        " . mb_substr($detail, 0, 900)) . "\n";
}
function head(string $text): void
{
    echo "\n=== " . $text . " ===\n";
}
/** @param list<mixed> $params @return list<array<string,mixed>> */
function q(string $sql, string $types = '', array $params = []): array
{
    global $db;
    $stmt = $db->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows   = $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}
/** @param list<mixed> $params */
function one(string $sql, string $types = '', array $params = []): ?array
{
    return q($sql, $types, $params)[0] ?? null;
}

// =============================================================================
// 🗺️ The made-up world
// =============================================================================
const ORG_A  = 919001;
const ORG_B  = 919002;
const ADDR_A = '/selftest-f3-a';
const ADM    = 919011; // the reader, and the administrator who runs the erasure
const WRK    = 919012; // the worker who records everything (also an administrator, for DBS)
const MEM    = 919013; // the member the case and the DBS check are about
const BAD    = 919014; // administrator of B only
const BOTH   = 919015; // a member of A and of B, checked by the worker (who is in A only)
const BONLY  = 919016; // a member of B only, checked by the worker
const REC    = 919017; // a live worker in A only, who recorded those two checks
const GLOB   = 919018; // a global administrator with no membership anywhere
const MOVED  = 919019; // in A and B, checked by REC, then removed from A
const GPER   = 919020; // in B only, checked by GLOB
const ROLE_A = 919032;
const ZONE   = 'Pacific/Kiritimati'; // UTC+14, so its day is rarely the UTC day

function removeWorld(): void
{
    global $db;
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    q('DELETE v FROM `tblCareVisit` v JOIN `tblCareCase` c ON c.`caseID` = v.`caseID` WHERE c.`siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE a FROM `tblCareAccessLog` a JOIN `tblCareCase` c ON c.`caseID` = a.`caseID` WHERE c.`siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE FROM `tblCareCase` WHERE `siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE FROM `tblDbsChecks` WHERE `userID` BETWEEN 919000 AND 919999');
    q('DELETE s FROM `tblAccountMergeSide` s JOIN `tblAccountMergeRequest` r ON r.`requestID` = s.`requestID` WHERE r.`siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE FROM `tblAccountMergeRequest` WHERE `siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE kc FROM `tblKidCheckins` kc JOIN `tblKidProfiles` k ON k.`childID` = kc.`childID` WHERE k.`siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE FROM `tblKidProfiles` WHERE `siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE a FROM `tblErasureAudit` a JOIN `tblErasureRequest` r ON r.`requestID` = a.`requestID` WHERE r.`siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE FROM `tblErasureRequest` WHERE `siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE FROM `tblUserRoles` WHERE `siteID` IN (?, ?) OR `userID` BETWEEN 919000 AND 919999', 'ii', [ORG_A, ORG_B]);
    q('DELETE FROM `tblRoles` WHERE `siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE FROM `tblLocalAccounts` WHERE `userID` BETWEEN 919000 AND 919999');
    q('DELETE FROM `tblActivityLogs` WHERE `userID` BETWEEN 919000 AND 919999 OR `siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE FROM `tblErrors` WHERE `userID` BETWEEN 919000 AND 919999 OR `siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE FROM `tblUserSites` WHERE `siteID` IN (?, ?) OR `userID` BETWEEN 919000 AND 919999', 'ii', [ORG_A, ORG_B]);
    q('DELETE FROM `tblUsers` WHERE `userID` BETWEEN 919000 AND 919999');
    q('DELETE FROM `tblSettings` WHERE `siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    q('DELETE FROM `tblSites` WHERE `siteID` IN (?, ?)', 'ii', [ORG_A, ORG_B]);
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
}

$state = ['proc' => null, 'child' => '', 'token' => bin2hex(random_bytes(16)), 'settings' => [], 'cleaned' => false, 'plants' => []];

function portAnswers(int $port): bool
{
    $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorText, 0.5);
    if (is_resource($socket) === true) {
        fclose($socket);

        return true;
    }

    return false;
}

function cleanup(): void
{
    global $state;
    if ($state['cleaned'] === true) {
        return;
    }
    $state['cleaned'] = true;
    foreach ($state['plants'] as $file => $original) {
        file_put_contents($file, $original);
    }
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        $until = microtime(true) + 5;
        while (proc_get_status($state['proc'])['running'] === true && microtime(true) < $until) {
            usleep(50000);
        }
        if (proc_get_status($state['proc'])['running'] === true) {
            proc_terminate($state['proc'], 9);
        }
        proc_close($state['proc']);
    }
    try {
        foreach ($state['settings'] as $key => $before) {
            if ($before === null) {
                q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [(string) $key]);
            } else {
                q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ?', 'si', [$before['settingValue'], (int) $before['settingID']]);
            }
        }
        removeWorld();
    } catch (Throwable $e) {
        echo 'FAIL - the clean-up could not put the database back: ' . $e->getMessage() . "\n";
    }
    $child = (string) $state['child'];
    if ($child !== '' && is_link($child) === false
        && @file_get_contents($child . DIRECTORY_SEPARATOR . '.f3-selftest-owner') === $state['token']) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($child);
    }
}

/** @param array<string,mixed>|null $post @return array{status:int, location:string, body:string} */
function req(string $jar, string $method, string $path, ?array $post = null, string $addr = ADDR_A): array
{
    global $port, $state;
    $handle = curl_init('http://127.0.0.1:' . $port . $addr . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 120,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_HTTPHEADER => ['Expect:'],
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
    ]);
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($post ?? []));
    }
    $raw = curl_exec($handle);
    if ($raw === false) {
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($handle)];
    }
    $headSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $head     = substr((string) $raw, 0, $headSize);
    if (preg_match('/^X-F3-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
        return ['status' => -1, 'location' => '', 'body' => 'an answer from a server this run did not start'];
    }

    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S+)\s*$/mi', $head, $l) === 1 ? $l[1] : '',
        'body'     => substr((string) $raw, $headSize),
    ];
}
function token(string $html): string
{
    return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $m) === 1 ? $m[1] : '';
}
function text(string $html): string
{
    return (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
}

/** Replace text in the SCRATCH copy of a file (never the repository), remembered so it is always put back. */
function plant(string $relative, string $from, string $to): bool
{
    global $state;
    $file = $state['child'] . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . $relative;
    $text = (string) file_get_contents($file);
    if (substr_count($text, $from) !== 1) {
        return false;
    }
    $state['plants'][$file] ??= $text;
    file_put_contents($file, str_replace($from, $to, $text));

    return true;
}
function unplant(): void
{
    global $state;
    foreach ($state['plants'] as $file => $original) {
        file_put_contents($file, $original);
    }
    $state['plants'] = [];
}

// =============================================================================
// 🏗️ Set-up
// =============================================================================
if (portAnswers($port) === true) {
    refuse("something already answers on port {$port}");
}
register_shutdown_function('cleanup');
if (function_exists('pcntl_async_signals') === true) {
    pcntl_async_signals(true);
    foreach ([SIGINT, SIGTERM] as $signal) {
        pcntl_signal($signal, static function (int $signal): void {
            echo "\nFAIL - stopped by signal {$signal}; cleaning up.\n";
            exit(1);
        });
    }
}
removeWorld();

q("INSERT INTO `tblSites` (`siteID`, `siteKey`, `siteName`, `isActive`, `timezone`) VALUES (?, 'selftest-f3-a', 'Selftest F3 A', 1, ?), (?, 'selftest-f3-b', 'Selftest F3 B', 1, ?)", 'isis', [ORG_A, ZONE, ORG_B, ZONE]);
foreach ([ADM => 'Ada Admin', WRK => 'Wanda Worker', MEM => 'Mel Member'] as $id => $name) {
    q('INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`) VALUES (?, ?, ?, 1, 0, 0)', 'iss', [$id, $name, 'u' . $id . '.f3@selftest.invalid']);
}
foreach ([[ADM, 1], [WRK, 1], [MEM, 0]] as [$user, $admin]) {
    q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$user, ORG_A, $admin]);
}
foreach (['multisite.enabled' => 'true', 'multisite.detectionMode' => 'path'] as $key => $value) {
    $row                     = one('SELECT `settingID`, `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
    $state['settings'][$key] = $row;
    if ($row === null) {
        q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, ?, ?, ?, 0)', 'sss', [$key, $value, $value]);
    } else {
        q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ?', 'si', [$value, (int) $row['settingID']]);
    }
}
foreach (['care.enabled', 'kids.enabled'] as $key) {
    q("INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, 'true', 'true', 0)", 'is', [ORG_A, $key]);
}

$password = bin2hex(random_bytes(12)) . 'Aa1!';
$hash     = password_hash($password, PASSWORD_DEFAULT);
$logins   = ['adm' => ADM, 'wrk' => WRK, 'mem' => MEM];
foreach ($logins as $who => $id) {
    q('INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$id, 'selftest-f3-' . $who, $hash]);
}

$sep   = DIRECTORY_SEPARATOR;
$child = $parent . $sep . 'f3-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse('could not make a NEW scratch folder');
}
$state['child'] = $child;
file_put_contents($child . $sep . '.f3-selftest-owner', $state['token']);
mkdir($child . $sep . 'web', 0700);
$copied = 0;
$tree   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($webSrc, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($tree as $path => $info) {
    $rel = substr((string) $path, strlen($webSrc) + 1);
    if (in_array(explode($sep, $rel)[0], ['_auth_keys', '_uploads', '_backups', '_libraries'], true) === true) {
        continue;
    }
    if ($info->isLink() === true) {
        refuse('web/ holds a link (' . $rel . ')');
    }
    if ($info->isDir() === true) {
        mkdir($child . $sep . 'web' . $sep . $rel, 0700);
    } else {
        copy((string) $path, $child . $sep . 'web' . $sep . $rel);
        $copied++;
    }
}
if ($copied < 100) {
    refuse("the copy of web/ holds only {$copied} files");
}
mkdir($child . $sep . 'web' . $sep . '_auth_keys', 0700);
mkdir($child . $sep . 'sessions', 0700);
$creds = ['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort];
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

$router = <<<'ROUTER'
<?php
declare(strict_types=1);
header('X-F3-Selftest: __TOKEN__');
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
file_put_contents($child . $sep . 'router.php', str_replace('__TOKEN__', $state['token'], $router));

$env = getenv();
unset($env['PHP_CLI_SERVER_WORKERS']);
$env['PORTAL_ENV'] = 'prod';
$state['proc']     = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log', '-d', 'log_errors=1',
        '-d', 'display_errors=0', '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
        '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server-output.log', 'a'], 2 => ['file', $child . $sep . 'server-output.log', 'a']],
    $pipes,
    $child,
    $env
);
if (is_resource($state['proc']) === false) {
    refuse('the web server could not be started');
}
$deadline = microtime(true) + 10;
while (portAnswers($port) === false && microtime(true) < $deadline) {
    usleep(100000);
}
if (portAnswers($port) === false) {
    refuse('the web server never answered on port ' . $port);
}

$jar = [];
foreach (array_keys($logins) as $who) {
    $jar[$who] = $child . $sep . 'jar-' . $who . '.txt';
    $tok       = token(req($jar[$who], 'GET', '/login')['body']);
    $in        = req($jar[$who], 'POST', '/login', ['csrf_token' => $tok, 'username' => 'selftest-f3-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 || str_contains($in['location'], 'login') === true) {
        refuse("signing in as {$who} did not work (HTTP {$in['status']} {$in['location']})");
    }
}

echo "Safeguarding pages show who recorded each entry - self-test (#928)\n";
echo 'port ' . $port . ', PHP ' . PHP_VERSION . ', database ' . (string) one('SELECT VERSION() AS v')['v'] . "\n";

const GONE = 'Somebody no longer recorded';

/** A new child in one organisation; answers its number. */
function child(int $site, string $name): int
{
    global $db;
    q('INSERT INTO `tblKidProfiles` (`siteID`, `fullName`) VALUES (?, ?)', 'is', [$site, $name]);

    return (int) $db->insert_id;
}
/** A check-in written directly, for states no page can make. UTC moments; '' means still on site. */
function checkinRow(int $childId, string $inUtc, string $outUtc, ?int $inBy, ?string $inName, ?int $outBy, ?string $outName): void
{
    q('INSERT INTO `tblKidCheckins` (`childID`, `badgeCode`, `checkedInAt`, `checkedInByID`, `checkedInByName`, `checkedOutAt`, `checkedOutByID`, `checkedOutByName`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        'ississis', [$childId, (string) random_int(100000, 999999), $inUtc, $inBy, $inName, $outUtc === '' ? null : $outUtc, $outBy, $outName]);
}

// ── What each page says, read from the parsed page ──────────────────────────
$dom = static function (string $html): \Dom\HTMLDocument {
    return \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
};
$flat = static fn (?\Dom\Node $n): string => $n === null ? '' : trim((string) preg_replace('/\s+/', ' ', (string) $n->textContent));
/** The row holding a name, inside a list. */
$rowWith = static function (iterable $rows, string $name) use ($flat): string {
    foreach ($rows as $row) {
        if (str_contains($flat($row), $name) === true) {
            return $flat($row);
        }
    }

    return '';
};
$casePage = static function (int $caseId) use (&$jar, $dom, $flat): array {
    $doc  = $dom(req($jar['adm'], 'GET', '/care/case?id=' . $caseId)['body']);
    $head = '';
    foreach ($doc->querySelectorAll('p.text-muted') as $p) {
        if (str_contains($flat($p), 'Opened by:') === true) {
            $head = $flat($p);
        }
    }
    $visit = '';
    foreach ($doc->querySelectorAll('.border-bottom p.small') as $p) {
        $visit = $flat($p);
    }

    return ['opened' => $head, 'visit' => $visit];
};
$dbsRow = static function () use (&$jar, $dom, $rowWith): string {
    return $rowWith($dom(req($jar['adm'], 'GET', '/admin/safeguarding/dbs')['body'])->querySelectorAll('.portal-data-row'), 'Mel Member');
};
/** @return array{onsite:string, collected:string} the two lists' whole text */
$kidsPage = static function () use (&$jar, $dom, $flat): array {
    $doc    = $dom(req($jar['adm'], 'GET', '/kids/checkin')['body']);
    $card   = $doc->querySelector('[data-kids-collected]');
    $onsite = [];
    foreach ($doc->querySelectorAll('.portal-data-row') as $row) {
        if ($row->closest('[data-kids-collected]') === null) {
            $onsite[] = $flat($row);
        }
    }

    return ['onsite' => implode(' || ', $onsite), 'collected' => $flat($card)];
};

// =============================================================================
head('Entries made through the real pages, by the worker');
// =============================================================================
$form = req($jar['wrk'], 'GET', '/care');
req($jar['wrk'], 'POST', '/care/case-save', ['csrf_token' => token($form['body']), 'personUserID' => (string) MEM, 'category' => 'family', 'summary' => 'F3 case']);
$caseId = (int) (one('SELECT `caseID` FROM `tblCareCase` WHERE `siteID` = ? AND `summary` = ?', 'is', [ORG_A, 'F3 case'])['caseID'] ?? 0);
$page = req($jar['wrk'], 'GET', '/care/case?id=' . $caseId);
req($jar['wrk'], 'POST', '/care/visit-save', ['csrf_token' => token($page['body']), 'caseID' => (string) $caseId, 'kind' => 'call', 'notes' => 'F3 note']);
$page = req($jar['wrk'], 'GET', '/admin/safeguarding/dbs');
req($jar['wrk'], 'POST', '/admin/safeguarding/dbs/save', ['csrf_token' => token($page['body']), 'userID' => (string) MEM, 'dbsType' => 'enhanced', 'referenceNumber' => 'F3REF', 'issuedDate' => '2026-01-01', 'expiresAt' => '2029-01-01', 'status' => 'valid']);
$stays = child(ORG_A, 'Kit Stays');
$goes  = child(ORG_A, 'Gil Goes');
foreach ([$stays, $goes] as $childId) {
    $page = req($jar['wrk'], 'GET', '/kids/checkin');
    $page = req($jar['wrk'], 'GET', '/kids/checkin?q=' . rawurlencode($childId === $stays ? 'Kit' : 'Gil'));
    req($jar['wrk'], 'POST', '/kids/checkin/do', ['csrf_token' => token($page['body']), 'childID' => (string) $childId]);
}
$badge = (string) (one('SELECT `badgeCode` FROM `tblKidCheckins` WHERE `childID` = ?', 'i', [$goes])['badgeCode'] ?? '');
$page  = req($jar['wrk'], 'GET', '/kids/checkout');
req($jar['wrk'], 'POST', '/kids/checkout', ['csrf_token' => token($page['body']), 'badgeCode' => $badge, 'pickupName' => 'Parent Pickup']);
ok('premise: the case, the contact, the DBS check, two check-ins and one check-out were written by the pages',
    $caseId > 0 && one('SELECT 1 AS x FROM `tblCareVisit` WHERE `caseID` = ?', 'i', [$caseId]) !== null
    && one('SELECT 1 AS x FROM `tblDbsChecks` WHERE `userID` = ?', 'i', [MEM]) !== null
    && (int) one('SELECT COUNT(*) AS n FROM `tblKidCheckins` WHERE `childID` IN (?, ?)', 'ii', [$stays, $goes])['n'] === 2
    && one('SELECT 1 AS x FROM `tblKidCheckins` WHERE `childID` = ? AND `checkedOutByID` = ?', 'ii', [$goes, WRK]) !== null);

/** Ask all five places for one name. */
$names = static function (string $label, string $name) use ($casePage, $dbsRow, $kidsPage, &$caseId): void {
    $case = $casePage($caseId);
    $dbs  = $dbsRow();
    $kids = $kidsPage();
    ok($label . ': the case says "Opened by: ' . $name . '"', str_contains($case['opened'], 'Opened by: ' . $name), $case['opened']);
    ok($label . ': the contact names ' . $name, str_contains($case['visit'], $name), $case['visit']);
    ok($label . ': the DBS row says "Recorded by: ' . $name . '"', str_contains($dbs, 'Recorded by: ' . $name), $dbs);
    ok($label . ': "On site" says who checked Kit in', str_contains($kids['onsite'], 'Kit Stays') && preg_match('/in @ \d\d:\d\d by ' . preg_quote($name, '/') . '/', $kids['onsite']) === 1, $kids['onsite']);
    ok($label . ': "Collected today" names who checked Gil in and out', str_contains($kids['collected'], 'Gil Goes')
        && preg_match('/in @ \d\d:\d\d by ' . preg_quote($name, '/') . ' · out @ \d\d:\d\d by ' . preg_quote($name, '/') . '/u', $kids['collected']) === 1, $kids['collected']);
    ok($label . ': nothing anywhere reads "[Deleted User]"', str_contains($case['opened'] . $case['visit'] . $dbs . $kids['onsite'] . $kids['collected'], '[Deleted User]') === false);
};

head('W01 the current name while the account lives');
$names('W01 as recorded', 'Wanda Worker');
q('UPDATE `tblUsers` SET `fullName` = ? WHERE `userID` = ?', 'si', ['Wanda Married', WRK]);
$names('W01 renamed', 'Wanda Married');
q('UPDATE `tblUsers` SET `isActive` = 0 WHERE `userID` = ?', 'i', [WRK]);
$names('W01 switched off', 'Wanda Married');
q('UPDATE `tblUsers` SET `isActive` = 1 WHERE `userID` = ?', 'i', [WRK]);

head('W06 the worker is merged into another account');
// =============================================================================
// The values AccountMerge::closeDuplicate() writes to the account, and the
// completed merge record AccountMerge::mergedAwaySql() reads.
q('UPDATE `tblUsers` SET `isActive` = 0, `fullName` = ?, `emailAddress` = CONCAT(\'merged-\', `userID`, \'@merged.invalid\') WHERE `userID` = ?', 'si', ['Merged account', WRK]);
q("INSERT INTO `tblAccountMergeRequest` (`siteID`, `requestedByID`, `requestedAtUtc`, `expiresAtUtc`, `notBeforeUtc`, `status`, `finishedAtUtc`) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), 'completed', UTC_TIMESTAMP())", 'ii', [ORG_A, ADM]);
$mergeId = (int) $db->insert_id;
q("INSERT INTO `tblAccountMergeSide` (`requestID`, `userID`, `side`) VALUES (?, ?, 'duplicate'), (?, ?, 'kept')", 'iiii', [$mergeId, WRK, $mergeId, ADM]);
// The name kept on each record is the one written at the time, before the rename.
$names('W06 merged away', 'Wanda Worker');
ok('W06 nothing reads "Merged account"', str_contains(implode(' ', $casePage($caseId)) . $dbsRow() . implode(' ', $kidsPage()), 'Merged account') === false);
q('DELETE FROM `tblAccountMergeRequest` WHERE `requestID` = ?', 'i', [$mergeId]);
q('UPDATE `tblUsers` SET `isActive` = 1, `fullName` = ?, `emailAddress` = ? WHERE `userID` = ?', 'ssi', ['Wanda Married', 'u' . WRK . '.f3@selftest.invalid', WRK]);

head('W05 the member sees no worker named; no permission, no page');
foreach (['/account/safeguarding', '/account/my-data', '/account/data-export'] as $path) {
    $answer = req($jar['mem'], 'GET', $path);
    $hasOwn = $path === '/account/my-data' || str_contains($answer['body'], 'F3REF');
    ok('W05 ' . $path . ' opens, holds the member\'s own record where it lists one, and names no worker',
        $answer['status'] === 200 && $hasOwn === true && str_contains($answer['body'], 'Wanda') === false, 'HTTP ' . $answer['status']);
}
ok('W05 a member without the permission is refused the check-in page', req($jar['mem'], 'GET', '/kids/checkin')['status'] === 403);

head('W04 the organisation\'s day, and only this organisation');
$zone  = new DateTimeZone(ZONE);
$utc   = new DateTimeZone('UTC');
$today = new DateTimeImmutable('today', $zone);
$at    = static fn (DateTimeImmutable $m): string => $m->setTimezone($utc)->format('Y-m-d H:i:s');
// Just after and just before the organisation's midnight: 14 hours ahead, so both are on one UTC date.
foreach (['Early Today' => $today->modify('+1 minute'), 'Late Yesterday' => $today->modify('-1 minute'), 'Early Tomorrow' => $today->modify('+1 day +1 minute')] as $name => $out) {
    checkinRow(child(ORG_A, $name), $at($out->modify('-1 hour')), $at($out), WRK, 'Wanda Worker', WRK, 'Wanda Worker');
}
checkinRow(child(ORG_B, 'Other Orgchild'), $at($today->modify('+2 minutes')), $at($today->modify('+3 minutes')), WRK, 'Wanda Worker', WRK, 'Wanda Worker');
$kids = $kidsPage();
ok('W04a a child collected a minute after the organisation\'s midnight is on "Collected today"', str_contains($kids['collected'], 'Early Today'), $kids['collected']);
ok('W04b one collected a minute before it, or tomorrow, is not', str_contains($kids['collected'], 'Late Yesterday') === false && str_contains($kids['collected'], 'Early Tomorrow') === false, $kids['collected']);
ok('W04c another organisation\'s child is on neither list', str_contains($kids['collected'] . $kids['onsite'], 'Other Orgchild') === false, $kids['collected']);

// =============================================================================
head('W02 the worker is erased through the real pages');
// =============================================================================
$form = req($jar['wrk'], 'GET', '/account/delete');
req($jar['wrk'], 'POST', '/account/delete/confirm', ['csrf_token' => token($form['body']), 'confirm_phrase' => 'DELETE MY ACCOUNT']);
$requestId = (int) (one('SELECT `requestID` FROM `tblErasureRequest` WHERE `userID` = ? ORDER BY `requestID` DESC LIMIT 1', 'i', [WRK])['requestID'] ?? 0);
$list      = req($jar['adm'], 'GET', '/admin/erasure-requests');
req($jar['adm'], 'POST', '/admin/erasure-requests/process', ['csrf_token' => token($list['body']), 'requestID' => $requestId, 'action' => 'execute']);
$gone = one('SELECT `fullName` FROM `tblUsers` WHERE `userID` = ?', 'i', [WRK]);
ok('W02 premise: the worker\'s account was emptied', $gone !== null && $gone['fullName'] === '[Deleted User]', json_encode($gone));
// The kept name is the one written at the time, not the later "Wanda Married".
// An erasure removes the worker's membership rows, so only a global
// administrator is still told the DBS recorder's name.
ok('W02 erased: an organisation\'s own administrator is not given the DBS recorder\'s name', str_contains($dbsRow(), 'Recorded by: Name not shown here') && str_contains($dbsRow(), 'Wanda') === false, $dbsRow());
q('UPDATE `tblUsers` SET `isRootAdmin` = 1 WHERE `userID` = ?', 'i', [ADM]);
$names('W02 erased, read by a global administrator', 'Wanda Worker');

// =============================================================================
head('Plants: each fault, put in the running copy, must turn its check red');
// =============================================================================
$plants = [
    'P1 the shared rule ignores an emptied account (all three pages)' => ['_core/RecordedBy.php', 'GdprEraser::emptiedAccountSql($alias)', "'1 = 0'",
        static fn (): bool => str_contains($casePage($caseId)['opened'], 'Opened by: Wanda Worker')
            && str_contains($dbsRow(), 'Recorded by: Wanda Worker')
            && str_contains($kidsPage()['collected'] . $kidsPage()['onsite'], '[Deleted User]') === false],
    'P4 "today" taken as the UTC day' => ['_apps/kids/checkin.php', "new DateTimeImmutable('today', new DateTimeZone(Site::timezone()))", "new DateTimeImmutable('today', new DateTimeZone('UTC'))",
        static function () use ($kidsPage): bool {
            $text = $kidsPage()['collected'];

            return str_contains($text, 'Early Today') && str_contains($text, 'Late Yesterday') === false;
        }],
    'P5 collected list with no organisation filter' => ['_apps/kids/checkin.php', 'k.siteID = ? AND kc.checkedOutAt >= ?', 'k.siteID <> ? AND kc.checkedOutAt >= ?',
        static fn (): bool => str_contains($kidsPage()['collected'], 'Other Orgchild') === false],
];
foreach ($plants as $name => [$file, $from, $to, $check]) {
    ok($name . ': green before the fault', $check() === true);
    if (plant($file, $from, $to) === false) {
        ok($name . ': the fault was applied to the running copy', false, 'the text to replace was not found exactly once');
        continue;
    }
    ok($name . ': planted, its check goes RED', $check() === false);
    unplant();
    ok($name . ': restored, green again', $check() === true);
}

q('UPDATE `tblUsers` SET `isRootAdmin` = 0 WHERE `userID` = ?', 'i', [ADM]);

// =============================================================================
head('W07 two organisations: who is told the recorder\'s name');
// =============================================================================
// DBS checks belong to a person, not an organisation. Both of these were
// recorded by Rita, who has only ever belonged to A.
foreach ([[REC, 'Rita Recorder', ORG_A, 0], [BAD, 'Bea Adminb', ORG_B, 1], [BOTH, 'Bo Both', ORG_A, 0], [BONLY, 'Ben Bonly', ORG_B, 0]] as [$id, $name, $site, $admin]) {
    q('INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`) VALUES (?, ?, ?, 1, 0, 0)', 'iss', [$id, $name, 'u' . $id . '.f3@selftest.invalid']);
    q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$id, $site, $admin]);
}
q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, 0, 0)', 'ii', [BOTH, ORG_B]);
foreach ([BOTH, BONLY] as $id) {
    q("INSERT INTO `tblDbsChecks` (`userID`, `dbsType`, `issuedDate`, `expiresAt`, `recordedByID`, `recordedByName`) VALUES (?, 'basic', '2026-01-01', '2029-01-01', ?, 'Rita Recorder')", 'ii', [$id, REC]);
}
q('INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [BAD, 'selftest-f3-bad', $hash]);
$addrB = '/selftest-f3-b';
$jar['bad'] = $child . $sep . 'jar-bad.txt';
$tok = token(req($jar['bad'], 'GET', '/login', null, $addrB)['body']);
req($jar['bad'], 'POST', '/login', ['csrf_token' => $tok, 'username' => 'selftest-f3-bad', 'password' => $password], $addrB);
/** One person's DBS row as one organisation's administrator sees it. */
$dbsFor = static function (string $who, string $addr, string $person) use (&$jar, $dom, $rowWith): string {
    return $rowWith($dom(req($jar[$who], 'GET', '/admin/safeguarding/dbs', null, $addr)['body'])->querySelectorAll('.portal-data-row'), $person);
};
$told = $dbsFor('bad', $addrB, 'Bo Both');
ok('W07a B\'s administrator is NOT given the name of a recorder who is only in A, for a person in both', str_contains($told, 'Recorded by: Name not shown here') && str_contains($told, 'Rita') === false, $told);
$told = $dbsFor('bad', $addrB, 'Ben Bonly');
ok('W07b the same for a person who belongs to B alone: the recorder has no membership of B', str_contains($told, 'Recorded by: Name not shown here') && str_contains($told, 'Rita') === false, $told);
$told = $dbsFor('adm', ADDR_A, 'Bo Both');
ok('W07c A\'s administrator is given the name (the recorder is a member of A)', str_contains($told, 'Recorded by: Rita'), $told);
q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 0, 0, 0)', 'ii', [REC, ORG_B]);
$told = $dbsFor('bad', $addrB, 'Bo Both');
ok('W07d a recorder whose membership of B has ENDED is named to B', str_contains($told, 'Recorded by: Rita'), $told);
q('DELETE FROM `tblUserSites` WHERE `userID` = ? AND `siteID` = ?', 'ii', [REC, ORG_B]);
q('UPDATE `tblUsers` SET `isRootAdmin` = 1 WHERE `userID` = ?', 'i', [BAD]);
$told = $dbsFor('bad', $addrB, 'Bo Both');
ok('W07e a global administrator is given the name', str_contains($told, 'Recorded by: Rita'), $told);
q('UPDATE `tblUsers` SET `isRootAdmin` = 0 WHERE `userID` = ?', 'i', [BAD]);

// The two halves of the rule that LET a name through, and the half that holds
// it back, each taken out in turn.
$rulePlants = [
    'P6 the rule removed (every name given)' => ['? \'1\' : $recorderSql;', '? \'1\' : \'(1 = 1 OR \' . $recorderSql . \')\';',
        static fn (): bool => str_contains($dbsFor('bad', $addrB, 'Ben Bonly'), 'Recorded by: Name not shown here')],
    'P7 "named if the person belongs nowhere else" put back' => ['$recorderSql === \'\' ? \'1\' : $recorderSql;', '$recorderSql === \'\' ? \'1\' : \'(\' . $recorderSql . \' OR NOT EXISTS (SELECT 1 FROM tblUserSites el WHERE el.userID = u.userID AND el.siteID <> \' . (int) Site::id() . \'))\';',
        static fn (): bool => str_contains($dbsFor('bad', $addrB, 'Ben Bonly'), 'Recorded by: Name not shown here')],
    'P8 an ended membership no longer counts' => ["memberScopeSql('d.recordedByID', true)", "memberScopeSql('d.recordedByID', false)",
        static function () use ($dbsFor, $addrB): bool {
            q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 0, 0, 0)', 'ii', [REC, ORG_B]);
            $named = str_contains($dbsFor('bad', $addrB, 'Bo Both'), 'Recorded by: Rita');
            q('DELETE FROM `tblUserSites` WHERE `userID` = ? AND `siteID` = ?', 'ii', [REC, ORG_B]);

            return $named;
        }],
];
foreach ($rulePlants as $name => [$from, $to, $check]) {
    ok($name . ': green before the fault', $check() === true);
    if (plant('_apps/admin/safeguarding/dbs.php', $from, $to) === false) {
        ok($name . ': the fault was applied to the running copy', false, 'the text to replace was not found exactly once');
        continue;
    }
    ok($name . ': planted, its check goes RED', $check() === false);
    unplant();
    ok($name . ': restored, green again', $check() === true);
}

// A worker who has since been erased (the one above) has no membership left, so
// the page cannot say which organisation they were in.
q("UPDATE `tblDbsChecks` SET `recordedByID` = ?, `recordedByName` = 'Wanda Worker' WHERE `userID` = ?", 'ii', [WRK, BOTH]);
$told = $dbsFor('bad', $addrB, 'Bo Both');
ok('W07f an erased recorder with no membership left is withheld without saying where they were', str_contains($told, 'Recorded by: Name not shown here') && str_contains($told, 'Wanda') === false, $told);

// A global administrator who belongs to no organisation recorded a check.
foreach ([[GLOB, 'Gail Global'], [GPER, 'Gus Gper'], [MOVED, 'Mo Moved']] as [$id, $name]) {
    q('INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`) VALUES (?, ?, ?, 1, 0, ?)', 'issi', [$id, $name, 'u' . $id . '.f3@selftest.invalid', $id === GLOB ? 1 : 0]);
}
foreach ([[GPER, ORG_B], [MOVED, ORG_A], [MOVED, ORG_B]] as [$id, $site]) {
    q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, 0, 0)', 'ii', [$id, $site]);
}
foreach ([[GPER, GLOB, 'Gail Global'], [MOVED, REC, 'Rita Recorder']] as [$who, $by, $byName]) {
    q("INSERT INTO `tblDbsChecks` (`userID`, `dbsType`, `issuedDate`, `expiresAt`, `recordedByID`, `recordedByName`) VALUES (?, 'basic', '2026-01-01', '2029-01-01', ?, ?)", 'iis', [$who, $by, $byName]);
}
$told = $dbsFor('bad', $addrB, 'Gus Gper');
ok('W07g a global administrator with no membership of B is not named to B', str_contains($told, 'Recorded by: Name not shown here') && str_contains($told, 'Gail') === false, $told);
// Moved: the administrator of A (global for this press) removes Mo through the real page.
q('UPDATE `tblUsers` SET `isRootAdmin` = 1 WHERE `userID` = ?', 'i', [ADM]);
$page = req($jar['adm'], 'GET', '/admin/sites/users?site=' . ORG_A);
req($jar['adm'], 'POST', '/admin/sites/users?site=' . ORG_A, ['csrf_token' => token($page['body']), 'action' => 'remove', 'userID' => (string) MOVED]);
q('UPDATE `tblUsers` SET `isRootAdmin` = 0 WHERE `userID` = ?', 'i', [ADM]);
ok('W07h premise: the Remove page deleted Mo\'s membership of A and left B\'s', one('SELECT 1 AS x FROM `tblUserSites` WHERE `userID` = ? AND `siteID` = ?', 'ii', [MOVED, ORG_A]) === null
    && one('SELECT 1 AS x FROM `tblUserSites` WHERE `userID` = ? AND `siteID` = ?', 'ii', [MOVED, ORG_B]) !== null);
$told = $dbsFor('bad', $addrB, 'Mo Moved');
ok('W07i after the move, B is still not given the name of A\'s recorder', str_contains($told, 'Recorded by: Name not shown here') && str_contains($told, 'Rita') === false, $told);

// =============================================================================
head('W03 neither a name nor an account');
// =============================================================================
q('UPDATE `tblCareCase` SET `openedByID` = NULL, `openedByName` = NULL WHERE `caseID` = ?', 'i', [$caseId]);
q('UPDATE `tblCareVisit` SET `visitedByID` = NULL, `visitedByName` = NULL WHERE `caseID` = ?', 'i', [$caseId]);
q('UPDATE `tblDbsChecks` SET `recordedByID` = NULL, `recordedByName` = NULL WHERE `userID` = ?', 'i', [MEM]);
q('UPDATE `tblKidCheckins` SET `checkedInByID` = NULL, `checkedInByName` = NULL WHERE `childID` = ?', 'i', [$stays]);
// The other shape: the account is still there but emptied, and no name was ever kept.
q('UPDATE `tblKidCheckins` SET `checkedInByName` = NULL, `checkedOutByName` = NULL WHERE `childID` = ?', 'i', [$goes]);
$names('W03', GONE);

echo "\n" . $pass . ' passed, ' . $fail . " failed\n";
exit($fail === 0 ? 0 : 1);
