<?php
// Path: public_html/announcements/delete.php
/**
 * -----------------------------------------------------------------------------
 * Announcements — Delete Handler (Soft Delete)
 * -----------------------------------------------------------------------------
 * Marks an announcement as deleted (POST only, admin only).
 *
 * Also cancels any running approval instance for this announcement (#443) —
 * a deleted announcement must never linger in anyone's /approvals inbox.
 * Safe no-op when workflows aren't in use for this site.
 *
 * @package   Portal\Announcements
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.9.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/89
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/443
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\AnnouncementMail;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\Site;
use Portal\Core\Workflow;

// 🛡️ POST only
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('announcements/manage'));
    exit();
}

Auth::requireLogin();

if (App::isAdmin() !== true) {
    $_SESSION['flash_msg']  = 'You do not have permission to manage announcements.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('announcements'));
    exit();
}

if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('announcements/manage'));
    exit();
}

$announcementId = (int) ($_POST['announcementID'] ?? 0);
$siteId         = Site::id();
$userId         = (int) ($_SESSION['user_id'] ?? 0);

if ($announcementId <= 0) {
    $_SESSION['flash_msg']  = 'Invalid announcement.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('announcements/manage'));
    exit();
}

// 📋 Soft delete
$stmt = $mysqli->prepare(
    'UPDATE tblAnnouncements SET isDeleted = 1, updatedByID = ? WHERE announcementID = ? AND siteID = ?'
);
$deleted = false;
if ($stmt !== false) {
    $stmt->bind_param('iii', $userId, $announcementId, $siteId);
    $stmt->execute();
    $deleted = $stmt->affected_rows > 0;
    $stmt->close();
}

// ✋ #1224 — its e-mails still waiting must not go.
$stopped = $deleted === true ? AnnouncementMail::stopWithdrawn($mysqli, $announcementId) : 0;

// 🧹 #443 — a deleted announcement never lingers in anyone's inbox.
Workflow::cancelForSubject('tblAnnouncements', $announcementId, 'Announcement deleted', $userId);

Logger::activity('AnnouncementDeleted', 'Deleted announcement ID: ' . $announcementId, $userId);

$_SESSION['flash_msg']  = 'Announcement deleted.' . AnnouncementMail::stoppedWords($stopped);
$_SESSION['flash_type'] = 'info';
header('Location: ' . Site::url('announcements/manage'));
exit();
