<?php
// Path: tools/directory-sync-selftest.php
/**
 * Self-test for the pure parts of Portal\Core\DirectorySync (directory user
 * sync from Microsoft Entra ID). Needs no database and no network.
 *
 * What it proves:
 *   A. E-mail addresses are matched in lower case; junk is refused.
 *   B. A page of Graph's answer is read: both address fields, an explicit
 *      `false` is the ONLY thing that reads as switched off, a repeat keeps
 *      the ON reading, junk rows are skipped, a reply with no list is refused,
 *      and a next-page address is followed only when it is Graph's own.
 *   C. The cap: only a whole number from 1 to the maximum.
 *   D. The plan: a switched-off directory person is a candidate; an absent
 *      person only if seen there before; administrators are listed for a human
 *      and never switched off; an empty read, or one under half the last, is
 *      refused; over the cap switches off nobody; a person switched back on by
 *      hand is kept on until the directory's answer for them changes; an account
 *      already off is left alone; "listed" are directory people with no account.
 *
 * What it CANNOT prove: the database half (reading accounts, writing notes,
 * switching a membership off, ending sessions) and Microsoft itself.
 *
 * Run: php tools/directory-sync-selftest.php   (exit 0 = all passed)
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

$core = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR;
if (defined('PORTAL_CORE') === false) {
    define('PORTAL_CORE', rtrim($core, DIRECTORY_SEPARATOR));
}
spl_autoload_register(static function (string $class) use ($core): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $core . substr($class, strlen('Portal\\Core\\')) . '.php';
        if (is_file($file) === true) {
            require_once $file;
        }
    }
});

use Portal\Core\DirectorySync;

$passed = 0;
$failed = 0;
function check(string $what, bool $ok, string $saw = ''): void
{
    global $passed, $failed;
    if ($ok === true) {
        $passed++;
        echo "  ✓ $what\n";
    } else {
        $failed++;
        echo "  ✗ $what" . ($saw !== '' ? "  (saw: $saw)" : '') . "\n";
    }
}

/** A member of the organisation. */
function acct(int $id, string $email, bool $on = true, bool $protected = false): array
{
    return ['userID' => $id, 'email' => $email, 'on' => $on, 'protected' => $protected];
}

// =============================================================================
echo "A. Addresses\n";
check('A1 capitals are folded', DirectorySync::normaliseEmail('  Jane.Doe@Example.ORG ') === 'jane.doe@example.org');
foreach (['', 'jane', 'jane@', '@example.org', 'a b@example.org', str_repeat('a', 250) . '@example.org'] as $bad) {
    check('A2 not an address: ' . json_encode(substr($bad, 0, 20)), DirectorySync::normaliseEmail($bad) === '');
}

