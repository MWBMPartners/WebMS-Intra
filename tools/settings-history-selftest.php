<?php
// Path: tools/settings-history-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The history of settings changes, driven over real HTTP (#484)
 * -----------------------------------------------------------------------------
 * Signs in to a scratch copy of the portal and saves settings through real
 * pages, then reads tblAuditTrail. The most important part is the last but
 * one: every secret value used is searched for in the WHOLE history table (and
 * the error and activity logs), and none may be there.
 *
 * Some cases no page of the portal produces on demand (a rolled-back save, a
 * page that dies before its commit, a restore-sized burst, the other ways of
 * running a statement). For those the SCRATCH COPY, never the repository, gets
 * one extra page, `selftest-probe`.
 *
 * WHAT IT DOES NOT DO: it runs no real backup restore, no upgrade and no
 * scheduled job, and it does not try two people saving at the same moment.
 *
 * Usage: SELFTEST_DB_NAME=selftest_sethist SELFTEST_DB_PASS=… SELFTEST_DB_PORT=…
 *        [SELFTEST_WEB_PORT=9138] [SELFTEST_WEB_DIR=…] php tools/settings-history-selftest.php
 * The database must already hold web/_sql/full_schema.sql. Needs curl and
 * proc_open. Exit 0 all passed, 1 a failure, 2 refused to run.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/484
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

function refuse(string $why): never
{
    echo "REFUSED: {$why}. A skipped test reads like a passing one, so this run fails.\n";
    exit(2);
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    refuse('set SELFTEST_DB_NAME to a database whose name starts with selftest_');
}
foreach (['curl_init', 'proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        refuse("this PHP has no {$needed}()");
    }
}
$env  = static fn (string $n, string $d): string => getenv($n) !== false && getenv($n) !== '' ? (string) getenv($n) : $d;
$repo = dirname(__DIR__);
$sep  = DIRECTORY_SEPARATOR;
$port = (int) $env('SELFTEST_WEB_PORT', '9138');
$creds = [
    'db_host' => $env('SELFTEST_DB_HOST', '127.0.0.1'), 'db_user' => $env('SELFTEST_DB_USER', 'root'),
    'db_pass' => $env('SELFTEST_DB_PASS', ''), 'db_name' => $dbName, 'db_port' => (int) $env('SELFTEST_DB_PORT', '3306'),
];
mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
$db = new mysqli($creds['db_host'], $creds['db_user'], $creds['db_pass'], $dbName, $creds['db_port']);
$db->set_charset('utf8mb4');

$pass = 0;
$fail = 0;
function ok(string $label, bool $good, string $detail = ''): void
{
    global $pass, $fail;
    $good === true ? $pass++ : $fail++;
    echo ($good === true ? 'PASS — ' : 'FAIL — ') . $label . ($good === true || $detail === '' ? '' : "\n        " . mb_substr($detail, 0, 900)) . "\n";
}
/** @return list<array<string,mixed>> */
function q(string $sql, array $params = []): array
{
    global $db;
    $result = $db->execute_query($sql, $params === [] ? null : $params);
    return $result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

const ORG_A = 944001;
const ORG_B = 944002;
const ROOT  = 944011;
const ADMIN = 944012;

// ── The made-up world ───────────────────────────────────────────────────────
if ((int) q('SELECT COUNT(*) AS `n` FROM `tblSites` WHERE `siteID` IN (?, ?)', [ORG_A, ORG_B])[0]['n'] !== 0
    || (int) q("SELECT COUNT(*) AS `n` FROM `tblAuditTrail` WHERE `tableName` = 'tblSettings'")[0]['n'] !== 0) {
    refuse('this database has been used by this test already; load web/_sql/full_schema.sql into a new one');
}
$password = 'Selftest-' . bin2hex(random_bytes(8)) . '!';
foreach ([[ORG_A, 'shista', 'History A'], [ORG_B, 'shistb', 'History B']] as $s) {
    q("INSERT INTO `tblSites` (`siteID`, `siteKey`, `siteName`, `isActive`, `timezone`) VALUES (?, ?, ?, 1, 'Europe/London')", $s);
}
foreach ([[ROOT, 'Gale Global', 1, 'sh-root'], [ADMIN, 'Ola Orgadmin', 0, 'sh-admin']] as [$id, $name, $root, $login]) {
    q('INSERT INTO `tblUsers` (`userID`, `fullName`, `emailAddress`, `isActive`, `isAdmin`, `isRootAdmin`) VALUES (?, ?, ?, 1, 0, ?)', [$id, $name, $login . '@selftest.invalid', $root]);
    q('INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `isVerified`) VALUES (?, ?, ?, 1)', [$id, $login, password_hash($password, PASSWORD_DEFAULT)]);
    q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, 1, 0)', [$id, ORG_A]);
}
q('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`, `isSiteAdmin`, `isSiteRootAdmin`) VALUES (?, ?, 1, 1, 0)', [ROOT, ORG_B]);
foreach ([['multisite.enabled', 'true'], ['multisite.detectionMode', 'path']] as [$k, $v]) {
    q('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ? AND `siteID` IS NULL', [$v, $k]);
}
q('CREATE TABLE IF NOT EXISTS `selftest_probe` (`id` INT AUTO_INCREMENT PRIMARY KEY, `n` INT) ENGINE=InnoDB');
q("INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES ('selftest-probe', 'selftest-probe.php', 0)");

