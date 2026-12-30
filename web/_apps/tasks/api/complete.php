<?php
// Path: _apps/tasks/api/complete.php
/**
 * Tasks API — Mark complete
 *
 *   POST /api/tasks/complete
 *   { "taskID": 42 }
 *
 *   Only the task assignee or an admin can complete it.
 *
 * @package   Portal\API\Tasks
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/157
 */

declare(strict_types=1);

use Portal\Core\ApiAuth;
use Portal\Core\ApiResponse;
use Portal\Core\App;
use Portal\Core\Logger;
use Portal\Core\Site;
use Portal\Core\TaskRecurrence;

ApiAuth::requireMethod('POST');
$body = ApiAuth::requireWrite('tasks:write', sessionNeedsAdmin: false);

$id = (int) ($_GET['id'] ?? $body['taskID'] ?? 0);
if ($id <= 0) {
    ApiResponse::error('taskID is required', 400);
}

$siteId   = Site::id();
$callerId = ApiAuth::actorUserId() ?? 0;
$isAdmin  = App::isAdmin();

// Session mode enforces "assignee or admin"; a bearer key with tasks:write is
// already site-scoped-authorised, so it may complete any task in its site.
// The lock, the "already completed" and "deleted" refusals and the next one of
// a repeating task are all TaskRecurrence's, shared with the page (#1061).
$done = TaskRecurrence::complete(
    App::db(),
    $id,
    $siteId,
    ApiAuth::source() === 'session' && $isAdmin === false ? $callerId : null,
    ApiAuth::actorUserId()
);
match ($done['result']) {
    TaskRecurrence::NOT_FOUND => ApiResponse::error('Task not found', 404),
    TaskRecurrence::FORBIDDEN => ApiResponse::error('Only the assignee or an admin can complete this task', 403),
    TaskRecurrence::ALREADY   => ApiResponse::error('Task is already completed', 409),
    TaskRecurrence::ERROR     => ApiResponse::error('Database error', 500),
    default                   => null,
};

Logger::activity('ApiTaskComplete', 'API: completed task #' . $id);

ApiResponse::success(['taskID' => $id, 'status' => 'completed', 'nextTaskID' => $done['nextTaskID']]);
