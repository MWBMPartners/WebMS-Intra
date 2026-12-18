<?php
// Path: tools/directory-sync-grace-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Self-test: directory sync, the grace period and the large-change stop
 * -----------------------------------------------------------------------------
 * Needs a MySQL or MariaDB database (the install script is loaded into it) and
 * no network: Microsoft is replaced by a stand-in function.
 *
 *   A. Migration 462 runs twice, and repairs a database that has the older shape.
 *   B. A run in On mode starts the clock the first time somebody is seen gone,
 *      waits, and switches them off only once the time is up; Preview never
 *      starts the clock; somebody who comes back has the clock stopped.
 *   C. A large change switches off nobody; a person's confirmation covers only
 *      the number of people they were shown; a nightly run can never confirm.
 *
 * Run: SELFTEST_DB_NAME=x SELFTEST_DB_USER=u SELFTEST_DB_PASS=p php tools/directory-sync-grace-selftest.php
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\DirectorySync;

$root = dirname(__DIR__);
$core = $root . '/web/_core';
foreach (['openssl_sign', 'mysqli_connect', 'proc_open'] as $needed) {
    if (function_exists($needed) === false) {
        fwrite(STDERR, "REFUSED: this test needs $needed.\n");
        exit(2);
    }
}
$dbName = (string) getenv('SELFTEST_DB_NAME');
if ($dbName === '') {
    fwrite(STDERR, "REFUSED: set SELFTEST_DB_NAME (a scratch database; its contents are replaced).\n");
    exit(2);
}
$dbHost = getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1';
$dbUser = getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root';
$dbPass = (string) getenv('SELFTEST_DB_PASS');
$dbPort = getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306;

// The portal's key file lives under PORTAL_ROOT/_auth_keys; give the test its own.
$tmp = sys_get_temp_dir() . '/dsx-' . bin2hex(random_bytes(4));
mkdir($tmp . '/_auth_keys', 0700, true);
file_put_contents($tmp . '/_auth_keys/enc.key', bin2hex(random_bytes(32)));
define('PORTAL_ROOT', $tmp);
define('PORTAL_CORE', $core);
spl_autoload_register(static function (string $class) use ($core): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $core . '/' . substr($class, strlen('Portal\\Core\\')) . '.php';
        if (is_file($file) === true) {
            require_once $file;
        }
    }
});

// bootstrap.php (not loaded here) defines this; the same algorithm, so SecretSettings can open what it seals.
if (function_exists('encrypt_setting') === false) {
    function encrypt_setting(string $plain): string
    {
        $key   = sodium_hex2bin(hash('sha256', (string) file_get_contents(PORTAL_ROOT . '/_auth_keys/enc.key')));
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
    }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$db->set_charset('utf8mb4');
$GLOBALS['mysqli'] = $db; // Logger and App::db() find the connection here.

$pass = 0;
$fail = 0;
$check = static function (string $label, bool $ok) use (&$pass, &$fail): void {
    if ($ok === true) {
        $pass++;
        echo "  ✓ $label\n";
    } else {
        $fail++;
        echo "  ✗ $label\n";
    }
};
$cli = static function (string $sql) use ($dbHost, $dbUser, $dbPass, $dbPort, $dbName): int {
    $cmd = sprintf(
        'mysql -h%s -P%d -u%s %s %s',
        escapeshellarg($dbHost), $dbPort, escapeshellarg($dbUser),
        $dbPass !== '' ? '-p' . escapeshellarg($dbPass) : '', escapeshellarg($dbName)
    );
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $sql);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);

    return proc_close($p);
};
$one = static function (string $sql) use ($db): ?string {
    $r = $db->query($sql)->fetch_row();

    return ($r === null || $r[0] === null) ? null : (string) $r[0];
};

// ── Fresh database from the install script ──────────────────────────────────
$tables = $db->query('SHOW TABLES')->fetch_all();
$db->query('SET FOREIGN_KEY_CHECKS = 0');
foreach ($tables as $t) {
    $db->query('DROP TABLE `' . $t[0] . '`');
}
$db->query('SET FOREIGN_KEY_CHECKS = 1');
if ($cli((string) file_get_contents($root . '/web/_sql/full_schema.sql')) !== 0) {
    fwrite(STDERR, "REFUSED: the install script did not load.\n");
    exit(2);
}

