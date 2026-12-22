<?php
// Path: public_html/documents/upload.php
/**
 * -----------------------------------------------------------------------------
 * Documents — Upload Handler
 * -----------------------------------------------------------------------------
 * Displays upload form (GET) and handles file upload (POST). Admin only.
 *
 * @package   Portal\Documents
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.8.2
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/90
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\DocumentLinks;
use Portal\Core\Logger;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

// 🛡️ Admin only
if (App::isAdmin() !== true) {
    $_SESSION['flash_msg']  = 'You do not have permission to upload documents.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('documents'));
    exit();
}

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$maxSize = (int) (App::settings('documents.maxFileSize') ?? 10485760);

// 📋 Handle POST upload
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('documents/upload'));
        exit();
    }

    $title       = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $categoryId  = ($_POST['categoryID'] ?? '') !== '' ? (int) $_POST['categoryID'] : null;
    // 📅 Optional per-event linkage (#351). Accept eventID from POST OR
    //     pre-fill via ?eventID=N query string (deep-link from event page).
    $eventId     = ($_POST['eventID'] ?? '') !== '' ? (int) $_POST['eventID'] : null;

    // 👁️ EventVisibility (#514 D5, fix round 1: checker finding 4). The prefill lookup below
    // (`$prefillEventId`) already refuses an imported event, so the FORM never offers one — but
    // that alone does not stop a forged POST naming an event number directly, and this page had
    // no check of its own at all. Reproduced before this fix: a forged upload linked to an
    // imported event (even a HIDDEN one) succeeded, another organisation's event number was
    // accepted too, and a made-up number crashed with HTTP 500 (the foreign key on tblDocuments
    // refused the INSERT) instead of quietly doing nothing — so an imported event and a missing
    // one did NOT behave alike, which is exactly the #503 shape D5 exists to close. This re-checks
    // the posted number the same way `attendance/record/save.php` already does, and silently
    // drops it to NULL when it fails — a document with no linked event is always a valid save.
    if ($eventId !== null) {
        $eventCheck = $mysqli->prepare(
            'SELECT eventID FROM tblEvents WHERE eventID = ? AND siteID = ? AND isDeleted = 0 AND externalFeedID IS NULL LIMIT 1'
        );
        if ($eventCheck !== false) {
            $eventCheck->bind_param('ii', $eventId, $siteId);
            $eventCheck->execute();
            $validEvent = $eventCheck->get_result()->fetch_assoc();
            $eventCheck->close();
            if ($validEvent === null) {
                $eventId = null;
            }
        } else {
            $eventId = null;
        }
    }

    // 🔗 A LINK to a file kept in SharePoint, OneDrive or Google Drive instead of an upload.
    //    Nothing is fetched and nothing is copied: DocumentLinks::check() judges the typed text only,
    //    and the row stores the tidied address. fileName / filePath stay '' (NOT NULL columns, no file
    //    on disk) and fileSize 0. Visibility is the ordinary tblDocuments rule: the same row, the same queries.
    if (($_POST['mode'] ?? 'file') === 'link') {
        $judged = DocumentLinks::check((string) ($_POST['linkUrl'] ?? ''));
        if ($judged['ok'] !== true) {
            $_SESSION['flash_msg']  = $judged['why'];
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('documents/upload'));
            exit();
        }
        if ($title === '') {
            $title = DocumentLinks::defaultTitle($judged['service']);
        }
        $title = mb_substr($title, 0, 255);
        $stmt = $mysqli->prepare(
            'INSERT INTO tblDocuments (siteID, categoryID, eventID, kind, linkUrl, linkService, title, description, fileName, filePath, fileSize, mimeType, uploadedByID) '
            . "VALUES (?, ?, ?, 'link', ?, ?, ?, ?, '', '', 0, NULL, ?)"
        );
        if ($stmt === false) {
            $_SESSION['flash_msg']  = 'The link could not be saved.';
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('documents/upload'));
            exit();
        }
        $linkUrl = $judged['url'];
        $linkSvc = $judged['service'];
        $stmt->bind_param('iiissssi', $siteId, $categoryId, $eventId, $linkUrl, $linkSvc, $title, $description, $userId);
        $saved = $stmt->execute();
        $stmt->close();
        if ($saved !== true) {
            $_SESSION['flash_msg']  = 'The link could not be saved.';
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('documents/upload'));
            exit();
        }
        // Numbers and the service name only: the address and title are never logged.
        Logger::activity('DocumentLinked', 'Added a ' . DocumentLinks::serviceName($linkSvc) . ' link to the library', $userId);
        $_SESSION['flash_msg']  = 'Link added to the library.';
        $_SESSION['flash_type'] = 'success';
        header('Location: ' . Site::url('documents'));
        exit();
    }

    // 🔍 Validate file
    if (isset($_FILES['document']) === false || $_FILES['document']['error'] !== UPLOAD_ERR_OK) {
        $errorMessages = [
            UPLOAD_ERR_INI_SIZE   => 'File exceeds server upload limit.',
            UPLOAD_ERR_FORM_SIZE  => 'File exceeds form upload limit.',
            UPLOAD_ERR_PARTIAL    => 'File was only partially uploaded.',
            UPLOAD_ERR_NO_FILE    => 'No file was selected.',
        ];
        $errCode = $_FILES['document']['error'] ?? UPLOAD_ERR_NO_FILE;
        $_SESSION['flash_msg']  = $errorMessages[$errCode] ?? 'File upload failed.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('documents/upload'));
        exit();
    }

    $file = $_FILES['document'];

    if ((int) $file['size'] > $maxSize) {
        $_SESSION['flash_msg']  = 'File exceeds maximum size of ' . round($maxSize / 1048576, 1) . ' MB.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('documents/upload'));
        exit();
    }

    if ($title === '') {
        $title = pathinfo($file['name'], PATHINFO_FILENAME);
    }

    // 📁 Ensure upload directory exists
    $uploadDir = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'documents';
    if (is_dir($uploadDir) === false) {
        mkdir($uploadDir, 0755, true);
    }

    // 📋 Generate safe filename
    $ext      = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $safeName = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . ($ext !== '' ? '.' . $ext : '');
    $destPath = $uploadDir . DIRECTORY_SEPARATOR . $safeName;

    if (move_uploaded_file($file['tmp_name'], $destPath) === false) {
        $_SESSION['flash_msg']  = 'Failed to save uploaded file.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('documents/upload'));
        exit();
    }

    // 📋 Insert record (with optional eventID linkage, #351).
    $stmt = $mysqli->prepare(
        'INSERT INTO tblDocuments (siteID, categoryID, eventID, title, description, fileName, filePath, fileSize, mimeType, uploadedByID) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    if ($stmt !== false) {
        $origName = $file['name'];
        $fileSize = (int) $file['size'];
        $mimeType = $file['type'];
        $stmt->bind_param(
            'iiissssisi',
            $siteId, $categoryId, $eventId, $title, $description, $origName, $safeName, $fileSize, $mimeType, $userId
        );
        $stmt->execute();
        $stmt->close();
    }

    Logger::activity('DocumentUploaded', 'Uploaded document: ' . $title, $userId);
    $_SESSION['flash_msg']  = 'Document uploaded successfully.';
    $_SESSION['flash_type'] = 'success';
    header('Location: ' . Site::url('documents'));
    exit();
}

// 📋 Fetch categories for dropdown
$categories = [];
$catStmt = $mysqli->prepare(
    'SELECT * FROM tblDocCategories WHERE siteID = ? ORDER BY sortOrder, categoryName'
);
if ($catStmt !== false) {
    $catStmt->bind_param('i', $siteId);
    $catStmt->execute();
    $catResult = $catStmt->get_result();
    while ($row = $catResult->fetch_assoc()) {
        $categories[] = $row;
    }
    $catStmt->close();
}

// 📅 Optional event-link pre-fill (#351). Deep-link from /calendar/event
//     can pass ?eventID=N so the upload is auto-scoped. We confirm the
//     event exists + is on the current site before exposing it.
$prefillEvent = null;
$prefillEventId = (int) ($_GET['eventID'] ?? 0);
if ($prefillEventId > 0) {
    // Imported events are read-only (#514 D5); this makes an imported event exactly as "not found" as a missing one.
    $eStmt = $mysqli->prepare('SELECT eventID, eventName FROM tblEvents WHERE eventID = ? AND siteID = ? AND isDeleted = 0 AND externalFeedID IS NULL LIMIT 1');
    if ($eStmt !== false) {
        $eStmt->bind_param('ii', $prefillEventId, $siteId);
        $eStmt->execute();
        $prefillEvent = $eStmt->get_result()->fetch_assoc() ?: null;
        $eStmt->close();
    }
}

// 📌 Page metadata
$pageTitle   = 'Upload Document';
$pageSection = 'documents';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Documents' => Site::url('documents'), 'Upload' => ''];

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- 📤 Upload Form -->
<h1 class="mb-4"><i class="fa-solid fa-upload me-2"></i>Add a Document</h1>

<div class="card">
    <div class="card-body">
        <form method="post" action="<?php echo htmlspecialchars(Site::url('documents/upload'), ENT_QUOTES, 'UTF-8'); ?>" enctype="multipart/form-data">
<p class="small text-muted mb-3"><span class="text-danger" aria-hidden="true">*</span> means the box must be filled in.</p>

            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">

            <!-- 🔗 Two ways to add a document: keep a copy here, or link to the original. -->
            <div class="mb-3" role="radiogroup" aria-label="How to add the document">
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="mode" id="modeFile" value="file" checked>
                    <label class="form-check-label" for="modeFile">Upload a file <small class="text-muted">(the portal keeps a copy)</small></label>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="mode" id="modeLink" value="link">
                    <label class="form-check-label" for="modeLink">Link to a file in SharePoint or Google Drive <small class="text-muted">(the file stays where it is)</small></label>
                </div>
            </div>

            <div class="mb-3" id="fileBox">
                <label for="document" class="form-label">File <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span></label>
                <input type="file" class="form-control" id="document" name="document" required
                       accept="application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-powerpoint,application/vnd.openxmlformats-officedocument.presentationml.presentation,image/*,text/plain,text/csv">
                <small class="text-muted">Maximum size: <?php echo round($maxSize / 1048576, 1); ?> MB · iOS users will see Photo Library + Files alongside the file picker.</small>
            </div>

            <div class="mb-3" id="linkBox" hidden>
                <label for="linkUrl" class="form-label">Share link <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span></label>
                <input type="url" class="form-control" id="linkUrl" name="linkUrl" maxlength="1000" disabled
                       placeholder="https://…">
                <div class="form-text">
                    Paste the share link of a file or folder in <strong>SharePoint</strong>, <strong>OneDrive</strong> or <strong>Google Drive</strong>.
                    <ul class="mb-1 mt-1">
                        <li><strong>SharePoint or OneDrive:</strong> open the file, choose <em>Share</em>, then <em>Copy link</em>.</li>
                        <li><strong>Google Drive:</strong> right-click the file, choose <em>Share</em>, then <em>Copy link</em>.</li>
                    </ul>
                    The portal only keeps the link. It does not copy the file and cannot change who is allowed to open it over there.
                    <strong>People also need access in SharePoint or Google Drive itself</strong>: showing the link in the portal does not give them that.
                    Choose a sharing setting that suits the people who should open it.
                    A pasted link is <strong>not checked</strong> either: the portal cannot tell who can open it.
                    To have the portal check this and warn you when the file is not shared widely enough, use
                    <a href="<?php echo htmlspecialchars(Site::url('documents/link'), ENT_QUOTES, 'UTF-8'); ?>">Link a file from your own account</a> instead.
                </div>
            </div>

            <div class="mb-3">
                <label for="title" class="form-label">Title</label>
                <input type="text" class="form-control" id="title" name="title" maxlength="255"
                       placeholder="Leave blank to use the file name (or the service name for a link)">
            </div>

            <div class="mb-3">
                <label for="description" class="form-label">Description</label>
                <textarea class="form-control" id="description" name="description" rows="3"></textarea>
            </div>

            <div class="mb-3">
                <label for="categoryID" class="form-label">Category</label>
                <select class="form-select" id="categoryID" name="categoryID">
                    <option value="">Uncategorised</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo (int) $cat['categoryID']; ?>">
                            <?php echo htmlspecialchars($cat['categoryName'], ENT_QUOTES, 'UTF-8'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <?php // 📅 Per-event linkage (#351) — pre-filled from ?eventID=N deep-link. ?>
            <?php if ($prefillEvent !== null): ?>
                <div class="mb-3">
                    <label for="eventID" class="form-label">Linked event</label>
                    <input type="text" class="form-control" id="eventIDDisplay" value="<?php echo htmlspecialchars((string) $prefillEvent['eventName'], ENT_QUOTES, 'UTF-8'); ?>" disabled>
                    <input type="hidden" name="eventID" value="<?php echo (int) $prefillEvent['eventID']; ?>">
                    <small class="text-muted">This document will appear on the event's public page.</small>
                </div>
            <?php endif; ?>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-upload me-1"></i>Save
                </button>
                <a href="<?php echo htmlspecialchars(Site::url('documents'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<script nonce="<?php echo htmlspecialchars(App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
// 🔀 Show the file picker or the link box, and only require the one that is showing.
document.addEventListener('DOMContentLoaded', function () {
    var modeLink = document.getElementById('modeLink');
    var modeFile = document.getElementById('modeFile');
    var fileBox = document.getElementById('fileBox');
    var linkBox = document.getElementById('linkBox');
    var fileIn = document.getElementById('document');
    var linkIn = document.getElementById('linkUrl');
    if (!modeLink || !modeFile || !fileBox || !linkBox || !fileIn || !linkIn) {
        return;
    }
    function apply() {
        var isLink = modeLink.checked;
        fileBox.hidden = isLink;
        linkBox.hidden = !isLink;
        fileIn.disabled = isLink;
        fileIn.required = !isLink;
        linkIn.disabled = !isLink;
        linkIn.required = isLink;
    }
    modeLink.addEventListener('change', apply);
    modeFile.addEventListener('change', apply);
    apply();
});
</script>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
