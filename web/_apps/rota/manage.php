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
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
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
                        <div class="col-md-3 text-end">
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