// ── A. The migration ────────────────────────────────────────────────────────
echo "A. Migration 462\n";
$migration = (string) file_get_contents($root . '/web/_sql/462_directory_sync_grace.sql');
$cols = static fn (string $table): array => array_column($db->query("SHOW COLUMNS FROM `$table`")->fetch_all(MYSQLI_ASSOC), 'Field');
$check('A1 runs again on a database that already has it', $cli($migration) === 0 && $cli($migration) === 0);
$check('A2 the waiting time and the clock exist', in_array('graceHours', $cols('tblDirectorySync'), true) && in_array('absentSince', $cols('tblDirectorySyncPerson'), true));
$db->query('ALTER TABLE `tblDirectorySync` DROP COLUMN `graceHours`');
$db->query('ALTER TABLE `tblDirectorySyncPerson` DROP COLUMN `absentSince`');
$check('A3 repairs the older shape', $cli($migration) === 0 && in_array('graceHours', $cols('tblDirectorySync'), true) && in_array('absentSince', $cols('tblDirectorySyncPerson'), true));
$check('A4 the default waiting time is 24 hours', $one("SELECT COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblDirectorySync' AND COLUMN_NAME = 'graceHours'") === '24');

// ── Setup: two organisations; Microsoft replaced by a stand-in ──────────────
$db->query("INSERT INTO `tblSites` (`siteName`, `siteKey`) VALUES ('Org A', 'a'), ('Org B', 'b')");
$siteA = (int) $one("SELECT `siteID` FROM `tblSites` WHERE `siteKey` = 'a'");
$prop = new ReflectionProperty(Portal\Core\Site::class, 'currentSiteID');
$prop->setValue(null, $siteA);
foreach (['currentUser' => ['userID' => 0, 'isAdmin' => 0, 'isRootAdmin' => 0, 'isSiteAdmin' => 1, 'isSiteRootAdmin' => 0], 'userLoaded' => true] as $name => $value) {
    (new ReflectionProperty(Portal\Core\App::class, $name))->setValue(null, $value);
}
$settings = ['auth' => ['ms365' => ['tenantID' => 'tenant-test', 'enduser' => ['clientID' => 'client-test', 'clientSecret' => 'secret-test']]]];
$directory = []; // address => enabled, changed by each scenario
$upn = [];       // mail address => the person's sign-in name, where it differs
DirectorySync::$transport = static function (string $method, string $url) use (&$directory, &$upn): array {
    if (str_contains($url, '/oauth2/v2.0/token') === true) {
        return ['status' => 200, 'body' => json_encode(['access_token' => str_repeat('a', 40)])];
    }
    $rows = [];
    foreach ($directory as $mail => $enabled) {
        $rows[] = ['mail' => $mail, 'accountEnabled' => $enabled] + (isset($upn[$mail]) === true ? ['userPrincipalName' => $upn[$mail]] : []);
    }

    return ['status' => 200, 'body' => json_encode(['value' => $rows])];
};
$users = [];
$addUser = static function (string $name, int $admin = 0) use ($db, $siteA, &$users): int {
    $mail = $name . '@example.org';
    $stmt = $db->prepare('INSERT INTO `tblUsers` (`emailAddress`, `isAdmin`) VALUES (?, ?)');
    $stmt->bind_param('si', $mail, $admin);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $db->query("INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`) VALUES ($id, $siteA, 1)");
    $users[$name] = $id;

    return $id;
};
$isOn = static function (string $name) use ($one, &$users, $siteA): string { return (string) $one('SELECT `isActive` FROM `tblUserSites` WHERE `userID` = ' . $users[$name] . " AND `siteID` = $siteA"); };
$clock = static function (string $name) use ($one, &$users, $siteA): ?string { return $one('SELECT `absentSince` FROM `tblDirectorySyncPerson` WHERE `userID` = ' . $users[$name] . " AND `siteID` = $siteA"); };
$backdate = static function (string $name, int $hours) use ($db, &$users, $siteA): void {
    $db->query("UPDATE `tblDirectorySyncPerson` SET `absentSince` = DATE_SUB(NOW(), INTERVAL $hours HOUR) WHERE `userID` = " . $users[$name] . " AND `siteID` = $siteA");
};

