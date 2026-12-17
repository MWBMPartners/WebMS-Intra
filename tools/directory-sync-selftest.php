<?php
// Path: tools/directory-sync-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Self-test: directory user sync (Microsoft 365 / Google Workspace) 🔄
 * -----------------------------------------------------------------------------
 * Proves the rules in `Portal\Core\DirectorySyncPlan` (who is created, switched
 * off, brought back or left alone), the readers in `Portal\Core\DirectoryFetch`
 * (Microsoft Graph and the Google Admin SDK, driven through a FAKE transport so
 * nothing touches the internet) and the whole of `Portal\Core\DirectorySync`
 * against a real database.
 *
 *   A  the plan, pure (no database): every rule in the class header
 *   B  the readers, with a fake transport: paging, guests, disabled people, the
 *      "next page" link that points at another host, every failure word, an
 *      empty directory, the page cap, the Google sign-in assertion, and that no
 *      error ever carries a secret
 *   C  `DirectorySync::run()` against a database: preview changes nothing, a
 *      run is refused until previewed, create / switch off / return, erased and
 *      merged-away accounts, offboarding, a failed read changes NOTHING, the
 *      safety stop, the one-run-at-a-time lock, what the run record holds
 *   D  PLANTED FAULTS: each important guard is removed in a COPY of the rule,
 *      and the same scenario that passes on the real rule must FAIL on the copy.
 *      A test that cannot fail proves nothing.
 *
 * HOW TO RUN IT
 *   php tools/directory-sync-selftest.php                      (A, B, D only)
 *   SELFTEST_DB_NAME=selftest_directorysync php tools/directory-sync-selftest.php
 *
 *   SELFTEST_DB_HOST (127.0.0.1)  SELFTEST_DB_PORT (3306)  SELFTEST_DB_USER (root)
 *   SELFTEST_DB_PASS ('')  SELFTEST_DB_NAME (must start selftest_; built from
 *   web/_sql/full_schema.sql; every row in it is deleted by this test).
 *
 *   No SELFTEST_DB_NAME: section C is SKIPPED, said loudly, exit 0.
 *   SELFTEST_DB_NAME set but unreachable or not loaded: REFUSED, exit 2 (a
 *   test configured to look at a database and unable to must not read as a pass).
 *
 * WHAT IT CANNOT PROVE: the real cURL transport, real Microsoft / Google
 * answers, the admin pages and the scheduled-job address.
 *
 * Exit: 0 all pass (or C skipped), 1 any failure, 2 refused.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

$sep  = DIRECTORY_SEPARATOR;
$repo = dirname(__DIR__);
$core = $repo . $sep . 'web' . $sep . '_core';

if (defined('PORTAL_CORE') === false) {
    define('PORTAL_CORE', $core);
}

$GLOBALS['ds_pass'] = 0;
$GLOBALS['ds_fail'] = 0;
$GLOBALS['ds_sect'] = [];
$GLOBALS['ds_cur']  = '';

function section(string $name): void
{
    $GLOBALS['ds_cur'] = $name;
    $GLOBALS['ds_sect'][$name] = ['pass' => 0, 'fail' => 0];
    echo "\n{$name}\n";
}

function check(string $label, bool $ok, string $detail = ''): void
{
    $cur = $GLOBALS['ds_cur'];
    if ($ok === true) {
        $GLOBALS['ds_pass']++;
        $GLOBALS['ds_sect'][$cur]['pass']++;
        echo "  ✓ {$label}\n";
        return;
    }
    $GLOBALS['ds_fail']++;
    $GLOBALS['ds_sect'][$cur]['fail']++;
    echo "  ✗ {$label}" . ($detail === '' ? '' : " — {$detail}") . "\n";
}

function refuse(string $why): never
{
    fwrite(STDERR, "REFUSED: {$why}\nNothing was checked. This is not a pass.\n");
    exit(2);
}

foreach (['DirectorySyncPlan', 'DirectoryFetchException', 'DirectoryFetch'] as $class) {
    require_once $core . $sep . $class . '.php';
}
if (function_exists('openssl_pkey_new') === false) {
    refuse('this test needs the openssl extension (Google sign-in assertion)');
}

use Portal\Core\DirectoryFetch;
use Portal\Core\DirectoryFetchException;
use Portal\Core\DirectorySyncPlan;

// =============================================================================
// 🧰 Plan helpers
// =============================================================================
const NOW   = 1_800_000_000;
const GRACE = 86400;

/** @return array<string,mixed> One account as DirectorySync::loadAccounts() would describe it. */
function acct(int $id, array $over = []): array
{
    return $over + [
        'userID' => $id, 'name' => 'Person ' . $id, 'email' => "u{$id}@example.test", 'accountOn' => true,
        'membership' => 'active', 'erased' => false, 'merged' => false, 'admin' => false,
        'openOffboarding' => false, 'openErasure' => false,
    ];
}

/** @return array<string,mixed> One directory person. */
function dper(int $id, bool $active = true, string $alt = '', ?string $email = null): array
{
    return ['id' => "d{$id}", 'email' => $email ?? "u{$id}@example.test", 'altEmail' => $alt, 'name' => 'Dir ' . $id, 'active' => $active];
}

function dkey(int $id): string
{
    return DirectorySyncPlan::directoryKey('ms365', "d{$id}");
}

/** @return array<string,mixed> */
function drow(?int $userId, ?int $gone = null, bool $bySync = false): array
{
    return ['userID' => $userId, 'goneSinceUtc' => $gone, 'switchedOffBySync' => $bySync];
}

/** @return array<string,mixed> */
function opts(array $over = []): array
{
    return $over + [
        'provider' => 'ms365', 'createAccounts' => true, 'creationAllowed' => true, 'switchOffLeavers' => true,
        'graceSeconds' => GRACE, 'nowUtc' => NOW, 'maxSwitchOffPercent' => 20, 'confirmLarge' => false,
    ];
}

/**
 * The one action for a person, as "kind" or "kind/reason" ('none' when the plan says nothing).
 *
 * @param array{actions:list<array<string,mixed>>} $plan
 */
function said(array $plan, int $userId): string
{
    $out = [];
    foreach ($plan['actions'] as $a) {
        if (($a['userID'] ?? null) === $userId) {
            $out[] = $a['kind'] . (isset($a['reason']) === true ? '/' . $a['reason'] : '');
        }
    }

    return $out === [] ? 'none' : implode(',', $out);
}

/** The action for a directory person who has no account yet, by email. */
function saidEmail(array $plan, string $email): string
{
    foreach ($plan['actions'] as $a) {
        if ($a['email'] === $email) {
            return $a['kind'] . (isset($a['reason']) === true ? '/' . $a['reason'] : '');
        }
    }

    return 'none';
}

/**
 * A directory of $present people (ids 1..$present, all managed, all in), plus
 * $leavers managed people (ids 1001..) who are not listed. Returns the plan.
 *
 * @param class-string $P
 */
function safety(string $P, int $present, int $leavers, array $over = []): array
{
    $dir = $acc = $rows = [];
    for ($i = 1; $i <= $present; $i++) {
        $dir[] = dper($i);
        $acc[] = acct($i);
        $rows[dkey($i)] = drow($i);
    }
    for ($i = 1001; $i < 1001 + $leavers; $i++) {
        $acc[] = acct($i);
        $rows[dkey($i)] = drow($i, NOW - GRACE - 10);
    }

    return $P::build($dir, $acc, $rows, opts($over));
}

// =============================================================================
// 📋 The plan scenarios. Each returns TRUE when the guard behaves. Section A runs
//    them on the real rule; section D on a copy with one guard taken out.
// =============================================================================
/** @var array<string, callable(string):bool> $S */
$S = [];

$S['erased row is never created again'] = static function (string $P): bool {
    $plan = $P::build([dper(1), dper(2)], [acct(2)], [dkey(1) => drow(null), dkey(2) => drow(2)], opts());

    return saidEmail($plan, 'u1@example.test') === 'hold/erased' && $plan['counts']['create'] === 0;
};
$S['row whose account is gone from the list is held as erased'] = static function (string $P): bool {
    $plan = $P::build([dper(1)], [], [dkey(1) => drow(77)], opts());

    return saidEmail($plan, 'u1@example.test') === 'hold/erased';
};
$S['administrator is never switched off'] = static function (string $P): bool {
    $plan = $P::build([dper(2)], [acct(1, ['admin' => true]), acct(2)], [dkey(1) => drow(1, NOW - GRACE - 5), dkey(2) => drow(2)], opts());

    return said($plan, 1) === 'hold/administrator';
};
$S['unmanaged account absent from the directory is never switched off'] = static function (string $P): bool {
    $plan = $P::build([dper(2)], [acct(1), acct(2)], [dkey(2) => drow(2)], opts(['graceSeconds' => 0]));

    return said($plan, 1) === 'none';
};
$S['safety stop blocks a mass switch-off'] = static function (string $P): bool {
    $plan = safety($P, 10, 5);   // 5 of 15 = 33 per cent

    return $plan['blocked'] === 'too_many_leavers' && $plan['counts']['switch_off'] === 0 && $plan['counts']['hold'] >= 5;
};
$S['a person the sync did not switch off is not revived'] = static function (string $P): bool {
    $plan = $P::build([dper(1)], [acct(1, ['accountOn' => false])], [dkey(1) => drow(1, null, false)], opts());

    return said($plan, 1) === 'hold/switched_off_by_administrator';
};
$S['offboarded person is not brought back'] = static function (string $P): bool {
    $plan = $P::build([dper(1)], [acct(1, ['accountOn' => false, 'openOffboarding' => true])], [dkey(1) => drow(1, 5, true)], opts());

    return said($plan, 1) === 'hold/offboarded';
};
$S['waiting erasure request is not brought back'] = static function (string $P): bool {
    $plan = $P::build([dper(1)], [acct(1, ['accountOn' => false, 'openErasure' => true])], [dkey(1) => drow(1, 5, true)], opts());

    return said($plan, 1) === 'hold/erasure_waiting';
};
$S['merged-away account is never switched off'] = static function (string $P): bool {
    $plan = $P::build([dper(2)], [acct(1, ['merged' => true]), acct(2)], [dkey(1) => drow(1, NOW - GRACE - 5), dkey(2) => drow(2)], opts());

    return said($plan, 1) === 'hold/merged';
};
$S['erased account is never switched off'] = static function (string $P): bool {
    $plan = $P::build([dper(2)], [acct(1, ['erased' => true]), acct(2)], [dkey(1) => drow(1, NOW - GRACE - 5), dkey(2) => drow(2)], opts());

    return said($plan, 1) === 'hold/erased';
};
$S['account with no membership here is never touched'] = static function (string $P): bool {
    $plan = $P::build([dper(2)], [acct(1, ['membership' => 'none']), acct(2)], [dkey(1) => drow(1, NOW - GRACE - 5), dkey(2) => drow(2)], opts());

    return said($plan, 1) === 'hold/other_organisation';
};
$S['waiting period is respected'] = static function (string $P): bool {
    $plan = $P::build([dper(2)], [acct(1), acct(2)], [dkey(1) => drow(1, NOW - GRACE + 1), dkey(2) => drow(2)], opts());

    return said($plan, 1) === 'wait';
};

