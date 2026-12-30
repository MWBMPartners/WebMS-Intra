<?php
// Path: public_html/expenses/edit/receipt-save.php
/**
 * -----------------------------------------------------------------------------
 * Expenses — Add a Receipt to a Claim Already Made 📎 (#868)
 * -----------------------------------------------------------------------------
 * The person who made a claim may add receipts to it while nobody has decided
 * on it. Until this handler existed, a forgotten or refused receipt could only
 * be put right by withdrawing the claim and submitting it again.
 *
 * WHO AND WHEN is the rule `edit/save.php` uses, and it is asked TWICE for the
 * reason written at length there: once cheaply, then on facts read under a lock
 * on the claim's row. Otherwise an approver could decide between the two, and
 * evidence they never saw would sit under their decision.
 *
 * THE ORDER: check the files first, then lock, ask again, write files and rows,
 * commit. A receipt is only ever ADDED: nothing here replaces or removes one.
 *
 * NAMES. `submit/save.php` names files from the claim number, the time and a
 * count starting at 1, so a later upload could repeat a name or a label. Here
 * the count carries on from the claim's existing receipts (read under the lock)
 * and the stored name also carries random characters.
 *
 * ONCE COMMIT HAS BEEN SENT, NO RECEIPT FILE IS EVER DELETED (#649). The
 * server may have committed with only the answer lost. The files are kept and
 * logged by path, and a NEW connection chooses only which message to show.
 * Before COMMIT is sent, a failure removes what this request moved, so no file
 * is left that nothing points at.
 *
 * The claimant's own file name is shown back to them in the one-off message and
 * nowhere else (#714).
 *
 * @package   Portal\Expenses
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/868
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\DbServer;
use Portal\Core\ExpenseMailer;
use Portal\Core\ExpenseRules;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

// 📮 PHP's start-up warning, read first: it is the only trace of files dropped
//    for being past `max_file_uploads` (see submit/save.php).
$startupWarning = error_get_last();

Auth::ensureSession();
Auth::requireLogin();

$userId = (int) ($_SESSION['user_id'] ?? 0);
$siteId = Site::id();

/**
 * The press being answered, once its form token has been accepted: what
 * `$leave` keeps beside the answer, so a second press can be told the same.
 */
$press = null;

/** 🔁 Say it and go to the claim, or to the claim list when there is none to name. */
$leave = static function (string $message, int $claimId, string $type = 'danger') use (&$press): never {
    if ($press !== null) {
        $_SESSION['expense_last_receipts'] = $press + ['message' => $message, 'type' => $type, 'goTo' => $claimId];
    }
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . ($claimId > 0 ? Router::url('expenses/view') . '?id=' . $claimId : Router::url('expenses/submit')));
    exit();
};

