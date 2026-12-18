<?php
// Path: _apps/admin/integrations/whatsapp-public/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Public WhatsApp messages: write, approve, copy 💬
 * -----------------------------------------------------------------------------
 * For messages meant for a WhatsApp community or channel. WhatsApp has no
 * official way for software to post into either, so the portal never sends
 * one: a message is written here, a person who holds "Approve public WhatsApp
 * messages" approves it, and only then is it shown ready to copy. The rules
 * live in Portal\Core\WhatsAppPublic.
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
use Portal\Core\Capabilities;
use Portal\Core\Site;
use Portal\Core\WhatsAppPublic;

Auth::ensureSession();
Auth::requireLogin();
$mayApprove = App::can(Capabilities::WHATSAPP_APPROVE) === true;
if (App::isAdmin() === false && $mayApprove === false) {
    http_response_code(403);
    exit('Forbidden');
}

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$esc    = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$csrf   = $esc(Auth::csrfToken());
$post   = Site::url('admin/integrations/whatsapp-public/save');
$selfOk = WhatsAppPublic::selfApproveAllowed($SETTINGS);

$posts = [];
$stmt = $mysqli->prepare(
    'SELECT `postID`, `bodyText`, `status`, `requestedByID`, `createdAt` FROM `tblWhatsAppPublicPost` '
    . 'WHERE `siteID` = ? ORDER BY `postID` DESC LIMIT 50'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $posts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}

$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? 'info');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
if (in_array($flashType, ['success', 'danger', 'warning', 'info'], true) === false) {
    $flashType = 'info';
}

$words = [
    WhatsAppPublic::PENDING   => ['Waiting for approval', 'bg-warning text-dark'],
    WhatsAppPublic::APPROVED  => ['Approved', 'bg-success'],
    WhatsAppPublic::REJECTED  => ['Turned down', 'bg-secondary'],
    WhatsAppPublic::WITHDRAWN => ['Withdrawn', 'bg-secondary'],
];

$pageTitle   = 'Public WhatsApp messages';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Public WhatsApp messages' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-brands fa-whatsapp me-2"></i>Public WhatsApp messages</h1>
<p class="text-secondary">
    For a WhatsApp community or channel that the public can read. <strong>The portal cannot post into those for you</strong>:
    WhatsApp does not allow software to. Instead, write the message here, have a person who may approve it check it, and then
    copy it into WhatsApp yourself. Urgent messages to a small team can go straight to a WhatsApp group through
    <a href="<?php echo $esc(Site::url('admin/integrations/chat-alerts')); ?>">Chat alerts</a>.
</p>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $esc($flashType); ?>" role="status"><?php echo $esc($flashMsg); ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header"><strong>Write a message</strong></div>
    <div class="card-body">
        <form method="post" action="<?php echo $esc($post); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="action" value="write">
            <label class="form-label" for="wp-body">The message</label>
            <textarea class="form-control" id="wp-body" name="bodyText" rows="4" maxlength="<?php echo (int) WhatsAppPublic::MAX_LENGTH; ?>" required></textarea>
            <div class="form-text">Up to <?php echo (int) WhatsAppPublic::MAX_LENGTH; ?> letters. Write it as the public should read it, with nothing private in it.</div>
            <button class="btn btn-primary mt-2" type="submit"><i class="fa-solid fa-paper-plane me-1"></i>Send for approval</button>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Messages</strong></div>
    <div class="card-body">
        <?php if (count($posts) === 0): ?>
            <p class="text-muted mb-0">Nothing has been written yet.</p>
        <?php endif; ?>
        <?php foreach ($posts as $p): ?>
            <?php
            $status  = (string) $p['status'];
            $pid     = (int) $p['postID'];
            $label   = $words[$status] ?? [$status, 'bg-secondary'];
            $mine    = $p['requestedByID'] !== null && (int) $p['requestedByID'] === $userId;
            $blocked = WhatsAppPublic::whyNotAllowedToDecide(['status' => $status, 'requestedByID' => $p['requestedByID'] === null ? null : (int) $p['requestedByID']], $userId, $selfOk);
            ?>
            <div class="border rounded p-3 mb-3">
                <div class="d-flex justify-content-between flex-wrap gap-2 mb-2">
                    <span class="badge <?php echo $esc($label[1]); ?>"><?php echo $esc($label[0]); ?></span>
                    <span class="small text-muted"><?php echo $esc((string) $p['createdAt']); ?> UTC<?php echo $mine ? ' · written by you' : ''; ?></span>
                </div>
                <?php if ($status === WhatsAppPublic::APPROVED): ?>
                    <label class="form-label small" for="wp-copy-<?php echo $pid; ?>">Approved. Click the box, copy the words, and paste them into WhatsApp.</label>
                    <textarea class="form-control" id="wp-copy-<?php echo $pid; ?>" rows="4" readonly data-portal-select-on-click><?php echo $esc((string) $p['bodyText']); ?></textarea>
                <?php else: ?>
                    <p class="mb-2" style="white-space: pre-wrap;"><?php echo $esc((string) $p['bodyText']); ?></p>
                <?php endif; ?>
                <?php if ($status === WhatsAppPublic::PENDING): ?>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <?php if ($mayApprove === true && $blocked === ''): ?>
                            <form method="post" action="<?php echo $esc($post); ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                                <input type="hidden" name="postID" value="<?php echo $pid; ?>">
                                <button class="btn btn-success btn-sm" type="submit" name="action" value="approve">Approve</button>
                                <button class="btn btn-outline-secondary btn-sm" type="submit" name="action" value="reject">Turn down</button>
                            </form>
                        <?php elseif ($mayApprove === true): ?>
                            <span class="small text-muted"><?php echo $esc($blocked); ?></span>
                        <?php endif; ?>
                        <?php if ($mine === true): ?>
                            <form method="post" action="<?php echo $esc($post); ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                                <input type="hidden" name="postID" value="<?php echo $pid; ?>">
                                <button class="btn btn-outline-danger btn-sm" type="submit" name="action" value="withdraw">Withdraw</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<p class="small text-muted">
    Approving only makes the words available to copy. Nothing is sent from here, and the portal cannot tell whether anybody pasted it.
    The person who wrote a message cannot approve it<?php echo $selfOk === true ? ' (not enforced here: this organisation has allowed it)' : ''; ?>.
</p>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
