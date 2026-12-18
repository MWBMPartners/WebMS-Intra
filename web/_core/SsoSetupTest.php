<?php
// Path: _core/SsoSetupTest.php
/**
 * -----------------------------------------------------------------------------
 * "Test sign-in" for the Microsoft 365 / Google set-up page 🧪🔑
 * -----------------------------------------------------------------------------
 * An administrator presses "Test sign-in" on Admin → Integrations → Set up
 * sign-in. The portal sends them through the REAL provider round trip, and the
 * callback — recognising a test it was asked to run — stops after the token has
 * been checked and says what happened. A test:
 *
 *   - NEVER signs anybody in, creates an account, links a Microsoft or Google
 *     identity, updates a name or photo, or changes a role;
 *   - is single-use and short-lived (10 minutes), held in the administrator's
 *     OWN session, started only by a CSRF-checked POST from a signed-in
 *     administrator, and honoured only for that same account while it is still
 *     an administrator;
 *   - reports in plain words, with the same wording a failed sign-in uses
 *     (`SsoSignInProblem`), never the provider's raw text.
 *
 * The callback asks `take()` once (after it has checked its state), and
 * `Auth::oauthError()` asks `isActive()` so a failure lands back on the guide
 * page rather than the sign-in page.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class SsoSetupTest
{
    public const SESSION_KEY        = 'sso_setup_test';
    public const RESULT_KEY         = 'sso_setup_result';
    public const LIFETIME_SECONDS   = 600;

    /** True from the moment `take()` accepted a test until the request ends. */
    private static bool $active = false;

    /** A test was waiting but was turned down (expired, wrong provider, no longer an administrator). */
    private static bool $turnedDown = false;

    /** The provider words the page uses. */
    public const PROVIDERS = ['ms365' => 'Microsoft 365', 'google' => 'Google'];

    /** Begin a test for this administrator. The caller has already checked CSRF and that they are an administrator. */
    public static function start(string $provider, int $userId, int $siteId): bool
    {
        if (isset(self::PROVIDERS[$provider]) === false || $userId <= 0) {
            return false;
        }
        $_SESSION[self::SESSION_KEY] = [
            'provider' => $provider,
            'userId'   => $userId,
            'siteId'   => $siteId,
            'expires'  => time() + self::LIFETIME_SECONDS,
        ];

        return true;
    }

    /**
     * Is a test waiting for this provider, for the person signed in now? Takes
     * it out of the session either way (single use). Call once, in the callback.
     */
    public static function take(string $provider, bool $signedInIsAdmin): bool
    {
        $held = $_SESSION[self::SESSION_KEY] ?? null;
        unset($_SESSION[self::SESSION_KEY]);
        if (is_array($held) === false) {
            return false;
        }
        // A test left behind long ago (a closed tab) is dropped quietly: it must not turn the next
        // ordinary callback into a confusing failed test.
        if ((int) ($held['expires'] ?? 0) < time()) {
            return false;
        }
        $sessionUser = isset($_SESSION['user_id']) === true ? (int) $_SESSION['user_id'] : 0;
        if (($held['provider'] ?? '') !== $provider
            || (int) ($held['userId'] ?? 0) <= 0
            || (int) ($held['userId'] ?? 0) !== $sessionUser
            || (int) ($held['expires'] ?? 0) < time()
            || $signedInIsAdmin !== true
        ) {
            // A test WAS asked for. The callback must end it, never carry on as an
            // ordinary sign-in, which for a signed-in administrator would link the account.
            self::$turnedDown = true;

            return false;
        }
        self::$active = true;
        $_SESSION['sso_setup_test_site'] = (int) ($held['siteId'] ?? 0);

        return true;
    }

    /** True when a test was waiting but was turned down; the callback then ends on a failed test. */
    public static function wasTurnedDown(): bool
    {
        return self::$turnedDown;
    }

    public static function isActive(): bool
    {
        return self::$active;
    }

    /** The organisation the running test was started in. */
    public static function siteId(): int
    {
        return (int) ($_SESSION['sso_setup_test_site'] ?? 0);
    }

    /**
     * Record how the test ended and go back to the set-up page. Never returns.
     *
     * @param array<string,mixed> $result
     */
    public static function finish(array $result): never
    {
        $result['provider'] = (string) ($result['provider'] ?? '');
        $result['at']       = time();
        $_SESSION[self::RESULT_KEY] = $result;
        unset($_SESSION['sso_setup_test_site']);
        self::$active = false;
        $guide = ((string) $result['provider']) === 'google' ? 'google' : 'microsoft';
        header('Location: ' . Site::url('admin/integrations/sso-guide/' . $guide) . '#test-result', true, 302);
        exit();
    }

    /** A failed test, in the sign-in problem's own words. Never returns. */
    public static function fail(string $provider, string $problem, string $words): never
    {
        self::finish(['provider' => $provider, 'ok' => false, 'problem' => $problem, 'words' => $words]);
    }

    /**
     * What the Microsoft test found, from the VERIFIED token: only the verdict the
     * sign-in group list WOULD give (a read; nothing is recorded or changed).
     * No group number is kept or shown.
     *
     * @param array<string,mixed> $payload
     *
     * @return array<string,mixed>
     */
    public static function microsoftResult(\mysqli $db, array $payload, string $tenant, int $siteId): array
    {
        $userId = isset($_SESSION['user_id']) === true ? (int) $_SESSION['user_id'] : 0;
        $gate   = SsoGroupGate::decideForSignIn($db, $siteId, $userId, $payload, $tenant);

        return [
            'provider'   => 'ms365',
            'ok'         => true,
            'gateReason' => $gate['reason'],
            'gateWords'  => SsoGroupGate::REASON_WORDS[$gate['reason']] ?? '',
            'gateSiteID' => $gate['siteID'],
            'words'      => 'Microsoft accepted the sign-in and the portal could read it. Nothing was changed on your account.',
        ];
    }

    /** Read-and-clear the last test's result, or null. */
    public static function takeResult(): ?array
    {
        $r = $_SESSION[self::RESULT_KEY] ?? null;
        unset($_SESSION[self::RESULT_KEY]);

        return is_array($r) === true ? $r : null;
    }
}
