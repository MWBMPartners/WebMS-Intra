<?php
// Path: tools/stay-signed-in-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Staying signed in on the real pages — self-test 🔐 (D-286, D-289)
 * -----------------------------------------------------------------------------
 * WHAT THIS IS ABOUT. A member may tick "Stay signed in" and the browser is then
 * remembered for a rolling number of days, if an administrator allows it. That
 * is a second way into an account that does not ask for a password, so almost
 * nothing below is read: it is RUN. `tools/remembered-sign-in-selftest.php`
 * already proves the class (the period, the hash, the secret table, every
 * refusal) with no web server. This test drives the FINISHED PAGES: the sign-in
 * page, the start of every request, the pages that end a remembered browser and
 * the pages that D-289 says everybody must sign in again for.
 *
 * HOW IT RUNS. It copies `web/` into a scratch folder, gives the copy a
 * throwaway connection file, starts PHP's own web server behind a small router
 * that imitates `.htaccess`, and presses real buttons with real cookies. A
 * "browser" here is only a list of cookies; "closing the browser" drops its
 * session cookie, which is all a real browser does. Time is moved by editing the
 * stored moments in the row, because 30 days cannot be waited for.
 *
 *   A. Off and on: the tick is drawn only while the period is above 0, and the
 *      installation holds each organisation to its figure.
 *   B. The basic promise, and what is (and is not) written down.
 *   C. Rolling: 29 days works, 31 does not, and only a real visit extends it.
 *   D. Two-factor: the code is asked at the sign-in that ticked, not later.
 *   E. A copied cookie: every line of the secret table, over real HTTP.
 *   F. Every way it ends, each beside a second member who stays remembered.
 *   G. D-289: the sensitive pages ask EVERYBODY for a recent sign-in.
 *   H. Other people on the same browser.
 *   J. A closed portal, a missing table, a browser that keeps no session.
 *   K. Bad input, and requests that must never restore.
 *   L. The data copy holds no secret.
 *   M. One real browser (headless Chrome), when one is installed.
 *   N. The plants: faults written into the scratch copy, one at a time, each
 *      proved applied and each required to turn a named check red.
 *
 * WHAT THIS CANNOT DO — read this before trusting a pass
 *   - It cannot drive a real Microsoft, Google or passkey sign-in, and cannot
 *     wait 30 days. Those paths are covered by what they share: the one call
 *     (`Auth::staySignedInIfAsked()`), and the `signInVersion` rule.
 *   - "Offboarded, merged, directory sync, emergency button and whole restore"
 *     all end a remembered browser by moving the account's sign-in number. The
 *     number is moved here by a database edit and by the two pages that move it
 *     (password change, "sign out everywhere else", switching an account off);
 *     the other pages are NOT pressed. Proof 32 of backup-restore-selftest.php
 *     covers that a whole restore moves it.
 *   - Two organisations are not driven (a second organisation changes how an
 *     address is read). The strictest-of-two rule is `RememberedSignIn::daysFor()`
 *     and is covered by remembered-sign-in-selftest.php.
 *   - The row lock is not tested (it needs two processes inside one transaction).
 *     Eight simultaneous requests are sent to a second server with several
 *     workers, but nothing proves they truly overlapped.
 *   - A public-door request is not driven.
 *   - PHP 8.3 here cannot run the checks that need `Dom\HTMLDocument`; this test
 *     does not use it.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… SELFTEST_DB_PASS=… \
 *             SELFTEST_WEB_DIR=/a/quiet/folder php tools/stay-signed-in-selftest.php
 *         SELFTEST_DB_HOST (default 127.0.0.1), SELFTEST_DB_USER (default
 *         root), SELFTEST_WEB_PORT (default 9905; the second server uses the
 *         next port). CHROME_PATH / CHROME_NO_SANDBOX=1 for section M.
 *         The database must already hold `web/_sql/full_schema.sql`.
 * Exit:   0 only when every check that was meant to run ran and passed.
 *
 * WHAT IT CHANGES, AND PUTS BACK. In the database: made-up people numbered
 * 934001 to 934999 and their rows (removed at the start and the end), and four
 * settings rows, whose values are recorded first and written back. On disk: one
 * scratch folder of its own. It never prints a cookie, a secret or a hash.
 *
 * @package   Portal\Tools
 * @author    Claude Sonnet 5.5 (for MWBM Partners Ltd, t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

/** How many checks a full run makes (the plants included). A different number means a block was skipped or ran twice. */
const EXPECTED = 241;

const DORA  = 934001; // a global administrator: presses the Admin buttons
const ALICE = 934002; // the main person
const BOB   = 934003; // a control: stays remembered through every ending of somebody else's
const CARL  = 934004; // has two-factor on
const ERIN  = 934005; // switched off and on by an administrator
const FRED  = 934006; // "sign out everywhere else"
const GINA  = 934007; // the sensitive pages
const HANK  = 934008; // two-factor set-up through the sensitive page
const LOW   = 934001;
const HIGH  = 934999;

const UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';
const NEEDS = 'please sign out and sign in again first';

function refuse(string $why): never
{
    echo "REFUSED — {$why}. Nothing more was checked, and this run fails.\n";
    exit(1);
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}'). This test writes rows");
}
foreach (['curl_init', 'curl_multi_init', 'proc_open', 'mb_strlen', 'posix_kill'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this PHP has no {$needed}()");
    }
}

$sep  = DIRECTORY_SEPARATOR;
$repo = (string) realpath(dirname(__DIR__));

$carlKey = '';
$pass    = 0;
$fail    = 0;
$capture = null; // null = report; an array = collect (the plants)

function ok(string $label, bool $passed, string $detail = ''): void
{
    global $pass, $fail, $capture;
    if ($capture !== null) {
        $capture[] = [$label, $passed, $detail];

        return;
    }
    if ($passed === true) {
        $pass++;
        echo 'PASS — ' . $label . "\n";

        return;
    }
    $fail++;
    echo 'FAIL — ' . $label . ($detail === '' ? '' : "\n        " . $detail) . "\n";
}

function head(string $text): void
{
    global $capture;
    if ($capture === null) {
        echo "\n=== " . $text . " ===\n";
    }
}

echo "Staying signed in on the real pages — self-test (D-286, D-289)\n";
echo 'PHP ' . PHP_VERSION . ', ' . gmdate('Y-m-d H:i:s') . " UTC\n";

// =============================================================================
// Database, scratch copy, servers
// =============================================================================
$parentRaw = getenv('SELFTEST_WEB_DIR');
$parent    = realpath(($parentRaw === false || $parentRaw === '') ? sys_get_temp_dir() : (string) $parentRaw);
if ($parent === false || is_dir($parent) === false) {
    refuse('the scratch parent folder (SELFTEST_WEB_DIR) does not exist');
}
if (str_starts_with($repo . $sep, $parent . $sep) === true || str_starts_with($parent . $sep, $repo . $sep) === true) {
    refuse("the scratch parent folder '{$parent}' and the repository must not contain each other");
}
$portRaw = getenv('SELFTEST_WEB_PORT');
$port    = ($portRaw === false || $portRaw === '') ? 9905 : (int) $portRaw;
if ($port < 1024 || $port > 65534) {
    refuse('SELFTEST_WEB_PORT must be between 1024 and 65534');
}
$port2 = $port + 1;

mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
$db = new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);
$db->set_charset('utf8mb4');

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

if (one("SHOW TABLES LIKE 'tblRememberedSignIn'") === null) {
    refuse('tblRememberedSignIn is missing: load the current web/_sql/full_schema.sql first');
}

const WORLD = [
    ['tblWebAuthnCredentials', 'userID'], ['tblLinkedAccounts', 'userID'],
    ['tblLocalAccounts', 'userID'], ['tblUserSites', 'userID'], ['tblUsers', 'userID'],
];

/** Remove every row with one of this test's numbers, and every row the portal wrote about them. @return int rows LEFT */
function removeWorld(): int
{
    $columns = q(
        "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE "
        . "WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'tblUsers' "
        . "UNION SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c "
        . "JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE' "
        . "WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME = 'userID'"
    );
    foreach (WORLD as [$table, $column]) {
        $columns[] = ['t' => $table, 'c' => $column];
    }
    $left = 0;
    q('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach ([1, 2] as $round) {
            foreach ($columns as $column) {
                $where = '`' . $column['c'] . '` BETWEEN ' . LOW . ' AND ' . HIGH;
                if ($round === 1) {
                    q('DELETE FROM `' . $column['t'] . '` WHERE ' . $where);
                } else {
                    $left += (int) (one('SELECT COUNT(*) AS n FROM `' . $column['t'] . '` WHERE ' . $where)['n'] ?? 0);
                }
            }
        }
        q("DELETE FROM `tblEmailLog` WHERE `toRecipients` LIKE '%@selftest-stay.invalid'");
        q(
            "DELETE FROM `tblActivityLogs` WHERE `activityType` IN ('LoginFailed', 'LoginBlocked') "
            . "AND `userID` IS NULL AND `visitorIP` IN ('127.0.0.1', '::1', 'localhost')"
        );
    } finally {
        q('SET FOREIGN_KEY_CHECKS = 1');
    }

    return $left;
}

function portAnswers(int $port): bool
{
    $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorText, 0.5);
    if (is_resource($socket) === true) {
        fclose($socket);

        return true;
    }

    return false;
}

$state = [
    'started' => false, 'cleaned' => false, 'procs' => [], 'child' => '', 'token' => bin2hex(random_bytes(16)),
    'left' => -1, 'settings' => [], 'renamed' => false,
];

/** The installation-wide settings rows this test writes, so they can be put back exactly. */
const TOUCHED_SETTINGS = ['auth.staySignedIn.days', 'mail.provider', 'portal.emergency.active'];

/**
 * A server started with PHP_CLI_SERVER_WORKERS forks worker processes, and
 * stopping the parent leaves them listening. So stop this server's own children
 * first (the same as glb_stopWorkers() in go-live-button-selftest.php).
 *
 * @param resource $proc
 */
function stopWorkers($proc): void
{
    $master = (int) proc_get_status($proc)['pid'];
    $table  = (string) shell_exec('ps -A -o pid=,ppid= 2>/dev/null');
    foreach (preg_split('/\R/', trim($table)) ?: [] as $line) {
        if (preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $line, $found) === 1 && (int) $found[2] === $master && (int) $found[1] > 1) {
            posix_kill((int) $found[1], 15);   // 15 = SIGTERM
        }
    }
}

function cleanup(): void
{
    global $state, $child, $sep;
    if ($state['started'] === false || $state['cleaned'] === true) {
        return;
    }
    $state['cleaned'] = true;
    foreach ($state['procs'] as $proc) {
        if (is_resource($proc) === true) {
            stopWorkers($proc);
            proc_terminate($proc);
            $until = microtime(true) + 5;
            while (proc_get_status($proc)['running'] === true && microtime(true) < $until) {
                usleep(50000);
            }
            if (proc_get_status($proc)['running'] === true) {
                proc_terminate($proc, 9);
            }
            proc_close($proc);
        }
    }
    $state['procs'] = [];
    try {
        if ($state['renamed'] === true) {
            q('RENAME TABLE `tblRememberedSignIn_off` TO `tblRememberedSignIn`');
            $state['renamed'] = false;
        }
        q("DELETE FROM `tblSettings` WHERE `settingKey` = 'auth.staySignedIn.days' AND `siteID` IS NOT NULL");
        foreach (TOUCHED_SETTINGS as $key) {
            $was = $state['settings'][$key] ?? null;
            if ($was === null) {
                q('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
                continue;
            }
            q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)', 'sss', [$key, $was, $was]);
        }
        $state['left'] = removeWorld();
    } catch (Throwable $problem) {
        echo 'FAIL — the clean-up could not put the database back: ' . $problem->getMessage() . "\n";
    }
    $dir = (string) $state['child'];
    if ($dir !== '' && is_link($dir) === false
        && @file_get_contents($dir . DIRECTORY_SEPARATOR . '.stay-selftest-owner') === $state['token']) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $path => $info) {
            ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
        }
        @rmdir($dir);
    }
}
register_shutdown_function('cleanup');

// =============================================================================
// 🌐 One real HTTP request, with a browser that is only a list of cookies
// =============================================================================

/** A new browser: no cookies. */
function newBrowser(): array
{
    return ['c' => []];
}

/**
 * @param array<string,mixed>      $b       The browser (its cookies are updated from the answer).
 * @param array<string,mixed>|string|null $post  Form fields, or a raw body when a string.
 * @param array<string,string|null> $headers Extra headers; a null value removes a default.
 * @param int|null $onPort Another server's port.
 *
 * @return array{status:int, location:string, body:string, head:string, set:list<array{name:string,value:string,expired:bool,maxAge:?int,raw:string}>}
 */
