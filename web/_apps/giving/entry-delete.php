<?php
// Path: public_html/giving/entry-delete.php
/**
 * Giving — delete an entry (treasurer only).
 *
 * @package   Portal\Giving
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/266
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Giving;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (Giving::canManage() === false) {
    Router::renderError(403);
    return;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$db     = App::db();
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$id     = (int) ($_POST['entryID'] ?? 0);

if ($id > 0) {
    // A deleted gift may already be on a statement or in a claim, so what it
    // was is kept in the change history (numbers, codes and dates only: see
    // Giving::entryForAudit()).
    $row = null;
    $db->begin_transaction();
    try {
        $stmt = $db->prepare('SELECT * FROM `tblGivingEntry` WHERE `entryID` = ? AND `siteID` = ? FOR UPDATE');
        $stmt->bind_param('ii', $id, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row !== null) {
            $stmt = $db->prepare('DELETE FROM `tblGivingEntry` WHERE `entryID` = ? AND `siteID` = ?');
            $stmt->bind_param('ii', $id, $siteId);
            $stmt->execute();
            $stmt->close();
        }
        $db->commit();
    } catch (\Throwable $ex) {
        $db->rollback();
        Logger::exception($ex);
        $_SESSION['flash_msg']  = 'The entry could not be deleted. Please try again.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('giving/manage'));
        exit();
    }
    if ($row === null) {
        $_SESSION['flash_msg']  = 'That gift was not found. Nothing was deleted.';
        $_SESSION['flash_type'] = 'warning';
    } else {
        $amountWords = Giving::formatAmount((int) $row['amountPence'], (string) $row['currency']);
        $dayWords    = (string) $row['donatedAt'];
        Logger::audit('tblGivingEntry', $id, 'delete', Giving::entryForAudit($row), null);
        Logger::activity('GivingEntryDeleted', 'Deleted entry #' . $id . ': ' . $amountWords . ' given on ' . $dayWords, $userId);
        $_SESSION['flash_msg']  = 'Entry deleted.';
        $_SESSION['flash_type'] = 'success';
    }
}

header('Location: ' . Site::url('giving/manage'));
exit();
