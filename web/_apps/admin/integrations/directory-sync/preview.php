<?php
// Path: _apps/admin/integrations/directory-sync/preview.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Directory sync preview 👀
 * -----------------------------------------------------------------------------
 * Reads the directory and SHOWS what a run would do. It changes nothing except
 * the note of when this set-up was last previewed (which is what allows the
 * administrator to turn the sync on). POST only, with the form token.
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

$syncResult = DirectorySync::run(App::db(), Site::id(), 'preview');
Logger::activity('DirectorySyncPreviewed', 'Directory sync preview was run', $_SESSION['user_id'] ?? null);

$pageTitle   = 'Directory sync preview';
$pageSection = 'admin';
$breadcrumbs = [
    'Dashboard'      => Site::url(''),
    'Admin'          => Site::url('admin'),
    'Integrations'   => Site::url('admin/integrations'),
    'Directory sync' => Site::url('admin/integrations/directory-sync'),
    'Preview'        => '',
];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-eye me-2" aria-hidden="true"></i>Directory sync preview</h1>

<?php require __DIR__ . DIRECTORY_SEPARATOR . '_plan.php'; ?>

<a href="<?php echo htmlspecialchars(Site::url('admin/integrations/directory-sync'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">
    <i class="fa-solid fa-arrow-left me-1" aria-hidden="true"></i>Back to Directory sync
</a>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