function req(array &$b, string $method, string $path, array|string|null $post = null, array $headers = [], ?int $onPort = null, bool $keepCookies = true): array
{
    global $port, $state;
    $handle = curl_init('http://127.0.0.1:' . ($onPort ?? $port) . $path);
    $send = [
        'Expect' => '', 'Accept-Language' => 'en', 'User-Agent' => UA,
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Site' => 'same-origin',
    ];
    foreach ($headers as $name => $value) {
        if ($value === null) {
            unset($send[$name]);
        } else {
            $send[$name] = $value;
        }
    }
    if (isset($send['Cookie']) === false && $b['c'] !== []) {
        $pairs = [];
        foreach ($b['c'] as $name => $value) {
            $pairs[] = $name . '=' . $value;
        }
        $send['Cookie'] = implode('; ', $pairs);
    }
    $lines = [];
    foreach ($send as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 150, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_HTTPHEADER => $lines,
    ]);
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, is_string($post) === true ? $post : http_build_query($post ?? []));
    }
    $raw = curl_exec($handle);
    if ($raw === false) {
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($handle), 'head' => '', 'set' => []];
    }
    $headSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $head     = substr((string) $raw, 0, $headSize);
    if (preg_match('/^X-Stay-Selftest:\s*' . $state['token'] . '\s*$/mi', $head) !== 1) {
        return ['status' => -1, 'location' => '', 'body' => 'an answer from a server this run did not start', 'head' => '', 'set' => []];
    }
    if (getenv('STAY_DEBUG') === '1') {
        fwrite(STDERR, '--- ' . $method . ' ' . $path . ' cookie-sent=' . ($send['Cookie'] ?? '-') . "\n" . $head);
    }
    $set = [];
    preg_match_all('/^Set-Cookie:\s*([^=\s;]+)=([^;\r\n]*)([^\r\n]*)\r?$/mi', $head, $all, PREG_SET_ORDER);
    foreach ($all as $one) {
        $maxAge  = preg_match('/Max-Age=(-?\d+)/i', $one[3], $m) === 1 ? (int) $m[1] : null;
        $expired = ($maxAge !== null && $maxAge <= 0) || $one[2] === '' || $one[2] === 'deleted'
            || (preg_match('/expires=([^;]+)/i', $one[3], $e) === 1 && ($t = strtotime($e[1])) !== false && $t <= time());
        $set[] = ['name' => $one[1], 'value' => $one[2], 'expired' => $expired, 'maxAge' => $maxAge, 'raw' => $one[3]];
        if ($keepCookies === true) {
            if ($expired === true) {
                unset($b['c'][$one[1]]);
            } else {
                $b['c'][$one[1]] = $one[2];
            }
        }
    }

    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S*)\s*$/mi', $head, $l) === 1 ? $l[1] : '',
        'body'     => substr((string) $raw, $headSize),
        'head'     => $head,
        'set'      => $set,
    ];
}

/** The last cookie of that name an answer set, or null. */
function setBy(array $res, string $name): ?array
{
    $found = null;
    foreach ($res['set'] as $one) {
        if ($one['name'] === $name) {
            $found = $one;
        }
    }

    return $found;
}

function token(string $html): string
{
    return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $m) === 1 ? $m[1] : '';
}

/** "Close the browser": the session cookie goes, and (time having passed) so does the 30-second guard. */
function closeBrowser(array &$b): void
{
    unset($b['c']['PHPSESSID'], $b['c']['portal_sr']);
}

function pathOf(string $address): string
{
    return (string) (parse_url($address, PHP_URL_PATH) ?? '') . (parse_url($address, PHP_URL_QUERY) !== null ? '?' . parse_url($address, PHP_URL_QUERY) : '');
}

/** Did this answer RESTORE a session (a redirect to the same address that starts a session)? */
function wasRestored(array $res, string $wanted): bool
{
    return $res['status'] === 302 && pathOf($res['location']) === $wanted && setBy($res, 'PHPSESSID') !== null && setBy($res, 'portal_sr') !== null;
}

/** Is this browser signed in? (A browser that is not is sent to the sign-in page.) */
function signedIn(array &$b): bool
{
    return req($b, 'GET', '/account')['status'] === 200;
}

/** The cookie a browser holds, by name ('' when none). */
function cookieOf(array $b, string $name = 'portal_ss'): string
{
    return (string) ($b['c'][$name] ?? '');
}

/** @return array{selector:string, secret:string} */
function partsOf(string $cookie): array
{
    return ['selector' => substr($cookie, 0, 32), 'secret' => substr($cookie, 33)];
}

// =============================================================================
// 🏗️ The world
// =============================================================================
$state['started'] = true;
if (removeWorld() > 0) {
    refuse('rows with this test\'s numbers (' . LOW . ' to ' . HIGH . ') are in the database and could not be removed');
}
$site = (int) (one('SELECT MIN(siteID) AS s FROM tblSites WHERE isActive = 1')['s'] ?? 0);
if ($site <= 0) {
    refuse('the database has no organisation: load web/_sql/full_schema.sql first');
}
foreach (TOUCHED_SETTINGS as $key) {
    $row = one('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL', 's', [$key]);
    $state['settings'][$key] = $row === null ? null : (string) $row['settingValue'];
}
if ($state['settings']['auth.staySignedIn.days'] === null) {
    refuse('auth.staySignedIn.days is not seeded: load the current web/_sql/full_schema.sql');
}
// 📧 Mail points at an unconfigured SMTP route, so a change-password notice answers false rather than throwing.
q("INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`) VALUES ('mail.provider', 'smtp', 0, '') ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)");

$password    = 'Aa1!stay-selftest-' . bin2hex(random_bytes(4));
$newPassword = 'Aa1!stay-newpw-' . bin2hex(random_bytes(4));
$address     = static fn (int $id): string => 'selftest-stay-' . $id . '@selftest-stay.invalid';
const NAMES = [DORA => 'Stay Admin', ALICE => 'Stay Alice', BOB => 'Stay Bob', CARL => 'Stay Carl', ERIN => 'Stay Erin', FRED => 'Stay Fred', GINA => 'Stay Gina', HANK => 'Stay Hank'];
foreach (NAMES as $id => $name) {
    $admin = $id === DORA ? 1 : 0;
    q(
        'INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `phoneNumber`, `isActive`, `isAdmin`, `isRootAdmin`) VALUES (?, ?, ?, ?, 1, ?, ?)',
        'isssii',
        [$id, $name, $address($id), '01000 000000', $admin, $admin]
    );
    q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, ?)', 'iiii', [$id, $site, $admin, $admin]);
}

/** Give somebody the starting password (a test under tools/ may show this SQL; the one-writer check looks under web/ only). */
function givePassword(int $id, ?string $plain = null): void
{
    global $password, $address;
    q('DELETE FROM `tblLocalAccounts` WHERE `userID` = ?', 'i', [$id]);
    q(
        'INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)',
        'iss',
        [$id, $address($id), password_hash($plain ?? $password, PASSWORD_DEFAULT)]
    );
}
foreach (array_keys(NAMES) as $id) {
    givePassword($id);
}

