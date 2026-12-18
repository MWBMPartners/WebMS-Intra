<?php
// Path: public_html/rota/slot-save.php
/**
 * Rota — duty (slot) add / edit / delete handler (POST-only).
 *
 * Every outcome, good or bad, is said on Manage Rota through `$_SESSION['rota_manage_flash']`.
 * This handler used to catch every failure, log it and redirect, so a mistyped
 * date looked exactly like a duty that had been added.
 *
 * @package   Portal\Rota
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/256
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    exit();
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$db     = App::db();
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

$finish = static function (string $type, string $message, string $query = ''): never {
    $_SESSION['rota_manage_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ' . Site::url('rota/manage') . $query);
    exit();
};
// A request chooses the TYPE of what it sends (#509): text or nothing.
$text = static function (string $key): string {
    $value = $_POST[$key] ?? '';
    return is_string($value) === true ? trim($value) : '';
};

// ── Deleting one duty ────────────────────────────────────────────────────────
if (isset($_POST['delete']) === true) {
    $id = (int) $text('delete');
    $removed = 0;
    try {
        $stmt = $db->prepare('DELETE FROM `tblRotaSlot` WHERE `slotID` = ? AND `siteID` = ?');
        $stmt->bind_param('ii', $id, $siteId);
        $stmt->execute();
        $removed = $stmt->affected_rows;
        $stmt->close();
    } catch (\Throwable $e) {
        Logger::errorPlatform('Rota', 'Warning', 'SLOT_DELETE', Logger::withoutAddresses($e->getMessage()), '');
        $finish('danger', 'The duty could not be deleted. Nothing was changed.');
    }
    if ($removed < 1) {
        $finish('warning', 'That duty no longer exists.');
    }
    $finish('success', 'Duty deleted.');
}

// ── Adding or changing one duty ──────────────────────────────────────────────
$slotId   = (int) $text('slotID');
$isUpdate = $text('action') === 'update';
// A refused edit goes back to that duty's edit form, not to the Add form.
$back = $isUpdate === true ? '?edit=' . $slotId : '';

$roleTypeID   = (int) $text('roleTypeID');
$slotDate     = $text('slotDate');
$startTime    = $text('startTime');
$endTime      = $text('endTime');
$assignedToID = (int) $text('assignedToID');
$notes        = $text('notes');

// 📅 The date is checked as TEXT, never through strtotime(): that accepts
//    "tomorrow", which the DATE column then refuses, and rolls 31 February
//    over into March.
if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $slotDate, $m) !== 1
    || checkdate((int) $m[2], (int) $m[3], (int) $m[1]) === false
    || (int) $m[1] < 1900) {
    $finish('danger', 'Please give the date as a real calendar date. Nothing was saved.', $back);
}
// 🕰️ A duty's times are readings on the organisation's clock (#777), so they
//    are checked and compared as text and no moment is built from them.
foreach (['start' => $startTime, 'end' => $endTime] as $which => $reading) {
    if ($reading !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $reading) !== 1) {
        $finish('danger', 'The ' . $which . ' time is not a time on a clock (for example 09:30). Nothing was saved.', $back);
    }
}
$startTime = substr($startTime, 0, 5);
$endTime   = substr($endTime, 0, 5);
if ($endTime !== '' && $startTime === '') {
    $finish('danger', 'An end time needs a start time. Nothing was saved.', $back);
}
if ($endTime !== '' && strcmp($endTime, $startTime) <= 0) {
    $finish('danger', 'The end time must be after the start time. Nothing was saved.', $back);
}
if (mb_strlen($notes) > 500) {
    $finish('danger', 'The notes can be 500 characters at most. Nothing was saved.', $back);
}
$st = $startTime !== '' ? $startTime : null;
$en = $endTime   !== '' ? $endTime   : null;
$a  = $assignedToID > 0 ? $assignedToID : null;
$n  = $notes !== '' ? $notes : null;

$exists = static function (string $sql, int $id, int $site) use ($db): bool {
    $q = $db->prepare($sql);
    $q->bind_param('ii', $id, $site);
    $q->execute();
    $found = $q->get_result()->fetch_row() !== null;
    $q->close();
    return $found;
};

$message  = '';
$chatKind = '';
$type     = 'success';
try {
    // One transaction for the checks and the write. On an edit the duty's own
    // row is locked first, as RotaSwaps::respond() locks it, so a swap being
    // accepted at the same moment is decided before or after this, never between.
    $db->begin_transaction();
    $currentRole = 0;
    $currentWho  = null;
    $currentDate = '';
    if ($isUpdate === true) {
        $lock = $db->prepare('SELECT `roleTypeID`, `assignedToID`, `slotDate` FROM `tblRotaSlot` WHERE `slotID` = ? AND `siteID` = ? FOR UPDATE');
        $lock->bind_param('ii', $slotId, $siteId);
        $lock->execute();
        $current = $lock->get_result()->fetch_assoc();
        $lock->close();
        if ($current === null) {
            $db->rollback();
            $finish('warning', 'That duty no longer exists.');
        }
        $currentRole = (int) $current['roleTypeID'];
        $currentWho  = $current['assignedToID'] === null ? null : (int) $current['assignedToID'];
        $currentDate = (string) $current['slotDate'];
    }

    // The role must be this organisation's, and not retired -- except that a
    // duty already under a retired role may keep it while something else changes.
    $roleSql = $isUpdate === true && $roleTypeID === $currentRole
        ? 'SELECT 1 FROM `tblRotaRoleType` WHERE `roleTypeID` = ? AND `siteID` = ?'
        : 'SELECT 1 FROM `tblRotaRoleType` WHERE `roleTypeID` = ? AND `siteID` = ? AND `isActive` = 1';
    if ($exists($roleSql, $roleTypeID, $siteId) === false) {
        $db->rollback();
        $finish('danger', 'Please choose one of the role types in the list. Nothing was saved.', $back);
    }
    // A NEW assignee must be somebody the drop-down offers: an active account
    // that is an active member of this organisation. Leaving the person a duty
    // already has is not a new choice.
    if ($a !== null && ($isUpdate === false || $a !== $currentWho)
        && $exists(
            'SELECT 1 FROM `tblUsers` `u` INNER JOIN `tblUserSites` `us` ON `us`.`userID` = `u`.`userID` AND `us`.`isActive` = 1 '
            . 'WHERE `u`.`userID` = ? AND `us`.`siteID` = ? AND `u`.`isActive` = 1',
            $a,
            $siteId
        ) === false) {
        $db->rollback();
        $finish('danger', 'Please choose a person from the list. Nothing was saved.', $back);
    }

    if ($isUpdate === false) {
        $stmt = $db->prepare(
            'INSERT INTO `tblRotaSlot` (`siteID`, `roleTypeID`, `slotDate`, `startTime`, `endTime`, `assignedToID`, `notes`, `createdByID`) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('iisssisi', $siteId, $roleTypeID, $slotDate, $st, $en, $a, $n, $userId);
        $stmt->execute();
        $stmt->close();
        $message = 'Duty added.';
        $chatKind = 'added';
    } else {
        $stmt = $db->prepare(
            'UPDATE `tblRotaSlot` SET `roleTypeID` = ?, `slotDate` = ?, `startTime` = ?, `endTime` = ?, `assignedToID` = ?, `notes` = ? '
            . 'WHERE `slotID` = ? AND `siteID` = ?'
        );
        $stmt->bind_param('isssisii', $roleTypeID, $slotDate, $st, $en, $a, $n, $slotId, $siteId);
        $stmt->execute();
        $stmt->close();
        $message = 'Duty saved.';
        $reassigned = $a !== $currentWho;
        // 💬 Chat alerts: only a change somebody would act on (a new person, day or role), never a notes edit.
        $chatKind = ($reassigned === true || $slotDate !== $currentDate || $roleTypeID !== $currentRole) ? 'changed' : '';
        if ($reassigned === true || $slotDate !== $currentDate) {
            // Whoever holds it now, on whatever day it is now, has not been
            // reminded of THIS duty yet. RotaSwaps does the same when a swap moves one.
            $again = $db->prepare('UPDATE `tblRotaSlot` SET `reminderSentAt` = NULL WHERE `slotID` = ?');
            $again->bind_param('i', $slotId);
            $again->execute();
            $again->close();
        }
        if ($reassigned === true) {
            // A request to swap the duty was made by the person who held it.
            // It no longer means anything, and accepting it must not move the duty again.
            $cancel = $db->prepare("UPDATE `tblRotaSwapRequest` SET `status` = 'cancelled', `respondedAt` = NOW() WHERE `slotID` = ? AND `status` = 'pending'");
            $cancel->bind_param('i', $slotId);
            $cancel->execute();
            if ($cancel->affected_rows > 0) {
                $message .= ' A swap request that was waiting on this duty has been cancelled.';
            }
            $cancel->close();
        }
    }
    $db->commit();
    // 💬 Posted after the commit, so a rolled-back save never announces anything. Fixed words only: no role, day or name.
    if ($chatKind !== '') {
        \Portal\Core\ChatAlerts::notify('rota.changed', ['kind' => $chatKind], $siteId);
    }
} catch (\Throwable $e) {
    try {
        $db->rollback();
    } catch (\Throwable $ignored) {
        // The connection has gone; there is nothing left to roll back.
    }
    Logger::errorPlatform('Rota', 'Warning', 'SLOT_SAVE', Logger::withoutAddresses($e->getMessage()), '');
    $finish('danger', 'The duty could not be saved. Nothing was changed. Please try again.', $back);
}

$finish($type, $message);
