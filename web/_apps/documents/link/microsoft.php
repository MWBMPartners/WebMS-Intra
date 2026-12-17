<?php
// Path: _apps/documents/link/microsoft.php
/**
 * -----------------------------------------------------------------------------
 * Documents — choose a file from your OneDrive 🔗
 * -----------------------------------------------------------------------------
 * Lists the connected person's own OneDrive, one folder at a time, with a
 * search box. Only a name, a size and whether it is a folder are shown; the
 * file's contents are never fetched. Pressing "Choose" posts the file's number
 * to documents/link/select, which asks Microsoft again about THAT file; nothing
 * the browser sends about a file is trusted.
 *
 * It reaches only the person's own OneDrive (the `Files.Read` permission). A
 * SharePoint library that is not in their OneDrive is not listed; the help page
 * says so.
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

$h      = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$db     = App::db();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

if (LinkedFiles::providerReady(LinkedFiles::MICROSOFT) === false
    || LinkedFiles::connection($db, Site::id(), $userId, LinkedFiles::MICROSOFT) === null) {
    header('Location: ' . Site::url('documents/link'));
    exit();
}

$folder = (string) ($_GET['folder'] ?? '');
if ($folder !== '' && LinkedFiles::idLooksValid(LinkedFiles::MICROSOFT, $folder) === false) {
    $folder = '';
}
$search = trim((string) ($_GET['q'] ?? ''));

$token  = LinkedFiles::accessToken($db, Site::id(), $userId, LinkedFiles::MICROSOFT);
$listed = $token !== null ? LinkedFiles::microsoftList($token, $folder !== '' ? $folder : null, $search) : null;

$pageTitle   = 'Choose a file from OneDrive';
$pageSection = 'documents';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Documents' => Site::url('documents'), 'Link a file' => Site::url('documents/link'), 'OneDrive' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $h($flashType !== '' ? $flashType : 'info'); ?>"><?php echo $h($flashMsg); ?></div>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-brands fa-microsoft me-2"></i>Choose a file from OneDrive</h1>

<form method="get" action="<?php echo $h(Site::url('documents/link/microsoft')); ?>" class="row g-2 mb-3">
    <div class="col-sm-8 col-md-6">
        <label class="visually-hidden" for="q">Search your OneDrive</label>
        <input type="search" id="q" name="q" class="form-control" maxlength="100" value="<?php echo $h($search); ?>" placeholder="Search your OneDrive by name">
    </div>
    <div class="col-auto"><button class="btn btn-outline-primary" type="submit">Search</button></div>
    <?php if ($search !== '' || $folder !== ''): ?>
        <div class="col-auto"><a class="btn btn-link" href="<?php echo $h(Site::url('documents/link/microsoft')); ?>">Back to the top</a></div>
    <?php endif; ?>
</form>

<?php if ($listed === null): ?>
    <div class="alert alert-warning">Microsoft did not answer, or would not let the portal read your files. Your connection may have
        expired: <a href="<?php echo $h(Site::url('account/integrations/files')); ?>">disconnect and connect again</a>.</div>
<?php elseif ($listed['items'] === []): ?>
    <div class="alert alert-info">Nothing here.</div>
<?php else: ?>
    <div class="portal-data-list mb-3">
        <?php foreach ($listed['items'] as $item): ?>
            <div class="portal-data-row align-items-center">
                <div class="col-8">
                    <?php if ($item['isFolder'] === true): ?>
                        <i class="fa-solid fa-folder text-warning me-2"></i>
                        <a href="<?php echo $h(Site::url('documents/link/microsoft')); ?>?folder=<?php echo $h(rawurlencode($item['id'])); ?>"><?php echo $h($item['name']); ?></a>
                    <?php else: ?>
                        <i class="fa-solid fa-file me-2 text-muted"></i><?php echo $h($item['name']); ?>
                        <small class="text-muted ms-2"><?php echo $h(number_format(max(1, (int) round($item['size'] / 1024))) . ' KB'); ?></small>
                    <?php endif; ?>
                </div>
                <div class="col-4 text-end">
                    <?php if ($item['isFolder'] === false): ?>
                        <form method="post" action="<?php echo $h(Site::url('documents/link/select')); ?>" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?php echo $h(Auth::csrfToken()); ?>">
                            <input type="hidden" name="provider" value="microsoft">
                            <input type="hidden" name="itemID" value="<?php echo $h($item['id']); ?>">
                            <button type="submit" class="btn btn-sm btn-primary">Choose</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php if ($listed['hasMore'] === true): ?>
        <p class="small text-muted">Only the first 50 are shown. Use the search box to find the file you want.</p>
    <?php endif; ?>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