// 🏗️ The scratch copy of web/.
$child = $parent . $sep . 'stay-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
if (file_exists($child) === true || @mkdir($child, 0700) === false) {
    refuse("could not make a NEW scratch folder '{$child}'");
}
$state['child'] = $child;
file_put_contents($child . $sep . '.stay-selftest-owner', $state['token']);
mkdir($child . $sep . 'web', 0700);
$webSrc = $repo . $sep . 'web';
$copied = 0;
$tree   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($webSrc, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($tree as $path => $info) {
    $rel = substr((string) $path, strlen($webSrc) + 1);
    if (in_array(explode($sep, $rel)[0], ['_auth_keys', '_uploads', '_backups', '_libraries'], true) === true) {
        continue;
    }
    if ($info->isLink() === true) {
        refuse('web/ holds a link (' . $rel . '); refusing to copy it');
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
$creds = [
    'db_host' => getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    'db_user' => getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    'db_pass' => getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    'db_name' => $dbName,
    'db_port' => getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306,
];
file_put_contents(
    $child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php',
    "<?php\n// Written by tools/stay-signed-in-selftest.php for one run; deleted with its folder.\nreturn " . var_export($creds, true) . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

$router = <<<'ROUTER'
<?php
// Written by tools/stay-signed-in-selftest.php for ONE run (deleted with its folder). Test only.
declare(strict_types=1);
header('X-Stay-Selftest: __TOKEN__');
$root = (string) realpath(__DIR__ . '/web/public_html');
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
// A note of what the browser said about each page it opened (section M reads it).
if (str_starts_with($uri, '/account') === true) {
    file_put_contents(__DIR__ . '/headers.log', $uri . ' dest=' . ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '-') . ' mode=' . ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '-') . ' cookie=' . (isset($_SERVER['HTTP_COOKIE']) && str_contains((string) $_SERVER['HTTP_COOKIE'], 'portal_ss=') ? 'yes' : 'no') . "\n", FILE_APPEND);
}
// Section M: hand a real browser a cookie value it cannot be given any other way.
if ($uri === '/__stay_cookie') {
    $v = is_string($_GET['v'] ?? null) ? $_GET['v'] : '';
    if (preg_match('/^[0-9a-f]{32}\.[0-9a-f]{64}$/', $v) === 1) {
        setcookie('portal_ss', $v, ['expires' => time() + 86400 * 30, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    }
    echo 'cookie set';
    return true;
}
if (preg_match('#(^|/)\.(?!well-known)#', $uri) === 1) { http_response_code(403); exit('403'); }
if (preg_match('#\.(php\d?|phtml|phar)$#i', $uri) === 1 && in_array($uri, ['/index.php', '/api-docs/index.php', '/error.php'], true) === false) { http_response_code(404); exit('404'); }
$target = $root . '/index.php';
$real   = ($uri === '/' || preg_match('#^/assets/?$#', $uri) === 1) ? false : realpath($root . $uri);
if ($real !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR) === true && is_file($real) === true) {
    if (strtolower(pathinfo($real, PATHINFO_EXTENSION)) === 'php') { $target = $real; } else { $types = ['js' => 'text/javascript', 'css' => 'text/css', 'json' => 'application/json', 'svg' => 'image/svg+xml']; $t = $types[strtolower(pathinfo($real, PATHINFO_EXTENSION))] ?? null; if ($t !== null) { header('Content-Type: ' . $t); } readfile($real); return true; }
}
$_SERVER['SCRIPT_NAME']     = substr($target, strlen($root));
$_SERVER['PHP_SELF']        = $_SERVER['SCRIPT_NAME'];
$_SERVER['SCRIPT_FILENAME'] = $target;
chdir(dirname($target));
require $target;
return true;
ROUTER;
file_put_contents($child . $sep . 'router.php', str_replace('__TOKEN__', $state['token'], $router));

function startServer(int $onPort, int $workers): void
{
    global $state, $child, $sep;
    // A port that already answers is somebody else's server (or a leftover one):
    // every check would then be reading that one, not this run's copy.
    if (portAnswers($onPort) === true) {
        refuse('something is already answering on port ' . $onPort . '; stop it, or choose another port');
    }
    $env = getenv();
    unset($env['PHP_CLI_SERVER_WORKERS']);
    if ($workers > 1) {
        $env['PHP_CLI_SERVER_WORKERS'] = (string) $workers;
    }
    $env['PORTAL_ENV'] = 'prod';
    $proc = proc_open(
        [
            PHP_BINARY,
            '-d', 'session.save_path=' . $child . $sep . 'sessions',
            '-d', 'session.serialize_handler=php',
            '-d', 'error_log=' . $child . $sep . 'php-errors.log',
            '-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'max_execution_time=120',
            '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
            '-S', '127.0.0.1:' . $onPort, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php',
        ],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server-output-' . $onPort . '.log', 'a'], 2 => ['file', $child . $sep . 'server-output-' . $onPort . '.log', 'a']],
        $pipes,
        $child,
        $env
    );
    if (is_resource($proc) === false) {
        refuse('a web server could not be started on ' . $onPort);
    }
    $state['procs'][] = $proc;
    $deadline = microtime(true) + 10;
    while (portAnswers($onPort) === false && microtime(true) < $deadline) {
        usleep(100000);
    }
    if (portAnswers($onPort) === false) {
        refuse('the web server never answered on port ' . $onPort);
    }
}
startServer($port, 1);
startServer($port2, 8);
echo 'ports ' . $port . ' (one worker) and ' . $port2 . ' (eight workers), database ' . (string) one('SELECT VERSION() AS v')['v'] . "\n";
echo "organisation {$site}; eight made-up people, " . LOW . ' to ' . HIGH . ".\n";

// =============================================================================
// 🧰 Helpers that use the pages
// =============================================================================

/** The page's own setting, written straight to the installation-wide row. */
function setDays(int $days): void
{
    q(
        "INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, 'auth.staySignedIn.days', ?, '0', 0) "
        . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)',
        's',
        [(string) $days]
    );
}

function setOrgDays(?int $days): void
{
    global $site;
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'auth.staySignedIn.days' AND `siteID` = ?", 'i', [$site]);
    if ($days !== null) {
        q("INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, 'auth.staySignedIn.days', ?, '0', 0)", 'is', [$site, (string) $days]);
    }
}

/** Back to a known state before each section: 30 days, nobody remembered, every person in order. */
function fresh(): void
{
    global $site, $state, $child, $sep;
    setDays(30);
    setOrgDays(null);
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` = 'portal.emergency.active' AND `siteID` IS NULL");
    @unlink($child . $sep . 'web' . $sep . '.offline');
    if ($state['renamed'] === true) {
        q('RENAME TABLE `tblRememberedSignIn_off` TO `tblRememberedSignIn`');
        $state['renamed'] = false;
    }
    q('DELETE FROM `tblRememberedSignIn` WHERE `userID` BETWEEN ' . LOW . ' AND ' . HIGH);
    q("DELETE FROM `tblActivityLogs` WHERE `activityType` LIKE 'RememberedSignIn%' AND `userID` BETWEEN " . LOW . ' AND ' . HIGH);
    q('UPDATE `tblUsers` SET `isActive` = 1 WHERE `userID` BETWEEN ' . LOW . ' AND ' . HIGH);
    q('UPDATE `tblUsers` SET `totpEnabled` = 0 WHERE `userID` BETWEEN ' . LOW . ' AND ' . HIGH . ' AND `userID` <> ' . CARL);
    q('UPDATE `tblUserSites` SET `isActive` = 1 WHERE `userID` BETWEEN ' . LOW . ' AND ' . HIGH);
    q('DELETE FROM `tblTotpBackupCodes` WHERE `userID` IN (' . HANK . ')');
    foreach ([DORA, ALICE, BOB, ERIN, FRED, GINA, HANK] as $id) {
        givePassword($id);
    }
    q('DELETE FROM `tblSettings` WHERE `settingKey` = "auth.staySignedIn.days" AND `siteID` IS NOT NULL');
}

/**
 * Sign in through the REAL page. Answers the browser and the answer to the password post.
 *
 * @return array{0:array, 1:array} [browser, answer] — the browser is signed in when the answer is a redirect away from /login
 */
function signIn(int $who, bool $tick = false, ?array $browser = null, ?string $pw = null, array $extraFields = [], array $pageHeaders = []): array
{
    global $password, $address;
    $b    = $browser ?? newBrowser();
    $page = req($b, 'GET', '/login', null, $pageHeaders);
    $post = ['csrf_token' => token($page['body']), 'username' => $address($who), 'password' => $pw ?? $password] + $extraFields;
    if ($tick === true) {
        $post['stay_signed_in'] = '1';
    }

    $answer = req($b, 'POST', '/login', $post); // first: the browser is copied into the result only afterwards

    return [$b, $answer];
}

/** A remembered browser: signed in with the tick, then CLOSED (the session is gone; the cookie waits). */
function rememberedBrowser(int $who): array
{
    [$b, $ans] = signIn($who, true);
    if ($ans['status'] !== 302 || cookieOf($b) === '') {
        $why = preg_match('/class="alert[^"]*"[^>]*>(.*?)<\/div>/s', $ans['body'], $m) === 1 ? trim(strip_tags($m[1])) : substr(strip_tags($ans['body']), 0, 120);
        refuse("the made-up person {$who} could not be remembered (status {$ans['status']}: {$why}), so nothing below could be pressed");
    }
    closeBrowser($b);

    return $b;
}

/** @return list<array<string,mixed>> */
function rowsOf(int $userId): array
{
    return q('SELECT * FROM `tblRememberedSignIn` WHERE `userID` = ? ORDER BY `rememberedID`', 'i', [$userId]);
}

function rowOfCookie(string $cookie): ?array
{
    return one('SELECT * FROM `tblRememberedSignIn` WHERE `selector` = ?', 's', [partsOf($cookie)['selector']]);
}

function secretHashOf(string $cookie): string
{
    return hash('sha256', partsOf($cookie)['secret']);
}

function sessionFile(array $b): string
{
    global $child, $sep;

    return $child . $sep . 'sessions' . $sep . 'sess_' . (string) ($b['c']['PHPSESSID'] ?? '');
}

/** Edit the browser's session file; refuses (rather than failing quietly) when the edit changed nothing. */
function editSession(array $b, callable $edit): void
{
    $file = sessionFile($b);
    clearstatcache(true, $file);
    $body = (string) @file_get_contents($file);
    if ($body === '') {
        refuse('the session file could not be read, so a check that edits it would prove nothing');
    }
    $after = $edit($body);
    if ($after === $body) {
        refuse('the edit to the session file changed nothing, so it proves nothing');
    }
    file_put_contents($file, $after);
    clearstatcache(true, $file);
}

function sessionHolds(array $b, string $needle): bool
{
    $file = sessionFile($b);
    clearstatcache(true, $file);

    return str_contains((string) @file_get_contents($file), $needle);
}

/** Make the sign-in proof in this session older (seconds). */
function ageProof(array $b, int $seconds): void
{
    editSession($b, static function (string $body) use ($seconds): string {
        return (string) preg_replace_callback(
            '/(reauth_proof\|a:3:\{s:6:"userID";i:\d+;s:6:"method";s:\d+:"[^"]*";s:5:"atUtc";i:)(\d+)(;\})/',
            static fn (array $m): string => $m[1] . ((int) $m[2] - $seconds) . $m[3],
            $body,
            1
        );
    });
}

function ageRow(int $rowId, string $column, int $seconds): void
{
    q('UPDATE `tblRememberedSignIn` SET `' . $column . '` = UTC_TIMESTAMP() - INTERVAL ' . $seconds . ' SECOND WHERE `rememberedID` = ?', 'i', [$rowId]);
}

function activityCount(string $type, int $userId = 0): int
{
    return (int) (one('SELECT COUNT(*) AS n FROM `tblActivityLogs` WHERE `activityType` = ?' . ($userId > 0 ? ' AND `userID` = ' . $userId : ''), 's', [$type])['n'] ?? 0);
}

function errorCount(): int
{
    return (int) (one('SELECT COUNT(*) AS n FROM `tblErrors`')['n'] ?? 0);
}

/**
 * Does this answer carry the "sign in again first" refusal? Three shapes, because the pages answer in three ways, and
 * the account page ITSELF carries the same sentence as a standing notice whenever the sign-in is not recent, so a
 * search for the sentence alone would pass on a page that refused nothing:
 *   'loc'          the redirect's address says `error=needs_sign_in`
 *   'json'         the answer is JSON holding the sentence
 *   'flash:<end>'  the page redirected to shows the sentence followed by the page's own ending ("Nothing was sent.")
 */
function refusalSeen(array &$b, array $res, string $mode): bool
{
    if ($mode === 'loc') {
        return str_contains($res['location'], 'error=needs_sign_in');
    }
    if ($mode === 'json') {
        return str_contains($res['body'], NEEDS);
    }
    $text = $res['body'];
    if ($res['status'] === 302 && $res['location'] !== '') {
        $text .= ' ' . req($b, 'GET', pathOf($res['location']))['body'];
    }
    $plain = (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'));

    return preg_match('/' . preg_quote(NEEDS, '/') . '.{0,200}?' . preg_quote(substr($mode, 6), '/') . '/', $plain) === 1;
}

// =============================================================================
// A. Off and on
// =============================================================================
function secA(): void
{
    global $site, $address, $password;
    head('A. Off and on');
    fresh();
    q("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` = 'auth.staySignedIn.days' AND `siteID` IS NULL");
    $b = newBrowser();
    $page = req($b, 'GET', '/login');
    ok('A01 shipped as 0: the sign-in page draws no tick', str_contains($page['body'], 'name="stay_signed_in"') === false);
    [$p, $ans] = signIn(ALICE, true);
    ok('A02 a posted tick while the period is 0 signs in as usual and remembers nothing', $ans['status'] === 302 && cookieOf($p) === '' && rowsOf(ALICE) === []);
    ok('A03 ... and the sign-in itself worked', signedIn($p) === true);

    setDays(30);
    $page = req($b, 'GET', '/login');
    ok('A04 installation 30: the tick is drawn, with its shared-computer warning', str_contains($page['body'], 'name="stay_signed_in"') && str_contains($page['body'], 'shared computer'));
    [$p2, $ans2] = signIn(ALICE, false);
    ok('A05 twin: signing in WITHOUT the tick while it is offered remembers nothing', $ans2['status'] === 302 && cookieOf($p2) === '' && rowsOf(ALICE) === []);

    // The organisation's own figure, through the real Member limits page (a global administrator may set both levels).
    [$admin] = signIn(DORA);
    $press = static function (string $scope, string $value) use (&$admin): array {
        $page = req($admin, 'GET', '/admin/settings/member-limits');

        return req($admin, 'POST', '/admin/settings/member-limits/save', ['csrf_token' => token($page['body']), 'limit' => 'stay-signed-in', 'scope' => $scope, 'value' => $value]);
    };
    $press('site', '7');
    $own = one("SELECT settingValue FROM tblSettings WHERE settingKey = 'auth.staySignedIn.days' AND siteID = ?", 'i', [$site]);
    ok('A06 the organisation chooses 7 under the installation\'s 30: stored', $own !== null && (string) $own['settingValue'] === '7');
    // The cookie's lifetime is read from the answer to the sign-in itself.
    $b3 = newBrowser();
    $page3 = req($b3, 'GET', '/login');
    $ans3 = req($b3, 'POST', '/login', ['csrf_token' => token($page3['body']), 'username' => $address(ALICE), 'password' => $password, 'stay_signed_in' => '1']);
    $set3 = setBy($ans3, 'portal_ss');
    $days = $set3 === null || $set3['maxAge'] === null ? -1.0 : $set3['maxAge'] / 86400;
    ok('A07 ... and the cookie then lasts about 7 days, not 30', $days > 6.9 && $days < 7.1, 'days ' . $days);
    $press('site', '31');
    $own = one("SELECT settingValue FROM tblSettings WHERE settingKey = 'auth.staySignedIn.days' AND siteID = ?", 'i', [$site]);
    ok('A08 the organisation asks for 31, ABOVE the installation\'s 30: refused, 7 stays', $own !== null && (string) $own['settingValue'] === '7');
    $press('site', '');
    ok('A09 an empty box returns it to following the installation', one("SELECT 1 AS n FROM tblSettings WHERE settingKey = 'auth.staySignedIn.days' AND siteID = ?", 'i', [$site]) === null);
    $b4 = newBrowser();
    $page4 = req($b4, 'GET', '/login');
    $ans4 = req($b4, 'POST', '/login', ['csrf_token' => token($page4['body']), 'username' => $address(BOB), 'password' => $password, 'stay_signed_in' => '1']);
    $days4 = (setBy($ans4, 'portal_ss')['maxAge'] ?? 0) / 86400;
    ok('A10 ... and the cookie lasts about 30 days again', $days4 > 29.9 && $days4 < 30.1, 'days ' . $days4);

    // Installation 10 and the organisation's own 20 asked for: refused, and a stored figure above is still held to 10.
    $press('global', '10');
    $press('site', '20');
    $own = one("SELECT settingValue FROM tblSettings WHERE settingKey = 'auth.staySignedIn.days' AND siteID = ?", 'i', [$site]);
    ok('A11 installation 10: an organisation asking for 20 is refused', $own === null);
    setOrgDays(25); // as a restore or hand-written SQL could leave it
    $b5 = newBrowser();
    $page5 = req($b5, 'GET', '/login');
    $ans5 = req($b5, 'POST', '/login', ['csrf_token' => token($page5['body']), 'username' => $address(FRED), 'password' => $password, 'stay_signed_in' => '1']);
    $days5 = (setBy($ans5, 'portal_ss')['maxAge'] ?? 0) / 86400;
    ok('A12 a figure stored ABOVE the installation\'s is still held to it (10 days)', $days5 > 9.9 && $days5 < 10.1, 'days ' . $days5);
    setOrgDays(null);

    // The installation switches it off: a cookie issued before stops working, and the tick goes.
    setDays(30);
    $old = rememberedBrowser(ALICE);
    setDays(0);
    $res = req($old, 'GET', '/account');
    ok('A13 installation back to 0: a cookie issued before is not honoured, and its row is ended', wasRestored($res, '/account') === false && rowOfCookie(cookieOf($old)) === null);
    ok('A14 ... and the sign-in page no longer draws the tick', str_contains(req($b, 'GET', '/login')['body'], 'name="stay_signed_in"') === false);
    setDays(30);
}

// =============================================================================
// B. The basic promise
// =============================================================================
function secB(): void
{
    global $child, $sep;
    head('B. The basic promise, and what is written down');
    fresh();
    [$b, $ans] = signIn(ALICE, true);
    $before = (string) $b['c']['PHPSESSID'];
    $issued = setBy($ans, 'portal_ss');
    ok('B01 ticking at sign-in sends a portal_ss cookie', $issued !== null && strlen($issued['value']) === 97);
    ok(
        'B02 the cookie is HttpOnly, SameSite=Lax, path /, no Domain, and not Secure over plain HTTP',
        $issued !== null && stripos($issued['raw'], 'HttpOnly') !== false && stripos($issued['raw'], 'SameSite=Lax') !== false
        && stripos($issued['raw'], 'path=/') !== false && stripos($issued['raw'], 'domain=') === false && stripos($issued['raw'], 'secure') === false,
        $issued['raw'] ?? ''
    );
    $c0  = cookieOf($b);
    $row = rowOfCookie($c0);
    ok('B03 one row exists, for the account, remembered by password, with a short browser label', $row !== null && (int) $row['userID'] === ALICE && $row['via'] === 'password' && (string) $row['browserLabel'] === 'Chrome on Linux');
    ok(
        'B04 the row holds a HASH of the secret, never the secret or the whole cookie',
        $row !== null && $row['secretHash'] === secretHashOf($c0) && $row['secretHash'] !== partsOf($c0)['secret'] && $row['selector'] === partsOf($c0)['selector']
    );
    ok('B05 the sign-in number in the row is the account\'s own', $row !== null && (int) $row['signInVersion'] === (int) one('SELECT signInVersion AS v FROM tblUsers WHERE userID = ?', 'i', [ALICE])['v']);
    ok('B06 no network address or browser text is stored in the row', $row !== null && count(array_filter(array_keys($row), static fn (string $k): bool => stripos($k, 'ip') === 0 || stripos($k, 'agent') !== false)) === 0);

    closeBrowser($b);
    $first = req($b, 'GET', '/account/notifications');
    ok('B07 closed, then a deep address: a redirect to the SAME address that starts a session', wasRestored($first, '/account/notifications'), (string) $first['status'] . ' ' . $first['location']);
    ok('B08 ... with a NEW session identifier', cookieOf($b, 'PHPSESSID') !== '' && cookieOf($b, 'PHPSESSID') !== $before);
    $c1 = cookieOf($b);
    ok('B09 ... and a NEW portal_ss cookie (the secret was replaced)', $c1 !== '' && $c1 !== $c0 && partsOf($c1)['selector'] === partsOf($c0)['selector']);
    $second = req($b, 'GET', '/account/notifications');
    ok('B10 the second request is the page itself, signed in', $second['status'] === 200);
    ok('B11 no password was asked for: the restored session holds NO sign-in proof', sessionHolds($b, 'reauth_proof') === false && sessionHolds($b, 'restored_sign_in') === true);
    ok('B12 a signed-in request with a query string is simply answered (no redirect)', req($b, 'GET', '/account?tab=1')['status'] === 200);

    closeBrowser($b);
    $withQuery = req($b, 'GET', '/account/notifications?x=1');
    ok('B13 the query string survives the redirect', wasRestored($withQuery, '/account/notifications?x=1'), $withQuery['location']);

    // No tick: closed means signed out.
    [$n] = signIn(BOB, false);
    closeBrowser($n);
    $none = req($n, 'GET', '/account');
    ok('B14 without the tick, a closed browser is signed out (sent to the sign-in page)', $none['status'] === 302 && str_contains($none['location'], 'login') && rowsOf(BOB) === []);

    // What is written down.
    $secret = partsOf($c1)['secret'];
    $selector = partsOf($c1)['selector'];
    $c2 = cookieOf($b);
    $needles = [partsOf($c0)['secret'], partsOf($c2)['secret'], $selector, 'Chrome on Linux'];
    $found = [];
    foreach (['tblActivityLogs', 'tblErrors'] as $table) {
        foreach (q("SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND DATA_TYPE IN ('varchar','text','mediumtext','longtext','char')", 's', [$table]) as $col) {
            foreach ($needles as $needle) {
                $n2 = (int) (one('SELECT COUNT(*) AS n FROM `' . $table . '` WHERE `' . $col['c'] . '` LIKE ?', 's', ['%' . $needle . '%'])['n'] ?? 0);
                if ($n2 > 0) {
                    $found[] = $table . '.' . $col['c'];
                }
            }
        }
    }
    ok('B15 neither a secret, the selector nor the browser label is in the activity log or the error log', $found === [], implode(', ', $found));
    $files = '';
    foreach (glob($child . $sep . '*.log') ?: [] as $log) {
        $files .= (string) file_get_contents($log);
    }
    ok('B16 ... nor in the server\'s own log files', str_contains($files, $selector) === false && str_contains($files, partsOf($c0)['secret']) === false && str_contains($files, $secret) === false);
    $descs = array_column(q("SELECT activityDescription AS description FROM tblActivityLogs WHERE activityType LIKE 'RememberedSignIn%' AND userID = ?", 'i', [ALICE]), 'description');
    $allNumbers = $descs !== [] && count(array_filter($descs, static fn (string $d): bool => preg_match('/^[A-Za-z\' -]+\(record \d+\)\.$/', $d) === 1 || preg_match('/^[A-Za-z\' -]+\(\d+\)\.$/', $d) === 1)) === count($descs);
    ok('B17 the activity records for it are fixed words and a number', $allNumbers, implode(' | ', $descs));
    ok('B18 "started" and "used" were each recorded', activityCount('RememberedSignInStarted', ALICE) >= 1 && activityCount('RememberedSignInUsed', ALICE) >= 2);

    $acct = req($b, 'GET', '/account');
    ok(
        'B19 the account page lists the browser, marks this one, and shows no secret',
        $acct['status'] === 200 && str_contains($acct['body'], 'Browsers that stay signed in') && str_contains($acct['body'], 'This browser')
        && str_contains($acct['body'], 'Chrome on Linux') && str_contains($acct['body'], $selector) === false && str_contains($acct['body'], partsOf($c2)['secret']) === false
    );
}

// =============================================================================
// C. Rolling
// =============================================================================
function secC(): void
{
    head('C. Rolling');
    fresh();
    $b   = rememberedBrowser(ALICE);
    $row = rowsOf(ALICE)[0];
    ageRow((int) $row['rememberedID'], 'lastUsedAtUtc', 29 * 86400);
    $res = req($b, 'GET', '/account');
    ok('C01 29 days idle: still restored', wasRestored($res, '/account'));
    $after = rowsOf(ALICE)[0];
    $age = (int) one('SELECT TIMESTAMPDIFF(SECOND, lastUsedAtUtc, UTC_TIMESTAMP()) AS s FROM tblRememberedSignIn WHERE rememberedID = ?', 'i', [(int) $row['rememberedID']])['s'];
    ok('C02 ... and the 30 days start again from now', $age >= 0 && $age < 30);

    // 31 days.
    closeBrowser($b);
    ageRow((int) $row['rememberedID'], 'lastUsedAtUtc', 31 * 86400);
    $res = req($b, 'GET', '/account');
    ok('C03 31 days idle: not restored (sent to sign in), the row is ended and the cookie cleared', wasRestored($res, '/account') === false && rowsOf(ALICE) === [] && cookieOf($b) === '' && (setBy($res, 'portal_ss')['expired'] ?? false) === true);

    // A visit in a live session moves the date after an hour, not before.
    $b2 = rememberedBrowser(ALICE);
    $id = (int) rowsOf(ALICE)[0]['rememberedID'];
    $res = req($b2, 'GET', '/account'); // restore
    ageRow($id, 'lastUsedAtUtc', 2 * 86400);
    req($b2, 'GET', '/account'); // confirms the cookie; touched moment is "now"
    req($b2, 'GET', '/account/notifications');
    $idle = (int) one('SELECT TIMESTAMPDIFF(SECOND, lastUsedAtUtc, UTC_TIMESTAMP()) AS s FROM tblRememberedSignIn WHERE rememberedID = ?', 'i', [$id])['s'];
    ok('C04 a page view inside the hour does NOT move the date', $idle > 2 * 86400 - 60);
    editSession($b2, static fn (string $body): string => (string) preg_replace_callback('/(remembered_touched_at\|i:)(\d+)(;)/', static fn (array $m): string => $m[1] . ((int) $m[2] - 3601) . $m[3], $body, 1));
    $cBefore = cookieOf($b2);
    $view = req($b2, 'GET', '/account/notifications');
    $idle = (int) one('SELECT TIMESTAMPDIFF(SECOND, lastUsedAtUtc, UTC_TIMESTAMP()) AS s FROM tblRememberedSignIn WHERE rememberedID = ?', 'i', [$id])['s'];
    ok('C05 a page view after an hour moves the date to now', $idle < 30, 'idle ' . $idle);
    $again = setBy($view, 'portal_ss');
    ok('C06 ... and the SAME cookie is sent again with a new end date about 30 days away', $again !== null && $again['value'] === $cBefore && ($again['maxAge'] ?? 0) > 29.9 * 86400);

    // Things that are not a visit.
    ageRow($id, 'lastUsedAtUtc', 2 * 86400);
    editSession($b2, static fn (string $body): string => (string) preg_replace_callback('/(remembered_touched_at\|i:)(\d+)(;)/', static fn (array $m): string => $m[1] . ((int) $m[2] - 3601) . $m[3], $body, 1));
    req($b2, 'GET', '/assets/css/portal.css', null, ['Sec-Fetch-Dest' => 'style']);
    req($b2, 'GET', '/account', null, ['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'cors']);
    req($b2, 'GET', '/api/v1/ping', null, ['Sec-Fetch-Dest' => 'empty']);
    req($b2, 'GET', '/account/notifications', null, ['Sec-Fetch-Dest' => 'image']);
    $idle = (int) one('SELECT TIMESTAMPDIFF(SECOND, lastUsedAtUtc, UTC_TIMESTAMP()) AS s FROM tblRememberedSignIn WHERE rememberedID = ?', 'i', [$id])['s'];
    ok('C07 a picture, a script poll, an API call and an image request do NOT extend it', $idle > 2 * 86400 - 60, 'idle ' . $idle);
    req($b2, 'GET', '/account/notifications');
    $idle = (int) one('SELECT TIMESTAMPDIFF(SECOND, lastUsedAtUtc, UTC_TIMESTAMP()) AS s FROM tblRememberedSignIn WHERE rememberedID = ?', 'i', [$id])['s'];
    ok('C08 twin: an ordinary page opening, same session, does', $idle < 30);
}

// =============================================================================
// D. Two-factor
// =============================================================================
function appCodeFor(string $key): string
{
    // Since #624 an authenticator code works once. This test asks for several
    // codes inside one 30-second step, so the record of the step last used is
    // cleared first; whether a code is refused twice is tools/two-step-selftest.php's.
    q('UPDATE `tblUsers` SET `totpLastStep` = NULL WHERE `userID` BETWEEN ' . LOW . ' AND ' . HIGH);
    return \Portal\Core\Totp::getCode($key);
}

function secD(): void
{
    global $address, $password, $repo, $sep, $carlKey;
    head('D. Two-factor');
    fresh();
    require_once $repo . $sep . 'web' . $sep . '_core' . $sep . 'Totp.php';

    // CARL gets two-factor through the real pages, once.
    if (isset($carlKey) === false || $carlKey === '') {
        [$cb] = signIn(CARL);
        $page = req($cb, 'GET', '/auth/2fa/setup');
        $key = preg_match('#<code[^>]*\bid="totpKey"[^>]*>((?:<span class="mx-1">[A-Z2-7]{4}</span><wbr>){8})</code>#', $page['body'], $m) === 1 ? (string) preg_replace('#<[^>]+>#', '', $m[1]) : '';
        req($cb, 'POST', '/auth/2fa/setup', ['csrf_token' => token($page['body']), 'code' => $key === '' ? '' : appCodeFor($key)]);
        $carlKey = $key;
    }
    if ($carlKey === '' || (int) one('SELECT totpEnabled AS t FROM tblUsers WHERE userID = ?', 'i', [CARL])['t'] !== 1) {
        refuse('two-factor could not be switched on for the made-up person through the real page');
    }
    q('DELETE FROM `tblRememberedSignIn` WHERE `userID` = ?', 'i', [CARL]);

    [$b, $ans] = signIn(CARL, true);
    ok('D01 password alone with the tick: sent to the code page, NOTHING remembered yet', $ans['status'] === 302 && str_contains($ans['location'], '2fa/verify') && rowsOf(CARL) === [] && cookieOf($b) === '');
    $page = req($b, 'GET', '/auth/2fa/verify');
    $wrong = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    while (in_array($wrong, [appCodeFor($carlKey), \Portal\Core\Totp::getCode($carlKey, time() - 30), \Portal\Core\Totp::getCode($carlKey, time() + 30), \Portal\Core\Totp::getCode($carlKey, time() - 60), \Portal\Core\Totp::getCode($carlKey, time() + 60)], true) === true) {
        $wrong = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }
    $bad = req($b, 'POST', '/auth/2fa/verify', ['csrf_token' => token($page['body']), 'code' => $wrong]);
    ok('D02 a WRONG code: still nothing remembered', rowsOf(CARL) === [] && cookieOf($b) === '' && signedIn($b) === false);
    $page = req($b, 'GET', '/auth/2fa/verify');
    $good = req($b, 'POST', '/auth/2fa/verify', ['csrf_token' => token($page['body']), 'code' => appCodeFor($carlKey)]);
    $row = rowsOf(CARL)[0] ?? null;
    ok('D03 the right code: now it is remembered, as having passed two-factor', $good['status'] === 302 && $row !== null && (int) $row['twoStepPassed'] === 1 && cookieOf($b) !== '' && signedIn($b) === true);
    closeBrowser($b);
    $res = req($b, 'GET', '/account');
    ok('D04 closed: restored with NO code asked', wasRestored($res, '/account') && signedIn($b) === true);

    // Twin / ordering: without the tick, nothing is remembered even after the code.
    [$b2] = signIn(CARL, false);
    $page = req($b2, 'GET', '/auth/2fa/verify');
    req($b2, 'POST', '/auth/2fa/verify', ['csrf_token' => token($page['body']), 'code' => appCodeFor($carlKey)]);
    ok('D05 twin: no tick, right code: signed in, nothing more remembered', signedIn($b2) === true && count(rowsOf(CARL)) === 1);

    // A row from before two-factor was switched on.
    $a = rememberedBrowser(ALICE);
    q('UPDATE `tblUsers` SET `totpEnabled` = 1 WHERE `userID` = ?', 'i', [ALICE]);
    $res = req($a, 'GET', '/account');
    ok('D06 two-factor switched on AFTER that sign-in: not restored, row ended', wasRestored($res, '/account') === false && rowsOf(ALICE) === []);
    q('UPDATE `tblUsers` SET `totpEnabled` = 0 WHERE `userID` = ?', 'i', [ALICE]);
    $a2 = rememberedBrowser(ALICE);
    ok('D07 twin: with two-factor off again and a new tick, it works', wasRestored(req($a2, 'GET', '/account'), '/account'));
}

// =============================================================================
// E. A copied cookie
// =============================================================================
function secE(): void
{
    head('E. A copied cookie');
    fresh();
    $control = rememberedBrowser(BOB);
    $o  = rememberedBrowser(ALICE);
    $c0 = cookieOf($o);
    $rowId = (int) rowOfCookie($c0)['rememberedID'];
    $t  = newBrowser();
    $t['c']['portal_ss'] = $c0; // a thief with a copy

    $r1 = req($o, 'GET', '/account');
    $c1 = cookieOf($o);
    $row = rowOfCookie($c1);
    ok('E01 the owner comes back: restored, the secret is replaced', wasRestored($r1, '/account') && $c1 !== $c0 && $row !== null);
    ok('E02 the row keeps the secret just presented as "previous", and notes when it was replaced', $row !== null && $row['previousHash'] === secretHashOf($c0) && $row['secretHash'] === secretHashOf($c1) && $row['rotatedAtUtc'] !== null && $row['confirmedAtUtc'] === null);
    req($o, 'GET', '/account');
    ok('E03 the very next request (carrying the new cookie) marks it as ARRIVED', rowOfCookie($c1)['confirmedAtUtc'] !== null);

    $r2 = req($t, 'GET', '/account');
    ok('E04 the thief inside the 60 seconds looks like a second tab: let in, with NO new cookie (the stated limit)', wasRestored($r2, '/account') && setBy($r2, 'portal_ss') === null && rowOfCookie($c1)['secretHash'] === secretHashOf($c1));
    ok('E05 ... and nothing was raised', activityCount('RememberedSignInReplayed', ALICE) === 0 && count(rowsOf(ALICE)) === 1);

    ageRow($rowId, 'rotatedAtUtc', 120);
    $t2 = newBrowser();
    $t2['c']['portal_ss'] = $c0;
    $r3 = req($t2, 'GET', '/account');
    ok('E06 the thief AFTER the allowance, the owner having confirmed: the alarm — every row of that member is gone', wasRestored($r3, '/account') === false && rowsOf(ALICE) === [] && activityCount('RememberedSignInReplayed', ALICE) === 1);
    ok('E07 ... the OWNER\'s open session ends too (the number moved)', signedIn($o) === false);
    ok('E08 ... and so does the thief\'s earlier session', signedIn($t) === false);
    $login = req($t2, 'GET', '/login');
    ok('E09 ... the cookie is cleared and the next page says what happened', cookieOf($t2) === '' && str_contains($login['body'], 'signed out everywhere'), 'cookie[' . cookieOf($t2) . '] r3 ' . $r3['status'] . ' ' . $r3['location'] . ' flash-in-r3 ' . (str_contains($r3['body'], 'signed out everywhere') ? 'y' : 'n'));
    ok('E10 a DIFFERENT member remembered on another browser is untouched', rowsOf(BOB) !== [] && wasRestored(req($control, 'GET', '/account'), '/account'));

    // The same, with the thief going first and the owner second.
    fresh();
    $control = rememberedBrowser(BOB);
    $o  = rememberedBrowser(ALICE);
    $c0 = cookieOf($o);
    $rowId = (int) rowOfCookie($c0)['rememberedID'];
    $t  = newBrowser();
    $t['c']['portal_ss'] = $c0;
    req($t, 'GET', '/account');
    req($t, 'GET', '/account');
    ageRow($rowId, 'rotatedAtUtc', 120);
    $rOwner = req($o, 'GET', '/account');
    ok('E11 two holders taking turns: whoever goes second is caught, the thief going first included', wasRestored($rOwner, '/account') === false && rowsOf(ALICE) === [] && activityCount('RememberedSignInReplayed', ALICE) >= 1);
    ok('E12 ... and the thief\'s open session ends', signedIn($t) === false);

    // The answer was lost on the way.
    fresh();
    $o  = rememberedBrowser(ALICE);
    $c0 = cookieOf($o);
    $rowId = (int) rowOfCookie($c0)['rememberedID'];
    $lost = newBrowser();
    $lost['c']['portal_ss'] = $c0;
    $got = req($lost, 'GET', '/account', null, [], null, true);
    $c1 = cookieOf($lost);
    $lost['c']['portal_ss'] = $c0; // the new cookie never arrived: the browser still holds the old one
    req($lost, 'GET', '/account');
    ok('E13 a lost answer: the new secret never confirmed, so the row waits', wasRestored($got, '/account') && rowOfCookie($c1)['confirmedAtUtc'] === null);
    ageRow($rowId, 'rotatedAtUtc', 120);
    closeBrowser($lost);
    $lost['c']['portal_ss'] = $c0;
    $again = req($lost, 'GET', '/account');
    $c2 = cookieOf($lost);
    ok('E14 the OLD cookie again, later: let in and given a fresh one (not an alarm)', wasRestored($again, '/account') && $c2 !== $c0 && $c2 !== $c1 && rowOfCookie($c2) !== null && activityCount('RememberedSignInReplayed', ALICE) === 0);
    ok('E15 the row now keeps the one presented, and the never-delivered one has FALLEN OUT', rowOfCookie($c2)['previousHash'] === secretHashOf($c0) && rowOfCookie($c2)['secretHash'] === secretHashOf($c2));
    ageRow($rowId, 'rotatedAtUtc', 120);
    $holder = newBrowser();
    $holder['c']['portal_ss'] = $c1;
    $r = req($holder, 'GET', '/account');
    ok('E16 whoever holds that never-delivered secret raises the alarm', wasRestored($r, '/account') === false && rowsOf(ALICE) === [] && activityCount('RememberedSignInReplayed', ALICE) === 1);

    // A guess: the right selector, a wrong secret.
    fresh();
    $control = rememberedBrowser(BOB);
    $o  = rememberedBrowser(ALICE);
    $guess = newBrowser();
    $guess['c']['portal_ss'] = partsOf(cookieOf($o))['selector'] . '.' . bin2hex(random_bytes(32));
    $r = req($guess, 'GET', '/account');
    ok('E17 the right selector with a wrong secret: the alarm (that member\'s rows are gone)', wasRestored($r, '/account') === false && rowsOf(ALICE) === []);
    ok('E18 ... and it spoke of nobody but that member', rowsOf(BOB) !== []);

    // Eight real simultaneous requests with one cookie.
    fresh();
    $o  = rememberedBrowser(ALICE);
    $c0 = cookieOf($o);
    $handles = [];
    $multi = curl_multi_init();
    global $port2, $state;
    for ($i = 0; $i < 8; $i++) {
        $h = curl_init('http://127.0.0.1:' . $port2 . '/account');
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => ['Cookie: portal_ss=' . $c0, 'Sec-Fetch-Dest: document', 'Sec-Fetch-Mode: navigate', 'Accept: text/html', 'User-Agent: ' . UA, 'Expect:']]);
        curl_multi_add_handle($multi, $h);
        $handles[] = $h;
    }
    do {
        $status = curl_multi_exec($multi, $active);
        if ($active > 0) {
            curl_multi_select($multi, 0.2);
        }
    } while ($active > 0 && $status === CURLM_OK);
    $restored = 0;
    $newCookies = 0;
    foreach ($handles as $h) {
        $raw = (string) curl_multi_getcontent($h);
        $head = substr($raw, 0, (int) curl_getinfo($h, CURLINFO_HEADER_SIZE));
        if (curl_getinfo($h, CURLINFO_HTTP_CODE) === 302 && preg_match('/^Set-Cookie:\s*PHPSESSID=/mi', $head) === 1) {
            $restored++;
        }
        if (preg_match('/^Set-Cookie:\s*portal_ss=[0-9a-f]/mi', $head) === 1) {
            $newCookies++;
        }
        curl_multi_remove_handle($multi, $h);
    }
    ok('E19 eight requests at once with one cookie: ALL are let in', $restored === 8, $restored . ' of 8');
    ok('E20 ... exactly ONE of them was given a new cookie, and no alarm was raised', $newCookies === 1 && activityCount('RememberedSignInReplayed', ALICE) === 0 && count(rowsOf(ALICE)) === 1, $newCookies . ' new cookies');
}

// =============================================================================
// F. Every way it ends
// =============================================================================
function secF(): void
{
    global $newPassword, $password, $address, $child, $sep;
    head('F. Every way it ends');
    fresh();
    $bob = rememberedBrowser(BOB);

    // 1. A password change, pressed on the real page.
    $a1 = rememberedBrowser(ALICE);
    $a2 = rememberedBrowser(ALICE);
    req($a1, 'GET', '/account'); // restore one
    $page = req($a1, 'GET', '/account');
    $res = req($a1, 'POST', '/account/change-password', ['csrf_token' => token($page['body']), 'current_password' => $password, 'new_password' => $newPassword, 'new_password_confirm' => $newPassword]);
    ok('F01 password changed on the real page', in_array($res['status'], [302, 200], true) && password_verify($newPassword, (string) one('SELECT passwordHash AS h FROM tblLocalAccounts WHERE userID = ?', 'i', [ALICE])['h']) === true, $res['location']);
    ok('F02 ... the browser that changed it stays signed in until it is closed', signedIn($a1) === true);
    $res2 = req($a2, 'GET', '/account');
    ok('F03 ... the OTHER remembered browser of that member is not restored', wasRestored($res2, '/account') === false);
    closeBrowser($a1);
    $res1 = req($a1, 'GET', '/account');
    ok('F04 ... and the changing browser, once closed, must sign in and tick again', wasRestored($res1, '/account') === false);
    closeBrowser($bob);
    ok('F05 control: another member stays remembered', wasRestored(req($bob, 'GET', '/account'), '/account'));
    givePassword(ALICE);

    // 2. Sign out everywhere else.
    $f1 = rememberedBrowser(FRED);
    $f2 = rememberedBrowser(FRED);
    req($f2, 'GET', '/account'); // an open session on the other browser
    req($f1, 'GET', '/account');
    $page = req($f1, 'GET', '/account');
    $res = req($f1, 'POST', '/account/sign-out-others', ['csrf_token' => token($page['body'])]);
    ok('F06 "Sign out everywhere else": done', $res['status'] === 302 && str_contains($res['location'], 'signed_out_others=1'), $res['location']);
    ok('F07 ... every remembered browser of that member is ended', rowsOf(FRED) === []);
    ok('F08 ... the OTHER browser\'s open session is dead', signedIn($f2) === false);
    ok('F09 ... the browser that pressed stays signed in', signedIn($f1) === true);
    closeBrowser($bob);
    ok('F10 control: another member stays remembered', wasRestored(req($bob, 'GET', '/account'), '/account'));

    // 3. Switched off, and on again, by an administrator.
    $ePre = rememberedBrowser(ERIN); // remembered BEFORE the switch-off, and kept closed
    $e = rememberedBrowser(ERIN);
    req($e, 'GET', '/account');
    [$admin] = signIn(DORA);
    $press = static function (bool $active) use (&$admin, $address): array {
        $page = req($admin, 'GET', '/admin/users');
        $post = ['csrf_token' => token($page['body']), 'action' => 'update', 'userID' => (string) ERIN, 'fullName' => 'Stay Erin', 'emailAddress' => $address(ERIN), 'phoneNumber' => '01000 000000'];
        if ($active === true) {
            $post['isActive'] = '1';
        }

        return req($admin, 'POST', '/admin/users/save', $post);
    };
    $versionBefore = (int) one('SELECT signInVersion AS v FROM tblUsers WHERE userID = ?', 'i', [ERIN])['v'];
    $pressRes = $press(false);
    ok('F11b switching the account off moves its sign-in number (so switching it on again cannot revive an old sign-in)', (int) one('SELECT signInVersion AS v FROM tblUsers WHERE userID = ?', 'i', [ERIN])['v'] > $versionBefore);
    ok('F11 an administrator switches the account off on the Users page', (int) one('SELECT isActive AS a FROM tblUsers WHERE userID = ?', 'i', [ERIN])['a'] === 0, $pressRes['status'] . ' ' . $pressRes['location']);
    ok('F12 ... the member\'s open session ends at once', signedIn($e) === false);
    $press(true);
    ok('F13 switched on again', (int) one('SELECT isActive AS a FROM tblUsers WHERE userID = ?', 'i', [ERIN])['a'] === 1);
    ok('F13b ... and the OLD open session does not come back to life (off then on must not revive it)', signedIn($e) === false);
    ok('F13c ... nor does a browser remembered BEFORE the switch-off', wasRestored(req($ePre, 'GET', '/account'), '/account') === false);
    $e2 = rememberedBrowser(ERIN);
    ok('F14 twin: a browser remembered after switching back on works', wasRestored(req($e2, 'GET', '/account'), '/account'));

    // 4. Anything that moves the number (offboarding, merge, directory sync, emergency button, whole restore).
    $a = rememberedBrowser(ALICE);
    $aCookie = cookieOf($a);
    q('UPDATE tblUsers SET signInVersion = signInVersion + 1 WHERE userID = ?', 'i', [ALICE]);
    ok('F15 the account\'s sign-in number moves (as every other way of ending sessions does): not restored, and the row is ended', wasRestored(req($a, 'GET', '/account'), '/account') === false && rowOfCookie($aCookie) === null);
    $a = rememberedBrowser(ALICE);
    ok('F16 twin: a new tick on the new number works', wasRestored(req($a, 'GET', '/account'), '/account'));

    // 5. Switched off in the database, and a membership ended.
    $g = rememberedBrowser(GINA);
    q('UPDATE tblUsers SET isActive = 0 WHERE userID = ?', 'i', [GINA]);
    ok('F17 an account that is switched off is not restored, and its row is ended', wasRestored(req($g, 'GET', '/account'), '/account') === false && rowsOf(GINA) === []);
    q('UPDATE tblUsers SET isActive = 1 WHERE userID = ?', 'i', [GINA]);
    $g = rememberedBrowser(GINA);
    q('UPDATE tblUserSites SET isActive = 0 WHERE userID = ?', 'i', [GINA]);
    ok('F18 a member removed from every organisation: not restored', wasRestored(req($g, 'GET', '/account'), '/account') === false);
    q('UPDATE tblUserSites SET isActive = 1 WHERE userID = ?', 'i', [GINA]);

    // 6. Everybody made to choose a new password.
    $a = rememberedBrowser(ALICE);
    $aCookie = cookieOf($a);
    q('UPDATE tblLocalAccounts SET mustChangePasswordAt = UTC_TIMESTAMP() WHERE userID = ?', 'i', [ALICE]);
    ok('F19 the account must choose a new password and has not: not restored, and the row is ended', wasRestored(req($a, 'GET', '/account'), '/account') === false && rowOfCookie($aCookie) === null);
    q('UPDATE tblLocalAccounts SET mustChangePasswordAt = NULL WHERE userID = ?', 'i', [ALICE]);

    // 7. Signing out ends only this browser.
    $h1 = rememberedBrowser(ERIN);
    $h2 = rememberedBrowser(ERIN);
    req($h1, 'GET', '/account');
    $beforeLogout = count(rowsOf(ERIN));
    $outPage = req($h1, 'GET', '/account');
    req($h1, 'POST', '/logout', ['csrf_token' => token($outPage['body'])]); // signed in, so the form token is needed
    $rowsLeft = rowsOf(ERIN);
    ok('F20 signing out ends THIS browser\'s row and cookie only', count($rowsLeft) === $beforeLogout - 1 && cookieOf($h1) === '' && signedIn($h1) === false, 'before ' . $beforeLogout . ' after ' . count($rowsLeft) . ' cookie[' . cookieOf($h1) . ']');
    ok('F21 ... the other browser of the same member is still remembered', wasRestored(req($h2, 'GET', '/account'), '/account'));
    // Signing out with the cookie but no session left.
    $h3 = rememberedBrowser(ERIN);
    $before = count(rowsOf(ERIN));
    req($h3, 'GET', '/logout');
    ok('F22 signing out with only the cookie left (no session) still ends that browser\'s row', count(rowsOf(ERIN)) === $before - 1 && cookieOf($h3) === '');

    // 8. A one-table restore may not bring rows back; a whole restore ends every browser.
    global $repo;
    $source = (string) file_get_contents($repo . $sep . 'web' . $sep . '_core' . $sep . 'DbBackup.php');
    ok('F23 a one-table restore is refused for this table (it is on the whole-database-only list)', preg_match('/WHOLE_DATABASE_ONLY\s*=\s*\[[^\]]*tblRememberedSignIn/s', $source) === 1);
    ok('F24 a whole restore ends every session through the one place that does it (not driven here: see the header)', str_contains($source, 'endEverySessionAfterRestore'));
}

// =============================================================================
// G. D-289 — the sensitive pages ask everybody
// =============================================================================
/** @return array<string, array{who:int, run:callable, still:?callable, twin:bool}> */
function sensitiveActions(): array
{
    global $address, $site;
    $tokenFrom = static function (array &$b, string $page = '/account'): string {
        return token(req($b, 'GET', $page)['body']);
    };

    return [
        'email change' => ['mode' => 'loc', 'who' => GINA, 'twin' => true, 'run' => static function (array &$b) use ($tokenFrom, $address): array {
            return req($b, 'POST', '/account/save', ['csrf_token' => $tokenFrom($b), 'fullName' => 'Stay Gina', 'emailAddress' => 'changed-' . bin2hex(random_bytes(3)) . '@selftest-stay.invalid', 'phoneNumber' => '01000 000000']);
        }, 'still' => static fn (): bool => (string) one('SELECT emailAddress AS e FROM tblUsers WHERE userID = ?', 'i', [GINA])['e'] === 'selftest-stay-' . GINA . '@selftest-stay.invalid'],
        'add a passkey' => ['mode' => 'json', 'who' => GINA, 'twin' => true, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/account/webauthn', ['csrf_token' => $tokenFrom($b), 'action' => 'register_options'], ['Accept' => 'application/json', 'Sec-Fetch-Dest' => 'empty']);
        }, 'still' => null],
        'remove a passkey' => ['mode' => 'loc', 'who' => GINA, 'twin' => true, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/account/webauthn/delete', ['csrf_token' => $tokenFrom($b), 'credID' => '99999999']);
        }, 'still' => null],
        'unlink a sign-in account' => ['mode' => 'loc', 'who' => GINA, 'twin' => true, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/account/unlink', ['csrf_token' => $tokenFrom($b), 'linkID' => '99999999']);
        }, 'still' => null],
        'ask for erasure' => ['mode' => 'flash:Nothing was sent.', 'who' => GINA, 'twin' => false, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/account/erasure-request', ['csrf_token' => $tokenFrom($b, '/account/erasure-request')]);
        }, 'still' => static fn (): bool => (int) (one('SELECT COUNT(*) AS n FROM tblErasureRequest WHERE userID = ?', 'i', [GINA])['n'] ?? 0) === 0],
        'delete my account' => ['mode' => 'flash:Nothing was sent.', 'who' => GINA, 'twin' => false, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/account/delete/confirm', ['csrf_token' => $tokenFrom($b, '/account/delete')]);
        }, 'still' => static fn (): bool => (int) (one('SELECT COUNT(*) AS n FROM tblErasureRequest WHERE userID = ?', 'i', [GINA])['n'] ?? 0) === 0],
        'restore a backup' => ['mode' => 'flash:Nothing was restored.', 'who' => DORA, 'twin' => true, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/admin/maintenance/backup', ['csrf_token' => $tokenFrom($b, '/admin/maintenance/backup'), 'action' => 'restore_full', 'name' => 'not-a-snapshot']);
        }, 'still' => null],
        'restore one table' => ['mode' => 'flash:Nothing was restored.', 'who' => DORA, 'twin' => true, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/admin/maintenance/backup', ['csrf_token' => $tokenFrom($b, '/admin/maintenance/backup'), 'action' => 'restore_table', 'name' => 'not-a-snapshot', 'table' => 'tblNothing']);
        }, 'still' => null],
        // The other backup actions (D-289: "the backup pages"; check finding 4). Posted with made-up names, so a twin
        // that passes the fresh-sign-in ask is refused later for its name and never touches a real snapshot.
        'delete a snapshot' => ['mode' => 'flash:Nothing was deleted.', 'who' => DORA, 'twin' => true, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/admin/maintenance/backup', ['csrf_token' => $tokenFrom($b, '/admin/maintenance/backup'), 'action' => 'delete', 'name' => 'not-a-snapshot']);
        }, 'still' => null],
        'delete a files copy' => ['mode' => 'flash:Nothing was deleted.', 'who' => DORA, 'twin' => true, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/admin/maintenance/backup', ['csrf_token' => $tokenFrom($b, '/admin/maintenance/backup'), 'action' => 'delete_files_copy', 'name' => 'not-a-copy']);
        }, 'still' => null],
        'put kept rows back' => ['mode' => 'flash:Nothing was put back.', 'who' => DORA, 'twin' => true, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/admin/maintenance/backup', ['csrf_token' => $tokenFrom($b, '/admin/maintenance/backup'), 'action' => 'put_held_back', 'table' => 'tblNothing']);
        }, 'still' => null],
        'throw kept rows away' => ['mode' => 'flash:Nothing was thrown away.', 'who' => DORA, 'twin' => true, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/admin/maintenance/backup', ['csrf_token' => $tokenFrom($b, '/admin/maintenance/backup'), 'action' => 'discard_held', 'table' => 'tblNothing']);
        }, 'still' => null],
        'change the backup schedule' => ['mode' => 'flash:Nothing was changed.', 'who' => DORA, 'twin' => false, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/admin/maintenance/backup', ['csrf_token' => $tokenFrom($b, '/admin/maintenance/backup'), 'action' => 'save_schedule']);
        }, 'still' => null],
        'change the off-site destination' => ['mode' => 'flash:Nothing has been changed.', 'who' => DORA, 'twin' => false, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/admin/maintenance/offsite-backup', ['csrf_token' => $tokenFrom($b, '/admin/maintenance/offsite-backup'), 'action' => 'save', 'destination' => 'rclone', 'rcloneRemote' => 'ssi:fake']);
        }, 'still' => static fn (): bool => (string) (one("SELECT settingValue AS v FROM tblSettings WHERE settingKey = 'backup.offsite.rcloneRemote' AND siteID IS NULL")['v'] ?? '') !== 'ssi:fake'],
        // D-289 round-2 check, finding B: the general Settings editor stores the same backup rows (edit, add, delete).
        'change a backup setting on the general Settings page' => ['mode' => 'flash:Nothing has been changed.', 'who' => DORA, 'twin' => false, 'run' => static function (array &$b) use ($tokenFrom): array {
            $row = one("SELECT settingID AS i FROM tblSettings WHERE settingKey = 'backup.schedule.keep' AND siteID IS NULL");
            return req($b, 'POST', '/settings/save', ['csrf_token' => $tokenFrom($b, '/settings'), 'settingID' => (string) ($row['i'] ?? 0), 'settingKey' => 'backup.schedule.keep', 'settingValue' => '77']);
        }, 'still' => static fn (): bool => (string) (one("SELECT settingValue AS v FROM tblSettings WHERE settingKey = 'backup.schedule.keep' AND siteID IS NULL")['v'] ?? '') !== '77'],
        'add a backup setting on the general Settings page' => ['mode' => 'flash:Nothing has been changed.', 'who' => DORA, 'twin' => false, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/settings/save', ['csrf_token' => $tokenFrom($b, '/settings'), 'settingID' => '0', 'settingKey' => 'backup.offsite.keepWeekly', 'settingValue' => '77']);
        }, 'still' => static fn (): bool => (int) (one("SELECT COUNT(*) AS n FROM tblSettings WHERE settingKey = 'backup.offsite.keepWeekly' AND siteID IS NOT NULL AND settingValue = '77'")['n'] ?? 0) === 0],
        'delete a backup setting on the general Settings page' => ['mode' => 'flash:Nothing has been deleted.', 'who' => DORA, 'twin' => false, 'run' => static function (array &$b) use ($tokenFrom): array {
            $row = one("SELECT settingID AS i FROM tblSettings WHERE settingKey = 'backup.schedule.frequency' AND siteID IS NULL");
            return req($b, 'POST', '/settings', ['csrf_token' => $tokenFrom($b, '/settings'), 'action' => 'delete', 'settingID' => (string) ($row['i'] ?? 0)]);
        }, 'still' => static fn (): bool => one("SELECT settingID AS i FROM tblSettings WHERE settingKey = 'backup.schedule.frequency' AND siteID IS NULL") !== null],
        'download a backup' => ['mode' => 'flash:Nothing was downloaded.', 'who' => DORA, 'twin' => true, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/admin/maintenance/backup/download', ['csrf_token' => $tokenFrom($b, '/admin/maintenance/backup'), 'name' => 'not-a-snapshot', 'passphrase' => 'x', 'passphraseAgain' => 'x']);
        }, 'still' => null],
        'import a backup' => ['mode' => 'flash:Nothing was imported.', 'who' => DORA, 'twin' => true, 'run' => static function (array &$b) use ($tokenFrom): array {
            return req($b, 'POST', '/admin/maintenance/backup/import', ['csrf_token' => $tokenFrom($b, '/admin/maintenance/backup'), 'action' => 'inspect', 'passphrase' => 'x']);
        }, 'still' => null],
    ];
}

