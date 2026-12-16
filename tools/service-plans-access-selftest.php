<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/service-plans-access-selftest.php
 *
 * Who may change a service plan (the run sheet for a service).
 *
 * WHY: new, save, item-save and share under web/_apps/service-plans/ checked
 * only that somebody was signed in, so any member could rewrite or empty any
 * plan and, with public sharing on, put it on the public web with presenters'
 * names on it. They now ask Capabilities::SERVICE_PLANS_EDIT (an administrator,
 * or the role it is pointed at; shipping `service_plan_editor`). This posts to
 * EVERY address that changes a service plan or its sections, over HTTP with a
 * valid form token, as a plain member and as a member who coordinates a
 * worship presentation's event, and reads the rows back. It then does the same
 * things as a holder of the role and as an administrator, which proves the
 * refusals could fail. The worship presentation handlers (their own, older
 * rule) are posted to as a plain member too.
 *
 * WHAT IT CANNOT DO: one worker and one organisation. It does not test two
 * requests at once, and a NEW handler added later is not found by it.
 *
 * Usage: SELFTEST_DB_NAME=selftest_serviceplans SELFTEST_DB_PASS=... SELFTEST_DB_PORT=... \
 *        php tools/service-plans-access-selftest.php
 * Optional SELFTEST_WEB_PORT (default 9173). The database must already hold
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
$child = sys_get_temp_dir() . $sep . 'service-plans-access-' . bin2hex(random_bytes(6));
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
    "<?php\n// Written by tools/service-plans-access-selftest.php for ONE run.\nreturn "
    . var_export(['db_host' => $dbHost, 'db_user' => $dbUser, 'db_pass' => $dbPass, 'db_name' => $dbName, 'db_port' => $dbPort], true)
    . ";\n"
);
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The router imitates web/public_html/.htaccess, as the other page tests do.
$router = <<<'ROUTER'
<?php
// Written by tools/service-plans-access-selftest.php for ONE run. Test only.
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

$port     = getenv('SELFTEST_WEB_PORT') !== false ? (int) getenv('SELFTEST_WEB_PORT') : 9173;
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
// An administrator; a plain member; a member holding the Service Plan Editor
// role; and a member who COORDINATES an event a worship presentation is bound
// to (they may edit that presentation, and must not thereby change a run sheet).
$siteId = (int) ($db->query('SELECT MIN(siteID) AS s FROM tblSites')->fetch_assoc()['s'] ?? 0);
if ($siteId <= 0) {
    refuse('the database has no organisation');
}
$tag = 'sp' . bin2hex(random_bytes(4));
$password = 'Sp' . bin2hex(random_bytes(8)) . '!9x';
$hash = password_hash($password, PASSWORD_DEFAULT);

