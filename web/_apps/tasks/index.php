<?php
// Path: public_html/tasks/index.php
/**
 * -----------------------------------------------------------------------------
 * Tasks — Task List & Management
 * -----------------------------------------------------------------------------
 * Lists tasks for the current user with create/edit form. Supports recurring
 * tasks and reminders.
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
use Portal\Core\ListSearch;
use Portal\Core\Site;

Auth::ensureSession();
if (Auth::check() === false) {
    Auth::requireLogin();
    return;
}

// 📌 Page metadata
$pageTitle   = 'Tasks';
$pageSection = 'tasks';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Tasks' => ''];

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$isAdmin = App::isAdmin();

// 🔍 Filters (#1263 M15). They COMBINE: status, priority, whose tasks, a word
//    in the title or description, and the order. Every value is read as a
//    string and checked against a short list, so `?status[]=x` or an unknown
//    word is "not given", never an error. The paging links keep all of them.
$readWord = static function (string $name, array $allowed): string {
    $raw = $_GET[$name] ?? null;

    return (is_string($raw) === true && in_array($raw, $allowed, true) === true) ? $raw : '';
};
$statusChoices   = ['pending', 'in_progress', 'completed', 'cancelled'];
$priorityChoices = ['urgent', 'high', 'normal', 'low'];
$scopeChoices    = $isAdmin === true ? ['assigned', 'created', 'all'] : ['assigned', 'created'];
$sortChoices     = ['due', 'priority', 'newest'];
$filterStatus    = $readWord('status', $statusChoices);
$filterPriority  = $readWord('priority', $priorityChoices);
$filterScope     = $readWord('scope', $scopeChoices);
// The old "All Tasks" link was `?all=1`; it still works, for an administrator.
if ($filterScope === '' && $isAdmin === true && (($_GET['all'] ?? null) === '1')) {
    $filterScope = 'all';
}
$filterSort = $readWord('sort', $sortChoices);
$filterQ    = ListSearch::termFrom($_GET['q'] ?? null);
$showAll    = $filterScope === 'all';
$pageRaw    = $_GET['page'] ?? null;
$page       = (is_string($pageRaw) === true && ctype_digit($pageRaw) === true) ? min(1000000, max(1, (int) $pageRaw)) : 1;
$perPage    = 25;
$anyFilter  = $filterStatus !== '' || $filterPriority !== '' || $filterScope !== '' || $filterQ !== '';

// 🔍 Editing mode?
$editId  = (isset($_GET['edit']) === true && is_string($_GET['edit']) === true) ? (int) $_GET['edit'] : null;
$editing = null;
if ($editId !== null && $editId > 0) {
    $eStmt = $mysqli->prepare(
        'SELECT * FROM tblTasks WHERE taskID = ? AND siteID = ? AND isDeleted = 0 LIMIT 1'
    );
    if ($eStmt !== false) {
        $eStmt->bind_param('ii', $editId, $siteId);
        $eStmt->execute();
        $editing = $eStmt->get_result()->fetch_assoc();
        $eStmt->close();
    }
    // 🛡️ IDOR guard — only the assignee, the creator, or an admin may view
    //     the edit form (mirrors tasks/api/complete.php:49-53). Scoping by
    //     siteID alone let any logged-in member load any other member's
    //     task details into the edit form.
    if ($editing !== null
        && (int) $editing['assignedToID'] !== $userId
        && (int) $editing['createdByID'] !== $userId
        && $isAdmin !== true
    ) {
        $_SESSION['flash_msg']  = 'You do not have permission to edit this task.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('tasks'));
        exit();
    }
}

// ✍️ Words kept from a refused save (#1263 M13). `tasks/save.php` keeps the
//    boxes when it refuses (no title, an unreal reminder, an expired form) and
//    sends the person back here with ?edit=. They are handed back ONCE, and
//    only to the same task (the kept `taskID` must match), so an old refusal
//    cannot fill a different task's form. A box a person had ticked and the
//    refusal left unticked is simply absent from what was kept, which is why
//    `$kept !== null` decides the tick boxes below.
$kept = null;
if ($editId !== null) {
    $keptRaw = FormKeep::takeNow('task', $siteId);
    if ($keptRaw !== null && (string) ($keptRaw['taskID'] ?? '0') === (string) $editId) {
        $kept = $keptRaw;
    }
}
$typed = static function (string $name, string $stored) use ($kept): string {
    return $kept !== null ? (string) ($kept[$name] ?? '') : $stored;
};

// 📋 Build task query
$where  = 'WHERE t.siteID = ? AND t.isDeleted = 0';
$params = [$siteId];
$types  = 'i';

if ($filterScope === 'assigned') {
    $where  .= ' AND t.assignedToID = ?';
    $params[] = $userId;
    $types   .= 'i';
} elseif ($filterScope === 'created') {
    $where  .= ' AND t.createdByID = ?';
    $params[] = $userId;
    $types   .= 'i';
} elseif ($showAll === false) {
    // 🛡️ The default, and the only thing a member may see: tasks they were
    //     given or made. "All" is an administrator's, checked above.
    $where  .= ' AND (t.assignedToID = ? OR t.createdByID = ?)';
    $params[] = $userId;
    $params[] = $userId;
    $types   .= 'ii';
}

if ($filterStatus !== '') {
    $where  .= ' AND t.status = ?';
    $params[] = $filterStatus;
    $types   .= 's';
}
if ($filterPriority !== '') {
    $where  .= ' AND t.priority = ?';
    $params[] = $filterPriority;
    $types   .= 's';
}
if ($filterQ !== '') {
    $where  .= ' AND (t.title LIKE ? ESCAPE \'\\\\\' OR t.description LIKE ? ESCAPE \'\\\\\')';
    $like     = ListSearch::likePattern($filterQ);
    $params[] = $like;
    $params[] = $like;
    $types   .= 'ss';
}

// 🔢 Count with the same WHERE, then fetch one page.
$totalRows = 0;
$cStmt = $mysqli->prepare('SELECT COUNT(*) AS cnt FROM tblTasks t ' . $where);
if ($cStmt !== false) {
    $cStmt->bind_param($types, ...$params);
    $cStmt->execute();
    $totalRows = (int) ($cStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $cStmt->close();
}
$totalPages = max(1, (int) ceil($totalRows / $perPage));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $perPage;

// 🔀 The order. The default is the page's old one. Each choice ends with the
//    task number so a task never moves between pages while paging.
$orderBy = match ($filterSort) {
    'due'      => "t.status = 'completed' ASC, t.dueDate IS NULL ASC, t.dueDate ASC, t.taskID ASC",
    'priority' => "t.status = 'completed' ASC, FIELD(t.priority, 'urgent', 'high', 'normal', 'low') ASC, t.dueDate IS NULL ASC, t.dueDate ASC, t.taskID ASC",
    'newest'   => 't.createdAt DESC, t.taskID DESC',
    default    => "t.status = 'completed' ASC, t.priority = 'urgent' DESC, t.priority = 'high' DESC, t.dueDate ASC, t.createdAt DESC, t.taskID DESC",
};

$tasks = [];
$stmt = $mysqli->prepare(
    'SELECT t.*, u.fullName AS assigneeName, c.fullName AS creatorName '
    . 'FROM tblTasks t '
    . 'LEFT JOIN tblUsers u ON u.userID = t.assignedToID '
    . 'LEFT JOIN tblUsers c ON c.userID = t.createdByID '
    . $where . ' ORDER BY ' . $orderBy . ' LIMIT ? OFFSET ?'
);
if ($stmt !== false) {
    $pageTypes  = $types . 'ii';
    $pageParams = array_merge($params, [$perPage, $offset]);
    $stmt->bind_param($pageTypes, ...$pageParams);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $tasks[] = $row;
    }
    $stmt->close();
}

// 📋 Fetch users for assignee dropdown (admin)
$users = [];
if ($isAdmin === true) {
    $uStmt = $mysqli->prepare(
        'SELECT u.userID, u.fullName FROM tblUsers u '
        . 'JOIN tblUserSites us ON us.userID = u.userID AND us.siteID = ? AND us.isActive = 1 '
        . 'ORDER BY u.fullName'
    );
    if ($uStmt !== false) {
        $uStmt->bind_param('i', $siteId);
        $uStmt->execute();
        $uResult = $uStmt->get_result();
        while ($uRow = $uResult->fetch_assoc()) {
            $users[] = $uRow;
        }
        $uStmt->close();
    }
}

// 💬 The message a Tasks handler left (#1041). Nothing prints one centrally,
//    and this page printed none, so every message `tasks/save.php` and
//    `tasks/complete.php` set -- "Task updated.", "Title is required." and,
//    since #1041, "The reminder must be a real date and time." -- was set and
//    never shown: a refused save looked like a page that simply reloaded.
$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? '');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
if (in_array($flashType, ['success', 'danger', 'warning', 'info'], true) === false) {
    $flashType = 'info';
}

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?>" role="alert"><?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<!-- ✅ Task Management -->
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-list-check me-2"></i>Tasks</h1>
    <a href="<?php echo htmlspecialchars(Site::url('tasks'), ENT_QUOTES, 'UTF-8'); ?>?edit=0" class="btn btn-primary">
        <i class="fa-solid fa-plus me-1"></i>New Task
    </a>
</div>

<!-- 🔍 Filters: one GET form, so they combine and the page list keeps them (#1263 M15) -->
<form method="get" action="<?php echo htmlspecialchars(Site::url('tasks'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2 align-items-end mb-4">
    <div class="col-md-3">
        <label for="task-q" class="form-label small mb-1">Search</label>
        <input type="search" class="form-control form-control-sm" id="task-q" name="q" maxlength="100"
               value="<?php echo htmlspecialchars($filterQ, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Title or description">
    </div>
    <div class="col-6 col-md-2">
        <label for="task-status" class="form-label small mb-1">Status</label>
        <select class="form-select form-select-sm" id="task-status" name="status">
            <option value="">Any status</option>
            <?php foreach ($statusChoices as $fs): ?>
                <option value="<?php echo $fs; ?>" <?php echo ($filterStatus === $fs ? 'selected' : ''); ?>><?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $fs)), ENT_QUOTES, 'UTF-8'); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-6 col-md-2">
        <label for="task-priority" class="form-label small mb-1">Priority</label>
        <select class="form-select form-select-sm" id="task-priority" name="priority">
            <option value="">Any priority</option>
            <?php foreach ($priorityChoices as $fp): ?>
                <option value="<?php echo $fp; ?>" <?php echo ($filterPriority === $fp ? 'selected' : ''); ?>><?php echo htmlspecialchars(ucfirst($fp), ENT_QUOTES, 'UTF-8'); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-6 col-md-2">
        <label for="task-scope" class="form-label small mb-1">Whose</label>
        <select class="form-select form-select-sm" id="task-scope" name="scope">
            <option value="">Given to me or made by me</option>
            <option value="assigned" <?php echo ($filterScope === 'assigned' ? 'selected' : ''); ?>>Given to me</option>
            <option value="created" <?php echo ($filterScope === 'created' ? 'selected' : ''); ?>>Made by me</option>
            <?php if ($isAdmin === true): ?>
                <option value="all" <?php echo ($filterScope === 'all' ? 'selected' : ''); ?>>Everyone's tasks</option>
            <?php endif; ?>
        </select>
    </div>
    <div class="col-6 col-md-2">
        <label for="task-sort" class="form-label small mb-1">Order</label>
        <select class="form-select form-select-sm" id="task-sort" name="sort">
            <option value="">Open first, most urgent</option>
            <option value="due" <?php echo ($filterSort === 'due' ? 'selected' : ''); ?>>Due date</option>
            <option value="priority" <?php echo ($filterSort === 'priority' ? 'selected' : ''); ?>>Priority</option>
            <option value="newest" <?php echo ($filterSort === 'newest' ? 'selected' : ''); ?>>Newest first</option>
        </select>
    </div>
    <div class="col-12 col-md-1 d-flex gap-2">
        <button type="submit" class="btn btn-sm btn-primary">Apply</button>
        <?php if ($anyFilter === true || $filterSort !== ''): ?>
            <a href="<?php echo htmlspecialchars(Site::url('tasks'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm btn-outline-secondary">Clear</a>
        <?php endif; ?>
    </div>
</form>

<?php if ($editId !== null): ?>
    <!-- 📝 Create / Edit Form -->
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="mb-0"><?php echo $editing !== null ? 'Edit Task' : 'New Task'; ?></h5>
        </div>
        <div class="card-body">
            <form method="post" action="<?php echo htmlspecialchars(Site::url('tasks/save'), ENT_QUOTES, 'UTF-8'); ?>">
<p class="small text-muted mb-3"><span class="text-danger" aria-hidden="true">*</span> means the box must be filled in.</p>

                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="taskID" value="<?php echo (int) ($editing['taskID'] ?? 0); ?>">

                <div class="mb-3">
                    <label for="title" class="form-label">Title <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span></label>
                    <input type="text" class="form-control" id="title" name="title" required maxlength="255"
                           value="<?php echo htmlspecialchars($typed('title', (string) ($editing['title'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
                </div>

                <div class="mb-3">
                    <label for="description" class="form-label">Description</label>
                    <textarea class="form-control" id="description" name="description" rows="3"><?php echo htmlspecialchars($typed('description', (string) ($editing['description'] ?? '')), ENT_QUOTES, 'UTF-8'); ?></textarea>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-3">
                        <label for="priority" class="form-label">Priority</label>
                        <select class="form-select" id="priority" name="priority">
                            <?php foreach (['low', 'normal', 'high', 'urgent'] as $p): ?>
                                <option value="<?php echo $p; ?>" <?php echo ($typed('priority', (string) ($editing['priority'] ?? 'normal')) === $p ? 'selected' : ''); ?>>
                                    <?php echo htmlspecialchars(ucfirst($p), ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="dueDate" class="form-label">Due date</label>
                        <input type="date" class="form-control" id="dueDate" name="dueDate"
                               value="<?php echo htmlspecialchars($typed('dueDate', (string) ($editing['dueDate'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <?php if ($isAdmin === true): ?>
                        <div class="col-md-3">
                            <label for="assignedToID" class="form-label">Assign to</label>
                            <select class="form-select" id="assignedToID" name="assignedToID">
                                <option value="">Myself</option>
                                <?php foreach ($users as $u): ?>
                                    <option value="<?php echo (int) $u['userID']; ?>"
                                            <?php echo ((int) $typed('assignedToID', (string) ($editing['assignedToID'] ?? 0)) === (int) $u['userID'] ? 'selected' : ''); ?>>
                                        <?php echo htmlspecialchars($u['fullName'], ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div class="col-md-3">
                        <label for="reminderDate" class="form-label">Reminder</label>
                        <?php
                        // 🕰️ The stored reminder is a reading on the organisation's
                        //    clock (#1041), so it goes back into the box as that
                        //    reading, built in UTC by I18n::wallClockReading() --
                        //    never through strtotime(), which on the morning the
                        //    clocks go forward moved a 01:30 reading to 02:30, so
                        //    pressing Save untouched would have stored the moved
                        //    hour (#777).
                        $reminderShown = $editing !== null ? I18n::wallClockReading($editing['reminderDate'] !== null ? (string) $editing['reminderDate'] : null) : null;
                        ?>
                        <input type="datetime-local" class="form-control" id="reminderDate" name="reminderDate"
                               value="<?php echo htmlspecialchars($typed('reminderDate', $reminderShown !== null ? $reminderShown->format('Y-m-d\TH:i') : ''), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>

                <!-- 🔄 Recurrence -->
                <div class="row g-3 mb-3">
                    <div class="col-md-3">
                        <div class="form-check form-switch mt-4">
                            <?php
                            // 🔢 Was `($editing['isRecurring'] ?? '0') === '1'`. The task is read
                            //    through a prepared statement, which hands this flag back as the
                            //    whole number 1, never the text '1', so the test was always false.
                            //    The box showed unticked on every recurring task, and saving the
                            //    form then stored 0: editing a task quietly switched recurrence
                            //    off. The test now accepts exactly 1 or '1' (a cast would also
                            //    accept true, '01' and 1.5).
                            $taskRecurringFlag = $editing['isRecurring'] ?? null;
                            ?>
                            <input class="form-check-input" type="checkbox" id="isRecurring" name="isRecurring" value="1"
                                   <?php echo ($kept !== null ? (isset($kept['isRecurring']) === true) : ($taskRecurringFlag === 1 || $taskRecurringFlag === '1')) ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="isRecurring">Recurring</label>
                        </div>
                    </div>
                    <div class="col-md-3" data-portal-show-when="isRecurring=1">
                        <label for="recurrenceType" class="form-label">Frequency</label>
                        <select class="form-select" id="recurrenceType" name="recurrenceType">
                            <option value="">—</option>
                            <?php foreach (['daily', 'weekly', 'monthly', 'yearly'] as $rt): ?>
                                <option value="<?php echo $rt; ?>" <?php echo ($typed('recurrenceType', (string) ($editing['recurrenceType'] ?? '')) === $rt ? 'selected' : ''); ?>>
                                    <?php echo htmlspecialchars(ucfirst($rt), ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3" data-portal-show-when="isRecurring=1">
                        <label for="recurrenceInterval" class="form-label">Repeat every (days, weeks, months or years)</label>
                        <input type="number" class="form-control" id="recurrenceInterval" name="recurrenceInterval"
                               min="1" value="<?php echo (int) $typed('recurrenceInterval', (string) ($editing['recurrenceInterval'] ?? 1)); ?>">
                    </div>
                    <div class="col-md-3" data-portal-show-when="isRecurring=1">
                        <label for="recurrenceEndDate" class="form-label">End date</label>
                        <input type="date" class="form-control" id="recurrenceEndDate" name="recurrenceEndDate"
                               value="<?php echo htmlspecialchars($typed('recurrenceEndDate', (string) ($editing['recurrenceEndDate'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>

                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary">
                        <i class="fa-solid fa-floppy-disk me-1"></i><?php echo $editing !== null ? 'Update' : 'Create'; ?>
                    </button>
                    <a href="<?php echo htmlspecialchars(Site::url('tasks'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

<!-- 📋 Task List -->
<?php if (count($tasks) === 0): ?>
    <div class="alert alert-info">
        <i class="fa-solid fa-info-circle me-2" aria-hidden="true"></i>
        <?php if ($anyFilter === true): ?>
            No tasks match those filters.
            <a href="<?php echo htmlspecialchars(Site::url('tasks'), ENT_QUOTES, 'UTF-8'); ?>" class="alert-link">Clear the filters</a>.
        <?php elseif ($showAll === true): ?>
            Nobody has any tasks yet. Use &ldquo;New Task&rdquo; above to add the first one.
        <?php else: ?>
            You have no tasks. Use &ldquo;New Task&rdquo; above to add one.
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="portal-data-list">
        <div class="portal-data-header">
            <div class="col-4">Task</div>
            <div class="col-2">Priority</div>
            <div class="col-2">Due</div>
            <div class="col-2">Status</div>
            <div class="col-2 text-end">Actions</div>
        </div>
        <?php foreach ($tasks as $task): ?>
            <?php
            $prioColors  = ['urgent' => 'danger', 'high' => 'warning', 'normal' => 'secondary', 'low' => 'light'];
            $statusColors = ['pending' => 'secondary', 'in_progress' => 'primary', 'completed' => 'success', 'cancelled' => 'danger'];
            $pColor = $prioColors[$task['priority']] ?? 'secondary';
            $sColor = $statusColors[$task['status']] ?? 'secondary';
            $isOverdue = $task['dueDate'] !== null && $task['dueDate'] < date('Y-m-d') && $task['status'] !== 'completed' && $task['status'] !== 'cancelled';
            ?>
            <div class="portal-data-row <?php echo ($task['status'] === 'completed' ? 'opacity-50' : ''); ?>">
                <div class="col-4">
                    <?php if ((int) $task['isRecurring'] === 1): ?>
                        <i class="fa-solid fa-rotate text-info me-1" title="Recurring" aria-hidden="true"></i><span class="visually-hidden">Recurring task:</span>
                    <?php endif; ?>
                    <strong><?php echo htmlspecialchars($task['title'], ENT_QUOTES, 'UTF-8'); ?></strong>
                    <?php if ($task['assigneeName'] !== null): ?>
                        <br><small class="text-muted"><i class="fa-regular fa-user me-1"></i><?php echo htmlspecialchars($task['assigneeName'], ENT_QUOTES, 'UTF-8'); ?></small>
                    <?php endif; ?>
                </div>
                <div class="col-2">
                    <span class="badge bg-<?php echo $pColor; ?><?php echo ($task['priority'] === 'low' ? ' text-dark' : ''); ?>">
                        <?php echo htmlspecialchars(ucfirst($task['priority']), ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                </div>
                <div class="col-2 small">
                    <?php if ($task['dueDate'] !== null): ?>
                        <span class="<?php echo ($isOverdue === true ? 'text-danger fw-bold' : ''); ?>">
                            <?php echo htmlspecialchars(I18n::formatDate($task['dueDate'], 'short'), ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                        <?php if ($isOverdue === true): ?>
                            <i class="fa-solid fa-exclamation-triangle text-danger ms-1" title="Overdue" aria-hidden="true"></i><span class="visually-hidden">Overdue</span>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="text-muted">—</span>
                    <?php endif; ?>
                </div>
                <div class="col-2">
                    <span class="badge bg-<?php echo $sColor; ?>">
                        <?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $task['status'])), ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                </div>
                <div class="col-2 text-end">
                    <?php if ($task['status'] !== 'completed' && $task['status'] !== 'cancelled'): ?>
                        <form method="post" action="<?php echo htmlspecialchars(Site::url('tasks/complete'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="taskID" value="<?php echo (int) $task['taskID']; ?>">
                            <button type="submit" class="btn btn-sm btn-outline-success" title="Mark as complete" aria-label="Mark &ldquo;<?php echo htmlspecialchars($task['title'], ENT_QUOTES, 'UTF-8'); ?>&rdquo; as complete">
                                <i class="fa-solid fa-check" aria-hidden="true"></i>
                            </button>
                        </form>
                    <?php endif; ?>
                    <a href="<?php echo htmlspecialchars(Site::url('tasks'), ENT_QUOTES, 'UTF-8'); ?>?edit=<?php echo (int) $task['taskID']; ?>" class="btn btn-sm btn-outline-primary" title="Edit task" aria-label="Edit &ldquo;<?php echo htmlspecialchars($task['title'], ENT_QUOTES, 'UTF-8'); ?>&rdquo;">
                        <i class="fa-solid fa-pen" aria-hidden="true"></i>
                    </a>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php
    $paginationPage       = $page;
    $paginationTotalPages = $totalPages;
    $paginationLabel      = 'Tasks';
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'pagination.php';
    ?>
<?php endif; ?>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
