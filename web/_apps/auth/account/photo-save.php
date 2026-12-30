<?php
// Path: apps/auth/account/photo-save.php
/**
 * -----------------------------------------------------------------------------
 * Add, change or remove a profile photo (#798)
 * -----------------------------------------------------------------------------
 * POST account/photo/save.
 *   action=upload      file field `photo`, and `seeWho` (private | members)
 *   action=visibility  `seeWho` alone
 *   action=remove      your own; with `userID`, an administrator removes
 *                      somebody else's (they can never add or change one)
 * Every rule about the picture itself is in `Portal\Core\ProfilePhoto`.
 *
 * @package    Portal\Auth
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\AccountGuard;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\ExpenseRules;
use Portal\Core\Logger;
use Portal\Core\ProfilePhoto;
use Portal\Core\Router;
use Portal\Core\Site;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('account'), true, 302);
    exit();
}

Auth::requireLogin();

/** Say it on the page we go to (header.php prints the flash) and stop. */
$leave = static function (string $message, string $type, string $to = ''): never {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . ($to !== '' ? $to : Site::url('account')), true, 302);
    exit();
};

// Bigger than the server takes: PHP has emptied the whole form, form token
// included, so this is asked first or the member would be told their page had
// expired.
if (ExpenseRules::postWasTooLarge(
    (string) $_SERVER['REQUEST_METHOD'],
    count($_POST),
    count($_FILES),
    $_SERVER['CONTENT_LENGTH'] ?? null,
    (string) ini_get('post_max_size')
) === true) {
    $leave('That photo is larger than ' . ProfilePhoto::limitWords() . ', which is the largest this portal can take. Nothing was changed. Choose a smaller copy.', 'danger');
}

if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    $leave('This page had expired, so nothing was changed. Please try again.', 'danger');
}

$db     = App::db();
$userId = (int) $_SESSION['user_id'];
$action = is_string($_POST['action'] ?? null) === true ? $_POST['action'] : '';
$choice = array_key_exists('seeWho', $_POST) === true && is_string($_POST['seeWho']) === true ? $_POST['seeWho'] : null;

if ($action === 'remove') {
    $target = array_key_exists('userID', $_POST) === true && is_scalar($_POST['userID']) === true
        ? (int) $_POST['userID'] : $userId;
    if ($target !== $userId) {
        $back = Router::url('directory/profile') . '?id=' . $target;
        if (App::isAdmin() === false) {
            Router::renderError(403);
            exit();
        }
        // The account is every organisation's, so this is a change to the
        // ACCOUNT: an organisation's administrator may not reach an account
        // that also belongs elsewhere, nor a global administrator's.
        $verdict = AccountGuard::check($target, AccountGuard::REACH_ACCOUNT, 'remove the photo of account #' . $target);
        if ($verdict === AccountGuard::NOT_FOUND) {
            Router::renderError(404);
            exit();
        }
        if ($verdict !== AccountGuard::ALLOW) {
            $leave('Nothing was changed. Only a global administrator can remove this photo.', 'danger', $back);
        }
        if (ProfilePhoto::remove($db, $target) === false) {
            $leave('The photo was not removed. It may already have gone.', 'danger', $back);
        }
        Logger::activity('ProfilePhotoRemovedByAdmin', 'An administrator removed the profile photo of account #' . $target);
        $leave('The photo has been removed.', 'success', $back);
    }
    if (ProfilePhoto::remove($db, $userId) === false) {
        $leave('Your photo was not removed. It may already have gone.', 'danger');
    }
    Logger::activity('ProfilePhotoRemoved', 'Profile photo removed');
    $leave('Your photo has been removed.', 'success');
}

if ($action === 'visibility') {
    if ($choice === null || ProfilePhoto::setChoice($db, $userId, $choice) === false) {
        $leave('Nothing was changed. Add a photo first, or try again.', 'danger');
    }
    Logger::activity('ProfilePhotoChoice', 'Profile photo visibility changed');
    $stmt = $db->prepare('SELECT `visibilityName` FROM `tblUsers` WHERE `userID` = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $nameRow = $stmt->get_result()->fetch_assoc() ?? [];
    $stmt->close();
    $leave(ProfilePhoto::seenByWords($choice, $nameRow['visibilityName'] ?? null), 'success');
}

if ($action === 'upload') {
    $file  = $_FILES['photo'] ?? null;
    // One file only: a list would make every part of it a list.
    $error = is_array($file) === true && is_int($file['error'] ?? null) === true ? $file['error'] : UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        $leave('That photo is larger than ' . ProfilePhoto::limitWords() . ', which is the largest this portal can take. Nothing was changed. Choose a smaller copy.', 'danger');
    }
    if ($error === UPLOAD_ERR_NO_FILE) {
        $leave('Choose a photo first. Nothing was changed.', 'danger');
    }
    if ($error !== UPLOAD_ERR_OK || is_uploaded_file((string) $file['tmp_name']) === false) {
        $leave('The upload did not finish, so nothing was changed. Please try again.', 'danger');
    }
    $done = ProfilePhoto::store($db, $userId, (string) $file['tmp_name'], (int) $file['size'], $choice);
    if ($done['ok'] === true) {
        Logger::activity('ProfilePhotoSaved', 'Profile photo added or replaced');
    }
    $leave($done['message'], $done['ok'] === true ? 'success' : 'danger');
}

$leave('Nothing was changed.', 'danger');
