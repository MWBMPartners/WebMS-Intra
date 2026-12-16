<?php
// Path: public_html/visitors/save.php
/**
 * Visitor Tracking — POST handler for new visitor + status updates.
 *
 * @package   Portal\Visitors
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/258
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Capabilities;
use Portal\Core\Logger;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

// 🛡️ Role gate (#1151, D-017). A first-time visitor's name, e-mail address and
//    telephone number are personal details, so being signed in is not enough:
//    an administrator, or whoever this organisation has pointed "Follow up
//    first-time visitors" at. It ships pointing at `visitor_coordinator`, the
//    role the app already names for this work. Every page and handler here
//    asks the same question.
if (App::isAdmin() === false && App::can(Capabilities::VISITORS_FOLLOW_UP) === false) {
    http_response_code(403);
    exit('This area is restricted to the visitor follow-up team.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$db     = App::db();
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

// 👥 A visitor can be assigned only to somebody who holds "Follow up
//    first-time visitors" in THIS organisation. The list on the page is a
//    courtesy; this is the rule, because any account number can be posted.
$mayBeAssigned = static function (int $who) use ($db, $siteId): bool {
    return in_array($who, array_column(Capabilities::holders($db, $siteId, Capabilities::VISITORS_FOLLOW_UP), 'userID'), true);
};
$notThem = 'A visitor can only be assigned to somebody on the visitor follow-up team. Nothing was saved.';

try {
    if (isset($_POST['updateStatus']) === true) {
        // Status / assignee update from the profile page.
        $id     = (int) ($_POST['visitorID'] ?? 0);
        $status = (string) ($_POST['status'] ?? 'new');
        $assignedToID = (int) ($_POST['assignedToID'] ?? 0);
        if (in_array($status, ['new','in-touch','converted','lost'], true) === false) {
            $status = 'new';
        }
        $assignee = $assignedToID > 0 ? $assignedToID : null;
        $cur = $db->prepare('SELECT `status`, `assignedToID` FROM `tblVisitor` WHERE `visitorID` = ? AND `siteID` = ?');
        $cur->bind_param('ii', $id, $siteId);
        $cur->execute();
        $was = $cur->get_result()->fetch_assoc();
        $cur->close();
        if ($was === null) {
            header('Location: ' . Site::url('visitors'));
            exit();
        }
        // Leaving the person who already has them is not a new choice.
        $current = $was['assignedToID'] === null ? null : (int) $was['assignedToID'];
        if ($assignee !== null && $assignee !== $current && $mayBeAssigned($assignee) === false) {
            $_SESSION['visitor_flash'] = $notThem;
            header('Location: ' . Site::url('visitors/profile') . '?id=' . $id);
            exit();
        }
        $stmt = $db->prepare('UPDATE `tblVisitor` SET `status` = ?, `assignedToID` = ? WHERE `visitorID` = ? AND `siteID` = ?');
        $stmt->bind_param('siii', $status, $assignee, $id, $siteId);
        $stmt->execute();
        $changed = $stmt->affected_rows > 0;
        $stmt->close();
        if ($changed === true) {
            // Numbers and fixed words only: nothing the visitor told us.
            Logger::activity('VisitorUpdated', 'Visitor #' . $id . ' updated (status: ' . $status . ')', $userId);
        }
        header('Location: ' . Site::url('visitors/profile') . '?id=' . $id);
        exit();
    }

    // Create new visitor
    $name   = trim((string) ($_POST['fullName'] ?? ''));
    $email  = trim((string) ($_POST['email'] ?? '')) ?: null;
    $phone  = trim((string) ($_POST['phone'] ?? '')) ?: null;
    $source = (string) ($_POST['source'] ?? 'in-person');
    $assignedToID = (int) ($_POST['assignedToID'] ?? 0);
    $notes  = trim((string) ($_POST['notes'] ?? '')) ?: null;
    if ($name === '') {
        header('Location: ' . Site::url('visitors/new'));
        exit();
    }
    if (in_array($source, ['in-person','public-form','referral','website','other'], true) === false) {
        $source = 'other';
    }
    $assignee = $assignedToID > 0 ? $assignedToID : null;
    if ($assignee !== null && $mayBeAssigned($assignee) === false) {
        $_SESSION['visitor_flash'] = $notThem;
        header('Location: ' . Site::url('visitors/new'));
        exit();
    }
    $stmt = $db->prepare(
        'INSERT INTO `tblVisitor` (`siteID`, `fullName`, `email`, `phone`, `source`, `assignedToID`, `notes`, `createdByID`) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->bind_param('issssisi', $siteId, $name, $email, $phone, $source, $assignee, $notes, $userId);
    $stmt->execute();
    $newId = (int) $stmt->insert_id;
    $stmt->close();
    Logger::activity('VisitorAdded', 'Visitor #' . $newId . ' added', $userId);
} catch (\Throwable $e) {
    Logger::errorPlatform('Visitors', 'Warning', 'SAVE', Logger::withoutAddresses($e->getMessage()), '');
}

header('Location: ' . Site::url('visitors'));
exit();
