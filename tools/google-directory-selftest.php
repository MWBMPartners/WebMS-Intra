<?php
// Path: tools/google-directory-selftest.php
/**
 * Self-test for Google groups -> roles and the Google directory sync (D-260):
 * Portal\Core\GoogleDirectory, and the new pure parts of DirectorySync and
 * SsoGroupRoles. Needs NO database and NO network: Google is replaced by a
 * fake `$send` function handed to the real code, and the signed request is
 * checked against a throw-away RSA key made here.
 *
 * What it proves:
 *   A. A service-account key file is judged: a real one passes; wrong type, no
 *      private key, a huge file, junk and a key that does not load are refused.
 *   B. Credentials and "whose are they" (own, shared, none) follow the same rule
 *      as the Microsoft ones.
 *   C. The signed request (RFC 7523): header, claims (issuer, the administrator
 *      as `sub`, the scopes, Google's token address, a lifetime under an hour)
 *      and an RSA-SHA256 signature that VERIFIES against the public key.
 *   D. A page of Google's users and groups is read: suspended and archived read
 *      as switched off, aliases count, a repeat keeps the ON reading, an error
 *      field, a bad page token and a non-list are refused.
 *   E. The whole read against a fake Google: the token POST goes only to Google's
 *      token address, every read is a GET to the Directory address with the bearer
 *      token, paging follows `nextPageToken`, and each failure becomes its own
 *      outcome word (never "done", never an empty list read as success).
 *   F. A person's groups: group and alias addresses in lower case; a 404 is
 *      "not in the Workspace" and NOT "in no group".
 *   G. The nightly rules: a pure decision, every refusal in its own right.
 *   H. The words: each new outcome and each provider-specific sentence.
 *   I. The code's own shape: the key is never put in a log or message, the
 *      nightly page checks its token before recording that it began, and the
 *      Google sign-in asks for groups after the session exists.
 *
 * What it CANNOT prove: Google itself (no Workspace is available here), the
 * database half (notes, role grants, the nightly loop over organisations), and
 * a real sign-in. Those are exercised by hand on a real installation.
 *
 * Run: php tools/google-directory-selftest.php   (exit 0 = all passed)
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$core = $root . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR;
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
use Portal\Core\GoogleDirectory;
use Portal\Core\SsoGroupRoles;

if (function_exists('openssl_pkey_new') === false) {
    fwrite(STDERR, "REFUSED: this test needs PHP's openssl extension.\n");
    exit(2);
}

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

// A throw-away key, made here. (Some builds of PHP need a config for this; try the plain way first.)
$res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
if ($res === false) {
    fwrite(STDERR, "REFUSED: this PHP could not make a test RSA key.\n");
    exit(2);
}
$pem = '';
openssl_pkey_export($res, $pem);
$pubPem = (string) (openssl_pkey_get_details($res)['key'] ?? '');

$keyJson = json_encode([
    'type' => 'service_account', 'project_id' => 'p', 'private_key_id' => 'abc',
    'private_key' => $pem, 'client_email' => 'Portal-Reader@proj.iam.gserviceaccount.com', 'client_id' => '123456789012345678901',
]);
$creds = ['clientEmail' => 'portal-reader@proj.iam.gserviceaccount.com', 'privateKey' => $pem, 'adminEmail' => 'reader@example.org'];

// =============================================================================
echo "A. The key file\n";
$k = GoogleDirectory::parseKey((string) $keyJson);
check('A1 a real key is read', $k !== null && $k['clientEmail'] === 'portal-reader@proj.iam.gserviceaccount.com' && $k['clientId'] === '123456789012345678901');
check('A2 its private key loads', $k !== null && GoogleDirectory::keyLoads($k['privateKey']) === true);
check('A3 not JSON', GoogleDirectory::parseKey('hello') === null);
check('A4 empty', GoogleDirectory::parseKey('') === null);
check('A5 wrong type (an OAuth client file)', GoogleDirectory::parseKey((string) json_encode(['type' => 'authorized_user', 'client_email' => 'a@b.org', 'private_key' => $pem])) === null);
check('A6 no private key', GoogleDirectory::parseKey((string) json_encode(['type' => 'service_account', 'client_email' => 'a@b.org'])) === null);
check('A7 private key that is not a key', GoogleDirectory::parseKey((string) json_encode(['type' => 'service_account', 'client_email' => 'a@b.org', 'private_key' => 'not a key'])) === null);
check('A8 bad robot address', GoogleDirectory::parseKey((string) json_encode(['type' => 'service_account', 'client_email' => 'nope', 'private_key' => $pem])) === null);
check('A9 a file over the size ceiling', GoogleDirectory::parseKey((string) json_encode(['type' => 'service_account', 'client_email' => 'a@b.org', 'private_key' => $pem, 'pad' => str_repeat('x', 9000)])) === null);
$shaped = "-----BEGIN PRIVATE KEY-----\n" . chunk_split(str_repeat('QUJD', 100), 64) . "-----END PRIVATE KEY-----\n";
$fake = GoogleDirectory::parseKey((string) json_encode(['type' => 'service_account', 'client_email' => 'a@b.org', 'private_key' => $shaped]));
check('A10 key-shaped junk passes the SHAPE test but does not LOAD (the save page checks both)', $fake !== null && GoogleDirectory::keyLoads($fake['privateKey']) === false);

// =============================================================================
echo "B. Credentials and whose they are\n";
$own = ['auth' => ['google' => ['directory' => ['serviceKey' => (string) $keyJson, 'adminEmail' => ' Reader@Example.org ']]]];
$c = GoogleDirectory::credentials($own);
check('B1 credentials read, admin folded to lower case', $c !== null && $c['adminEmail'] === 'reader@example.org');
check('B2 no admin address is not usable', GoogleDirectory::credentials(['auth' => ['google' => ['directory' => ['serviceKey' => (string) $keyJson]]]]) === null);
check('B3 no key is not usable', GoogleDirectory::credentials(['auth' => ['google' => ['directory' => ['adminEmail' => 'a@b.org']]]]) === null);
check('B4 nothing at all', GoogleDirectory::credentials([]) === null);
check('B5 source: none', GoogleDirectory::credentialSource([], []) === DirectorySync::CREDS_NONE);
check('B6 source: own when the installation has none', GoogleDirectory::credentialSource($own, []) === DirectorySync::CREDS_OWN);
check('B7 source: shared when it IS the installation\'s key', GoogleDirectory::credentialSource($own, $own) === DirectorySync::CREDS_SHARED);
$other = $own;
$other['auth']['google']['directory']['serviceKey'] = (string) json_encode(json_decode((string) $keyJson, true) + ['note' => 'a different file']);
check('B8 source: own when the organisation has a different key', GoogleDirectory::credentialSource($other, $own) === DirectorySync::CREDS_OWN);
check('B9 DirectorySync::sourceFor asks Google for google', DirectorySync::sourceFor('google', $own, $own) === DirectorySync::CREDS_SHARED);
check('B10 ... and Microsoft for ms365 (no Microsoft details here)', DirectorySync::sourceFor('ms365', $own, $own) === DirectorySync::CREDS_NONE);
check('B11 detailsReady google', DirectorySync::detailsReady('google', $own) === true && DirectorySync::detailsReady('ms365', $own) === false);
check('B12 group name is an e-mail address in lower case', GoogleDirectory::normaliseGroupRef(' Finance@Example.ORG ') === 'finance@example.org' && GoogleDirectory::normaliseGroupRef('finance') === '');

// =============================================================================
echo "C. The signed request\n";
$now = 1_800_000_000;
$jwt = GoogleDirectory::buildAssertion($creds, [GoogleDirectory::SCOPE_USERS], $now);
$parts = $jwt === null ? [] : explode('.', $jwt);
check('C1 three parts', count($parts) === 3);
$b64d = static fn (string $t): string => (string) base64_decode(strtr($t, '-_', '+/'));
$head = json_decode($b64d($parts[0] ?? ''), true);
$cl   = json_decode($b64d($parts[1] ?? ''), true);
check('C2 header is RS256 JWT', ($head['alg'] ?? '') === 'RS256' && ($head['typ'] ?? '') === 'JWT');
check('C3 issuer is the robot', ($cl['iss'] ?? '') === $creds['clientEmail']);
check('C4 it acts as the named administrator', ($cl['sub'] ?? '') === 'reader@example.org');
check('C5 scope is exactly the one asked for', ($cl['scope'] ?? '') === GoogleDirectory::SCOPE_USERS);
check('C6 audience is Google\'s token address', ($cl['aud'] ?? '') === 'https://oauth2.googleapis.com/token');
check('C7 lifetime under an hour', ($cl['iat'] ?? 0) === $now && ($cl['exp'] ?? 0) > $now && ($cl['exp'] ?? 0) - $now <= 3600);
check('C8 the signature VERIFIES with the public key', openssl_verify(($parts[0] ?? '') . '.' . ($parts[1] ?? ''), $b64d($parts[2] ?? ''), $pubPem, OPENSSL_ALGO_SHA256) === 1);
check('C9 two scopes are joined by a space', (json_decode($b64d(explode('.', (string) GoogleDirectory::buildAssertion($creds, [GoogleDirectory::SCOPE_GROUPS, GoogleDirectory::SCOPE_MEMBERS], $now))[1]), true)['scope'] ?? '') === GoogleDirectory::SCOPE_GROUPS . ' ' . GoogleDirectory::SCOPE_MEMBERS);
check('C10 a key that will not sign gives null, not a broken request', GoogleDirectory::buildAssertion(['privateKey' => 'junk'] + $creds, [GoogleDirectory::SCOPE_USERS], $now) === null);

// =============================================================================
echo "D. Reading pages\n";
$p = GoogleDirectory::parseUsersPage(['users' => [
    ['primaryEmail' => 'A@x.org', 'aliases' => ['a.alias@x.org', 'bad'], 'suspended' => false],
    ['primaryEmail' => 'b@x.org', 'suspended' => true],
    ['primaryEmail' => 'c@x.org', 'archived' => true],
    ['primaryEmail' => 'd@x.org', 'suspended' => 'false'],   // only a real `true` switches somebody off
    ['primaryEmail' => 'junk'],
    'not a row',
], 'nextPageToken' => 'tok_1-2=']);
check('D1 ok, next token kept', $p['ok'] === true && $p['next'] === 'tok_1-2=');
check('D2 suspended reads as switched off', ($p['addresses']['b@x.org'] ?? null) === false);
check('D3 archived reads as switched off', ($p['addresses']['c@x.org'] ?? null) === false);
check('D4 a non-boolean "suspended" is NOT switched off', ($p['addresses']['d@x.org'] ?? null) === true);
check('D5 aliases count and share the person\'s state', ($p['addresses']['a.alias@x.org'] ?? null) === true && ($p['addresses']['a@x.org'] ?? null) === true);
check('D6 junk rows skipped; people counted once each', $p['people'] === 4);
check('D7 no users field is an EMPTY list, not an error', GoogleDirectory::parseUsersPage([])['ok'] === true && GoogleDirectory::parseUsersPage([])['people'] === 0);
check('D8 users that is not a list is refused', GoogleDirectory::parseUsersPage(['users' => 'x'])['ok'] === false);
check('D9 an error field is refused', GoogleDirectory::parseUsersPage(['error' => ['code' => 403]])['ok'] === false);
check('D10 a page token with a slash-space or markup is refused', GoogleDirectory::parseUsersPage(['users' => [], 'nextPageToken' => "a b<"])['ok'] === false);
$rep = GoogleDirectory::parseUsersPage(['users' => [['primaryEmail' => 'z@x.org', 'suspended' => true, 'aliases' => ['z2@x.org']], ['primaryEmail' => 'z@x.org']]]);
check('D11 a repeat keeps the ON reading', ($rep['addresses']['z@x.org'] ?? null) === true);
$g = GoogleDirectory::parseGroupsPage(['groups' => [
    ['email' => 'Finance@x.org', 'aliases' => ['fin@x.org'], 'nonEditableAliases' => ['finance@x.org.test-google-a.com']],
    ['email' => 'staff@x.org'],
]]);
check('D12 groups: address, aliases and non-editable aliases, lower case', $g['ok'] === true && $g['groups'] === ['finance@x.org', 'fin@x.org', 'finance@x.org.test-google-a.com', 'staff@x.org']);
check('D13 no groups field is an empty list', GoogleDirectory::parseGroupsPage([])['groups'] === [] && GoogleDirectory::parseGroupsPage([])['ok'] === true);
check('D14 groups: an error field is refused', GoogleDirectory::parseGroupsPage(['error' => 1])['ok'] === false);

// =============================================================================
echo "E. The whole read, against a fake Google\n";
/**
 * A fake Google. `$script` maps a request kind to an answer; every call is kept.
 *
 * @param array<string, array{status: int, body: string}|list<array{status: int, body: string}>> $script
 */
