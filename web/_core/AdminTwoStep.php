<?php
// Path: _core/AdminTwoStep.php
/**
 * -----------------------------------------------------------------------------
 * "Administrators must use two-step sign-in" 🔐
 * -----------------------------------------------------------------------------
 * One setting, `auth.twoStep.requireAdmins`, off as shipped (D-241). While it
 * is on, an administrator whose account has no authenticator-app code set up
 * is sent to the set-up page and can open nothing else until they have set
 * one up. A passkey is not required. Members are not affected.
 *
 * WHY IT IS ASKED ON EVERY REQUEST AND NOT AT THE SIGN-IN FORMS. There are
 * several ways in (password, Microsoft 365, Google, a passkey) and a session
 * can already be open when the setting is switched on. One check in front of
 * the router covers all of them, and is also what keeps the person who
 * switches it on from being locked out: their own next request takes them to
 * the set-up page, which stays reachable.
 *
 * THE INSTALLATION'S OWN ROW DECIDES, read through InstallationSettings. It is
 * a rule the installation sets for its administrators, so a row belonging to
 * one organisation must not switch it off.
 *
 * WHAT IT DOES NOT COVER: the two pages the web server answers without the
 * router (error.php and api-docs/index.php), and API keys, which are not a
 * person signing in.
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

final class AdminTwoStep
{
    public const SETTING = 'auth.twoStep.requireAdmins';

    /**
     * Addresses that stay reachable while an administrator still has to set
     * up: the set-up itself, the code page, signing in and out, choosing an
     * organisation, and answering the cookie notice.
     */
    private const OPEN = [
        'auth/2fa/setup', 'auth/2fa/verify', 'login', 'logout',
        'site/choose', 'site/switch', 'privacy', 'privacy/consent', 'offline',
    ];

    /** Is the rule switched on for this installation? Off unless clearly on. */
    public static function isOn(): bool
    {
        $value = InstallationSettings::value(self::SETTING);

        return $value === '1' || $value === 1 || $value === 'true' || $value === true;
    }

    /**
     * Called once, in front of the router. Returns when the request may carry
     * on; otherwise answers it and exits.
     */
    public static function enforce(string $path): void
    {
        if (self::isOn() === false || Auth::check() === false || App::isAdmin() !== true) {
            return;
        }
        if (in_array($path, self::OPEN, true) === true) {
            return;
        }
        if (Auth::userRequires2fa((int) ($_SESSION['user_id'] ?? 0)) === true) {
            return; // they have it, and passed it at sign-in
        }
        // During an upgrade the way to the Upgrade page comes first: the
        // set-up page may not work until the database has caught up.
        if (Maintenance::isActive() === true) {
            return;
        }

        $words = 'On this portal, administrators sign in with a code from a phone app as well as a password. '
            . 'Set that up to carry on.';
        if ($path === 'api' || str_starts_with($path, 'api/') === true) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['success' => false, 'error' => $words]);
            exit();
        }

        $_SESSION['flash_msg']  = $words;
        $_SESSION['flash_type'] = 'warning';
        header('Location: ' . Site::url('auth/2fa/setup'), true, 302);
        exit();
    }
}
