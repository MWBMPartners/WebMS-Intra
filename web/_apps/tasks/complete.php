<?php
// Path: public_html/tasks/complete.php
/**
 * -----------------------------------------------------------------------------
 * Tasks — Complete Handler
 * -----------------------------------------------------------------------------
 * Marks a task as completed (POST only). For recurring tasks, spawns the next
 * occurrence.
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
use Portal\Core\Logger;
use Portal\Core\Site;
use Portal\Core\TaskRecurrence;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('tasks'));
    exit();
}

Auth::requireLogin();

if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    $_SESSION['flash_msg']  = 'Invalid or expired form token.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('tasks'));
    exit();
}

$taskId = (int) ($_POST['taskID'] ?? 0);
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

if ($taskId <= 0) {
    $_SESSION['flash_msg']  = 'Invalid task.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('tasks'));
    exit();
}

// ✅ Everything else -- the lock, "is it already completed", the next one of a
//    repeating task -- is in Portal\Core\TaskRecurrence (#1061), which the API
//    uses too. 🛡️ Only the assignee or an administrator may complete a task.
$done = TaskRecurrence::complete($mysqli, $taskId, $siteId, App::isAdmin() === true ? null : $userId, $userId);

$_SESSION['flash_type'] = 'danger';
switch ($done['result']) {
    case TaskRecurrence::NOT_FOUND:
        $_SESSION['flash_msg'] = 'Task not found.';
        break;
    case TaskRecurrence::FORBIDDEN:
        $_SESSION['flash_msg'] = 'Only the assignee or an admin can complete this task.';
        break;
    case TaskRecurrence::ALREADY:
        $_SESSION['flash_msg']  = 'That task is already completed.';
        $_SESSION['flash_type'] = 'warning';
        break;
    case TaskRecurrence::DONE:
        Logger::activity('TaskCompleted', 'Completed task #' . $taskId, $userId);
        $_SESSION['flash_msg']  = 'Task completed.'
            . ($done['tooFarAhead'] === true ? ' No next one was made, because its date would be after 31 December 9999.' : '');
        $_SESSION['flash_type'] = $done['tooFarAhead'] === true ? 'warning' : 'success';
        break;
    default:
        $_SESSION['flash_msg'] = t('error.database');
}
header('Location: ' . Site::url('tasks'));
exit();
