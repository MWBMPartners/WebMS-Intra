<?php
// Path: _apps/admin/integrations/shared-libraries/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — save the shared libraries list 📚
 * -----------------------------------------------------------------------------
 * Adds or removes one library (`SharedLibraries` judges and stores). Administrators
 * only, a POST with the form token. Stage 1 records the list; it contacts nobody.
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
use Portal\Core\SharedLibraries;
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

$redirect = Site::url('admin/integrations/shared-libraries');
$actorId  = isset($_SESSION['user_id']) === true ? (int) $_SESSION['user_id'] : 0;
$siteId   = Site::id();

$finish = static function (string $message, string $type) use ($redirect): never {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $redirect, true, 302);
    exit();
};
// A field that is not a plain string (a?x[]=1) counts as not sent.
$text = static fn (string $name): ?string => (array_key_exists($name, $_POST) === true && is_string($_POST[$name]) === true) ? $_POST[$name] : null;

$action = (string) ($text('action') ?? '');

if ($action === 'add') {
    $result = SharedLibraries::add(
        $mysqli,
        $siteId,
        (string) ($text('provider') ?? ''),
        (string) ($text('label') ?? ''),
        (string) ($text('libraryRef') ?? ''),
        (string) ($text('libraryName') ?? ''),
        (string) ($text('signInMode') ?? ''),
        (string) ($text('access') ?? ''),
        $actorId
    );
    $finish($result['ok'] === true ? 'Saved. The library is on the list. Nothing has been contacted yet: connecting to it comes in the next stage.' : $result['why'], $result['ok'] === true ? 'success' : 'danger');
}

if ($action === 'remove') {
    $result = SharedLibraries::remove($mysqli, $siteId, (int) ($text('libraryID') ?? 0), $actorId);
    $finish($result['ok'] === true ? 'Removed from the list. Links already made to its files are not touched.' : $result['why'], $result['ok'] === true ? 'success' : 'danger');
}

$finish('Nothing was saved: the form did not say what to do.', 'warning');
