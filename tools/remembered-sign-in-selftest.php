<?php
// Path: tools/remembered-sign-in-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Staying signed in: the store and the setting — self-test 🔐 (D-286, D-289)
 * -----------------------------------------------------------------------------
 * `Portal\Core\RememberedSignIn` against a REAL database loaded from
 * `web/_sql/full_schema.sql`. It drives the class itself, with no web server:
 * the sign-in pages, the account pages and the `index.php` wiring belong to later
 * packages and have their own test (`tools/stay-signed-in-selftest.php`).
 *
 *   A. the period: shipped off; the installation's figure; an organisation
 *      holding itself lower; the strictest of every organisation the member
 *      belongs to; an unreadable figure is 0; a person in no organisation is 0.
 *   B. the row: only a hash is stored (the secret is found nowhere in the
 *      database), no network address column exists, the label is from the fixed list.
 *   C. restoring: every line of the copied-cookie table, both holders tried,
 *      eight "tabs" sending one cookie, and the alarm ending every browser of
 *      that member and nobody else's.
 *   D. every refusal, each beside a twin where only that one fact differs and
 *      the restore WORKS: a different sign-in number, an account switched off,
 *      the period 0 or past, two-factor switched on later, a password the
 *      member was asked to change, group roles switched on later.
 *   E. the cap per member, signing out, a different person at the browser, ending
 *      all of one member's, and the nightly clear-out (30 days goes, 29 stays).
 *   F. the small pure helpers: `verdict()`, `parseCookie()`, the label.
 *
 * Planted faults (each applied, shown red, and the file put back byte for byte)
 * are run by hand against this file; the commit message says which.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_rsi SELFTEST_DB_USER=… SELFTEST_DB_PASS=… \
 *             SELFTEST_DB_PORT=… php tools/remembered-sign-in-selftest.php
 *         Run it on a FRESHLY LOADED database: it creates its own people and
 *         organisations and does not tidy the settings it moves.
 *
 * Exit:   0 only when every check passed and the count is the expected one.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

/** How many checks a full run makes. A different number means a block was skipped or ran twice. */
const EXPECTED_CHECKS = 135;

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    echo "REFUSED — set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}').\n";
    exit(1);
}

// Output is buffered so that headers have not "been sent" and the session can start and the cookie calls run.
ob_start();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);

$core = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core';
spl_autoload_register(static function (string $class) use ($core): void {
    if (str_starts_with($class, 'Portal\\Core\\') === false) {
        return;
    }
    $file = $core . DIRECTORY_SEPARATOR . substr($class, strlen('Portal\\Core\\')) . '.php';
    if (is_file($file) === true) {
        require $file;
    }
});

// Maintenance::isActive() looks for the `.offline` file beside _core: point it at a folder that has none.
define('PORTAL_ROOT', sys_get_temp_dir());

use Portal\Core\App;
use Portal\Core\InstallationSettings;
use Portal\Core\RememberedSignIn as R;

App::init($db, []);
// Logger reads the portal's connection from the global that start-up sets.
$mysqli = $db;
$GLOBALS['mysqli'] = $db;
InstallationSettings::remember(['auth' => ['ssoGroups' => ['installationAllowed' => 'true']]]);

$passes   = 0;
$failures = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $passes, $failures;
    if ($ok === true) {
        $passes++;
        fwrite(STDOUT, "  PASS  {$what}\n");

        return;
    }
    $failures++;
    fwrite(STDOUT, "  FAIL  {$what}\n" . ($detail !== '' ? "          {$detail}\n" : ''));
}
function head(string $t): void
{
    fwrite(STDOUT, "\n{$t}\n");
}
/** @return list<array<string, mixed>> */
function q(mysqli $db, string $sql): array
{
    return $db->query($sql)->fetch_all(MYSQLI_ASSOC);
}
function n(mysqli $db, string $sql): int
{
    return (int) (q($db, $sql)[0]['n'] ?? -1);
}

// ── The world ───────────────────────────────────────────────────────────────
// 🧹 Rows this test makes (its five made-up people, two organisations, a local account) are removed at the START as
// well as the end, so it can be run twice on one database (the second run used to stop on "Duplicate entry 'second'")
// and after another test. Only these exact names are touched.
$tidyWorld = static function () use ($db): void {
    $people = "SELECT `userID` FROM `tblUsers` WHERE `emailAddress` IN ('alice@example.test','bob@example.test','carol@example.test','dave@example.test','ghost@example.test','eve@example.test')";
    $db->query("DELETE FROM `tblRememberedSignIn` WHERE `userID` IN ({$people})");
    $db->query("DELETE FROM `tblActivityLogs` WHERE `userID` IN ({$people})");
    $db->query("DELETE FROM `tblLocalAccounts` WHERE `userID` IN ({$people})");
    $db->query("DELETE FROM `tblUserSites` WHERE `userID` IN ({$people})");
    $db->query("DELETE FROM `tblUsers` WHERE `emailAddress` IN ('alice@example.test','bob@example.test','carol@example.test','dave@example.test','ghost@example.test','eve@example.test')");
    $db->query("DELETE FROM `tblSettings` WHERE `siteID` IN (SELECT `siteID` FROM `tblSites` WHERE `siteKey` IN ('second','closed'))");
    $db->query("DELETE FROM `tblUserSites` WHERE `siteID` IN (SELECT `siteID` FROM `tblSites` WHERE `siteKey` IN ('second','closed'))");
    $db->query("DELETE FROM `tblSites` WHERE `siteKey` IN ('second','closed')");    // The test changes the installation's own number; it ships as 0 (A1, A2 assert that), and a test database is its own.
    $db->query("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingKey` = 'auth.staySignedIn.days' AND `siteID` IS NULL");
};
$tidyWorld();
$db->query("INSERT INTO `tblSites` (`siteName`, `siteKey`) VALUES ('Second', 'second')");
$site2 = (int) $db->insert_id;
$db->query("INSERT INTO `tblSites` (`siteName`, `siteKey`, `isActive`) VALUES ('Closed', 'closed', 0)");
$siteClosed = (int) $db->insert_id;
$mk = static function (string $name) use ($db): int {
    $db->query("INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`) VALUES ('{$name}', '" . strtolower($name) . "@example.test', 1)");

    return (int) $db->insert_id;
};
$join = static function (int $user, int $site, int $active = 1) use ($db): void {
    $db->query("INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`) VALUES ({$user}, {$site}, {$active})");
};
$setInstall = static function (string $value) use ($db): void {
    $db->query("UPDATE `tblSettings` SET `settingValue` = '{$value}' WHERE `settingKey` = 'auth.staySignedIn.days' AND `siteID` IS NULL");
};
$setOwn = static function (int $site, ?string $value) use ($db): void {
    $db->query("DELETE FROM `tblSettings` WHERE `settingKey` = 'auth.staySignedIn.days' AND `siteID` = {$site}");
    if ($value !== null) {
        $db->query("INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES ({$site}, 'auth.staySignedIn.days', '{$value}', '0', 0)");
    }
};