// ── B. The grace period ─────────────────────────────────────────────────────
echo "B. Grace period\n";
foreach (['stay', 'leave', 'blip', 'f1', 'f2', 'f3', 'f4', 'f5', 'f6', 'f7'] as $n) {
    $addUser($n);
    $directory[$n . '@example.org'] = true;
}
DirectorySync::saveMode($db, $siteA, 'on');
DirectorySync::saveGrace($db, $siteA, 7);
$check('B0 the waiting time is saved (a non-default value) and read back', DirectorySync::stateFor($db, $siteA)['graceHours'] === 7 && DirectorySync::saveGrace($db, $siteA, 721) === false && DirectorySync::stateFor($db, $siteA)['graceHours'] === 7);
DirectorySync::saveGrace($db, $siteA, 24);
$r = DirectorySync::run($db, $siteA, 0, $settings);
$check('B1 the first run only records who is there', $r['outcome'] === DirectorySync::OUTCOME_DONE && $r['switchedOff'] === [] && $isOn('leave') === '1');
$directory['leave@example.org'] = false;
$directory['blip@example.org']  = false;
$r = DirectorySync::run($db, $siteA, 0, $settings);
$check('B2 first sighting gone: not switched off, two waiting', $r['switchedOff'] === [] && count($r['waiting']) === 2 && $isOn('leave') === '1' && $isOn('blip') === '1');
$check('B3 the clock started for both', $clock('leave') !== null && $clock('blip') !== null && $clock('stay') === null);
$backdate('leave', 5);
$r = DirectorySync::run($db, $siteA, 0, $settings);
$hoursIn = (int) $one('SELECT TIMESTAMPDIFF(HOUR, `absentSince`, NOW()) FROM `tblDirectorySyncPerson` WHERE `userID` = ' . $users['leave'] . " AND `siteID` = $siteA");
$check('B4 a second run does not restart the clock (5 hours in stays 5 hours in) and still waits', $hoursIn === 5 && $r['switchedOff'] === [] && count($r['waiting']) === 2
    && ($r['waiting'][0]['hoursLeft'] === 19 || $r['waiting'][1]['hoursLeft'] === 19));
$directory['blip@example.org'] = true;
$backdate('leave', 25);
$backdate('blip', 25);
$r = DirectorySync::run($db, $siteA, 0, $settings);
$check('B5 once the time is up they are switched off', $isOn('leave') === '0' && count($r['switchedOff']) === 1);
$check('B6 but somebody who came back in time is left alone, and their clock stopped', $isOn('blip') === '1' && $clock('blip') === null);
$check('B7 the person switched off has no clock any more', $clock('leave') === null);
// Preview never starts a clock.
$addUser('prev');
$directory['prev@example.org'] = true;
DirectorySync::saveMode($db, $siteA, 'on');
DirectorySync::run($db, $siteA, 0, $settings);
DirectorySync::saveMode($db, $siteA, 'preview');
$directory['prev@example.org'] = false;
$r = DirectorySync::run($db, $siteA, 0, $settings);
$check('B8 Preview lists them as waiting but starts no clock and changes nobody', count($r['waiting']) === 1 && $clock('prev') === null && $isOn('prev') === '1');
// A clock still running when somebody comes back is stopped even in Preview.
$addUser('late');
$directory['late@example.org'] = true;
DirectorySync::saveMode($db, $siteA, 'on');
DirectorySync::run($db, $siteA, 0, $settings);
$directory['late@example.org'] = false;
DirectorySync::run($db, $siteA, 0, $settings);
DirectorySync::saveMode($db, $siteA, 'preview');
$directory['late@example.org'] = true;
DirectorySync::run($db, $siteA, 0, $settings);
$check('B8b somebody back in the list during Preview has their clock stopped', $clock('late') === null);
$check('B9 the activity log holds no e-mail address', (int) $one("SELECT COUNT(*) FROM `tblActivityLogs` WHERE `activityDescription` LIKE '%@%'") === 0);

