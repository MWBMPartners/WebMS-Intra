<?php
// Path: tools/scheduled-jobs-page-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Admin, Scheduled jobs, and the set-up checklist that ticks itself ⏰🧪
 * -----------------------------------------------------------------------------
 * REAL MySQL and PHP's built-in web server, over HTTP:
 *
 *   A  the dashboard's checklist ticks each step from what is really true
 *   B  a member and an organisation's administrator get "page not found" from
 *      the page AND from its save handler, and nothing is stored
 *   C  making a token: shown once, stored encrypted, absent from every later
 *      page, the session and the logs, and it lets /cron/health run
 *   D  replacing a token that is set needs the tick, in the handler
 *   E  "make all missing", and every ready-to-paste line really is accepted by
 *      the job it names (which is what proves ?token= against ?key=)
 *   F  the scheduled-jobs step ticks only with tokens AND a recent mail run
 *   G  with no portal address set, the page says so
 *
 * WHAT IT CANNOT PROVE: that a hosting company's panel accepts the lines, or
 * how the pages look on a phone.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… [SELFTEST_DB_PASS=…] \
 *         [SELFTEST_WEB_PORT=9178] php tools/scheduled-jobs-page-selftest.php
 *         The database must be a fresh one holding web/_sql/full_schema.sql.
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
$child = sys_get_temp_dir() . $sep . 'sj-page-' . bin2hex(random_bytes(6));
$state['child'] = $child;
register_shutdown_function(static function () use (&$state): void {
    if (is_resource($state['proc']) === true) {
        proc_terminate($state['proc']);
        proc_close($state['proc']);
    }
    if ($state['child'] !== null && is_file($state['child'] . DIRECTORY_SEPARATOR . 'sj-page.marker') === true) {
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
file_put_contents($child . $sep . 'sj-page.marker', 'made by tools/scheduled-jobs-page-selftest.php');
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
// Written by tools/scheduled-jobs-page-selftest.php for ONE run. Test only.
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

$port = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9178;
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
        'head'     => substr((string) $raw, 0, $headSize),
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


if (one($db, 'SELECT COUNT(*) FROM `tblUsers`') !== 0) {
    refuse('this test counts the accounts, so it needs a fresh database with none in it');
}
$setting = static function (string $key, string $value) use ($db): void {
    run($db, 'DELETE FROM `tblSettings` WHERE `siteID` IS NULL AND `settingKey` = ?', 's', [$key]);
    run($db, "INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (NULL, ?, ?, '', 0)", 'ss', [$key, $value]);
};
$setting('site.url', 'http://127.0.0.1:' . $port);
$setting('portal.first_run.dismissed', '0');
// The two-step rule for administrators is another test's subject.
$setting('auth.2fa.requireForAdmins', '0');

$password = 'Sj' . bin2hex(random_bytes(8)) . '!9x';
$make = static function (string $name, int $root, int $siteAdmin) use ($db, $site, $password): int {
    run($db, 'INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`, `createdAt`) VALUES (?, ?, 1, ?, ?, NOW())', 'ssii', ['Selftest ' . $name, $name . '@sjp.invalid', $root, $root]);
    $id = (int) $db->insert_id;
    run($db, 'INSERT INTO `tblUserSites` (`siteID`, `userID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, ?, 0)', 'iii', [$site, $id, $siteAdmin]);
    run($db, 'INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', 'iss', [$id, 'sjp-' . $name, password_hash($password, PASSWORD_DEFAULT)]);

    return $id;
};
$signIn = static function (?string $who) use ($http, $tokenOn, $jar, $password): void {
    @unlink($jar);
    if ($who === null) {
        return;
    }
    $token = $tokenOn($http('GET', '/login')['body']);
    $in = $http('POST', '/login', ['csrf_token' => $token, 'username' => 'sjp-' . $who, 'password' => $password]);
    if ($in['status'] !== 302 && $in['status'] !== 303) {
        refuse("signing in as {$who} did not answer a redirect (HTTP {$in['status']})");
    }
};
$dashboard = static function () use ($http): string {
    $page = $http('GET', '/dashboard');

    return html_entity_decode($page['body'], ENT_QUOTES, 'UTF-8');
};
$struck = static function (string $body, string $label): bool {
    return str_contains($body, '<s class="text-muted">' . $label . '</s>');
};
$open = static function (string $body, string $label): bool {
    return preg_match('#<a href="[^"]*">' . preg_quote($label, '#') . '</a>#', $body) === 1;
};
$press = static function (array $fields) use ($http, $tokenOn): array {
    $page = $http('GET', '/admin/scheduled-jobs');

    return $http('POST', '/admin/scheduled-jobs/save', ['csrf_token' => $tokenOn($page['body'])] + $fields);
};
$shown = static function (string $body): array {
    preg_match_all('/data-token-for="([^"]+)" value="([0-9a-f]+)"/', $body, $m);

    return $m[1] === [] ? [] : array_combine($m[1], $m[2]);
};
$lines = static function (string $body): array {
    if (preg_match('#data-scheduler-lines>(.*?)</textarea>#s', $body, $m) !== 1) {
        return [];
    }

    return explode("\n", html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
};
$stored = static function (string $key) use ($db): string {
    $r = rows($db, 'SELECT `settingValue` FROM `tblSettings` WHERE `siteID` IS NULL AND `settingKey` = ?', 's', [$key]);

    return $r === [] ? '' : (string) $r[0]['settingValue'];
};
$health = static function (string $token) use ($http): array {
    return $http('GET', '/cron/health?token=' . rawurlencode($token));
};

head('A. The set-up checklist ticks itself');
$make('root', 1, 1);
run($db, "UPDATE `tblSites` SET `siteName` = 'Portal' WHERE `siteID` = ?", 'i', [$site]);
$signIn('root');
$dash = $dashboard();
check('A1 the checklist is shown', str_contains($dash, 'portal-first-run'));
check('A2 "Name your organisation" is to do while the organisation is called Portal', $open($dash, 'Name your organisation'));
check('A3 and links to Admin, Organisations', str_contains($dash, '<a href="/admin/sites">Name your organisation</a>'));
check('A4 "Set up the scheduled jobs" is to do, and links to the new page', str_contains($dash, '<a href="/admin/scheduled-jobs">Set up the scheduled jobs</a>'));
check('A5 "Run a test backup" is to do with no backups', $open($dash, 'Run a test backup'));
check('A6 "Invite your first people" is to do, and links to the invitation form', str_contains($dash, '<a href="/invites/new">Invite your first people</a>'));
check('A7 no step offers a Mark done button', str_contains($dash, 'Mark done') === false && str_contains($dash, 'name="step"') === false);

run($db, "UPDATE `tblSites` SET `siteName` = 'Grace Church' WHERE `siteID` = ?", 'i', [$site]);
$dash = $dashboard();
check('A8 naming the organisation ticks that step', $struck($dash, 'Name your organisation'));
check('A9 the checklist does not greet a second time: its heading is Get your portal ready', str_contains($dash, '</i> Get your portal ready</h2>') && str_contains($dash, 'Welcome to Grace Church</h2>') === false);

$backups = $child . $sep . 'web' . $sep . '_backups';
@mkdir($backups . $sep . '2026-01-01_unfinished', 0700, true);
check('A10 a folder with no manifest is not a backup, so the step stays to do', $open($dashboard(), 'Run a test backup'));
@mkdir($backups . $sep . '2026-01-02_finished', 0700, true);
file_put_contents($backups . $sep . '2026-01-02_finished' . $sep . '_manifest.json', json_encode(['created_at' => '2026-01-02T03:00:00+00:00', 'tables' => []]));
check('A11 a finished backup in the Backups page\'s list ticks it', $struck($dashboard(), 'Run a test backup'));

run($db, "INSERT INTO `tblInvitation` (`siteID`, `email`, `tokenHash`, `expiresAt`, `createdByID`) VALUES (?, 'x@sjp.invalid', REPEAT('a', 64), NOW() + INTERVAL 1 DAY, (SELECT MIN(`userID`) FROM `tblUsers`))", 'i', [$site]);
check('A12 an invitation ticks "Invite your first people"', $struck($dashboard(), 'Invite your first people'));
run($db, 'DELETE FROM `tblInvitation`');
check('A13 with no invitation and one account it is to do again', $open($dashboard(), 'Invite your first people'));
$make('member', 0, 0);
check('A14 a second active account ticks it too', $struck($dashboard(), 'Invite your first people'));

$label = 'Name who is responsible for personal data';
check('A15 the data controller step is to do while neither setting is filled, and links to the form for it', str_contains($dashboard(), '<a href="/admin/settings/privacy-contact">' . $label . '</a>'));
$setting('privacy.controllerName', 'Grace Church Trust');
check('A16 the name alone does not tick it', $open($dashboard(), $label));
$setting('privacy.controllerName', '');
$setting('privacy.contactEmail', 'data@sjp.invalid');
check('A17 nor the address alone', $open($dashboard(), $label));
$setting('privacy.controllerName', 'Grace Church Trust');
check('A18 both together tick it', $struck($dashboard(), $label));

head('B. Only a global administrator');
$make('orgadmin', 0, 1);
foreach (['member' => 'a member', 'orgadmin' => 'an organisation\'s administrator'] as $who => $words) {
    $signIn($who);
    $missingPage = $http('GET', '/admin/no-such-address-at-all');
    $page = $http('GET', '/admin/scheduled-jobs');
    check("B {$words} gets 404 from the page", $page['status'] === 404 && $missingPage['status'] === 404, 'HTTP ' . $page['status']);
    check("B {$words} sees the ordinary not-found page and nothing of the jobs", str_contains($page['body'], 'portal-error-code') && str_contains($page['body'], 'cron/mail-queue') === false);
    $token = $tokenOn($http('GET', '/dashboard')['body']);
    $post = $http('POST', '/admin/scheduled-jobs/save', ['csrf_token' => $token, 'action' => 'missing']);
    check("B {$words} gets 404 from the save handler, with a good form token", $post['status'] === 404 && $token !== '', 'HTTP ' . $post['status']);
    check("B {$words} made no token", $stored('maintenance.cronToken') === '' && $stored('push.cron_token') === '');
}
$signIn(null);
$anon = $http('GET', '/admin/scheduled-jobs');
check('B somebody signed out is sent to sign in', $anon['status'] === 302 && str_contains($anon['location'], 'login'));

head('C. Making one token');
$signIn('root');
$page = $http('GET', '/admin/scheduled-jobs');
check('C1 the page lists every job, once', $page['status'] === 200 && substr_count($page['body'], 'data-job="cron/') === 16);
check('C2 the list of how each job is called covers exactly the jobs', array_keys(\Portal\Core\ScheduledJobs::CALLING) === array_keys(\Portal\Core\ScheduledJobs::JOBS));
check('C3 with nothing made, every job says so', substr_count($page['body'], 'No token yet') === 16);
check('C4 no table element', stripos($page['body'], '<table') === false);
check('C5 the admin home page has a card for it', str_contains($http('GET', '/admin')['body'], 'data-admin-setup-tile="scheduled-jobs"'));
check('C6 /cron/health refuses before a token exists', $health('anything')['status'] === 403);

$answer = $press(['action' => 'one', 'token' => 'maintenance.cronToken']);
$made = $shown($answer['body']);
$first = $made['maintenance.cronToken'] ?? '';
check('C7 the press is answered with the new token, 48 letters and digits', $answer['status'] === 200 && preg_match('/^[0-9a-f]{48}$/', $first) === 1, 'HTTP ' . $answer['status']);
check('C8 only the token asked for was made', array_keys($made) === ['maintenance.cronToken'] && $stored('push.cron_token') === '');
check('C9 the answer says to copy it now, in a select-all box', str_contains($answer['body'], 'Copy these now') && str_contains($answer['body'], 'data-portal-select-on-click'));
check('C10 nobody may keep a copy of the answer', preg_match('/^Cache-Control:.*no-store/mi', $answer['head']) === 1);
$got = $lines($answer['body']);
check('C11 one ready-to-paste line for each of the five jobs sharing it', count($got) === 5);
check('C12 the mail queue line is exactly right', in_array('*/5 * * * * curl -fsS "http://127.0.0.1:' . $port . '/cron/mail-queue?token=' . $first . '" > /dev/null', $got, true), implode(' | ', $got));
check('C13 it is stored encrypted and marked secret', $stored('maintenance.cronToken') !== '' && str_contains($stored('maintenance.cronToken'), $first) === false
    && one($db, "SELECT `isSensitive` FROM `tblSettings` WHERE `siteID` IS NULL AND `settingKey` = 'maintenance.cronToken'") === 1);
check('C14 there is still one row for the setting', one($db, "SELECT COUNT(*) FROM `tblSettings` WHERE `settingKey` = 'maintenance.cronToken'") === 1);
$sessions = '';
foreach (glob($child . $sep . 'sessions' . $sep . '*') ?: [] as $file) {
    $sessions .= (string) file_get_contents($file);
}
check('C15 it is not in any session', $sessions !== '' && str_contains($sessions, $first) === false);
$later = $http('GET', '/admin/scheduled-jobs');
check('C16 it is absent from a later load of the page', $later['status'] === 200 && str_contains($later['body'], $first) === false);
check('C17 which now says the token is set, for its five jobs', substr_count($later['body'], 'Token set') === 5);
check('C18 opening the save address again shows nothing', ($again = $http('GET', '/admin/scheduled-jobs/save'))['status'] === 302 && str_contains($again['body'], $first) === false);
check('C19 it is absent from the Settings page', str_contains($http('GET', '/settings?topic=advanced')['body'], $first) === false);
$log = json_encode(rows($db, 'SELECT * FROM `tblActivityLogs`'), JSON_INVALID_UTF8_SUBSTITUTE);
check('C20 the activity record names the setting', str_contains((string) $log, 'Made a scheduled job token for: maintenance.cronToken'));
check('C21 and holds no token', str_contains((string) $log, $first) === false);
check('C22 nor does the error log', str_contains((string) json_encode(rows($db, 'SELECT * FROM `tblErrors`'), JSON_INVALID_UTF8_SUBSTITUTE), $first) === false);
$run = $health($first);
check('C23 the made token lets /cron/health run', $run['status'] !== 403 && str_contains($run['body'], '"overall"'), 'HTTP ' . $run['status'] . ' ' . substr($run['body'], 0, 200));
check('C24 and its run is recorded', one($db, "SELECT COUNT(*) FROM `tblScheduledJobRun` WHERE `jobKey` = 'cron/health'") === 1);

head('D. Replacing needs the tick');
$before = $stored('maintenance.cronToken');
$no = $press(['action' => 'one', 'token' => 'maintenance.cronToken']);
check('D1 without the tick the handler refuses', $no['status'] === 302 && $shown($no['body']) === []);
check('D2 and says why', str_contains($http('GET', '/admin/scheduled-jobs')['body'], 'I will update my scheduler&quot; first. Nothing was changed.'));
check('D3 and the stored token is untouched', $stored('maintenance.cronToken') === $before && $health($first)['status'] !== 403);
$all = $press(['action' => 'missing', 'confirmReplace' => '1']);
$others = $shown($all['body']);
check('D4 "make all missing" never replaces a set token, even with the tick posted', $all['status'] === 200 && array_key_exists('maintenance.cronToken', $others) === false && $stored('maintenance.cronToken') === $before);
check('D5 an unknown setting name is refused', $press(['action' => 'one', 'token' => 'site.url', 'confirmReplace' => '1'])['status'] === 302 && $stored('site.url') === 'http://127.0.0.1:' . $port);
$bad = $http('POST', '/admin/scheduled-jobs/save', ['csrf_token' => 'wrong', 'action' => 'one', 'token' => 'maintenance.cronToken', 'confirmReplace' => '1']);
check('D6 a wrong form token is refused', $bad['status'] === 302 && $stored('maintenance.cronToken') === $before);
$yes = $press(['action' => 'one', 'token' => 'maintenance.cronToken', 'confirmReplace' => '1']);
$second = $shown($yes['body'])['maintenance.cronToken'] ?? '';
check('D7 with the tick a new token is made and shown', $yes['status'] === 200 && $second !== '' && $second !== $first);
check('D8 the old token stops working', $health($first)['status'] === 403);
check('D9 the new one works', $health($second)['status'] !== 403);
$log = (string) json_encode(rows($db, 'SELECT * FROM `tblActivityLogs`'), JSON_INVALID_UTF8_SUBSTITUTE);
check('D10 the replacement is recorded, without either token', str_contains($log, 'Replaced the scheduled job token for: maintenance.cronToken') && str_contains($log, $second) === false);

head('E. Every line is accepted by the job it names');
check('E1 "make all missing" made the other eleven', count($others) === 11);
$allLines = array_merge($lines($yes['body']), $lines($all['body']));
check('E2 sixteen lines, one per job', count($allLines) === 16);
run($db, 'DELETE FROM `tblScheduledJobRun`');
check('F0 tokens set but the mail queue never run: the step is still to do', $open($dashboard(), 'Set up the scheduled jobs'));
foreach ($allLines as $line) {
    if (preg_match('#^(\S+ \S+ \S+ \S+ \S+) curl -fsS "http://127\.0\.0\.1:\d+(/cron/([a-z-]+)\?[^"]+)" > /dev/null$#', $line, $m) !== 1) {
        check('E a line has the expected shape', false, $line);
        continue;
    }
    $res = $http('GET', $m[2]);
    check("E cron/{$m[3]} accepts its line ({$m[1]})", $res['status'] !== 403 && $res['status'] !== 0 && $res['status'] !== 302 && $res['status'] !== 404, 'HTTP ' . $res['status']);
}
$recorded = array_column(rows($db, 'SELECT `jobKey` FROM `tblScheduledJobRun`'), 'jobKey');
sort($recorded);
$expected = array_keys(\Portal\Core\ScheduledJobs::JOBS);
sort($expected);
check('E3 all sixteen recorded that they began, so each token was really accepted', $recorded === $expected, implode(', ', array_diff($expected, $recorded)));

head('F. The scheduled-jobs step');
run($db, "UPDATE `tblScheduledJobRun` SET `startedAtUtc` = UTC_TIMESTAMP(), `finishedAtUtc` = UTC_TIMESTAMP(), `lastOutcome` = 'ok' WHERE `jobKey` = 'cron/mail-queue'");
check('F1 tokens set and the mail queue ran just now: ticked', $struck($dashboard(), 'Set up the scheduled jobs'));
$page = $http('GET', '/admin/scheduled-jobs');
check('F2 the page shows the last run', str_contains($page['body'], 'Ran less than a minute ago.'));
run($db, "UPDATE `tblScheduledJobRun` SET `startedAtUtc` = UTC_TIMESTAMP() - INTERVAL 2 HOUR, `finishedAtUtc` = UTC_TIMESTAMP() - INTERVAL 2 HOUR WHERE `jobKey` = 'cron/mail-queue'");
check('F3 the mail queue quiet for longer than its allowance: to do again', $open($dashboard(), 'Set up the scheduled jobs'));
check('F4 and the page says it is overdue', str_contains($http('GET', '/admin/scheduled-jobs')['body'], 'Last finished 2 hours ago, which is longer than it should be.'));
run($db, "UPDATE `tblScheduledJobRun` SET `startedAtUtc` = UTC_TIMESTAMP(), `finishedAtUtc` = UTC_TIMESTAMP() WHERE `jobKey` = 'cron/mail-queue'");
run($db, "UPDATE `tblSettings` SET `settingValue` = '' WHERE `siteID` IS NULL AND `settingKey` = 'push.cron_token'");
check('F5 a needed token missing: to do, however recently the mail queue ran', $open($dashboard(), 'Set up the scheduled jobs'));
$signIn('orgadmin');
$dash = $dashboard();
check('F6 an organisation\'s administrator is shown the checklist without the step they cannot open', str_contains($dash, 'portal-first-run') && str_contains($dash, 'Set up the scheduled jobs') === false);

head('G. No portal address');
$signIn('root');
run($db, "UPDATE `tblSettings` SET `settingValue` = '' WHERE `siteID` IS NULL AND `settingKey` = 'site.url'");
$page = $http('GET', '/admin/scheduled-jobs');
check('G1 the page says the address is not set and links to where it is set', str_contains($page['body'], 'own web address is not set') && str_contains($page['body'], 'href="/admin/settings/organisation">Set the address first</a>'));
$answer = $press(['action' => 'one', 'token' => 'push.cron_token']);
$push = $shown($answer['body'])['push.cron_token'] ?? '';
check('G2 the lines say where the address has to be typed, and invent none', $lines($answer['body']) === ['*/5 * * * * curl -fsS "https://YOUR-PORTAL-ADDRESS/cron/push-golive?key=' . $push . '" > /dev/null'] && $push !== '');

echo "\n" . ($failed === 0 ? "PASS — {$passed} passed, 0 failed\n" : "FAIL — {$passed} passed, {$failed} failed\n");
exit($failed === 0 ? 0 : 1);
