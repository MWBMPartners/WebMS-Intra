<?php
// Path: _apps/account/integrations/files-disconnect.php
/**
 * -----------------------------------------------------------------------------
 * Disconnect your own Microsoft or Google account 🔗
 * -----------------------------------------------------------------------------
 * Deletes the person's stored keys. Documents already linked stay: a link is
 * only an address, and the company decides who may open it. The portal cannot
 * tell the company to forget the permission; the page says where the person can
 * do that (their own account's list of connected apps).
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
use Portal\Core\LinkedFiles;
use Portal\Core\Logger;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}
$provider = (string) ($_POST['provider'] ?? '');
if (in_array($provider, LinkedFiles::PROVIDERS, true) === true) {
    LinkedFiles::disconnect(App::db(), Site::id(), (int) ($_SESSION['user_id'] ?? 0), $provider);
    Logger::activity('FileLinkAccountDisconnected', 'Disconnected a ' . $provider . ' account', (int) ($_SESSION['user_id'] ?? 0));
}
$_SESSION['flash_msg']  = 'Disconnected.';
$_SESSION['flash_type'] = 'success';
header('Location: ' . Site::url('account/integrations/files'));
exit();
