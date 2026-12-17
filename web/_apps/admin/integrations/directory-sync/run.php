<?php
// Path: _apps/admin/integrations/directory-sync/run.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Directory sync "Run now" ▶️
 * -----------------------------------------------------------------------------
 * Runs the sync once, now, for the open organisation. `DirectorySync::run()`
 * itself refuses unless the sync is turned on and a preview has been seen, so
 * this page cannot skip either. POST only, with the form token.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\DirectorySync;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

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

$result  = DirectorySync::run(App::db(), Site::id(), 'manual', isset($_POST['confirmLarge']) === true);
$applied = is_array($result['applied'] ?? null) === true ? $result['applied'] : [];
$reason  = (string) ($result['reason'] ?? '');

if ((string) $result['outcome'] !== 'ok') {
    $message = DirectorySync::REASONS[$reason] ?? 'The run did not complete. Nothing further was changed.';
    $type    = 'danger';
} elseif ($reason !== '') {
    $message = (DirectorySync::REASONS[$reason] ?? 'A safety stop applied.')
        . ' Tick the box next to Run now if you have checked the preview and accept it.';
    $type    = 'warning';
} else {
    $message = 'Directory sync finished: ' . (int) ($applied['created'] ?? 0) . ' created, '
        . (int) ($applied['switchedOff'] ?? 0) . ' switched off, '
        . (int) ($applied['switchedOn'] ?? 0) . ' switched back on'
        . ((int) ($applied['failed'] ?? 0) > 0 ? ', ' . (int) $applied['failed'] . ' could not be changed.' : '.');
    $type    = 'success';
}

Logger::activity('DirectorySyncRunManually', 'Directory sync was run by an administrator', $_SESSION['user_id'] ?? null);

$_SESSION['flash_msg']  = $message;
$_SESSION['flash_type'] = $type;
header('Location: ' . Site::url('admin/integrations/directory-sync'), true, 302);
exit();
