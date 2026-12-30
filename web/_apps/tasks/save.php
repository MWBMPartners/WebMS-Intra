<?php
// Path: public_html/tasks/save.php
/**
 * -----------------------------------------------------------------------------
 * Tasks — Save Handler
 * -----------------------------------------------------------------------------
 * Creates or updates a task (POST only).
 *
 * @package   Portal\Tasks
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.8.3
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/96
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\FormKeep;
use Portal\Core\I18n;
use Portal\Core\Logger;
use Portal\Core\Site;
use Portal\Core\TaskRecurrence;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('tasks'));
    exit();
}

Auth::requireLogin();

if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    // ✍️ Keep what was typed and go back to the same form, so an expired page
    //    costs a second press of Save and not the person's words (#1263 M13).
    FormKeep::keepNow('task', $_POST, Site::id());
    $_SESSION['flash_msg']  = 'Invalid or expired form token.';
    $_SESSION['flash_type'] = 'danger';
    $backId = is_string($_POST['taskID'] ?? null) === true ? (int) $_POST['taskID'] : 0;
    header('Location: ' . Site::url('tasks') . '?edit=' . $backId);
    exit();
}

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

$taskId            = (int) ($_POST['taskID'] ?? 0);
$title             = trim($_POST['title'] ?? '');
$description       = trim($_POST['description'] ?? '');
$priority          = $_POST['priority'] ?? 'normal';
$dueDate           = trim($_POST['dueDate'] ?? '') !== '' ? $_POST['dueDate'] : null;
$assignedToId      = ($_POST['assignedToID'] ?? '') !== '' ? (int) $_POST['assignedToID'] : $userId;
$reminderDate      = trim($_POST['reminderDate'] ?? '') !== '' ? $_POST['reminderDate'] : null;
$isRecurring       = isset($_POST['isRecurring']) === true ? 1 : 0;
$recurrenceType    = trim($_POST['recurrenceType'] ?? '') !== '' ? $_POST['recurrenceType'] : null;
$recurrenceInterval = max(1, (int) ($_POST['recurrenceInterval'] ?? 1));
$recurrenceEndDate = trim($_POST['recurrenceEndDate'] ?? '') !== '' ? $_POST['recurrenceEndDate'] : null;

if ($title === '') {
    FormKeep::keepNow('task', $_POST, $siteId);
    $_SESSION['flash_msg']  = 'Title is required.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('tasks') . '?edit=' . $taskId);
    exit();
}

// 🕰️ THE REMINDER IS A READING ON THE ORGANISATION'S CLOCK (#1041), typed
//    on a `datetime-local` box, and it is stored as that reading. So it is
//    checked as TEXT by `I18n::wallClockFromInput()` -- shape AND range, an
//    impossible date such as 31 February refused -- and stored as the
//    `Y-m-d H:i:s` reading it returns. No moment is built from it: on the
//    morning the clocks go forward the hour it names does not exist, and
//    PHP would move it (#777). It used to be stored exactly as posted, so
//    a value that was not a real date and time reached the database, which
//    refuses it under the portal's strict mode -- an error page rather than
//    a message.
if ($reminderDate !== null) {
    $reminderReading = I18n::wallClockFromInput((string) $reminderDate);
    if ($reminderReading === null) {
        FormKeep::keepNow('task', $_POST, $siteId);
        $_SESSION['flash_msg']  = 'The reminder must be a real date and time.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('tasks') . '?edit=' . $taskId);
        exit();
    }
    $reminderDate = $reminderReading;
}

$validPriorities = ['low', 'normal', 'high', 'urgent'];
if (in_array($priority, $validPriorities, true) === false) {
    $priority = 'normal';
}

if ($taskId > 0) {
    // 🛡️ IDOR guard — only the assignee, the creator, or an admin may edit
    //     (mirrors tasks/api/complete.php:49-53). Scoping by siteID alone let
    //     any logged-in member update any other member's task in-site.
    $authTask = null;
    $authStmt = $mysqli->prepare('SELECT assignedToID, createdByID, dueDate, reminderDate FROM tblTasks WHERE taskID = ? AND siteID = ? LIMIT 1');
    if ($authStmt !== false) {
        $authStmt->bind_param('ii', $taskId, $siteId);
        $authStmt->execute();
        $authTask = $authStmt->get_result()->fetch_assoc();
        $authStmt->close();
    }
    if ($authTask === null
        || ((int) $authTask['assignedToID'] !== $userId
            && (int) $authTask['createdByID'] !== $userId
            && App::isAdmin() !== true)
    ) {
        $_SESSION['flash_msg']  = 'You do not have permission to edit this task.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('tasks'));
        exit();
    }

    // 🔁 A reminder is re-armed exactly when the stored time CHANGED (#1061).
    //    It used to be re-armed when the time was "in the future", which sent a
    //    reminder twice when Save was pressed in the hour the clocks repeat, and
    //    never sent one set to "just now". Compared to the minute: the box has
    //    no seconds, so an untouched form must not count as a change.
    $reminderChanged = substr((string) $authTask['reminderDate'], 0, 16) !== substr((string) $reminderDate, 0, 16) ? 1 : 0;

    // 📅 The day of the month a repeating series belongs to (D-307) is set only
    //    when the due date is typed or changed. Editing the title of the task
    //    now due on 28 February must not turn the series' 31 into 28. With no
    //    due date the series follows the reminder's own day, so a changed
    //    reminder forgets the old number.
    $dayChanges = (string) $dueDate !== (string) $authTask['dueDate']
        || ($dueDate === null && $reminderChanged === 1) ? 1 : 0;
    $recurrenceDay = TaskRecurrence::dayOfMonth($dueDate);

    // 📋 Update
    $stmt = $mysqli->prepare(
        'UPDATE tblTasks SET title = ?, description = ?, priority = ?, dueDate = ?, '
        . 'assignedToID = ?, reminderDate = ?, isRecurring = ?, recurrenceType = ?, '
        . 'recurrenceInterval = ?, recurrenceEndDate = ?, `reminderSent` = IF(?, 0, `reminderSent`), '
        . '`recurrenceDay` = IF(?, ?, `recurrenceDay`) '
        . 'WHERE taskID = ? AND siteID = ?'
    );
    if ($stmt !== false) {
        $stmt->bind_param(
            'ssssisisisiiiii',
            $title, $description, $priority, $dueDate,
            $assignedToId, $reminderDate, $isRecurring, $recurrenceType,
            $recurrenceInterval, $recurrenceEndDate, $reminderChanged,
            $dayChanges, $recurrenceDay, $taskId, $siteId
        );
        $stmt->execute();
        $stmt->close();
    }
    Logger::activity('TaskUpdated', 'Updated task: ' . $title, $userId);
    $_SESSION['flash_msg']  = 'Task updated.';
} else {
    // 📋 Create
    $recurrenceDay = TaskRecurrence::dayOfMonth($dueDate);
    $stmt = $mysqli->prepare(
        'INSERT INTO tblTasks (siteID, title, description, priority, dueDate, assignedToID, '
        . 'createdByID, reminderDate, isRecurring, recurrenceType, recurrenceInterval, recurrenceEndDate, `recurrenceDay`) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    if ($stmt !== false) {
        $stmt->bind_param(
            'issssiisisisi',
            $siteId, $title, $description, $priority, $dueDate,
            $assignedToId, $userId, $reminderDate, $isRecurring,
            $recurrenceType, $recurrenceInterval, $recurrenceEndDate, $recurrenceDay
        );
        $stmt->execute();
        $stmt->close();
    }
    Logger::activity('TaskCreated', 'Created task: ' . $title, $userId);
    $_SESSION['flash_msg']  = 'Task created.';
}

// ✍️ Saved: nothing kept from an earlier refusal may come back.
FormKeep::forgetNow('task');
$_SESSION['flash_type'] = 'success';
header('Location: ' . Site::url('tasks'));
exit();