function fake(array $script, array &$log): callable
{
    return static function (string $method, string $url, array $headers, ?string $body) use ($script, &$log): array {
        $log[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        if ($method === 'POST') {
            $a = $script['token'] ?? ['status' => 200, 'body' => json_encode(['access_token' => str_repeat('t', 40), 'expires_in' => 3600])];
            return $a;
        }
        $key = str_contains($url, '/users?') ? 'users' : 'groups';
        $seq = $script[$key] ?? ['status' => 200, 'body' => '{}'];
        if (isset($seq['status']) === true) {
            return $seq;
        }
        $n = count(array_filter($log, static fn (array $l): bool => $l['method'] === 'GET'));

        return $seq[min($n, count($seq)) - 1];
    };
}
$ok = static fn (array $b): array => ['status' => 200, 'body' => (string) json_encode($b)];

$log = [];
$r = GoogleDirectory::fetchDirectory($creds, fake(['users' => [
    $ok(['users' => [['primaryEmail' => 'a@x.org'], ['primaryEmail' => 'b@x.org', 'suspended' => true]], 'nextPageToken' => 'P2']),
    $ok(['users' => [['primaryEmail' => 'c@x.org']]]),
]], $log), $now);
check('E1 two pages are read and added up', $r['outcome'] === 'done' && $r['people'] === 3 && count($r['addresses']) === 3 && $r['addresses']['b@x.org'] === false);
check('E2 one token request, two reads', count($log) === 3 && $log[0]['method'] === 'POST' && $log[1]['method'] === 'GET' && $log[2]['method'] === 'GET');
check('E3 the token request goes ONLY to Google\'s token address', $log[0]['url'] === 'https://oauth2.googleapis.com/token');
check('E4 it asks with the jwt-bearer grant and a three-part assertion', str_contains((string) $log[0]['body'], 'grant_type=urn%3Aietf%3Aparams%3Aoauth%3Agrant-type%3Ajwt-bearer')
    && preg_match('/assertion=[\w\-]+\.[\w\-]+\.[\w\-]+/', (string) $log[0]['body']) === 1);
check('E5 reads go to the Directory address, as GET, with the bearer token', str_starts_with($log[1]['url'], 'https://admin.googleapis.com/admin/directory/v1/users?')
    && in_array('Authorization: Bearer ' . str_repeat('t', 40), $log[1]['headers'], true));
check('E6 only the fields the portal needs are asked for', str_contains($log[1]['url'], rawurlencode('users(primaryEmail,suspended,archived,aliases)')));
check('E7 the second read carries the page token', str_contains($log[2]['url'], 'pageToken=P2') && str_contains($log[1]['url'], 'pageToken') === false);
check('E8 the signed request asks for the users permission only', (function () use ($log, $b64d): bool {
    parse_str((string) $log[0]['body'], $f);
    $c = json_decode($b64d(explode('.', (string) ($f['assertion'] ?? ''))[1] ?? ''), true);
    return ($c['scope'] ?? '') === GoogleDirectory::SCOPE_USERS;
})());
foreach ([
    'token refused (400)' => [['token' => ['status' => 400, 'body' => '{"error":"unauthorized_client"}']], 'no_token'],
    'token refused (401)' => [['token' => ['status' => 401, 'body' => '{}']], 'no_token'],
    'token has no token in it' => [['token' => ['status' => 200, 'body' => '{"access_token":""}']], 'no_token'],
    'token not json' => [['token' => ['status' => 200, 'body' => 'x']], 'no_token'],
    'token host down (0)' => [['token' => ['status' => 0, 'body' => '']], 'unreachable'],
    'token 503' => [['token' => ['status' => 503, 'body' => '']], 'unreachable'],
    'read 403' => [['users' => ['status' => 403, 'body' => '{}']], 'no_permission'],
    'read 401' => [['users' => ['status' => 401, 'body' => '{}']], 'no_permission'],
    'read 429' => [['users' => ['status' => 429, 'body' => '{}']], 'unreachable'],
    'read 500' => [['users' => ['status' => 500, 'body' => '{}']], 'unreachable'],
    'read nothing came back' => [['users' => ['status' => 0, 'body' => '']], 'unreachable'],
    'read not json' => [['users' => ['status' => 200, 'body' => 'x']], 'bad_answer'],
    'read users not a list' => [['users' => $ok(['users' => 5])], 'bad_answer'],
    'read 404' => [['users' => ['status' => 404, 'body' => '{}']], 'bad_answer'],
] as $name => [$script, $want]) {
    $l = [];
    $x = GoogleDirectory::fetchDirectory($creds, fake($script, $l), $now);
    check('E9 ' . $name . ' -> ' . $want . ', and NO addresses are handed back', $x['outcome'] === $want && $x['addresses'] === [] && $x['people'] === 0, $x['outcome']);
}
$l = [];
$x = GoogleDirectory::fetchDirectory($creds, fake(['users' => $ok(['users' => [['primaryEmail' => 'a@x.org']], 'nextPageToken' => 'again'])], $l), $now);
check('E10 a list that never ends is refused whole, not acted on part-way', $x['outcome'] === 'bad_answer' && $x['addresses'] === [] && count($l) === 1 + GoogleDirectory::MAX_PAGES, $x['outcome'] . ' ' . count($l));
$l = [];
$x = GoogleDirectory::fetchDirectory($creds, fake(['users' => $ok([])], $l), $now);
check('E11 an empty Workspace is "done, 0 people" here (DirectorySync::plan() then refuses it as empty)', $x['outcome'] === 'done' && $x['people'] === 0);
$plan = DirectorySync::plan($x['addresses'], $x['people'], 50, [['userID' => 1, 'email' => 'a@x.org', 'on' => true, 'protected' => false]], [], 20);
check('E12 ... and plan() refuses it, so nobody is switched off', $plan['refusal'] === DirectorySync::OUTCOME_EMPTY, (string) $plan['refusal']);
$l = [];
$x = GoogleDirectory::fetchDirectory(['privateKey' => 'junk'] + $creds, fake([], $l), $now);
check('E13 a key that will not sign makes no request at all', $x['outcome'] === 'not_set_up' && $l === []);

// =============================================================================
echo "F. A person's groups\n";
$l = [];
$x = GoogleDirectory::groupsOfPerson($creds, ' Jane@Example.org ', fake(['groups' => [
    $ok(['groups' => [['email' => 'Finance@x.org', 'aliases' => ['fin@x.org']]], 'nextPageToken' => 'G2']),
    $ok(['groups' => [['email' => 'staff@x.org']]]),
]], $l), $now);
check('F1 groups from both pages, addresses and aliases', $x['outcome'] === 'done' && $x['groups'] === ['finance@x.org', 'fin@x.org', 'staff@x.org'], json_encode($x));
check('F2 the person is asked for by userKey, address encoded', str_contains($l[1]['url'], 'groups?userKey=jane%40example.org&'));
check('F3 the signed request asks for the two group permissions', (function () use ($l, $b64d): bool {
    parse_str((string) $l[0]['body'], $f);
    $c = json_decode($b64d(explode('.', (string) ($f['assertion'] ?? ''))[1] ?? ''), true);
    return ($c['scope'] ?? '') === GoogleDirectory::SCOPE_GROUPS . ' ' . GoogleDirectory::SCOPE_MEMBERS;
})());
$l = [];
$x = GoogleDirectory::groupsOfPerson($creds, 'x@gmail.com', fake(['groups' => ['status' => 404, 'body' => '{}']], $l), $now);
check('F4 404 is "not in the Workspace", never "in no group"', $x['outcome'] === 'not_found' && $x['groups'] === []);
$l = [];
$x = GoogleDirectory::groupsOfPerson($creds, 'x@y.org', fake(['groups' => $ok([])], $l), $now);
check('F5 a person in no group is done with an EMPTY list (a real answer)', $x['outcome'] === 'done' && $x['groups'] === []);
foreach (['403' => ['status' => 403, 'body' => '{}'], '500' => ['status' => 500, 'body' => ''], 'junk' => ['status' => 200, 'body' => 'x']] as $n => $ans) {
    $l = [];
    $x = GoogleDirectory::groupsOfPerson($creds, 'x@y.org', fake(['groups' => $ans], $l), $now);
    check('F6 ' . $n . ' is not a list (nothing may change on it)', $x['outcome'] !== 'done' && $x['groups'] === [], $x['outcome']);
}
check('F7 a bad address asks nothing', GoogleDirectory::groupsOfPerson($creds, 'not an address', fake([], $l), $now)['outcome'] === 'not_set_up');
$l = [];
$x = GoogleDirectory::groupsOfPerson($creds, 'x@y.org', fake(['groups' => $ok(['groups' => [['email' => 'a@x.org']], 'nextPageToken' => 'again'])], $l), $now);
check('F8 a list that never ends is refused, not half-read', $x['outcome'] === 'bad_answer' && $x['groups'] === []);
check('F9 the sign-in wording for each outcome is fixed words, never a reply', (function (): bool {
    foreach (['done', 'not_found', 'no_permission', 'no_token', 'unreachable', 'bad_answer', 'zzz'] as $o) {
        $w = SsoGroupRoles::googleWhy($o);
        if ($w === '' || str_contains($w, '@') === true) {
            return false;
        }
    }
    return true;
})());

// =============================================================================
echo "G. The nightly rules\n";
$why = static fn (string $mode, bool $ready, string $src, ?string $hand): ?string => DirectorySync::whyNightlyRefused($mode, $ready, $src, $hand);
check('G1 off is never visited', $why('off', true, 'own', 'x') === 'off');
check('G2 not set up', $why('on', false, 'none', 'x') === 'not_set_up' && $why('preview', true, 'none', null) === 'not_set_up');
check('G3 shared details are refused, in preview and on', $why('preview', true, 'shared', 'x') === 'shared_creds' && $why('on', true, 'shared', 'x') === 'shared_creds');
check('G4 On before anybody ran it by hand is refused', $why('on', true, 'own', null) === 'needs_hand_run');
check('G5 On after a hand run may go', $why('on', true, 'own', '2026-12-18 03:00:00') === null);
check('G6 Preview needs no hand run (it changes nobody)', $why('preview', true, 'own', null) === null);
check('G7 shared outranks needs_hand_run (the more basic refusal is said first)', $why('on', true, 'shared', null) === 'shared_creds');
check('G8 an unknown mode is treated as off', $why('weird', true, 'own', 'x') === 'off');

// =============================================================================
echo "H. The words\n";
foreach (['done', 'preview', 'empty', 'shrunk', 'over_cap', 'no_token', 'no_permission', 'unreachable', 'bad_answer', 'not_set_up', 'could_not_read', 'busy', 'off', 'shared_creds', 'needs_hand_run'] as $o) {
    $m = DirectorySync::outcomeWords($o, 20, 'ms365');
    $gg = DirectorySync::outcomeWords($o, 20, 'google');
    check('H1 ' . $o . ' has words for both, never the fallback', str_contains($m, 'does not recognise') === false && str_contains($gg, 'does not recognise') === false);
}
check('H2 Google sentences name Google and not Microsoft', (function (): bool {
    foreach (['empty', 'shrunk', 'no_token', 'no_permission', 'unreachable', 'bad_answer', 'not_set_up'] as $o) {
        $w = DirectorySync::outcomeWords($o, 20, 'google');
        if (str_contains($w, 'Microsoft') === true || str_contains($w, 'Google') === false) {
            return false;
        }
    }
    return true;
})());
check('H3 Microsoft sentences are the ones they were', str_contains(DirectorySync::outcomeWords('no_permission', 20), 'User.Read.All') && str_contains(DirectorySync::outcomeWords('no_permission', 20, 'ms365'), 'User.Read.All'));
check('H4 the shared-details refusal is worded for both', str_contains((string) DirectorySync::whyNotAllowed('shared', false, 'google'), 'service account') && str_contains((string) DirectorySync::whyNotAllowed('shared', false), 'Microsoft'));
check('H5 a global administrator is not refused, nor is an organisation with its own details', DirectorySync::whyNotAllowed('shared', true, 'google') === null && DirectorySync::whyNotAllowed('own', false, 'google') === null);
check('H6 provider names', DirectorySync::providerName('google') === 'Google Workspace' && DirectorySync::providerName('ms365') === 'Microsoft');
check('H7 the new setting is locked in the general editor', SsoGroupRoles::lockedInGeneralEditor(SsoGroupRoles::KEY_MODE_GOOGLE) === true && SsoGroupRoles::lockedInGeneralEditor('auth.ssoGroups.GOOGLE.mode') === true);
check('H8 the plan still works with Google group addresses as group references', (function (): bool {
    $plan = SsoGroupRoles::plan([['groupRef' => 'finance@x.org', 'roleKey' => 'treasurer']], ['finance@x.org'], [], [], []);
    return $plan['grant'] === ['treasurer'];
})());
check('H9 a Google rule never matches a group the person is not in', (function (): bool {
    $plan = SsoGroupRoles::plan([['groupRef' => 'finance@x.org', 'roleKey' => 'treasurer']], ['staff@x.org'], [], [], []);
    return $plan['grant'] === [];
})());

// =============================================================================
echo "I. The code's own shape\n";
$read = static fn (string $rel): string => (string) file_get_contents($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel));
$saveSrc = $read('web/_apps/admin/integrations/google-directory/save.php');
// Take out comments with the tokeniser, so a sentence in a comment cannot answer for the code.
$codeOnly = static function (string $src): string {
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t) === true) {
            if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
                continue;
            }
            $out .= $t[1];
        } else {
            $out .= $t;
        }
    }
    return $out;
};
$saveCode = $codeOnly($saveSrc);
check('I1 the key is sealed before it is stored', preg_match('/SecretSettings::seal\(\$keyRaw\)/', $saveCode) === 1 && preg_match('/\$write\(GoogleDirectory::KEY_SERVICE_KEY,\s*\$sealed,\s*1\)/', $saveCode) === 1);
check('I2 the key is never given to a log, message or flash', preg_match('/(Logger::\w+|\$finish)\([^;]*\$(keyRaw|keyText|parsed\[\'privateKey\'\])/s', $saveCode) === 0);
check('I3 a refused seal stores nothing (no plain-text fallback)', preg_match('/if \(\$sealed === null \|\| \$sealed === \'\'\) \{\s*\$finish\(/', $saveCode) === 1);
$cron = $codeOnly($read('web/_apps/cron/directory-sync.php'));
$gatePos  = strpos($cron, 'hash_equals(');
$beganPos = strpos($cron, "ScheduledJobs::began(");
check('I4 the nightly page checks its token BEFORE it records that it began', $gatePos !== false && $beganPos !== false && $gatePos < $beganPos);
check('I5 an empty token is refused', str_contains($cron, "\$expected === ''") === true && str_contains($cron, "exit('Forbidden')") === true);
check('I6 it finishes, and says only counts', str_contains($cron, "ScheduledJobs::finished(\$db, 'cron/directory-sync'") === true && str_contains($cron, 'echo') === true);
$auth = $codeOnly($read('web/_core/Auth.php'));
$gStart = strpos($auth, 'function callbackGoogle');
$gGroups = strpos($auth, 'reconcileGoogleAtSignIn', $gStart === false ? 0 : $gStart);
$gSession = strpos($auth, 'self::beginSessionFor($userId)', $gStart === false ? 0 : $gStart);
check('I7 the Google sign-in asks for groups AFTER the session exists', $gStart !== false && $gGroups !== false && $gSession !== false && $gGroups > $gSession);
check('I8 the nightly job is listed, called once a night, and held to 36 hours', (function (): bool {
    $j = \Portal\Core\ScheduledJobs::JOBS['cron/directory-sync'] ?? null;
    $c = \Portal\Core\ScheduledJobs::CALLING['cron/directory-sync'] ?? null;
    return $j !== null && $c !== null && $j['token'] === 'directorysync.cron_token' && $j['overdue'] === \Portal\Core\ScheduledJobs::OVERDUE_NIGHTLY
        && $c['every'] === 'once a night' && $c['param'] === 'key';
})());
$prov = $codeOnly($read('web/_core/DirectorySync.php'));
check('I9 a nightly run is context-forced to its organisation and never throws out of the job', str_contains($prov, 'Site::forceContext($siteId)') === true
    && preg_match('/function runNightly.*catch \(\\\\Throwable \$e\)/s', $prov) === 1);
check('I10 changing the directory forgets what was seen and puts On back to Preview', str_contains($prov, '`lastSeenCount` = NULL') === true
    && str_contains($prov, "IF(`syncMode` = 'on', 'preview', `syncMode`)") === true);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