// ── C. The large-change stop ────────────────────────────────────────────────
echo "C. Large change\n";
DirectorySync::saveMode($db, $siteA, 'on');
DirectorySync::saveGrace($db, $siteA, 0);
foreach (['f1', 'f2', 'f3', 'f4'] as $n) {
    $directory[$n . '@example.org'] = false;
}
$directory['prev@example.org'] = true;
$r = DirectorySync::run($db, $siteA, 0, $settings);
$check('C1 4 of 11 is a large change: nobody is switched off', $r['outcome'] === DirectorySync::OUTCOME_LARGE_CHANGE && $r['switchedOff'] === [] && count($r['wouldSwitchOff']) === 4 && $isOn('f1') === '1');
$r = DirectorySync::run($db, $siteA, 0, $settings, DirectorySync::BY_NIGHTLY, 4);
$check('C2 a nightly run can never confirm one', $r['outcome'] === DirectorySync::OUTCOME_LARGE_CHANGE && $isOn('f1') === '1');
$directory['f5@example.org'] = false;
$r = DirectorySync::run($db, $siteA, 0, $settings, DirectorySync::BY_HAND, 4);
$check('C3 a confirmation of 4 does not cover 5: it stops again', $r['outcome'] === DirectorySync::OUTCOME_LARGE_CHANGE && $isOn('f5') === '1');
$directory['f5@example.org'] = true;
$r = DirectorySync::run($db, $siteA, 0, $settings, DirectorySync::BY_HAND, 4);
$check('C4 a confirmation of 4 covers those 4', $r['outcome'] === DirectorySync::OUTCOME_DONE && count($r['switchedOff']) === 4 && $isOn('f1') === '0' && $isOn('f4') === '0');
$check('C5 and not anybody else', $isOn('f5') === '1' && $isOn('stay') === '1');
$check('C6 the last run records the stop as a fixed word', DirectorySync::outcomeWords('large_change', 20) !== '' && $one("SELECT `lastOutcome` FROM `tblDirectorySync` WHERE `siteID` = $siteA") === 'done');

// ── D. Create accounts ──────────────────────────────────────────────────────
echo "D. Create accounts\n";
$db->query("INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`) VALUES ('Elsewhere Person', 'elsewhere@example.org', 1)");
$directory = ['stay@example.org' => true, 'elsewhere@example.org' => true, 'jane.smith@example.org' => true, 'bob-jones@example.org' => true, 'gone.soon@example.org' => false];
$siteB = (int) $one("SELECT `siteID` FROM `tblSites` WHERE `siteKey` = 'b'");
DirectorySync::saveMode($db, $siteB, 'preview');
$check('D0 switched off by default, whether or not the organisation has a row', DirectorySync::stateFor($db, $siteB)['createAccounts'] === false && DirectorySync::stateFor($db, 999999)['createAccounts'] === false);
DirectorySync::saveMode($db, $siteA, 'preview');
$db->query("UPDATE `tblDirectorySync` SET `lastSeenCount` = 5 WHERE `siteID` = $siteA");
$r = DirectorySync::createAccounts($db, $siteA, 0, $settings, ['jane.smith@example.org', 'bob-jones@example.org']);
$check('D1 off by default: nothing is made', $r['outcome'] === 'not_enabled' && $one("SELECT COUNT(*) FROM `tblUsers` WHERE `emailAddress` = 'jane.smith@example.org'") === '0');
DirectorySync::saveCreateAccounts($db, $siteA, true);
$noSso = $settings;
$noSso['auth']['sso']['createAccounts'] = '0';
$r = DirectorySync::createAccounts($db, $siteA, 0, $noSso, ['jane.smith@example.org', 'bob-jones@example.org']);
$check('D2 refused when sign-in may not make new accounts here', $r['outcome'] === 'not_allowed' && $one("SELECT COUNT(*) FROM `tblUsers` WHERE `emailAddress` = 'jane.smith@example.org'") === '0');
$r = DirectorySync::createAccounts($db, $siteA, 0, $settings, ['jane.smith@example.org']);
$check('D3 somebody who was not on the shown list stops the whole press: nothing is made', $r['outcome'] === 'stale' && $one("SELECT COUNT(*) FROM `tblUsers` WHERE `emailAddress` = 'jane.smith@example.org'") === '0');
$r = DirectorySync::createAccounts($db, $siteA, 0, $settings, ['jane.smith@example.org', 'bob-jones@example.org']);
$check('D4 with the right number, the two new people are made', $r['outcome'] === 'done' && $r['created'] === ['bob-jones@example.org', 'jane.smith@example.org']);
$check('D5 an address another account already holds is left alone and not joined here', $r['skipped'] === 2
    && $one("SELECT COUNT(*) FROM `tblUserSites` us JOIN `tblUsers` u ON u.`userID` = us.`userID` WHERE u.`emailAddress` = 'elsewhere@example.org'") === '0');