// =============================================================================
echo "B. Reading a page\n";
$page = DirectorySync::parsePage(['value' => [
    ['mail' => 'A@x.org', 'userPrincipalName' => 'a.upn@x.org', 'accountEnabled' => true],
    ['mail' => null, 'userPrincipalName' => 'b@x.org', 'accountEnabled' => false],
    ['mail' => 'c@x.org', 'userPrincipalName' => 'c@x.org'],
    ['mail' => 'd@x.org', 'accountEnabled' => 'no'],
    'junk',
    ['mail' => ['x'], 'userPrincipalName' => 'not an address', 'accountEnabled' => false],
]]);
check('B1 the page is accepted', $page['ok'] === true);
check('B2 both address fields are read, lower-cased', ($page['addresses']['a@x.org'] ?? null) === true && ($page['addresses']['a.upn@x.org'] ?? null) === true);
check('B3 an explicit false is switched off', ($page['addresses']['b@x.org'] ?? null) === false);
check('B4 a missing flag reads as switched on', ($page['addresses']['c@x.org'] ?? null) === true);
check('B5 a flag that is not exactly false reads as on', ($page['addresses']['d@x.org'] ?? null) === true);
check('B6 junk rows add nothing and are not counted as people', $page['people'] === 5, (string) $page['people']);
check('B7 a reply with no list is refused', DirectorySync::parsePage(['error' => ['code' => 'x']])['ok'] === false);
check('B8 a list that is not a list is refused', DirectorySync::parsePage(['value' => 'x'])['ok'] === false);
$twice = DirectorySync::parsePage(['value' => [
    ['mail' => 'e@x.org', 'accountEnabled' => false],
    ['userPrincipalName' => 'E@x.org', 'accountEnabled' => true],
]]);
check('B9 an address seen twice keeps the ON reading', ($twice['addresses']['e@x.org'] ?? null) === true);
$g = 'https://graph.microsoft.com/v1.0/users?$select=mail&$skiptoken=abc';
check('B10 a Graph next-page address is followed', DirectorySync::parsePage(['value' => [], '@odata.nextLink' => $g])['next'] === $g);
foreach ([
    'https://evil.example/v1.0/users?x=1',
    'http://graph.microsoft.com/v1.0/users',
    'https://graph.microsoft.com.evil.example/v1.0/users',
    'https://graph.microsoft.com/v1.0/groups',
    'https://graph.microsoft.com@evil.example/v1.0/users',
    "https://graph.microsoft.com/v1.0/users\nHost: x",
    'https://graph.microsoft.com/v1.0/users?a=b c',
] as $badLink) {
    check('B11 refused next page: ' . json_encode(substr($badLink, 0, 45)), DirectorySync::nextLinkIsSafe($badLink) === false);
    check('B12 and so not followed', DirectorySync::parsePage(['value' => [], '@odata.nextLink' => $badLink])['next'] === null);
}
check('B13 a next-page value that is not text is ignored', DirectorySync::parsePage(['value' => [], '@odata.nextLink' => ['x']])['next'] === null);

// =============================================================================
echo "C. The cap\n";
check('C1 1 is allowed', DirectorySync::capFrom('1') === 1);
check('C2 the maximum is allowed', DirectorySync::capFrom((string) DirectorySync::MAX_CAP) === DirectorySync::MAX_CAP);
foreach (['0', (string) (DirectorySync::MAX_CAP + 1), '-5', '', 'abc', '1.5', '1e2', '20 '] as $badCap) {
    $got = DirectorySync::capFrom($badCap);
    // "20 " has a trailing space that is trimmed, so it IS 20.
    check('C3 cap ' . json_encode($badCap), $badCap === '20 ' ? $got === 20 : $got === null, var_export($got, true));
}
check('C4 the default is inside the range', DirectorySync::DEFAULT_CAP >= 1 && DirectorySync::DEFAULT_CAP <= DirectorySync::MAX_CAP);

// =============================================================================
echo "D. The plan\n";
$dir = ['a@x.org' => true, 'b@x.org' => false, 'c@x.org' => true, 'new@x.org' => true, 'newoff@x.org' => false];

// D1: a disabled person is a candidate; an enabled one is not.
$p = DirectorySync::plan($dir, 5, 5, [acct(1, 'a@x.org'), acct(2, 'b@x.org')], [], 20);
check('D1 a switched-off directory person is switched off', $p['switchOff'] === [['userID' => 2, 'cause' => 'disabled']]);
check('D2 a switched-on one is only noted as seen', $p['notes'] === [['userID' => 1, 'op' => 'seen', 'cause' => '']]);
check('D3 directory people with no account are listed (switched-off ones are not)', $p['listed'] === ['c@x.org', 'new@x.org'], json_encode($p['listed']));
check('D4 matched is counted', $p['matched'] === 2);

// D5: absent and never seen: nothing. Absent and seen before: switched off as missing.
$p = DirectorySync::plan($dir, 5, 5, [acct(3, 'gone@x.org')], [], 20);
check('D5 absent and never seen is left alone', $p['switchOff'] === [] && $p['candidates'] === []);
$p = DirectorySync::plan($dir, 5, 5, [acct(3, 'gone@x.org')], [3 => ['state' => 'seen', 'cause' => '']], 20);
check('D6 absent but seen before is switched off as missing', $p['switchOff'] === [['userID' => 3, 'cause' => 'missing']]);