function secG(): void
{
    global $address, $password;
    head('G. D-289: sign in again for sensitive changes');
    fresh();
    q('DELETE FROM tblErasureRequest WHERE userID BETWEEN ' . LOW . ' AND ' . HIGH);
    $actions = sensitiveActions();
    $made = [];
    foreach ([GINA, DORA] as $who) {
        // A restored session (never proved anything), and an ordinary one whose proof is ten minutes old.
        $r = rememberedBrowser($who);
        $res = req($r, 'GET', '/account');
        $made[$who]['restored'] = $r;
        ok('G00 ' . $who . ' is really in a RESTORED session', wasRestored($res, '/account') && sessionHolds($r, 'restored_sign_in') && sessionHolds($r, 'reauth_proof') === false);
        [$o] = signIn($who);
        signedIn($o);
        ageProof($o, 600);
        $made[$who]['aged'] = $o;
    }
    $n = 0;
    foreach ($actions as $label => $action) {
        $n++;
        $id = sprintf('G%02d', $n);
        $who = $action['who'];
        $b = $made[$who]['restored'];
        $res = $action['run']($b);
        $seen = refusalSeen($b, $res, $action['mode']);
        ok($id . 'a ' . $label . ': REFUSED in a restored session', $seen === true, $res['status'] . ' ' . $res['location']);
        if ($action['still'] !== null) {
            ok($id . 'b ' . $label . ': ... and nothing was changed', ($action['still'])() === true);
        }
        $b = $made[$who]['aged'];
        $res = $action['run']($b);
        ok($id . 'c ' . $label . ': REFUSED in an ORDINARY session whose sign-in is ten minutes old (everybody, D-289)', refusalSeen($b, $res, $action['mode']) === true, $res['status'] . ' ' . $res['location']);
        if ($action['twin'] === true) {
            [$f] = signIn($who);
            signedIn($f);
            $res = $action['run']($f);
            ok($id . 'd twin ' . $label . ': NOT refused for that reason straight after a real sign-in', refusalSeen($f, $res, $action['mode']) === false, $res['status'] . ' ' . $res['location']);
        }
    }

    // The two erasure pages: drawn with a notice and a disabled button without a proof, enabled with one.
    $r = $made[GINA]['restored'];
    [$fresh] = signIn(GINA);
    foreach (['/account/erasure-request', '/account/delete'] as $page) {
        $with = req($fresh, 'GET', $page)['body'];
        $without = req($r, 'GET', $page)['body'];
        ok('G90 ' . $page . ': a notice and a disabled button without a recent sign-in', str_contains($without, NEEDS) && preg_match('/<button[^>]*btn-danger[^>]*disabled/', $without) === 1);
        ok('G91 ' . $page . ': twin: neither straight after a real sign-in', str_contains($with, NEEDS) === false && preg_match('/<button[^>]*btn-danger[^>]*disabled/', $with) !== 1);
    }

    // Name-only change is allowed in a restored session; the e-mail address is not. Two-factor set-up, end to end.
    $r = $made[GINA]['restored'];
    $page = req($r, 'GET', '/account');
    $res = req($r, 'POST', '/account/save', ['csrf_token' => token($page['body']), 'fullName' => 'Stay Gina Renamed', 'emailAddress' => (string) one('SELECT emailAddress AS e FROM tblUsers WHERE userID = ?', 'i', [GINA])['e'], 'phoneNumber' => '01000 000001']);
    ok('G92 a restored session may still change its name and telephone number (the rule is for the e-mail address)', (string) one('SELECT fullName AS n FROM tblUsers WHERE userID = ?', 'i', [GINA])['n'] === 'Stay Gina Renamed' && str_contains((string) $res['location'], 'needs_sign_in') === false);

    // Two-factor set-up with a RIGHT code: refused when restored, works straight after signing in.
    global $repo, $sep;
    require_once $repo . $sep . 'web' . $sep . '_core' . $sep . 'Totp.php';
    // The set-up page itself is where this refusal shows: without a recent sign-in it draws the notice and NO key and
    // NO code box, so there is no right code to post (a real code can only be read from a page that offers one).
    $keyOn = static fn (string $html): string => preg_match('#<code[^>]*\bid="totpKey"#', $html) === 1 ? 'key' : '';
    $hr = rememberedBrowser(HANK);
    req($hr, 'GET', '/account');
    $pg = req($hr, 'GET', '/auth/2fa/setup');
    $post = req($hr, 'POST', '/auth/2fa/setup', ['csrf_token' => token($pg['body']), 'code' => '123456']);
    ok('G93 two-factor set-up in a RESTORED session: the page draws the notice and no authenticator key, and nothing is switched on', str_contains($pg['body'], NEEDS) && $keyOn($pg['body']) === '' && (int) one('SELECT totpEnabled AS t FROM tblUsers WHERE userID = ?', 'i', [HANK])['t'] === 0 && $post['status'] !== 500);
    [$ho] = signIn(HANK);
    signedIn($ho);
    ageProof($ho, 600);
    $pg = req($ho, 'GET', '/auth/2fa/setup');
    ok('G94 ... and in an ordinary session whose sign-in is ten minutes old', str_contains($pg['body'], NEEDS) && $keyOn($pg['body']) === '');
    [$hf] = signIn(HANK);
    $pg = req($hf, 'GET', '/auth/2fa/setup');
    $page = $pg['body'];
    $key = preg_match('#<code[^>]*\bid="totpKey"[^>]*>((?:<span class="mx-1">[A-Z2-7]{4}</span><wbr>){8})</code>#', $page, $m) === 1 ? (string) preg_replace('#<[^>]+>#', '', $m[1]) : '';
    req($hf, 'POST', '/auth/2fa/setup', ['csrf_token' => token($page), 'code' => $key === '' ? '' : \Portal\Core\Totp::getCode($key)]);
    ok('G95 twin: straight after a real sign-in the page offers a key and a right code switches two-factor on', str_contains($pg['body'], NEEDS) === false && $key !== '' && (int) one('SELECT totpEnabled AS t FROM tblUsers WHERE userID = ?', 'i', [HANK])['t'] === 1);
    q('UPDATE tblUsers SET totpEnabled = 0, totpSecret = NULL WHERE userID = ?', 'i', [HANK]);
    q('UPDATE tblUsers SET emailAddress = ?, fullName = ? WHERE userID = ?', 'ssi', [$address(GINA), 'Stay Gina', GINA]);
}