// ---- A ----------------------------------------------------------------------
section('A. The plan (no database)');
$P = DirectorySyncPlan::class;

$plan = $P::build([dper(1)], [], [], opts());
check('A1 a new person is created', saidEmail($plan, 'u1@example.test') === 'create' && $plan['counts']['create'] === 1);
$plan = $P::build([dper(1)], [], [], opts(['createAccounts' => false]));
check('A2 creation switched off in the sync: held as creation_off', saidEmail($plan, 'u1@example.test') === 'hold/creation_off');
$plan = $P::build([dper(1)], [], [], opts(['creationAllowed' => false]));
check('A3 SsoNewAccounts refuses: held as creation_refused', saidEmail($plan, 'u1@example.test') === 'hold/creation_refused');
$plan = $P::build([dper(1)], [], [], opts(['createAccounts' => false, 'creationAllowed' => false]));
check('A3b both off: creation_off is the word (the sync\'s own switch first)', saidEmail($plan, 'u1@example.test') === 'hold/creation_off');

foreach ($S as $name => $fn) {
    check('A4 ' . $name, $fn($P) === true);
}

$plan = $P::build([dper(1)], [acct(1, ['membership' => 'none'])], [], opts());
check('A5 matched by address but no membership here: other_organisation, not created, not touched', said($plan, 1) === 'hold/other_organisation' && $plan['counts']['create'] === 0);
$plan = $P::build([dper(1)], [acct(1, ['erased' => true])], [], opts());
check('A6 matched account that is erased (no row): held, never created', said($plan, 1) === 'hold/erased');
$plan = $P::build([dper(1)], [acct(1, ['merged' => true])], [], opts());
check('A7 matched account that is merged away (no row): held', said($plan, 1) === 'hold/merged');

// grace period
$mk = static fn (?int $gone) => $P::build([dper(2)], [acct(1), acct(2)], [dkey(1) => drow(1, $gone), dkey(2) => drow(2)], opts());
$r = $mk(null);
$a = array_values(array_filter($r['actions'], static fn ($x) => $x['userID'] === 1))[0] ?? [];
check('A8 first seen missing: mark_gone, due at now + grace', ($a['kind'] ?? '') === 'mark_gone' && ($a['dueAtUtc'] ?? 0) === NOW + GRACE);
$r = $mk(NOW - GRACE + 1);
$a = array_values(array_filter($r['actions'], static fn ($x) => $x['userID'] === 1))[0] ?? [];
check('A9 one second short of the grace: wait, due as recorded', ($a['kind'] ?? '') === 'wait' && ($a['dueAtUtc'] ?? 0) === NOW + 1);
check('A10 exactly at the grace: switch_off', said($mk(NOW - GRACE), 1) === 'switch_off');
check('A11 past the grace: switch_off', said($mk(NOW - GRACE - 99999), 1) === 'switch_off');
$r = $P::build([dper(2)], [acct(1), acct(2)], [dkey(1) => drow(1), dkey(2) => drow(2)], opts(['graceSeconds' => 0]));
check('A12 grace of nothing: switched off straight away', said($r, 1) === 'switch_off');

// disabled directory person = leaver
$r = $P::build([dper(1, false), dper(2)], [acct(1), acct(2)], [dkey(1) => drow(1), dkey(2) => drow(2)], opts());
check('A13 a disabled directory person is treated as a leaver (mark_gone)', said($r, 1) === 'mark_gone');
$r = $P::build([dper(1, false), dper(2)], [acct(1), acct(2)], [dkey(1) => drow(1, NOW - GRACE), dkey(2) => drow(2)], opts());
check('A13b …and switched off after the grace', said($r, 1) === 'switch_off');
$r = $P::build([dper(1, false), dper(2)], [], [], opts());
check('A14 a disabled person with no account is never created', saidEmail($r, 'u1@example.test') === 'none');

// returning people
$r = $P::build([dper(1), dper(2)], [acct(1, ['accountOn' => false, 'membership' => 'off']), acct(2)], [dkey(1) => drow(1, NOW - 10, true), dkey(2) => drow(2)], opts());
check('A15 returns after the sync switched them off: switch_on', said($r, 1) === 'switch_on');
$r = $P::build([dper(1)], [acct(1, ['accountOn' => true, 'membership' => 'off'])], [dkey(1) => drow(1, null, true)], opts());
check('A15b account on but membership off, switched off by the sync: switch_on', said($r, 1) === 'switch_on');
$r = $P::build([dper(1)], [acct(1, ['accountOn' => false])], [dkey(1) => drow(1, null, false)], opts());
check('A16 off but not by the sync: held as switched_off_by_administrator', said($r, 1) === 'hold/switched_off_by_administrator');
$r = $P::build([dper(1)], [acct(1, ['accountOn' => false])], [], opts());
check('A16b off, matched by address, no row at all: held as switched_off_by_administrator', said($r, 1) === 'hold/switched_off_by_administrator');
$r = $P::build([], [acct(1)], [dkey(1) => drow(1, 100, true)], opts(['nowUtc' => 100000]));
check('A16c switched off by the sync, switched back ON by an administrator, still absent: left on (kept_on_by_administrator)', said($r, 1) === 'hold/kept_on_by_administrator');
$r = $P::build([dper(1)], [acct(1)], [dkey(1) => drow(1, NOW - 50, true)], opts());
check('A17 an administrator switched them back on and they are listed: record (flags cleared), never switch_off', said($r, 1) === 'record');
$r = $P::build([dper(1)], [acct(1)], [dkey(1) => drow(1, NOW - 50, false)], opts());
check('A17b listed again after being marked gone: record clears the mark', said($r, 1) === 'record');
$r = $P::build([dper(1)], [acct(1)], [dkey(1) => drow(1)], opts());
check('A17c listed and settled: unchanged', said($r, 1) === 'unchanged');
$r = $P::build([dper(1)], [acct(1)], [], opts());
check('A17d listed, matched by address, no row yet: record (starts being managed)', said($r, 1) === 'record');

// leavers_off
$r = $P::build([dper(2)], [acct(1), acct(2)], [dkey(1) => drow(1, NOW - GRACE - 1), dkey(2) => drow(2)], opts(['switchOffLeavers' => false]));
check('A18 switching off not turned on: leavers_off, nobody switched off', said($r, 1) === 'hold/leavers_off' && $r['counts']['switch_off'] === 0);

// safety stop boundaries
$r = safety($P, 0, 3, ['maxSwitchOffPercent' => 1]);
check('A19 exactly three leavers: never blocked, however high the percentage', $r['blocked'] === null && $r['counts']['switch_off'] === 3);
$r = safety($P, 16, 4);   // 4 of 20 = exactly 20 per cent
check('A20 four of twenty at a 20 per cent limit: not blocked (exactly at the limit)', $r['blocked'] === null && $r['counts']['switch_off'] === 4);
$r = safety($P, 15, 4);   // 4 of 19
check('A21 four of nineteen at 20 per cent: blocked', $r['blocked'] === 'too_many_leavers' && $r['counts']['switch_off'] === 0);
$r = safety($P, 10, 5, ['confirmLarge' => true]);
check('A22 an administrator confirming a large switch-off overrides the stop', $r['blocked'] === null && $r['counts']['switch_off'] === 5);
$r = safety($P, 10, 5, ['maxSwitchOffPercent' => 100]);
check('A22b a 100 per cent limit never blocks', $r['blocked'] === null && $r['counts']['switch_off'] === 5);
$r = safety($P, 10, 5);
check('A22c the blocked people are reported as held too_many_leavers', count(array_filter($r['actions'], static fn ($x) => ($x['reason'] ?? '') === 'too_many_leavers')) === 5);

// duplicates and matching
$r = $P::build([dper(1), dper(1)], [], [], opts());
check('A23 one person listed twice is created once', $r['counts']['create'] === 1);
$r = $P::build([dper(1, true, 'alias@example.test', 'upn@example.test')], [acct(1, ['email' => 'alias@example.test'])], [], opts());
check('A24 matched by the alternative address (invited by mail address): no second account', said($r, 1) === 'record' && $r['counts']['create'] === 0);
$r = $P::build([dper(1, true, '', 'U1@Example.TEST')], [acct(1)], [], opts());
check('A25 address matching ignores capitals', said($r, 1) === 'record');
$r = $P::build([dper(1, true, '', 'new-address@example.test')], [acct(1)], [dkey(1) => drow(1)], opts());
check('A26 a person with a row and a different address is matched by the ROW (no second account)', said($r, 1) === 'unchanged' && $r['counts']['create'] === 0);
$r = $P::build([dper(1)], [acct(1, ['accountOn' => false, 'membership' => 'off'])], [dkey(1) => drow(1, 5, true)], opts());
check('A27 counts add up to the number of actions', array_sum($r['counts']) === count($r['actions']));

// ---- B ----------------------------------------------------------------------
section('B. DirectoryFetch with a fake transport');

/** @var list<array{0:string,1:string,2:array,3:?string}> $REQ */
$GLOBALS['REQ'] = [];

/** A transport answering from $handler, recording every request it is given. */
function fake(callable $handler): callable
{
    return static function (string $m, string $u, array $h, ?string $b) use ($handler): array {
        $GLOBALS['REQ'][] = [$m, $u, $h, $b];
        return $handler($m, $u, $h, $b);
    };
}

function gu(string $id, string $upn, array $extra = []): array
{
    return $extra + ['id' => $id, 'displayName' => 'Name ' . $id, 'userPrincipalName' => $upn, 'mail' => $upn, 'accountEnabled' => true, 'userType' => 'Member'];
}

