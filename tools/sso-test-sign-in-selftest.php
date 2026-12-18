<?php
// Path: tools/sso-test-sign-in-selftest.php
/**
 * Self-test for the "Test sign-in" button (SsoSetupTest + its two callbacks). No database.
 * Part A drives the class in a simulated session; part B pins where Auth.php asks it.
 * Run: php tools/sso-test-sign-in-selftest.php
 */

declare(strict_types=1);

use Portal\Core\SsoSetupTest;

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
$check = static function (string $label, bool $ok) use (&$pass, &$fail): void {
    if ($ok === true) { $pass++; } else { $fail++; echo "FAIL: {$label}\n"; }
};

// The class needs Site only inside finish(); stub it.
eval('namespace Portal\\Core; final class Site { public static function url(string $p): string { return "/" . $p; } }');
require $root . '/web/_core/SsoSetupTest.php';

    // Each case runs in a fresh process-state: the class holds two static flags, so reflect them back to false.
    $reset = static function (): void {
        $r = new ReflectionClass(SsoSetupTest::class);
        foreach (['active', 'turnedDown'] as $n) { $p = $r->getProperty($n); $p->setValue(null, false); }
        $_SESSION = [];
    };

    // A1 start refuses an unknown provider or no user
    $reset();
    $check('A1 unknown provider', SsoSetupTest::start('github', 5, 1) === false);
    $check('A1b no user', SsoSetupTest::start('google', 0, 1) === false);
    $check('A1c nothing kept', isset($_SESSION[SsoSetupTest::SESSION_KEY]) === false);

    // A2 happy path, single use
    $reset(); $_SESSION['user_id'] = 5;
    SsoSetupTest::start('google', 5, 1);
    $check('A2 accepted', SsoSetupTest::take('google', true) === true);
    $check('A2b active', SsoSetupTest::isActive() === true && SsoSetupTest::siteId() === 1);
    $check('A2c taken out (single use)', isset($_SESSION[SsoSetupTest::SESSION_KEY]) === false);
    $reset(); $_SESSION['user_id'] = 5; SsoSetupTest::start('google', 5, 1); SsoSetupTest::take('google', true);
    $check('A2d second take: nothing waiting', SsoSetupTest::take('google', true) === false);

    // A3 turned down: wrong provider, other user, expired, no longer admin. Each marks turnedDown and clears.
    $cases = [
        'wrong provider' => static function (): bool { $_SESSION['user_id'] = 5; SsoSetupTest::start('google', 5, 1); return SsoSetupTest::take('ms365', true); },
        'other account'  => static function (): bool { $_SESSION['user_id'] = 6; SsoSetupTest::start('google', 5, 1); return SsoSetupTest::take('google', true); },
        'not an admin'   => static function (): bool { $_SESSION['user_id'] = 5; SsoSetupTest::start('google', 5, 1); return SsoSetupTest::take('google', false); },
    ];
    foreach ($cases as $name => $run) {
        $reset();
        $check("A3 {$name}: refused", $run() === false);
        $check("A3 {$name}: asked for, so the callback must end it", SsoSetupTest::wasTurnedDown() === true && SsoSetupTest::isActive() === false);
        $check("A3 {$name}: cleared", isset($_SESSION[SsoSetupTest::SESSION_KEY]) === false);
    }

    // A3e an expired key is dropped quietly, not treated as a test
    $reset(); $_SESSION['user_id'] = 5; SsoSetupTest::start('google', 5, 1); $_SESSION[SsoSetupTest::SESSION_KEY]['expires'] = time() - 1;
    $check('A3e expired: not a test', SsoSetupTest::take('google', true) === false && SsoSetupTest::wasTurnedDown() === false && isset($_SESSION[SsoSetupTest::SESSION_KEY]) === false);

    // A4 an ordinary sign-in (no test) is untouched
    $reset(); $_SESSION['user_id'] = 5;
    $check('A4 no test: false', SsoSetupTest::take('google', true) === false);
    $check('A4b no test: not turned down', SsoSetupTest::wasTurnedDown() === false && SsoSetupTest::isActive() === false);

    // A5 result is read once
    $reset(); $_SESSION[SsoSetupTest::RESULT_KEY] = ['provider' => 'google', 'ok' => true];
    $check('A5 result read', SsoSetupTest::takeResult()['ok'] === true);
    $check('A5b result gone', SsoSetupTest::takeResult() === null);

    // B: where the callbacks ask. Comments removed with PHP's own tokeniser.
    $code = '';
    foreach (token_get_all((string) file_get_contents($root . '/web/_core/Auth.php')) as $t) {
        if (is_array($t) === true) { if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) { continue; } $code .= $t[1]; } else { $code .= $t; }
    }
    $code = (string) preg_replace('/\s+/', ' ', $code);
    foreach (['ms365', 'google'] as $pv) {
        $check("B0 {$pv}: result kept in \$setupTest", substr_count($code, "\$setupTest = SsoSetupTest::take('{$pv}', App::isAdmin() === true);") === 1);
        $check("B0 {$pv}: a turned-down test is ended by fail()", substr_count($code, "if (SsoSetupTest::wasTurnedDown() === true) { SsoSetupTest::fail('{$pv}', 'test_expired',") === 1);
    }
    $check('B0 both finish() openers carry the bare condition', substr_count($code, 'if ($setupTest === true) { SsoSetupTest::finish(') === 2);
    $check('B0 oauthError gate is the bare isActive()', substr_count($code, 'if (SsoSetupTest::isActive() === true) { SsoSetupTest::fail(') === 1);
    $check('B1 Microsoft callback takes the test', substr_count($code, "SsoSetupTest::take('ms365', App::isAdmin() === true)") === 1);
    $check('B2 Google callback takes the test', substr_count($code, "SsoSetupTest::take('google', App::isAdmin() === true)") === 1);
    $check('B3 both end a turned-down test', substr_count($code, 'SsoSetupTest::wasTurnedDown() === true') === 2);
    $check('B4 Microsoft ends before the group list judges for real', strpos($code, 'if ($setupTest === true) { SsoSetupTest::finish(SsoSetupTest::microsoftResult') !== false
        && strpos($code, 'if ($setupTest === true) { SsoSetupTest::finish(SsoSetupTest::microsoftResult') < strpos($code, 'SsoGroupGate::recordRefusal'));
    $check('B5 Google ends before any account is found', strpos($code, "SsoSetupTest::finish([ 'provider' => 'google'") !== false
        && strpos($code, "SsoSetupTest::finish([ 'provider' => 'google'") < strpos($code, 'self::findUserByLink(\'google\', $sub, $mysqli)'));
    $check('B6 oauthError returns a test to its guide', substr_count($code, 'SsoSetupTest::isActive() === true') === 1);
    // A test must never reach the code that writes: each finish() sits above the first findUserBy* in its callback.
    $msFinish = strpos($code, 'SsoSetupTest::microsoftResult');
    $check('B7 Microsoft: finish above the account look-up', $msFinish < strpos($code, 'self::findUserByLink(\'ms365\''));

    // C: the handler and the panel
    $h = (string) file_get_contents($root . '/web/_apps/admin/integrations/sso-guide/test.php');
    $check('C1 handler: administrators only', strpos($h, 'App::isAdmin() === false') !== false);
    $check('C2 handler: POST and form token', strpos($h, "!== 'POST' || Auth::verifyCsrf(") !== false);
    $check('C3 handler: only the two providers', strpos($h, "!== 'ms365' && \$provider !== 'google'") !== false);
    $check('C4 route seeded in the install script', strpos((string) file_get_contents($root . '/web/_sql/full_schema.sql'), "'admin/integrations/sso-guide/test', 'admin/integrations/sso-guide/test.php'") !== false);
    foreach (['microsoft', 'google'] as $g) {
        $check("C5 {$g} guide shows the panel", strpos((string) file_get_contents($root . "/web/_apps/admin/integrations/sso-guide/{$g}.php"), 'sso-test-panel.php') !== false);
    }

    echo "{$pass} passed, {$fail} failed\n";
    exit($fail === 0 ? 0 : 1);
