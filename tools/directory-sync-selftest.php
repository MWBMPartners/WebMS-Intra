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
$p = DirectorySync::plan($bigDir, 6, 6, $accounts, [], 6, [], 0, 6);
check('D15 exactly the cap is allowed (once a large change is confirmed)', $p['overCap'] === false && count($p['switchOff']) === 6);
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

// F: the grace period and the large-change stop.
// F-a: with a grace period, somebody seen missing for the FIRST time only starts a clock.
$gone  = ['a@x.org' => false, 'b@x.org' => true, 'c@x.org' => true, 'd@x.org' => true, 'e@x.org' => true, 'f@x.org' => true, 'g@x.org' => true, 'h@x.org' => true, 'i@x.org' => true, 'j@x.org' => true];
$tenAccts = [];
foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'] as $i => $l) {
    $tenAccts[] = acct($i + 1, "$l@x.org");
}
$seenA = [1 => ['state' => 'seen', 'cause' => '', 'absentHours' => null]];
$p = DirectorySync::plan($gone, 10, 10, $tenAccts, $seenA, 20, [], 24);
check('F1 first sighting: not switched off, waiting the whole grace period, clock started', $p['switchOff'] === [] && count($p['waiting']) === 1
    && $p['waiting'][0]['userID'] === 1 && $p['waiting'][0]['hoursLeft'] === 24
    && in_array(['userID' => 1, 'op' => 'absent', 'cause' => 'disabled'], $p['notes'], true));
$p = DirectorySync::plan($gone, 10, 10, $tenAccts, $seenA, 20, [1 => 5], 24);
check('F2 5 hours in: still waiting, 19 hours left, clock NOT restarted', $p['switchOff'] === [] && $p['waiting'][0]['hoursLeft'] === 19
    && array_filter($p['notes'], static fn (array $n): bool => $n['op'] === 'absent') === []);
$p = DirectorySync::plan($gone, 10, 10, $tenAccts, $seenA, 20, [1 => 24], 24);
check('F3 once the grace period has passed they are switched off', count($p['switchOff']) === 1 && $p['waiting'] === []);
$p = DirectorySync::plan($gone, 10, 10, $tenAccts, $seenA, 20, [], 0);
check('F4 a grace period of 0 switches off at once and starts no clock', count($p['switchOff']) === 1 && $p['waiting'] === []
    && array_filter($p['notes'], static fn (array $n): bool => $n['op'] === 'absent') === []);
$back = $gone;
$back['a@x.org'] = true;
$p = DirectorySync::plan($back, 10, 10, $tenAccts, [1 => ['state' => 'seen', 'cause' => '', 'absentHours' => 7]], 20, [1 => 7], 24);
check('F5 back in the directory before the time is up: the clock is stopped', $p['switchOff'] === [] && $p['waiting'] === []
    && in_array(['userID' => 1, 'op' => 'clear', 'cause' => ''], $p['notes'], true));
$p = DirectorySync::plan($gone, 10, 10, $tenAccts, $seenA, 20, [1 => 9999], 24 + 100000);
check('F6 an absurd grace period is cut to the maximum, never longer', count($p['switchOff']) === 1);
check('F7 grace typed: whole numbers 0 to the maximum only',
    DirectorySync::graceFrom('0') === 0 && DirectorySync::graceFrom('720') === 720 && DirectorySync::graceFrom('721') === null
    && DirectorySync::graceFrom('-1') === null && DirectorySync::graceFrom('1.5') === null && DirectorySync::graceFrom('') === null && DirectorySync::graceFrom('12a') === null);