// ── A scratch copy of web/, served ──────────────────────────────────────────
$parent = realpath($env('SELFTEST_WEB_DIR', sys_get_temp_dir()));
if ($parent === false || str_starts_with($parent . $sep, $repo . $sep) === true) {
    refuse('SELFTEST_WEB_DIR must be an existing folder outside the repository');
}
$child = $parent . $sep . 'settings-history-' . bin2hex(random_bytes(8));
mkdir($child . $sep . 'sessions', 0700, true);
$tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . $sep . 'web', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
mkdir($child . $sep . 'web', 0700);
foreach ($tree as $path => $info) {
    $rel = substr((string) $path, strlen($repo . $sep . 'web') + 1);
    if (in_array(explode($sep, $rel)[0], ['_auth_keys', '_uploads', '_backups', '_libraries'], true) === true) {
        continue;
    }
    $info->isDir() === true ? mkdir($child . $sep . 'web' . $sep . $rel, 0700) : copy((string) $path, $child . $sep . 'web' . $sep . $rel);
}
foreach (['_auth_keys', '_uploads', '_backups'] as $folder) {
    mkdir($child . $sep . 'web' . $sep . $folder, 0700);
}
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'auth_creds.php', "<?php\nreturn " . var_export($creds, true) . ";\n");
file_put_contents($child . $sep . 'web' . $sep . '_auth_keys' . $sep . 'enc.key', bin2hex(random_bytes(32)));