// D7: matching is case-insensitive because both sides are lower-cased by the callers.
$p = DirectorySync::plan($dir, 5, 5, [acct(4, DirectorySync::normaliseEmail('B@X.org'))], [], 20);
check('D7 an account typed in capitals still matches', $p['switchOff'] === [['userID' => 4, 'cause' => 'disabled']]);

// D8: protected people are listed, never switched off, even when the directory says disabled or missing.
$p = DirectorySync::plan($dir, 5, 5, [acct(5, 'b@x.org', true, true), acct(6, 'gone@x.org', true, true)], [6 => ['state' => 'seen', 'cause' => '']], 20);
check('D8 an administrator is listed for a human, not switched off', $p['switchOff'] === [] && count($p['protected']) === 2);

// D9: an account that is already off is left alone.
$p = DirectorySync::plan($dir, 5, 5, [acct(7, 'b@x.org', false)], [], 20);
check('D9 an account already off is not a candidate', $p['candidates'] === []);

// D10-D12: empty and shrunk reads.
foreach ([[[], 0], [$dir, 0]] as [$d, $n]) {
    $p = DirectorySync::plan($d, $n, 100, [acct(8, 'b@x.org')], [], 20);
    check('D10 an empty read is refused, nothing switched off', $p['refusal'] === 'empty' && $p['switchOff'] === [] && $p['listed'] === []);
}
$p = DirectorySync::plan($dir, 49, 100, [acct(8, 'b@x.org')], [], 20);
check('D11 a read under half of the last is refused', $p['refusal'] === 'shrunk' && $p['switchOff'] === []);
$p = DirectorySync::plan($dir, 50, 100, [acct(8, 'b@x.org')], [], 20);
check('D12 exactly half is allowed', $p['refusal'] === '' && count($p['switchOff']) === 1);
$p = DirectorySync::plan($dir, 5, 0, [acct(8, 'b@x.org')], [], 20);
check('D13 with no earlier read there is nothing to compare, so it is allowed', $p['refusal'] === '');

// D14: the cap.
$accounts = [];
$bigDir   = [];
for ($i = 1; $i <= 6; $i++) {
    $accounts[]            = acct($i, "p$i@x.org");
    $bigDir["p$i@x.org"] = false;
}
$p = DirectorySync::plan($bigDir, 6, 6, $accounts, [], 5);
check('D14 over the cap switches off NOBODY and says so', $p['overCap'] === true && $p['switchOff'] === [] && count($p['candidates']) === 6 && $p['refusal'] === 'over_cap');
$p = DirectorySync::plan($bigDir, 6, 6, $accounts, [], 6);
check('D15 exactly the cap is allowed', $p['overCap'] === false && count($p['switchOff']) === 6);
$p = DirectorySync::plan($bigDir, 6, 6, $accounts, [], 100000);
check('D16 a cap above the maximum is held to the maximum', $p['overCap'] === false);
$p = DirectorySync::plan($bigDir, 6, 6, $accounts, [], 0);
check('D17 a cap of zero is treated as one, never as no limit', $p['overCap'] === true);

// D18-D22: kept on by an administrator.
$p = DirectorySync::plan($dir, 5, 5, [acct(9, 'b@x.org')], [9 => ['state' => 'switched_off', 'cause' => 'disabled']], 20);
check('D18 switched off by us, switched on since, still disabled: kept on, not switched off again',
    $p['switchOff'] === [] && $p['keptOn'] === 1 && $p['notes'] === [['userID' => 9, 'op' => 'kept_on', 'cause' => 'disabled']]);
