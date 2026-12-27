<?php
// Path: tools/remembered-sign-in-race-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Stay signed in: several tabs reopened together must not raise the theft alarm 🔐
 * -----------------------------------------------------------------------------
 * WHAT IT PROVES (finding 2 of the independent check, D-286). A browser that is reopened sends the same
 * kept cookie from several tabs at once. `RememberedSignIn::tryRestore()` locks the member's row and
 * must then judge "was the secret replaced in the last 60 seconds?" on the row AS IT IS AFTER THE
 * LOCK. It used to work that age out in a separate plain SELECT, which answered from the transaction's
 * older view, so a tab that had waited for the lock saw yesterday's time, missed the allowance and
 * replaced the secret again: several cookies went out, only one was good, and the member's next visit was
 * judged "a copy" (every browser ended, trusted devices cancelled, "signed out for safety").
 *
 * HOW. Real separate processes (proc_open): eight workers each call tryRestore() with the same cookie
 * while another connection HOLDS the member's row lock, so all eight really queue on it. The row is
 * about a day old (it was replaced and confirmed yesterday), because a brand-new row hides the fault
 * (its stale age reads as "just now"). Then the lock is let go. Required: exactly ONE new cookie was
 * handed out, nobody got the alarm, and coming back with that one cookie is an ordinary restore.
 *
 * WHAT IT CANNOT DO. It checks, from the process list, that all eight were waiting on the lock when it
 * was let go, and says so when they were not. Not a test of the alarm itself (remembered-sign-in-selftest.php covers that).
 *
 * Usage: SELFTEST_DB_NAME=selftest_x [SELFTEST_DB_HOST/USER/PASS/PORT] php tools/remembered-sign-in-race-selftest.php
 *
 * @package   Portal\Tools
 * @author    Claude Sonnet 5.5 (for MWBM Partners Ltd, t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    echo "REFUSED — set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}').\n";
    exit(1);
}
ob_start();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$connect = static fn (): mysqli => new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);
$core = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core';
spl_autoload_register(static function (string $class) use ($core): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $core . DIRECTORY_SEPARATOR . substr($class, 12) . '.php';
        if (is_file($file) === true) {
            require $file;
        }
    }
});
define('PORTAL_ROOT', sys_get_temp_dir());

use Portal\Core\App;
use Portal\Core\InstallationSettings;
use Portal\Core\RememberedSignIn as R;

$db = $connect();
// 🔒 Snapshot isolation (MariaDB 11.6 and later turn it on by default): a locking read of a row changed since the
// transaction's first read FAILS instead of answering. Every process here asks for it, so the test covers that mode
// wherever the server knows the setting. A server without it (MySQL, older MariaDB) answers error 1193 (unknown
// variable), which is the ONLY error ignored; anything else is a real fault and stops the test.
try {
    $db->query('SET SESSION innodb_snapshot_isolation=ON');
} catch (mysqli_sql_exception $e) {
    if ($e->getCode() !== 1193) {
        throw $e;
    }
}
App::init($db, []);
$mysqli = $db;
$GLOBALS['mysqli'] = $db;
InstallationSettings::remember(['auth' => ['ssoGroups' => ['installationAllowed' => 'true']]]);

// ── A worker: one tab. Prints one line of JSON and nothing else. ─────────────
if (($argv[1] ?? '') === 'worker') {
    $r = R::tryRestore($db, (string) ($argv[2] ?? ''));
    echo "\n" . json_encode(['r' => $r['result'], 'new' => $r['newCookie']]) . "\n";
    exit(0);
}

$pass = 0;
$fail = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok === true) {
        $pass++;
        fwrite(STDOUT, "  PASS  {$what}\n");

        return;
    }
    $fail++;
    fwrite(STDOUT, "  FAIL  {$what}\n" . ($detail !== '' ? "          {$detail}\n" : ''));
}

$was = $db->query("SELECT `settingValue` AS v FROM `tblSettings` WHERE `settingKey` = 'auth.staySignedIn.days' AND `siteID` IS NULL")->fetch_assoc()['v'] ?? null;
$db->query("UPDATE `tblSettings` SET `settingValue` = '30' WHERE `settingKey` = 'auth.staySignedIn.days' AND `siteID` IS NULL");
$tag = bin2hex(random_bytes(4));
$db->query("INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`) VALUES ('Race {$tag}', 'race{$tag}@example.test', 1)");
$user = (int) $db->insert_id;
$db->query("INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`) VALUES ({$user}, 1, 1)");
$issueRaw = new ReflectionMethod(R::class, 'insertRow');

