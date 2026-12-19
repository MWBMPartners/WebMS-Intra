<?php
// Path: _apps/account/integrations/files-connect.php
/**
 * -----------------------------------------------------------------------------
 * Connect your own Microsoft or Google account, to pick files to link 🔗
 * -----------------------------------------------------------------------------
 * Starts the company's own sign-in. Keeps a one-time `state` value in the
 * session so only the sign-in this page started can come back (the callback
 * refuses anything else). The return address comes from the installation's
 * saved web address (PortalAddress), never from the request's host name.
 *
 * Only an administrator may connect, because only an administrator may add a
 * file to Documents; linking is not a way round that.
 *
 * @package   Portal\Account
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Capabilities;
use Portal\Core\LinkedFiles;
use Portal\Core\PortalAddress;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false && App::can(Capabilities::DOCUMENTS_LINK) === false) {
    Router::renderError(403);
    return;
}

$back     = Site::url('account/integrations/files');
$provider = (string) ($_GET['provider'] ?? '');
$fail     = static function (string $message) use ($back): void {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . $back);
    exit();
};

if (in_array($provider, LinkedFiles::PROVIDERS, true) === false || in_array($provider, LinkedFiles::readyProviders(App::db(), Site::id()), true) === false) {
    $fail('That service is not switched on for this installation.');
}
$redirect = PortalAddress::absolute('account/integrations/files/callback');
if ($redirect === '') {
    $fail('This installation has no web address saved yet, so the company cannot send you back. Ask a global administrator to set it.');
}

$state = bin2hex(random_bytes(16));
$_SESSION['file_link_oauth'] = ['state' => $state, 'provider' => $provider, 'at' => time()];

$url = LinkedFiles::authorizeUrl($provider, $redirect, $state, LinkedFiles::modeFor(App::db(), Site::id()));
if ($url === null) {
    $fail('The sign-in address could not be made.');
}
header('Location: ' . $url);
exit();
