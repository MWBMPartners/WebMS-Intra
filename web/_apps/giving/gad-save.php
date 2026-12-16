<?php
// Path: public_html/giving/gad-save.php
/**
 * Giving — Gift Aid declaration accept / withdraw handler.
 *
 * @package   Portal\Giving
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/266
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Giving;
use Portal\Core\Logger;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$db     = App::db();
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$action = (string) ($_POST['action'] ?? '');

if ($action === 'accept') {
    // Gift Aid is a UK scheme: the page offers the form only where the
    // organisation is in the UK, and the handler is the boundary.
    if (Giving::giftAidOffered($siteId) === false) {
        $_SESSION['flash_msg']  = 'Gift Aid is a UK scheme, and this organisation is not recorded as being in the United Kingdom, so no declaration was recorded.';
        $_SESSION['flash_type'] = 'warning';
        header('Location: ' . Site::url('giving/gift-aid'));
        exit();
    }
    $address  = is_string($_POST['address'] ?? null) ? trim($_POST['address']) : '';
    $postcode = is_string($_POST['postcode'] ?? null) ? trim($_POST['postcode']) : '';
    $replace  = ($_POST['replace'] ?? '') === '1';
    if ($address === '' || $postcode === '') {
        $_SESSION['flash_msg']  = 'Address and postcode are required for Gift Aid.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('giving/gift-aid'));
        exit();
    }
    // The declaration's own words cover gifts "made today, in the past four
    // years, and in the future", so that is the date it is stored as
    // covering from. Declarations made before this keep the date they have.
    $today = date('Y-m-d');
    $from  = (new \DateTimeImmutable($today))->modify('-4 years')->format('Y-m-d');
    $ip    = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $done  = false;
    $db->begin_transaction();
    try {
        // One active declaration per donor: the donor's own account row is
        // the lock, because the row being guarded against may not exist yet.
        $lock = $db->prepare('SELECT `userID` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE');
        $lock->bind_param('i', $userId);
        $lock->execute();
        $lock->get_result()->free();
        $lock->close();

        $has = $db->prepare("SELECT COUNT(*) AS n FROM `tblGiftAidDeclaration` WHERE `siteID` = ? AND `donorID` = ? AND `status` = 'active'");
        $has->bind_param('ii', $siteId, $userId);
        $has->execute();
        $active = (int) ($has->get_result()->fetch_assoc()['n'] ?? 0);
        $has->close();

        if ($active > 0 && $replace === false) {
            $db->rollback();
            $_SESSION['flash_msg']  = 'You already have a Gift Aid declaration in force, so nothing was added. To give a new address, use "My address has changed".';
            $_SESSION['flash_type'] = 'warning';
        } else {
            if ($active > 0) {
                // The old one is ended, not withdrawn: the gifts it covered stay covered.
                $end = $db->prepare("UPDATE `tblGiftAidDeclaration` SET `status` = 'lapsed', `validTo` = ? WHERE `siteID` = ? AND `donorID` = ? AND `status` = 'active'");
                $end->bind_param('sii', $today, $siteId, $userId);
                $end->execute();
                $end->close();
            }
            $stmt = $db->prepare(
                'INSERT INTO tblGiftAidDeclaration (siteID, donorID, status, validFrom, address, postcode, acceptedAt, acceptedIP) '
                . 'VALUES (?, ?, "active", ?, ?, ?, NOW(), ?)'
            );
            $stmt->bind_param('iissss', $siteId, $userId, $from, $address, $postcode, $ip);
            $stmt->execute();
            $stmt->close();
            $db->commit();
            $done = true;
        }
    } catch (\Throwable $ex) {
        $db->rollback();
        Logger::exception($ex);
        $_SESSION['flash_msg']  = 'Your declaration could not be recorded. Please try again.';
        $_SESSION['flash_type'] = 'danger';
    }
    if ($done === true) {
        Logger::activity('GiftAidAccepted', 'Gift Aid declaration accepted', $userId);
        $_SESSION['flash_msg']  = 'Thank you — your Gift Aid declaration has been recorded.';
        $_SESSION['flash_type'] = 'success';
    }
} elseif ($action === 'cancel') {
    // A member stops their OWN declaration. It ends today and keeps covering
    // the gifts made while it stood.
    $id    = is_scalar($_POST['declarationID'] ?? null) ? (int) $_POST['declarationID'] : 0;
    $today = date('Y-m-d');
    $stmt = $db->prepare("UPDATE tblGiftAidDeclaration SET status = 'lapsed', validTo = ? WHERE declarationID = ? AND siteID = ? AND donorID = ? AND status = 'active'");
    $stmt->bind_param('siii', $today, $id, $siteId, $userId);
    $stmt->execute();
    $ended = $stmt->affected_rows === 1;
    $stmt->close();
    if ($ended === true) {
        Logger::activity('GiftAidStopped', 'Stopped own declaration #' . $id, $userId);
        $_SESSION['flash_msg']  = 'Your Gift Aid declaration ends today. Gifts you made while it was in force can still be claimed.';
        $_SESSION['flash_type'] = 'success';
    } else {
        $_SESSION['flash_msg']  = 'That declaration was not found, or has already ended.';
        $_SESSION['flash_type'] = 'warning';
    }
} elseif (($action === 'withdraw' || $action === 'end') && Giving::canManage() === true) {
    // Two different things a treasurer may mean, and they differ by money:
    // `end` = the donor has stopped it (past gifts stay covered);
    // `withdraw` = it was never valid (nothing is claimed under it).
    $id     = (int) ($_POST['declarationID'] ?? 0);
    $today  = date('Y-m-d');
    $status = $action === 'end' ? 'lapsed' : 'withdrawn';
    // A declaration already ended still covers its past gifts, so one found
    // to be invalid afterwards must still be withdrawable. `validTo` is set
    // first (MySQL assigns left to right) and keeps the day it really ended.
    $from = $action === 'end' ? "`status` = 'active'" : "`status` IN ('active', 'lapsed')";
    $stmt = $db->prepare("UPDATE `tblGiftAidDeclaration` SET `validTo` = IF(`status` = 'active', ?, `validTo`), `status` = ? WHERE `declarationID` = ? AND `siteID` = ? AND " . $from);
    $ended = false;
    if ($stmt !== false) {
        $stmt->bind_param('ssii', $today, $status, $id, $siteId);
        $stmt->execute();
        $ended = $stmt->affected_rows === 1;
        $stmt->close();
    }
    if ($ended === true) {
        Logger::activity($action === 'end' ? 'GiftAidStopped' : 'GiftAidWithdrawn', ($action === 'end' ? 'Ended declaration #' : 'Withdrew declaration #') . $id, $userId);
        $_SESSION['flash_msg']  = $action === 'end'
            ? 'Declaration ended today. Gifts made while it was in force can still be claimed.'
            : 'Declaration withdrawn as never valid. No gift will be claimed under it.';
        $_SESSION['flash_type'] = 'success';
    } else {
        $_SESSION['flash_msg']  = 'That declaration was not found, or has already ended.';
        $_SESSION['flash_type'] = 'warning';
    }
}

header('Location: ' . Site::url('giving/gift-aid'));
exit();
