<?php
// Path: _apps/account/integrations/files.php
/**
 * -----------------------------------------------------------------------------
 * My account — connections for linking files 🔗
 * -----------------------------------------------------------------------------
 * Shows, for each company the installation has set up, whether THIS person has
 * connected their own account, with buttons to connect or disconnect. Tells them
 * plainly what connecting lets the portal do and not do.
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
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false && App::can(Capabilities::DOCUMENTS_LINK) === false) {
    Router::renderError(403);
    return;
}

$db     = App::db();
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$ready  = LinkedFiles::readyProviders(App::db(), Site::id());
$rows   = [];
foreach ($ready as $p) {
    $rows[$p] = LinkedFiles::connection($db, $siteId, $userId, $p);
}
$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
$csrf = Auth::csrfToken();
$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

$pageTitle   = 'Linking files — My Account';
$pageSection = 'account';
$breadcrumbs = ['Dashboard' => Site::url(''), 'My Account' => Site::url('account'), 'Linking files' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $h($flashType !== '' ? $flashType : 'info'); ?>"><?php echo $h($flashMsg); ?></div>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-solid fa-link me-2"></i>Linking files — My Account</h1>
<p class="text-secondary">
    Connect your own account so you can pick a file to add to Documents as a link. The portal can only
    <strong>read</strong>: it never copies a file, never changes who can open one, and cannot see anything you do not pick
    (Google) or anything but your own files (Microsoft).
</p>

<?php if ($ready === [] && LinkedFiles::modeFor($db, $siteId) === 'links'): ?>
    <div class="alert alert-info">This organisation allows only pasted web addresses, so there is no account to connect. Add a link on the Documents page instead.</div>
<?php elseif ($ready === []): ?>
    <div class="alert alert-info">Linking files from Microsoft or Google is not switched on for this installation.
        <?php if (App::isRootAdmin() === true): ?>
            <a href="<?php echo $h(Site::url('admin/integrations/files')); ?>">Set it up</a>.
        <?php else: ?>
            A global administrator can switch it on.
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php foreach ($rows as $provider => $row): ?>
    <div class="card mb-3">
        <div class="card-header"><strong><?php echo $h(LinkedFiles::providerName($provider)); ?></strong></div>
        <div class="card-body">
            <?php if ($row !== null): ?>
                <p class="mb-2"><i class="fa-solid fa-circle-check text-success me-1"></i>Connected: <strong><?php echo $h((string) ($row['accountLabel'] ?? '')); ?></strong></p>
                <form method="post" action="<?php echo $h(Site::url('account/integrations/files/disconnect')); ?>" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                    <input type="hidden" name="provider" value="<?php echo $h($provider); ?>">
                    <button type="submit" class="btn btn-outline-danger btn-sm" data-confirm="Disconnect this account? Files already linked stay linked.">Disconnect</button>
                </form>
                <p class="small text-muted mt-2 mb-0">Disconnecting removes the keys this portal holds. To also withdraw the permission, remove this
                    portal from the list of connected apps in your <?php echo $provider === LinkedFiles::MICROSOFT ? 'Microsoft' : 'Google'; ?> account settings.</p>
            <?php else: ?>
                <p><?php echo $provider === LinkedFiles::MICROSOFT
                    ? 'You will be asked to let this portal read your files in OneDrive. It will not be able to change them or their sharing.'
                    : 'You will pick each file in Google\'s own picker. This portal can see only the files you pick, and cannot change them or their sharing.'; ?></p>
                <a href="<?php echo $h(Site::url('account/integrations/files/connect')); ?>?provider=<?php echo $h($provider); ?>" class="btn btn-primary">
                    <i class="fa-solid fa-link me-1"></i>Connect</a>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
