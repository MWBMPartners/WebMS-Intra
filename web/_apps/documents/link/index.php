<?php
// Path: _apps/documents/link/index.php
/**
 * -----------------------------------------------------------------------------
 * Documents — add a link to a file at Microsoft or Google 🔗
 * -----------------------------------------------------------------------------
 * Step one: which company. Each ready company is a card: pick a file, or
 * connect first. States the promise plainly before anything is chosen.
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

$db     = App::db();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

$pageTitle   = 'Link a file';
$pageSection = 'documents';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Documents' => Site::url('documents'), 'Link a file' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $h($flashType !== '' ? $flashType : 'info'); ?>"><?php echo $h($flashMsg); ?></div>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-solid fa-link me-2"></i>Link a file</h1>
<p class="text-secondary">
    The file stays where it is. Documents keeps only its web address and a title, so nothing is copied, and the person who owns
    the file stays in charge of who can open it. <strong>This portal never changes who can open a file</strong>: if members
    cannot open it, you will be warned before it is added, and the owner has to change the sharing.
</p>

<div class="row g-3">
    <?php foreach (LinkedFiles::readyProviders(App::db(), Site::id()) as $provider): ?>
        <?php $connected = LinkedFiles::connection($db, Site::id(), $userId, $provider); ?>
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-header"><strong><?php echo $h(LinkedFiles::providerName($provider)); ?></strong></div>
                <div class="card-body">
                    <?php if ($connected !== null): ?>
                        <p class="small text-muted">Connected as <strong><?php echo $h((string) ($connected['accountLabel'] ?? '')); ?></strong></p>
                        <a class="btn btn-primary" href="<?php echo $h(Site::url('documents/link/' . $provider)); ?>">
                            <i class="fa-solid fa-folder-open me-1"></i>Choose a file</a>
                    <?php else: ?>
                        <p>Connect your own account first. You are asked once, and can disconnect at any time.</p>
                        <a class="btn btn-outline-primary" href="<?php echo $h(Site::url('account/integrations/files/connect')); ?>?provider=<?php echo $h($provider); ?>">
                            <i class="fa-solid fa-plug me-1"></i>Connect</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<p class="mt-3"><a href="<?php echo $h(Site::url('documents')); ?>">Back to Documents</a></p>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