function tokenOk(string $u): bool
{
    return str_contains($u, '/oauth2/v2.0/token') || str_contains($u, 'oauth2.googleapis.com/token');
}

/** @return array{0:?array,1:?string} [result, exception reason] */
function tryFetch(callable $fn): array
{
    try {
        return [$fn(), null];
    } catch (DirectoryFetchException $e) {
        return [null, $e->reason()];
    }
}

const SECRET = 'S3CR3T-client-secret-VALUE';
$msCfg = ['tenantID' => 'tenant-1.example', 'clientID' => 'client-1', 'clientSecret' => SECRET];

// paging, guests, disabled, UPN preferred
$GLOBALS['REQ'] = [];
$t = fake(static function (string $m, string $u) {
    if (tokenOk($u) === true) {
        return [200, json_encode(['access_token' => 'TOKEN-1'])];
    }
    if (str_contains($u, 'skiptoken=2') === true) {
        return [200, json_encode(['value' => [gu('c', 'c@example.test', ['accountEnabled' => false]), gu('g', 'guest_ext#EXT#@example.test', ['userType' => 'Guest'])]])];
    }
    return [200, json_encode([
        'value' => [gu('a', 'A@Example.test', ['mail' => 'alias-a@example.test']), gu('b', 'b@example.test'), gu('nomail', ''), 'junk'],
        '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/users?$skiptoken=2',
    ])];
});
[$list, $why] = tryFetch(static fn () => DirectoryFetch::microsoft($msCfg, $t));
check('B1 Microsoft: paging follows @odata.nextLink (two pages read)', $why === null && count(array_filter($GLOBALS['REQ'], static fn ($r) => str_contains($r[1], 'graph.microsoft.com/v1.0/users'))) === 2);
$byId = [];
foreach ($list ?? [] as $p) {
    $byId[$p['id']] = $p;
}
check('B2 Microsoft: guest skipped, person with no address skipped, junk row skipped', array_keys($byId) === ['a', 'b', 'c']);
check('B3 Microsoft: accountEnabled=false gives active=false', ($byId['c']['active'] ?? null) === false && ($byId['a']['active'] ?? null) === true);
check('B4 Microsoft: the user principal name is preferred (lower-cased) and mail kept as altEmail', ($byId['a']['email'] ?? '') === 'a@example.test' && ($byId['a']['altEmail'] ?? '') === 'alias-a@example.test');
check('B4b Microsoft: the secret went only to the token address, in the body', count(array_filter($GLOBALS['REQ'], static fn ($r) => str_contains((string) $r[3], SECRET) || str_contains($r[1], SECRET) || str_contains(implode('|', $r[2]), SECRET))) === 1
    && str_contains($GLOBALS['REQ'][0][1], 'login.microsoftonline.com/tenant-1.example/'));
check('B4c Microsoft: the bearer token is sent on the user reads', str_contains(implode('|', $GLOBALS['REQ'][1][2]), 'Bearer TOKEN-1'));

// nextLink on another host
$evil = ['https://evil.example/v1.0/users?x=1', 'http://graph.microsoft.com/v1.0/users?x=1', 'https://graph.microsoft.com.evil.example/v1.0/users', 'https://user@graph.microsoft.com/v1.0/users', 'https://graph.microsoft.com:8443/v1.0/users'];
$hostScenario = static function (string $F) use ($msCfg, $evil): bool {
    $allOk = true;
    foreach ($evil as $link) {
        $GLOBALS['REQ'] = [];
        $t = fake(static function (string $m, string $u) use ($link) {
            if (tokenOk($u) === true) {
                return [200, json_encode(['access_token' => 'TOKEN-1'])];
            }
            return [200, json_encode(['value' => [gu('a', 'a@example.test')], '@odata.nextLink' => $link])];
        });
        [, $why] = tryFetch(static fn () => $F::microsoft($msCfg, $t));
        $leaked = count(array_filter($GLOBALS['REQ'], static fn ($r) => $r[1] === $link)) > 0;
        if ($why !== 'read_failed' || $leaked === true) {
            $allOk = false;
        }
    }
    return $allOk;
};
check('B5 Microsoft: a next-page link to another host / scheme / port / userinfo is REFUSED (read_failed) and never requested', $hostScenario(DirectoryFetch::class) === true);

// failures
$failWith = static function (int $status, string $stage) use ($msCfg): ?string {
    $t = fake(static function (string $m, string $u) use ($status, $stage) {
        if (tokenOk($u) === true) {
            return $stage === 'token' ? [$status, json_encode(['error' => 'x', 'error_description' => SECRET])] : [200, json_encode(['access_token' => 'T'])];
        }
        return [$status, json_encode(['error' => ['message' => 'quoting ' . SECRET]])];
    });
    return tryFetch(static fn () => DirectoryFetch::microsoft($msCfg, $t))[1];
};
check('B6 Microsoft: token refused (401) -> sign_in_refused', $failWith(401, 'token') === 'sign_in_refused');
check('B6b Microsoft: token answer 200 without a token -> sign_in_refused', tryFetch(static fn () => DirectoryFetch::microsoft($msCfg, fake(static fn () => [200, '{}'])))[1] === 'sign_in_refused');
check('B7 Microsoft: users 403 -> not_allowed', $failWith(403, 'users') === 'not_allowed');
check('B7b Microsoft: users 401 -> not_allowed', $failWith(401, 'users') === 'not_allowed');
check('B8 Microsoft: users 500 -> read_failed', $failWith(500, 'users') === 'read_failed');
check('B8b Microsoft: users 200 with a body that is not a list -> read_failed', tryFetch(static fn () => DirectoryFetch::microsoft($msCfg, fake(static fn (string $m, string $u) => tokenOk($u) ? [200, '{"access_token":"T"}'] : [200, 'not json'])))[1] === 'read_failed');
check('B8c Microsoft: not configured (no secret) -> not_configured', tryFetch(static fn () => DirectoryFetch::microsoft(['tenantID' => 't', 'clientID' => 'c', 'clientSecret' => ''], fake(static fn () => [200, '{}'])))[1] === 'not_configured');
check('B8d Microsoft: a tenant that could change the address (slash) -> not_configured, nothing requested', (function () use ($msCfg): bool {
    $GLOBALS['REQ'] = [];
    $why = tryFetch(static fn () => DirectoryFetch::microsoft(['tenantID' => 'x/../evil'] + $msCfg, fake(static fn () => [200, '{}'])))[1];
    return $why === 'not_configured' && $GLOBALS['REQ'] === [];
})());
$emptyScenario = static function (string $F) use ($msCfg): bool {
    $t = fake(static fn (string $m, string $u) => tokenOk($u) ? [200, '{"access_token":"T"}'] : [200, '{"value":[]}']);
    [$r, $why] = tryFetch(static fn () => $F::microsoft($msCfg, $t));
    $t2 = fake(static fn (string $m, string $u) => tokenOk($u) ? [200, '{"access_token":"T"}'] : [200, json_encode(['value' => [gu('g', 'g@example.test', ['userType' => 'Guest'])]])]);
    [$r2, $why2] = tryFetch(static fn () => $F::microsoft($msCfg, $t2));
    return $why === 'empty_directory' && $r === null && $why2 === 'empty_directory';
};
check('B9 Microsoft: an empty directory (or only guests) -> empty_directory, never an empty list', $emptyScenario(DirectoryFetch::class) === true);
$GLOBALS['REQ'] = [];
$loop = fake(static fn (string $m, string $u) => tokenOk($u) ? [200, '{"access_token":"T"}'] : [200, json_encode(['value' => [gu('a', 'a@example.test')], '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/users?$skiptoken=again'])]);
[, $why] = tryFetch(static fn () => DirectoryFetch::microsoft($msCfg, $loop));
check('B10 Microsoft: a directory that never ends stops at the page cap -> too_many_pages (' . DirectoryFetch::MAX_PAGES . ' pages)',
    $why === 'too_many_pages' && count($GLOBALS['REQ']) === DirectoryFetch::MAX_PAGES + 1);

// Google
$kp = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($kp, $pem);
$pub = openssl_pkey_get_details($kp)['key'];
$gCfg = ['adminEmail' => 'Admin@Example.test', 'serviceAccountJson' => json_encode(['client_email' => 'sa@proj.iam.gserviceaccount.com', 'private_key' => $pem])];
$GLOBALS['REQ'] = [];
$gt = fake(static function (string $m, string $u) {
    if (tokenOk($u) === true) {
        return [200, '{"access_token":"GTOKEN"}'];
    }
    if (str_contains($u, 'pageToken=P2') === true) {
        return [200, json_encode(['users' => [
            ['id' => 'g3', 'primaryEmail' => 'c@example.test', 'name' => ['fullName' => 'C'], 'suspended' => true],
            ['id' => 'g4', 'primaryEmail' => 'd@example.test', 'name' => ['fullName' => 'D'], 'archived' => true],
        ]])];
    }
    return [200, json_encode(['users' => [
        ['id' => 'g1', 'primaryEmail' => 'A@example.test', 'name' => ['fullName' => 'A']],
        ['id' => 'g2', 'primaryEmail' => 'b@example.test', 'name' => ['fullName' => 'B'], 'suspended' => false],
        ['id' => 'g5', 'primaryEmail' => ''],
    ], 'nextPageToken' => 'P2'])];
});
[$glist, $why] = tryFetch(static fn () => DirectoryFetch::google($gCfg, $gt));
$gById = [];
foreach ($glist ?? [] as $p) {
    $gById[$p['id']] = $p;
}
check('B11 Google: paging by nextPageToken (two reads), person with no address skipped', $why === null && array_keys($gById) === ['g1', 'g2', 'g3', 'g4']);
check('B12 Google: suspended and archived -> active=false; others active; address lower-cased',
    ($gById['g3']['active'] ?? null) === false && ($gById['g4']['active'] ?? null) === false && ($gById['g1']['active'] ?? null) === true && ($gById['g1']['email'] ?? '') === 'a@example.test');
parse_str((string) ($GLOBALS['REQ'][0][3] ?? ''), $form);
$jwt = explode('.', (string) ($form['assertion'] ?? ''));
$b64d = static fn (string $s) => base64_decode(strtr($s, '-_', '+/'));
$claims = count($jwt) === 3 ? json_decode($b64d($jwt[1]), true) : [];
check('B13 Google: the assertion is a signed JWT (RS256) verifiable with the public key', count($jwt) === 3 && openssl_verify($jwt[0] . '.' . $jwt[1], $b64d($jwt[2]), $pub, OPENSSL_ALGO_SHA256) === 1
    && (json_decode($b64d($jwt[0]), true)['alg'] ?? '') === 'RS256');