fwrite(STDOUT, "\nSeveral tabs reopened together, on a row last replaced yesterday\n");
$worstAlarm = 0;
for ($round = 1; $round <= 2; $round++) {
    // Yesterday's ordinary visit: restored once, replaced and confirmed a day ago, last used a day ago.
    $db->query("DELETE FROM `tblRememberedSignIn` WHERE `userID` = {$user}");
    $version = (int) $db->query("SELECT `signInVersion` AS n FROM `tblUsers` WHERE `userID` = {$user}")->fetch_assoc()['n'];
    $cookie = $issueRaw->invoke(null, $db, $user, 'password', true, $version, 'Firefox on Windows')['cookie'];
    $cookie = (string) R::tryRestore($db, $cookie)['newCookie'];
    $db->query("UPDATE `tblRememberedSignIn` SET `rotatedAtUtc` = UTC_TIMESTAMP() - INTERVAL 1 DAY, `confirmedAtUtc` = UTC_TIMESTAMP() - INTERVAL 1 DAY, `lastUsedAtUtc` = UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE `userID` = {$user}");

    // Another connection holds the member's row so every tab queues behind it.
    $holder = $connect();
    $holder->begin_transaction();
    $holder->query("SELECT 1 FROM `tblUsers` WHERE `userID` = {$user} FOR UPDATE");
    $procs = [];
    $pipes = [];
    for ($i = 0; $i < 8; $i++) {
        $procs[$i] = proc_open([PHP_BINARY, __FILE__, 'worker', $cookie], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes[$i], null, ['SELFTEST_DB_NAME' => $dbName] + getenv());
    }
    // Wait until the tabs are really queued on the lock (up to 10 seconds).
    $waiting = 0;
    for ($t = 0; $t < 100; $t++) {
        usleep(100000);
        $waiting = (int) $db->query("SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE `INFO` LIKE '%tblUsers%FOR UPDATE%' AND `ID` <> " . $holder->thread_id . " AND `ID` <> " . $db->thread_id)->fetch_assoc()['n'];
        if ($waiting >= 8) {
            break;
        }
    }
    $holder->commit();
    $holder->close();
    $answers = [];
    foreach ($procs as $i => $p) {
        $out = (string) stream_get_contents($pipes[$i][1]);
        proc_close($p);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $out)), static fn (string $l): bool => $l !== ''));
        $answers[] = (array) json_decode((string) end($lines), true);
    }
    $given  = array_values(array_filter(array_column($answers, 'new'), static fn ($c): bool => is_string($c) === true));
    $results = array_count_values(array_map('strval', array_column($answers, 'r')));
    check("round {$round}: all eight tabs were really queued on the lock when it was let go (saw {$waiting})", $waiting >= 8);
    check("round {$round}: all eight tabs were answered", count($answers) === 8 && ($results['restored'] ?? 0) === 8, json_encode($results));
    check("round {$round}: exactly ONE new cookie was handed out (not " . count($given) . ')', count($given) === 1, json_encode($results));
    check("round {$round}: no tab was given the theft alarm", ($results['alarm'] ?? 0) === 0 && ($results['refused'] ?? 0) === 0, json_encode($results));
    $comeBack = $given === [] ? ['result' => 'no cookie'] : R::tryRestore($db, $given[0]);
    check("round {$round}: coming back with the cookie that was handed out is an ordinary restore, no alarm", $comeBack['result'] === R::R_RESTORED, (string) $comeBack['result']);
    $rows = (int) $db->query("SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$user}")->fetch_assoc()['n'];
    check("round {$round}: the member's kept browser is still there (nobody was signed out)", $rows === 1, (string) $rows);
}

// Put the world back.
$db->query("DELETE FROM `tblRememberedSignIn` WHERE `userID` = {$user}");
$db->query("DELETE FROM `tblUserSites` WHERE `userID` = {$user}");
$db->query("DELETE FROM `tblUsers` WHERE `userID` = {$user}");
if ($was !== null) {
    $db->query("UPDATE `tblSettings` SET `settingValue` = '" . $db->real_escape_string((string) $was) . "' WHERE `settingKey` = 'auth.staySignedIn.days' AND `siteID` IS NULL");
}
fwrite(STDOUT, "\n{$pass} passed, {$fail} failed.\n");
exit($fail === 0 ? 0 : 1);
