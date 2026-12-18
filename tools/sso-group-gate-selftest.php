<?php
// Path: tools/sso-group-gate-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Self-test — "only people in these Microsoft groups may sign in" 🚪
 * -----------------------------------------------------------------------------
 * Proves `Portal\Core\SsoGroupGate` against a real database: the decision
 * table (including every way the answer cannot be read, which must REFUSE),
 * the list's own rules (no empty list switched on, the last group kept while
 * it is on, one organisation's list never read for another), the log's
 * numbers-only words, the settings editor's refusal, and — read as text with
 * PHP's tokeniser — that `Auth::callbackMS365()` asks the gate after the
 * token is verified and before any account is looked up, and that the Google
 * callback does not pretend to. Section E plants faults in a copy of the class
 * and in Auth.php; each must turn the suite red (exit 1).
 *
 * Needs a database whose name starts with selftest_ (loaded from
 * web/_sql/full_schema.sql). Usage:
 *   SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=… php tools/sso-group-gate-selftest.php
 *
 * What it cannot show: a real Microsoft round trip.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

const EXPECTED_CHECKS = 119;   // the full run; a different number means a case was lost
$planting = getenv('SSOGG_PLANT_RUN') === '1';
$coreDir  = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core';
if (defined('PORTAL_CORE') === false) {
    define('PORTAL_CORE', $coreDir);
}
if (defined('PORTAL_ROOT') === false) {
    define('PORTAL_ROOT', dirname($coreDir));
}
$classFile = getenv('SSOGG_CLASS_FILE');   // a mutated SsoGroupGate.php, if any
if ($classFile !== false && $classFile !== '') {
    require $classFile;
}
$authFile = getenv('SSOGG_AUTH_FILE');     // a mutated Auth.php, read as TEXT only
$authFile = ($authFile !== false && $authFile !== '') ? $authFile : $coreDir . DIRECTORY_SEPARATOR . 'Auth.php';
spl_autoload_register(static function (string $class) use ($coreDir): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $coreDir . DIRECTORY_SEPARATOR . substr($class, 12) . '.php';
        if (is_file($file) === true) {
            require $file;
        }
    }
});

use Portal\Core\SsoGroupGate;
use Portal\Core\SsoGroupRoles;

$passed = 0;
$failed = 0;
function check(string $what, bool $ok, string $saw = ''): void
{
    global $passed, $failed, $planting;
    if ($ok === true) {
        $passed++;
        if ($planting === false) {
            echo "  ok    $what\n";
        }

        return;
    }
    $failed++;
    echo "  FAIL  $what\n" . ($saw !== '' ? "        saw: $saw\n" : '');
}

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_[a-z0-9_]+$/', $dbName) !== 1) {
    fwrite(STDERR, "REFUSED: set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '$dbName'). This test writes rows.\n");
    exit(2);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysqli = new mysqli(
        getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
        getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
        getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
        $dbName,
        getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "REFUSED: could not reach the database ($dbName).\n");
    exit(2);
}
$GLOBALS['mysqli'] = $mysqli;
$db = $mysqli;

function one(mysqli $db, string $sql): string
{
    $r = $db->query($sql);
    $row = $r === false ? null : $r->fetch_row();

    return $row === null ? '' : (string) $row[0];
}

const SITE1 = 1;
const SITE2 = 9831;
const U_ADMIN = 983001;
const U_ERASE = 983002;
const G1 = '1111111a-1111-4111-8111-11111111111b';   // letters in it, so capitals differ
const G2 = '2222222c-2222-4222-8222-22222222222d';
const G3 = '33333333-3333-4333-8333-333333333333';
const TENANT = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

