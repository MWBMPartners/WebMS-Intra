<?php
// Path: _apps/documents/link/select.php
/**
 * -----------------------------------------------------------------------------
 * Documents — a file was chosen: find out about it, then ask 🔗
 * -----------------------------------------------------------------------------
 * Receives ONE thing from the browser: the company and the file's number. The
 * name, the web address, the size and who can open it are all asked of the
 * company here, with the person's own key, so a forged post cannot make the
 * library point somewhere else or claim a file is open to everybody. The
 * answer is kept in the session (never in a form the person could edit) and
 * the person is sent on to the confirmation page.
 *
 * @package   Portal\Documents
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\LinkedFiles;
use Portal\Core\Site;

require __DIR__ . DIRECTORY_SEPARATOR . '_gate.php';

$wantsJson = (string) ($_POST['wantJson'] ?? '') === '1';
$reply = static function (bool $ok, string $message, string $to) use ($wantsJson): void {
    if ($wantsJson === true) {
        header('Content-Type: application/json; charset=utf-8');
        // The form token was spent by this request; hand back a fresh one (#1134).
        echo json_encode(['ok' => $ok, 'message' => $message, 'next' => $to, 'csrfToken' => Auth::csrfToken()]);
        exit();
    }
    if ($ok === false) {
        $_SESSION['flash_msg']  = $message;
        $_SESSION['flash_type'] = 'danger';
    }
    header('Location: ' . $to);
    exit();
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$provider = (string) ($_POST['provider'] ?? '');
$itemId   = (string) ($_POST['itemID'] ?? '');
$back     = Site::url('documents/link');
if (in_array($provider, LinkedFiles::readyProviders(App::db(), Site::id()), true) === false || LinkedFiles::idLooksValid($provider, $itemId) === false) {
    $reply(false, 'That file could not be used.', $back);
}

$db     = App::db();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$token  = LinkedFiles::accessToken($db, Site::id(), $userId, $provider);
if ($token === null) {
    $reply(false, 'Your connection has expired. Please connect again.', Site::url('account/integrations/files'));
}
$file = LinkedFiles::describeFile($provider, $token, $itemId);
if ($file === null) {
    $reply(false, 'The company would not describe that file, or it is a folder, or it cannot be opened from a web address. Choose another.', $back);
}

$_SESSION['file_link_pending'] = [
    'provider'  => $provider,
    'itemID'    => $itemId,
    'file'      => $file,
    'userID'    => $userId,
    'siteID'    => Site::id(),
    'checkedAt' => gmdate('Y-m-d H:i:s'),
    'at'        => time(),
];
$reply(true, 'ok', Site::url('documents/link/confirm'));