// The extra page. `$do` picks one case.
file_put_contents($child . $sep . 'web' . $sep . '_apps' . $sep . 'selftest-probe.php', <<<'PROBE'
<?php
declare(strict_types=1);
$do  = (string) ($_GET['do'] ?? '');
$ins = 'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `isSensitive`) VALUES (NULL, ?, ?, ?) ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`), `isSensitive` = VALUES(`isSensitive`)';
$put = static function (string $key, string $value, int $mark = 0) use ($mysqli, $ins): void {
    $s = $mysqli->prepare($ins);
    $s->bind_param('ssi', $key, $value, $mark);
    $s->execute();
    $s->close();
};
if ($do === 'insert_id') {
    $mysqli->query('INSERT INTO `selftest_probe` (`n`) VALUES (1)');
    $s = $mysqli->prepare('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingKey` = ? AND `siteID` IS NULL');
    echo 'ID=' . $mysqli->insert_id . ';';
} elseif ($do === 'rollback') {
    $mysqli->begin_transaction();
    $put('selftest.rolled', 'back');
    $mysqli->rollback();
} elseif ($do === 'die') {
    $mysqli->begin_transaction();
    $put('selftest.died', 'before commit');
    exit('died');
} elseif ($do === 'fatal') {
    $mysqli->begin_transaction();
    $put('selftest.fatal', 'before commit');
    selftest_no_such_function();
} elseif ($do === 'read') {
    $mysqli->query('SELECT `settingValue` FROM `tblSettings` FOR UPDATE');
    $mysqli->query('UPDATE `selftest_probe` SET `n` = 2 WHERE `n` IN (SELECT COUNT(*) FROM `tblSettings`)');
} elseif ($do === 'spellings') {
    $mysqli->query("INSERT INTO `tblSettings` (`settingKey`, `settingValue`) VALUES ('selftest.byQuery', 'q')");
    $mysqli->real_query("insert into `tblSettings` (settingKey, settingValue) values ('selftest.byRealQuery', 'r')");
    $mysqli->execute_query('INSERT INTO `tblSettings` (`settingKey`, `settingValue`) VALUES (?, ?)', ['selftest.byExecuteQuery', 'e']);
} elseif ($do === 'joined') {
    $mysqli->query("UPDATE `tblSites` s JOIN `tblSettings` t ON t.`siteID` IS NULL SET t.`settingValue` = 'joined' WHERE t.`settingKey` = 'selftest.byQuery' AND s.`siteID` = 1");
} elseif ($do === 'values') {
    $put('selftest.apiToken', 'SEKRIT-name-1');
    $put('selftest.plain', 'SEKRIT-marked-2', 1);
    $put('selftest.sealed', (string) encrypt_setting('SEKRIT-sealed-3'), 0);
    $put('selftest.json', '{"client_secret":"SEKRIT-json-4"}');
    $put('selftest.address', 'https://user:SEKRIT-url-5@example.invalid/x');
    $put('selftest.link', 'https://example.invalid/x?token=SEKRIT-query-6');
    $put('selftest.people', 'Write to someone.private@example.org today');
    $put('selftest.long', str_repeat('ab ', 1000));
    $put('portal.installed_version', '9.9.9-selftest-bookkeeping');
} elseif ($do === 'unmark') {
    $put('selftest.plain', 'SEKRIT-marked-2', 0);
} elseif ($do === 'rechange') {
    $put('selftest.apiToken', 'SEKRIT-name-7');
    $put('selftest.plain', 'SEKRIT-marked-8', 0);
    $put('selftest.sealed', (string) encrypt_setting('SEKRIT-sealed-3'), 0);
} elseif ($do === 'delete') {
    $mysqli->query("DELETE FROM `tblSettings` WHERE `settingKey` IN ('selftest.apiToken', 'selftest.byQuery')");
} elseif ($do === 'close') {
    \Portal\Core\Maintenance::setActive(true, 'The portal closed itself');
    \Portal\Core\Maintenance::setActive(false, '');
} elseif ($do === 'closeRound') {
    \Portal\Core\Maintenance::setActive(true, 'The portal closed itself');
    $put('selftest.duringClose', 'x');
    \Portal\Core\Maintenance::setActive(false, '');
} elseif ($do === 'geo' || $do === 'version' || $do === 'upgradeState') {
    // The portal's own bookkeeping, then somebody ELSE's change.
    if ($do === 'geo') {
        (new ReflectionMethod(\Portal\Core\Geocoder::class, 'throttle'))->invoke(null);
    } elseif ($do === 'version') {
        \Portal\Core\Maintenance::recordVersion((int) $_SESSION['user_id']);
    } else {
        \Portal\Core\AutoUpgrade::forgetState($mysqli);
    }
    $c = __CREDS__;
    $other = new mysqli($c['db_host'], $c['db_user'], $c['db_pass'], $c['db_name'], $c['db_port']);
    $other->query("UPDATE `tblSettings` SET `settingValue` = CONCAT('other-', '$do') WHERE `settingKey` = 'selftest.editor'");
} elseif ($do === 'locks') {
    echo \Portal\Core\Capabilities::saveInstallationLocks($mysqli, [\Portal\Core\Capabilities::PHOTOS_VOLUNTEER], (int) $_SESSION['user_id']);
} elseif ($do === 'recheck') {
    echo 'SAID=' . \Portal\Core\MailRoutes::recheckCertificate($mysqli) . ';';
} elseif ($do === 'podcast' || $do === 'podcastRound') {
    if ($do === 'podcastRound') {
        $put('selftest.besidePodcast', 'y');
    }
    echo 'LEN=' . strlen(\Portal\Core\Recordings::podcastToken(944001)) . ';';
} elseif ($do === 'switch') {
    \Portal\Core\AutoUpgrade::setSwitch($mysqli, false);
} elseif ($do === 'many') {
    for ($i = 0; $i < 101; $i++) {
        $put('selftest.many' . $i, 'SEKRIT-many-' . $i);
    }
}
echo 'PROBE-DONE';
PROBE);
$probeFile = $child . $sep . 'web' . $sep . '_apps' . $sep . 'selftest-probe.php';
file_put_contents($probeFile, str_replace('__CREDS__', var_export($creds, true), (string) file_get_contents($probeFile)));

// No mail server here: in the SCRATCH COPY only, the mailbox "passes" the check.
$mail = $child . $sep . 'web' . $sep . '_core' . $sep . 'MailRoutes.php';
$code = (string) file_get_contents($mail);
$code = str_replace(" || self::open()['config'] === null) {\n                return self::\$rechecked = 'not-needed';", ") {\n                return self::\$rechecked = 'not-needed';", $code, $a);
$code = str_replace('$passes = self::wouldPassNow();', '$passes = true;', $code, $b);
if ($a !== 1 || $b !== 1) {
    refuse('MailRoutes::recheckCertificate() has changed; this test can no longer make its certificate pass');
}
file_put_contents($mail, $code);