// F-b: a large change stops, a small one does not.
$many = [];
$manyDir = [];
for ($i = 1; $i <= 10; $i++) {
    $many[]            = acct($i, "q$i@x.org");
    $manyDir["q$i@x.org"] = $i > 4; // the first four are switched off in the directory
}
$p = DirectorySync::plan($manyDir, 10, 10, $many, [], 20);
check('F8 4 of 10 (more than 3 and more than a fifth) stops and asks: nobody is switched off', $p['largeChange'] === true && $p['switchOff'] === [] && $p['refusal'] === 'large_change' && count($p['candidates']) === 4);
$p = DirectorySync::plan($manyDir, 10, 10, $many, [], 20, [], 0, 4);
check('F9 confirmed by a person (for those 4), the same plan goes ahead', $p['largeChange'] === false && count($p['switchOff']) === 4);
$p = DirectorySync::plan($manyDir, 10, 10, $many, [], 20, [], 0, 3);
check('F9b a confirmation covers only the number of people the person SAW: one more stops again', $p['largeChange'] === true && $p['switchOff'] === []);
$p = DirectorySync::plan($manyDir, 10, 10, $many, [], 3);
check('F10 the hard cap still wins over a confirmation', $p['overCap'] === true && $p['refusal'] === 'over_cap');
$p = DirectorySync::plan($manyDir, 10, 10, $many, [], 3, [], 0, 4);
check('F11 and a confirmation does not lift the hard cap', $p['overCap'] === true && $p['switchOff'] === []);
$few = [];
$fewDir = [];
for ($i = 1; $i <= 100; $i++) {
    $few[]            = acct($i, "r$i@x.org");
    $fewDir["r$i@x.org"] = $i > 3;
}
$p = DirectorySync::plan($fewDir, 100, 100, $few, [], 20);
check('F12 3 of 100 is an ordinary change', $p['largeChange'] === false && count($p['switchOff']) === 3);
$fewDir2 = [];
for ($i = 1; $i <= 100; $i++) {
    $fewDir2["r$i@x.org"] = $i > 4;
}
$p = DirectorySync::plan($fewDir2, 100, 100, $few, [], 20);
check('F13 4 of 100 (more than 3 but under a fifth) is still ordinary', $p['largeChange'] === false && count($p['switchOff']) === 4);
$exact = [];
$exactDir = [];
for ($i = 1; $i <= 20; $i++) {
    $exact[]            = acct($i, "s$i@x.org");
    $exactDir["s$i@x.org"] = $i > 4;
}
$p = DirectorySync::plan($exactDir, 20, 20, $exact, [], 20);
check('F14 exactly a fifth (4 of 20) is not MORE than a fifth, so it goes ahead', $p['largeChange'] === false && count($p['switchOff']) === 4);
$exactDir["s5@x.org"] = false;
$p = DirectorySync::plan($exactDir, 20, 20, $exact, [], 20);
check('F15 5 of 20 is more than a fifth: it stops', $p['largeChange'] === true);
// People waiting do not count towards the large-change stop (they are not being switched off now).
$p = DirectorySync::plan($manyDir, 10, 10, $many, [], 20, [], 24);
check('F16 people still waiting are not switched off, so they cannot make a large change', $p['largeChange'] === false && $p['switchOff'] === [] && count($p['waiting']) === 4);
// A person whose account is switched off here already, or an administrator, never counts as managed-and-leaving.
check('F17 words exist for the large-change stop and name the person\'s way out', str_contains(DirectorySync::outcomeWords('large_change', 20), 'Run anyway'));
$src = (string) file_get_contents(dirname(__DIR__) . '/web/_core/DirectorySync.php');
check('F18 a nightly run can never confirm: the run only honours the confirmation for a hand run', str_contains($src, '$by === self::BY_HAND ? max(0, $confirmedUpTo) : 0'));

$saveSrc = (string) file_get_contents(dirname(__DIR__) . '/web/_apps/admin/integrations/directory-sync/save.php');
preg_match_all('/^([ \t]*)if \(\$action === \'(set_[a-z]+)\'\) \{/m', $saveSrc, $m, PREG_SET_ORDER);
$nested = array_filter($m, static fn (array $x): bool => $x[1] !== '');
check('F19 every save action sits at the top level of save.php (one was once pasted inside another and could never run)', count($m) >= 5 && $nested === [] && in_array('set_grace', array_column($m, 2), true));
check('F20 names from addresses', DirectorySync::nameFromAddress('jane.smith@x.org') === 'Jane Smith' && DirectorySync::nameFromAddress('bob-jones+tag@x.org') === 'Bob Jones Tag' && DirectorySync::nameFromAddress('@x.org') === 'New member');
$pp = DirectorySync::parsePage(['value' => [
    ['mail' => 'Jane@X.org', 'userPrincipalName' => 'jane.s@x.org', 'accountEnabled' => true],
    ['mail' => null, 'userPrincipalName' => 'bob@x.org', 'accountEnabled' => true],
    ['mail' => 'guest_gmail.com#EXT#@t.onmicrosoft.com', 'userPrincipalName' => 'guest_gmail.com#EXT#@t.onmicrosoft.com', 'accountEnabled' => true],
    ['mail' => 'off@x.org', 'accountEnabled' => false],
]]);
check('F21 one main address per switched-on person: mail, else a sign-in name; never a guest name or a switched-off person', array_keys($pp['primaries']) === ['jane@x.org', 'bob@x.org']);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