check('B14 Google: sub is the administrator address (lower-cased), iss the service account, scope read-only users, aud the token address',
    ($claims['sub'] ?? '') === 'admin@example.test' && ($claims['iss'] ?? '') === 'sa@proj.iam.gserviceaccount.com'
    && ($claims['scope'] ?? '') === 'https://www.googleapis.com/auth/admin.directory.user.readonly' && ($claims['aud'] ?? '') === 'https://oauth2.googleapis.com/token'
    && ($form['grant_type'] ?? '') === 'urn:ietf:params:oauth:grant-type:jwt-bearer');
check('B14b Google: the bearer token goes only to admin.googleapis.com', count(array_filter($GLOBALS['REQ'], static fn ($r) => str_contains(implode('|', $r[2]), 'GTOKEN') && str_starts_with($r[1], 'https://admin.googleapis.com/'))) === 2);
$gFail = static function (int $status, string $stage) use ($gCfg, $pem): array {
    $t = fake(static function (string $m, string $u) use ($status, $stage, $pem) {
        if (tokenOk($u) === true) {
            return $stage === 'token' ? [$status, json_encode(['error' => 'bad', 'detail' => $pem])] : [200, '{"access_token":"T"}'];
        }
        return [$status, json_encode(['error' => ['message' => 'quoting ' . $pem]])];
    });
    try {
        DirectoryFetch::google($gCfg, $t);
        return [null, ''];
    } catch (DirectoryFetchException $e) {
        return [$e->reason(), $e->getMessage() . '|' . $e->getTraceAsString()];
    }
};
check('B15 Google: token refused -> sign_in_refused', $gFail(400, 'token')[0] === 'sign_in_refused');
check('B15b Google: users 403 -> not_allowed; 500 -> read_failed', $gFail(403, 'users')[0] === 'not_allowed' && $gFail(500, 'users')[0] === 'read_failed');
check('B15c Google: a key that is not a key -> not_configured; no admin -> not_configured',
    tryFetch(static fn () => DirectoryFetch::google(['adminEmail' => 'a@example.test', 'serviceAccountJson' => json_encode(['client_email' => 'x@y', 'private_key' => 'nope'])], fake(static fn () => [200, '{}'])))[1] === 'not_configured'
    && tryFetch(static fn () => DirectoryFetch::google(['adminEmail' => '', 'serviceAccountJson' => $gCfg['serviceAccountJson']], fake(static fn () => [200, '{}'])))[1] === 'not_configured');
$gEmpty = tryFetch(static fn () => DirectoryFetch::google($gCfg, fake(static fn (string $m, string $u) => tokenOk($u) ? [200, '{"access_token":"T"}'] : [200, '{}'])))[1];
check('B16 Google: no users -> empty_directory', $gEmpty === 'empty_directory');
$GLOBALS['REQ'] = [];
[, $why] = tryFetch(static fn () => DirectoryFetch::google($gCfg, fake(static fn (string $m, string $u) => tokenOk($u) ? [200, '{"access_token":"T"}'] : [200, '{"users":[{"id":"1","primaryEmail":"a@example.test"}],"nextPageToken":"again"}'])));
check('B17 Google: the page cap applies -> too_many_pages', $why === 'too_many_pages' && count($GLOBALS['REQ']) === DirectoryFetch::MAX_PAGES + 1);

// no secret in any exception
$leaks = [];
foreach ([[401, 'token'], [403, 'users'], [500, 'users']] as [$st, $stage]) {
    $t = fake(static function (string $m, string $u) use ($st, $stage) {
        if (tokenOk($u) === true) {
            return $stage === 'token' ? [$st, SECRET] : [200, json_encode(['access_token' => SECRET . '-token'])];
        }
        return [$st, SECRET . ' ' . SECRET . '-token'];
    });
    try {
        DirectoryFetch::microsoft($msCfg, $t);
    } catch (DirectoryFetchException $e) {
        $text = $e->getMessage() . $e->getTraceAsString();   // trace args are off by default; message is the point
        if (str_contains($e->getMessage(), SECRET) === true || preg_match('/^[a-z_]+$/', $e->getMessage()) !== 1) {
            $leaks[] = "ms {$st}/{$stage}";
        }
    }
}
foreach ([[400, 'token'], [403, 'users'], [500, 'users']] as [$st, $stage]) {
    [, $text] = $gFail($st, $stage);
    $chunk = substr(preg_replace('/\s|-----[A-Z ]+-----/', '', $pem), 40, 60);
    if (str_contains($text, $chunk) === true || str_contains($text, 'BEGIN PRIVATE KEY') === true) {
        $leaks[] = "google {$st}/{$stage}";
    }
}
check('B18 no exception message ever carries the secret, the key or the provider\'s own words (one fixed word each)', $leaks === [], implode(', ', $leaks));

// =============================================================================
// 🗄️ C. Database
// =============================================================================
$dbName  = (string) getenv('SELFTEST_DB_NAME');
$skipped = '';
if ($dbName === '') {
    $skipped = 'SELFTEST_DB_NAME is not set';
} elseif (preg_match('/^selftest_[A-Za-z0-9_]+$/', $dbName) !== 1) {
    refuse("SELFTEST_DB_NAME must start with selftest_ (got '{$dbName}'): this test deletes every user in it");
}

