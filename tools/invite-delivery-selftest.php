<?php
// Path: tools/invite-delivery-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Invitations that can actually be used 🎟️🧪 (people sweep P2)
 * -----------------------------------------------------------------------------
 * REAL MySQL and PHP's built-in web server, driving the real pages on an
 * installation with NO way to send e-mail (what a fresh install is).
 *
 *  A. The link is shown once on /invites, works, is shown to nobody a second
 *     time, and is not in the database. The message says it was not e-mailed.
 *  B. A refused submit keeps the name and the user name; the boxes carry the
 *     phone-keyboard attributes; the welcome message is drawn as markdown.
 *  C. An address that already has an account here gets no invitation.
 *  D. An invitation to an address with an account: sign in to accept, the role
 *     is granted. To anybody not signed in as that account the page, and the
 *     answer to a submitted form, are the same as for an address with no
 *     account: nothing says that it exists or that it is switched off.
 *  E. An unusable link and a member on /invites get the portal's own pages.
 *  H. The username box left empty (#1238): an account is made with a name from
 *     the e-mail address, it signs in with the e-mail address, and a name that
 *     is already somebody's is never reused and their row is never touched.
 *
 * WHAT IT CANNOT PROVE: an e-mail that really is sent or queued (the other two
 * wordings), and that the Copy button works in a browser.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… [SELFTEST_DB_PASS=…] \
 *         [SELFTEST_WEB_PORT=9972] php tools/invite-delivery-selftest.php
 *         The database must already hold web/_sql/full_schema.sql. It deletes
 *         what it makes (addresses ending @idv.invalid).
 * Exit:   0 only when every check ran and passed; 1 on a failure; 2 refused.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$sep    = DIRECTORY_SEPARATOR;
$repo   = dirname(__DIR__);
$passed = 0;
$failed = 0;
$state  = ['proc' => null, 'child' => null];

function refuse(string $why): never
{
    echo "REFUSED: {$why}.\nA skipped test reads exactly like a passing one, so this refuses.\n";
    exit(2);
}

function check(string $name, bool $ok, string $detail = ''): bool
{
    global $passed, $failed;
    if ($ok === true) {
        $passed++;
        echo "  ✓ {$name}\n";

        return true;
    }
    $failed++;
    echo "  ✗ {$name}\n";
    if ($detail !== '') {
        echo '      ' . substr($detail, 0, 400) . "\n";
    }

    return false;
}

function head(string $text): void
{
    echo "\n{$text}\n";
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    refuse("set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}')");
}
foreach (['curl_init', 'proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("PHP's {$needed}() is missing");
    }
}
$dbHost = getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1';
$dbUser = getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root';
$dbPass = getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '';
$dbPort = getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$db->set_charset('utf8mb4');
if ((int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetch_row()[0] < 100) {
    refuse('load web/_sql/full_schema.sql first');
}

/** @param list<mixed> $params @return list<array<string,mixed>> */
function rows(mysqli $db, string $sql, string $types = '', array $params = []): array
{
    $stmt = $db->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $out    = $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $out;
}

/** @param list<mixed> $params */
function run(mysqli $db, string $sql, string $types = '', array $params = []): int
{
    $stmt = $db->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $n = $stmt->affected_rows;
    $stmt->close();

    return $n;
}

function one(mysqli $db, string $sql, string $types = '', array $params = []): int
{
    $r = rows($db, $sql, $types, $params);

    return $r === [] ? 0 : (int) array_values($r[0])[0];
}

spl_autoload_register(static function (string $class) use ($repo, $sep): void {
    if (str_starts_with($class, 'Portal\\Core\\') === false) {
        return;
    }
    $file = $repo . $sep . 'web' . $sep . '_core' . $sep . substr($class, strlen('Portal\\Core\\')) . '.php';
    if (is_file($file) === true) {
        require_once $file;
    }
});

// =============================================================================
// 🏗️ A copy of web/, so a planted fault never touches the repository
// =============================================================================
$child = sys_get_temp_dir() . $sep . 'invite-delivery-' . bin2hex(random_bytes(6));
$state['child'] = $child;
register_shutdown_function(static function () use (&$state): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
    }
    if ($state['child'] !== null && is_file($state['child'] . DIRECTORY_SEPARATOR . 'invite-delivery.marker') === true) {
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
file_put_contents($child . $sep . 'invite-delivery.marker', 'made by tools/invite-delivery-selftest.php');
$copied = 0;
$walk = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($repo . $sep . 'web', FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
foreach ($walk as $entry) {
    $relative = substr($entry->getPathname(), strlen($repo . $sep . 'web'));
    if (str_starts_with($relative, $sep . '_auth_keys') === true) {
        continue;
    }
    $to = $child . $sep . 'web' . $relative;
    if ($entry->isDir() === true) {
        @mkdir($to, 0700, true);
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
    "<?php\nreturn " . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true) . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));
file_put_contents($child . $sep . 'router.php', <<<'ROUTER'
<?php
// Written by tools/invite-delivery-selftest.php for ONE run. Test only.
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
ROUTER);

$port = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9972;
$probe = @fsockopen('127.0.0.1', $port, $errNo, $errText, 0.5);
if (is_resource($probe) === true) {
    fclose($probe);
    refuse("something already answers on port {$port}");
}
$jar = $child . $sep . 'cookies.txt';
$env = getenv();
unset($env['PHP_CLI_SERVER_WORKERS']);
$env['PORTAL_ENV'] = 'prod';
$state['proc'] = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log',
        '-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'max_execution_time=120',
        '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0',
        '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $child . $sep . 'server.log', 'a'], 2 => ['file', $child . $sep . 'server.log', 'a']],
    $pipes,
    $child,
    $env
);
if (is_resource($state['proc']) === false) {
    refuse('could not start PHP\'s web server');
}

/** One request: status, Location and body. Redirects are NOT followed. */
$http = static function (string $method, string $path, array $post = []) use ($port, $jar): array {
    $handle = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 90, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
    ]);
    if ($method === 'POST') {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = curl_exec($handle);
    if ($raw === false) {
        return ['status' => 0, 'location' => '', 'body' => 'no answer: ' . curl_error($handle)];
    }
    $headSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);

    return [
        'status'   => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
        'location' => preg_match('/^Location:\s*(\S+)\s*$/mi', substr((string) $raw, 0, $headSize), $mm) === 1 ? $mm[1] : '',
        'body'     => substr((string) $raw, $headSize),
    ];
};
$tokenOn = static function (string $html): string {
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $mm) === 1
        || preg_match('/<meta\s+name="csrf-token"\s+content="([^"]+)"/i', $html, $mm) === 1) {
        return html_entity_decode($mm[1], ENT_QUOTES, 'UTF-8');
    }

    return '';
};
$answered = false;
for ($i = 0; $i < 80; $i++) {
    if ($http('GET', '/login')['status'] > 0) {
        $answered = true;
        break;
    }
    usleep(250000);
}
if ($answered === false) {
    refuse('the test server never answered');
}