file_put_contents($child . $sep . 'router.php', <<<'ROUTER'
<?php
$root = (string) realpath(__DIR__ . '/web/public_html');
$uri  = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$target = $root . '/index.php';
$real   = ($uri === '/') ? false : realpath($root . $uri);
if ($real !== false && is_file($real) === true && str_starts_with($real, $root . DIRECTORY_SEPARATOR) === true) {
    if (strtolower(pathinfo($real, PATHINFO_EXTENSION)) !== 'php') { readfile($real); return true; }
    $target = $real;
}
$_SERVER['SCRIPT_NAME']     = substr($target, strlen($root));
$_SERVER['PHP_SELF']        = $_SERVER['SCRIPT_NAME'];
$_SERVER['SCRIPT_FILENAME'] = $target;
chdir(dirname($target));
require $target;
return true;
ROUTER);

$serverEnv = getenv();
unset($serverEnv['PHP_CLI_SERVER_WORKERS']);
$serverEnv['PORTAL_ENV'] = 'prod';
$proc = proc_open(
    [PHP_BINARY, '-d', 'session.save_path=' . $child . $sep . 'sessions', '-d', 'error_log=' . $child . $sep . 'php-errors.log',
        '-d', 'log_errors=1', '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, '-t', $child . $sep . 'web' . $sep . 'public_html', $child . $sep . 'router.php'],
    [1 => ['file', $child . $sep . 'server.log', 'a'], 2 => ['file', $child . $sep . 'server.log', 'a']],
    $pipes,
    $child,
    $serverEnv
);
register_shutdown_function(static function () use ($proc, $child): void {
    proc_terminate($proc);
    proc_close($proc);
    if (getenv('SELFTEST_KEEP') !== false) {
        echo "scratch copy kept: {$child}\n";
        return;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($child, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $path => $info) {
        ($info->isDir() === true && $info->isLink() === false) ? @rmdir((string) $path) : @unlink((string) $path);
    }
    @rmdir($child);
});
for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) {
    usleep(100000);
}

/** @return array{status:int, body:string} */
function req(string $jar, string $path, ?array $post = null): array
{
    global $port;
    $h = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 120,
        CURLOPT_PROXY => '', CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HTTPHEADER => ['Expect:']]);
    if ($post !== null) {
        curl_setopt($h, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string) curl_exec($h);
    return ['status' => (int) curl_getinfo($h, CURLINFO_HTTP_CODE), 'body' => $body];
}
function token(string $jar, string $path): string
{
    return preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', req($jar, $path)['body'], $m) === 1 ? $m[1] : '';
}
function signIn(string $login): string
{
    global $child, $sep, $password;
    $jar = $child . $sep . $login . '.jar';
    req($jar, '/shista/login', ['csrf_token' => token($jar, '/shista/login'), 'username' => $login, 'password' => $password]);
    return $jar;
}
/** History rows added since the last call. @return list<array<string,mixed>> */
function added(): array
{
    static $last = 0;
    $rows = q("SELECT * FROM `tblAuditTrail` WHERE `tableName` = 'tblSettings' AND `auditID` > ? ORDER BY `auditID`", [$last]);
    if ($rows !== []) {
        $last = (int) end($rows)['auditID'];
    }
    return $rows;
}
function words(array $rows): string
{
    return (string) json_encode(array_map(static fn (array $r): array => [$r['siteID'], $r['userID'], $r['action'], $r['fieldName'], $r['oldValue'], $r['newValue']], $rows));
}
function field(array $rows, string $name): ?array
{
    foreach ($rows as $r) {
        if ($r['fieldName'] === $name) {
            return $r;
        }
    }
    return null;
}

$root = signIn('sh-root');
$org  = signIn('sh-admin');
ok('both people are signed in', req($root, '/shista/admin/audit')['status'] === 200 && req($org, '/shista/admin/audit')['status'] === 200);
added();

echo "\n=== Saves through several different pages ===\n";
// 1. The general editor: add, change, change nothing.
$add = static function (string $jar, string $key, string $value, array $more = []): void {
    req($jar, '/shista/settings/save', ['csrf_token' => token($jar, '/shista/settings?topic=advanced'), 'settingID' => 0, 'settingKey' => $key, 'settingValue' => $value] + $more);
};
$edit = static function (string $jar, string $key, string $value, array $more = []): void {
    $id = (int) (q('SELECT `settingID` FROM `tblSettings` WHERE `settingKey` = ?', [$key])[0]['settingID'] ?? 0);
    // $more FIRST: with + the left side wins, so a test can send a bad token.
    req($jar, '/shista/settings/save', $more + ['csrf_token' => token($jar, '/shista/settings?topic=advanced'), 'settingID' => $id, 'settingKey' => $key, 'settingValue' => $value]);
};
$add($root, 'selftest.editor', 'first');
$rows = added();
ok('adding a setting writes one row: who, what, no organisation-less address', count($rows) === 1 && $rows[0]['action'] === 'create'
    && $rows[0]['fieldName'] === 'selftest.editor' && $rows[0]['oldValue'] === null && $rows[0]['newValue'] === 'first'
    && (int) $rows[0]['userID'] === ROOT && $rows[0]['ipAddress'] === null, words($rows));