// =============================================================================
// H. Other people
// =============================================================================
function secH(): void
{
    global $child, $sep;
    head('H. Other people on the same browser');
    fresh();
    // Somebody else signs in where A's cookie waits: A does not come back.
    $b = rememberedBrowser(ALICE);
    [$b, $ans] = signIn(BOB, false, $b, null, [], ['Sec-Fetch-Dest' => 'iframe']);
    ok('H01 a DIFFERENT member signs in on a browser holding somebody else\'s cookie: that cookie\'s row is ended', $ans['status'] === 302 && rowsOf(ALICE) === [] && cookieOf($b) === '');
    ok('H02 ... and nothing was remembered for the second person (they did not tick)', rowsOf(BOB) === []);
    // The same person proving who they are keeps theirs.
    $c = rememberedBrowser(ALICE);
    [$c] = signIn(ALICE, false, $c, null, [], ['Sec-Fetch-Dest' => 'iframe']);
    ok('H03 twin: the SAME person signing in again keeps their own row and cookie', count(rowsOf(ALICE)) === 1 && cookieOf($c) !== '');
    closeBrowser($c);
    ok('H04 ... and it still works', wasRestored(req($c, 'GET', '/account'), '/account'));

    // A wish left in the session by an abandoned sign-in elsewhere is not handed to the next person.
    $d = newBrowser();
    req($d, 'GET', '/login');
    editSession($d, static fn (string $body): string => $body . 'oauth_stay|b:1;');
    [$d, $ans] = signIn(ERIN, false, $d);
    ok('H05 a tick left over from an abandoned Microsoft or Google sign-in is NOT passed to the next person (they ticked nothing)', $ans['status'] === 302 && rowsOf(ERIN) === [] && cookieOf($d) === '' && sessionHolds($d, 'oauth_stay') === false);

    // A group-role sign-in is refused: the class's own sentence, with the sign-in itself working.
    $page = req($d, 'GET', '/account');
    ok('H06 (the sign-in in H05 worked)', $page['status'] === 200);
}

