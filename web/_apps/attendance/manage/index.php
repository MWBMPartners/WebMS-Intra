<?php
// Path: public_html/attendance/manage/index.php
/**
 * -----------------------------------------------------------------------------
 * Attendance Tracker — Manage Service Types ⚙️
 * -----------------------------------------------------------------------------
 * Admin page for managing attendance service types. Allows admins to:
 *   - View all service types as a tree, nested to any depth
 *   - Create new service types (top-level, or a class under any type)
 *   - Edit a type: name, description, order, parent, short code, age group, the
 *     "who" split and how a type that has classes is recorded (D-295)
 *   - Move a type up or down among its neighbours
 *   - Deactivate/reactivate service types
 *
 * @package   Portal\Attendance
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.3.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\AttendanceClasses;
use Portal\Core\AttendanceRules;
use Portal\Core\Denominations;
use Portal\Core\Router;
use Portal\Core\Site;

// 📌 Page metadata
$pageTitle   = 'Manage Service Types';
$pageSection = 'attendance';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Attendance' => Site::url('attendance'), 'Manage Types' => ''];

// 🛡️ Admin access check
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

// 📋 Flash message

// 🌐 Multi-site scope
$siteId = Site::id();

// -----------------------------------------------------------------------------
// 📋 Fetch all service types (including inactive, for admin view)
// -----------------------------------------------------------------------------
$allTypes = [];
$stmtTypes = $mysqli->prepare(
    'SELECT st.*, '
    . '(SELECT COUNT(*) FROM tblAttendanceSessions s WHERE s.serviceTypeID = st.serviceTypeID AND s.isDeleted = 0 AND s.siteID = ?) AS sessionCount '
    . 'FROM tblAttendanceServiceTypes st '
    . 'WHERE st.siteID = ? '
    . 'ORDER BY st.sortOrder, st.typeName'
);
if ($stmtTypes !== false) {
    $stmtTypes->bind_param('ii', $siteId, $siteId);
    $stmtTypes->execute();
    $resultTypes = $stmtTypes->get_result();
    while ($r = $resultTypes->fetch_assoc()) {
        $allTypes[] = $r;
    }
    $stmtTypes->close();
}

// 🌳 Build the tree: children of each type in the order they are shown, then flatten it (parents first,
//    each with its depth). A type whose parent is missing is shown at the top; a type met twice ends the walk.
$byParent = [];
$knownIds = [];
foreach ($allTypes as $t) {
    $knownIds[(int) $t['serviceTypeID']] = true;
}
foreach ($allTypes as $t) {
    $pid = $t['parentID'] === null ? 0 : (int) $t['parentID'];
    if ($pid !== 0 && isset($knownIds[$pid]) === false) {
        $pid = 0;
    }
    $byParent[$pid][] = $t;
}
$flat = [];
$seenTypes = [];
$walk = function (int $parentKey, int $depth) use (&$walk, &$flat, &$seenTypes, $byParent): void {
    foreach ($byParent[$parentKey] ?? [] as $t) {
        $id = (int) $t['serviceTypeID'];
        if (isset($seenTypes[$id]) === true || $depth >= AttendanceClasses::TREE_DEPTH) {
            continue;
        }
        $seenTypes[$id] = true;
        $flat[] = ['row' => $t, 'depth' => $depth, 'children' => count($byParent[$id] ?? [])];
        $walk($id, $depth + 1);
    }
};
$walk(0, 0);

$typeMap = AttendanceClasses::typeMap($mysqli, $siteId);

// 📝 What was typed into a form that was refused, to put back (read once)
$kept = $_SESSION['att_types_kept'] ?? null;
unset($_SESSION['att_types_kept']);
$keptForm  = is_array($kept) ? (string) ($kept['form'] ?? '') : '';
$keptId    = is_array($kept) ? (int) ($kept['id'] ?? 0) : 0;
$keptTyped = is_array($kept) && is_array($kept['typed'] ?? null) ? $kept['typed'] : [];

// ➕ "Add a class here" links preselect the parent (only one of this organisation's own types counts)
$wantParent = (int) ($_GET['parent'] ?? 0);
if (isset($typeMap[$wantParent]) === false) {
    $wantParent = 0;
}

$h        = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$saveUrl  = Site::url('attendance/manage/save');
$csrf     = Auth::csrfToken();
$ageNames = ['children' => 'Children', 'youth' => 'Youth', 'adult' => 'Adult'];

// 🔽 A parent drop-down: every type, indented by depth. $excluded are left out (a type cannot sit under itself).
$parentSelect = function (string $name, string $id, ?int $chosen, array $excluded) use ($flat, $h): string {
    $out = '<select name="' . $name . '" id="' . $id . '" class="form-select">'
        . '<option value="">— Top-level type —</option>';
    foreach ($flat as $f) {
        $tid = (int) $f['row']['serviceTypeID'];
        if (in_array($tid, $excluded, true) === true) {
            continue;
        }
        $out .= '<option value="' . $tid . '"' . ($chosen === $tid ? ' selected' : '') . '>'
            . str_repeat('– ', $f['depth']) . $h($f['row']['typeName']) . '</option>';
    }
    return $out . '</select>';
};

// 🎁 The offer to add the missing Sabbath School classes (D-294, D-295): shown only to an organisation
//    that chose a denomination offering them (Adventist). It is a PREVIEW drawn from the one rule
//    (Denominations::preview → AttendanceClasses), so it says what is already there and what would be
//    added, and nothing happens until the button is pressed. With no choice made nothing is shown.
$classOffer = null;
if (Denominations::offersAttendanceClasses($mysqli, $siteId) === true) {
    $p = Denominations::preview($mysqli, $siteId, Denominations::chosen($mysqli, $siteId), 'attendanceClasses');
    if (count($p['missing']) > 0) {
        $classOffer = $p;
    }
}

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- ⚙️ Header -->
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-gear me-2"></i>Manage Service Types</h1>
    <div class="d-flex gap-2 flex-wrap justify-content-end">
        <a href="<?php echo $h(Site::url('attendance')); ?>" class="btn btn-outline-secondary">
            <i class="fa-solid fa-arrow-left me-1"></i> Back
        </a>
        <form method="post" action="<?php echo $h($saveUrl); ?>" class="d-inline">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
            <input type="hidden" name="action" value="add-suggested">
            <button type="submit" class="btn btn-outline-success"
                    title="Adds any of these you do not have yet: Morning Service, Evening Service, Communion Service, Prayer Meeting, Bible Study, Youth Meeting, Children's Service">
                <i class="fa-solid fa-wand-magic-sparkles me-1"></i> Add suggested service types
            </button>
        </form>
        <button class="btn btn-success" data-bs-toggle="collapse" data-bs-target="#createTypeForm">
            <i class="fa-solid fa-plus me-1"></i> Add Type
        </button>
    </div>
</div>

<?php if ($classOffer !== null): ?>
    <!-- 🎁 Offer: add the Sabbath School classes that are missing (preview first, adds only what is missing) -->
    <div class="alert alert-info" data-class-offer>
        <p class="mb-1"><strong><?php echo $h($classOffer['label']); ?></strong></p>
        <p class="mb-1 small"><strong>Already there:</strong>
            <?php echo count($classOffer['present']) > 0 ? $h(implode(', ', $classOffer['present'])) : 'nothing'; ?></p>
        <p class="mb-2 small"><strong>Will be added:</strong> <?php echo $h(implode(', ', $classOffer['missing'])); ?></p>
        <p class="mb-2 small">Nothing you already have is renamed, moved or switched on.</p>
        <form method="post" action="<?php echo $h($saveUrl); ?>" class="d-inline">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
            <input type="hidden" name="action" value="add-classes">
            <button type="submit" class="btn btn-sm btn-primary">Add the missing classes</button>
        </form>
    </div>
<?php endif; ?>

<p class="text-muted">
    Service types can be nested as far as you need: a type such as <em>Sabbath School</em> can hold classes, and a class can hold
    classes of its own. Changes here only change what you are offered from now on; attendance already recorded is never altered.
</p>

<?php
// ➕ The create form is open when it was refused, or when a row's "Add a class here" link asked for it
$createOpen   = ($keptForm === 'create') || $wantParent > 0;
$createParent = $keptForm === 'create' ? ($keptTyped['parentID'] ?? null) : ($wantParent > 0 ? $wantParent : null);
$cv = static fn(string $k, string $fallback = ''): string => $keptForm === 'create' ? (string) ($keptTyped[$k] ?? $fallback) : $fallback;
?>
<!-- ➕ Create service type form (collapsible) -->
<div class="collapse mb-4<?php echo $createOpen ? ' show' : ''; ?>" id="createTypeForm">
    <div class="card">
        <div class="card-header"><h5 class="mb-0">Add New Service Type</h5></div>
        <div class="card-body">
            <form method="post" action="<?php echo $h($saveUrl); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                <input type="hidden" name="action" value="create">

                <div class="row g-3">
                    <div class="col-12 col-md-4">
                        <label for="typeName" class="form-label">Type Name <span class="text-danger">*</span></label>
                        <input type="text" name="typeName" id="typeName" class="form-control" maxlength="150"
                               value="<?php echo $h($cv('typeName')); ?>" placeholder="e.g. Wednesday Bible Study" required>
                    </div>
                    <div class="col-12 col-md-3">
                        <label for="parentID" class="form-label">Sits under <small class="text-muted">(optional)</small></label>
                        <?php echo $parentSelect('parentID', 'parentID', $createParent === null ? null : (int) $createParent, []); ?>
                        <div class="form-text">Leave as top-level for a service. Choose a type to make this a class of it, at any depth.</div>
                    </div>
                    <div class="col-12 col-md-3">
                        <label for="description" class="form-label">Description <small class="text-muted">(optional)</small></label>
                        <input type="text" name="description" id="description" class="form-control" maxlength="500"
                               value="<?php echo $h($cv('description')); ?>" placeholder="Short description">
                    </div>
                    <div class="col-12 col-md-1">
                        <label for="shortCode" class="form-label">Short code</label>
                        <input type="text" name="shortCode" id="shortCode" class="form-control" maxlength="8"
                               value="<?php echo $h($cv('shortCode')); ?>" placeholder="Auto">
                    </div>
                    <div class="col-12 col-md-1">
                        <label for="sortOrder" class="form-label">Order</label>
                        <input type="number" name="sortOrder" id="sortOrder" class="form-control"
                               value="<?php echo $h($cv('sortOrder', '0')); ?>" min="0">
                    </div>
                    <div class="col-12 col-md-4">
                        <label for="ageGroupNew" class="form-label">Age group <small class="text-muted">(classes only)</small></label>
                        <select name="ageGroup" id="ageGroupNew" class="form-select">
                            <option value="">No age group</option>
                            <?php foreach ($ageNames as $k => $label): ?>
                                <option value="<?php echo $h($k); ?>"<?php echo $cv('ageGroup') === $k ? ' selected' : ''; ?>><?php echo $h($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Only used when this sits under another type. It groups classes in reports (for example all the children's classes).</div>
                    </div>
                    <div class="col-12 col-md-4">
                        <label class="form-label d-block">Count by who <small class="text-muted">(classes only)</small></label>
                        <input type="hidden" name="splitWho" value="0">
                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" name="splitWho" id="splitWhoNew" value="1"<?php echo $cv('splitWho') === '1' ? ' checked' : ''; ?>>
                            <label class="form-check-label" for="splitWhoNew">Count children, teachers or leaders, and parents or helpers separately</label>
                        </div>
                        <div class="form-text">Off means one number for the whole class. A class total always adds them all together.</div>
                    </div>
                    <div class="col-12 col-md-4">
                        <label for="recordingModeNew" class="form-label">How it is recorded <small class="text-muted">(types with classes)</small></label>
                        <select name="recordingMode" id="recordingModeNew" class="form-select">
                            <option value="per-class"<?php echo $cv('recordingMode', 'per-class') === 'per-class' ? ' selected' : ''; ?>>A separate session for each class</option>
                            <option value="one-session"<?php echo $cv('recordingMode') === 'one-session' ? ' selected' : ''; ?>>One session, with a count for each class</option>
                        </select>
                        <div class="form-text">Only matters once this type has classes under it.</div>
                    </div>
                </div>

                <div class="mt-3">
                    <button type="submit" class="btn btn-success"><i class="fa-solid fa-plus me-1"></i>Add Type</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- 📋 Service types: the whole tree, parents first, classes indented under them -->
<div class="portal-data-list">
    <div class="portal-data-row portal-data-header d-none d-md-flex">
        <div class="col-md-3">Type Name</div>
        <div class="col-md-2">Description</div>
        <div class="col-md-2">Short code</div>
        <div class="col-md-1 text-center">Order</div>
        <div class="col-md-1 text-center">Sessions</div>
        <div class="col-md-1 text-center">Status</div>
        <div class="col-md-2 text-end">Actions</div>
    </div>

    <?php if (count($flat) === 0): ?>
        <div class="portal-data-row">
            <div class="col-12 text-center text-muted py-3">No service types found.</div>
        </div>
    <?php endif; ?>

    <?php foreach ($flat as $node):
        $t        = $node['row'];
        $tid      = (int) $t['serviceTypeID'];
        $depth    = (int) $node['depth'];
        $isActive = (int) $t['isActive'] === 1;
        $isParent = $node['children'] > 0;
        $facts    = $typeMap[$tid] ?? null;
        $editOpen = $keptForm === 'edit' && $keptId === $tid;
        // What the edit form shows: the refused typing if this row was just refused, else what is stored.
        $ev = static function (string $k, string $stored) use ($editOpen, $keptTyped): string {
            return $editOpen === true && array_key_exists($k, $keptTyped) && $keptTyped[$k] !== null ? (string) $keptTyped[$k] : $stored;
        };
        $editParent = $editOpen === true ? ($keptTyped['parentID'] ?? null) : $t['parentID'];
        $excluded   = array_merge([$tid], AttendanceClasses::descendantIds($typeMap, $tid));
        ?>
        <div class="portal-data-row <?php echo $isActive ? '' : 'opacity-50'; ?>" style="padding-left:<?php echo 0.75 + 1.5 * $depth; ?>rem;" data-type-id="<?php echo $tid; ?>" data-depth="<?php echo $depth; ?>">
            <div class="col-12 col-md-3">
                <span class="d-md-none fw-semibold">Type: </span>
                <?php if ($depth === 0): ?>
                    <strong><i class="fa-solid fa-folder me-1 text-primary"></i><?php echo $h($t['typeName']); ?></strong>
                <?php else: ?>
                    <i class="fa-solid fa-turn-up fa-rotate-90 me-1 text-muted"></i><?php echo $h($t['typeName']); ?>
                <?php endif; ?>
                <div class="small text-muted">
                    <?php if ($isParent): ?>
                        <span class="badge bg-light text-dark border">Classes of this type: <?php echo (int) $node['children']; ?></span>
                        <span class="badge bg-light text-dark border"><?php echo $t['recordingMode'] === 'one-session' ? 'One session, count per class' : 'A session per class'; ?></span>
                    <?php endif; ?>
                    <?php if ($t['parentID'] !== null && $t['ageGroup'] !== null): ?>
                        <span class="badge bg-light text-dark border"><?php echo $h($ageNames[$t['ageGroup']] ?? $t['ageGroup']); ?></span>
                    <?php endif; ?>
                    <?php if ($t['parentID'] !== null && (int) $t['splitWho'] === 1): ?>
                        <span class="badge bg-light text-dark border">Counted by who</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-12 col-md-2">
                <span class="d-md-none fw-semibold">Description: </span>
                <small><?php echo $h($t['description'] ?? '—'); ?></small>
            </div>
            <div class="col-12 col-md-2">
                <span class="d-md-none fw-semibold">Short code: </span>
                <form method="post" action="<?php echo $h($saveUrl); ?>" class="d-flex gap-1">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                    <input type="hidden" name="action" value="set-code">
                    <input type="hidden" name="serviceTypeID" value="<?php echo $tid; ?>">
                    <input type="text" name="shortCode" class="form-control form-control-sm" maxlength="8"
                           aria-label="Short code for <?php echo $h($t['typeName']); ?>"
                           value="<?php echo $h((string) ($t['shortCode'] ?? '')); ?>"
                           placeholder="<?php echo $h(AttendanceRules::workedOutCode((string) $t['typeName'])); ?>">
                    <button type="submit" class="btn btn-sm btn-outline-primary" title="Save the short code (empty = work it out from the name)"><i class="fa-solid fa-check"></i></button>
                </form>
            </div>
            <div class="col-12 col-md-1 text-md-center">
                <span class="d-md-none fw-semibold">Order: </span>
                <?php echo (int) $t['sortOrder']; ?>
            </div>
            <div class="col-12 col-md-1 text-md-center">
                <span class="d-md-none fw-semibold">Sessions: </span>
                <span class="badge bg-info"><?php echo (int) $t['sessionCount']; ?></span>
            </div>
            <div class="col-12 col-md-1 text-md-center">
                <span class="d-md-none fw-semibold">Status: </span>
                <?php if ($isActive): ?>
                    <span class="badge bg-success">Active</span>
                <?php else: ?>
                    <span class="badge bg-secondary">Inactive</span>
                <?php endif; ?>
            </div>
            <div class="col-12 col-md-2 text-md-end mt-2 mt-md-0 d-flex gap-1 justify-content-md-end flex-wrap">
                <?php foreach (['up' => 'Move up', 'down' => 'Move down'] as $dir => $dirTitle): ?>
                    <form method="post" action="<?php echo $h($saveUrl); ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                        <input type="hidden" name="action" value="move">
                        <input type="hidden" name="direction" value="<?php echo $dir; ?>">
                        <input type="hidden" name="serviceTypeID" value="<?php echo $tid; ?>">
                        <button type="submit" class="btn btn-sm btn-outline-secondary" title="<?php echo $h($dirTitle); ?>" aria-label="<?php echo $h($dirTitle . ': ' . $t['typeName']); ?>">
                            <i class="fa-solid fa-arrow-<?php echo $dir; ?>"></i>
                        </button>
                    </form>
                <?php endforeach; ?>
                <a href="<?php echo $h(Site::url('attendance/manage') . '?parent=' . $tid); ?>" class="btn btn-sm btn-outline-success" title="Add a class under this type" aria-label="Add a class under <?php echo $h($t['typeName']); ?>">
                    <i class="fa-solid fa-plus"></i>
                </a>
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#editType<?php echo $tid; ?>" title="Edit" aria-label="Edit <?php echo $h($t['typeName']); ?>">
                    <i class="fa-solid fa-pen"></i>
                </button>
                <form method="post" action="<?php echo $h($saveUrl); ?>" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="serviceTypeID" value="<?php echo $tid; ?>">
                    <button type="submit" class="btn btn-sm btn-outline-<?php echo $isActive ? 'warning' : 'success'; ?>"
                            title="<?php echo $isActive ? 'Switch off' : 'Switch on'; ?>"
                            aria-label="<?php echo $isActive ? 'Switch off' : 'Switch on'; ?>: <?php echo $h($t['typeName']); ?>">
                        <i class="fa-solid fa-<?php echo $isActive ? 'eye-slash' : 'eye'; ?>"></i>
                    </button>
                </form>
            </div>
        </div>

        <!-- ✏️ Edit form for this type -->
        <div class="collapse<?php echo $editOpen ? ' show' : ''; ?>" id="editType<?php echo $tid; ?>">
            <div class="portal-data-row bg-light" style="padding-left:<?php echo 0.75 + 1.5 * $depth; ?>rem;">
                <form method="post" action="<?php echo $h($saveUrl); ?>" class="w-100">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                    <input type="hidden" name="action" value="edit">
                    <input type="hidden" name="serviceTypeID" value="<?php echo $tid; ?>">
                    <div class="row g-3">
                        <div class="col-12 col-md-4">
                            <label for="en<?php echo $tid; ?>" class="form-label">Name</label>
                            <input type="text" name="typeName" id="en<?php echo $tid; ?>" class="form-control" maxlength="150" required
                                   value="<?php echo $h($ev('typeName', (string) $t['typeName'])); ?>">
                            <div class="form-text">Renaming changes how it is shown everywhere; old records keep their meaning.<?php if (AttendanceRules::typeNeedsNote((string) $t['typeSlug']) === true): ?> This is the type marked as "Other", so it needs a note on every record even if you rename it.<?php endif; ?></div>
                        </div>
                        <div class="col-12 col-md-4">
                            <label for="ep<?php echo $tid; ?>" class="form-label">Sits under</label>
                            <?php echo $parentSelect('parentID', 'ep' . $tid, $editParent === null ? null : (int) $editParent, $excluded); ?>
                            <div class="form-text">A type that already has attendance recorded (or a class that does) cannot be moved to a different parent, because past totals would change.</div>
                        </div>
                        <div class="col-12 col-md-3">
                            <label for="ed<?php echo $tid; ?>" class="form-label">Description</label>
                            <input type="text" name="description" id="ed<?php echo $tid; ?>" class="form-control" maxlength="500"
                                   value="<?php echo $h($ev('description', (string) ($t['description'] ?? ''))); ?>">
                        </div>
                        <div class="col-6 col-md-1">
                            <label for="eo<?php echo $tid; ?>" class="form-label">Order</label>
                            <input type="number" name="sortOrder" id="eo<?php echo $tid; ?>" class="form-control" min="0"
                                   value="<?php echo $h($ev('sortOrder', (string) (int) $t['sortOrder'])); ?>">
                        </div>
                        <div class="col-6 col-md-2">
                            <label for="ec<?php echo $tid; ?>" class="form-label">Short code</label>
                            <input type="text" name="shortCode" id="ec<?php echo $tid; ?>" class="form-control" maxlength="8"
                                   value="<?php echo $h($ev('shortCode', (string) ($t['shortCode'] ?? ''))); ?>"
                                   placeholder="<?php echo $h(AttendanceRules::workedOutCode((string) $t['typeName'])); ?>">
                        </div>
                        <?php if ($t['parentID'] !== null): ?>
                            <div class="col-12 col-md-3">
                                <label for="ea<?php echo $tid; ?>" class="form-label">Age group</label>
                                <select name="ageGroup" id="ea<?php echo $tid; ?>" class="form-select">
                                    <?php $ageNow = $ev('ageGroup', (string) ($t['ageGroup'] ?? '')); ?>
                                    <option value="">No age group</option>
                                    <?php foreach ($ageNames as $k => $label): ?>
                                        <option value="<?php echo $h($k); ?>"<?php echo $ageNow === $k ? ' selected' : ''; ?>><?php echo $h($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">Groups classes in reports (for example all the children's classes).</div>
                            </div>
                            <div class="col-12 col-md-4">
                                <label class="form-label d-block">Count by who</label>
                                <input type="hidden" name="splitWho" value="0">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" name="splitWho" id="es<?php echo $tid; ?>" value="1"<?php echo $ev('splitWho', (string) (int) $t['splitWho']) === '1' ? ' checked' : ''; ?>>
                                    <label class="form-check-label" for="es<?php echo $tid; ?>">Count children, teachers or leaders, and parents or helpers separately</label>
                                </div>
                                <div class="form-text">Switching this off does not change counts already recorded.</div>
                            </div>
                        <?php endif; ?>
                        <?php if ($isParent): ?>
                            <div class="col-12 col-md-5">
                                <label for="er<?php echo $tid; ?>" class="form-label">How attendance for its classes is recorded</label>
                                <?php $modeNow = $ev('recordingMode', (string) $t['recordingMode']); ?>
                                <select name="recordingMode" id="er<?php echo $tid; ?>" class="form-select">
                                    <option value="per-class"<?php echo $modeNow === 'per-class' ? ' selected' : ''; ?>>A separate session for each class</option>
                                    <option value="one-session"<?php echo $modeNow === 'one-session' ? ' selected' : ''; ?>>One session, with a count for each class</option>
                                </select>
                                <div class="form-text">Only changes what the recording form offers next time. Records already made open, edit and report as they were made.</div>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="mt-3">
                        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1"></i>Save changes</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
