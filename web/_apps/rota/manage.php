<?php
// Path: public_html/rota/manage.php
/**
 * Rota — Admin scheduler view. Lists upcoming slots + form to add new.
 *
 * @package   Portal\Rota
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/256
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\RotaSwaps;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    exit();
}

$db     = App::db();
$siteId = Site::id();

// Fetch role types + upcoming slots + users for the assignee dropdown
$roleTypes = [];
$rtStmt = $db->prepare('SELECT roleTypeID, name, colorHex FROM tblRotaRoleType WHERE siteID = ? AND isActive = 1 ORDER BY name');
if ($rtStmt !== false) {
    $rtStmt->bind_param('i', $siteId);
    $rtStmt->execute();
    $rs = $rtStmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $roleTypes[] = $r;
    }
    $rs->free();
}

// Users for the assignee dropdown — scoped to this site's membership
// (mirrors leadership/assign.php's user dropdown).
$users = [];
$uStmt = $db->prepare(
    'SELECT u.userID, u.fullName FROM tblUsers u '
    . 'INNER JOIN tblUserSites us ON us.userID = u.userID AND us.siteID = ? AND us.isActive = 1 '
    . 'WHERE u.isActive = 1 ORDER BY u.fullName'
);
if ($uStmt !== false) {
    $uStmt->bind_param('i', $siteId);
    $uStmt->execute();
    $rs = $uStmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $users[] = $r;
    }
    $uStmt->close();
}

// 🕰️ Upcoming on the ORGANISATION's calendar, never the database server's
//    `CURDATE()` (#987): the same rule, and the same reasons, as the Duty
//    Roster itself (`rota/index.php` explains them). The twelve weeks are
//    added to a bare date in UTC, which has no clock changes.
$fromDate = RotaSwaps::today($siteId);
$endDate  = (new \DateTimeImmutable($fromDate, new \DateTimeZone('UTC')))->modify('+12 weeks')->format('Y-m-d');
$slots = [];
$stmt = $db->prepare(
    'SELECT `s`.`slotID`, `s`.`slotDate`, `s`.`startTime`, `s`.`endTime`, `s`.`notes`, `s`.`assignedToID`, '
    . '       `r`.`name` AS `roleName`, `r`.`colorHex`, `u`.`fullName` AS `assigneeName` '
    . 'FROM `tblRotaSlot` `s` '
    . 'JOIN `tblRotaRoleType` `r` ON `r`.`roleTypeID` = `s`.`roleTypeID` '
    . 'LEFT JOIN `tblUsers` `u` ON `u`.`userID` = `s`.`assignedToID` '
    . 'WHERE `s`.`siteID` = ? AND `s`.`slotDate` >= ? AND `s`.`slotDate` <= ? '
    . 'ORDER BY `s`.`slotDate`, `r`.`name`'
);
if ($stmt !== false) {
    $stmt->bind_param('iss', $siteId, $fromDate, $endDate);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $slots[] = $r;
    }
    $stmt->close();
}

// ✏️ The duty being edited, if `?edit=` names one of this organisation's. Read
//    on its own rather than out of $slots, which holds twelve weeks only.
$editing = null;
$editId  = is_string($_GET['edit'] ?? null) === true ? (int) $_GET['edit'] : 0;
if ($editId > 0) {
    $eStmt = $db->prepare(
        'SELECT `s`.`slotID`, `s`.`roleTypeID`, `s`.`slotDate`, `s`.`startTime`, `s`.`endTime`, `s`.`assignedToID`, `s`.`notes`, '
        . '       `r`.`name` AS `roleName`, `r`.`isActive` AS `roleActive`, `u`.`fullName` AS `assigneeName` '
        . 'FROM `tblRotaSlot` `s` JOIN `tblRotaRoleType` `r` ON `r`.`roleTypeID` = `s`.`roleTypeID` '
        . 'LEFT JOIN `tblUsers` `u` ON `u`.`userID` = `s`.`assignedToID` '
        . 'WHERE `s`.`slotID` = ? AND `s`.`siteID` = ?'
    );
    $eStmt->bind_param('ii', $editId, $siteId);
    $eStmt->execute();
    $editing = $eStmt->get_result()->fetch_assoc();
    $eStmt->close();
}
$editRoles = $roleTypes;
$editUsers = $users;
if ($editing !== null) {
    // What the duty already has stays choosable, even a retired role or a
    // person who has left, or saving an unrelated change would alter it.
    if ((int) $editing['roleActive'] !== 1) {
        $editRoles[] = ['roleTypeID' => $editing['roleTypeID'], 'name' => $editing['roleName'] . ' (retired)'];
    }
    if ($editing['assignedToID'] !== null
        && in_array((int) $editing['assignedToID'], array_map(static fn (array $u): int => (int) $u['userID'], $users), true) === false) {
        $editUsers[] = ['userID' => $editing['assignedToID'], 'fullName' => (string) ($editing['assigneeName'] ?? '')];
    }
}

// 💬 What slot-save.php had to say, shown once.
$rotaFlash = $_SESSION['rota_manage_flash'] ?? null;
unset($_SESSION['rota_manage_flash']);

$pageTitle   = 'Manage Rota';
$pageSection = 'rota';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Duty Roster' => Site::url('rota'), 'Manage' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$csrf = Auth::csrfToken();
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-screwdriver-wrench me-2"></i>Manage Rota</h1>
        <p class="text-secondary mb-0">Add, edit, and assign duties for the next 12 weeks.</p>
    </div>
    <div>
        <a href="<?php echo htmlspecialchars(Site::url('rota/role-types'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm me-1">Role types</a>
        <?php /* The swap request limits (#989, D-171) live on the shared Member limits page. */ ?>
        <a href="<?php echo htmlspecialchars(Site::url('admin/settings/member-limits'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm me-1">Swap request limits</a>
        <a href="<?php echo htmlspecialchars(Site::url('rota'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm">&larr; Roster</a>
    </div>