$edit($root, 'selftest.editor', 'second');
$rows = added();
ok('changing it writes one row with the old and the new value', count($rows) === 1 && $rows[0]['action'] === 'update'
    && $rows[0]['oldValue'] === 'first' && $rows[0]['newValue'] === 'second', words($rows));
$edit($root, 'selftest.editor', 'second');
$rows = added();
ok('saving with nothing changed writes nothing', $rows === [], words($rows));

// 2. A group page (and its default is no longer the typed value).
q("DELETE FROM `tblSettings` WHERE `settingKey` = 'portal.maintenance.message'");
req($root, '/shista/admin/settings/maintenance', ['csrf_token' => token($root, '/shista/admin/settings/maintenance'), 'portal_maintenance_message' => 'Back at nine']);
$rows = added();
$row  = field($rows, 'portal.maintenance.message');
ok('a group page save is recorded', $row !== null && $row['newValue'] === 'Back at nine', words($rows));
$d = q("SELECT `defaultValue` FROM `tblSettings` WHERE `settingKey` = 'portal.maintenance.message'");
ok('the group page does not store the typed value as the default', $d !== [] && $d[0]['defaultValue'] === null, json_encode($d));

// 3. A page of its own.
req($root, '/shista/admin/settings/privacy-contact/save', ['csrf_token' => token($root, '/shista/admin/settings/privacy-contact'), 'controllerName' => 'Pat Keeper Trust', 'contactEmail' => 'pat.keeper@example.org']);
$rows = added();
$all  = words($rows);
ok('a dedicated page\'s save is recorded, as the installation\'s', (field($rows, 'privacy.controllerName')['newValue'] ?? '') === 'Pat Keeper Trust' && field($rows, 'privacy.controllerName')['siteID'] === null, $all);
ok('an e-mail address in a value is not kept', str_contains($all, 'pat.keeper@') === false && str_contains($all, '[address]') === true, $all);

// 4. A refused save.
$edit($root, 'selftest.editor', 'refused', ['csrf_token' => str_repeat('0', 64)]);
$rows = added();
ok('a refused save (bad form token) writes nothing', $rows === [], words($rows));
req($root, '/shista/admin/settings/maintenance', ['csrf_token' => 'nonsense', 'portal_maintenance_message' => 'no']);
$rows = added();
ok('a refused group-page save writes nothing', $rows === [], words($rows));

echo "\n=== The connection itself ===\n";
$probe = static function (string $jar, string $do): array {
    return req($jar, '/shista/selftest-probe?do=' . $do);
};
$r = $probe($root, 'insert_id');
$id = (int) q('SELECT MAX(`id`) AS `m` FROM `selftest_probe`')[0]['m'];
ok('insert_id is still the page\'s own after a settings write is prepared', $id > 0 && str_contains($r['body'], "ID={$id};"), $r['body']);
added();
foreach (['rollback' => 'a rolled-back save', 'die' => 'a page that exits before its commit', 'fatal' => 'a page that fails before its commit', 'read' => 'statements that only read the settings'] as $do => $what) {
    $probe($root, $do);
    $rows = added();
    ok($what . ' writes nothing', $rows === [], words($rows));
}
$probe($child . $sep . 'nobody.jar', 'spellings');
$rows = added();
ok('somebody not signed in is not recorded', $rows === [], words($rows));
q("DELETE FROM `tblSettings` WHERE `settingKey` IN ('selftest.byQuery', 'selftest.byRealQuery', 'selftest.byExecuteQuery')");
$probe($root, 'spellings');
$rows = added();
ok('query(), real_query() and execute_query() are all seen', field($rows, 'selftest.byQuery') !== null
    && field($rows, 'selftest.byRealQuery') !== null && field($rows, 'selftest.byExecuteQuery') !== null, words($rows));
$probe($root, 'joined');
$rows = added();
ok('a joined update is seen', (field($rows, 'selftest.byQuery')['newValue'] ?? '') === 'joined', words($rows));