// =============================================================================
// J. Closed, half-upgraded, no session cookie
// =============================================================================
function secJ(): void
{
    global $child, $sep, $state;
    head('J. A closed portal, a missing table, a browser that keeps no session');
    fresh();
    $b = rememberedBrowser(ALICE);
    $c0 = cookieOf($b);
    $secret0 = rowOfCookie($c0)['secretHash'];

    // The emergency file.
    file_put_contents($child . $sep . 'web' . $sep . '.offline', 'x');
    $res = req($b, 'GET', '/account');
    ok('J01 the emergency FILE: nobody is restored, the cookie is left alone, the row is unchanged', wasRestored($res, '/account') === false && cookieOf($b) === $c0 && rowOfCookie($c0)['secretHash'] === $secret0, (string) $res['status']);
    @unlink($child . $sep . 'web' . $sep . '.offline');
    ok('J02 twin: with the file gone the same cookie works', wasRestored(req($b, 'GET', '/account'), '/account'));

    // The emergency button's setting.
    closeBrowser($b);
    $c1 = cookieOf($b);
    q("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (NULL, 'portal.emergency.active', '1', '0', 0) ON DUPLICATE KEY UPDATE settingValue = '1'");
    $res = req($b, 'GET', '/account');
    ok('J03 the emergency BUTTON: nobody is restored, the row is unchanged', wasRestored($res, '/account') === false && rowOfCookie($c1)['secretHash'] === secretHashOf($c1));
    q("UPDATE tblSettings SET settingValue = '0' WHERE settingKey = 'portal.emergency.active' AND siteID IS NULL");
    ok('J04 twin: switched back off, the same cookie works', wasRestored(req($b, 'GET', '/account'), '/account'));

    // The loop guard: a browser that keeps no session cookie.
    fresh();
    $b = rememberedBrowser(ALICE);
    $first = req($b, 'GET', '/account');
    unset($b['c']['PHPSESSID']); // the browser refuses to keep its session cookie
    $second = req($b, 'GET', '/account');
    ok('J05 a browser that keeps no session cookie is restored once and then answered SIGNED OUT, never sent round again', wasRestored($first, '/account') && $second['status'] === 302 && str_contains($second['location'], 'login') && wasRestored($second, '/account') === false);

    // A missing table.
    fresh();
    $b = rememberedBrowser(ALICE);
    q('RENAME TABLE `tblRememberedSignIn` TO `tblRememberedSignIn_off`');
    $state['renamed'] = true;
    $errors = errorCount();
    $res = req($b, 'GET', '/account');
    ok('J06 the table is missing (an upgrade not yet run): an old cookie is simply signed out, with no error page', $res['status'] === 302 && str_contains($res['location'], 'login'), (string) $res['status']);
    [$p, $ans] = signIn(BOB, true);
    ok('J07 ... a sign-in with the tick still works, and nothing is remembered', $ans['status'] === 302 && signedIn($p) === true && cookieOf($p) === '');
    ok('J08 ... ordinary pages still answer', req($p, 'GET', '/account/notifications')['status'] === 200 && req($p, 'GET', '/login')['status'] !== 500);
    ok('J09 ... and nothing was written to the error table', errorCount() === $errors);
    q('RENAME TABLE `tblRememberedSignIn_off` TO `tblRememberedSignIn`');
    $state['renamed'] = false;

    // The setting row missing.
    fresh();
    $b = rememberedBrowser(ALICE);
    q("DELETE FROM tblSettings WHERE settingKey = 'auth.staySignedIn.days' AND siteID IS NULL");
    $res = req($b, 'GET', '/account');
    $loginBrowser = newBrowser();
    $page = req($loginBrowser, 'GET', '/login');
    ok('J10 the setting row missing counts as 0: no tick, and an old cookie is not honoured', str_contains($page['body'], 'name="stay_signed_in"') === false && wasRestored($res, '/account') === false);
    setDays(30);
}