$site = \Portal\Core\Site::preDetect($db);
if (\Portal\Core\Site::detectionFailed() === true) {
    refuse('Site::preDetect() failed');
}

$wipe = static function () use ($db): void {
    $ids = array_map(static fn (array $r): int => (int) $r['userID'], rows($db, "SELECT `userID` FROM `tblUsers` WHERE `emailAddress` LIKE '%@idv.invalid'"));
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach (rows($db, "SELECT c.`TABLE_NAME` AS `t` FROM `information_schema`.`COLUMNS` c JOIN `information_schema`.`TABLES` t "
            . "ON t.`TABLE_SCHEMA` = c.`TABLE_SCHEMA` AND t.`TABLE_NAME` = c.`TABLE_NAME` AND t.`TABLE_TYPE` = 'BASE TABLE' "
            . "WHERE c.`TABLE_SCHEMA` = DATABASE() AND c.`COLUMN_NAME` = 'userID'") as $row) {
            foreach ($ids as $id) {
                run($db, 'DELETE FROM `' . $row['t'] . '` WHERE `userID` = ?', 'i', [$id]);
            }
        }
        foreach ($ids as $id) {
            run($db, 'DELETE FROM `tblUsers` WHERE `userID` = ?', 'i', [$id]);
        }
        run($db, "DELETE FROM `tblInvitation` WHERE `email` LIKE '%@idv.invalid'");
    } finally {
        $db->query('SET FOREIGN_KEY_CHECKS = 1');
    }
};
$siteUrlBefore = rows($db, "SELECT * FROM `tblSettings` WHERE `settingKey` = 'site.url' AND `siteID` IS NULL");
register_shutdown_function(static function () use ($db, $wipe, $siteUrlBefore): void {
    try {
        $wipe();
        run($db, "DELETE FROM `tblSettings` WHERE `settingKey` = 'site.url' AND `siteID` IS NULL");
        foreach ($siteUrlBefore as $r) {
            run($db, "INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, 'site.url', ?, '', 0)", 's', [$r['settingValue']]);
        }
    } catch (Throwable $e) {
        echo "  ! the clean-up could not finish ({$e->getMessage()})\n";
    }
});
$wipe();
run($db, "DELETE FROM `tblSettings` WHERE `settingKey` = 'site.url' AND `siteID` IS NULL");
run($db, "INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, 'site.url', ?, '', 0)", 's', ['http://127.0.0.1:' . $port]);