</div>

<?php if (is_array($rotaFlash) === true): ?>
    <div class="alert alert-<?php echo htmlspecialchars((string) $rotaFlash['type'], ENT_QUOTES, 'UTF-8'); ?>" role="status"><?php echo htmlspecialchars((string) $rotaFlash['message'], ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<?php if ($editing !== null): ?>
    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h5"><i class="fa-solid fa-pen me-1"></i>Edit duty</h2>
            <form method="post" action="<?php echo htmlspecialchars(Site::url('rota/slot-save'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="slotID" value="<?php echo (int) $editing['slotID']; ?>">
                <div class="col-md-3">
                    <label class="form-label small" for="edit-roleTypeID">Role</label>
                    <select name="roleTypeID" id="edit-roleTypeID" class="form-select form-select-sm" required>
                        <?php foreach ($editRoles as $rt): ?>
                            <option value="<?php echo (int) $rt['roleTypeID']; ?>"<?php echo (int) $rt['roleTypeID'] === (int) $editing['roleTypeID'] ? ' selected' : ''; ?>><?php echo htmlspecialchars((string) $rt['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small" for="edit-slotDate">Date</label>
                    <input type="date" name="slotDate" id="edit-slotDate" class="form-control form-control-sm" required value="<?php echo htmlspecialchars((string) $editing['slotDate'], ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label small" for="edit-startTime">Start (optional)</label>
                    <input type="time" name="startTime" id="edit-startTime" class="form-control form-control-sm" value="<?php echo htmlspecialchars(substr((string) ($editing['startTime'] ?? ''), 0, 5), ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label small" for="edit-endTime">End (optional)</label>
                    <input type="time" name="endTime" id="edit-endTime" class="form-control form-control-sm" value="<?php echo htmlspecialchars(substr((string) ($editing['endTime'] ?? ''), 0, 5), ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label small" for="edit-assignedToID">Assign to (optional)</label>
                    <select name="assignedToID" id="edit-assignedToID" class="form-select form-select-sm">
                        <option value="">— Unfilled —</option>
                        <?php foreach ($editUsers as $u): ?>
                            <option value="<?php echo (int) $u['userID']; ?>"<?php echo $editing['assignedToID'] !== null && (int) $u['userID'] === (int) $editing['assignedToID'] ? ' selected' : ''; ?>><?php echo htmlspecialchars((string) $u['fullName'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12">
                    <label class="form-label small" for="edit-notes">Notes (optional)</label>
                    <input type="text" name="notes" id="edit-notes" class="form-control form-control-sm" maxlength="500" value="<?php echo htmlspecialchars((string) ($editing['notes'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="col-12 small text-muted">Giving the duty to somebody else cancels any swap request still waiting on it.</div>
                <div class="col-12">
                    <button type="submit" class="btn btn-primary btn-sm">Save duty</button>
                    <a class="btn btn-outline-secondary btn-sm" href="<?php echo htmlspecialchars(Site::url('rota/manage'), ENT_QUOTES, 'UTF-8'); ?>">Cancel</a>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php if (count($roleTypes) === 0): ?>
    <div class="alert alert-info">
        Define role types first → <a href="<?php echo htmlspecialchars(Site::url('rota/role-types'), ENT_QUOTES, 'UTF-8'); ?>">/rota/role-types</a>.
    </div>
<?php else: ?>
    <div class="card mb-4">
        <div class="card-body">
            <h2 class="h5"><i class="fa-solid fa-plus me-1"></i>Add slot</h2>
            <form method="post" action="<?php echo htmlspecialchars(Site::url('rota/slot-save'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="col-md-3">
                    <label class="form-label small">Role</label>
                    <select name="roleTypeID" id="add-roleTypeID" class="form-select form-select-sm" required>
                        <?php foreach ($roleTypes as $rt): ?>
                            <option value="<?php echo (int) $rt['roleTypeID']; ?>"><?php echo htmlspecialchars((string) $rt['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small">Date</label>
                    <input type="date" name="slotDate" class="form-control form-control-sm" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label small">Start (optional)</label>
                    <input type="time" name="startTime" class="form-control form-control-sm">
                </div>
                <div class="col-md-2">
                    <label class="form-label small">End (optional)</label>
                    <input type="time" name="endTime" class="form-control form-control-sm">
                </div>
                <div class="col-md-3">
                    <label class="form-label small">Assign to (optional)</label>
                    <select name="assignedToID" class="form-select form-select-sm">
                        <option value="">— Unfilled —</option>
                        <?php foreach ($users as $u): ?>
                            <option value="<?php echo (int) $u['userID']; ?>"><?php echo htmlspecialchars((string) $u['fullName'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12">
                    <label class="form-label small">Notes (optional)</label>
                    <input type="text" name="notes" class="form-control form-control-sm" maxlength="500">
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-primary btn-sm">Add slot</button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <h2 class="h5">Upcoming slots</h2>
        <?php if (count($slots) === 0): ?>
            <p class="text-muted mb-0">No slots yet.</p>
        <?php else: ?>
            <div class="portal-data-list">
                <?php foreach ($slots as $s): ?>
                    <div class="row py-2 align-items-center border-bottom">
                        <div class="col-md-2"><strong><?php echo htmlspecialchars((string) $s['slotDate'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                        <div class="col-md-2"><span class="badge" style="background:<?php echo htmlspecialchars((string) $s['colorHex'], ENT_QUOTES, 'UTF-8'); ?>;color:#fff;"><?php echo htmlspecialchars((string) $s['roleName'], ENT_QUOTES, 'UTF-8'); ?></span></div>
                        <div class="col-md-2 text-muted small">
                            <?php echo $s['startTime'] !== null ? htmlspecialchars(substr((string) $s['startTime'], 0, 5), ENT_QUOTES, 'UTF-8') : 'All day'; ?>
                        </div>
                        <div class="col-md-3">
                            <?php if ($s['assignedToID'] === null): ?>
                                <span class="text-warning">Unfilled</span>
                            <?php else: ?>
                                <?php echo htmlspecialchars((string) ($s['assigneeName'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-3 text-md-end">
                            <a class="btn btn-outline-secondary btn-sm" href="<?php echo htmlspecialchars(Site::url('rota/manage') . '?edit=' . (int) $s['slotID'], ENT_QUOTES, 'UTF-8'); ?>">Edit</a>
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('rota/slot-save'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="delete" value="<?php echo (int) $s['slotID']; ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm"
                                        data-confirm="Delete this duty slot?" data-confirm-destructive="true">Delete</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
