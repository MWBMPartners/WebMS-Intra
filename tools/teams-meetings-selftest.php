<?php
// Path: tools/teams-meetings-selftest.php
/**
 * Self-test for the pure parts of Portal\Core\Teams (Microsoft Teams meetings
 * for events). Needs no database and no network: it calls only the methods
 * that build addresses, form fields and the meeting Graph is sent, and judge
 * what comes back.
 *
 * What it proves:
 *   A. The Microsoft app's details are read from the sign-in settings, and a
 *      missing or unsafe tenant means "not ready" rather than a guess.
 *   B. whyNotReady() names each blocker in turn, and is '' when ready.
 *   C. The agree address and the two token forms carry exactly what they must.
 *   D. A key's expiry follows what Microsoft said, and a strange answer makes
 *      the portal ask again sooner, never later.
 *   E. The meeting Graph is sent: a reading on the EVENT's clock becomes a
 *      moment with that clock's offset; an end before the start, or none,
 *      gives one hour; the hour the clocks go forward is measured as moments
 *      (pinned beside the naive answer so the check cannot pass vacuously).
 *   F. Only an https Teams join address is accepted from Graph's answer.
 *
 * What it CANNOT prove: that Microsoft accepts the request. No real tenant is
 * available to the tests; the network half (exchangeCode, createMeeting,
 * deleteMeeting, loadValidAccount) is not exercised here.
 *
 * Run: php tools/teams-meetings-selftest.php   (exit 0 = all passed)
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
// Load exactly the classes the pure parts reach, and nothing that would want a
// database or the settings: an autoloader that only knows the core folder.
spl_autoload_register(static function (string $class) use ($core): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $core . substr($class, strlen('Portal\\Core\\')) . '.php';
        if (is_file($file) === true) {
            require_once $file;
        }
    }
});

use Portal\Core\Teams;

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

$ready = [
    'teams' => ['enabled' => '1'],
    'auth'  => ['ms365' => ['tenantID' => 'contoso.onmicrosoft.com', 'enduser' => ['clientID' => 'client-123', 'clientSecret' => 'secret-xyz']]],
];

// =============================================================================
echo "A. The Microsoft app's details\n";
$app = Teams::appCredentials($ready);
check('A1 all three are read from the sign-in settings', $app === ['clientId' => 'client-123', 'clientSecret' => 'secret-xyz', 'tenantId' => 'contoso.onmicrosoft.com'], json_encode($app));
$noSecret = $ready;
$noSecret['auth']['ms365']['enduser']['clientSecret'] = '';
check('A2 no client secret means not ready', Teams::appCredentials($noSecret) === null);
$noTenant = $ready;
$noTenant['auth']['ms365']['tenantID'] = '';
check('A3 no tenant means not ready (never "common")', Teams::appCredentials($noTenant) === null);
foreach (['evil.com/x?', 'a b', '/common', '../x', "t\nx"] as $bad) {
    check('A4 an unsafe tenant is refused: ' . json_encode($bad), Teams::tenantIsUsable($bad) === false);
}
check('A5 a GUID tenant is usable', Teams::tenantIsUsable('72f988bf-86f1-41af-91ab-2d7cd011db47') === true);
check('A6 a settings array with the wrong shapes does not throw', Teams::appCredentials(['auth' => ['ms365' => 'x']]) === null);

// =============================================================================
echo "\nB. Why it is not ready\n";
check('B1 ready means no blocker', Teams::whyNotReady($ready, 'https://portal.example.org/account/integrations/teams/callback') === '');
$off = $ready;
$off['teams']['enabled'] = '0';
check('B2 switched off is named first', str_contains(Teams::whyNotReady($off, 'x'), 'switched off'));
check('B3 an unfinished Microsoft app is named', str_contains(Teams::whyNotReady($noSecret, 'x'), 'not fully set up'));
check('B4 no web address is named', str_contains(Teams::whyNotReady($ready, ''), 'web address'));

// =============================================================================
echo "\nC. The addresses and forms\n";
$url = Teams::authorizeUrl('contoso.onmicrosoft.com', 'client-123', 'https://portal.example.org/cb', 'STATE1');
$parts = parse_url($url);
parse_str((string) ($parts['query'] ?? ''), $q);
check('C1 the agree address goes to Microsoft for that tenant', ($parts['host'] ?? '') === 'login.microsoftonline.com'
    && ($parts['path'] ?? '') === '/contoso.onmicrosoft.com/oauth2/v2.0/authorize', $url);
check('C2 it carries the client, return address, state and the three permissions',
    ($q['client_id'] ?? '') === 'client-123' && ($q['redirect_uri'] ?? '') === 'https://portal.example.org/cb'
    && ($q['state'] ?? '') === 'STATE1' && ($q['scope'] ?? '') === 'offline_access OnlineMeetings.ReadWrite User.Read'
    && ($q['response_type'] ?? '') === 'code');
$ex = Teams::codeExchangeFields('c', 's', 'CODE', 'https://r');
check('C3 the code exchange form', $ex['grant_type'] === 'authorization_code' && $ex['code'] === 'CODE' && $ex['redirect_uri'] === 'https://r'
    && $ex['client_secret'] === 's' && $ex['scope'] === Teams::SCOPES);
$rf = Teams::refreshFields('c', 's', 'RT');
check('C4 the refresh form', $rf['grant_type'] === 'refresh_token' && $rf['refresh_token'] === 'RT' && isset($rf['code']) === false);

// =============================================================================
echo "\nD. Key expiry\n";
check('D1 expires_in is followed', Teams::expiresAtFrom(['expires_in' => 3599], 1000) === 4599);
check('D2 a numeric string is followed', Teams::expiresAtFrom(['expires_in' => '3600'], 1000) === 4600);
check('D3 missing means one minute, never longer', Teams::expiresAtFrom([], 1000) === 1060);
check('D4 nonsense means one minute', Teams::expiresAtFrom(['expires_in' => 'soon'], 1000) === 1060);
check('D5 below a minute is raised to a minute', Teams::expiresAtFrom(['expires_in' => 5], 1000) === 1060);
check('D6 a negative number is not trusted', Teams::expiresAtFrom(['expires_in' => -50], 1000) === 1060);
check('D7 an empty key needs refreshing', Teams::needsRefresh('', 99999, 1000) === true);
check('D8 a key with 59 seconds left needs refreshing', Teams::needsRefresh('k', 1059, 1000) === true);
check('D9 a key with 60 seconds left does not', Teams::needsRefresh('k', 1060, 1000) === false);

// =============================================================================
echo "\nE. The meeting Graph is sent\n";
$london = new DateTimeZone('Europe/London');
$p = Teams::meetingPayload('Sunday service', '2027-06-06 10:30:00', '2027-06-06 12:00:00', $london);
check('E1 a summer reading carries British Summer Time\'s offset', ($p['startDateTime'] ?? '') === '2027-06-06T10:30:00+01:00'
    && ($p['endDateTime'] ?? '') === '2027-06-06T12:00:00+01:00', json_encode($p));
$w = Teams::meetingPayload('Carols', '2027-12-19 18:00:00', '2027-12-19 19:30:00', $london);
check('E2 a winter reading carries +00:00', ($w['startDateTime'] ?? '') === '2027-12-19T18:00:00+00:00', json_encode($w));
$ny = Teams::meetingPayload('Online prayer', '2027-06-06 10:30:00', null, new DateTimeZone('America/New_York'));
check('E3 the EVENT\'s clock is used, not the server\'s', ($ny['startDateTime'] ?? '') === '2027-06-06T10:30:00-04:00', json_encode($ny));
check('E4 no end gives exactly one hour', ($ny['endDateTime'] ?? '') === '2027-06-06T11:30:00-04:00', json_encode($ny));
$back = Teams::meetingPayload('x', '2027-06-06 10:30:00', '2027-06-06 09:00:00', $london);
check('E5 an end before the start gives one hour', ($back['endDateTime'] ?? '') === '2027-06-06T11:30:00+01:00', json_encode($back));
check('E6 an unreadable start gives nothing', Teams::meetingPayload('x', 'not a date', null, $london) === null);
check('E7 an impossible date gives nothing', Teams::meetingPayload('x', '2027-02-31 10:00:00', null, $london) === null);
// 🕰️ The clocks go forward in London at 01:00 on 28 March 2027. An event from
//    00:30 to 02:30 that morning lasts ONE hour, not two. Premise first: the
//    two readings really are two hours apart as text, so the check below is
//    not vacuous.
$naiveMinutes = (int) ((strtotime('2027-03-28 02:30:00 UTC') - strtotime('2027-03-28 00:30:00 UTC')) / 60);
check('E8 (premise) the readings are 120 minutes apart as text', $naiveMinutes === 120, (string) $naiveMinutes);
$gap = Teams::meetingPayload('Early', '2027-03-28 00:30:00', '2027-03-28 02:30:00', $london);
$lenMinutes = $gap === null ? -1 : (int) ((strtotime($gap['endDateTime']) - strtotime($gap['startDateTime'])) / 60);
check('E9 across the clock change the meeting is the hour it really is', $lenMinutes === 60, json_encode($gap));
check('E10 its start keeps winter\'s offset and its end summer\'s', ($gap['startDateTime'] ?? '') === '2027-03-28T00:30:00+00:00'
    && ($gap['endDateTime'] ?? '') === '2027-03-28T02:30:00+01:00', json_encode($gap));
$long = Teams::meetingPayload(str_repeat('é', 300), '2027-06-06 10:30:00', null, $london);
check('E11 a long name is cut to 255 characters, not refused', mb_strlen((string) ($long['subject'] ?? '')) === 255);
check('E12 an empty name still gives a subject', (Teams::meetingPayload('  ', '2027-06-06 10:30:00', null, $london)['subject'] ?? '') === 'Event');

// =============================================================================
echo "\nF. The join address from Graph's answer\n";
$good = 'https://teams.microsoft.com/l/meetup-join/19%3ameeting_abc%40thread.v2/0?context=%7b%7d';
check('F1 a Teams join address is accepted', Teams::joinUrlFrom(['joinWebUrl' => $good]) === $good);
check('F2 the older field name is read too', Teams::joinUrlFrom(['joinUrl' => $good]) === $good);
check('F3 plain http is refused', Teams::joinUrlFrom(['joinWebUrl' => 'http://teams.microsoft.com/l/x']) === '');
check('F4 another host is refused', Teams::joinUrlFrom(['joinWebUrl' => 'https://teams.microsoft.com.evil.example/l/x']) === '');
check('F5 a script address is refused', Teams::joinUrlFrom(['joinWebUrl' => 'javascript:alert(1)']) === '');
check('F6 nothing gives nothing', Teams::joinUrlFrom([]) === '');
check('F7 an address too long to store is refused', Teams::joinUrlFrom(['joinWebUrl' => 'https://teams.microsoft.com/' . str_repeat('a', 1000)]) === '');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