echo "\n=== What the portal does itself is nobody's change ===\n";
// A message already stored makes the closing itself a visible difference.
$leftOver = static fn () => q("UPDATE `tblSettings` SET `settingValue` = 'Left over' WHERE `settingKey` = 'portal.maintenance.message' AND `siteID` IS NULL");
$leftOver();
$probe($root, 'close');
$rows = added();
ok('the portal closing and reopening itself writes nothing', $rows === [], words($rows));
$leftOver();
$probe($root, 'closeRound');
$rows = added();
ok('and nothing about it when it closes around a real change', count($rows) === 1 && $rows[0]['fieldName'] === 'selftest.duringClose', words($rows));
foreach (['geo' => 'the address look-up\'s last-call time', 'version' => 'recording the version', 'upgradeState' => 'the automatic upgrade\'s state'] as $do => $what) {
    $probe($root, $do);
    $rows = added();
    $now = (string) q("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'selftest.editor'")[0]['settingValue'];
    ok($what . ' does not record somebody else\'s change as this person\'s', $now === 'other-' . $do && $rows === [], $now . ' ' . words($rows));
}
q("UPDATE `tblSettings` SET `settingValue` = 'off' WHERE `settingKey` = 'mail.smtp.certCheck' AND `siteID` IS NULL");
$r = $probe($root, 'recheck');
$rows = added();
$now = (string) (q("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'mail.smtp.certCheck' AND `siteID` IS NULL")[0]['settingValue'] ?? '');
ok('the portal switching certificate checking back on is nobody\'s change', str_contains($r['body'], 'SAID=passes;') && $now === 'on' && $rows === [], $r['body'] . ' ' . $now . ' ' . words($rows));
foreach (['podcast' => [], 'podcastRound' => ['selftest.besidePodcast']] as $do => $expected) {
    q("DELETE FROM `tblSettings` WHERE `settingKey` = 'recordings.podcast_token'");
    $r = $probe($root, $do);
    $rows = added();
    $made = (int) q("SELECT COUNT(*) AS `n` FROM `tblSettings` WHERE `settingKey` = 'recordings.podcast_token' AND `siteID` = ?", [ORG_A])[0]['n'];
    ok('the podcast token made on first view is nobody\'s change (' . $do . ')', str_contains($r['body'], 'LEN=64;') && $made === 1
        && array_column($rows, 'fieldName') === $expected, $r['body'] . ' ' . words($rows));
}
$probe($root, 'switch');
$rows = added();
ok('switching automatic updates off is a person\'s choice, and is recorded', field($rows, 'portal.upgrade.automatic') !== null, words($rows));
q("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingKey` = 'portal.upgrade.automatic'");
$r = $probe($root, 'locks');
$rows = added();
ok('reserving a capability is one row, the installation\'s, named for the setting', str_contains($r['body'], 'ok') && count($rows) === 1
    && $rows[0]['siteID'] === null && $rows[0]['fieldName'] === 'capabilities.locked', $r['body'] . ' ' . words($rows));
$old = q("SELECT COUNT(*) AS `n` FROM `tblAuditTrail` WHERE `tableName` = 'tblSettings' AND `fieldName` = 'settingValue'");
ok('and no row of the old kind is written', (int) $old[0]['n'] === 0, json_encode($old));

echo "\n=== Secrets, addresses, long values ===\n";
$sealedBefore = '';
$probe($root, 'values');
$rows = added();
foreach (['selftest.apiToken' => 'a secret-looking name', 'selftest.plain' => 'a marked value', 'selftest.sealed' => 'an encrypted value',
    'selftest.json' => 'a secret inside JSON', 'selftest.address' => 'a password in an address', 'selftest.link' => 'a token in a link'] as $key => $what) {
    $r = field($rows, $key);
    ok($what . ' reads "Changed (secret)"', $r !== null && $r['oldValue'] === null && $r['newValue'] === 'Changed (secret)', words($rows));
}
$r = field($rows, 'selftest.people');
ok('an address in ordinary words is taken out', ($r['newValue'] ?? '') === 'Write to [address] today', words($rows));
$r = field($rows, 'selftest.long');
ok('a long value is cut and says so', $r !== null && mb_strlen((string) $r['newValue']) < 1100 && str_contains((string) $r['newValue'], 'cut; 3000 characters'), (string) ($r['newValue'] ?? ''));
ok('the portal\'s own bookkeeping is not recorded', field($rows, 'portal.installed_version') === null, words($rows));
$sealed = (string) q("SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = 'selftest.sealed'")[0]['settingValue'];
$probe($root, 'unmark');
$rows = added();
ok('taking the secret mark off does not show the value', count($rows) === 1 && $rows[0]['newValue'] === 'Changed (secret)' && $rows[0]['oldValue'] === null, words($rows));
q("UPDATE `tblSettings` SET `isSensitive` = 1 WHERE `settingKey` = 'selftest.plain'");
$probe($root, 'rechange');
$rows = added();
ok('changing secrets (one marked before only) says only that they changed', (field($rows, 'selftest.apiToken')['newValue'] ?? '') === 'Changed (secret)'
    && (field($rows, 'selftest.plain')['newValue'] ?? '') === 'Changed (secret)' && field($rows, 'selftest.plain')['oldValue'] === null, words($rows));