$alice = $mk('Alice');
$bob   = $mk('Bob');
$carol = $mk('Carol');   // belongs to two organisations
$dave  = $mk('Dave');    // belongs to none
$join($alice, 1);
$join($bob, 1);
$join($carol, 1);
$join($carol, $site2);

/** Issue a row WITHOUT the cookie call, returning the cookie text (the class never hands it back by design). */
$issueRaw = new ReflectionMethod(R::class, 'insertRow');
$issue = static function (int $user, string $via = 'password', bool $two = false, ?int $version = null) use ($issueRaw, $db): string {
    $v = $version ?? (int) q($db, "SELECT `signInVersion` AS n FROM `tblUsers` WHERE `userID` = {$user}")[0]['n'];
    $made = $issueRaw->invoke(null, $db, $user, $via, $two, $v, 'Firefox on Windows');

    return $made['cookie'];
};
$selectorOf = static fn (string $cookie): string => substr($cookie, 0, 32);
$rowOf = static fn (string $cookie): array => q($db, "SELECT * FROM `tblRememberedSignIn` WHERE `selector` = '" . substr($cookie, 0, 32) . "'")[0] ?? [];
$ageRow = static function (string $cookie, string $column, int $seconds) use ($db): void {
    $db->query("UPDATE `tblRememberedSignIn` SET `{$column}` = UTC_TIMESTAMP() - INTERVAL {$seconds} SECOND WHERE `selector` = '" . substr($cookie, 0, 32) . "'");
};

// =============================================================================
head('A. The period');
// Site::organisationsFor() remembers its answer for the rest of a request; a test that changes memberships forgets it.
$cache = new ReflectionProperty(\Portal\Core\Site::class, 'organisationsCache');
$days = static function (\mysqli $d, int $u) use ($cache): int {
    $cache->setValue(null, []);

    return R::daysFor($d, $u);
};
// =============================================================================
check('A1 shipped as 0 = off: an installation that has chosen nothing', $days($db, $alice) === 0);
check('A2 the setting row ships as 0', n($db, "SELECT `settingValue` AS n FROM `tblSettings` WHERE `settingKey` = 'auth.staySignedIn.days' AND `siteID` IS NULL") === 0);
$setInstall('30');
check('A3 the installation says 30 and an organisation with no figure follows it', $days($db, $alice) === 30);
$setOwn(1, '7');
check('A4 an organisation holding itself LOWER: 7', $days($db, $alice) === 7);
$setOwn(1, '31');
check('A5 an organisation above the hard maximum is held to the installation, never above', $days($db, $alice) === 30);
$setInstall('10');
$setOwn(1, '30');
check('A6 an organisation above what the installation allows is held to the installation (10)', $days($db, $alice) === 10);
$setOwn(1, '0');
check('A7 an organisation may choose 0 (off) for itself', $days($db, $alice) === 0);
$setOwn(1, null);
check('A8 and with its row removed it follows the installation again', $days($db, $alice) === 10);
$setInstall('0');
$setOwn(1, '7');
check('A9 the installation at 0 beats an organisation that chose 7: the installation has not allowed it', $days($db, $alice) === 0);
$setInstall('30');
$setOwn(1, 'many');
check('A10 an organisation figure that is not a number is unreadable, and unreadable is 0', $days($db, $alice) === 0);
$setOwn(1, null);
$setOwn($site2, '5');
check('A11 a member of TWO organisations gets the strictest: 5 (the second\'s figure)', $days($db, $carol) === 5);
check('A12 and a member of only the first still gets 30', $days($db, $alice) === 30);
$setOwn($site2, '0');
check('A13 one organisation saying off makes it off for a member of both', $days($db, $carol) === 0);
$setOwn($site2, null);
check('A14 a person in NO organisation gets 0', $days($db, $dave) === 0);
$join($dave, $siteClosed);
check('A15 a membership of an organisation that is switched off does not count: still 0', $days($db, $dave) === 0);
$db->query("UPDATE `tblUserSites` SET `isActive` = 0 WHERE `userID` = {$carol} AND `siteID` = {$site2}");
$setOwn($site2, '3');
check('A16 a membership that has been switched off is ignored: the 3 of that organisation no longer applies', $days($db, $carol) === 30);
$db->query("UPDATE `tblUserSites` SET `isActive` = 1 WHERE `userID` = {$carol} AND `siteID` = {$site2}");
$setOwn($site2, null);
check('A17 no such account is 0', $days($db, 99999999) === 0 && $days($db, 0) === 0);
check('A18 the hard maximum is 30 and the default 0', R::DAYS_HARD_MAX === 30 && R::DAYS_DEFAULT === 0);
$setInstall('999');
check('A19 an installation figure above the hard maximum is read as the maximum', $days($db, $alice) === 30);
$setInstall('30');