// =============================================================================
// K. Bad input, and requests that must never restore
// =============================================================================
function secK(): void
{
    head('K. Bad input, and requests that must never restore');
    fresh();
    $errors = errorCount();
    $cases = [
        'a list (portal_ss[]=x)'  => 'portal_ss[]=x',
        'wrong shape (upper case)' => 'portal_ss=' . strtoupper(bin2hex(random_bytes(16))) . '.' . strtoupper(bin2hex(random_bytes(32))),
        'far too long'            => 'portal_ss=' . str_repeat('a', 4000),
        'a selector nobody has'   => 'portal_ss=' . bin2hex(random_bytes(16)) . '.' . bin2hex(random_bytes(32)),
        'empty'                   => 'portal_ss=',
    ];
    $n = 0;
    foreach ($cases as $label => $cookie) {
        $n++;
        $b = newBrowser();
        $res = req($b, 'GET', '/account', null, ['Cookie' => $cookie]);
        ok(sprintf('K%02d a bad cookie (%s): signed out cleanly, never an error page', $n, $label), $res['status'] === 302 && str_contains($res['location'], 'login'), (string) $res['status']);
    }
    ok('K06 none of them wrote to the error table', errorCount() === $errors);
    $res = req($b, 'GET', '/account', null, ['Cookie' => $cases['a selector nobody has']]);
    ok('K07 an unknown selector clears the cookie', (setBy($res, 'portal_ss')['expired'] ?? false) === true);

    // Requests that must not restore.
    $b = rememberedBrowser(ALICE);
    $c0 = cookieOf($b);
    $same = static fn (): bool => rowOfCookie($c0) !== null && rowOfCookie($c0)['secretHash'] === secretHashOf($c0);
    $never = [
        'a POST'                                   => ['POST', '/account/notifications', []],
        'a picture'                                => ['GET', '/account', ['Sec-Fetch-Dest' => 'image']],
        'a frame'                                  => ['GET', '/account', ['Sec-Fetch-Dest' => 'iframe']],
        'a script request'                         => ['GET', '/account', ['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'cors']],
        'an old browser that does not accept HTML' => ['GET', '/account', ['Sec-Fetch-Dest' => null, 'Sec-Fetch-Mode' => null, 'Sec-Fetch-Site' => null, 'Accept' => '*/*']],
        'an API key'                               => ['GET', '/account', ['Authorization' => 'Bearer wbms_not-a-real-key']],
        'an api/ address'                          => ['GET', '/api/v1/ping', []],
        'a cron/ address'                          => ['GET', '/cron/health', []],
        'the sign-out address'                     => ['GET', '/logout', []],
    ];
    $n = 7;
    foreach ($never as $label => [$method, $path, $headers]) {
        $n++;
        $c = newBrowser();
        $c['c']['portal_ss'] = $c0;
        $res = $method === 'POST' ? req($c, 'POST', $path, [], $headers) : req($c, 'GET', $path, null, $headers);
        $stillThere = $label === 'the sign-out address' ? true : $same();
        ok(sprintf('K%02d %s: not restored, the secret not replaced', $n, $label), wasRestored($res, $path) === false && $stillThere === true, (string) $res['status']);
        if ($label === 'the sign-out address') {
            $b = rememberedBrowser(ALICE);
            $c0 = cookieOf($b);
        }
    }
    // Twins: the same cookie, a normal page opening, with and without Sec-Fetch headers.
    $c = newBrowser();
    $c['c']['portal_ss'] = $c0;
    ok('K17 twin: a normal page opening (Sec-Fetch-Dest: document) restores', wasRestored(req($c, 'GET', '/account'), '/account'));
    $b = rememberedBrowser(ALICE);
    $c = newBrowser();
    $c['c']['portal_ss'] = cookieOf($b);
    ok('K18 twin: an older browser sending no Sec-Fetch headers but accepting HTML restores', wasRestored(req($c, 'GET', '/account', null, ['Sec-Fetch-Dest' => null, 'Sec-Fetch-Mode' => null, 'Sec-Fetch-Site' => null]), '/account'));

    // The service worker's page opening (finding 1 of the independent check): dest `empty` WITH mode `navigate`
    // is a person opening a page; every other mode with dest `empty`, and a frame even in navigate mode, is not.
    $b = rememberedBrowser(ALICE);
    $c = newBrowser();
    $c['c']['portal_ss'] = cookieOf($b);
    ok('K19 twin: a page opened through the service worker (Dest: empty, Mode: navigate) restores', wasRestored(req($c, 'GET', '/account', null, ['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Mode' => 'navigate']), '/account'));
    $b = rememberedBrowser(ALICE);
    $k = cookieOf($b);
    $n = 19;
    foreach (['same-origin' => ['empty', 'same-origin'], 'no-cors' => ['empty', 'no-cors'], 'cors' => ['empty', 'cors'], 'no mode at all' => ['empty', null],
        'a frame in navigate mode' => ['iframe', 'navigate'], 'an object in navigate mode' => ['object', 'navigate'], 'a script in navigate mode' => ['script', 'navigate']] as $label => [$dest, $mode]) {
        $n++;
        $c = newBrowser();
        $c['c']['portal_ss'] = $k;
        $res = req($c, 'GET', '/account', null, ['Sec-Fetch-Dest' => $dest, 'Sec-Fetch-Mode' => $mode]);
        ok(sprintf('K%02d Dest: %s, Mode: %s (%s): not restored, the secret not replaced', $n, $dest, $mode ?? '-', $label), wasRestored($res, '/account') === false && rowOfCookie($k) !== null && rowOfCookie($k)['secretHash'] === secretHashOf($k), (string) $res['status']);
    }
}

// =============================================================================
// L. The data copy
// =============================================================================
function secL(): void
{
    head('L. The data copy');
    fresh();
    $b = rememberedBrowser(ALICE);
    req($b, 'GET', '/account');
    $c = cookieOf($b);
    $res = req($b, 'GET', '/account/data-export');
    $body = $res['body'];
    ok('L01 the data copy answers', $res['status'] === 200, (string) $res['status']);
    ok('L02 it lists the remembered browser by its label', str_contains($body, 'Chrome on Linux'));
    ok('L03 ... and holds no selector, no secret and no hash', str_contains($body, partsOf($c)['selector']) === false && str_contains($body, partsOf($c)['secret']) === false && str_contains($body, secretHashOf($c)) === false && stripos($body, 'secretHash') === false);
}

// =============================================================================
// Run everything
// =============================================================================
// STAY_SECTIONS=F,H runs only those sections and skips M and the plants (for working on one part).
$only = getenv('STAY_SECTIONS') !== false && getenv('STAY_SECTIONS') !== '' ? explode(',', (string) getenv('STAY_SECTIONS')) : [];
foreach (['secA', 'secB', 'secC', 'secD', 'secE', 'secF', 'secG', 'secH', 'secJ', 'secK', 'secL'] as $section) {
    if ($only === [] || in_array(substr($section, 3), $only, true) === true) {
        $section();
    }
}
if ($only !== []) {
    cleanup();
    echo "\n{$pass} passed, {$fail} failed (only sections " . implode(',', $only) . ").\n";
    exit($fail === 0 ? 0 : 1);
}

// =============================================================================
// M. One real browser
// =============================================================================
head('M. One real browser (headless Chrome)');
$chrome = (string) (getenv('CHROME_PATH') !== false && getenv('CHROME_PATH') !== '' ? getenv('CHROME_PATH') : '');
if ($chrome === '') {
    foreach ([
        '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
    ] as $try) {
        if (is_file($try) === true) {
            $chrome = $try;
            break;
        }
    }
}
if ($chrome === '' || is_file($chrome) === false) {
    echo "SKIP — no Chrome or Chromium found (set CHROME_PATH); section M was NOT run, so whether a real browser sends Sec-Fetch-Dest: document and follows the restore is unmeasured by this run.\n";
} else {
    fresh();
    $b = rememberedBrowser(ALICE);
    $cookie = cookieOf($b);
    $profile = $child . $sep . 'chrome-profile';
    @mkdir($profile, 0700);
    @unlink($child . $sep . 'headers.log');
    $run = static function (string $url) use ($chrome, $profile): string {
        $args = [$chrome, '--headless=new', '--disable-gpu', '--user-data-dir=' . $profile, '--virtual-time-budget=6000', '--dump-dom', $url];
        if (getenv('CHROME_NO_SANDBOX') === '1') {
            array_splice($args, 2, 0, ['--no-sandbox']);
        }
        $p = proc_open($args, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (is_resource($p) === false) {
            return '';
        }
        stream_set_blocking($pipes[1], false);
        $out = '';
        $until = microtime(true) + 60;
        while (microtime(true) < $until) {
            $out .= (string) stream_get_contents($pipes[1]);
            if (proc_get_status($p)['running'] === false) {
                break;
            }
            usleep(100000);
        }
        $out .= (string) stream_get_contents($pipes[1]);
        if (proc_get_status($p)['running'] === true) {
            proc_terminate($p, 9);
        }
        proc_close($p);

        return $out;
    };
    $run('http://127.0.0.1:' . $port . '/__stay_cookie?v=' . $cookie);
    $dom = $run('http://127.0.0.1:' . $port . '/account');
    $log = (string) @file_get_contents($child . $sep . 'headers.log');
    ok('M01 a real browser, opening a page as a normal navigation, sends Sec-Fetch-Dest: document and the cookie', str_contains($log, '/account dest=document mode=navigate cookie=yes') === true, trim($log));
    ok('M02 ... and the restore works there: it lands on the account page signed in, not the sign-in form', $dom !== '' && str_contains($dom, 'name="username"') === false && str_contains($dom, 'Browsers that stay signed in') === true, 'DOM length ' . strlen($dom));

    // M03-M06 (check finding 1): once the portal's own service worker is installed it re-fetches every page,
    // and real Chrome then sends Sec-Fetch-Dest: empty with Sec-Fetch-Mode: navigate. Every live site (a worker
    // needs HTTPS or localhost) is in that state from the second page on. The first run above is a brand-new
    // profile, which is why M01/M02 could never see it. Here the SAME profile comes back, the session cookie
    // is gone (a closed browser), the worker is in control, and the kept cookie must still restore.
    // Fresh kept browser for Bob, used by ONE long-lived browser process (cookies in memory) that installs the worker.
    $b3      = rememberedBrowser(BOB);
    $cookie3 = cookieOf($b3);
    $rowId   = (int) (rowOfCookie($cookie3)['rememberedID'] ?? 0);
    $flag    = $child . $sep . 'age.flag';
    @unlink($flag);
    @unlink($child . $sep . 'headers.log');
    $driverArgs = ['node', __DIR__ . $sep . 'stay-signed-in-browser-driver.mjs', 'http://127.0.0.1:' . $port, $cookie3, $flag, $chrome];
    $dp = proc_open($driverArgs, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $dpipes);
    $result = [];
    $log3   = '';
    if (is_resource($dp) === true) {
        $until = microtime(true) + 120;
        while (microtime(true) < $until && ($line = fgets($dpipes[1])) !== false) {
            if (trim($line) === 'AGE_NOW') {
                // The restore happened and the worker is in control; now make the row ten days old.
                $log3 = (string) @file_get_contents($child . $sep . 'headers.log');
                @unlink($child . $sep . 'headers.log');
                ageRow($rowId, 'lastUsedAtUtc', 10 * 86400);
                file_put_contents($flag, '1');
            } elseif (str_starts_with($line, 'RESULT ') === true) {
                $result = (array) json_decode(substr($line, 7), true);
                break;
            }
        }
        // Let the driver EXIT on its own: after printing RESULT it still closes its browser, waits for it to end and
        // only then deletes its /tmp/ssi-driver-* profile. Terminating it here (as this used to) skipped all of that
        // and left a Chrome running and a profile folder behind on every run (second check, finding D). Only when it
        // has not finished in 20 seconds is it stopped, and that is said.
        $waitUntil = microtime(true) + 20;
        while (microtime(true) < $waitUntil && (proc_get_status($dp)['running'] ?? false) === true) {
            usleep(100000);
        }
        if ((proc_get_status($dp)['running'] ?? false) === true) {
            fwrite(STDOUT, "  NOTE  the browser driver did not finish within 20 seconds and was stopped\n");
            proc_terminate($dp);
        }
        proc_close($dp);
    }
    $last = (string) @file_get_contents($child . $sep . 'headers.log');
    $idle = (int) (one('SELECT TIMESTAMPDIFF(SECOND, `lastUsedAtUtc`, UTC_TIMESTAMP()) AS `v` FROM `tblRememberedSignIn` WHERE `rememberedID` = ?', 'i', [$rowId])['v'] ?? 999999);
    ok('M03 the portal\'s own service worker was installed and was controlling the page', ($result['controlled'] ?? false) === true, json_encode($result));
    ok('M04 with the worker in control, a page opening reaches the server as Sec-Fetch-Dest: empty, Mode: navigate, with the kept cookie', str_contains($last, 'dest=empty mode=navigate cookie=yes') === true, trim($last));
    ok('M05 ... and the kept sign-in still restores: the account page, signed in, no sign-in form', ($result['usernameBox'] ?? true) === false && ($result['text'] ?? false) === true, json_encode($result));
    ok('M06 ... and the rolling date moved (the row was last used ten days ago; it was used just now)', $idle < 600, 'idle seconds: ' . $idle);
}

// =============================================================================
// N. The plants
// =============================================================================
head('N. Planted faults, each written into the scratch copy, proved applied, and required to turn a named check red');

/**
 * @param list<string>  $sections section function names to run while the fault is in
 * @param list<string>  $expect   ids (prefixes of check labels) that MUST be red
 */
function plant(string $name, string $relFile, string $search, string $replace, array $sections, array $expect): void
{
    global $child, $sep, $capture;
    $file = $child . $sep . 'web' . $sep . str_replace('/', $sep, $relFile);
    $original = (string) file_get_contents($file);
    if (substr_count($original, $search) !== 1) {
        ok("N plant '{$name}': the text to change appears exactly once (so the plant is really applied)", false, 'found ' . substr_count($original, $search) . ' times in ' . $relFile);

        return;
    }
    file_put_contents($file, str_replace($search, $replace, $original));
    $capture = [];
    $problem = '';
    try {
        foreach ($sections as $section) {
            $section();
        }
    } catch (Throwable $t) {
        $problem = $t->getMessage();
    }
    $got = $capture;
    $capture = null;
    file_put_contents($file, $original);
    $same = (string) file_get_contents($file) === $original;
    $red = [];
    $notes = '';
    foreach ($got as [$label, $passed, $why]) {
        if ($passed === false) {
            $red[] = strtok($label, ' ');
            $notes .= ' [' . strtok($label, ' ') . ': ' . $why . ']';
        }
    }
    ok("N plant '{$name}': applied, and the file was put back byte for byte", $same === true);
    foreach ($expect as $id) {
        ok("N plant '{$name}': the check {$id} turned red", in_array($id, $red, true) === true, 'red were: ' . implode(' ', array_unique($red)) . $notes . ($problem === '' ? '' : ' / ' . $problem));
    }
}

plant(
    'restore without comparing the sign-in number',
    '_core/RememberedSignIn.php',
    "|| (int) \$user['signInVersion'] !== (int) \$row['signInVersion']) {",
    ') {',
    ['secF'],
    ['F03', 'F15']
);
plant(
    'a replayed cookie does not raise the alarm',
    '_core/RememberedSignIn.php',
    'if ($verdict === self::V_ALARM) {',
    'if ($verdict === self::V_ALARM && false) {',
    ['secE'],
    ['E06', 'E17']
);
plant(
    'the secret is stored as it is, not hashed',
    '_core/RememberedSignIn.php',
    "\$hash     = hash('sha256', \$secret);",
    '$hash     = $secret;',
    ['secB'],
    ['B04']
);
plant(
    'the sign-in-again check removed from one sensitive page (unlink)',
    '_apps/auth/account/unlink.php',
    'if (SelfServicePassword::recentlyProvedThemselves($userId) === false) {',
    'if (false) {',
    ['secG'],
    ['G04a', 'G04c']
);
plant(
    'remembered BEFORE the two-factor code is asked for',
    '_apps/auth/login/index.php',
    "\$_SESSION['stay_via']        = 'password';",
    "\$_SESSION['stay_via']        = 'password'; \\Portal\\Core\\RememberedSignIn::issue(\$mysqli, \$loggedInUserId, 'password', false);",
    ['secD'],
    ['D01']
);
plant(
    'a restored session is given a sign-in proof',
    '_core/RememberedSignIn.php',
    "\$_SESSION[self::SESSION_RESTORED] = true;",
    "\$_SESSION[self::SESSION_RESTORED] = true; SelfServicePassword::recordProof(\$restored['userId'], 'password');",
    ['secG'],
    ['G00', 'G01a']
);
plant(
    'the loop guard removed',
    '_core/RememberedSignIn.php',
    'if (isset($_COOKIE[self::GUARD_COOKIE]) === true) {',
    'if (false) {',
    ['secJ'],
    ['J05']
);
plant(
    'the previous secret taken from the replaced one, not the presented one',
    '_core/RememberedSignIn.php',
    "\$up->bind_param('ssii', \$newHash, \$presentedHash, \$rowId, \$version);",
    "\$replaced = (string) \$row['secretHash']; \$up->bind_param('ssii', \$newHash, \$replaced, \$rowId, \$version);",
    ['secE'],
    ['E15', 'E16']
);
plant(
    'the browser\'s new cookie is never confirmed',
    '_core/RememberedSignIn.php',
    'UPDATE `tblRememberedSignIn` SET `confirmedAtUtc` = UTC_TIMESTAMP() WHERE `rememberedID` = ? AND `userID` = ? AND `secretHash` = ? AND `confirmedAtUtc` IS NULL',
    'UPDATE `tblRememberedSignIn` SET `confirmedAtUtc` = NULL WHERE `rememberedID` = ? AND `userID` = ? AND `secretHash` = ? AND `confirmedAtUtc` IS NULL',
    ['secE'],
    ['E03', 'E06']
);
plant(
    'a different person signing in leaves the earlier person\'s browser remembered',
    '_core/RememberedSignIn.php',
    "\$del = \$db->prepare('DELETE FROM `tblRememberedSignIn` WHERE `selector` = ? AND `userID` <> ?');",
    "\$del = \$db->prepare('DELETE FROM `tblRememberedSignIn` WHERE `selector` = ? AND `userID` = -1');",
    ['secH'],
    ['H01']
);
plant(
    'switching an account off leaves its sessions (the hook removed)',
    '_apps/admin/users/save.php',
    "if (\$isActive === 0 && \$storedIsActive === 1) {\n            Auth::endOtherSessionsOf(\$mysqli, (int) \$userID);\n        }",
    "if (false) {\n            Auth::endOtherSessionsOf(\$mysqli, (int) \$userID);\n        }",
    ['secF'],
    ['F11b']
);

fresh();
echo "\n";
cleanup();
if ($state['left'] !== 0) {
    $fail++;
    echo 'FAIL — rows with this test\'s numbers were left behind: ' . $state['left'] . "\n";
}
$total = $pass + $fail;
echo "{$pass} passed, {$fail} failed, {$total} checks.\n";
if (EXPECTED > 0 && $total !== EXPECTED && $fail === 0) {
    echo 'FAIL — expected ' . EXPECTED . " checks; a different number means a block was skipped or ran twice.\n";
    exit(1);
}
exit($fail === 0 ? 0 : 1);