ok('the same secret encrypted afresh is not a change', field($rows, 'selftest.sealed') === null, words($rows));
$probe($root, 'delete');
$rows = added();
ok('a deleted secret is recorded without its value', (field($rows, 'selftest.apiToken')['action'] ?? '') === 'delete'
    && field($rows, 'selftest.apiToken')['oldValue'] === null, words($rows));
ok('a deleted ordinary setting keeps what it was', (field($rows, 'selftest.byQuery')['oldValue'] ?? '') === 'joined', words($rows));
// Through the real editor too: add, change and then save without the mark.
$add($root, 'selftest.editorSecretThing', 'SEKRIT-editor-9', ['isSensitive' => '1']);
$edit($root, 'selftest.editorSecretThing', 'SEKRIT-editor-10', ['isSensitive' => '1']);
$edit($root, 'selftest.editorSecretThing', 'SEKRIT-editor-11');
$rows = added();
ok('a secret set and changed through the editor is recorded as secret each time', $rows !== []
    && count(array_filter($rows, static fn (array $r): bool => $r['newValue'] !== 'Changed (secret)' || $r['oldValue'] !== null)) === 0, words($rows));

$probe($root, 'many');
$rows = added();
ok('more than 100 changes at once become one row', count($rows) === 1 && $rows[0]['siteID'] === null && str_contains((string) $rows[0]['newValue'], '101 settings'), count($rows) . ' rows');

