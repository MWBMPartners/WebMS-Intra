<?php
// Path: _apps/admin/release-notes/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Release Notes Viewer 📜
 * -----------------------------------------------------------------------------
 * Shows the plain-English release notes (RELEASE-NOTES.md, #1168, D-225) that
 * came with this copy of the portal, and, on a second view, the developer's
 * change log (CHANGELOG.md). Portal\Core\ReleaseNotes is the one place that
 * finds either file and turns it into HTML.
 *
 * A copy without the file gets a plain sentence. This page used to list the
 * places it had looked, which printed server paths to the screen.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   2.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\ReleaseNotes;
use Portal\Core\Router;
use Portal\Core\Site;

$pageTitle   = 'Release notes';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Release notes' => ''];

Auth::ensureSession();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

// The view is one of two words; the file name is never taken from the request.
$developerView = ($_GET['view'] ?? '') === 'developer';
$file          = $developerView === true ? ReleaseNotes::CHANGELOG : ReleaseNotes::NOTES;
$path          = ReleaseNotes::locate($file, (string) PORTAL_ROOT);
$markdown      = $path !== null ? (string) file_get_contents($path) : '';
if ($developerView === false) {
    $markdown = ReleaseNotes::withoutWriterComment($markdown);
}
$installed = (string) require PORTAL_CORE . DIRECTORY_SEPARATOR . 'version.php';
$here      = Site::url('admin/release-notes');

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-clipboard-list me-2"></i>Release notes</h1>
        <p class="text-secondary mb-0">Installed version <?php echo htmlspecialchars($installed, ENT_QUOTES, 'UTF-8'); ?>.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('admin'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">
        <i class="fa-solid fa-arrow-left me-1"></i> Back to Admin
    </a>
</div>

<ul class="nav nav-pills mb-3">
    <li class="nav-item">
        <a class="nav-link<?php echo $developerView === false ? ' active' : ''; ?>" href="<?php echo htmlspecialchars($here, ENT_QUOTES, 'UTF-8'); ?>">What has changed</a>
    </li>
    <li class="nav-item">
        <a class="nav-link<?php echo $developerView === true ? ' active' : ''; ?>" href="<?php echo htmlspecialchars($here . '?view=developer', ENT_QUOTES, 'UTF-8'); ?>">Developer change log</a>
    </li>
</ul>

<?php if ($path === null): ?>
    <div class="alert alert-warning" data-release-notes-missing>
        <i class="fa-solid fa-triangle-exclamation me-1"></i>
        <?php echo $developerView === true ? 'This copy of the portal has no developer change log file.' : 'This copy of the portal has no release-notes file.'; ?>
        It arrives with each installation package and each deploy.
    </div>
<?php else: ?>
    <div class="card shadow-sm">
        <div class="card-body portal-release-notes">
            <?php echo ReleaseNotes::toHtml($markdown); ?>
        </div>
    </div>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