section('C. DirectorySync::run() against a database');
if ($skipped !== '') {
    echo "  SKIPPED — section C needs a database: {$skipped}. Nothing in it was checked.\n";
    echo "  Run: SELFTEST_DB_NAME=selftest_directorysync php tools/directory-sync-selftest.php (database built from web/_sql/full_schema.sql)\n";
} else {
    $dbHost = getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1';
    $dbUser = getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root';
    $dbPass = getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '';
    $dbPort = getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306;

    // The classes the sync reaches, one by one (never bootstrap.php).
    if (defined('PORTAL_ROOT') === false) {
        define('PORTAL_ROOT', dirname($core));
    }
    foreach (['App', 'Site', 'Logger', 'Roles', 'InstallationSettings', 'Capabilities', 'ApiAuth', 'GdprEraser', 'AccountGuard', 'WebPush',
        'NotifyPrefs', 'Auth', 'MergeRefused', 'AccountMerge', 'Memberships', 'ReturnedMember', 'SecretSettings', 'SettingSchema',
        'SsoNewAccounts', 'DirectorySync'] as $class) {
        require_once $core . $sep . $class . '.php';
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        $mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);   // global on purpose: App::db() falls back to it
    } catch (Throwable $e) {
        refuse("SELFTEST_DB_NAME is set but {$dbName} could not be reached on {$dbHost}:{$dbPort}");
    }
    $mysqli->set_charset('utf8mb4');
    $db = $mysqli;
    $tables = (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('tblDirectorySyncPerson','tblDirectorySyncRun','tblUsers','tblUserSites','tblOffboarding','tblErasureRequest','tblAccountMergeSide')")->fetch_row()[0];
    if ($tables < 7) {
        refuse("{$dbName} is not built from web/_sql/full_schema.sql (the directory sync tables are missing)");
    }
    \Portal\Core\Site::init($db, ['site' => ['timezoneKeptAt' => '']], 1);

    // ---- helpers ------------------------------------------------------------
    $q = static function (string $sql) use ($db): array {
        return $db->query($sql)->fetch_all(MYSQLI_ASSOC);
    };
    $n = static function (string $sql) use ($q): int {
        return (int) (array_values($q($sql)[0] ?? ['n' => -1])[0]);
    };
    $GLOBALS['RUNROWS'] = [];
    $GLOBALS['ACTROWS'] = [];
    $reset = static function () use ($db): void {
        foreach ($db->query('SELECT * FROM tblDirectorySyncRun')->fetch_all(MYSQLI_ASSOC) as $kept) {
            $GLOBALS['RUNROWS'][] = $kept;   // kept for C10, which judges every row of the whole section
        }
        foreach ($db->query("SELECT `activityDescription` FROM `tblActivityLogs` WHERE `activityType` LIKE 'DirectorySync%'")->fetch_all(MYSQLI_ASSOC) as $kept) {
            $GLOBALS['ACTROWS'][] = $kept;
        }
        $db->query('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['tblDirectorySyncRun', 'tblDirectorySyncPerson', 'tblOffboarding', 'tblErasureRequest', 'tblAccountMergeSide', 'tblAccountMergeRequest',
            'tblLocalAccounts', 'tblUserRoles', 'tblUserSites', 'tblUsers', 'tblActivityLogs'] as $t) {
            $db->query("DELETE FROM `{$t}`");
        }
        $db->query("DELETE FROM `tblSettings` WHERE `settingKey` LIKE 'directorysync.%' AND `siteID` IS NOT NULL");
        $db->query("DELETE FROM `tblSettings` WHERE `settingKey` = 'auth.sso.createAccounts' AND `siteID` IS NOT NULL");
        $db->query("INSERT IGNORE INTO `tblSites` (`siteID`, `siteName`, `siteKey`) VALUES (2, 'Other organisation', 'other-org')");
        $db->query('SET FOREIGN_KEY_CHECKS = 1');
    };
    $setting = static function (string $key, string $value) use ($db): void {
        $name = 'directorysync.' . $key;
        $stmt = $db->prepare("INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`, `updatedAt`) VALUES (1, ?, ?, '', 0, NOW()) ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)");
        $stmt->bind_param('ss', $name, $value);
        $stmt->execute();
        $stmt->close();
    };
    $configure = static function (array $over = []) use ($setting): void {
        foreach ($over + ['provider' => 'ms365', 'enabled' => 'true', 'createAccounts' => 'true', 'switchOffLeavers' => 'true', 'graceHours' => '0',
            'maxSwitchOffPercent' => '20', 'ms365.tenantID' => 'tenant-1.example', 'ms365.clientID' => 'client-1', 'ms365.clientSecret' => SECRET] as $k => $v) {
            $setting($k, $v);
        }
    };
    /** Make an account. $member: 1 active here, 0 switched off here, -1 no membership here. */
    $mkUser = static function (string $email, int $accountOn = 1, int $member = 1, string $name = '') use ($db): int {
        $name = $name === '' ? 'Name of ' . $email : $name;
        $stmt = $db->prepare('INSERT INTO `tblUsers` (`fullName`, `emailAddress`, `isActive`) VALUES (?, ?, ?)');
        $stmt->bind_param('ssi', $name, $email, $accountOn);
        $stmt->execute();
        $id = (int) $stmt->insert_id;
        $stmt->close();
        if ($member >= 0) {
            $db->query("INSERT INTO `tblUserSites` (`userID`, `siteID`, `isActive`) VALUES ({$id}, 1, {$member})");
        }

        return $id;
    };
    $mkRow = static function (string $dirId, ?int $userId, bool $bySync = false, ?string $goneUtc = null) use ($db): void {
        $key  = DirectorySyncPlan::directoryKey('ms365', $dirId);
        $stmt = $db->prepare('INSERT INTO `tblDirectorySyncPerson` (`siteID`, `provider`, `directoryKey`, `userID`, `firstSeenAtUtc`, `lastSeenAtUtc`, `goneSinceUtc`, `switchedOffBySync`) VALUES (1, \'ms365\', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, ?)');
        $flag = $bySync ? 1 : 0;
        $stmt->bind_param('sisi', $key, $userId, $goneUtc, $flag);
        $stmt->execute();
        $stmt->close();
    };
    $user    = static fn (int $id): array => $q("SELECT * FROM tblUsers WHERE userID = {$id}")[0] ?? [];
    $member1 = static fn (int $id): array => $q("SELECT * FROM tblUserSites WHERE userID = {$id} AND siteID = 1")[0] ?? [];
    $rowOf   = static fn (string $dirId): array => $q("SELECT * FROM tblDirectorySyncPerson WHERE siteID = 1 AND directoryKey = '" . DirectorySyncPlan::directoryKey('ms365', $dirId) . "'")[0] ?? [];
    /** The directory the fake Microsoft answers with: id => [email, enabled]. */
    $GLOBALS['DIR']  = [];
    $GLOBALS['MODE'] = 'ok';
    $GLOBALS['SEEN'] = [];
    $dirSet = static function (array $people): void {
        $GLOBALS['DIR'] = $people;
    };
    \Portal\Core\DirectorySync::$transport = static function (string $m, string $u, array $h, ?string $b): array {
        $GLOBALS['SEEN'][] = $u;
        if ($GLOBALS['MODE'] === 'throw') {
            throw new RuntimeException('connection reset while talking to ' . SECRET);
        }
        if (str_contains($u, '/oauth2/v2.0/token') === true) {
            return [200, '{"access_token":"T"}'];
        }
        if ($GLOBALS['MODE'] === '500') {
            return [500, 'boom ' . SECRET];
        }
        $vals = [];
        foreach ($GLOBALS['DIR'] as $id => $p) {
            $vals[] = gu((string) $id, (string) $p[0], ['accountEnabled' => ($p[1] ?? true) === true]);
        }

        return [200, json_encode(['value' => $vals])];
    };
    $run = static function (string $kind, bool $confirm = false) use ($db): array {
        return \Portal\Core\DirectorySync::run($db, 1, $kind, $confirm, NOW);
    };
    /** Preview then run, as an administrator would. */
    $go = static function () use ($run): array {
        $run('preview');
        return $run('manual');
    };
    /** A picture of everything a failed read must not change. */
    $snapshot = static function () use ($q): string {
        return json_encode([
            $q('SELECT userID, isActive, signInVersion, emailAddress FROM tblUsers ORDER BY userID'),
            $q('SELECT userID, siteID, isActive, leftAtUtc FROM tblUserSites ORDER BY userID, siteID'),
            $q('SELECT directoryKey, userID, goneSinceUtc, switchedOffBySync, lastSeenAtUtc FROM tblDirectorySyncPerson ORDER BY personID'),
        ], JSON_THROW_ON_ERROR);
    };
    $filler = static function (int $count, string $prefix = 'f') use ($mkUser, $mkRow, &$dirSet): array {
        $people = [];
        for ($i = 1; $i <= $count; $i++) {
            $email = "{$prefix}{$i}@example.test";
            $uid   = $mkUser($email);
            $mkRow("{$prefix}{$i}", $uid);
            $people["{$prefix}{$i}"] = [$email, true];
        }

        return $people;
    };

    // ---- C1 preview changes nothing -----------------------------------------
    $reset();
    $configure(['enabled' => 'false']);
    $existing = $mkUser('existing@example.test');
    $dirSet(['e1' => ['existing@example.test'], 'n1' => ['newcomer@example.test']]);
    $before = $snapshot();
    $r = $run('preview');
    $users = $n('SELECT COUNT(*) FROM tblUsers');
    check('C1 preview: nothing created, nothing changed (accounts, memberships, sync rows)', $r['outcome'] === 'ok' && $users === 1 && $snapshot() === $before);
    check('C1b preview: the plan shows the newcomer would be created and records previewedAtUtc',
        ($r['plan']['counts']['create'] ?? -1) === 1 && $q("SELECT settingValue FROM tblSettings WHERE settingKey = 'directorysync.previewedAtUtc' AND siteID = 1")[0]['settingValue'] !== '');
    $runRow = $q('SELECT * FROM tblDirectorySyncRun ORDER BY runID DESC LIMIT 1')[0];
    check('C1c preview: a run row of kind preview, ok, with the counts (1 would be created)', $runRow['kind'] === 'preview' && $runRow['outcome'] === 'ok' && (int) $runRow['createdCount'] === 1 && (int) $runRow['directoryCount'] === 2);

    // ---- C2 refusals --------------------------------------------------------
    $reset();
    $configure(['enabled' => 'true']);
    $dirSet(['n1' => ['newcomer@example.test']]);
    $GLOBALS['SEEN'] = [];
    $r = $run('scheduled');
    check('C2 enabled but never previewed: scheduled run refused not_previewed, directory not even read, nothing created',
        $r['outcome'] === 'refused' && $r['reason'] === 'not_previewed' && $GLOBALS['SEEN'] === [] && $n('SELECT COUNT(*) FROM tblUsers') === 0);
    $configure(['enabled' => 'false']);
    $r = $run('scheduled');
    check('C2b not enabled: refused switched_off', $r['outcome'] === 'refused' && $r['reason'] === 'switched_off');
    $r = $run('manual');
    check('C2c not enabled: a manual run is refused too', $r['reason'] === 'switched_off');
    $configure(['enabled' => 'true', 'ms365.clientSecret' => '']);
    $r = $run('preview');
    check('C2d incomplete set-up: refused not_configured', $r['reason'] === 'not_configured');
    $configure(['ms365.clientSecret' => SECRET]);
    \Portal\Core\DirectorySync::forgetPreview($db, 1);
    $run('preview');
    \Portal\Core\DirectorySync::forgetPreview($db, 1);
    $configure(['enabled' => 'true']);
    $r = $run('manual');
    check('C2e saving a credential forgets the preview (forgetPreview): the next run waits for a new one', $r['reason'] === 'not_previewed');

    // ---- C3 create ----------------------------------------------------------
    $reset();
    $configure();
    $dirSet(['n1' => ['newcomer@example.test'], 'e1' => ['old@example.test']]);
    $existing = $mkUser('old@example.test');
    $r = $go();
    $new = $q("SELECT * FROM tblUsers WHERE emailAddress = 'newcomer@example.test'");
    $nid = (int) ($new[0]['userID'] ?? 0);
    check('C3 create: one account made, active, not an administrator', $r['applied']['created'] === 1 && count($new) === 1 && (int) $new[0]['isActive'] === 1 && (int) $new[0]['isAdmin'] === 0 && (int) $new[0]['isRootAdmin'] === 0);
    check('C3b create: an active membership here, not a site administrator', ($member1($nid)['isActive'] ?? '0') === '1' && (int) ($member1($nid)['isSiteAdmin'] ?? 1) === 0 && (int) ($member1($nid)['isSiteRootAdmin'] ?? 1) === 0);
    check('C3c create: no password, no role, no linked sign-in', $n("SELECT COUNT(*) FROM tblLocalAccounts WHERE userID = {$nid}") === 0 && $n("SELECT COUNT(*) FROM tblUserRoles WHERE userID = {$nid}") === 0);
    $pr = $rowOf('n1');
    check('C3d create: a sync row with the fingerprint, the account, seen, not gone, not switched off', ($pr['userID'] ?? '') == $nid && ($pr['switchedOffBySync'] ?? '') === '0' && ($pr['goneSinceUtc'] ?? 'NULL') === 'NULL');
    check('C3e create: the existing account matched by address got a row, no second account', $n("SELECT COUNT(*) FROM tblUsers WHERE emailAddress = 'old@example.test'") === 1 && ($rowOf('e1')['userID'] ?? '') == $existing);
    $r = $run('manual');
    check('C3f running again creates nobody more (idempotent)', $r['applied']['created'] === 0 && $n('SELECT COUNT(*) FROM tblUsers') === 2);
    // creation switched off in the sync
    $reset();
    $configure(['createAccounts' => 'false']);
    $dirSet(['n1' => ['newcomer@example.test']]);
    $r = $go();
    check('C3g createAccounts=false: nobody created', $n('SELECT COUNT(*) FROM tblUsers') === 0 && $r['applied']['created'] === 0);
    // SsoNewAccounts refuses (the organisation's own row)
    $reset();
    $configure();
    $db->query("INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive, updatedAt) VALUES (1, 'auth.sso.createAccounts', 'false', '', 0, NOW()) ON DUPLICATE KEY UPDATE settingValue = 'false'");
    $r = $go();
    check('C3h SsoNewAccounts says no for this organisation: nobody created even though the sync would', $n('SELECT COUNT(*) FROM tblUsers') === 0 && $r['applied']['created'] === 0);

    // ---- C4 leavers ---------------------------------------------------------
    $reset();
    $configure();
    $fill = $filler(10);
    $leaver = $mkUser('leaver@example.test');
    $mkRow('L1', $leaver);
    $db->query("INSERT INTO tblLocalAccounts (userID, username, passwordHash) VALUES ({$leaver}, 'leaver-login', 'x')");
    $signIn0 = (string) $user($leaver)['signInVersion'];
    $dirSet($fill);
    $r = $go();
    check('C4 leaver (last membership): membership AND account switched off, with the date', $r['applied']['switchedOff'] === 1
        && (int) $member1($leaver)['isActive'] === 0 && $member1($leaver)['leftAtUtc'] !== null && (int) $user($leaver)['isActive'] === 0);
    check('C4b leaver: signed-in browsers ended (signInVersion moved)', (string) $user($leaver)['signInVersion'] !== $signIn0);
    check('C4c leaver: nothing deleted (password record kept), row marked switchedOffBySync + gone', $n("SELECT COUNT(*) FROM tblLocalAccounts WHERE userID = {$leaver}") === 1
        && ($rowOf('L1')['switchedOffBySync'] ?? '') === '1' && ($rowOf('L1')['goneSinceUtc'] ?? null) !== null);
    check('C4d leaver: everybody else untouched', $n('SELECT COUNT(*) FROM tblUsers WHERE isActive = 1') === 10);
    // grace in hours: marked first, switched off later
    $reset();
    $configure(['graceHours' => '24']);
    $fill = $filler(10);
    $late = $mkUser('late@example.test');
    $mkRow('L1', $late);
    $dirSet($fill);
    $r = $go();
    check('C4e a 24-hour grace: first run only marks them gone (still on)', $r['applied']['markedGone'] === 1 && (int) $user($late)['isActive'] === 1 && ($rowOf('L1')['goneSinceUtc'] ?? null) !== null);
    $r = \Portal\Core\DirectorySync::run($db, 1, 'manual', false, time() + 25 * 3600);
    check('C4f …and switched off once the 24 hours have passed', $r['applied']['switchedOff'] === 1 && (int) $user($late)['isActive'] === 0);
    // a disabled directory person
    $reset();
    $configure();
    $fill = $filler(10);
    $dis = $mkUser('disabled@example.test');
    $mkRow('D1', $dis);
    $dirSet($fill + ['D1' => ['disabled@example.test', false]]);
    $r = $go();
    check('C4g a person still listed but disabled in the directory is a leaver', $r['applied']['switchedOff'] === 1 && (int) $user($dis)['isActive'] === 0);
    // switchOffLeavers off
    $reset();
    $configure(['switchOffLeavers' => 'false']);
    $fill = $filler(10);
    $stay = $mkUser('stay@example.test');
    $mkRow('S1', $stay);
    $dirSet($fill);
    $r = $go();
    check('C4h switchOffLeavers=false: nobody is switched off', (int) $user($stay)['isActive'] === 1 && $r['applied']['switchedOff'] === 0);
    // another organisation
    $reset();
    $configure();
    $fill = $filler(10);
    $two = $mkUser('two-orgs@example.test');
    $db->query("INSERT INTO tblUserSites (userID, siteID, isActive) VALUES ({$two}, 2, 1)");
    $mkRow('T1', $two);
    $dirSet($fill);
    $r = $go();
    check('C4i a person with ANOTHER organisation: only this membership switched off, the account stays on, the other membership untouched',
        $r['applied']['switchedOff'] === 1 && (int) $member1($two)['isActive'] === 0 && (int) $user($two)['isActive'] === 1
        && $n("SELECT isActive FROM tblUserSites WHERE userID = {$two} AND siteID = 2") === 1);
    // administrators, unmanaged
    $reset();
    $configure();
    $fill = $filler(10);
    $adm = $mkUser('admin@example.test');
    $db->query("UPDATE tblUsers SET isAdmin = 1 WHERE userID = {$adm}");
    $mkRow('A1', $adm);
    $siteAdm = $mkUser('siteadmin@example.test');
    $db->query("UPDATE tblUserSites SET isSiteAdmin = 1 WHERE userID = {$siteAdm}");
    $mkRow('A2', $siteAdm);
    $unmanaged = $mkUser('invited-by-hand@example.test');
    $dirSet($fill);
    $r = $go();
    check('C4j an administrator (global or this organisation\'s) absent from the directory is never switched off',
        (int) $user($adm)['isActive'] === 1 && (int) $member1($siteAdm)['isActive'] === 1 && $r['applied']['switchedOff'] === 0);
    check('C4k an account the sync never saw in the directory (no row) is never switched off for being absent',
        (int) $user($unmanaged)['isActive'] === 1 && (int) $member1($unmanaged)['isActive'] === 1);

    // ---- C5 return ----------------------------------------------------------
    $reset();
    $configure();
    $fill = $filler(10);
    $back = $mkUser('back@example.test');
    $mkRow('B1', $back);
    $dirSet($fill);
    $go();
    $signInOff = (string) $user($back)['signInVersion'];
    check('C5 (set-up) the person was switched off by the sync', (int) $user($back)['isActive'] === 0 && ($rowOf('B1')['switchedOffBySync'] ?? '') === '1');
    $dirSet($fill + ['B1' => ['back@example.test']]);
    $r = $run('manual');
    check('C5a returns to the directory: account AND membership switched back on, date emptied', $r['applied']['switchedOn'] === 1
        && (int) $user($back)['isActive'] === 1 && (int) $member1($back)['isActive'] === 1 && $member1($back)['leftAtUtc'] === null);
    check('C5b …the flags cleared (not gone, not switched off by the sync)', ($rowOf('B1')['switchedOffBySync'] ?? '') === '0' && ($rowOf('B1')['goneSinceUtc'] ?? 'NULL') === 'NULL');
    check('C5c …and the password record is still there (nothing re-entered)', $n("SELECT COUNT(*) FROM tblUsers WHERE userID = {$back}") === 1);
    // administrator-switched-off person is not revived
    $reset();
    $configure();
    $fill = $filler(5);
    $adminOff = $mkUser('admin-off@example.test', 0, 0);
    $mkRow('X1', $adminOff, false);
    $dirSet($fill + ['X1' => ['admin-off@example.test']]);
    $r = $go();
    check('C5d an account an administrator switched off (the sync did not) is NOT revived although the person is listed',
        (int) $user($adminOff)['isActive'] === 0 && (int) $member1($adminOff)['isActive'] === 0 && $r['applied']['switchedOn'] === 0);
    // the same, with no row at all
    $noRow = $mkUser('off-no-row@example.test', 0, 0);
    $dirSet($fill + ['X1' => ['admin-off@example.test'], 'X2' => ['off-no-row@example.test']]);
    $go();
    check('C5e …and one the sync has never seen is not revived either', (int) $user($noRow)['isActive'] === 0);
    // admin brought a leaver back by hand while still listed: record, not switched off again
    $reset();
    $configure();
    $fill = $filler(10);
    $manual = $mkUser('manual-back@example.test');
    $mkRow('M1', $manual, true, '2026-01-01 00:00:00');
    $dirSet($fill + ['M1' => ['manual-back@example.test']]);
    $r = $go();
    check('C5f an administrator switched them back on and they are listed: stays on, flags cleared, never switched off',
        (int) $user($manual)['isActive'] === 1 && $r['applied']['switchedOff'] === 0 && $r['applied']['recorded'] >= 1 && ($rowOf('M1')['switchedOffBySync'] ?? '') === '0');
    // open offboarding blocks revival
    $reset();
    $configure();
    $fill = $filler(10);
    $off = $mkUser('offboarded@example.test', 0, 0);
    $mkRow('O1', $off, true, '2026-01-01 00:00:00');
    $db->query("INSERT INTO tblOffboarding (userID, effectiveDate) VALUES ({$off}, CURDATE())");
    $dirSet($fill + ['O1' => ['offboarded@example.test']]);
    $r = $go();
    check('C5g an open offboarding blocks the return: still off, offboarding still open', (int) $user($off)['isActive'] === 0 && $r['applied']['switchedOn'] === 0
        && $n("SELECT COUNT(*) FROM tblOffboarding WHERE userID = {$off} AND rehiredAt IS NULL") === 1);
    // a waiting erasure request blocks revival
    $reset();
    $configure();
    $fill = $filler(10);
    $er = $mkUser('erasing@example.test', 0, 0);
    $mkRow('R1', $er, true, '2026-01-01 00:00:00');
    $db->query("INSERT INTO tblErasureRequest (userID, subjectEmail, dueBy, status) VALUES ({$er}, 'erasing@example.test', NOW() + INTERVAL 5 DAY, 'pending_review')");
    $dirSet($fill + ['R1' => ['erasing@example.test']]);
    $go();
    check('C5h a waiting erasure request blocks the return', (int) $user($er)['isActive'] === 0);

    // ---- C6 erased and merged ----------------------------------------------
    $reset();
    $configure();
    $fill = $filler(10);
    $gone = $mkUser('forgotten@example.test');
    $mkRow('G1', $gone);
    $dirSet($fill + ['G1' => ['forgotten@example.test']]);
    // erase it the way GdprEraser leaves an account: a tombstone, and the row unlinked
    $db->query("UPDATE tblUsers SET isActive = 0, fullName = '[Deleted User]', emailAddress = 'deleted-{$gone}@example.invalid' WHERE userID = {$gone}");
    $db->query("UPDATE tblDirectorySyncPerson SET userID = NULL WHERE userID = {$gone}");
    $users0 = $n('SELECT COUNT(*) FROM tblUsers');
    $r = $go();
    check('C6 an erased person still in the directory is NOT created again (row with no account)', $n('SELECT COUNT(*) FROM tblUsers') === $users0 && $r['applied']['created'] === 0
        && $n("SELECT COUNT(*) FROM tblUsers WHERE emailAddress = 'forgotten@example.test'") === 0);
    check('C6b …the tombstone is untouched', (int) $user($gone)['isActive'] === 0 && $user($gone)['fullName'] === '[Deleted User]');
    check('C6c …and the row keeps the fingerprint with no account number (the "never again" mark)', ($rowOf('G1')['userID'] ?? 'NULL') === 'NULL' && strlen((string) ($rowOf('G1')['directoryKey'] ?? '')) === 64);
    $run('manual');
    check('C6d …run after run', $n("SELECT COUNT(*) FROM tblUsers WHERE emailAddress = 'forgotten@example.test'") === 0);
    // a real unlink by deleting the account (the foreign key's own rule)
    $reset();
    $configure();
    $fill = $filler(10);
    $del = $mkUser('deleted@example.test');
    $mkRow('G2', $del);
    $db->query("DELETE FROM tblUserSites WHERE userID = {$del}");
    $db->query("DELETE FROM tblUsers WHERE userID = {$del}");
    check('C6e the foreign key itself empties the account number and keeps the row', array_key_exists('userID', $rowOf('G2')) && $rowOf('G2')['userID'] === null);
    $dirSet($fill + ['G2' => ['deleted@example.test']]);
    $go();
    check('C6f …so a removed account is not created again either', $n("SELECT COUNT(*) FROM tblUsers WHERE emailAddress = 'deleted@example.test'") === 0);
    // tombstone with the row still pointing and the membership still on: untouched
    $reset();
    $configure();
    $fill = $filler(10);
    $tomb = $mkUser('tomb@example.test');
    $mkRow('G3', $tomb);
    $db->query("UPDATE tblUsers SET isActive = 0, fullName = '[Deleted User]', emailAddress = 'deleted-{$tomb}@example.invalid' WHERE userID = {$tomb}");
    $dirSet($fill + ['G3' => ['tomb@example.test']]);
    $r = $go();
    check('C6g an erased account whose row still points at it: not revived, not recreated, membership untouched', (int) $user($tomb)['isActive'] === 0
        && (int) $member1($tomb)['isActive'] === 1 && $member1($tomb)['leftAtUtc'] === null && $r['applied']['created'] === 0 && $r['applied']['switchedOn'] === 0);
    // merged away
    $reset();
    $configure();
    $fill = $filler(10);
    $dup  = $mkUser('duplicate@example.test');
    $kept = $mkUser('kept@example.test');
    $mkRow('MG1', $dup);
    $db->query("INSERT INTO tblAccountMergeRequest (siteID, requestedAtUtc, expiresAtUtc, notBeforeUtc, status) VALUES (1, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 1 DAY, UTC_TIMESTAMP(), 'completed')");
    $req = (int) $db->insert_id;
    $db->query("INSERT INTO tblAccountMergeSide (requestID, userID, side) VALUES ({$req}, {$dup}, 'duplicate'), ({$req}, {$kept}, 'kept')");
    $dirSet($fill);   // the merged-away account's person is absent: it would be a leaver
    $r = $go();
    check('C6h a merged-away account absent from the directory is never switched off', (int) $user($dup)['isActive'] === 1 && (int) $member1($dup)['isActive'] === 1 && $r['applied']['switchedOff'] === 0);
    $dirSet($fill + ['MG1' => ['duplicate@example.test']]);
    $r = $go();
    check('C6i …and listed, it is not touched or recreated either', $n("SELECT COUNT(*) FROM tblUsers WHERE emailAddress = 'duplicate@example.test'") === 1 && $r['applied']['created'] === 0);
    // a person with an account that belongs to another organisation only
    $reset();
    $configure();
    $fill = $filler(5);
    $other = $mkUser('elsewhere@example.test', 1, -1);
    $db->query("INSERT INTO tblUserSites (userID, siteID, isActive) VALUES ({$other}, 2, 1)");
    $dirSet($fill + ['E9' => ['elsewhere@example.test']]);
    $r = $go();
    check('C6j an account that is only in ANOTHER organisation: not given a membership here, not duplicated', $n("SELECT COUNT(*) FROM tblUserSites WHERE userID = {$other} AND siteID = 1") === 0
        && $n("SELECT COUNT(*) FROM tblUsers WHERE emailAddress = 'elsewhere@example.test'") === 1);

    // ---- C7 failed reads change nothing ------------------------------------
    $reset();
    $configure();
    $fill = $filler(10);
    $lv = $mkUser('would-leave@example.test');
    $mkRow('W1', $lv);
    $dirSet($fill);
    $run('preview');
    $before = $snapshot();
    foreach (['500' => 'read_failed', 'throw' => 'database'] as $mode => $word) {
        $GLOBALS['MODE'] = (string) $mode;   // (an array key '500' arrives as an int)
        $r = $run('manual');
        check("C7 a failed read ({$mode}): outcome failed ({$word}), NOTHING changed", $r['outcome'] === 'failed' && $r['reason'] === $word && $snapshot() === $before, $r['outcome'] . '/' . $r['reason'] . ($snapshot() === $before ? '' : ' snapshot differs'));
    }
    $GLOBALS['MODE'] = 'ok';
    $dirSet([]);
    $r = $run('manual');
    check('C7b a directory that lists nobody: failed empty_directory, nobody switched off', $r['reason'] === 'empty_directory' && $snapshot() === $before);
    $dirSet(['solo@example.test' => ['x']]);
    $logText = json_encode($q('SELECT * FROM tblDirectorySyncRun'));
    $logText .= json_encode($q('SELECT activityDescription FROM tblActivityLogs'));
    check('C7c the secret never reaches the run record or the activity log, even when the provider echoes it', str_contains($logText, SECRET) === false);

    // ---- C8 safety stop -----------------------------------------------------
    $reset();
    $configure();
    $fill = $filler(10);
    $leavers = [];
    for ($i = 1; $i <= 5; $i++) {
        $leavers[$i] = $mkUser("gone{$i}@example.test");
        $mkRow("GN{$i}", $leavers[$i]);
    }
    $dirSet($fill);
    $r = $go();
    check('C8 safety stop: 5 of 15 would be switched off (over 20 per cent): NOBODY is, reason too_many_leavers',
        $r['reason'] === 'too_many_leavers' && $r['applied']['switchedOff'] === 0 && $n('SELECT COUNT(*) FROM tblUsers WHERE isActive = 1') === 15);
    check('C8b the run record says too_many_leavers (ok outcome, nothing switched off)', ($q('SELECT * FROM tblDirectorySyncRun ORDER BY runID DESC LIMIT 1')[0]['reason'] ?? '') === 'too_many_leavers');
    $r = $run('manual', true);
    check('C8c confirmed by an administrator: all five are switched off', $r['applied']['switchedOff'] === 5 && $n('SELECT COUNT(*) FROM tblUsers WHERE isActive = 0') === 5);

    // ---- C9 lock ------------------------------------------------------------
    $reset();
    $configure();
    $dirSet(['n1' => ['newcomer@example.test']]);
    $other = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
    $other->query("SELECT GET_LOCK('directorysync_1', 0)");
    $before = $snapshot();
    $runs0  = $n('SELECT COUNT(*) FROM tblDirectorySyncRun');
    $r = $run('preview');
    check('C9 another run holds the organisation\'s lock: busy, nothing read, nothing written, no run row', $r['reason'] === 'busy' && $r['runID'] === 0 && $snapshot() === $before && $n('SELECT COUNT(*) FROM tblDirectorySyncRun') === $runs0);
    $other->query("SELECT RELEASE_LOCK('directorysync_1')");
    $other->close();
    $r = $run('preview');
    check('C9b once the lock is free the run goes ahead (and releases it itself)', $r['outcome'] === 'ok' && (int) $db->query("SELECT IS_FREE_LOCK('directorysync_1')")->fetch_row()[0] === 1);

    // ---- C10 what the run record holds -------------------------------------
    $bad = [];
    $allText = '';
    foreach (array_merge($GLOBALS['RUNROWS'], $q('SELECT * FROM tblDirectorySyncRun')) as $row) {
        if (in_array($row['reason'], array_merge(array_keys(\Portal\Core\DirectorySync::REASONS), ['']), true) === false || in_array($row['outcome'], ['ok', 'refused', 'failed'], true) === false) {
            $bad[] = $row['runID'];
        }
        $allText .= implode('|', $row);
    }
    check('C10 every run row holds a fixed outcome word and a fixed reason word (' . (count($GLOBALS['RUNROWS']) + $n('SELECT COUNT(*) FROM tblDirectorySyncRun')) . ' rows)', $bad === [], implode(',', $bad));
    $personText = json_encode($q('SELECT * FROM tblDirectorySyncPerson'));
    check('C10b no run row or sync row holds an address or a name', preg_match('/@|Name of|Dir |example\.test/', $allText . $personText) !== 1);
    $act = array_merge($GLOBALS['ACTROWS'], $q("SELECT activityDescription FROM tblActivityLogs WHERE activityType LIKE 'DirectorySync%'"));
    check('C10c the activity log carries fixed words (no address, no name)', count($act) > 0 && preg_match('/@|Name of|example\.test/', json_encode($act)) !== 1, (string) count($act));
    $reset();
    \Portal\Core\DirectorySync::$transport = null;
}

