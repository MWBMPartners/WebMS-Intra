<?php
// Path: _apps/account/integrations/files-callback.php
/**
 * -----------------------------------------------------------------------------
 * The company sends the person back here after they agree (or refuse) 🔗
 * -----------------------------------------------------------------------------
 * Checks the one-time `state` the connect page stored (and that it is under ten
 * minutes old), trades the code for keys, asks the company which account it is,
 * and stores the keys encrypted. Anything wrong ends in a plain message and
 * nothing stored. The company's own error words are never shown or logged: they
 * can repeat the code.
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
use Portal\Core\Logger;
use Portal\Core\PortalAddress;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false && App::can(Capabilities::DOCUMENTS_LINK) === false) {
    Router::renderError(403);
    return;
}

$back    = Site::url('account/integrations/files');
$pending = $_SESSION['file_link_oauth'] ?? null;
unset($_SESSION['file_link_oauth']); // one try only
$finish = static function (string $message, string $type) use ($back): void {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $back);
    exit();
};

$state = (string) ($_GET['state'] ?? '');
$code  = (string) ($_GET['code'] ?? '');
if (is_array($pending) === false
    || hash_equals((string) ($pending['state'] ?? ''), $state) === false
    || $state === ''
    || time() - (int) ($pending['at'] ?? 0) > 600) {
    $finish('That sign-in could not be matched to a request made here, so nothing was connected. Please start again.', 'danger');
}
$provider = (string) $pending['provider'];
if ($code === '' || isset($_GET['error']) === true) {
    $finish('Nothing was connected: the sign-in was cancelled or the company did not agree.', 'warning');
}
if (LinkedFiles::providerReady($provider) === false) {
    $finish('That service has been switched off for this installation.', 'danger');
}

if (LinkedFiles::modeFor(App::db(), Site::id()) === 'links') {
    $finish('Connecting an account is switched off for this organisation: only pasted web addresses can be linked.', 'danger');
}

$tokens = LinkedFiles::exchangeCode($provider, $code, PortalAddress::absolute('account/integrations/files/callback'));
if ($tokens === null || $tokens['refresh'] === '') {
    $finish('The company did not give the portal what it needs to stay connected, so nothing was connected. Please try again.', 'danger');
}
$who = LinkedFiles::whoAmI($provider, $tokens['access']);
if ($who === null) {
    $finish('The company would not say which account this is, so nothing was connected. Please try again.', 'danger');
}

$ok = LinkedFiles::saveConnection(App::db(), Site::id(), (int) ($_SESSION['user_id'] ?? 0), $provider, $tokens, $who['label'], $who['id']);
if ($ok === false) {
    $finish('The connection could not be saved. Please try again.', 'danger');
}
Logger::activity('FileLinkAccountConnected', 'Connected a ' . $provider . ' account for linking files', (int) ($_SESSION['user_id'] ?? 0));
$finish('Connected: ' . $who['label'] . '.', 'success');