function cleanup(mysqli $db): void
{
    try {
        $db->query('RENAME TABLE `selftest_gate_parked` TO `tblSsoGroupAllow`');
    } catch (\Throwable $e) {
    }
    foreach (['tblActivityLogs'] as $t) {
        try {
            $db->query("DELETE FROM `$t` WHERE userID BETWEEN 983001 AND 983099 OR activityType LIKE 'SsoGroupGate%'");
        } catch (\Throwable $e) {
        }
    }
    $db->query('DELETE FROM tblSsoGroupAllow WHERE siteID IN (' . SITE1 . ',' . SITE2 . ')');
    $db->query("DELETE FROM tblSettings WHERE siteID IN (" . SITE1 . "," . SITE2 . ") AND settingKey = 'auth.sso.groupGate.enabled'");
    $db->query('DELETE FROM tblSites WHERE siteID = ' . SITE2);
    $db->query('DELETE FROM tblUsers WHERE userID BETWEEN 983001 AND 983099');
}
register_shutdown_function(static function () use ($db): void {
    try {
        cleanup($db);
    } catch (\Throwable $e) {
    }
});
cleanup($db);
$db->query("INSERT INTO tblSites (siteID, siteName, siteKey) VALUES (" . SITE2 . ", 'Second', 'selftest-gate-second')");
foreach ([U_ADMIN, U_ERASE] as $u) {
    $db->query("INSERT INTO tblUsers (userID, emailAddress, fullName) VALUES ($u, 'u$u@selftest.invalid', 'Test $u')");
}

/** A verified-token payload for the test directory. @return array<string,mixed> */
$tok = static fn (array $extra = [], string $tid = TENANT): array => array_merge(['tid' => $tid, 'sub' => 'x', 'preferred_username' => 'x@selftest.invalid'], $extra);
$on = static function (int $site, bool $v) use ($db): void {
    $val = $v === true ? '1' : '0';
    $db->query("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES ($site, '" . SsoGroupGate::SETTING_ENABLED . "', '$val', '0', 0) ON DUPLICATE KEY UPDATE settingValue = '$val'");
};
$decide = static fn (array $payload, int $site = SITE1, string $tenant = TENANT): array => SsoGroupGate::decide($GLOBALS['mysqli'], $site, $payload, $tenant);

// =============================================================================
// A. The decision table
// =============================================================================
$r = $decide($tok(['groups' => [G1]]));
check('A: off (no row at all) lets everybody through', $r['allowed'] === true && $r['reason'] === 'off', json_encode($r));
$r = $decide($tok());
check('A: off lets a token with no groups through too', $r['allowed'] === true);

$on(SITE1, true);
$r = $decide($tok(['groups' => [G1]]));
check('A: on with an EMPTY list refuses everybody', $r['allowed'] === false && $r['reason'] === 'empty_list', json_encode($r));