// =============================================================================
// 🧪 D. Planted faults: the test must be able to FAIL
// =============================================================================
section('D. Planted faults (each guard removed in a copy; the scenario must then fail)');

$scratch = sys_get_temp_dir() . $sep . 'directory-sync-planted-' . bin2hex(random_bytes(4));
mkdir($scratch, 0700, true);
$planted = 0;

/**
 * Load a COPY of a class with one or more lines changed, under a new name.
 *
 * @param array<string,string> $changes exact text => replacement; each must occur, or the plant itself is broken
 *
 * @return class-string|null null when a change did not apply
 */
function plant(string $file, string $class, string $as, array $changes): ?string
{
    global $core, $sep, $scratch;
    $src = (string) file_get_contents($core . $sep . $file);
    foreach ($changes as $from => $to) {
        if (substr_count($src, $from) < 1) {
            return null;   // the real code no longer has this line: the plant is stale and must be rewritten
        }
        $src = str_replace($from, $to, $src);
    }
    $src = str_replace('final class ' . $class, 'final class ' . $as, $src);
    $path = $scratch . $sep . $as . '.php';
    file_put_contents($path, $src);
    require_once $path;

    return 'Portal\\Core\\' . $as;
}

/**
 * Run a scenario on the real rule (must pass) and on the planted copy (must fail).
 *
 * @param callable(string):bool $scenario
 */