$p = DirectorySync::plan($dir, 5, 5, [acct(9, 'b@x.org')], [9 => ['state' => 'kept_on', 'cause' => 'disabled']], 20);
check('D19 a kept-on mark holds while the directory says the same', $p['switchOff'] === [] && $p['keptOn'] === 1);
$p = DirectorySync::plan($dir, 5, 5, [acct(9, 'gone@x.org')], [9 => ['state' => 'kept_on', 'cause' => 'disabled']], 20);
check('D20 when the directory\'s answer changes (disabled to gone) they can be switched off again', $p['switchOff'] === [['userID' => 9, 'cause' => 'missing']]);
$p = DirectorySync::plan($dir, 5, 5, [acct(9, 'a@x.org')], [9 => ['state' => 'kept_on', 'cause' => 'disabled']], 20);
check('D21 when they are switched on in the directory again, the mark goes back to seen', $p['notes'] === [['userID' => 9, 'op' => 'seen', 'cause' => '']] && $p['switchOff'] === []);
$p = DirectorySync::plan($dir, 5, 5, [acct(9, 'a@x.org', false)], [9 => ['state' => 'switched_off', 'cause' => 'disabled']], 20);
check('D22 a person we switched off who is back in the directory is NOT switched on by the portal', $p['switchOff'] === [] && $p['notes'] === [['userID' => 9, 'op' => 'seen', 'cause' => '']]);

// D23: an account with no usable address never matches.
$p = DirectorySync::plan($dir, 5, 5, [acct(10, '')], [10 => ['state' => 'seen', 'cause' => '']], 20);
check('D23 an account with no usable address is never decided about, even with a note', $p['matched'] === 0 && $p['candidates'] === [] && $p['notes'] === []);

// E: whose Microsoft details (D-013): shared ones need a global administrator.
$mk = static fn (string $t, string $c, string $sec): array => ['auth' => ['ms365' => ['tenantID' => $t, 'enduser' => ['clientID' => $c, 'clientSecret' => $sec]]]];
$install = $mk('tenant-a', 'client-a', 'secret-a');
check('E1 an organisation with no details of its own inherits the installation\'s: shared', DirectorySync::credentialSource($install, $install) === DirectorySync::CREDS_SHARED);
check('E2 its own app is its own', DirectorySync::credentialSource($mk('tenant-b', 'client-b', 'secret-b'), $install) === DirectorySync::CREDS_OWN);
check('E3 its own app in the SAME company tenant is still its own', DirectorySync::credentialSource($mk('tenant-a', 'client-b', 'secret-b'), $install) === DirectorySync::CREDS_OWN);
check('E4 the installation\'s app with only another tenant typed is still shared', DirectorySync::credentialSource($mk('tenant-b', 'client-a', 'secret-a'), $install) === DirectorySync::CREDS_SHARED);
check('E5 nothing set up is "none"', DirectorySync::credentialSource([], $install) === DirectorySync::CREDS_NONE);
check('E6 an installation with no details leaves the organisation\'s own alone', DirectorySync::credentialSource($mk('t', 'c', 's'), []) === DirectorySync::CREDS_OWN);
check('E7 shared details: an organisation administrator is refused in plain words',
    str_contains((string) DirectorySync::whyNotAllowed(DirectorySync::CREDS_SHARED, false), 'only a global administrator can run this'));
check('E8 shared details: a global administrator may; own details: anybody who administers',
    DirectorySync::whyNotAllowed(DirectorySync::CREDS_SHARED, true) === null && DirectorySync::whyNotAllowed(DirectorySync::CREDS_OWN, false) === null);
$dsRoot = dirname(__DIR__) . '/web/_apps/admin/integrations/directory-sync/';
foreach (['run.php', 'save.php', 'index.php'] as $f) {
    check('E9 ' . $f . ' asks the rule', str_contains((string) file_get_contents($dsRoot . $f), 'DirectorySync::whyNotAllowed('));
}
$dsSrc = (string) file_get_contents(dirname(__DIR__) . '/web/_core/DirectorySync.php');
check('E10 sessions end only when no other organisation remains',
    str_contains($dsSrc, 'self::hasAnotherOrganisation($db, $userId, $siteId)') === true && str_contains($dsSrc, 'Site::organisationsFor(') === true);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
