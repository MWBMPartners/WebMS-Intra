<?php
// Path: _apps/admin/integrations/shared-libraries/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Shared libraries (SharePoint and Google shared drives) 📚
 * -----------------------------------------------------------------------------
 * The libraries an organisation names for linking files into Documents (D-259).
 * Stage 1: this page records the list; `SharedLibraries` judges and stores it.
 * Nothing is contacted from here. Administrators only.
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

$pageTitle   = 'Shared libraries';
$pageSection = 'admin';
$breadcrumbs = [
    'Dashboard'    => Site::url(''),
    'Admin'        => Site::url('admin'),
    'Integrations' => Site::url('admin/integrations'),
    'Shared libraries' => '',
];

$esc    = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$siteId = Site::id();

$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? '');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

$readFailed = false;
try {
    $libraries = SharedLibraries::listFor($mysqli, $siteId);
} catch (\Throwable $e) {
    // Files can reach a server before "Run migrations" is pressed: say so rather than show an empty list.
    $libraries  = [];
    $readFailed = true;
}

$csrf = Auth::csrfToken();
$post = Site::url('admin/integrations/shared-libraries/save');

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="mb-4">
    <h1 class="mb-1"><i class="fa-solid fa-book-bookmark me-2" aria-hidden="true"></i>Shared libraries</h1>
    <p class="text-secondary mb-0">Name the SharePoint libraries and Google shared drives your organisation links files from.</p>
</div>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $esc($flashType !== '' ? $flashType : 'info'); ?>" role="alert"><?php echo $esc($flashMsg); ?></div>
<?php endif; ?>
<?php if ($readFailed === true): ?>
    <div class="alert alert-warning" role="alert" data-shared-libraries-unreadable="1">The list could not be read. If the portal was just updated, open Admin, Upgrade and run the database upgrade first.</div>
<?php endif; ?>

<div class="alert alert-info small" role="note">
    <strong>This is the first stage.</strong> This page records which libraries you use. <strong>Nothing has been connected or checked with Microsoft or Google yet</strong>:
    signing in to a library, browsing it and linking its files arrive in the next stages. The aim is one shared library per purpose, reached with <strong>one service account</strong>
    given access to only that library, never a whole company's files and never people's personal OneDrive or Google Drive.
</div>

<div class="card mb-4" id="libraries">
    <div class="card-header"><h2 class="h5 mb-0">Your libraries</h2></div>
    <div class="card-body">
        <?php if ($libraries === []): ?>
            <p class="text-secondary">No libraries named yet.</p>
        <?php else: ?>
            <div class="portal-data-list mb-3">
                <?php foreach ($libraries as $lib): ?>
                    <div class="portal-data-row">
                        <div class="col-12 col-md-9">
                            <span class="fw-semibold"><?php echo $esc($lib['label']); ?></span>
                            <span class="badge bg-secondary ms-1"><?php echo $esc(SharedLibraries::PROVIDERS[$lib['provider']] ?? $lib['provider']); ?></span>
                            <div class="small font-monospace text-secondary"><?php echo $esc($lib['libraryRef']); ?><?php echo $lib['libraryName'] !== '' ? ' / ' . $esc($lib['libraryName']) : ''; ?></div>
                            <div class="small text-secondary"><?php echo $esc(SharedLibraries::SIGN_IN_MODES[$lib['signInMode']] ?? $lib['signInMode']); ?> &middot; <?php echo $esc(SharedLibraries::ACCESS_LEVELS[$lib['access']] ?? $lib['access']); ?></div>
                        </div>
                        <div class="col-12 col-md-3 text-md-end">
                            <form method="POST" action="<?php echo $esc($post); ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo $esc($csrf); ?>">
                                <input type="hidden" name="action" value="remove">
                                <input type="hidden" name="libraryID" value="<?php echo (int) $lib['libraryID']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger" data-confirm="Take this library off the list? Links already made to its files are not touched.">Remove</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <h3 class="h6">Add a library</h3>
        <form method="POST" action="<?php echo $esc($post); ?>" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?php echo $esc($csrf); ?>">
            <input type="hidden" name="action" value="add">
            <div class="col-12 col-md-4">
                <label class="form-label small fw-semibold" for="sl-provider">Type</label>
                <select class="form-select" id="sl-provider" name="provider">
                    <?php foreach (SharedLibraries::PROVIDERS as $k => $v): ?><option value="<?php echo $esc($k); ?>"><?php echo $esc($v); ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-8">
                <label class="form-label small fw-semibold" for="sl-label">Your name for it</label>
                <input type="text" class="form-control" id="sl-label" name="label" required maxlength="100" placeholder="Church shared files">
            </div>
            <div class="col-12">
                <label class="form-label small fw-semibold" for="sl-ref">SharePoint site address, or Google shared drive ID</label>
                <input type="text" class="form-control font-monospace" id="sl-ref" name="libraryRef" required maxlength="300" autocomplete="off" placeholder="https://yourcompany.sharepoint.com/sites/Team">
                <div class="form-text">SharePoint: the address of the site (not a file or page). Google: open the shared drive in Google Drive and copy the code at the end of its address.</div>
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label small fw-semibold" for="sl-name">SharePoint library name</label>
                <input type="text" class="form-control" id="sl-name" name="libraryName" maxlength="100" placeholder="Documents">
                <div class="form-text">Leave empty for "Documents". Not used for Google.</div>
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label small fw-semibold" for="sl-mode">Signs in with</label>
                <select class="form-select" id="sl-mode" name="signInMode">
                    <?php foreach (SharedLibraries::SIGN_IN_MODES as $k => $v): ?><option value="<?php echo $esc($k); ?>"><?php echo $esc($v); ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label small fw-semibold" for="sl-access">The portal may</label>
                <select class="form-select" id="sl-access" name="access">
                    <?php foreach (SharedLibraries::ACCESS_LEVELS as $k => $v): ?><option value="<?php echo $esc($k); ?>"><?php echo $esc($v); ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Add library</button></div>
        </form>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