$makePerson = static function (string $label, bool $admin) use ($db, $siteId, $tag, $hash): array {
    $email = $tag . $label . '@selftest.invalid';
    $name  = 'Plans Test ' . $label;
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
    return ['id' => $userId, 'signIn' => $signIn, 'jar' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sp-' . $tag . $label . '.txt'];
};
$admin  = $makePerson('admin', true);
$member = $makePerson('member', false);
$editor = $makePerson('editor', false);
$lead   = $makePerson('lead', false);
$roleId = (int) ($db->query("SELECT roleID FROM tblRoles WHERE siteID = {$siteId} AND roleKey = 'service_plan_editor' LIMIT 1")->fetch_assoc()['roleID'] ?? 0);
if ($roleId <= 0) {
    refuse('this organisation has no service_plan_editor role (is migration 315 in full_schema.sql?)');
}
$db->query("INSERT INTO tblUserRoles (userID, roleID, siteID) VALUES ({$editor['id']}, {$roleId}, {$siteId})");

$db->query("INSERT INTO tblEvents (siteID, eventName, eventSlug, startDateTime, timezone) VALUES ({$siteId}, 'Event {$tag}', 'event-{$tag}', NOW() + INTERVAL 7 DAY, 'Europe/London')");
$eventId = (int) $db->insert_id;
$db->query("INSERT INTO tblEventCoordinators (eventID, userID) VALUES ({$eventId}, {$lead['id']})");

$db->query("INSERT INTO tblServicePlan (siteID, title, serviceDate, preparedByID) VALUES ({$siteId}, 'Plan {$tag}', '2030-06-01', {$admin['id']})");
$planId = (int) $db->insert_id;
$db->query("INSERT INTO tblServicePlanItem (planID, sectionType, position, title, notes) VALUES ({$planId}, 'song', 1, 'First {$tag}', 'private-note-{$tag}'), ({$planId}, 'prayer', 2, 'Second {$tag}', NULL)");
$itemId = (int) $db->query("SELECT MIN(itemID) AS i FROM tblServicePlanItem WHERE planID = {$planId}")->fetch_assoc()['i'];
$db->query("INSERT INTO tblServicePlans (siteID, eventID, name, createdByID) VALUES ({$siteId}, {$eventId}, 'Slides {$tag}', {$admin['id']})");
$slidesId = (int) $db->insert_id;
$db->query("INSERT INTO tblServicePlanItems (planID, sortOrder, itemType, slideTitle, slideBody) VALUES ({$slidesId}, 1, 'text', 'One', 'a'), ({$slidesId}, 2, 'text', 'Two', 'b')");
$slideIds = [];
foreach ($db->query("SELECT itemID FROM tblServicePlanItems WHERE planID = {$slidesId} ORDER BY sortOrder")->fetch_all(MYSQLI_ASSOC) as $row) {
    $slideIds[] = (string) $row['itemID'];
}
$db->query("INSERT INTO tblServicePlans (siteID, eventID, name, createdByID) VALUES ({$siteId}, NULL, 'Template {$tag}', {$admin['id']})");
$templateId = (int) $db->insert_id;

// Public sharing is switched on for the whole run, so a refused "enable" is
// refused by the gate and not by the switch. Put back at the end.
$shareKey = 'service_plans.public_share.enabled';
$shareWas = $db->query("SELECT settingValue FROM tblSettings WHERE settingKey = '{$shareKey}' AND siteID IS NULL")->fetch_assoc()['settingValue'] ?? null;
if ($shareWas === null) {
    $db->query("INSERT INTO tblSettings (siteID, settingKey, settingValue) VALUES (NULL, '{$shareKey}', 'true')");
} else {
    $db->query("UPDATE tblSettings SET settingValue = 'true' WHERE settingKey = '{$shareKey}' AND siteID IS NULL");
}

// The app ships switched OFF, and the router refuses every address of an app
// that is off. Without this every refusal below would pass for that reason
// and prove nothing about the gate. Put back at the end.
$appKey = 'service_plans.enabled';
$appWas = (string) ($db->query("SELECT settingValue FROM tblSettings WHERE settingKey = '{$appKey}' AND siteID IS NULL")->fetch_assoc()['settingValue'] ?? '0');
$db->query("UPDATE tblSettings SET settingValue = '1' WHERE settingKey = '{$appKey}' AND siteID IS NULL");

$people = [$admin, $member, $editor, $lead];
register_shutdown_function(static function () use ($db, $people, $siteId, $tag, $eventId, $shareKey, $shareWas, $appKey, $appWas): void {
    $safeApp = $db->real_escape_string($appWas);
    $db->query("UPDATE tblSettings SET settingValue = '{$safeApp}' WHERE settingKey = '{$appKey}' AND siteID IS NULL");
    foreach ($people as $p) {
        @unlink($p['jar']);
    }
    $db->query("DELETE FROM tblServicePlans WHERE siteID = {$siteId} AND name LIKE '%{$tag}%'");
    $db->query("DELETE FROM tblServicePlan WHERE siteID = {$siteId} AND title LIKE '%{$tag}%'");
    $db->query("DELETE FROM tblSongs WHERE siteID = {$siteId} AND title LIKE '%{$tag}%'");
    $db->query("DELETE FROM tblEvents WHERE eventID = {$eventId}");
    if ($shareWas === null) {
        $db->query("DELETE FROM tblSettings WHERE settingKey = '{$shareKey}' AND siteID IS NULL");
    } else {
        $safe = $db->real_escape_string((string) $shareWas);
        $db->query("UPDATE tblSettings SET settingValue = '{$safe}' WHERE settingKey = '{$shareKey}' AND siteID IS NULL");
    }
    foreach ($people as $p) {
        $db->query("DELETE FROM tblActivityLogs WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUserRoles WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblLocalAccounts WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUserSites WHERE userID = {$p['id']}");
        $db->query("DELETE FROM tblUsers WHERE userID = {$p['id']}");
    }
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
$freshToken = static function () use ($http, $tokenOn): string {
    $t = $tokenOn($http('GET', '/')['body']);
    if ($t === '') {
        refuse('no form token on the dashboard');
    }
    return $t;
};
$post = static function (string $path, array $fields) use ($http, $freshToken): array {
    return $http('POST', $path, ['csrf_token' => $freshToken()] + $fields);
};

/** Everything a service-plan write could change, in one string. */
$snapshot = static function () use ($db, $siteId, $tag, $planId): string {
    $out = [
        $db->query("SELECT * FROM tblServicePlan WHERE siteID = {$siteId} ORDER BY planID")->fetch_all(MYSQLI_ASSOC),
        $db->query("SELECT * FROM tblServicePlanItem ORDER BY itemID")->fetch_all(MYSQLI_ASSOC),
        $db->query("SELECT * FROM tblServicePlanMessages ORDER BY messageID")->fetch_all(MYSQLI_ASSOC),
        $db->query("SELECT COUNT(*) AS n FROM tblSongs WHERE siteID = {$siteId}")->fetch_all(MYSQLI_ASSOC),
    ];
    return (string) json_encode($out);
};
$plan = static function (string $column) use ($db, $planId) {
    return $db->query("SELECT `{$column}` AS v FROM tblServicePlan WHERE planID = {$planId}")->fetch_assoc()['v'];
};

$p = (string) $planId;
$i = (string) $itemId;
// Every address that changes a service plan or one of its sections.
$writes = [
    'new (create a plan)'           => ['/service-plans/new',       ['title' => 'Planted ' . $tag, 'serviceDate' => '2030-07-01', 'template' => 'sabbath-service']],
    'save (rename + publish)'       => ['/service-plans/save',      ['planID' => $p, 'title' => 'HIJACKED ' . $tag, 'serviceDate' => '2030-06-01', 'status' => 'published']],
    'save (archive)'                => ['/service-plans/save',      ['planID' => $p, 'title' => 'Plan ' . $tag, 'serviceDate' => '2030-06-01', 'status' => 'archived']],
    'item-save create'              => ['/service-plans/item-save', ['planID' => $p, 'action' => 'create', 'sectionType' => 'other', 'title' => 'Planted section']],
    'item-save create + new song'   => ['/service-plans/item-save', ['planID' => $p, 'action' => 'create', 'sectionType' => 'song', 'title' => 'x', 'pickTitle' => 'Planted song ' . $tag]],
    'item-save update'              => ['/service-plans/item-save', ['planID' => $p, 'action' => 'update', 'itemID' => $i, 'sectionType' => 'other', 'title' => 'Rewritten', 'presenterID' => (string) $admin['id']]],
    'item-save delete'              => ['/service-plans/item-save', ['planID' => $p, 'action' => 'delete', 'itemID' => $i]],
    'item-save move-down'           => ['/service-plans/item-save', ['planID' => $p, 'action' => 'move-down', 'itemID' => $i]],
    'item-save move-up'             => ['/service-plans/item-save', ['planID' => $p, 'action' => 'move-up', 'itemID' => (string) ($itemId + 1)]],
    'share enable'                  => ['/service-plans/share',     ['planID' => $p, 'action' => 'enable']],
    'share disable'                 => ['/service-plans/share',     ['planID' => $p, 'action' => 'disable']],
    'share rotate'                  => ['/service-plans/share',     ['planID' => $p, 'action' => 'rotate']],
    'live-toggle start'             => ['/service-plans/live-toggle',  ['planID' => $p, 'action' => 'start']],
    'live-toggle close'             => ['/service-plans/live-toggle',  ['planID' => $p, 'action' => 'close']],
    'live-message send'             => ['/service-plans/live-message', ['planID' => $p, 'action' => 'send', 'body' => 'planted']],
    'live-message clear'            => ['/service-plans/live-message', ['planID' => $p, 'action' => 'clear']],
    'worship/plan/link pair'        => ['/worship/plan/link',       ['action' => 'pair', 'worshipPlanID' => (string) $slidesId, 'runPlanID' => $p, 'from' => 'worship']],
];

echo "A. A plain member is refused at every address that changes a service plan, and nothing is written\n";
$signInAs($member);
foreach ($writes as $label => [$path, $fields]) {
    $before = $snapshot();
    $r = $post($path, $fields);
    check("A {$label}: refused with 403", $r['status'], 403);
    check("A {$label}: nothing changed", $snapshot(), $before);
}
$r = $http('GET', '/service-plans/new');
check('A GET /service-plans/new refused with 403', $r['status'], 403);
$r = $http('GET', '/service-plans/live?id=' . $p);
check('A GET /service-plans/live refused with 403', $r['status'], 403);
check('A the plan still has its title', $plan('title'), 'Plan ' . $tag);
check('A the plan is still a draft', $plan('status'), 'draft');
check('A the plan is still not shared', (int) $plan('isPublicShared'), 0);
check('A the plan still has its two sections', (int) $db->query("SELECT COUNT(*) AS n FROM tblServicePlanItem WHERE planID = {$planId}")->fetch_assoc()['n'], 2);

$view = $http('GET', '/service-plans/edit?id=' . $p);
check('A a member can read the plan', [$view['status'], str_contains($view['body'], 'First ' . $tag)], [200, true]);
check('A ...with no form that posts to a service-plan handler', preg_match('#action="[^"]*/service-plans/(save|item-save|share)"#', $view['body']), 0);
check('A ...and without the internal notes', str_contains($view['body'], 'private-note-' . $tag), false);
$list = $http('GET', '/service-plans');
check('A the list offers a member no "New service plan"', str_contains($list['body'], 'service-plans/new'), false);

echo "B. A member who coordinates the event of a worship presentation: still not a service-plan editor\n";
$signInAs($lead);
$pageB = $http('GET', '/worship/plan?id=' . $slidesId);
check('B they can open their presentation', $pageB['status'], 200);
check('B ...and are offered no control to link a run sheet', str_contains($pageB['body'], 'name="runPlanID"'), false);
foreach ($writes as $label => [$path, $fields]) {
    $before = $snapshot();
    $r = $post($path, $fields);
    check("B {$label}: refused with 403", $r['status'], 403);
    check("B {$label}: nothing changed", $snapshot(), $before);
}
check('B the run sheet was not given their event', $plan('eventID'), null);

echo "C. The worship presentation handlers keep their own rule for a plain member\n";
$signInAs($member);
$slides = static function () use ($db, $siteId): string {
    return (string) json_encode([
        $db->query("SELECT * FROM tblServicePlans WHERE siteID = {$siteId} ORDER BY planID")->fetch_all(MYSQLI_ASSOC),
        $db->query("SELECT * FROM tblServicePlanItems ORDER BY itemID")->fetch_all(MYSQLI_ASSOC),
        $db->query("SELECT * FROM tblServicePlanState ORDER BY planID")->fetch_all(MYSQLI_ASSOC),
    ]);
};
$sid = (string) $slidesId;
$worshipWrites = [
    'plan/save create template' => ['/worship/plan/save', ['action' => 'save-metadata', 'name' => 'Planted ' . $tag]],
    'plan/save create bound'    => ['/worship/plan/save', ['action' => 'save-metadata', 'name' => 'Planted ' . $tag, 'eventID' => (string) $eventId]],
    'plan/save rename'          => ['/worship/plan/save', ['action' => 'save-metadata', 'planID' => $sid, 'name' => 'Hijacked ' . $tag]],
    'plan/save template rename' => ['/worship/plan/save', ['action' => 'save-metadata', 'planID' => (string) $templateId, 'name' => 'Hijacked ' . $tag]],
    'plan/save add-text'        => ['/worship/plan/save', ['action' => 'add-text', 'planID' => $sid, 'slideBody' => 'planted']],
    'plan/save add-verse'       => ['/worship/plan/save', ['action' => 'add-verse', 'planID' => $sid, 'slideTitle' => 'John 1', 'slideBody' => 'planted']],
    'plan/save add-song'        => ['/worship/plan/save', ['action' => 'add-song', 'planID' => $sid, 'songID' => '1']],
    'plan/save remove-item'     => ['/worship/plan/save', ['action' => 'remove-item', 'planID' => $sid, 'itemID' => $slideIds[0]]],
    'plan/save move-down'       => ['/worship/plan/save', ['action' => 'move-down', 'planID' => $sid, 'itemID' => $slideIds[0]]],
    'plan/reorder'              => ['/worship/plan/reorder', ['planID' => $sid, 'items' => [$slideIds[1], $slideIds[0]]]],
    'plan/link unpair'          => ['/worship/plan/link', ['action' => 'unpair', 'worshipPlanID' => $sid]],
    'api/worship/advance'       => ['/api/worship/advance', ['planID' => $sid, 'action' => 'black']],
    'songs/save'                => ['/worship/songs/save', ['title' => 'Planted song ' . $tag]],
];
foreach ($worshipWrites as $label => [$path, $fields]) {
    $before = $slides();
    $beforePlans = $snapshot();
    $r = $post($path, $fields);
    check("C {$label}: refused with 403", $r['status'], 403);
    check("C {$label}: nothing changed", [$slides(), $snapshot()], [$before, $beforePlans]);
}
$before = $slides();
$r = $http('GET', '/worship/present?planID=' . $sid);
check('C GET /worship/present (mints a display link): refused with 403', $r['status'], 403);
check('C ...and no display link was minted', $slides(), $before);

echo "D. Somebody holding the Service Plan Editor role can do all of it (proves A could fail)\n";
$signInAs($editor);
check('D GET /service-plans/new answers 200', $http('GET', '/service-plans/new')['status'], 200);
check('D the list offers "New service plan"', str_contains($http('GET', '/service-plans')['body'], 'service-plans/new'), true);
$ed = $http('GET', '/service-plans/edit?id=' . $p);
check('D the edit page has the forms', preg_match('#action="[^"]*/service-plans/save"#', $ed['body']), 1);
$r = $post(...$writes['new (create a plan)']);
check('D can create a plan', (int) $db->query("SELECT COUNT(*) AS n FROM tblServicePlan WHERE siteID = {$siteId} AND title = 'Planted {$tag}'")->fetch_assoc()['n'], 1);
$post(...$writes['save (rename + publish)']);
check('D can rename and publish', [$plan('title'), $plan('status')], ['HIJACKED ' . $tag, 'published']);
$post(...$writes['item-save create']);
check('D can add a section', (int) $db->query("SELECT COUNT(*) AS n FROM tblServicePlanItem WHERE planID = {$planId}")->fetch_assoc()['n'], 3);
$post(...$writes['item-save update']);
check('D can change a section', $db->query("SELECT title FROM tblServicePlanItem WHERE itemID = {$itemId}")->fetch_assoc()['title'], 'Rewritten');
$post(...$writes['item-save move-down']);
check('D can move a section', (int) $db->query("SELECT position FROM tblServicePlanItem WHERE itemID = {$itemId}")->fetch_assoc()['position'], 2);
$post(...$writes['item-save delete']);
check('D can delete a section', (int) $db->query("SELECT COUNT(*) AS n FROM tblServicePlanItem WHERE itemID = {$itemId}")->fetch_assoc()['n'], 0);
$post(...$writes['share enable']);
check('D can share the plan', (int) $plan('isPublicShared'), 1);
$tokenWas = $plan('publicToken');
$post(...$writes['share rotate']);
check('D can rotate the link', $plan('publicToken') !== $tokenWas, true);
$post(...$writes['share disable']);
check('D can stop sharing', (int) $plan('isPublicShared'), 0);
$r = $post(...$writes['live-toggle start']);
check('D the live controls stay for administrators only', [$r['status'], $plan('startedAt')], [403, null]);

echo "E. An administrator can, with no role at all\n";
$signInAs($admin);
$post('/service-plans/save', ['planID' => $p, 'title' => 'Admin ' . $tag, 'serviceDate' => '2030-06-01', 'status' => 'draft']);
check('E can rename a plan', $plan('title'), 'Admin ' . $tag);
$post(...$writes['worship/plan/link pair']);
check('E can link a presentation to the plan (the link the gate in A and B guards)', (int) $plan('eventID'), $eventId);
$post(...$writes['live-toggle start']);
check('E can start the live view', $plan('startedAt') !== null, true);

echo "F. Internal notes and operator messages are not for a plain member\n";
$db->query("INSERT INTO tblServicePlanItem (planID, sectionType, position, title, presenterID, notes) VALUES ({$planId}, 'sermon', 9, 'Talk {$tag}', {$lead['id']}, 'leader-only-{$tag}')");
$db->query("INSERT INTO tblServicePlanMessages (planID, siteID, body) VALUES ({$planId}, {$siteId}, 'operator-cue-{$tag}')");
$db->query("UPDATE tblServicePlanItems SET slideNotes = 'slide-note-{$tag}' WHERE itemID = " . (int) $slideIds[0]);
$signInAs($member);
foreach (['' => 'no version', '&version=leader' => 'version=leader', '&version=congregation' => 'version=congregation', '&version[]=leader' => 'version as a list', '&version=LEADER' => 'version in capitals'] as $query => $label) {
    $r = @$http('GET', '/service-plans/print?id=' . $p . $query);
    check("F print, {$label}: a member never gets the notes", str_contains($r['body'], 'leader-only-' . $tag), false);
}
$r = $http('GET', '/service-plans/print?id=' . $p . '&version=leader');
check('F print, version=leader: a member gets the congregation copy', [$r['status'], str_contains($r['body'], 'Talk ' . $tag), str_contains($r['body'], 'congregation copy')], [200, true, true]);
$r = $http('GET', '/service-plans/confidence?id=' . $p);
check('F the confidence monitor refuses a member with 403', $r['status'], 403);
$r = $http('GET', '/service-plans/message-poll?id=' . $p);
check('F the message poll refuses a member with 403', [$r['status'], str_contains($r['body'], 'operator-cue-' . $tag)], [403, false]);
$r = $http('GET', '/service-plans/live?id=' . $p);
check('F the operator view refuses a member', [$r['status'], str_contains($r['body'], 'leader-only-' . $tag)], [403, false]);
$r = $http('GET', '/worship/plan?id=' . $slidesId);
check('F a member reading a worship presentation does not get its slide notes', [$r['status'], str_contains($r['body'], 'slide-note-' . $tag)], [200, false]);
$signInAs($lead);
check('F somebody presenting in the plan can watch the confidence monitor', $http('GET', '/service-plans/confidence?id=' . $p)['status'], 200);
$r = $http('GET', '/service-plans/message-poll?id=' . $p);
check('F ...and receives the operator message on it', [$r['status'], str_contains($r['body'], 'operator-cue-' . $tag)], [200, true]);
check('F ...but not the notes in a leader printout', str_contains($http('GET', '/service-plans/print?id=' . $p . '&version=leader')['body'], 'leader-only-' . $tag), false);
check('F the coordinator of a presentation sees its slide notes (proves the check could fail)', str_contains($http('GET', '/worship/plan?id=' . $slidesId)['body'], 'slide-note-' . $tag), true);
foreach (['editor' => $editor, 'administrator' => $admin] as $label => $who) {
    $signInAs($who);
    check("F the {$label} gets the notes in the leader printout", str_contains($http('GET', '/service-plans/print?id=' . $p . '&version=leader')['body'], 'leader-only-' . $tag), true);
    check("F the {$label} can watch the confidence monitor", $http('GET', '/service-plans/confidence?id=' . $p)['status'], 200);
}

echo "G. Capability service.confidence gives the monitor, and nothing else (#1221)\n";
$av = $makePerson('av', false);
$avRoleKey = $tag . 'avteam';
$db->query("INSERT INTO tblRoles (siteID, roleKey, roleName) VALUES ({$siteId}, '{$avRoleKey}', 'AV team {$tag}')");
$avRoleId = (int) $db->insert_id;
$db->query("INSERT INTO tblUserRoles (userID, roleID, siteID) VALUES ({$av['id']}, {$avRoleId}, {$siteId})");
register_shutdown_function(static function () use ($db, $av, $siteId, $avRoleId): void {
    @unlink($av['jar']);
    $db->query("DELETE FROM tblCapabilityMap WHERE siteID = {$siteId} AND capabilityKey = 'service.confidence'");
    $db->query("DELETE FROM tblUserRoles WHERE roleID = {$avRoleId}");
    $db->query("DELETE FROM tblRoles WHERE roleID = {$avRoleId}");
    $db->query("DELETE FROM tblActivityLogs WHERE userID = {$av['id']}");
    $db->query("DELETE FROM tblLocalAccounts WHERE userID = {$av['id']}");
    $db->query("DELETE FROM tblUserSites WHERE userID = {$av['id']}");
    $db->query("DELETE FROM tblUsers WHERE userID = {$av['id']}");
});
$signInAs($av);
check('G before the organisation points it at their role, the monitor refuses them', $http('GET', '/service-plans/confidence?id=' . $p)['status'], 403);
check('G ...and so does the message poll', $http('GET', '/service-plans/message-poll?id=' . $p)['status'], 403);
check('G ...and the plan offers them no monitor button', str_contains($http('GET', '/service-plans/edit?id=' . $p)['body'], 'service-plans/confidence'), false);
$db->query("INSERT INTO tblCapabilityMap (siteID, capabilityKey, decidedAtUtc) VALUES ({$siteId}, 'service.confidence', UTC_TIMESTAMP())");
$mapId = (int) $db->insert_id;
$db->query("INSERT INTO tblCapabilityMapRole (mapID, siteID, roleKey) VALUES ({$mapId}, {$siteId}, '{$avRoleKey}')");
check('G pointed at their role, they can watch the monitor', $http('GET', '/service-plans/confidence?id=' . $p)['status'], 200);
$r = $http('GET', '/service-plans/message-poll?id=' . $p);
check('G ...and receive the operator message', [$r['status'], str_contains($r['body'], 'operator-cue-' . $tag)], [200, true]);
$avView = $http('GET', '/service-plans/edit?id=' . $p);
check('G ...and the plan offers them the monitor button', str_contains($avView['body'], 'service-plans/confidence'), true);
check('G ...but no form that changes the plan', preg_match('#action="[^"]*/service-plans/(save|item-save|share)"#', $avView['body']), 0);
check('G ...and not the internal notes', str_contains($avView['body'], 'leader-only-' . $tag), false);
check('G ...and not the leader printout', str_contains($http('GET', '/service-plans/print?id=' . $p . '&version=leader')['body'], 'leader-only-' . $tag), false);
check('G ...and not the operator view', $http('GET', '/service-plans/live?id=' . $p)['status'], 403);
foreach ($writes as $label => [$path, $fields]) {
    $before = $snapshot();
    $r = $post($path, $fields);
    check("G {$label}: refused with 403", $r['status'], 403);
    check("G {$label}: nothing changed", $snapshot(), $before);
}

echo "H. Saving a worship presentation keeps it tied to its event (#1221)\n";
$tied = static function () use ($db, $slidesId) {
    $v = $db->query("SELECT eventID FROM tblServicePlans WHERE planID = {$slidesId}")->fetch_assoc()['eventID'];
    return $v === null ? null : (int) $v;
};
$save = static function (array $extra) use ($post, $sid, $tag): array {
    return $post('/worship/plan/save', ['action' => 'save-metadata', 'planID' => $sid, 'name' => 'Slides ' . $tag, 'isActive' => '1'] + $extra);
};
$signInAs($lead);
$save(['eventID' => '']);
check('H a coordinator posting an empty event does not untie it', $tied(), $eventId);
$save([]);
check('H a post with no event field at all does not untie it', $tied(), $eventId);
$signInAs($admin);
$save([]);
check('H ...nor for an administrator', $tied(), $eventId);
$db->query("UPDATE tblEvents SET isDeleted = 1 WHERE eventID = {$eventId}");
$form = $http('GET', '/worship/plan?id=' . $sid);
check('H with the event removed, the form still opens on it and not on "No event"', preg_match('#<option value="' . $eventId . '" selected>The event it is already tied to#', $form['body']), 1);
$r = $save(['eventID' => (string) $eventId]);
check('H ...and saving it keeps the tie', [$r['status'], $tied()], [302, $eventId]);
$r = $post('/worship/plan/save', ['action' => 'save-metadata', 'planID' => (string) $templateId, 'name' => 'Template ' . $tag, 'eventID' => (string) $eventId]);
check('H a DIFFERENT presentation cannot be tied to the removed event', $r['status'], 404);
$db->query("UPDATE tblEvents SET isDeleted = 0 WHERE eventID = {$eventId}");
$save(['eventID' => '']);
check('H an administrator choosing "No event" still unties it', $tied(), null);
$db->query("UPDATE tblServicePlans SET eventID = {$eventId} WHERE planID = {$slidesId}");

echo "I. The projector address comes from the portal's saved address, not the request (#1221)\n";
$urlWas = $db->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'site.url' AND siteID IS NULL")->fetch_assoc();
$putUrlBack = static function () use ($db, $urlWas): void {
    if ($urlWas === null) {
        $db->query("DELETE FROM tblSettings WHERE settingKey = 'site.url' AND siteID IS NULL");
        return;
    }
    $safe = $db->real_escape_string((string) $urlWas['settingValue']);
    $db->query("UPDATE tblSettings SET settingValue = '{$safe}' WHERE settingKey = 'site.url' AND siteID IS NULL");
};
register_shutdown_function($putUrlBack);
if ($urlWas === null) {
    $db->query("INSERT INTO tblSettings (siteID, settingKey, settingValue) VALUES (NULL, 'site.url', 'https://portal.example.org')");
} else {
    $db->query("UPDATE tblSettings SET settingValue = 'https://portal.example.org' WHERE settingKey = 'site.url' AND siteID IS NULL");
}
$r = $http('GET', '/worship/present?planID=' . $sid);
check('I the operator console opens', $r['status'], 200);
check('I the display address starts with the saved address', str_contains($r['body'], 'https://portal.example.org/worship/display?t='), true);
check('I ...and not with the address the request arrived on', str_contains($r['body'], '127.0.0.1:' . $port . '/worship/display'), false);
$putUrlBack();

echo "J. Manage Types: \"Add suggested service types\" (#1221)\n";
$db->query("INSERT INTO tblSites (siteName, siteKey) VALUES ('unused {$tag}', 'unused-{$tag}')");
$otherSite = (int) $db->insert_id;
$attKey = 'attendance.enabled';
$attWas = $db->query("SELECT settingValue FROM tblSettings WHERE settingKey = '{$attKey}' AND siteID IS NULL")->fetch_assoc();
if ($attWas === null) {
    $db->query("INSERT INTO tblSettings (siteID, settingKey, settingValue) VALUES (NULL, '{$attKey}', '1')");
} else {
    $db->query("UPDATE tblSettings SET settingValue = '1' WHERE settingKey = '{$attKey}' AND siteID IS NULL");
}
$typesBefore = (int) ($db->query('SELECT COALESCE(MAX(serviceTypeID), 0) AS n FROM tblAttendanceServiceTypes')->fetch_assoc()['n']);
register_shutdown_function(static function () use ($db, $otherSite, $typesBefore, $attKey, $attWas): void {
    $db->query("DELETE FROM tblAttendanceServiceTypes WHERE serviceTypeID > {$typesBefore}");
    $db->query("DELETE FROM tblSites WHERE siteID = {$otherSite}");
    if ($attWas === null) {
        $db->query("DELETE FROM tblSettings WHERE settingKey = '{$attKey}' AND siteID IS NULL");
    } else {
        $safe = $db->real_escape_string((string) $attWas['settingValue']);
        $db->query("UPDATE tblSettings SET settingValue = '{$safe}' WHERE settingKey = '{$attKey}' AND siteID IS NULL");
    }
});
$suggested = ['Morning Service', 'Evening Service', 'Communion Service', 'Prayer Meeting', 'Bible Study', 'Youth Meeting', "Children's Service"];
$inList = implode(',', array_map(static fn (string $n): string => "'" . $db->real_escape_string($n) . "'", $suggested));
$typeCount = static function () use ($db, $siteId): int {
    return (int) $db->query("SELECT COUNT(*) AS n FROM tblAttendanceServiceTypes WHERE siteID = {$siteId}")->fetch_assoc()['n'];
};
$have = (int) $db->query("SELECT COUNT(*) AS n FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeName IN ({$inList})")->fetch_assoc()['n'];
if ($have !== 0) {
    refuse('the test database already holds some of the suggested service types');
}
// One of them already exists, in other capitals and switched off.
$db->query("INSERT INTO tblAttendanceServiceTypes (siteID, typeName, typeSlug, isActive) VALUES ({$siteId}, 'PRAYER MEETING', 'our-own-{$tag}', 0)");
$startCount = $typeCount();
$signInAs($member);
$r = $post('/attendance/manage/save', ['action' => 'add-suggested']);
check('J a plain member is refused and nothing is added', [$r['status'], $typeCount()], [403, $startCount]);
$signInAs($admin);
$pageJ = $http('GET', '/attendance/manage');
check('J the administrator sees the button', str_contains($pageJ['body'], 'Add suggested service types'), true);
$http('POST', '/attendance/manage/save', ['csrf_token' => 'wrong', 'action' => 'add-suggested']);
check('J a wrong form token adds nothing', $typeCount(), $startCount);
$http('GET', '/attendance/manage/save?action=add-suggested');
check('J a GET adds nothing', $typeCount(), $startCount);
$post('/attendance/manage/save', ['action' => 'add-suggested']);
check('J one press adds the six that were missing', $typeCount(), $startCount + 6);
check('J the switched-off one was not duplicated or switched back on', array_map('intval', array_values($db->query("SELECT COUNT(*) AS n, MAX(isActive) AS a FROM tblAttendanceServiceTypes WHERE siteID = {$siteId} AND typeName = 'Prayer Meeting'")->fetch_assoc())), [1, 0]);
check('J nothing was added to another organisation', (int) $db->query("SELECT COUNT(*) AS n FROM tblAttendanceServiceTypes WHERE siteID = {$otherSite}")->fetch_assoc()['n'], 0);
$post('/attendance/manage/save', ['action' => 'add-suggested']);
check('J a second press adds nothing', $typeCount(), $startCount + 6);

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
