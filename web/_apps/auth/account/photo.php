<?php
// Path: apps/auth/account/photo.php
/**
 * -----------------------------------------------------------------------------
 * A member's profile photo, as a picture (#798)
 * -----------------------------------------------------------------------------
 * GET account/photo?id=N. Who may be sent it is decided by
 * `Portal\Core\ProfilePhoto::fileFor()` and nowhere else; everybody else gets
 * the ordinary "not found", whether or not there is such a person or photo.
 * The stored file holds no hidden details (only a cleaned copy is ever kept).
 *
 * `Cache-Control: private, no-store`: the offline copy (sw.js) and any shared
 * cache must never keep it, and a changed choice takes effect at once.
 *
 * @package    Portal\Auth
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\ProfilePhoto;
use Portal\Core\Router;

Auth::requireLogin();

$ownerId = is_string($_GET['id'] ?? null) === true && preg_match('/^[1-9][0-9]{0,9}$/D', $_GET['id']) === 1
    ? (int) $_GET['id'] : 0;
$viewer  = (int) ($_SESSION['user_id'] ?? 0);

$file  = ProfilePhoto::fileFor(App::db(), $ownerId, $viewer);
$bytes = $file === null ? false : @file_get_contents($file['path']);
if ($file === null || $bytes === false) {
    Router::renderError(404);
    exit();
}

// A list page asks for many of these at once: do not hold the session for each.
session_write_close();

header('Content-Type: ' . $file['mime']);
header('Content-Length: ' . strlen($bytes));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="profile-photo.' . pathinfo($file['path'], PATHINFO_EXTENSION) . '"');
echo $bytes;
exit();
