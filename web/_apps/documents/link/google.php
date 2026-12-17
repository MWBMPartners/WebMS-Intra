<?php
// Path: _apps/documents/link/google.php
/**
 * -----------------------------------------------------------------------------
 * Documents — choose a file with Google's own picker 🔗
 * -----------------------------------------------------------------------------
 * With the narrow `drive.file` permission the portal can see ONLY files the
 * person picks in Google's picker, so the picking happens in the person's
 * browser, in Google's window. This page hands the browser three things the
 * picker needs: the person's short-lived key (good for about an hour, and good
 * only for `drive.file`), the browser key, and the project number. It never
 * hands over the client secret or the renewal key.
 *
 * What the browser then sends back is ONLY the chosen file's number, posted to
 * documents/link/select, which asks Google again about that file with the
 * person's key. Nothing else the browser says about the file is believed.
 *
 * Google's picker needs three of Google's own hosts allowed on this ONE page
 * (script, window, and connection), by the page-scoped $cspScriptExtra,
 * $cspFrameExtra and $cspConnectExtra. No other page allows them.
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

if (LinkedFiles::providerReady(LinkedFiles::GOOGLE) === false
    || LinkedFiles::connection($db, Site::id(), $userId, LinkedFiles::GOOGLE) === null) {
    header('Location: ' . Site::url('documents/link'));
    exit();
}
$token  = LinkedFiles::accessToken($db, Site::id(), $userId, LinkedFiles::GOOGLE);
$picker = LinkedFiles::googlePickerSettings();

// 🔐 Google's own hosts, on this page only.
$cspScriptExtra  = 'https://apis.google.com https://www.gstatic.com';
$cspFrameExtra   = 'https://docs.google.com';
$cspConnectExtra = 'https://apis.google.com';

$pageTitle   = 'Choose a file from Google Drive';
$pageSection = 'documents';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Documents' => Site::url('documents'), 'Link a file' => Site::url('documents/link'), 'Google Drive' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-brands fa-google-drive me-2"></i>Choose a file from Google Drive</h1>

<?php if ($token === null): ?>
    <div class="alert alert-warning">Google would not give the portal a key, so the picker cannot open. Your connection may have
        expired: <a href="<?php echo $h(Site::url('account/integrations/files')); ?>">disconnect and connect again</a>.</div>
<?php else: ?>
    <p class="text-secondary">Google's window opens on top of this page. The portal sees only the file you pick.</p>
    <div id="fileLinkPicker"
         data-token="<?php echo $h($token); ?>"
         data-api-key="<?php echo $h($picker['apiKey']); ?>"
         data-app-id="<?php echo $h($picker['appId']); ?>"
         data-select-url="<?php echo $h(Site::url('documents/link/select')); ?>"
         data-csrf="<?php echo $h(Auth::csrfToken()); ?>">
        <button type="button" class="btn btn-primary" id="fileLinkPickerOpen" disabled>
            <i class="fa-solid fa-folder-open me-1"></i>Open Google Drive</button>
        <span class="small text-muted ms-2" id="fileLinkPickerStatus">Loading Google's picker…</span>
    </div>
    <script src="<?php echo $h(Site::url('assets/js/file-link-picker.js')); ?>" nonce="<?php echo $h(App::cspNonce()); ?>" defer></script>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