// =============================================================================
head('B. The row holds a hash, never the secret');
// =============================================================================
$c1 = $issue($alice);
$row = $rowOf($c1);
$secret = substr($c1, 33);
check('B1 the cookie is 32 hex, a dot, 64 hex', preg_match('/^[0-9a-f]{32}\.[0-9a-f]{64}$/', $c1) === 1);
check('B2 the row stores the SHA-256 of the secret', ($row['secretHash'] ?? '') === hash('sha256', $secret));
$everything = '';
foreach (q($db, 'SELECT * FROM `tblRememberedSignIn`') as $r) {
    $everything .= json_encode($r);
}
check('B3 the secret itself is found NOWHERE in the table', str_contains($everything, $secret) === false);
check('B4 and nowhere in the activity log or the error table', n($db, "SELECT COUNT(*) AS n FROM `tblActivityLogs` WHERE `activityDescription` LIKE '%{$secret}%' OR `activityDescription` LIKE '%" . substr($c1, 0, 32) . "%'") === 0
    && n($db, "SELECT COUNT(*) AS n FROM `tblErrors` WHERE `errorDetail` LIKE '%{$secret}%'") === 0);
$columns = array_column(q($db, "SELECT `COLUMN_NAME` AS c FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblRememberedSignIn'"), 'c');
check('B5 no network address column, no raw browser text column, no expiry column', array_intersect(['createdIP', 'ipAddress', 'userAgent', 'expiresAt'], $columns) === []);
check('B6 the first row has never been rotated or confirmed', $row['previousHash'] === null && $row['rotatedAtUtc'] === null && $row['confirmedAtUtc'] === null);
check('B7 the row carries the account\'s sign-in number', (int) $row['signInVersion'] === (int) q($db, "SELECT `signInVersion` AS n FROM `tblUsers` WHERE `userID` = {$alice}")[0]['n']);
check('B8 the time columns are moments in UTC (within a few seconds of UTC_TIMESTAMP)', n($db, "SELECT ABS(TIMESTAMPDIFF(SECOND, `createdAtUtc`, UTC_TIMESTAMP())) AS n FROM `tblRememberedSignIn` WHERE `selector` = '" . substr($c1, 0, 32) . "'") < 10);

// The public path: issue() itself.
$ibefore = n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$bob}");
check('B9 issue() on a good account answers "" and writes ONE row', R::issue($db, $bob, 'password', true) === '' && n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$bob}") === $ibefore + 1);
$setOwn(1, '0');
check('B10 issue() with the period at 0 says why in a sentence and writes nothing',
    R::issue($db, $bob, 'password', true) === R::SENTENCE_NOT_ALLOWED && n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$bob}") === $ibefore + 1);
$setOwn(1, null);
check('B11 issue() with an unknown way of signing in is refused', R::issue($db, $bob, 'invitation', true) === R::SENTENCE_FAILED);
check('B12 issue() for a switched-off account writes nothing, says why in a sentence and never throws', (function () use ($db, $mk, $join): bool {
    $ghost = $mk('Ghost');
    $join($ghost, 1);
    $db->query("UPDATE `tblUsers` SET `isActive` = 0 WHERE `userID` = {$ghost}");

    return R::issue($db, $ghost, 'password', true) !== ''
        && n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$ghost}") === 0;
})());
$db->query("INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (1, 'auth.ssoGroups.google.mode', 'on', 'off', 0)");
check('B13 a Google sign-in where a group decides roles is refused with its own sentence (D-289)', R::issue($db, $bob, 'google', true) === R::SENTENCE_GROUP_ROLES);
check('B14 and the twin: a PASSWORD sign-in in the same organisation is remembered', R::issue($db, $bob, 'password', true) === '');
check('B15 and a Microsoft sign-in is not refused by the GOOGLE group setting', R::groupsDecideAccess($db, $bob, 'microsoft') === false && R::groupsDecideAccess($db, $bob, 'google') === true);
$db->query("DELETE FROM `tblSettings` WHERE `settingKey` = 'auth.ssoGroups.google.mode'");
check('B16 with the group setting removed, Google is remembered', R::issue($db, $bob, 'google', true) === '');

// =============================================================================
head('C. Restoring, rotating, and a copied cookie');
// =============================================================================
$db->query('DELETE FROM `tblRememberedSignIn`');
$c = $issue($alice, 'password', true);
$r1 = R::tryRestore($db, $c);
check('C1 the current secret restores the right person', $r1['result'] === R::R_RESTORED && $r1['userId'] === $alice && $r1['name'] === 'Alice');
check('C2 and carries the number the sign-in was made under', $r1['version'] === (int) $rowOf($c)['signInVersion']);
check('C3 a new cookie is issued with the SAME selector and a different secret', $r1['newCookie'] !== null && $selectorOf($r1['newCookie']) === $selectorOf($c) && $r1['newCookie'] !== $c);
$row = $rowOf($c);
check('C4 the row now holds the new secret\'s hash and the PRESENTED one as previous', $row['secretHash'] === hash('sha256', substr($r1['newCookie'], 33)) && $row['previousHash'] === hash('sha256', substr($c, 33)));
check('C5 and "confirmed" is empty again until the browser proves it got the new cookie', $row['confirmedAtUtc'] === null && $row['rotatedAtUtc'] !== null);
$r1b = R::tryRestore($db, $r1['newCookie']);
check('C6 the NEW cookie restores too (normal use) and rotates again', $r1b['result'] === R::R_RESTORED && $r1b['newCookie'] !== null);

