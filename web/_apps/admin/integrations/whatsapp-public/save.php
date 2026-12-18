<?php
// Path: _apps/admin/integrations/whatsapp-public/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Public WhatsApp messages: write, approve, turn down, withdraw 💬
 * -----------------------------------------------------------------------------
 * One POST handler for the page beside it; `action` is write, approve, reject
 * or withdraw. A decision is made inside a transaction with the message's row
 * read FOR UPDATE and judged again there by WhatsAppPublic::whyNotAllowedToDecide(),
 * so two approvers pressing at once cannot both win, and a message decided
 * meanwhile is refused. Activity lines hold numbers only, never the words.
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
use Portal\Core\Logger;
use Portal\Core\Site;
use Portal\Core\WhatsAppPublic;

$back = Site::url('admin/integrations/whatsapp-public');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ' . $back, true, 302);
    exit();
}
Auth::ensureSession();
Auth::requireLogin();
$mayApprove = App::can(Capabilities::WHATSAPP_APPROVE) === true;
if (App::isAdmin() === false && $mayApprove === false) {
    http_response_code(403);
    exit('Forbidden');
}
if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$finish = static function (string $words, string $type) use ($back): void {
    $_SESSION['flash_msg']  = $words;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $back, true, 302);
    exit();
};

$action = (string) ($_POST['action'] ?? '');

if ($action === 'write') {
    $checked = WhatsAppPublic::checkText((string) ($_POST['bodyText'] ?? ''));
    if ($checked['ok'] === false) {
        $finish($checked['reason'], 'danger');
    }
    $stmt = $mysqli->prepare(
        'INSERT INTO `tblWhatsAppPublicPost` (`siteID`, `bodyText`, `status`, `requestedByID`) VALUES (?, ?, ?, ?)'
    );
    $pending = WhatsAppPublic::PENDING;
    $stmt->bind_param('issi', $siteId, $checked['text'], $pending, $userId);
    $stmt->execute();
    $newId = (int) $mysqli->insert_id;
    $stmt->close();
    Logger::activity('WhatsAppPublicWritten', 'Wrote public WhatsApp message #' . $newId . ' for organisation #' . $siteId, $userId);
    $finish('Sent for approval. Nobody can copy it until a person who may approve public messages has approved it.', 'success');
}

if (in_array($action, ['approve', 'reject', 'withdraw'], true) === false) {
    $finish('That was not something this page can do.', 'danger');
}

$postId = (int) ($_POST['postID'] ?? 0);
if ($postId <= 0) {
    $finish('That message could not be found.', 'danger');
}
if ($action !== 'withdraw' && $mayApprove === false) {
    // Writing needs administrator or approver; deciding needs the permission itself.
    http_response_code(403);
    exit('Forbidden');
}

$mysqli->begin_transaction();
try {
    $stmt = $mysqli->prepare(
        'SELECT `status`, `requestedByID` FROM `tblWhatsAppPublicPost` WHERE `postID` = ? AND `siteID` = ? FOR UPDATE'
    );
    $stmt->bind_param('ii', $postId, $siteId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row === null) {
        $mysqli->rollback();
        $finish('That message could not be found.', 'danger');
    }
    $facts = ['status' => (string) $row['status'], 'requestedByID' => $row['requestedByID'] === null ? null : (int) $row['requestedByID']];

    if ($action === 'withdraw') {
        // Only the writer, and only while it is waiting.
        if ($facts['requestedByID'] !== $userId) {
            $mysqli->rollback();
            $finish('Only the person who wrote a message can withdraw it.', 'danger');
        }
        $why = $facts['status'] === WhatsAppPublic::PENDING ? '' : 'That message has already been decided, so it cannot be withdrawn.';
        $new = WhatsAppPublic::WITHDRAWN;
    } else {
        $why = WhatsAppPublic::whyNotAllowedToDecide($facts, $userId, WhatsAppPublic::selfApproveAllowed($SETTINGS));
        $new = $action === 'approve' ? WhatsAppPublic::APPROVED : WhatsAppPublic::REJECTED;
    }
    if ($why !== '') {
        $mysqli->rollback();
        $finish($why, 'danger');
    }
    $stmt = $mysqli->prepare(
        'UPDATE `tblWhatsAppPublicPost` SET `status` = ?, `decidedByID` = ?, `decidedAt` = UTC_TIMESTAMP() '
        . 'WHERE `postID` = ? AND `siteID` = ? AND `status` = ?'
    );
    $pending = WhatsAppPublic::PENDING;
    $stmt->bind_param('siiis', $new, $userId, $postId, $siteId, $pending);
    $stmt->execute();
    $changed = $stmt->affected_rows;
    $stmt->close();
    if ($changed !== 1) {
        $mysqli->rollback();
        $finish('That message has already been decided, so it cannot be decided again.', 'danger');
    }
    $mysqli->commit();
} catch (\Throwable) {
    $mysqli->rollback();
    $finish('That could not be saved. Try again in a moment.', 'danger');
}

Logger::activity('WhatsAppPublic' . ucfirst($action), 'Public WhatsApp message #' . $postId . ' ' . $action . ' for organisation #' . $siteId, $userId);
$finish($action === 'approve' ? 'Approved. It is now shown ready to copy.' : ($action === 'reject' ? 'Turned down.' : 'Withdrawn.'), 'success');
