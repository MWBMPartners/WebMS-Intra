<?php
// Path: _apps/admin/integrations/sso-guide/test.php
/**
 * -----------------------------------------------------------------------------
 * Admin — start a "Test sign-in" 🧪
 * -----------------------------------------------------------------------------
 * The POST target of the "Test sign-in" button on the Microsoft 365 and Google
 * step-by-step guides. It only notes, in the administrator's OWN session, that a
 * test was asked for (`SsoSetupTest::start()`), then sends them to the provider.
 * The sign-in callback ends the test (`SsoSetupTest::take()`): it signs nobody
 * in, creates, links and changes nothing.
 *
 * Administrators only; a signed-in POST with the form token, nothing else.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\SsoSetupTest;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$provider = (array_key_exists('provider', $_POST) === true && is_string($_POST['provider']) === true) ? $_POST['provider'] : '';
$back     = Site::url('admin/integrations/sso-guide/' . ($provider === 'google' ? 'google' : 'microsoft'));

$stop = static function (string $message) use ($back): never {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = 'warning';
    header('Location: ' . $back, true, 302);
    exit();
};

if ($provider !== 'ms365' && $provider !== 'google') {
    $stop('The test was not started: it did not say which sign-in to test.');
}
if (($provider === 'ms365' && Auth::isMS365Configured() === false) || ($provider === 'google' && Auth::isGoogleConfigured() === false)) {
    $stop('The test was not started: fill in the earlier steps first.');
}
$userId = isset($_SESSION['user_id']) === true ? (int) $_SESSION['user_id'] : 0;
if (SsoSetupTest::start($provider, $userId, Site::id()) === false) {
    $stop('The test was not started. Please try again.');
}

header('Location: ' . Site::url($provider === 'ms365' ? 'login/ms365' : 'login/google'), true, 302);
exit();