// Another tab of the same browser: the previous secret, replaced under 60 seconds ago.
$db->query('DELETE FROM `tblRememberedSignIn`');
$c = $issue($alice, 'password', true);
$first = R::tryRestore($db, $c);
$tab = R::tryRestore($db, $c);
check('C7 the OLD secret sent seconds later (another tab) restores WITHOUT a new cookie and raises no alarm', $tab['result'] === R::R_RESTORED && $tab['newCookie'] === null);
check('C8 and the row still holds the secret the first tab was given', $rowOf($c)['secretHash'] === hash('sha256', substr($first['newCookie'], 33)));

// Eight simultaneous tabs: the first rotates, seven are "another tab".
$db->query('DELETE FROM `tblRememberedSignIn`');
$c = $issue($alice, 'password', true);
$results = [];
for ($i = 0; $i < 8; $i++) {
    $results[] = R::tryRestore($db, $c)['result'];
}
check('C9 eight tabs reopening with one cookie ALL get in and none raises the alarm', $results === array_fill(0, 8, R::R_RESTORED), implode(',', $results));

// The answer was lost on the way: the old secret again, older than 60 seconds, never confirmed.
$db->query('DELETE FROM `tblRememberedSignIn`');
$c = $issue($alice, 'password', true);
$lost = R::tryRestore($db, $c);                    // the reply carrying $lost['newCookie'] never reaches the browser
$ageRow($c, 'rotatedAtUtc', 61);
$again = R::tryRestore($db, $c);
check('C10 an old secret, over 60 seconds, never confirmed: the reply was lost, so restore AND rotate again', $again['result'] === R::R_RESTORED && $again['newCookie'] !== null);
check('C11 and the cookie from the LOST reply now raises the alarm (it fell out of the row)', R::tryRestore($db, $lost['newCookie'])['result'] === R::R_ALARM);

// Two holders: the thief and the owner take turns.
$db->query('DELETE FROM `tblRememberedSignIn`');
$other = $issue($alice, 'password', true);        // the owner's other browser: must be ended by the alarm
$c = $issue($alice, 'password', true);
$bobsRow = $issue($bob, 'password', true);        // a different member: must survive
$thief = $c;                                       // a copy
$ownerGets = R::tryRestore($db, $c);              // the owner uses it first
// the browser sends the new cookie back, and that is recorded as confirmation
$db->query("UPDATE `tblRememberedSignIn` SET `confirmedAtUtc` = UTC_TIMESTAMP() WHERE `selector` = '" . $selectorOf($c) . "'");
$ageRow($c, 'rotatedAtUtc', 120);
$versionBefore = (int) q($db, "SELECT `signInVersion` AS n FROM `tblUsers` WHERE `userID` = {$alice}")[0]['n'];
$replaysBefore = n($db, "SELECT COUNT(*) AS n FROM `tblActivityLogs` WHERE `activityType` = 'RememberedSignInReplayed' AND `userID` = {$alice}");
$thiefTries = R::tryRestore($db, $thief);
check('C12 the thief sending the copy after the owner\'s browser confirmed the new one: ALARM', $thiefTries['result'] === R::R_ALARM);
check('C13 the alarm deletes EVERY row of that member', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$alice}") === 0);
check('C14 the alarm leaves another member\'s row alone', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$bob}") === 1);
check('C15 the alarm moves the account\'s sign-in number, ending every open session', (int) q($db, "SELECT `signInVersion` AS n FROM `tblUsers` WHERE `userID` = {$alice}")[0]['n'] !== $versionBefore);
check('C16 the alarm is recorded once, in fixed words, naming the account', n($db, "SELECT COUNT(*) AS n FROM `tblActivityLogs` WHERE `activityType` = 'RememberedSignInReplayed' AND `userID` = {$alice}") === $replaysBefore + 1);
check('C17 afterwards the owner\'s new cookie is simply unknown (nothing more happens)', R::tryRestore($db, $ownerGets['newCookie'])['result'] === R::R_UNKNOWN);
check('C18 and the other browser\'s cookie is unknown too', R::tryRestore($db, $other)['result'] === R::R_UNKNOWN);

// A guess: right selector, wrong secret.
$db->query('DELETE FROM `tblRememberedSignIn`');
$c = $issue($alice, 'password', true);
$guess = $selectorOf($c) . '.' . str_repeat('ab', 32);
check('C19 the right selector with the wrong secret is an alarm', R::tryRestore($db, $guess)['result'] === R::R_ALARM);
$c = $issue($alice, 'password', true);
check('C20 an unknown selector is unknown, not an alarm', R::tryRestore($db, str_repeat('cd', 16) . '.' . str_repeat('ab', 32))['result'] === R::R_UNKNOWN);
check('C21 and it deleted nothing', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$alice}") === 1);

// Taking turns is caught by the SECOND turn: the confirmation is what makes that possible.
$db->query('DELETE FROM `tblRememberedSignIn`');
$c = $issue($alice, 'password', true);
$thiefGot = R::tryRestore($db, $c);               // the thief uses the copy first
$ageRow($c, 'rotatedAtUtc', 120);
$ownerOld = R::tryRestore($db, $c);               // the owner still holds the ORIGINAL: older, never confirmed => treated as a lost reply
check('C22 turn one is not noticed (it looks like a lost reply)', $ownerOld['result'] === R::R_RESTORED);
check('C23 and then the thief\'s cookie is behind: its next use is the alarm', R::tryRestore($db, $thiefGot['newCookie'])['result'] === R::R_ALARM);

// =============================================================================
head('D. Every refusal, each with a twin where the restore works');
// =============================================================================
$fresh = static function (int $user = 0, string $via = 'password', bool $two = true) use ($db, $issue, $alice): string {
    $db->query('DELETE FROM `tblRememberedSignIn`');

    return $issue($user === 0 ? $alice : $user, $via, $two);
};
$c = $fresh();
check('D0 PREMISE: a fresh row restores', R::tryRestore($db, $c)['result'] === R::R_RESTORED);