function plantCheck(string $what, callable $scenario, string $real, ?string $copy): void
{
    global $planted;
    if ($copy === null) {
        check("planted fault caught: {$what} — THE PLANT DID NOT APPLY (the guard's text changed; rewrite the plant)", false);
        return;
    }
    $planted++;
    $passesReal  = $scenario($real) === true;
    $passesCopy  = $scenario($copy) === true;
    check("planted fault caught: {$what}", $passesReal === true && $passesCopy === false,
        $passesReal === false ? 'the scenario fails on the REAL rule' : ($passesCopy === true ? 'the scenario still PASSES with the guard removed: the test cannot catch this' : ''));
}

$plan = 'DirectorySyncPlan';
$firstErasedGuard  = "if (\$row !== null && (\$row['userID'] ?? null) === null) {";
$secondErasedGuard = "if (\$account === null) {\n                    \$actions[] = \$base + ['kind' => 'hold', 'reason' => 'erased'];";

plantCheck('the erased-never-recreated guard dropped (both of its checks)', $S['erased row is never created again'], $P,
    plant('DirectorySyncPlan.php', $plan, 'PlantedNoErasedGuard', [
        $firstErasedGuard => 'if (false) {',
        $secondErasedGuard => "if (false) {\n                    \$actions[] = \$base + ['kind' => 'hold', 'reason' => 'erased'];",
    ]));
