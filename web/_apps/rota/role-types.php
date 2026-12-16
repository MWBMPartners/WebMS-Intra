<?php
// Path: public_html/rota/role-types.php
/**
 * Rota — Role type CRUD (admin).
 *
 * @package   Portal\Rota
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/256
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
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
$flash  = '';
$flashType = 'info';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::verifyCsrf($_POST['csrf_token'] ?? '') === true) {
    // 🛡️ A request chooses the TYPE of what it sends as well as the value
    //    (#509), so every posted scalar is taken only when it is text.
    $text = static function (string $key, string $fallback): string {
        $value = $_POST[$key] ?? $fallback;
        return is_string($value) === true ? trim($value) : $fallback;
    };
    $action = $text('action', 'create');
    $id     = (int) $text('roleTypeID', '0');
    try {
        if ($action === 'delete') {
            // 🗑️ NEVER DELETE A ROLE TYPE THAT DUTIES USE. `tblRotaSlot.roleTypeID`
            //    is ON DELETE CASCADE, and so is `tblRotaSwapRequest.slotID`, so
            //    one DELETE here used to wipe every duty of the role, past and
            //    future, and every swap request on them. A role that is no longer
            //    needed is RETIRED instead (`isActive = 0`), which keeps them all.
            //
            //    The role's own row is locked before the duties are counted. A
            //    duty being added at the same moment needs a shared lock on that
            //    row for its foreign key, so it waits until this transaction ends
            //    and cannot slip in between the count and the delete.
            $db->begin_transaction();
            try {
                $lock = $db->prepare('SELECT `roleTypeID` FROM `tblRotaRoleType` WHERE `roleTypeID` = ? AND `siteID` = ? FOR UPDATE');
                $lock->bind_param('ii', $id, $siteId);
                $lock->execute();
                $found = $lock->get_result()->fetch_assoc() !== null;
                $lock->close();
                $used = 0;
                if ($found === true) {
                    $count = $db->prepare('SELECT COUNT(*) AS `n` FROM `tblRotaSlot` WHERE `roleTypeID` = ?');
                    $count->bind_param('i', $id);
                    $count->execute();
                    $used = (int) ($count->get_result()->fetch_assoc()['n'] ?? 0);
                    $count->close();
                }
                if ($found === false) {
                    $db->rollback();
                    $flash = 'That role type no longer exists.';
                    $flashType = 'warning';
                } elseif ($used > 0) {
                    $db->rollback();
                    $flash = 'This role type is used by ' . $used . ($used === 1 ? ' duty' : ' duties')
                        . ' (past or future), so it cannot be deleted without losing them. Retire it instead: '
                        . 'it stops being offered for new duties and everything already recorded stays.';
                    $flashType = 'warning';
                } else {
                    $del = $db->prepare('DELETE FROM `tblRotaRoleType` WHERE `roleTypeID` = ? AND `siteID` = ?');
                    $del->bind_param('ii', $id, $siteId);
                    $del->execute();
                    $del->close();
                    $db->commit();
                    $flash = 'Role type deleted.';
                    $flashType = 'success';
                }
            } catch (\Throwable $inner) {
                $db->rollback();
                throw $inner;
            }
        } elseif ($action === 'retire' || $action === 'restore') {
            $active = $action === 'restore' ? 1 : 0;
            $stmt = $db->prepare('UPDATE `tblRotaRoleType` SET `isActive` = ? WHERE `roleTypeID` = ? AND `siteID` = ?');
            $stmt->bind_param('iii', $active, $id, $siteId);
            $stmt->execute();
            $stmt->close();
            $flash = $active === 1
                ? 'Role type brought back. It can be chosen for new duties again.'
                : 'Role type retired. It is no longer offered for new duties; duties that already use it stay.';
            $flashType = 'success';
        } else {
            $name = $text('name', '');
            $desc = $text('description', '');
            $hex  = $text('colorHex', '#5e6ad2');
            if ($name === '') {
                throw new \RuntimeException('Name required.');
            }
            if (preg_match('/^#[0-9A-Fa-f]{6}$/', $hex) !== 1) {
                $hex = '#5e6ad2';
            }
            // A name that belongs to a retired role would otherwise be "saved"
            // by the upsert below while staying retired, so the administrator
            // would be told it worked and still not find it under Add slot.
            $chk = $db->prepare('SELECT `isActive` FROM `tblRotaRoleType` WHERE `siteID` = ? AND `name` = ?');
            $chk->bind_param('is', $siteId, $name);
            $chk->execute();
            $existing = $chk->get_result()->fetch_assoc();
            $chk->close();
            if ($existing !== null && (int) $existing['isActive'] === 0) {
                $flash = 'A retired role type already has that name. Press "Bring back" beside it instead.';
                $flashType = 'warning';
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO `tblRotaRoleType` (`siteID`, `name`, `description`, `colorHex`) VALUES (?, ?, ?, ?) '
                    . 'ON DUPLICATE KEY UPDATE `description` = VALUES(`description`), `colorHex` = VALUES(`colorHex`)'
                );
                $stmt->bind_param('isss', $siteId, $name, $desc, $hex);
                $stmt->execute();
                $stmt->close();
                $flash = 'Role type saved.';
                $flashType = 'success';
            }
        }
    } catch (\RuntimeException $e) {
        // Only this page's own sentence is shown; a database fault's words are
        // logged and never printed.
        if ($e instanceof \mysqli_sql_exception) {
            \Portal\Core\Logger::errorPlatform('Rota', 'Warning', 'ROLE_TYPE_SAVE', \Portal\Core\Logger::withoutAddresses($e->getMessage()), '');
            $flash = 'That could not be saved. Nothing was changed.';
        } else {
            $flash = $e->getMessage();
        }
        $flashType = 'danger';
    }
}

$rows = [];
$rtStmt = $db->prepare('SELECT `roleTypeID`, `name`, `description`, `colorHex`, `isActive` FROM `tblRotaRoleType` WHERE `siteID` = ? ORDER BY `isActive` DESC, `name`');
if ($rtStmt !== false) {
    $rtStmt->bind_param('i', $siteId);
    $rtStmt->execute();
    $rs = $rtStmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $rows[] = $r;
    }
    $rs->free();
}

$pageTitle   = 'Rota Role Types';
$pageSection = 'rota';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Duty Roster' => Site::url('rota'), 'Manage' => Site::url('rota/manage'), 'Role Types' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$csrf = Auth::csrfToken();
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-tags me-2"></i>Role Types</h1>
        <p class="text-muted mb-0">Define the duties members can be scheduled for.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('rota/manage'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm">&larr; Manage</a>
</div>

<?php if ($flash !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flash, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Add / update role type</h2>
        <form method="post" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="col-md-4"><label class="form-label small">Name</label><input type="text" name="name" class="form-control form-control-sm" required maxlength="100"></div>
            <div class="col-md-5"><label class="form-label small">Description (optional)</label><input type="text" name="description" class="form-control form-control-sm" maxlength="255"></div>
            <div class="col-md-2"><label class="form-label small">Colour</label><input type="color" name="colorHex" class="form-control form-control-color form-control-sm" value="#5e6ad2"></div>
            <div class="col-md-1 d-flex align-items-end"><button type="submit" class="btn btn-primary btn-sm">Save</button></div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <h2 class="h5">Existing</h2>
        <?php if (count($rows) === 0): ?>
            <p class="text-muted mb-0">No role types yet.</p>
        <?php else: ?>
            <div class="portal-data-list">
                <?php foreach ($rows as $r): ?>
                    <div class="row py-2 align-items-center border-bottom">
                        <div class="col-md-1"><span class="badge" style="background:<?php echo htmlspecialchars((string) $r['colorHex'], ENT_QUOTES, 'UTF-8'); ?>;color:#fff;">&nbsp;&nbsp;</span></div>
                        <div class="col-md-3"><strong><?php echo htmlspecialchars((string) $r['name'], ENT_QUOTES, 'UTF-8'); ?></strong><?php if ((int) $r['isActive'] !== 1): ?> <span class="badge text-bg-secondary">Retired</span><?php endif; ?></div>
                        <div class="col-md-5 small text-muted"><?php echo htmlspecialchars((string) ($r['description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-md-3 text-md-end">
                            <?php $retired = (int) $r['isActive'] !== 1; ?>
                            <form method="post" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="<?php echo $retired === true ? 'restore' : 'retire'; ?>">
                                <input type="hidden" name="roleTypeID" value="<?php echo (int) $r['roleTypeID']; ?>">
                                <button type="submit" class="btn btn-outline-secondary btn-sm"><?php echo $retired === true ? 'Bring back' : 'Retire'; ?></button>
                            </form>
                            <form method="post" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="roleTypeID" value="<?php echo (int) $r['roleTypeID']; ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm"
                                        data-confirm="Delete role type '<?php echo htmlspecialchars((string) $r['name'], ENT_QUOTES, 'UTF-8'); ?>'? Only a role type that no duty uses can be deleted." data-confirm-destructive="true">Delete</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