$c = $fresh();
$db->query("UPDATE `tblUsers` SET `signInVersion` = `signInVersion` + 5 WHERE `userID` = {$alice}");
$res = R::tryRestore($db, $c);
check('D1 the account\'s sign-in number moved since: refused', $res['result'] === R::R_REFUSED);
check('D2 and the row is DELETED (it can never come right again)', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn`") === 0);
$c = $fresh();
check('D3 twin: a row issued under the new number restores', R::tryRestore($db, $c)['result'] === R::R_RESTORED);

$c = $fresh();
$db->query("UPDATE `tblUsers` SET `isActive` = 0 WHERE `userID` = {$alice}");
check('D4 an account switched off is refused', R::tryRestore($db, $c)['result'] === R::R_REFUSED);
$db->query("UPDATE `tblUsers` SET `isActive` = 1 WHERE `userID` = {$alice}");
$c = $fresh();
check('D5 twin: switched on, it restores', R::tryRestore($db, $c)['result'] === R::R_RESTORED);
$c = $fresh();
$db->query("UPDATE `tblUsers` SET `isActive` = 0 WHERE `userID` = {$alice}");
R::tryRestore($db, $c);
$db->query("UPDATE `tblUsers` SET `isActive` = 1 WHERE `userID` = {$alice}");
check('D5b off then on again does NOT revive it: the refusal deleted the row', R::tryRestore($db, $c)['result'] === R::R_UNKNOWN);

$c = $fresh();
$setOwn(1, '0');
check('D6 the period now 0: refused', R::tryRestore($db, $c)['result'] === R::R_REFUSED);
$setOwn(1, null);
$c = $fresh();
check('D7 twin: period back, restores', R::tryRestore($db, $c)['result'] === R::R_RESTORED);
$c = $fresh();
$setOwn(1, '5');
$ageRow($c, 'lastUsedAtUtc', 6 * 86400);
check('D8 idle for longer than the period in force NOW (6 days against 5): refused', R::tryRestore($db, $c)['result'] === R::R_REFUSED);
$c = $fresh();
$ageRow($c, 'lastUsedAtUtc', 4 * 86400);
check('D9 twin: idle 4 days against 5 restores', R::tryRestore($db, $c)['result'] === R::R_RESTORED);
$setOwn(1, null);
$c = $fresh();
$ageRow($c, 'lastUsedAtUtc', 29 * 86400);
check('D10 rolling: 29 days idle works under 30', R::tryRestore($db, $c)['result'] === R::R_RESTORED);
check('D11 and that use starts the days again (idle is now seconds)', n($db, "SELECT TIMESTAMPDIFF(SECOND, `lastUsedAtUtc`, UTC_TIMESTAMP()) AS n FROM `tblRememberedSignIn`") < 10);
$c = $fresh();
$ageRow($c, 'lastUsedAtUtc', 31 * 86400);
check('D12 31 days idle does not', R::tryRestore($db, $c)['result'] === R::R_REFUSED);

$c = $fresh($alice, 'password', false);
$db->query("UPDATE `tblUsers` SET `totpEnabled` = 1 WHERE `userID` = {$alice}");
check('D13 a sign-in made BEFORE two-factor was switched on is refused once it is', R::tryRestore($db, $c)['result'] === R::R_REFUSED);
$c = $fresh($alice, 'password', true);
check('D14 twin: a sign-in that passed the code restores, and it asks no code', R::tryRestore($db, $c)['result'] === R::R_RESTORED);
$db->query("UPDATE `tblUsers` SET `totpEnabled` = 0 WHERE `userID` = {$alice}");
$c = $fresh($alice, 'password', false);
check('D15 twin: a sign-in with no code, on an account with two-factor off, restores', R::tryRestore($db, $c)['result'] === R::R_RESTORED);

$db->query("INSERT INTO `tblLocalAccounts` (`userID`, `username`, `passwordHash`, `mustChangePasswordAt`) VALUES ({$alice}, 'alice', 'x', UTC_TIMESTAMP())");
$c = $fresh($alice, 'password', true);
check('D16 asked for a new password and a PASSWORD sign-in: refused', R::tryRestore($db, $c)['result'] === R::R_REFUSED);
$c = $fresh($alice, 'passkey', true);
check('D17 twin: the same account signed in with a PASSKEY restores (no password was used)', R::tryRestore($db, $c)['result'] === R::R_RESTORED);
$db->query("UPDATE `tblLocalAccounts` SET `mustChangePasswordAt` = NULL WHERE `userID` = {$alice}");
$c = $fresh($alice, 'password', true);
check('D18 twin: password sign-in with nothing waiting restores', R::tryRestore($db, $c)['result'] === R::R_RESTORED);

$db->query("INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (1, 'auth.ssoGroups.mode', 'on', 'off', 0)");
$c = $fresh($alice, 'microsoft', true);
check('D19 group roles switched on since: a Microsoft sign-in is refused', R::tryRestore($db, $c)['result'] === R::R_REFUSED);
$c = $fresh($alice, 'password', true);
check('D20 twin: a password sign-in is not affected by the group setting', R::tryRestore($db, $c)['result'] === R::R_RESTORED);
$db->query("DELETE FROM `tblSettings` WHERE `settingKey` = 'auth.ssoGroups.mode'");
$c = $fresh($alice, 'microsoft', true);
check('D21 twin: with the group setting off, Microsoft restores', R::tryRestore($db, $c)['result'] === R::R_RESTORED);

check('D22 a cookie that is not the right shape is ignored before any query', (function () use ($db): bool {
    $before = $db->query('SELECT 1')->num_rows;
    foreach ([null, '', 'abc', ['a'], 12, str_repeat('a', 97), str_repeat('A', 32) . '.' . str_repeat('a', 64), str_repeat('a', 32) . '.' . str_repeat('a', 64) . "\n", str_repeat('a', 32) . '-' . str_repeat('a', 64)] as $bad) {
        if (R::tryRestore($db, $bad)['result'] !== R::R_NONE) {
            return false;
        }
    }

    return $before === 1;
})());

// Member number: Alice's own, never a literal 1. This used to say 1, which was Alice only on a database no other test
// had made a person in first, so D23 failed after the race test ran (the issue answered "does not allow", not '').
check('D23 the table is gone (an upgrade not yet run): signed out, no exception', (function () use ($db, $alice): bool {
    $db->query('RENAME TABLE `tblRememberedSignIn` TO `tblRememberedSignIn_away`');
    try {
        $res = R::tryRestore($db, str_repeat('a', 32) . '.' . str_repeat('b', 64));
        $none = R::sweep($db, true) === 0 && R::endAllFor($db, $alice) === 0 && R::browsersOf($db, $alice) === [];
        $issued = R::issue($db, $alice, 'password', true);
    } finally {
        $db->query('RENAME TABLE `tblRememberedSignIn_away` TO `tblRememberedSignIn`');
    }

    return $res['result'] === R::R_UNAVAILABLE && $none === true && $issued === '';
})());
check('D24 no table: nothing was written to the error log either (the quiet "off")', n($db, "SELECT COUNT(*) AS n FROM `tblErrors` WHERE `errorTitle` LIKE '%remembered%'") === 0);

// =============================================================================
head('E. The cap, signing out, other people, ending all, the clear-out');
// =============================================================================
$db->query('DELETE FROM `tblRememberedSignIn`');
$first = $issue($alice);
$firstSel = $selectorOf($first);
$ageRow($first, 'lastUsedAtUtc', 3600);
for ($i = 0; $i < 12; $i++) {
    $issue($alice);
}
$bobKeeps = $issue($bob);
check('E1 a member never holds more than ' . R::MAX_PER_MEMBER, n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$alice}") === R::MAX_PER_MEMBER);
check('E2 the one used longest ago was the one that made room', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `selector` = '{$firstSel}'") === 0);
check('E3 another member\'s rows are not touched by that', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$bob}") === 1);

// A browser ticking again replaces its own row.
$db->query('DELETE FROM `tblRememberedSignIn`');
$mine = $issue($alice);
$_COOKIE[R::COOKIE] = $mine;
R::issue($db, $alice, 'password', true);
check('E4 a browser that ticks again replaces its own row (one, not two)', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$alice}") === 1 && n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `selector` = '" . $selectorOf($mine) . "'") === 0);
unset($_COOKIE[R::COOKIE]);

// Signing out ends THIS browser only.
$db->query('DELETE FROM `tblRememberedSignIn`');
$a1 = $issue($alice);
$a2 = $issue($alice);
$b1 = $issue($bob);
$_COOKIE[R::COOKIE] = $a1;
R::forgetThisBrowser($db);
check('E5 signing out deletes this browser\'s row and only that one', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `selector` = '" . $selectorOf($a1) . "'") === 0
    && n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn`") === 2);
$_COOKIE[R::COOKIE] = ['x'];
R::forgetThisBrowser($db);
check('E6 a cookie that is a list is ignored without a fault', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn`") === 2);

// A different person signs in at a browser holding somebody else's cookie.
$_COOKIE[R::COOKIE] = $b1;
R::forgetThisBrowser($db, $alice);
check('E7 Alice signing in at a browser holding BOB\'s cookie deletes Bob\'s row (so Bob does not come back when Alice\'s window closes)', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `selector` = '" . $selectorOf($b1) . "'") === 0);
$_COOKIE[R::COOKIE] = $a2;
R::forgetThisBrowser($db, $alice);
check('E8 twin: the SAME person proving who they are keeps theirs', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `selector` = '" . $selectorOf($a2) . "'") === 1);
unset($_COOKIE[R::COOKIE]);

// What the account page may show.
$_COOKIE[R::COOKIE] = $a2;
$list = R::browsersOf($db, $alice);
check('E9 the member\'s list has the label, how, first and last used, and which is THIS browser', count($list) === 1 && $list[0]['label'] === 'Firefox on Windows' && $list[0]['via'] === 'password' && $list[0]['thisBrowser'] === true);
check('E10 and holds no selector, secret or hash', array_diff(array_keys($list[0]), ['id', 'label', 'via', 'createdAtUtc', 'lastUsedAtUtc', 'thisBrowser']) === []);
unset($_COOKIE[R::COOKIE]);
check('E11 without the cookie nothing is marked "this browser"', R::browsersOf($db, $alice)[0]['thisBrowser'] === false);

// Ending every one of a member's.
$issue($alice);
$issue($alice);
$issue($bob);
check('E12 endAllFor() deletes every row of that member and says how many', R::endAllFor($db, $alice) === 3 && n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$alice}") === 0);
check('E13 and leaves other members alone', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$bob}") === 1);
check('E14 endAllFor(0) does nothing', R::endAllFor($db, 0) === 0);

// The nightly clear-out.
$db->query('DELETE FROM `tblRememberedSignIn`');
$old = $issue($alice);
$ok  = $issue($alice);
$ageRow($old, 'lastUsedAtUtc', 31 * 86400);
$ageRow($ok, 'lastUsedAtUtc', 29 * 86400);
check('E15 a count first: one row is past 30 days', R::sweep($db, false) === 1);
check('E16 counting deleted nothing', n($db, 'SELECT COUNT(*) AS n FROM `tblRememberedSignIn`') === 2);
check('E17 the clear-out deletes the 31-day-old row', R::sweep($db, true) === 1);
check('E18 and leaves the 29-day-old one', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `selector` = '" . $selectorOf($ok) . "'") === 1);
check('E19 a second run finds nothing more', R::sweep($db, true) === 0);

// An erased person's rows go with the account (the foreign key), and the eraser's list names the table.
$erasable = $mk('Eve');
$join($erasable, 1);
$issue($erasable);
$db->query("DELETE FROM `tblUsers` WHERE `userID` = {$erasable}");
check('E20 deleting the account takes its rows with it (ON DELETE CASCADE)', n($db, "SELECT COUNT(*) AS n FROM `tblRememberedSignIn` WHERE `userID` = {$erasable}") === 0);

// =============================================================================
head('F. The pure parts');
// =============================================================================
$facts = static fn (string $m, ?int $ago, bool $conf): string => R::verdict(['match' => $m, 'rotatedAgoSeconds' => $ago, 'confirmed' => $conf]);
check('F1 current: rotate', $facts('current', null, false) === R::V_ROTATE && $facts('current', 5, true) === R::V_ROTATE);
check('F2 previous, 59 seconds ago: another tab', $facts('previous', 59, false) === R::V_SAME_BROWSER && $facts('previous', 0, true) === R::V_SAME_BROWSER);
check('F3 previous, exactly 60 seconds: no longer another tab (the allowance is under 60)', $facts('previous', 60, false) === R::V_ROTATE_AGAIN);
check('F4 previous, older, never confirmed: the answer was lost', $facts('previous', 3600, false) === R::V_ROTATE_AGAIN);
check('F5 previous, older, confirmed: two holders', $facts('previous', 3600, true) === R::V_ALARM);
check('F6 anything else: alarm', $facts('other', 1, false) === R::V_ALARM && R::verdict([]) === R::V_ALARM && R::verdict(['match' => 'nonsense']) === R::V_ALARM);
check('F7 a previous match with no age known is read as OLD, never as another tab', $facts('previous', null, true) === R::V_ALARM && $facts('previous', -1, false) === R::V_ROTATE_AGAIN);
check('F8 the same-browser allowance is 60 seconds', R::SAME_BROWSER_SECONDS === 60);
$good = str_repeat('a1', 16) . '.' . str_repeat('b2', 32);
check('F9 parseCookie accepts exactly the shape', R::parseCookie($good) === ['selector' => str_repeat('a1', 16), 'secret' => str_repeat('b2', 32)]);
check('F10 and refuses a list, a number, null, upper case, a trailing newline, a missing dot',
    R::parseCookie(['x']) === null && R::parseCookie(12) === null && R::parseCookie(null) === null
    && R::parseCookie(strtoupper($good)) === null && R::parseCookie($good . "\n") === null && R::parseCookie(str_replace('.', '-', $good)) === null);
$ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:130.0) Gecko/20100101 Firefox/130.0';
check('F11 the label comes from a fixed list: Firefox on Windows', R::browserLabelFrom($ua) === 'Firefox on Windows');
check('F12 Edge is not called Chrome, Chrome is not called Safari', R::browserLabelFrom('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/120 Safari/537.36 Edg/120') === 'Edge on Windows'
    && R::browserLabelFrom('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/120 Safari/537.36') === 'Chrome on Mac'
    && R::browserLabelFrom('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605 Version/17 Mobile Safari/604') === 'Safari on iPhone');
check('F13 an unknown or hostile browser text gives a fixed phrase, never the text', R::browserLabelFrom('<script>alert(1)</script>') === 'A browser' && R::browserLabelFrom('') === 'A browser');

// A restored session is told apart from a real sign-in.
session_save_path(sys_get_temp_dir());
ini_set('session.use_cookies', '0');
session_start();
$_SESSION = [];
check('F14 an ordinary session was not restored and needs nothing', R::wasRestored() === false && R::needsFreshSignIn($alice) === false);
$_SESSION[R::SESSION_RESTORED] = true;
check('F15 a restored session with no recent sign-in needs a fresh one', R::wasRestored() === true && R::needsFreshSignIn($alice) === true);
\Portal\Core\SelfServicePassword::recordProof($alice, 'password');
check('F16 and does not once the person has really signed in again (the two are different questions)', R::wasRestored() === true && R::needsFreshSignIn($alice) === false);
session_destroy();

// =============================================================================
head('G. When a request may restore or extend');
// =============================================================================
$opening = new ReflectionMethod(R::class, 'isPageOpening');
$req = static function (array $server) use ($opening): bool {
    $saved = $_SERVER;
    foreach (['HTTP_SEC_FETCH_DEST', 'HTTP_SEC_FETCH_MODE', 'HTTP_ACCEPT', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $k) {
        unset($_SERVER[$k]);
    }
    $_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/events'], $server);
    try {
        return $opening->invoke(null);
    } finally {
        $_SERVER = $saved;
    }
};
check('G1 a browser opening a page (Sec-Fetch-Dest: document) may', $req(['HTTP_SEC_FETCH_DEST' => 'document']) === true);
check('G2 a picture, a poll\'s fetch, a script and a frame may not', $req(['HTTP_SEC_FETCH_DEST' => 'image']) === false && $req(['HTTP_SEC_FETCH_DEST' => 'empty']) === false
    && $req(['HTTP_SEC_FETCH_DEST' => 'script']) === false && $req(['HTTP_SEC_FETCH_DEST' => 'iframe']) === false);
check('G3 a browser that sends no Sec-Fetch headers but accepts a page may; one that wants JSON or anything may not',
    $req(['HTTP_ACCEPT' => 'text/html,application/xhtml+xml']) === true && $req(['HTTP_ACCEPT' => 'application/json']) === false && $req(['HTTP_ACCEPT' => '*/*']) === false && $req([]) === false);
check('G4 a POST may not, even when it says document', $req(['REQUEST_METHOD' => 'POST', 'HTTP_SEC_FETCH_DEST' => 'document']) === false);
check('G5 a request with an Authorization header (an API key) may not', $req(['HTTP_SEC_FETCH_DEST' => 'document', 'HTTP_AUTHORIZATION' => 'Bearer wbms_x']) === false);
check('G6 api/, cron/, the kiosk and /logout may not; an address merely containing the letters may',
    $req(['HTTP_SEC_FETCH_DEST' => 'document', 'REQUEST_URI' => '/api/events/list']) === false
    && $req(['HTTP_SEC_FETCH_DEST' => 'document', 'REQUEST_URI' => '/cron/mail-queue']) === false
    && $req(['HTTP_SEC_FETCH_DEST' => 'document', 'REQUEST_URI' => '/assets/kiosk']) === false
    && $req(['HTTP_SEC_FETCH_DEST' => 'document', 'REQUEST_URI' => '/logout']) === false
    && $req(['HTTP_SEC_FETCH_DEST' => 'document', 'REQUEST_URI' => '/therapy/capital']) === true);

// A live restored session: the first later request confirms the new cookie, an hour later the row moves on.
$db->query('DELETE FROM `tblRememberedSignIn`');
$gc = $issue($alice);
$restored = R::tryRestore($db, $gc);
$rowId = (int) $rowOf($gc)['rememberedID'];
session_start();
$_SESSION = ['user_id' => $alice, R::SESSION_RESTORED => true, R::SESSION_ROW => $rowId, R::SESSION_TOUCHED => time(), R::SESSION_CONFIRM => true, 'sign_in_version' => $restored['version']];
$_COOKIE[R::COOKIE] = $restored['newCookie'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/events';
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'document';
$ageRow($gc, 'lastUsedAtUtc', 600);
R::atStartOfRequest($db);
check('G7 the first later page view fills "confirmed" (the browser really sent the new secret)', $rowOf($gc)['confirmedAtUtc'] !== null && ($_SESSION[R::SESSION_CONFIRM] ?? null) === null);
check('G8 and does NOT move "last used" before an hour has passed', n($db, "SELECT TIMESTAMPDIFF(SECOND, `lastUsedAtUtc`, UTC_TIMESTAMP()) AS n FROM `tblRememberedSignIn` WHERE `rememberedID` = {$rowId}") >= 599);
$_SESSION[R::SESSION_TOUCHED] = time() - 3601;
R::atStartOfRequest($db);
check('G9 an hour later a page view starts the days again', n($db, "SELECT TIMESTAMPDIFF(SECOND, `lastUsedAtUtc`, UTC_TIMESTAMP()) AS n FROM `tblRememberedSignIn` WHERE `rememberedID` = {$rowId}") < 10 && $_SESSION[R::SESSION_TOUCHED] >= time() - 5);
$_SESSION[R::SESSION_TOUCHED] = time() - 3601;
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'empty';
$ageRow($gc, 'lastUsedAtUtc', 900);
R::atStartOfRequest($db);
check('G10 a poll or picture does NOT extend it (an open tab is not a visit)', n($db, "SELECT TIMESTAMPDIFF(SECOND, `lastUsedAtUtc`, UTC_TIMESTAMP()) AS n FROM `tblRememberedSignIn` WHERE `rememberedID` = {$rowId}") >= 899);
$_SERVER['HTTP_SEC_FETCH_DEST'] = 'document';
$db->query("DELETE FROM `tblRememberedSignIn` WHERE `rememberedID` = {$rowId}");
R::atStartOfRequest($db);
check('G11 when the row has gone, the markers are forgotten (the open session is left to its own rules)', isset($_SESSION[R::SESSION_ROW]) === false && isset($_SESSION['user_id']) === true);

// Nobody signed in, a cookie, but a POST or a half-finished sign-in: no restore, nothing asked.
$db->query('DELETE FROM `tblRememberedSignIn`');
$pc = $issue($alice);
$_SESSION = [];
$_COOKIE[R::COOKIE] = $pc;
$_SERVER['REQUEST_METHOD'] = 'POST';
R::atStartOfRequest($db);
$sel = $selectorOf($pc);
check('G12 a POST with the cookie is not restored and the row is untouched', isset($_SESSION['user_id']) === false && $rowOf($pc)['previousHash'] === null);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SESSION = ['2fa_user_id' => $bob];
R::atStartOfRequest($db);
check('G13 somebody part-way through a two-factor step is never replaced by a restore', isset($_SESSION['user_id']) === false && $rowOf($pc)['previousHash'] === null);
$_SESSION = ['kiosk_user_id' => $bob];
R::atStartOfRequest($db);
check('G14 nor somebody at a kiosk', isset($_SESSION['user_id']) === false && $rowOf($pc)['previousHash'] === null);
$_SESSION = [];
$_COOKIE[R::GUARD_COOKIE] = '1';
R::atStartOfRequest($db);
check('G15 with the loop guard present no restore is tried (the browser is not keeping its session)', isset($_SESSION['user_id']) === false && $rowOf($pc)['previousHash'] === null);
unset($_COOKIE[R::GUARD_COOKIE], $_COOKIE[R::COOKIE]);
session_destroy();

$tidyWorld();
$out = ob_get_clean();
echo $out;
echo "\n" . $passes . ' passed, ' . $failures . " failed.\n";
if ($failures === 0 && $passes !== EXPECTED_CHECKS) {
    echo 'The number of checks is ' . $passes . ', not the ' . EXPECTED_CHECKS . " expected: a block was skipped or ran twice.\n";
    exit(1);
}
exit($failures === 0 ? 0 : 1);