echo "\n=== No secret anywhere in the history ===\n";
$found = [];
$needles = ['SEKRIT', $sealed, 'pat.keeper@', 'someone.private@'];
foreach (['tblAuditTrail', 'tblErrors', 'tblActivityLogs'] as $table) {
    foreach (q("SELECT * FROM `{$table}`") as $line) {
        $text = (string) json_encode($line, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        foreach ($needles as $needle) {
            if (str_contains($text, $needle) === true) {
                $found[] = $table . ': ' . $needle;
            }
        }
    }
}
ok('no secret value (nor its encrypted form), and no address, is in any row of the history, error or activity log', $found === [] && $sealed !== '', implode('; ', $found));
ok('the history recorded no failure', q("SELECT 1 FROM `tblErrors` WHERE `errorCode` = 'SETTINGS_HISTORY_FAILED'") === []);

echo "\n=== Who can see it ===\n";
// One row each: installation-wide, organisation A, organisation B.
q("INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`) VALUES (NULL, 'selftest.visibleInstall', 'before')");
$edit($root, 'selftest.visibleInstall', 'INSTALLWIDE-VALUE');
q('INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`) VALUES (?, ?, ?), (?, ?, ?)', [ORG_A, 'selftest.forA', 'a0', ORG_B, 'selftest.forB', 'b0']);
foreach ([['shista', 'selftest.forA', ORG_A, 'AAA-VALUE'], ['shistb', 'selftest.forB', ORG_B, 'BBB-VALUE']] as [$prefix, $key, $site, $value]) {
    $id = (int) q('SELECT `settingID` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?', [$key, $site])[0]['settingID'];
    req($root, "/{$prefix}/settings/save", ['csrf_token' => token($root, "/{$prefix}/settings?topic=advanced"), 'settingID' => $id, 'settingKey' => $key, 'settingValue' => $value]);
}
$page = static fn (string $jar, string $query): string => req($jar, '/shista/admin/audit?' . $query)['body'];
$count = static fn (string $html): int => preg_match('/([\d,]+) entries found/', $html, $m) === 1 ? (int) str_replace(',', '', $m[1]) : -1;
// A row an earlier release stored for a whole-installation reservation,
// under whichever organisation was open.
q("INSERT INTO `tblAuditTrail` (`siteID`, `userID`, `source`, `tableName`, `recordID`, `action`, `fieldName`, `newValue`) VALUES (?, ?, 'session', 'tblSettings', 0, 'update', 'settingValue', 'OLD-LOCK-VALUE')", [ORG_A, ROOT]);
$mine   = $page($org, 'table=tblSettings');
$global = $page($root, 'table=tblSettings');
ok('organisation A\'s administrator sees A\'s change', str_contains($mine, 'AAA-VALUE'));
ok('nor an earlier release\'s row about a whole-installation reservation', str_contains($mine, 'OLD-LOCK-VALUE') === false && str_contains($mine, '>settingValue<') === false);
ok('and not organisation B\'s', str_contains($mine, 'BBB-VALUE') === false && str_contains($mine, 'selftest.forB') === false);
ok('and nothing installation-wide, in the list or the setting drop-down', str_contains($mine, 'INSTALLWIDE-VALUE') === false && str_contains($mine, 'selftest.visibleInstall') === false);
$expect = (int) q("SELECT COUNT(*) AS `n` FROM `tblAuditTrail` WHERE `tableName` = 'tblSettings' AND `fieldName` <> 'settingValue' AND `siteID` = ?", [ORG_A])[0]['n'];
ok('the count is A\'s own rows only', $count($mine) === $expect && $expect > 0, $count($mine) . " expected {$expect}");
ok('asking for an installation setting by name shows nothing', $count($page($org, 'setting=selftest.visibleInstall')) === 0);
ok('a global administrator sees it', str_contains($global, 'INSTALLWIDE-VALUE') && str_contains($global, 'AAA-VALUE') && str_contains($global, 'Portal settings'));
$one = $page($root, 'setting=selftest.visibleInstall');
ok('the setting filter shows that setting alone', $count($one) === 1 && str_contains($one, 'INSTALLWIDE-VALUE'));
$list = req($root, '/shista/settings?topic=advanced')['body'];
ok('each setting has a History link for a global administrator', str_contains($list, 'admin/audit?table=tblSettings&amp;setting=selftest.visibleInstall'));
$list = req($org, '/shista/settings?topic=advanced')['body'];
ok('an organisation\'s administrator has one for its own rows and none for the installation\'s', str_contains($list, 'setting=selftest.forA') && str_contains($list, 'setting=selftest.visibleInstall') === false);
ok('the help says the history exists', str_contains(req($org, '/shista/help/admin-settings')['body'], 'Secret values are never shown'));

echo "\n=== What counts as a write ===\n";
require $repo . $sep . 'web' . $sep . '_core' . $sep . 'DbServer.php';
$writes = static fn (string $sql): bool => Portal\Core\WatchedMysqli::writesSettings($sql);
foreach (['update tblsettings set a = 1', "  /* c */ INSERT IGNORE INTO `tblSettings` (a) VALUES (1)", 'DELETE t FROM `tblSites` s JOIN `tblSettings` t ON 1 WHERE 1',
    "-- note\nREPLACE INTO tblSettings VALUES (1)", 'UPDATE `tblSites` s JOIN `tblSettings` t ON 1 SET t.a = 1', 'TRUNCATE TABLE `tblSettings`'] as $sql) {
    ok('a write: ' . trim($sql), $writes($sql));
}
foreach (['SELECT a FROM tblSettings', 'SELECT a FROM tblSettings FOR UPDATE', 'INSERT INTO x (a) SELECT a FROM tblSettings',
    'DELETE FROM x WHERE a IN (SELECT a FROM tblSettings)', 'UPDATE tblSettingsOther SET a = 1'] as $sql) {
    ok('not a write: ' . $sql, $writes($sql) === false);
}

echo "\n=== Nothing goes past the watcher ===\n";
$past = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . $sep . 'web', FilesystemIterator::SKIP_DOTS)) as $path => $info) {
    $rel = substr((string) $path, strlen($repo . $sep . 'web') + 1);
    if (str_ends_with($rel, '.php') === false) {
        continue;
    }
    $code = '';
    foreach (token_get_all((string) file_get_contents((string) $path)) as $t) {
        $code .= is_array($t) === true ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) === true ? ' ' : $t[1]) : $t;
    }
    if (preg_match('/\bmysqli_(?:prepare|query|real_query|multi_query|execute_query|stmt_prepare)\s*\(|->\s*stmt_init\s*\(/', $code) === 1
        || (preg_match('/->\s*multi_query\s*\(/', $code) === 1 && $rel !== '_core' . $sep . 'Migrator.php' && str_starts_with($rel, '_install' . $sep) === false
            && $rel !== '_core' . $sep . 'DbServer.php')) {
        $past[] = $rel;
    }
}
ok('no file writes by a spelling the watcher cannot see (and only upgrades use multi_query)', $past === [], implode(', ', $past));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