check('B: a group is added', SsoGroupGate::addGroup($db, SITE1, G1, 'Portal users', U_ADMIN)['ok'] === true);
$r = $decide($tok(['groups' => [G1]]));
check('A: on, in a listed group: let in', $r['allowed'] === true && $r['reason'] === 'member', json_encode($r));
$r = $decide($tok(['groups' => [G2, G1, G3]]));
check('A: on, in a listed group among others: let in', $r['allowed'] === true);
$r = $decide($tok(['groups' => [strtoupper(G1)]]));
check('A: on, the token\'s group written in capitals still matches', $r['allowed'] === true, json_encode($r));
$r = $decide($tok(['groups' => [G2]]));
check('A: on, in other groups only: REFUSED', $r['allowed'] === false && $r['reason'] === 'not_member', json_encode($r));
$r = $decide($tok(['groups' => []]));
check('A: on, in no groups at all: REFUSED', $r['allowed'] === false && $r['reason'] === 'not_member', json_encode($r));
$r = $decide($tok());
check('A: on, no groups claim: REFUSED (fails closed)', $r['allowed'] === false && $r['reason'] === 'no_information' && $r['claimState'] === 'absent', json_encode($r));
$r = $decide($tok(['_claim_names' => ['groups' => 'src1'], 'groups' => [G1]]));
check('A: on, the over-200 pointer: REFUSED even though a list is also present', $r['allowed'] === false && $r['claimState'] === 'overage', json_encode($r));
$r = $decide($tok(['hasgroups' => true]));
check('A: on, "hasgroups": REFUSED', $r['allowed'] === false && $r['claimState'] === 'overage', json_encode($r));
$r = $decide($tok(['groups' => [G1, 'not-a-guid']]));
check('A: on, one malformed entry in the list: REFUSED', $r['allowed'] === false && $r['claimState'] === 'malformed', json_encode($r));
$r = $decide($tok(['groups' => [G1, 7]]));
check('A: on, a non-text entry: REFUSED', $r['allowed'] === false && $r['claimState'] === 'malformed', json_encode($r));
$r = $decide($tok(['groups' => G1]));
check('A: on, "groups" that is not a list: REFUSED', $r['allowed'] === false, json_encode($r));
$r = $decide($tok(['groups' => [G1]], 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'));
check('A: on, a token from a different tenant: REFUSED', $r['allowed'] === false && $r['claimState'] === 'untrusted_tenant', json_encode($r));
$r = $decide($tok(['groups' => [G1]]), SITE1, 'common');
check('A: on, a portal set to "common" instead of one tenant: REFUSED', $r['allowed'] === false && $r['claimState'] === 'untrusted_tenant', json_encode($r));
$r = $decide($tok(['groups' => [G1]]), SITE1, '');
check('A: on, no tenant set: REFUSED', $r['allowed'] === false, json_encode($r));

// One organisation's list is never read for another.
SsoGroupGate::addGroup($db, SITE2, G3, 'Other org', U_ADMIN);
$r = $decide($tok(['groups' => [G3]]));
check('A: a group listed only in ANOTHER organisation does not let anybody into this one', $r['allowed'] === false && $r['reason'] === 'not_member', json_encode($r));
$r = $decide($tok(['groups' => [G3]]), SITE2);
check('A: ...and organisation 2 is off, so it lets them through', $r['allowed'] === true && $r['reason'] === 'off', json_encode($r));
$on(SITE2, true);
$r = $decide($tok(['groups' => [G3]]), SITE2);
check('A: ...and on, organisation 2 judges by its own list', $r['allowed'] === true && $r['reason'] === 'member', json_encode($r));
$on(SITE2, false);
$r = $decide($tok(['groups' => [G1]]));
check('A: switching organisation 2 off changed nothing here', $r['allowed'] === true && $r['reason'] === 'member');

// An unreadable list REFUSES.
$db->query('RENAME TABLE `tblSsoGroupAllow` TO `selftest_gate_parked`');
$r = $decide($tok(['groups' => [G1]]));
$db->query('RENAME TABLE `selftest_gate_parked` TO `tblSsoGroupAllow`');
check('A: on, the list cannot be read at all: REFUSED, not let through', $r['allowed'] === false && $r['reason'] === 'unreadable', json_encode($r));

// =============================================================================
// B. Saving a group
// =============================================================================
check('B: not a group ID', SsoGroupGate::addGroup($db, SITE1, 'Finance team', '', U_ADMIN)['ok'] === false);
check('B: a group ID with trailing text', SsoGroupGate::addGroup($db, SITE1, G2 . ' extra', '', U_ADMIN)['ok'] === false);
check('B: the same group twice is refused with words', ($d = SsoGroupGate::addGroup($db, SITE1, G1, '', U_ADMIN))['ok'] === false && str_contains($d['why'], 'already on the list') === true, json_encode($d));
check('B: the same group in capitals is the same group', SsoGroupGate::addGroup($db, SITE1, strtoupper(G1), '', U_ADMIN)['ok'] === false);
check('B: a group typed with capitals and spaces is stored lower-case, trimmed', SsoGroupGate::addGroup($db, SITE1, '  ' . strtoupper(G2) . ' ', "A\nB\x07" . str_repeat('x', 200), U_ADMIN)['ok'] === true
    && one($db, "SELECT groupKey FROM tblSsoGroupAllow WHERE siteID = 1 AND groupKey = '" . G2 . "'") === G2);
$label = one($db, "SELECT groupLabel FROM tblSsoGroupAllow WHERE siteID = 1 AND groupKey = '" . G2 . "'");
check('B: its label has no control characters and is at most 100 long', preg_match('/[\x00-\x1F]/', $label) === 0 && mb_strlen($label) <= 100, $label);
$r = $decide($tok(['groups' => [G2]]));
check('B: the capitals-typed group then matches a token (the point of lower-casing)', $r['allowed'] === true, json_encode($r));
$db->query('DELETE FROM tblSsoGroupAllow WHERE siteID = 1');
$mass = $db->prepare("INSERT INTO tblSsoGroupAllow (siteID, provider, groupKey) VALUES (1, 'ms365', ?)");
for ($i = 0; $i < SsoGroupGate::MAX_GROUPS; $i++) {
    $k = sprintf('00000000-0000-4000-8000-%012d', $i);
    $mass->bind_param('s', $k);
    $mass->execute();
}
$mass->close();
check('B: the 201st group is refused', ($d = SsoGroupGate::addGroup($db, SITE1, G1, '', U_ADMIN))['ok'] === false && str_contains($d['why'], '200') === true, json_encode($d));
$db->query('DELETE FROM tblSsoGroupAllow WHERE siteID = 1');
SsoGroupGate::addGroup($db, SITE1, G1, 'Portal users', U_ADMIN);

// =============================================================================
// C. Removing a group, and the switch
// =============================================================================
check('C: the last group cannot be removed while the list is on', ($d = SsoGroupGate::removeGroup($db, SITE1, (int) one($db, 'SELECT allowID FROM tblSsoGroupAllow WHERE siteID = 1 LIMIT 1'), U_ADMIN))['ok'] === false && str_contains($d['why'], 'last group') === true, json_encode($d));
check('C: ...and it is still there', one($db, 'SELECT COUNT(*) FROM tblSsoGroupAllow WHERE siteID = 1') === '1');
SsoGroupGate::addGroup($db, SITE1, G2, '', U_ADMIN);
$other = (int) one($db, "SELECT allowID FROM tblSsoGroupAllow WHERE siteID = 1 AND groupKey = '" . G2 . "'");
check('C: a number that does not exist is refused with words', ($d = SsoGroupGate::removeGroup($db, SITE1, 999999999, U_ADMIN))['ok'] === false && str_contains($d['why'], 'not on this organisation') === true, json_encode($d));
check('C: with two groups, one can be removed while on', SsoGroupGate::removeGroup($db, SITE1, $other, U_ADMIN)['ok'] === true);
$mine = (int) one($db, 'SELECT allowID FROM tblSsoGroupAllow WHERE siteID = 1 LIMIT 1');
check('C: an administrator of ANOTHER organisation cannot remove this one\'s group by number', SsoGroupGate::removeGroup($db, SITE2, $mine, U_ADMIN)['ok'] === false && one($db, 'SELECT COUNT(*) FROM tblSsoGroupAllow WHERE siteID = 1') === '1');
check('C: switching off first, the last group can then go', SsoGroupGate::setEnabled($db, SITE1, false, U_ADMIN)['ok'] === true && SsoGroupGate::removeGroup($db, SITE1, $mine, U_ADMIN)['ok'] === true);
check('C: the list cannot be switched ON with no group on it', ($d = SsoGroupGate::setEnabled($db, SITE1, true, U_ADMIN))['ok'] === false && str_contains($d['why'], 'at least one group') === true
    && SsoGroupGate::isOn($db, SITE1) === false, json_encode($d));
SsoGroupGate::addGroup($db, SITE1, G1, '', U_ADMIN);
check('C: with a group on it, it can be switched on', SsoGroupGate::setEnabled($db, SITE1, true, U_ADMIN)['ok'] === true && SsoGroupGate::isOn($db, SITE1) === true);
check('C: a stored value that is not plainly 1 means off', (function () use ($db): bool {
    $db->query("UPDATE tblSettings SET settingValue = 'yes' WHERE siteID = 1 AND settingKey = 'auth.sso.groupGate.enabled'");
    $r = SsoGroupGate::decide($db, SITE1, ['tid' => TENANT], TENANT);
    $db->query("UPDATE tblSettings SET settingValue = '1' WHERE siteID = 1 AND settingKey = 'auth.sso.groupGate.enabled'");

    return $r['reason'] === 'off';
})());

// A sign-in is judged in EVERY organisation the account belongs to (the address is organisation 1's).
$db->query('DELETE FROM tblUserSites WHERE userID = ' . U_ADMIN);
$db->query('INSERT INTO tblUserSites (userID, siteID, isActive) VALUES (' . U_ADMIN . ', ' . SITE1 . ', 1), (' . U_ADMIN . ', ' . SITE2 . ', 1)');
$on(SITE1, false);
$on(SITE2, true);   // organisation 2 lists G3 only
$multi = static fn (array $groups, int $user): array => SsoGroupGate::decideForSignIn($GLOBALS['mysqli'], SITE1, $user, $tok(['groups' => $groups]), TENANT);
$r = $multi([G1], U_ADMIN);
check('A2: the address\'s organisation is off, but the account belongs to another that is on and lists none of their groups: REFUSED', $r['allowed'] === false && $r['siteID'] === SITE2 && $r['reason'] === 'not_member', json_encode($r));
$r = $multi([G3], U_ADMIN);
$on(SITE1, true);   // the address's organisation is ON and lists G1 only; the account is in organisation 2 alone
$db->query('DELETE FROM tblUserSites WHERE userID = ' . U_ADMIN . ' AND siteID = ' . SITE1);
check('A2: an account that belongs only to organisation 2 is NOT judged by organisation 1\'s list (the address\'s), only by its own', $multi([G3], U_ADMIN)['allowed'] === true && $multi([G1], U_ADMIN)['allowed'] === false);
$db->query('INSERT INTO tblUserSites (userID, siteID, isActive) VALUES (' . U_ADMIN . ', ' . SITE1 . ', 1)');
$on(SITE1, false);
check('A2: in organisation 2\'s listed group: let in', $r['allowed'] === true, json_encode($r));
$r = $multi([G1], 0);
$on(SITE1, true);   // organisation 1 lists G1; a newcomer or an account with no membership is judged by it
check('A2: a newcomer (no account) in none of the address\'s organisation\'s groups is REFUSED by it', ($d = $multi([G2], 0))['allowed'] === false && $d['siteID'] === SITE1 && $d['reason'] === 'not_member', json_encode($d));
check('A2: ...and let in when in its group', $multi([G1], 0)['allowed'] === true);
$db->query('UPDATE tblUserSites SET isActive = 0 WHERE userID = ' . U_ADMIN);
check('A2: an account with no active membership is judged by the address\'s organisation too: REFUSED', $multi([G2], U_ADMIN)['allowed'] === false);
$db->query('UPDATE tblUserSites SET isActive = 1 WHERE userID = ' . U_ADMIN);
$db->query('UPDATE tblSites SET isActive = 0 WHERE siteID = ' . SITE2);
$on(SITE1, false);
check('A2: a switched-off ORGANISATION whose list is on does not judge its members', $multi([G1], U_ADMIN)['allowed'] === true);
$db->query('UPDATE tblSites SET isActive = 1 WHERE siteID = ' . SITE2);
$on(SITE1, false);
check('A2: with no account found (a newcomer) only the address\'s organisation is judged', $r['allowed'] === true && $r['siteID'] === SITE1, json_encode($r));
$db->query('UPDATE tblUserSites SET isActive = 0 WHERE userID = ' . U_ADMIN . ' AND siteID = ' . SITE2);
check('A2: a switched-off membership of an organisation that is on is not judged', $multi([G1], U_ADMIN)['allowed'] === true);
$db->query('UPDATE tblUserSites SET isActive = 1 WHERE userID = ' . U_ADMIN . ' AND siteID = ' . SITE2);
$on(SITE1, true);   // both on: organisation 1 lists G1, organisation 2 lists G3
check('A2: both on: in only one organisation\'s group is REFUSED by the other', $multi([G1], U_ADMIN)['allowed'] === false && $multi([G3], U_ADMIN)['allowed'] === false);
check('A2: both on: in a group of each is let in', $multi([G1, G3], U_ADMIN)['allowed'] === true);
$on(SITE2, false);
$db->query('DELETE FROM tblUserSites WHERE userID = ' . U_ADMIN);

// =============================================================================
// D. What is recorded, and the settings editor
// =============================================================================
$db->query("DELETE FROM tblActivityLogs WHERE activityType LIKE 'SsoGroupGate%'");
SsoGroupGate::recordRefusal(['allowed' => false, 'reason' => 'not_member', 'claimState' => 'groups', 'siteID' => SITE1]);
SsoGroupGate::recordRefusal(['allowed' => false, 'reason' => 'no_information', 'claimState' => 'overage', 'siteID' => SITE1]);
SsoGroupGate::addGroup($db, SITE1, G3, 'Name with e-mail a@b.invalid', U_ADMIN);
$bad = 0;
$rows = $db->query("SELECT activityDescription FROM tblActivityLogs WHERE activityType LIKE 'SsoGroupGate%'")->fetch_all(MYSQLI_NUM);
foreach ($rows as [$text]) {
    if (preg_match('/^(A Microsoft sign-in was refused by a sign-in group list: [a-z_]+( \([a-z_]+\))?|A group was (added to|removed from) the sign-in group list in organisation #\d+|The sign-in group list was switched (on|off) in organisation #\d+)$/', (string) $text) !== 1) {
        $bad++;
    }
}
check('D: every record is numbers and fixed words only (' . count($rows) . ' read)', $bad === 0 && count($rows) >= 3, (string) $bad);
check('D: a refusal record names no group, address or person', count(array_filter($rows, static fn (array $r): bool => preg_match('/@|[0-9a-f]{8}-/', (string) $r[0]) === 1)) === 0);
check('D: the general settings editor refuses the switch (either capitals), and still refuses nothing it should not', SsoGroupRoles::lockedInGeneralEditor('auth.sso.groupGate.enabled') === true
    && SsoGroupRoles::lockedInGeneralEditor('AUTH.sso.GroupGate.Enabled') === true && SsoGroupRoles::lockedInGeneralEditor('auth.sso.groupGate.other') === false);

// An erasure of the administrator who added a group keeps the list.
SsoGroupGate::addGroup($db, SITE1, G2, '', U_ERASE);
$db->query('DELETE FROM tblActivityLogs WHERE userID = ' . U_ERASE);
$db->query('DELETE FROM tblUsers WHERE userID = ' . U_ERASE);
check('D: erasing the person who added a group keeps the group, with nobody named', one($db, "SELECT COUNT(*) FROM tblSsoGroupAllow WHERE groupKey = '" . G2 . "' AND createdByID IS NULL") === '1');

// =============================================================================
// F. Where it sits (read as text, comments removed)
// =============================================================================
$code = static function (string $file): array {
    $tokens = token_get_all((string) file_get_contents($file));

    return array_values(array_filter($tokens, static fn ($t): bool => is_array($t) === false || in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true) === false));
};
$text = static function (array $tokens): string {
    $o = '';
    foreach ($tokens as $t) {
        $o .= is_array($t) === true ? $t[1] . ' ' : $t . ' ';
    }

    return $o;
};
$src = $text($code($authFile));
$ms  = (int) strpos($src, 'function callbackMS365');
$go  = (int) strpos($src, 'function callbackGoogle');
$msBody = $go > $ms ? substr($src, $ms, $go - $ms) : substr($src, $ms);
$goBody = $go > $ms ? substr($src, $go) : substr($src, $go, $ms - $go);
$pGate  = strpos($msBody, 'SsoGroupGate :: decideForSignIn (');
$pFind  = strpos($msBody, 'self :: linkingFor (');
check('F: the Microsoft callback asks the gate', $pGate !== false);
check('F: ...before anything can link, create or sign in', $pGate !== false && $pFind !== false && $pGate < $pFind);
check('F: ...and the answer is acted on (a refusal ends the sign-in with the list\'s own words, as a 403)', $pGate !== false && preg_match('/if \( \$groupGate \[ \'allowed\' \] !== true \) \{ SsoGroupGate :: recordRefusal \( \$groupGate \) ; self :: oauthError \( SsoSignInProblem :: GROUP_REQUIRED , \'Microsoft\' , 403 \) ; \}/', $msBody) === 1);
check('F: nothing before the gate in that callback signs in, links or creates', $pGate !== false && preg_match('/beginSessionFor|createUser|linkAccount/', substr($msBody, 0, (int) $pGate)) === 0);
check('F: it judges the account the sign-in will reach, not only the address\'s organisation', preg_match('/decideForSignIn \( \$mysqli , Site :: id \( \) , \$gateCandidate \?\? 0 , \$payload/', $msBody) === 1);
check('F: the account is looked for by link THEN by e-mail, exactly as the sign-in itself does', strpos($msBody, '$gateCandidate = self :: findUserByLink ( \'ms365\' , $sub !== \'\' ? $sub : $email , $mysqli ) ?? self :: findUserByEmail ( $email , $mysqli ) ;') !== false);
check('F: the Google callback does not claim to apply it (Google sends no groups)', str_contains($goBody, 'SsoGroupGate') === false);

echo "\n";
// =============================================================================
// E. Planted faults, each in a copy; each must turn the suite red
// =============================================================================
if ($planting === false) {
    $plants = [
        'a person in no listed group is let in'      => ['SsoGroupGate', ["'allowed' => false, 'reason' => self::REASON_NOT_MEMBER", "'allowed' => true, 'reason' => self::REASON_NOT_MEMBER"]],
        'no groups information is let in'            => ['SsoGroupGate', ["'allowed' => false, 'reason' => self::REASON_NO_INFORMATION", "'allowed' => true, 'reason' => self::REASON_NO_INFORMATION"]],
        'an empty list lets everybody in'            => ['SsoGroupGate', ["'allowed' => false, 'reason' => self::REASON_EMPTY_LIST", "'allowed' => true, 'reason' => self::REASON_EMPTY_LIST"]],
        'an unreadable list lets everybody in'       => ['SsoGroupGate', ["return ['allowed' => false, 'reason' => self::REASON_UNREADABLE, 'claimState' => '', 'siteID' => \$siteId];", "return ['allowed' => true, 'reason' => self::REASON_UNREADABLE, 'claimState' => '', 'siteID' => \$siteId];"]],
        'the switch is ignored'                      => ['SsoGroupGate', ["if (self::settingIsOn(\$db, \$siteId) === false) {\n                return ['allowed' => true, 'reason' => self::REASON_OFF", "if (true) {\n                return ['allowed' => true, 'reason' => self::REASON_OFF"]],
        'another organisation\'s list is read'       => ['SsoGroupGate', ["WHERE `siteID` = ? AND `provider` = ? ORDER BY `allowID`'", "WHERE `siteID` <> ? AND `provider` = ? ORDER BY `allowID`'"]],
        'the last group may go while on'             => ['SsoGroupGate', ["=== true && self::count(\$db, \$siteId) <= 1) {", "=== true && false) {"]],
        'the list may be switched on while empty'    => ['SsoGroupGate', ["if (\$on === true && self::count(\$db, \$siteId) < 1) {", "if (false) {"]],
        'a group is stored as typed (capitals)'      => ['SsoGroupGate', ["\$key = SsoGroupRoles::normaliseGroupId(\$groupKey);", "\$key = trim(\$groupKey);"]],
        'a group of another organisation can be removed' => ['SsoGroupGate', ["'DELETE FROM `tblSsoGroupAllow` WHERE `allowID` = ? AND `siteID` = ?'", "'DELETE FROM `tblSsoGroupAllow` WHERE `allowID` = ? AND `siteID` >= 0'"]],
        'the 200 limit is gone'                      => ['SsoGroupGate', ["if (\$count >= self::MAX_GROUPS) {", "if (false) {"]],
        'only the address\'s organisation is judged' => ['SsoGroupGate', ["\$sites[(int) \$row[0]] = true;", "\$ignored = true;"]],
        'a newcomer is not judged anywhere'          => ['SsoGroupGate', ["if (\$sites === []) {\n            \$sites[\$addressSiteId] = true;\n        }", ""]],
        'a switched-off organisation still judges'   => ['SsoGroupGate', [" AND s.`isActive` = 1'", "'"]],
        'the account is not looked for'              => ['Auth', ["\$gateCandidate ?? 0, \$payload", "0, \$payload"]],
        'the e-mail fallback of the account lookup is gone' => ['Auth', ["?? self::findUserByEmail(\$email, \$mysqli);\n        \$groupGate", ";\n        \$groupGate"]],
        'the gate is not acted on'                   => ['Auth', ["if (\$groupGate['allowed'] !== true) {", "if (false) {"]],
        'the refusal says something else'            => ['Auth', ["self::oauthError(SsoSignInProblem::GROUP_REQUIRED, 'Microsoft', 403);", "self::oauthError(SsoSignInProblem::DOMAIN, 'Microsoft', 403);"]],
        'the gate is never asked'                    => ['Auth', ["\$groupGate = SsoGroupGate::decideForSignIn(\$mysqli, Site::id(), \$gateCandidate ?? 0, \$payload, (string) \$tenantId);", "\$groupGate = ['allowed' => true];"]],
    ];
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ssogg_plants_' . bin2hex(random_bytes(4));
    mkdir($tmpDir, 0700);
    foreach ($plants as $name => [$target, $pair]) {
        $mutant = (string) file_get_contents($coreDir . DIRECTORY_SEPARATOR . $target . '.php');
        $applied = substr_count($mutant, $pair[0]) === 1;
        check("E: plant applies once — $name", $applied === true);
        if ($applied === false) {
            continue;
        }
        $file = $tmpDir . DIRECTORY_SEPARATOR . $target . '.php';
        file_put_contents($file, str_replace($pair[0], $pair[1], $mutant));
        $out = [];
        $codeExit = 0;
        $env = $target === 'Auth' ? 'SSOGG_AUTH_FILE' : 'SSOGG_CLASS_FILE';
        exec('SSOGG_PLANT_RUN=1 ' . $env . '=' . escapeshellarg($file) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1', $out, $codeExit);
        check("E: the suite goes red — $name", $codeExit === 1, 'exit ' . $codeExit . ' ' . substr(implode(' | ', array_slice($out, 0, 2)), 0, 160));
        $lint = [];
        $lintCode = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $lint, $lintCode);
        check("E: the plant is valid PHP — $name", $lintCode === 0);
        @unlink($file);
    }
    @rmdir($tmpDir);
}

cleanup($db);
echo "\n" . ($planting === true ? '' : "$passed passed, $failed failed\n");
if ($planting === true) {
    exit($failed > 0 ? 1 : 0);
}
if ($passed + $failed !== EXPECTED_CHECKS) {
    echo "FAIL: ran " . ($passed + $failed) . " checks, expected " . EXPECTED_CHECKS . "\n";
    exit(1);
}
exit($failed > 0 ? 1 : 0);