// 📦 Larger than the server takes: PHP has emptied `$_POST` and `$_FILES`, so
//    the only clue to the claim is the number in the address. It is used to
//    choose where to send the person and for nothing else; the claim page does
//    its own access check.
if (ExpenseRules::postWasTooLarge(
    (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
    count($_POST),
    count($_FILES),
    $_SERVER['CONTENT_LENGTH'] ?? null,
    (string) ini_get('post_max_size')
) === true) {
    $fromAddress = is_scalar($_GET['claim'] ?? 0) === true ? (int) ($_GET['claim'] ?? 0) : 0;
    $leave(
        ExpenseRules::receiptTooLargeMessage(
            ExpenseRules::declaredLength($_SERVER['CONTENT_LENGTH'] ?? null),
            (string) ini_get('post_max_size')
        ),
        $fromAddress
    );
}

// 🔢 One claim number, or nothing: `(int) ['x']` is 1 in PHP (#642).
$claimIdRaw = $_POST['claimID'] ?? 0;
$claimID    = is_scalar($claimIdRaw) === true ? (int) $claimIdRaw : 0;

$uploaded = ExpenseRules::receiptsFromUpload($_FILES['files'] ?? null);

// 🔏 What was sent, told by the files' CONTENTS. A file the server would not
//    take has none, so it is told by the error, its size and (hashed) name.
$sent = [];
foreach ($uploaded as $upload) {
    if ($upload['error'] === UPLOAD_ERR_NO_FILE) {
        continue;
    }
    $sent[] = $upload['error'] === UPLOAD_ERR_OK && is_uploaded_file($upload['tmp']) === true
        ? 'file:' . hash_file('sha256', $upload['tmp'])
        : 'refused:' . $upload['error'] . ':' . $upload['size'] . ':' . hash('sha256', $upload['name']);
}
$filesHash = hash('sha256', implode('|', $sent));

/** Whose claim this is, in this organisation: the claim when it is this person's, null otherwise. */
$ownClaim = static function (int $id) use ($mysqli, $siteId, $userId, $leave): ?array {
    $look = $mysqli->prepare('SELECT `userID`, `status` FROM `tblExpenseClaims` WHERE `claimID` = ? AND `siteID` = ? LIMIT 1');
    if ($look === false) {
        Logger::errorPlatform('MySQL', 'Error', 'EXP_RECEIPT_LOOK_PREP', $mysqli->error, '');
        $leave(ExpenseRules::MSG_RECEIPTS_NOT_SAVED, 0);
    }
    $look->bind_param('ii', $id, $siteId);
    $look->execute();
    $row = $look->get_result()->fetch_assoc();
    $look->close();

    return $row === null || ExpenseRules::isOwnClaim((int) $row['userID'], $userId) === false ? null : $row;
};

$postedToken = is_string($_POST['csrf_token'] ?? null) === true ? (string) $_POST['csrf_token'] : '';
$tokenHash   = hash('sha256', $postedToken);
if (Auth::verifyCsrf($postedToken) === false) {
    // 📱 The token is ONE per session, so a spent one does not mean the same
    //    press twice: it may be another claim in another tab, or another file
    //    after Back. The first answer is repeated only when the token, the
    //    claim AND the files all match. Anything else is told plainly that
    //    nothing was added.
    $done = $_SESSION['expense_last_receipts'] ?? null;
    if (is_array($done) === true
        && $postedToken !== ''
        && hash_equals((string) ($done['token'] ?? ''), $tokenHash) === true
        && (int) ($done['userID'] ?? 0) === $userId
        && (int) ($done['siteID'] ?? 0) === $siteId
        && (int) ($done['claimID'] ?? 0) === $claimID
        && hash_equals((string) ($done['files'] ?? ''), $filesHash) === true
    ) {
        $leave((string) $done['message'], (int) $done['goTo'], (string) $done['type']);
    }
    $leave(
        'Nothing was added this time, because the form had already been used or had expired. '
        . 'Please choose your files again on the claim\'s page and press Add receipt.',
        $claimID > 0 && $ownClaim($claimID) !== null ? $claimID : 0,
        'warning'
    );
}
$press = ['token' => $tokenHash, 'userID' => $userId, 'siteID' => $siteId, 'claimID' => $claimID, 'files' => $filesHash];

if ($claimID <= 0) {
    $leave('That is not a claim number, so nothing has been added.', 0);
}

// 🙈 A claim that is not there, is another organisation's or is somebody else's
//    gets ONE answer (#648), before the files are judged, so nothing about the
//    files can tell them apart.
$notFound = 'That claim could not be found.';
$claim    = $ownClaim($claimID);
if ($claim === null) {
    $leave($notFound, 0, 'warning');
}

$early = ExpenseRules::whyNotEditable(
    (string) $claim['status'],
    ExpenseRules::approvalCount($mysqli, $claimID),
    (int) $claim['userID'],
    $userId
);
if ($early !== ExpenseRules::EDIT_ALLOWED) {
    $leave(ExpenseRules::editRefusalWords($early), $claimID, 'warning');
}

// 📎 Judge every file before anything is written (#649).
$toStore     = [];
$notAttached = [];
foreach ($uploaded as $upload) {
    $why = ExpenseRules::whyReceiptRefused($upload['error'], $upload['size'], $upload['name']);
    if ($why === ExpenseRules::RECEIPT_NOTHING_CHOSEN) {
        continue;
    }
    if ($why !== ExpenseRules::RECEIPT_OK) {
        $notAttached[] = [
            'name'      => $upload['name'],
            'reason'    => $why,
            'adminNote' => 'PHP refused one file with upload error code ' . $upload['error'] . ' before the portal saw it',
        ];
        continue;
    }
    $toStore[] = $upload;
}

$countLimit  = (int) ini_get('max_file_uploads');
$filesSent   = count(array_filter($uploaded, static fn (array $u): bool => $u['error'] !== UPLOAD_ERR_NO_FILE));
$cutShort    = ExpenseRules::uploadsCutShort($startupWarning, $filesSent, $countLimit);
$serverLimit = (string) ini_get('upload_max_filesize');

/** One error-log line for every file the server failed to store (its name is never written, #714). */
$logNotStored = static function () use (&$notAttached, $claimID): void {
    foreach ($notAttached as $file) {
        if (($file['reason'] ?? '') === ExpenseRules::RECEIPT_NOT_STORED) {
            Logger::errorPlatform(
                'Expenses',
                'Error',
                'RECEIPT_NOT_STORED',
                'A receipt could not be stored, so it was not added to a claim',
                'Claim #' . $claimID . ': ' . (string) ($file['adminNote'] ?? 'no further detail was recorded')
            );
        }
    }
};

if ($toStore === []) {
    $logNotStored();
    $told = ExpenseRules::receiptsAddedMessage($claimID, 0, $notAttached, $serverLimit, $cutShort, $countLimit);
    $leave($told['message'], $claimID, $told['type']);
}

// 📂 The folder, made before the claim is locked.
$upDir = ExpenseRules::receiptsFolder();
if (is_dir($upDir) === false && @mkdir($upDir, 0755, true) === false && is_dir($upDir) === false) {
    Logger::errorPlatform(
        'Expenses',
        'Error',
        'RECEIPT_FOLDER',
        'The expense receipts folder could not be made, so a receipt was refused',
        'Folder: ' . $upDir . ' — check that the portal may write to _uploads.'
    );
    $leave(ExpenseRules::MSG_RECEIPTS_NO_FOLDER, $claimID);
}

$movedPaths      = [];
$storedNames     = [];
$commitAttempted = false;
$refused         = null; // [message, claim number, type] when the lock says no

App::beginTransaction();
try {
    // 🔒 Hold the claim still and ask again, on facts read under the lock.
    $lock = $mysqli->prepare('SELECT `userID`, `status` FROM `tblExpenseClaims` WHERE `claimID` = ? AND `siteID` = ? FOR UPDATE');
    if ($lock === false) {
        throw new \RuntimeException('Failed to prepare claim lock: ' . $mysqli->error);
    }
    $lock->bind_param('ii', $claimID, $siteId);
    $lock->execute();
    $locked = $lock->get_result()->fetch_assoc();
    $lock->close();

    if ($locked === null) {
        $refused = [$notFound, 0, 'warning'];
    } else {
        $now = ExpenseRules::whyNotEditable(
            (string) $locked['status'],
            ExpenseRules::approvalCount($mysqli, $claimID),
            (int) $locked['userID'],
            $userId
        );
        if ($now === ExpenseRules::EDIT_NOT_YOURS) {
            $refused = [$notFound, 0, 'warning'];
        } elseif ($now !== ExpenseRules::EDIT_ALLOWED) {
            $refused = [ExpenseRules::editRefusalWords($now), $claimID, 'warning'];
        }
    }

    if ($refused !== null) {
        App::rollback();
    } else {
        // Receipts only (no stage): the claim's generated PDF versions are not numbered.
        $count = $mysqli->prepare('SELECT COUNT(*) AS `n` FROM `tblExpenseClaimFiles` WHERE `claimID` = ? AND `stage` IS NULL');
        if ($count === false) {
            throw new \RuntimeException('Failed to prepare receipt count: ' . $mysqli->error);
        }
        $count->bind_param('i', $claimID);
        $count->execute();
        $receiptNo = (int) ($count->get_result()->fetch_assoc()['n'] ?? 0);
        $count->close();

        $insert = $mysqli->prepare('INSERT INTO `tblExpenseClaimFiles` (`claimID`, `fileLabel`, `storedFilename`, `fileSize`, `fileType`) VALUES (?, ?, ?, ?, ?)');
        if ($insert === false) {
            throw new \RuntimeException('Failed to prepare receipt insert: ' . $mysqli->error);
        }
        foreach ($toStore as $upload) {
            $tmp  = $upload['tmp'];
            $size = $upload['size'];
            // The uploader's name is read only for its ending (#714), which is
            // one of RECEIPT_TYPES because the rule above accepted the file.
            $ext  = strtolower(pathinfo(basename($upload['name']), PATHINFO_EXTENSION));
            // 🛡️ The type is worked out by the server, never taken from the browser.
            $type = mime_content_type($tmp) ?: 'application/octet-stream';

            $nextNo = $receiptNo + 1;
            $label  = 'Claim_' . $claimID . '_Receipt_' . $nextNo . '_' . date('Y-m-d') . '.' . $ext;
            $stored = $claimID . '_' . time() . '_receipt' . $nextNo . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $path   = $upDir . DIRECTORY_SEPARATOR . $stored;

            if (@move_uploaded_file($tmp, $path) !== true) {
                $notAttached[] = [
                    'name'      => $upload['name'],
                    'reason'    => ExpenseRules::RECEIPT_NOT_STORED,
                    'adminNote' => 'receipt ' . $nextNo . ' could not be moved into the receipts folder ' . $upDir,
                ];
                continue;
            }
            $movedPaths[] = $path;
            $insert->bind_param('issis', $claimID, $label, $stored, $size, $type);
            $insert->execute();
            $storedNames[] = $stored;
            $receiptNo = $nextNo;
        }
        $insert->close();

        $commitAttempted = true;
        if (App::commit() === false) {
            throw new \RuntimeException('The receipts could not be committed');
        }
    }
} catch (\Throwable $ex) {
    if ($commitAttempted === false) {
        // Nothing was saved. The files go first, needing no database, because
        // a lost connection makes rollback() throw as well.
        $leftBehind = [];
        foreach ($movedPaths as $moved) {
            if (is_file($moved) === true && @unlink($moved) === false) {
                $leftBehind[] = $moved;
            }
        }
        try {
            App::rollback();
        } catch (\Throwable $second) {
            error_log('[expenses/edit/receipt-save] rollback failed; the server discards an unfinished transaction itself');
        }
        foreach ($leftBehind as $path) {
            error_log('[expenses/edit/receipt-save] a receipt file that was not saved could not be removed: ' . $path);
        }
        try {
            Logger::exception($ex);
            foreach ($leftBehind as $path) {
                Logger::errorPlatform(
                    'Expenses',
                    'Error',
                    'RECEIPT_LEFT_BEHIND',
                    'A receipt file that was not saved could not be removed',
                    'File: ' . $path . ' — nothing in the database points at it; remove it by hand.'
                );
            }
        } catch (\Throwable $ignored) {
            error_log('[expenses/edit/receipt-save] the error log could not be written: ' . $ex->getMessage());
        }
        $leave(ExpenseRules::MSG_RECEIPTS_NOT_SAVED, $claimID);
    }

    // COMMIT WAS SENT: keep every file, whatever happens.
    try {
        App::rollback();
    } catch (\Throwable $second) {
        // The connection may be gone; nothing here can change what was committed.
    }
    $fresh = null;
    try {
        $fresh = DbServer::connectAgain();
        Logger::useConnection($fresh);
    } catch (\Throwable $noConnection) {
        $fresh = null;
    }
    foreach ($movedPaths as $path) {
        error_log('[expenses/edit/receipt-save] claim #' . $claimID . ': its save could not be confirmed, so this receipt file was KEPT: ' . $path);
    }
    try {
        Logger::exception($ex);
        foreach ($movedPaths as $path) {
            Logger::errorPlatform(
                'Expenses',
                'Error',
                'RECEIPT_KEPT_AFTER_FAILED_COMMIT',
                'A claim\'s save could not be confirmed, so its receipt file was kept',
                'Claim #' . $claimID . '. File: ' . $path . ' — if the claim does not list it, nothing points at this file; remove it by hand.'
            );
        }
        $logNotStored();
    } catch (\Throwable $ignored) {
        error_log('[expenses/edit/receipt-save] the error log could not be written: ' . $ex->getMessage());
    }
    $found = false;
    if ($fresh instanceof \mysqli) {
        try {
            $found = ExpenseRules::receiptsAreSaved($fresh, $claimID, $storedNames);
        } catch (\Throwable $cannotAsk) {
            $found = false;
        }
    }
    $told = ExpenseRules::receiptsUnconfirmedMessage($found, $claimID, $notAttached, $serverLimit);
    $leave($told['message'], $claimID, $told['type']);
}

if ($refused !== null) {
    $leave($refused[0], $refused[1], $refused[2]);
}

// ✅ Committed from here on: nothing below may report a failure to save.
$added = count($storedNames);
try {
    $logNotStored();
    if ($added > 0) {
        // Numbers only: never a file's name.
        Logger::activity('ExpenseReceiptAdd', 'Claim #' . $claimID . ': ' . $added . ' receipt(s) added', $userId);
    }
} catch (\Throwable $ex) {
    Logger::exception($ex);
}
if ($added > 0) {
    // 📧 The approvers were sent the claim without this evidence: the same
    //    message a change to the claim sends.
    try {
        ExpenseMailer::notify($claimID, 'changed');
    } catch (\Throwable $mailFailed) {
        Logger::exception($mailFailed);
    }
}

$told = ExpenseRules::receiptsAddedMessage($claimID, $added, $notAttached, $serverLimit, $cutShort, $countLimit);
$leave($told['message'], $claimID, $told['type']);