$password = 'Id' . bin2hex(random_bytes(8)) . '!9x';
$make = static function (string $name, int $admin) use ($db, $site, $password): int {
    run($db, 'INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`, `createdAt`) VALUES (?, ?, 1, ?, ?, NOW())', 'ssii', ['Selftest ' . $name, $name . '@idv.invalid', $admin, $admin]);
    $id = (int) $db->insert_id;
    run($db, 'INSERT INTO `tblUserSites` (`siteID`, `userID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$site, $id, $admin]);
    run($db, 'DELETE FROM `tblLocalAccounts` WHERE `username` = ?', 's', ['idv-' . $name]);
    run($db, 'INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$id, 'idv-' . $name, password_hash($password, PASSWORD_DEFAULT)]);

    return $id;
};
$signIn = static function (?string $who) use ($http, $tokenOn, $jar, $password): void {
    @unlink($jar);
    if ($who === null) {
        return;
    }
    $token = $tokenOn($http('GET', '/login')['body']);
    $in = $http('POST', '/login', ['csrf_token' => $token, 'username' => 'idv-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("signing in as {$who} did not answer a redirect (HTTP {$in['status']})");
    }
};
$issue = static function (string $emails, string $role) use ($http, $tokenOn): string {
    $csrf = $tokenOn($http('GET', '/invites/new')['body']);
    $http('POST', '/invites/save', ['csrf_token' => $csrf, 'emails' => $emails, 'role' => $role, 'expiryDays' => '7',
        'welcomeMessage' => 'Hello **friend**']);

    return html_entity_decode($http('GET', '/invites')['body'], ENT_QUOTES, 'UTF-8');
};
$seed = static function (string $email, string $role, int $creator) use ($db, $site): string {
    $token = bin2hex(random_bytes(32));
    run($db, 'INSERT INTO `tblInvitation` (`siteID`, `email`, `tokenHash`, `intendedRole`, `expiresAt`, `createdByID`) VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 7 DAY), ?)',
        'isssi', [$site, $email, hash('sha256', $token), $role, $creator]);

    return $token;
};

$admin = $make('admin', 1);
$signIn('admin');

$form = $http('GET', '/invites/new')['body'];
check('the role list names the roles, not their keys', preg_match('#<option value="user"[^>]*>\s*Member\s*</option>#', $form) === 1 && preg_match('#<option value="staff"[^>]*>\s*staff\s*</option>#', $form) !== 1);

head('A. With no way to send e-mail, the link is shown once');
$page = $issue('newperson@idv.invalid', 'user');
$found = preg_match('#/auth/invite\?token=([a-f0-9]{64})#', $page, $m) === 1;
$token = $found ? $m[1] : '';
check('A1 the page after issuing shows the invitation link', $found && str_contains($page, 'data-invite-links-once'));
check('A2 and says it could not be e-mailed, and never "Issued"', str_contains($page, 'could not be e-mailed') && str_contains($page, 'Issued 1 invitation') === false);
check('A3 the link is the stored invitation\'s own', $found && one($db, 'SELECT COUNT(*) FROM `tblInvitation` WHERE `tokenHash` = ?', 's', [hash('sha256', $token)]) === 1);
$dump = json_encode([rows($db, "SELECT * FROM `tblInvitation` WHERE `email` = 'newperson@idv.invalid'"), rows($db, 'SELECT * FROM `tblActivityLogs`')], JSON_INVALID_UTF8_SUBSTITUTE);
check('A4 the plain link is not in the invitations table or the activity log', $found && str_contains((string) $dump, $token) === false);
$again = $http('GET', '/invites')['body'];
check('A5 the second view does not show it', $found && str_contains($again, $token) === false && str_contains($again, 'data-invite-links-once') === false);

head('B. The acceptance form on a phone');
$signIn(null);
$form = $http('GET', '/auth/invite?token=' . $token);
check('B1 the welcome message is drawn as markdown', str_contains($form['body'], '<strong>friend</strong>') && str_contains($form['body'], '**friend**') === false);
check('B2 the user-name box does not capitalise and is named as a user name', preg_match('/name="username"[^>]*autocapitalize="none"[^>]*autocomplete="username"/s', $form['body']) === 1);
check('B3 both password boxes ask for a new password', substr_count($form['body'], 'autocomplete="new-password"') === 2);
$bad = $http('POST', '/auth/invite?token=' . $token, ['csrf_token' => $tokenOn($form['body']), 'token' => $token,
    'fullName' => 'Mia Typed', 'username' => 'miatyped', 'password' => 'short', 'passwordConfirm' => 'short']);
check('B4 a refused submit keeps the name and the user name', str_contains($bad['body'], 'value="Mia Typed"') && str_contains($bad['body'], 'value="miatyped"'));
check('B5 and never puts the password back', str_contains($bad['body'], 'value="short"') === false);

head('C. An address that already has an account here');
$ben = $make('ben', 0);
$signIn('admin');
$page = $issue('ben@idv.invalid', 'volunteer');
check('C1 no invitation is made', one($db, "SELECT COUNT(*) FROM `tblInvitation` WHERE `email` = 'ben@idv.invalid'") === 0);
check('C2 and the administrator is told where to give the role', str_contains($page, 'ben@idv.invalid already has an account: give them the role on User management'));

head('D. An invitation that meets an existing account');
$other = $make('other', 0);
$tok = $seed('ben@idv.invalid', 'volunteer', $admin);
$roles = static fn (int $id): int => one($db, "SELECT COUNT(*) FROM `tblUserRoles` ur JOIN `tblRoles` r ON r.`roleID` = ur.`roleID` WHERE ur.`userID` = ? AND r.`roleKey` = 'volunteer'", 'i', [$id]);
// What a page says, with the four things that differ between any two
// invitations (link, address, form token, script nonce) taken out.
$said = static function (string $body, string $token, string $email): string {
    $body = str_replace([$token, rawurlencode($token), $email], ['TOKEN', 'TOKEN', 'ADDRESS'], $body);
    $body = (string) preg_replace(['/name="csrf_token" value="[^"]*"/', '/nonce="[^"]*"/'], ['CSRF', 'NONCE'], $body);
    return $body;
};
$tokNew = $seed('nobody-yet@idv.invalid', 'volunteer', $admin);
$signIn(null);
$p = $http('GET', '/auth/invite?token=' . $tok);
$q = $http('GET', '/auth/invite?token=' . $tokNew);
check('D1 signed out: the same page as for an address with no account', $p['status'] === 200 && $q['status'] === 200
    && $said($p['body'], $tok, 'ben@idv.invalid') === $said($q['body'], $tokNew, 'nobody-yet@idv.invalid'));
check('D1b and that page offers signing in to accept', str_contains($p['body'], 'Sign in to accept') && str_contains($p['body'], 'You already have an account') === false);
$signIn('other');
$p = $http('GET', '/auth/invite?token=' . $tok);
$q = $http('GET', '/auth/invite?token=' . $tokNew);
check('D2 signed in as somebody else: the same page as for an address with no account, no Accept button', $p['status'] === 200
    && $said($p['body'], $tok, 'ben@idv.invalid') === $said($q['body'], $tokNew, 'nobody-yet@idv.invalid')
    && str_contains($p['body'], 'Accept the invitation') === false);
$users = one($db, 'SELECT COUNT(*) FROM `tblUsers`');
$form = static fn (string $body, string $t, string $name): array => ['csrf_token' => $tokenOn($body), 'token' => $t,
    'fullName' => 'Somebody', 'username' => $name, 'password' => $password, 'passwordConfirm' => $password];
$p = $http('GET', '/auth/invite?token=' . $tok);
$p = $http('POST', '/auth/invite?token=' . $tok, $form($p['body'], $tok, 'idv-untaken'));
check('D3 a submitted form for that address makes no account and changes nothing', one($db, 'SELECT COUNT(*) FROM `tblUsers`') === $users
    && $roles($other) === 0 && $roles($ben) === 0
    && one($db, 'SELECT COUNT(*) FROM `tblInvitation` WHERE `tokenHash` = ? AND `acceptedAt` IS NULL', 's', [hash('sha256', $tok)]) === 1);
$q = $http('GET', '/auth/invite?token=' . $tokNew);
$q = $http('POST', '/auth/invite?token=' . $tokNew, $form($q['body'], $tokNew, 'idv-ben'));
preg_match('#<div class="flash flash-danger">(.*?)</div>#s', $p['body'], $f1);
preg_match('#<div class="flash flash-danger">(.*?)</div>#s', $q['body'], $f2);
check('D3b and is refused in the same words as a taken user name on an address with no account', isset($f1[1], $f2[1])
    && $f1[1] === $f2[1] && str_contains($f1[1], 'could not be created with these details'), ($f1[1] ?? '-') . ' | ' . ($f2[1] ?? '-'));
// Through the real sign-in page, with the come-back address the button carries.
@unlink($jar);
$p = $http('GET', '/auth/invite?token=' . $tok);
preg_match('#href="([^"]*/login\?redirect=[^"]+)"#', $p['body'], $lm);
$loginPath = html_entity_decode((string) ($lm[1] ?? ''), ENT_QUOTES, 'UTF-8');
$csrf = $tokenOn($http('GET', $loginPath)['body']);
$in = $http('POST', $loginPath, ['csrf_token' => $csrf, 'username' => 'idv-ben', 'password' => $password]);
check('D4 signing in from the button comes back to the invitation', in_array($in['status'], [302, 303], true) && str_contains($in['location'], 'auth/invite?token=' . $tok), $in['status'] . ' ' . $in['location']);
$p = $http('GET', '/auth/invite?token=' . $tok);
check('D5 signed in as the invited person: the Accept button is there', str_contains($p['body'], 'Accept the invitation'));
$http('POST', '/auth/invite?token=' . $tok, ['csrf_token' => $tokenOn($p['body']), 'token' => $tok]);
check('D6 accepting grants the invited role to that account', $roles($ben) === 1);
check('D7 and spends the invitation, in their name, without making a second account', one($db, 'SELECT `acceptedByID` FROM `tblInvitation` WHERE `tokenHash` = ?', 's', [hash('sha256', $tok)]) === $ben
    && one($db, "SELECT COUNT(*) FROM `tblUsers` WHERE `emailAddress` = 'ben@idv.invalid'") === 1);
check('D8 it did not make them an administrator', one($db, 'SELECT `isSiteAdmin` FROM `tblUserSites` WHERE `userID` = ? AND `siteID` = ?', 'ii', [$ben, $site]) === 0
    && one($db, 'SELECT `isAdmin` FROM `tblUsers` WHERE `userID` = ?', 'i', [$ben]) === 0);
$off = $make('switchedoff', 0);
run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userID` = ?', 'i', [$off]);
$tokOff = $seed('switchedoff@idv.invalid', 'user', $admin);
$signIn(null);
$p = $http('GET', '/auth/invite?token=' . $tokOff);
$q = $http('GET', '/auth/invite?token=' . $tokNew);
check('D9 a switched-off account is not mentioned (same page as no account)', $p['status'] === 200
    && $said($p['body'], $tokOff, 'switchedoff@idv.invalid') === $said($q['body'], $tokNew, 'nobody-yet@idv.invalid'));
$http('POST', '/auth/invite?token=' . $tokOff, $form($p['body'], $tokOff, 'idv-untaken2'));
check('D9b and is not switched on or accepted for', one($db, 'SELECT `isActive` FROM `tblUsers` WHERE `userID` = ?', 'i', [$off]) === 0
    && one($db, 'SELECT COUNT(*) FROM `tblInvitation` WHERE `tokenHash` = ? AND `acceptedAt` IS NULL', 's', [hash('sha256', $tokOff)]) === 1);

head('E. The portal\'s own pages for the refusals');
$p = $http('GET', '/auth/invite?token=' . str_repeat('0', 64));
check('E1 an unusable link is drawn in the portal\'s page, with status 410', $p['status'] === 410 && str_contains($p['body'], 'portal-error-page') && str_contains($p['body'], 'This invitation link is invalid.'));
$signIn('other');
foreach (['/invites', '/invites/new'] as $path) {
    $p = $http('GET', $path);
    check("E2 a member opening {$path} gets the portal's Access denied page", $p['status'] === 403 && str_contains($p['body'], 'portal-error-page'));
}

head('F. Send again');
$signIn(null);
$oldToken = $seed('again@idv.invalid', 'user', $admin);
$againId  = one($db, "SELECT `invitationID` FROM `tblInvitation` WHERE `email` = 'again@idv.invalid'");
$oldHash  = hash('sha256', $oldToken);
$signIn('other');
$p = $http('POST', '/invites/resend', ['csrf_token' => $tokenOn($http('GET', '/account/my-data')['body']), 'invitationID' => (string) $againId]);
check('F1 a member cannot send an invitation again', $p['status'] === 403
    && one($db, 'SELECT COUNT(*) FROM `tblInvitation` WHERE `tokenHash` = ?', 's', [$oldHash]) === 1, (string) $p['status']);
$signIn('admin');
$p = $http('POST', '/invites/resend', ['csrf_token' => 'stale', 'invitationID' => (string) $againId]);
check('F2 without a valid form token nothing changes', one($db, 'SELECT COUNT(*) FROM `tblInvitation` WHERE `tokenHash` = ?', 's', [$oldHash]) === 1);
$http('GET', '/invites/resend');
check('F3 opening the address (GET) changes nothing', one($db, 'SELECT COUNT(*) FROM `tblInvitation` WHERE `tokenHash` = ?', 's', [$oldHash]) === 1);
$list = $http('GET', '/invites')['body'];
check('F4 the list offers "Send again" on a waiting invitation', str_contains($list, 'invites/resend') && str_contains($list, 'Send again'));
$p = $http('POST', '/invites/resend', ['csrf_token' => $tokenOn($list), 'invitationID' => (string) $againId]);
$page = html_entity_decode($http('GET', '/invites')['body'], ENT_QUOTES, 'UTF-8');
$found = preg_match('#/auth/invite\?token=([a-f0-9]{64})#', $page, $m) === 1;
$newToken = $found ? $m[1] : '';
check('F5 with no way to send e-mail, the new link is shown once, as for a new invitation', $found && $newToken !== $oldToken
    && str_contains($page, 'data-invite-links-once') && str_contains($http('GET', '/invites')['body'], $newToken) === false);
check('F6 it is the same invitation with a new link, not a second one', one($db, "SELECT COUNT(*) FROM `tblInvitation` WHERE `email` = 'again@idv.invalid'") === 1
    && one($db, 'SELECT `invitationID` FROM `tblInvitation` WHERE `tokenHash` = ?', 's', [hash('sha256', $newToken)]) === $againId);
$signIn(null);
$p = $http('GET', '/auth/invite?token=' . $oldToken);
check('F7 the old link no longer works', $p['status'] === 410, (string) $p['status']);
$p = $http('GET', '/auth/invite?token=' . $newToken);
check('F8 the new link does', $p['status'] === 200, (string) $p['status']);
run($db, 'UPDATE `tblInvitation` SET `acceptedAt` = NOW() WHERE `invitationID` = ?', 'i', [$againId]);
$signIn('admin');
$http('POST', '/invites/resend', ['csrf_token' => $tokenOn($http('GET', '/invites/new')['body']), 'invitationID' => (string) $againId]);
check('F9 an invitation that has been accepted is not sent again', one($db, 'SELECT COUNT(*) FROM `tblInvitation` WHERE `tokenHash` = ?', 's', [hash('sha256', $newToken)]) === 1
    && preg_match('#/auth/invite\?token=[a-f0-9]{64}#', $http('GET', '/invites')['body']) !== 1);

head('H. The username box left empty (#1238)');
$accept = static function (string $email, string $typed) use ($http, $tokenOn, $seed, $admin, $password, $jar): array {
    @unlink($jar);
    $t = $seed($email, 'user', $admin);
    $g = $http('GET', '/auth/invite?token=' . $t);

    return $http('POST', '/auth/invite?token=' . $t, ['csrf_token' => $tokenOn($g['body']), 'token' => $t,
        'fullName' => 'No Name Chosen', 'username' => $typed, 'password' => $password, 'passwordConfirm' => $password]);
};
$nameOf = static function (string $email) use ($db): string {
    $r = rows($db, 'SELECT la.`username` AS `n` FROM `tblLocalAccounts` la JOIN `tblUsers` u ON u.`userID` = la.`userID` WHERE u.`emailAddress` = ?', 's', [$email]);

    return $r === [] ? '' : (string) $r[0]['n'];
};
@unlink($jar);
$t = $seed('labels@idv.invalid', 'user', $admin);
$g = $http('GET', '/auth/invite?token=' . $t)['body'];
check('H1 the username box is not required and says it is optional', preg_match('#<input[^>]*name="username"[^>]*>#s', $g, $box) === 1
    && preg_match('#\srequired#', $box[0]) !== 1 && str_contains($g, 'Username (optional)'));
$joined = true;
foreach (['invite-email', 'invite-name', 'invite-username', 'invite-password', 'invite-password-again'] as $boxId) {
    $joined = $joined && str_contains($g, 'for="' . $boxId . '"') && str_contains($g, 'id="' . $boxId . '"');
}
check('H2 every box has a label joined to it', $joined);
$orgName = (string) (rows($db, 'SELECT `siteName` FROM `tblSites` WHERE `siteID` = ?', 'i', [$site])[0]['siteName'] ?? '');
check('H3 the page names the inviting organisation and loads the portal stylesheet', $orgName !== ''
    && str_contains($g, 'data-invite-organisation>' . htmlspecialchars($orgName, ENT_QUOTES, 'UTF-8') . '</p>') && str_contains($g, 'portal.css'));

$uniq = 'h' . bin2hex(random_bytes(4));
$r = $accept($uniq . '.Smith@idv.invalid', '');
check('H4 an empty username makes the account, named from the e-mail address', in_array($r['status'], [302, 303], true) && $nameOf($uniq . '.Smith@idv.invalid') === $uniq . '.smith', $r['status'] . ' ' . $nameOf($uniq . '.Smith@idv.invalid'));
@unlink($jar);
$csrf = $tokenOn($http('GET', '/login')['body']);
$in = $http('POST', '/login', ['csrf_token' => $csrf, 'username' => $uniq . '.Smith@idv.invalid', 'password' => $password]);
check('H5 and it signs in with the e-mail address', in_array($in['status'], [302, 303], true) && $http('GET', '/account/my-data')['status'] === 200, (string) $in['status']);

$holder = $make('holder', 0);
run($db, 'UPDATE `tblLocalAccounts` SET `username` = ? WHERE `userID` = ?', 'si', [strtoupper($uniq) . 'clash', $holder]);
$before = rows($db, 'SELECT * FROM `tblLocalAccounts` WHERE `userID` = ?', 'i', [$holder]);
$r = $accept($uniq . 'clash@idv.invalid', '');
check('H6 a name that is somebody else\'s already (in other capitals) is not reused: a number is added', in_array($r['status'], [302, 303], true) && $nameOf($uniq . 'clash@idv.invalid') === $uniq . 'clash2', $nameOf($uniq . 'clash@idv.invalid'));
check('H7 and the other person\'s sign-in details are untouched', rows($db, 'SELECT * FROM `tblLocalAccounts` WHERE `userID` = ?', 'i', [$holder]) === $before);
$r = $accept('+++@idv.invalid', '');
check('H8 an address with no usable letters before the @ still gets a valid name', in_array($r['status'], [302, 303], true) && preg_match('/^member[0-9]*$/D', $nameOf('+++@idv.invalid')) === 1, $nameOf('+++@idv.invalid'));
$r = $accept($uniq . 'typed@idv.invalid', strtoupper($uniq) . 'clash');
check('H9 a TYPED name that is taken is still refused, and is not changed for them', $r['status'] === 200 && str_contains($r['body'], 'could not be created with these details')
    && one($db, 'SELECT COUNT(*) FROM `tblUsers` WHERE `emailAddress` = ?', 's', [$uniq . 'typed@idv.invalid']) === 0);
$r = $accept($uniq . 'addr@idv.invalid', 'holder@idv.invalid');
check('H10 an e-mail address typed as the username is still refused', $r['status'] === 200 && str_contains($r['body'], 'letters, numbers, dots, dashes and underscores')
    && one($db, 'SELECT COUNT(*) FROM `tblUsers` WHERE `emailAddress` = ?', 's', [$uniq . 'addr@idv.invalid']) === 0);
// A failed try is counted against this address; leave nothing behind for the next run.
run($db, "DELETE FROM `tblActivityLogs` WHERE `activityType` IN ('LoginFailed', 'LoginBlocked')");

echo "\n" . ($failed === 0 ? 'PASS' : 'FAIL') . " — {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