plantCheck('administrators can be switched off', $S['administrator is never switched off'], $P,
    plant('DirectorySyncPlan.php', $plan, 'PlantedAdminOff', ["if ((\$account['admin'] ?? false) === true) {" => 'if (false) {']));
plantCheck('accounts the sync never saw (no row) are switched off for being absent', $S['unmanaged account absent from the directory is never switched off'], $P,
    plant('DirectorySyncPlan.php', $plan, 'PlantedUnmanaged', [
        '// Leavers: managed people (a row with an account) not listed as active.'
        => "foreach (\$accounts as \$a) { if (isset(\$rows['planted' . \$a['userID']]) === false) { \$rows['planted' . \$a['userID']] = ['userID' => \$a['userID'], 'goneSinceUtc' => null, 'switchedOffBySync' => false]; } }",
    ]));
plantCheck('the safety stop removed', $S['safety stop blocks a mass switch-off'], $P,
    plant('DirectorySyncPlan.php', $plan, 'PlantedNoStop', ['if ($confirm === false && count($due) > 3' => 'if (false && count($due) > 3']));
plantCheck('the safety stop that ignores the "more than three" floor and uses >= (boundary off by one)', static function (string $c): bool {
    $r = safety($c, 16, 4);   // exactly at 20 per cent: must NOT block
    $r2 = safety($c, 0, 3, ['maxSwitchOffPercent' => 1]);   // exactly three: must NOT block

    return $r['blocked'] === null && $r2['blocked'] === null;
}, $P, plant('DirectorySyncPlan.php', $plan, 'PlantedStopBoundary', ['count($due) > 3 && count($due) * 100 > $managed * $maxPct' => 'count($due) >= 3 && count($due) * 100 >= $managed * $maxPct']));
plantCheck('people the sync did not switch off are revived', $S['a person the sync did not switch off is not revived'], $P,
    plant('DirectorySyncPlan.php', $plan, 'PlantedRevive', ["} elseif (\$row !== null && (\$row['switchedOffBySync'] ?? false) === true) {" => '} elseif (true) {']));
plantCheck('an open offboarding no longer holds a return', $S['offboarded person is not brought back'], $P,
    plant('DirectorySyncPlan.php', $plan, 'PlantedOffboarded', ["} elseif ((\$account['openOffboarding'] ?? false) === true) {" => '} elseif (false) {']));
plantCheck('a waiting erasure request no longer holds a return', $S['waiting erasure request is not brought back'], $P,
    plant('DirectorySyncPlan.php', $plan, 'PlantedErasureWaiting', ["if ((\$account['openErasure'] ?? false) === true) {" => 'if (false) {']));
plantCheck('merged-away accounts are no longer left alone', $S['merged-away account is never switched off'], $P,
    plant('DirectorySyncPlan.php', $plan, 'PlantedMerged', ["if ((\$account['merged'] ?? false) === true) {" => 'if (false) {']));
plantCheck('erased accounts are no longer left alone', $S['erased account is never switched off'], $P,
    plant('DirectorySyncPlan.php', $plan, 'PlantedErasedAcct', ["if ((\$account['erased'] ?? false) === true) {" => 'if (false) {']));
plantCheck('accounts with no membership here are touched', $S['account with no membership here is never touched'], $P,
    plant('DirectorySyncPlan.php', $plan, 'PlantedOtherOrg', ["if ((\$account['membership'] ?? 'none') === 'none') {" => 'if (false) {']));
plantCheck('the waiting period ignored (switched off the moment they are missing)', $S['waiting period is respected'], $P,
    plant('DirectorySyncPlan.php', $plan, 'PlantedNoGrace', ['} elseif ($now - (int) $since >= $grace) {' => '} elseif (true) {']));
plantCheck('a person listed as disabled is no longer treated as a leaver', static function (string $c): bool {
    $r = $c::build([dper(1, false), dper(2)], [acct(1), acct(2)], [dkey(1) => drow(1, NOW - GRACE), dkey(2) => drow(2)], opts());

    return said($r, 1) === 'switch_off';
}, $P, plant('DirectorySyncPlan.php', $plan, 'PlantedDisabled', ["if ((\$person['active'] ?? false) !== true) {\n                continue; // handled below with the people who are not listed: a disabled account has left\n            }\n            \$presentOn[\$key] = true;" => "\$presentOn[\$key] = true;"]));

$fetch = 'DirectoryFetch';
plantCheck('a next-page link on another host is followed (the token would leak)', $hostScenario, DirectoryFetch::class,
    plant('DirectoryFetch.php', $fetch, 'PlantedFetchHost', ["|| strtolower((string) (\$parts['host'] ?? '')) !== self::GRAPH_HOST" => '|| false']));
plantCheck('a next-page link over plain http / with userinfo / a port is followed', $hostScenario, DirectoryFetch::class,
    plant('DirectoryFetch.php', $fetch, 'PlantedFetchScheme', ["(\$parts['scheme'] ?? '') !== 'https'" => 'false', "|| isset(\$parts['user']) === true || isset(\$parts['port']) === true" => '']));
plantCheck('an empty directory is treated as success (everyone would look as if they left)', $emptyScenario, DirectoryFetch::class,
    plant('DirectoryFetch.php', $fetch, 'PlantedFetchEmpty', ['if ($out === []) {' => 'if (false) {']));
plantCheck('the page cap removed', static function (string $F) use ($msCfg): bool {
    $GLOBALS['REQ'] = [];
    $n = 0;
    $t = fake(static function (string $m, string $u) use (&$n) {
        if (tokenOk($u) === true) {
            return [200, '{"access_token":"T"}'];
        }
        if (++$n > 600) {
            return [500, ''];   // stop the runaway: a real one would never end
        }
        return [200, json_encode(['value' => [gu('a', 'a@example.test')], '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/users?$skiptoken=again'])];
    });
    return tryFetch(static fn () => $F::microsoft($msCfg, $t))[1] === 'too_many_pages';
}, DirectoryFetch::class, plant('DirectoryFetch.php', $fetch, 'PlantedFetchCap', ['if ($page >= self::MAX_PAGES) {' => 'if (false) {']));
plantCheck('a refused read is reported as success (a 403 on the user list is ignored)', static function (string $F) use ($msCfg): bool {
    $t = fake(static fn (string $m, string $u) => tokenOk($u) ? [200, '{"access_token":"T"}'] : [403, json_encode(['value' => [gu('a', 'a@example.test')]])]);
    return tryFetch(static fn () => $F::microsoft($msCfg, $t))[1] === 'not_allowed';   // a refusal that still carries a list
}, DirectoryFetch::class, plant('DirectoryFetch.php', $fetch, 'PlantedFetchStatus', ['if ($status < 200 || $status >= 300 || is_array($data[\'value\'] ?? null) === false) {' => 'if (is_array($data[\'value\'] ?? null) === false) {']));
plantCheck('a disabled Microsoft account is read as active', static function (string $F) use ($msCfg): bool {
    $t = fake(static fn (string $m, string $u) => tokenOk($u) ? [200, '{"access_token":"T"}'] : [200, json_encode(['value' => [gu('a', 'a@example.test', ['accountEnabled' => false])]])]);
    [$r] = tryFetch(static fn () => $F::microsoft($msCfg, $t));
    return ($r[0]['active'] ?? true) === false;
}, DirectoryFetch::class, plant('DirectoryFetch.php', $fetch, 'PlantedFetchActive', ["'active'   => (\$row['accountEnabled'] ?? true) !== false," => "'active'   => true,"]));
plantCheck('Google sign-in not acting as the administrator (sub dropped)', static function (string $F) use ($gCfg): bool {
    $GLOBALS['REQ'] = [];
    tryFetch(static fn () => $F::google($gCfg, fake(static fn (string $m, string $u) => tokenOk($u) ? [200, '{"access_token":"T"}'] : [200, '{"users":[{"id":"1","primaryEmail":"a@example.test"}]}'])));
    parse_str((string) ($GLOBALS['REQ'][0][3] ?? ''), $f);
    $j = explode('.', (string) ($f['assertion'] ?? ''));
    $c = count($j) === 3 ? json_decode(base64_decode(strtr($j[1], '-_', '+/')), true) : [];

    return ($c['sub'] ?? '') === 'admin@example.test';
}, DirectoryFetch::class, plant('DirectoryFetch.php', $fetch, 'PlantedFetchSub', ["'sub'   => \$admin," => "'sub'   => \$key['client_email'],"]));
plantCheck('Google asks for the read-WRITE users scope', static function (string $F) use ($gCfg): bool {
    $GLOBALS['REQ'] = [];
    tryFetch(static fn () => $F::google($gCfg, fake(static fn (string $m, string $u) => tokenOk($u) ? [200, '{"access_token":"T"}'] : [200, '{"users":[{"id":"1","primaryEmail":"a@example.test"}]}'])));
    parse_str((string) ($GLOBALS['REQ'][0][3] ?? ''), $f);
    $j = explode('.', (string) ($f['assertion'] ?? ''));
    $c = count($j) === 3 ? json_decode(base64_decode(strtr($j[1], '-_', '+/')), true) : [];

    return ($c['scope'] ?? '') === 'https://www.googleapis.com/auth/admin.directory.user.readonly';
}, DirectoryFetch::class, plant('DirectoryFetch.php', $fetch, 'PlantedFetchScope', ['admin.directory.user.readonly' => 'admin.directory.user']));

check("D every planted fault was applied ({$planted} planted)", $planted >= 20, (string) $planted);

// tidy the scratch copies
foreach (glob($scratch . $sep . '*.php') ?: [] as $f) {
    @unlink($f);
}
@rmdir($scratch);

// =============================================================================
echo "\n";
foreach ($GLOBALS['ds_sect'] as $name => $c) {
    echo sprintf("  %-70s %3d passed, %d failed\n", $name, $c['pass'], $c['fail']);
}
echo "\n" . $GLOBALS['ds_pass'] . ' passed, ' . $GLOBALS['ds_fail'] . " failed" . ($skipped !== '' ? " (section C SKIPPED: {$skipped})" : '') . "\n";
exit($GLOBALS['ds_fail'] === 0 ? 0 : 1);
