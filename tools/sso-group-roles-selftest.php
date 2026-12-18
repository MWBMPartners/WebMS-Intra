<?php
// Path: tools/sso-group-roles-selftest.php
/**
 * Self-test for the pure parts of Portal\Core\SsoGroupRoles (roles from
 * Microsoft sign-in groups). Needs no database and no network.
 *
 * What it proves:
 *   A. A group id is accepted only as a GUID and is kept lower-case; a name,
 *      a path or a list is refused.
 *   B. The sign-in token is read three ways, and never confused: a real list
 *      (even an empty one), the "too many groups" marker (both forms), and
 *      silence. Junk entries are dropped, repeats merged, case folded.
 *   C. A token that does not carry a list changes NOTHING unless the
 *      administrator said an absent list means "no groups"; "too many groups"
 *      never changes anything either way.
 *   D. A role that must not be handed out automatically is refused: the fixed
 *      one, any the caller says opens something reserved, a blank, and case
 *      tricks.
 *   E. The plan: gives what is wanted and not held; takes away ONLY what the
 *      portal itself gave and is no longer wanted; leaves a role held by hand
 *      alone, whether or not a group also wants it; forgets a note for a role
 *      no longer held; gives back a role that an administrator removed while
 *      the group still wants it; takes away a role that has since become
 *      reserved; never gives a reserved role.
 *
 * What it CANNOT prove: the database half (reconcileOne, the mapping writes,
 * the settings reads) and that Microsoft sends the claim; no database or real
 * Microsoft tenant is available to this test.
 *
 * Run: php tools/sso-group-roles-selftest.php   (exit 0 = all passed)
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

use Portal\Core\SsoGroupRoles;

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

$G1 = '0a1b2c3d-1111-2222-3333-444455556666';
$G2 = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

// =============================================================================
echo "A. Group ids\n";
check('A1 a GUID is kept as is', SsoGroupRoles::normaliseGroupId($G1) === $G1);
check('A2 capitals are folded to lower case', SsoGroupRoles::normaliseGroupId(strtoupper($G1)) === $G1);
check('A3 spaces and braces around it are removed', SsoGroupRoles::normaliseGroupId('  {' . $G1 . '} ') === $G1);
foreach (['Finance team', '', 'abc', $G1 . 'x', substr($G1, 0, 35), "../etc/passwd", $G1 . "\n" . $G2, 'g' . substr($G1, 1)] as $bad) {
    check('A4 not an id: ' . json_encode($bad), SsoGroupRoles::normaliseGroupId($bad) === '');
}

// =============================================================================
echo "\nB. Reading the sign-in token\n";
$r = SsoGroupRoles::groupsFromClaims(['groups' => [$G1, strtoupper($G2), $G1]]);
check('B1 a list is read, folded and de-duplicated', $r['status'] === 'ok' && $r['groups'] === [$G1, $G2], json_encode($r));
$r = SsoGroupRoles::groupsFromClaims(['groups' => []]);
check('B2 an EMPTY list is a real answer ("in no group")', $r['status'] === 'ok' && $r['groups'] === [], json_encode($r));
$r = SsoGroupRoles::groupsFromClaims(['groups' => [$G1, 'Finance', 42, null, ['x'], '']]);
check('B3 junk entries are dropped, the real one kept', $r['status'] === 'ok' && $r['groups'] === [$G1], json_encode($r));
$r = SsoGroupRoles::groupsFromClaims(['_claim_names' => ['groups' => 'src1'], '_claim_sources' => ['src1' => ['endpoint' => 'x']]]);
check('B4 the "too many groups" marker is overage, with no groups read', $r['status'] === 'overage' && $r['groups'] === [], json_encode($r));
$r = SsoGroupRoles::groupsFromClaims(['hasgroups' => true]);
check('B5 the newer "has groups" marker is overage too', $r['status'] === 'overage', json_encode($r));
$r = SsoGroupRoles::groupsFromClaims(['hasgroups' => 'true']);
check('B6 and as a word', $r['status'] === 'overage', json_encode($r));
$r = SsoGroupRoles::groupsFromClaims(['sub' => 'x', 'name' => 'A']);
check('B7 silence is absent', $r['status'] === 'absent' && $r['groups'] === [], json_encode($r));
$r = SsoGroupRoles::groupsFromClaims(['groups' => $G1]);
check('B8 a list sent as a bare string is not trusted (absent, not a group)', $r['status'] === 'absent' && $r['groups'] === [], json_encode($r));
$r = SsoGroupRoles::groupsFromClaims(['groups' => [$G1], '_claim_names' => ['groups' => 'src1']]);
check('B9 a list wins when both are present (the list is there to be read)', $r['status'] === 'ok' && $r['groups'] === [$G1], json_encode($r));
$many = [];
for ($i = 0; $i < 1500; $i++) {
    $many[] = sprintf('00000000-0000-0000-0000-%012d', $i);
}
$r = SsoGroupRoles::groupsFromClaims(['groups' => $many]);
$schemaText = (string) file_get_contents(dirname(__DIR__) . '/web/_sql/full_schema.sql');
preg_match_all("~NULL, 'auth\\.ssoGroups\\.([A-Za-z.]+)'~", $schemaText, $seedM);
check('B16 the only installation-wide row seeded is the installation\'s own allow switch (the organisation settings are read from its own row, so nothing would read the others)',
    $seedM[1] === ['installationAllowed']
    && str_contains((string) file_get_contents(dirname(__DIR__) . '/web/_sql/360_sso_group_roles.sql'), "NULL, 'auth.ssoGroups.") === false);
check('B16b the allow switch is refused by the general editor, and an unset layer forbids', SsoGroupRoles::lockedInGeneralEditor('auth.ssoGroups.installationAllowed') === true
    && SsoGroupRoles::installationAllows() === false);
check('B10 no more than the stated ceiling is read', count($r['groups']) === SsoGroupRoles::MAX_GROUPS_READ, (string) count($r['groups']));
$r = SsoGroupRoles::groupsFromClaims(['groups' => ['Finance', 'CONTOSO\\Staff']]);
check('B11 a list holding only NAMES is not "in no group": it is its own status and changes nothing', $r['status'] === 'names' && SsoGroupRoles::groupsToActOn($r, true) === null && SsoGroupRoles::groupsToActOn($r, false) === null, json_encode($r));
$r = SsoGroupRoles::groupsFromClaims(['groups' => ['Finance', $G1]]);
check('B12 one real group id among names is still read', $r['status'] === 'ok' && $r['groups'] === [$G1], json_encode($r));
check('B13 the sign-in records the names case with its own fixed words',
    str_contains((string) file_get_contents(dirname(__DIR__) . '/web/_core/SsoGroupRoles.php'), 'because the token holds names, not group ids'));
$rolesSrc = (string) file_get_contents(dirname(__DIR__) . '/web/_core/Roles.php');
$ssoSrc   = (string) file_get_contents(dirname(__DIR__) . '/web/_core/SsoGroupRoles.php');
check('B14 Roles::grant and revoke forget the "given by sign-in groups" note unless SsoGroupRoles is the caller',
    substr_count($rolesSrc, 'self::forgetGroupNote(') >= 3
    && str_contains($rolesSrc, "AND `state` = 'applied'") === true
    && str_contains($ssoSrc, 'Roles::grant($db, $userId, $roleId, $siteId, null, true)') === true
    && str_contains($ssoSrc, 'Roles::revoke($db, $userId, $roleId, $siteId, null, true)') === true);
check('B15 the two settings are locked in the general editor, capitals ignored',
    SsoGroupRoles::lockedInGeneralEditor('AUTH.ssoGroups.MODE') === true && SsoGroupRoles::lockedInGeneralEditor('auth.ssoGroups.absentMeansNone') === true
    && SsoGroupRoles::lockedInGeneralEditor('auth.ssoGroups.other') === false);

// =============================================================================
echo "\nC. When anything may change\n";
$ok  = ['status' => 'ok', 'groups' => [$G1]];
$ovr = ['status' => 'overage', 'groups' => []];
$abs = ['status' => 'absent', 'groups' => []];
check('C1 a list is acted on', SsoGroupRoles::groupsToActOn($ok, false) === [$G1]);
check('C2 an empty list is acted on', SsoGroupRoles::groupsToActOn(['status' => 'ok', 'groups' => []], false) === []);
check('C3 silence changes nothing by default', SsoGroupRoles::groupsToActOn($abs, false) === null);
check('C4 silence means "no groups" only when the administrator said so', SsoGroupRoles::groupsToActOn($abs, true) === []);
check('C5 too many groups changes nothing, even with silence-means-none on', SsoGroupRoles::groupsToActOn($ovr, true) === null);
check('C6 too many groups changes nothing by default', SsoGroupRoles::groupsToActOn($ovr, false) === null);

// =============================================================================
echo "\nD. Roles that are never handed out automatically\n";
check('D1 data_controller is refused with nothing else known', SsoGroupRoles::roleIsRefused('data_controller', []) === true);
check('D2 and in any capitals', SsoGroupRoles::roleIsRefused(' Data_Controller ', []) === true);
check('D3 a role the caller lists as reserved is refused', SsoGroupRoles::roleIsRefused('website_setup', ['website_setup']) === true);
check('D4 reserved match ignores capitals', SsoGroupRoles::roleIsRefused('Website_Setup', ['website_setup']) === true);
check('D5 an ordinary role is allowed', SsoGroupRoles::roleIsRefused('treasurer', ['website_setup']) === false);
check('D6 a blank key is refused', SsoGroupRoles::roleIsRefused('', []) === true && SsoGroupRoles::roleIsRefused('   ', []) === true);

// =============================================================================
echo "\nE. The plan\n";
$map = [
    ['groupRef' => $G1, 'roleKey' => 'treasurer'],
    ['groupRef' => $G1, 'roleKey' => 'care_team'],
    ['groupRef' => $G2, 'roleKey' => 'kids_team'],
    ['groupRef' => $G2, 'roleKey' => 'website_setup'],
];
$reserved = ['website_setup'];

$p = SsoGroupRoles::plan($map, [$G1], [], [], $reserved);
check('E1 a person in group 1 is given its two roles', $p['grant'] === ['care_team', 'treasurer'] && $p['remove'] === [] && $p['untag'] === [], json_encode($p));

$p = SsoGroupRoles::plan($map, [$G2], [], [], $reserved);
check('E2 a reserved role named by a rule is never given, and is reported', $p['grant'] === ['kids_team'] && $p['refused'] === ['website_setup'], json_encode($p));

$p = SsoGroupRoles::plan($map, [$G1], ['treasurer'], [], $reserved);
check('E3 a role held by hand is not given again, and is not ours to take away later',
    $p['grant'] === ['care_team'] && $p['remove'] === [], json_encode($p));

$p = SsoGroupRoles::plan($map, [], ['treasurer', 'staff'], ['care_team'], $reserved);
check('E4 leaving every group takes away ONLY what the portal gave (care_team is not held, so it is just forgotten); the hand-given treasurer and staff stay',
    $p['remove'] === [] && $p['untag'] === ['care_team'] && $p['grant'] === [], json_encode($p));

$p = SsoGroupRoles::plan($map, [], ['treasurer', 'care_team', 'staff'], ['care_team'], $reserved);
check('E5 leaving the group takes away the portal-given care_team and nothing else',
    $p['remove'] === ['care_team'] && $p['untag'] === [] && $p['grant'] === [], json_encode($p));

$p = SsoGroupRoles::plan($map, [$G1], ['treasurer', 'care_team'], ['care_team'], $reserved);
check('E6 a role still wanted is kept: nothing granted, removed or forgotten',
    $p === ['grant' => [], 'remove' => [], 'untag' => [], 'refused' => []], json_encode($p));

$p = SsoGroupRoles::plan($map, [$G1], ['treasurer'], ['care_team'], $reserved);
check('E7 the administrator took a still-wanted role away by hand: the rule gives it back',
    $p['grant'] === ['care_team'] && $p['remove'] === [] && $p['untag'] === [], json_encode($p));

$p = SsoGroupRoles::plan($map, [$G1], ['care_team'], ['care_team'], ['care_team']);
check('E8 a role that has since become reserved is taken away, not kept',
    $p['remove'] === ['care_team'] && $p['refused'] === ['care_team'], json_encode($p));

$p = SsoGroupRoles::plan($map, [$G1], ['care_team'], ['care_team'], ['care_team']);
check('E9 ... and is not given again', !in_array('care_team', $p['grant'], true));

$p = SsoGroupRoles::plan($map, ['ffffffff-ffff-ffff-ffff-ffffffffffff'], ['staff'], [], $reserved);
check('E10 a group no rule names changes nothing', $p === ['grant' => [], 'remove' => [], 'untag' => [], 'refused' => []], json_encode($p));

$p = SsoGroupRoles::plan([['groupRef' => strtoupper($G1), 'roleKey' => 'Treasurer']], [$G1], [], [], []);
check('E11 capitals in a stored rule do not stop it matching', $p['grant'] === ['treasurer'], json_encode($p));

$p = SsoGroupRoles::plan([['groupRef' => '', 'roleKey' => 'treasurer'], ['groupRef' => $G1, 'roleKey' => '']], [$G1, ''], [], [], []);
check('E12 a blank group or blank role in a stored rule is ignored, never matched to everybody', $p['grant'] === [], json_encode($p));

$p = SsoGroupRoles::plan($map, [$G1, $G2], ['kids_team'], ['kids_team', 'treasurer'], $reserved);
check('E13 several groups at once: gives care_team, re-gives the portal-given treasurer that is no longer held, keeps held kids_team; the reserved role is reported',
    $p['grant'] === ['care_team', 'treasurer'] && $p['remove'] === [] && $p['untag'] === [] && $p['refused'] === ['website_setup'], json_encode($p));

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
