<?php
// Path: _apps/documents/link/confirm.php
/**
 * -----------------------------------------------------------------------------
 * Documents — check who can open the file, then add the link 🔗
 * -----------------------------------------------------------------------------
 * GET shows what was found out about the chosen file (read from the company by
 * select.php, kept in the session) and, unless anybody with the link can open
 * it, a warning that the file may not open for the members who will see it. The
 * person must tick a box to say they have read the warning before the link is
 * added. POST adds the library entry and the link row together or not at all.
 *
 * It changes NOTHING at the company. The warning says who can fix the sharing.
 * The title, description and category are the only things the person types; the
 * address, name, size and the sharing answer come from the session, which only
 * select.php writes.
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
use Portal\Core\Logger;
use Portal\Core\Site;

require __DIR__ . DIRECTORY_SEPARATOR . '_gate.php';

$h      = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$db     = App::db();
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$here   = Site::url('documents/link/confirm');

// 📌 What select.php stored. Only for THIS person in THIS organisation, and not older than half an hour.
$pending = $_SESSION['file_link_pending'] ?? null;
if (is_array($pending) === false
    || (int) ($pending['userID'] ?? 0) !== $userId
    || (int) ($pending['siteID'] ?? 0) !== $siteId
    || time() - (int) ($pending['at'] ?? 0) > 1800
    || in_array((string) ($pending['provider'] ?? ''), LinkedFiles::PROVIDERS, true) === false
    || is_array($pending['file'] ?? null) === false) {
    unset($_SESSION['file_link_pending']);
    $_SESSION['flash_msg']  = 'There is no file waiting to be added. Please choose one again.';
    $_SESSION['flash_type'] = 'warning';
    header('Location: ' . Site::url('documents/link'));
    exit();
}
$provider = (string) $pending['provider'];
$file     = $pending['file'];
$verdict  = in_array((string) $file['verdict'], LinkedFiles::VERDICTS, true) === true ? (string) $file['verdict'] : LinkedFiles::UNKNOWN;
$warning  = LinkedFiles::warningFor($verdict);
$url      = LinkedFiles::acceptableLink($provider, (string) $file['url']);

$categories = [];
$cs = $db->prepare('SELECT `categoryID`, `categoryName` FROM `tblDocCategories` WHERE `siteID` = ? ORDER BY `sortOrder`, `categoryName`');
if ($cs !== false) {
    $cs->bind_param('i', $siteId);
    $cs->execute();
    $categories = $cs->get_result()->fetch_all(MYSQLI_ASSOC);
    $cs->close();
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $error = 'Invalid or expired form token. Please try again.';
    } elseif ($url === null) {
        $error = 'The file\'s web address is not one this portal will link to.';
    } elseif ($warning !== '' && isset($_POST['understood']) === false) {
        $error = 'Please tick the box to say you have read the warning.';
    } else {
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '') {
            $title = pathinfo((string) $file['name'], PATHINFO_FILENAME);
        }
        $title       = mb_substr($title, 0, 255);
        $description = trim((string) ($_POST['description'] ?? ''));
        $categoryId  = (string) ($_POST['categoryID'] ?? '') !== '' ? (int) $_POST['categoryID'] : null;
        if ($categoryId !== null) {
            $ok = false;
            foreach ($categories as $c) {
                $ok = $ok || (int) $c['categoryID'] === $categoryId;
            }
            $categoryId = $ok === true ? $categoryId : null; // another organisation's folder is not ours to file under
        }

        // 💾 The library entry and its link are added together or not at all.
        $db->begin_transaction();
        try {
            $name = (string) $file['name'];
            $mime = (string) $file['mime'];
            $size = (int) $file['size'];
            $empty = ''; // there is no stored file: filePath stays empty by design
            $ins = $db->prepare(
                'INSERT INTO `tblDocuments` (`siteID`, `categoryID`, `title`, `description`, `fileName`, `filePath`, `fileSize`, `mimeType`, `uploadedByID`) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            if ($ins === false) {
                throw new RuntimeException('prepare');
            }
            $ins->bind_param('iissssisi', $siteId, $categoryId, $title, $description, $name, $empty, $size, $mime, $userId);
            $ins->execute();
            $documentId = (int) $db->insert_id;
            $ins->close();

            $itemId = (string) $pending['itemID'];
            $checked = (string) $pending['checkedAt'];
            $link = $db->prepare(
                'INSERT INTO `tblDocumentLinks` (`documentID`, `siteID`, `provider`, `webUrl`, `providerItemID`, `sharingVerdict`, `sharingCheckedAtUtc`) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            if ($link === false) {
                throw new RuntimeException('prepare');
            }
            $link->bind_param('iisssss', $documentId, $siteId, $provider, $url, $itemId, $verdict, $checked);
            $link->execute();
            $link->close();
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            $documentId = 0;
            $error = 'The link could not be added. Please try again.';
        }
        if ($error === '') {
            unset($_SESSION['file_link_pending']);
            Logger::activity('DocumentLinked', 'Linked a ' . $provider . ' file in Documents: ' . $title . ' (sharing: ' . $verdict . ')', $userId);
            $_SESSION['flash_msg']  = 'Linked. The file itself was not copied.';
            $_SESSION['flash_type'] = 'success';
            header('Location: ' . Site::url('documents'));
            exit();
        }
    }
}

$pageTitle   = 'Add the link';
$pageSection = 'documents';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Documents' => Site::url('documents'), 'Link a file' => Site::url('documents/link'), 'Add' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-link me-2"></i>Add the link</h1>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?php echo $h($error); ?></div>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-body">
        <p class="mb-1"><strong><?php echo $h((string) $file['name']); ?></strong></p>
        <p class="small text-muted mb-0"><?php echo $h(LinkedFiles::providerName($provider)); ?></p>
    </div>
</div>

<?php if ($warning === ''): ?>
    <div class="alert alert-success">
        Anybody who has this file's link can open it, so members will be able to. Linking it does not change that.
    </div>
<?php else: ?>
    <div class="alert alert-warning" role="alert">
        <i class="fa-solid fa-triangle-exclamation me-1"></i><strong>Members may not be able to open this file.</strong>
        <?php echo $h($warning); ?>
        <br>If you want members to open it, ask the file's owner to share it with them, then add it here (or add it now and check
        again later).
    </div>
<?php endif; ?>

<form method="post" action="<?php echo $h($here); ?>">
    <input type="hidden" name="csrf_token" value="<?php echo $h(Auth::csrfToken()); ?>">
    <div class="mb-3">
        <label class="form-label" for="title">Title</label>
        <input type="text" class="form-control" id="title" name="title" maxlength="255"
               value="<?php echo $h((string) ($_POST['title'] ?? pathinfo((string) $file['name'], PATHINFO_FILENAME))); ?>">
    </div>
    <div class="mb-3">
        <label class="form-label" for="description">Description</label>
        <textarea class="form-control" id="description" name="description" rows="3"><?php echo $h((string) ($_POST['description'] ?? '')); ?></textarea>
    </div>
    <div class="mb-3">
        <label class="form-label" for="categoryID">Category</label>
        <select class="form-select" id="categoryID" name="categoryID">
            <option value="">Uncategorised</option>
            <?php foreach ($categories as $c): ?>
                <option value="<?php echo (int) $c['categoryID']; ?>"><?php echo $h((string) $c['categoryName']); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php if ($warning !== ''): ?>
        <div class="form-check mb-3">
            <input type="checkbox" class="form-check-input" id="understood" name="understood" value="1" required>
            <label class="form-check-label" for="understood">I have read the warning above and want to add the link anyway.</label>
        </div>
    <?php endif; ?>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-link me-1"></i>Add the link</button>
    <a class="btn btn-outline-secondary" href="<?php echo $h(Site::url('documents/link')); ?>">Cancel</a>
</form>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