$check('D6 a switched-off directory person is not made', $one("SELECT COUNT(*) FROM `tblUsers` WHERE `emailAddress` = 'gone.soon@example.org'") === '0');
$check('D7 a new account is an ordinary member of this organisation only, active, with no administrator flag', $one(
    "SELECT COUNT(*) FROM `tblUsers` u JOIN `tblUserSites` us ON us.`userID` = u.`userID` WHERE u.`emailAddress` = 'jane.smith@example.org' AND u.`isActive` = 1 AND u.`isAdmin` = 0 AND u.`isRootAdmin` = 0 AND us.`siteID` = $siteA AND us.`isSiteAdmin` = 0 AND us.`isSiteRootAdmin` = 0"
) === '1' && $one("SELECT COUNT(*) FROM `tblUserSites` us JOIN `tblUsers` u ON u.`userID` = us.`userID` WHERE u.`emailAddress` = 'jane.smith@example.org'") === '1');
$check('D8 the name is made from the address, and the sync notes the person as seen', $one("SELECT `fullName` FROM `tblUsers` WHERE `emailAddress` = 'bob-jones@example.org'") === 'Bob Jones'
    && $one("SELECT COUNT(*) FROM `tblDirectorySyncPerson` p JOIN `tblUsers` u ON u.`userID` = p.`userID` WHERE u.`emailAddress` = 'jane.smith@example.org' AND p.`syncState` = 'seen'") === '1');
$r = DirectorySync::createAccounts($db, $siteA, 0, $settings, ['jane.smith@example.org', 'bob-jones@example.org']);
$check('D9 pressing it again makes nothing more (nobody is left without an account)', $r['outcome'] === 'done' && $r['created'] === []);
// One person with a mail address, a different sign-in name and a guest-style sign-in name: ONE account, for the mail address.
$directory['dual@example.org'] = true;
$upn['dual@example.org'] = 'dual.upn@example.org';
$directory['guest.gmail.com#ext#@tenant.onmicrosoft.com'] = true;
$r = DirectorySync::createAccounts($db, $siteA, 0, $settings, ['dual@example.org']);
$check('D9b a person with several addresses gets ONE account, made from their main address', $r['outcome'] === 'done' && $r['created'] === ['dual@example.org']
    && $one("SELECT COUNT(*) FROM `tblUsers` WHERE `emailAddress` IN ('dual.upn@example.org') OR `emailAddress` LIKE '%#ext#%'") === '0');
$r = DirectorySync::createAccounts($db, $siteA, 0, $settings, []);
$check('D9c nothing more is offered once the main addresses all have accounts', $r['created'] === []);
for ($i = 1; $i <= 51; $i++) {
    $directory["bulk$i@example.org"] = true;
}
$r = DirectorySync::createAccounts($db, $siteA, 0, $settings, array_map(static fn (int $i): string => "bulk$i@example.org", range(1, 51)));
$check('D10 more than the most one press may make: nothing is made', $r['outcome'] === 'too_many' && $one("SELECT COUNT(*) FROM `tblUsers` WHERE `emailAddress` LIKE 'bulk%'") === '0');
DirectorySync::saveMode($db, $siteA, 'off');
$check('D11 with the sync off, nothing is made', DirectorySync::createAccounts($db, $siteA, 0, $settings, ['x@example.org'])['outcome'] === 'not_enabled');
$check('D12 the activity log names no address', (int) $one("SELECT COUNT(*) FROM `tblActivityLogs` WHERE `activityDescription` LIKE '%@%'") === 0);

echo "\n" . $pass . ' passed, ' . $fail . " failed\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fail === 0 ? 0 : 1);
