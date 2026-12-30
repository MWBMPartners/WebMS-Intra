<?php
// Path: public_html/announcements/manage.php
/**
 * -----------------------------------------------------------------------------
 * Announcements — Admin Management
 * -----------------------------------------------------------------------------
 * Lists all announcements (including drafts) for admin editing. Shows create/edit
 * form when ?edit= parameter is present.
 *
 * When `workflows.announcements.enabled` is on (#443), the Published
 * checkbox is relabelled to make the approval step visible, and any
 * unpublished row with a running approval instance gets an "Awaiting
 * approval" badge linking to /approvals.
 *
 * @package   Portal\Announcements
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.9.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/89
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/443
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\AnnouncementMail;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\I18n;
use Portal\Core\Settings;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

// 🛡️ Admin only
if (App::isAdmin() !== true) {
    $_SESSION['flash_msg']  = 'You do not have permission to manage announcements.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('announcements'));
    exit();
}

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

// 🔍 Editing mode?
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : null;
$editing = null;

if ($editId !== null && $editId > 0) {
    $eStmt = $mysqli->prepare(
        'SELECT * FROM tblAnnouncements WHERE announcementID = ? AND siteID = ? AND isDeleted = 0 LIMIT 1'
    );
    if ($eStmt !== false) {
        $eStmt->bind_param('ii', $editId, $siteId);
        $eStmt->execute();
        $editing = $eStmt->get_result()->fetch_assoc();
        $eStmt->close();
    }
}

// 📝 A refused save left the typed title and body in the session (save.php).
//    Taken out here, so it is drawn once, and only into the form it came from.
$draft = is_array($_SESSION['announcement_draft'] ?? null) === true ? $_SESSION['announcement_draft'] : null;
unset($_SESSION['announcement_draft']);
$formTitle = (string) ($editing['title'] ?? '');
$formBody  = (string) ($editing['body'] ?? '');
if ($draft !== null && $editId !== null && (int) ($draft['id'] ?? -1) === $editId) {
    $formTitle = (string) ($draft['title'] ?? '');
    $formBody  = (string) ($draft['body'] ?? '');
}

// ✉️ The e-mail tick (#1224). Once it has been queued and nothing is waiting,
//    the box is not drawn: it cannot be taken back or sent again, so the page
//    says what happened. While messages wait, the box stays, to stop them.
$alreadyEmailed = ($editing['emailedAt'] ?? null) !== null;
$stillWaiting   = $alreadyEmailed === true ? AnnouncementMail::waitingCount($mysqli, (int) $editing['announcementID']) : 0;
$formEmail      = (int) ($editing['emailMembers'] ?? 0) === 1;
if ($draft !== null && $editId !== null && (int) ($draft['id'] ?? -1) === $editId) {
    $formEmail = ($draft['email'] ?? false) === true;
}
$emailState = $editing !== null ? AnnouncementMail::stateWords($mysqli, $editing) : '';
$emailReach = $editId !== null && $alreadyEmailed === false ? count(AnnouncementMail::recipients($mysqli, $siteId)) : 0;

// 📌 Page metadata
$pageTitle   = ($editId === 0 || $editId === null) && $editing === null
    ? ($editId === 0 ? 'New Announcement' : 'Manage Announcements')
    : 'Edit Announcement';
$pageSection = 'announcements';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Announcements' => Site::url('announcements'), 'Manage' => ''];

// 📋 Fetch all announcements for listing
$announcements = [];
$stmt = $mysqli->prepare(
    'SELECT a.*, u.fullName AS authorName FROM tblAnnouncements a '
    . 'LEFT JOIN tblUsers u ON u.userID = a.createdByID '
    . 'WHERE a.siteID = ? AND a.isDeleted = 0 '
    . 'ORDER BY a.isPinned DESC, a.createdAt DESC'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $announcements[] = $row;
    }
    $stmt->close();
}

// 🚦 Workflow gate (#443) — relabels the Published checkbox and surfaces
// an "Awaiting approval" badge on unpublished rows with a running instance.
$workflowGate = (Settings::get('workflows.announcements.enabled', 'false') === 'true');
$pendingInstanceIds = [];
if ($workflowGate === true && count($announcements) > 0) {
    $ids = array_map(static fn (array $a): int => (int) $a['announcementID'], $announcements);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $tableName = 'tblAnnouncements';
    $pStmt = $mysqli->prepare(
        "SELECT recordID FROM tblWorkflowInstances WHERE tableName = ? AND recordID IN ({$placeholders}) AND status IN ('pending','in_progress')"
    );
    if ($pStmt !== false) {
        $pStmt->bind_param('s' . str_repeat('i', count($ids)), $tableName, ...$ids);
        $pStmt->execute();
        $pResult = $pStmt->get_result();
        while ($pRow = $pResult->fetch_assoc()) {
            $pendingInstanceIds[(int) $pRow['recordID']] = true;
        }
        $pStmt->close();
    }
}

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- 📢 Announcement Management -->
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-bullhorn me-2"></i>Manage Announcements</h1>
    <a href="<?php echo htmlspecialchars(Site::url('announcements/manage'), ENT_QUOTES, 'UTF-8'); ?>?edit=0" class="btn btn-primary">
        <i class="fa-solid fa-plus me-1"></i>New Announcement
    </a>
</div>

<?php if ($editId !== null): ?>
    <!-- 📝 Create / Edit Form -->
    <div class="card mb-4">
        <div class="card-header">
            <h5 class="mb-0"><?php echo $editing !== null ? 'Edit' : 'New'; ?> Announcement</h5>
        </div>
        <div class="card-body">
            <form method="post" action="<?php echo htmlspecialchars(Site::url('announcements/save'), ENT_QUOTES, 'UTF-8'); ?>"
                  data-portal-draft="announcement-<?php echo (int) $siteId; ?>-<?php echo (int) ($editing['announcementID'] ?? 0); ?>" data-portal-warn-unsaved>
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="announcementID" value="<?php echo (int) ($editing['announcementID'] ?? 0); ?>">

                <div class="mb-3">
                    <label for="title" class="form-label">Title <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="title" name="title" required maxlength="255"
                           value="<?php echo htmlspecialchars($formTitle, ENT_QUOTES, 'UTF-8'); ?>">
                </div>

                <div class="mb-3">
                    <label for="body" class="form-label">Body <span class="text-danger">*</span></label>
                    <textarea class="form-control" id="body" name="body" rows="8" required><?php echo htmlspecialchars($formBody, ENT_QUOTES, 'UTF-8'); ?></textarea>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label for="priority" class="form-label">Priority</label>
                        <select class="form-select" id="priority" name="priority">
                            <?php foreach (['normal', 'important', 'urgent'] as $opt): ?>
                                <option value="<?php echo $opt; ?>" <?php echo (($editing['priority'] ?? 'normal') === $opt ? 'selected' : ''); ?>>
                                    <?php echo htmlspecialchars(ucfirst($opt), ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="publishAt" class="form-label">Publish Date</label>
                        <input type="datetime-local" class="form-control" id="publishAt" name="publishAt"
                               value="<?php echo $editing !== null && $editing['publishAt'] !== null ? htmlspecialchars(\Portal\Core\I18n::momentToLocalInput((string) $editing['publishAt']), ENT_QUOTES, 'UTF-8') : ''; ?>">
                        <small class="text-muted">Leave blank to publish immediately</small>
                    </div>
                    <div class="col-md-4">
                        <label for="expiresAt" class="form-label">Expires</label>
                        <input type="datetime-local" class="form-control" id="expiresAt" name="expiresAt"
                               value="<?php echo $editing !== null && $editing['expiresAt'] !== null ? htmlspecialchars(\Portal\Core\I18n::momentToLocalInput((string) $editing['expiresAt']), ENT_QUOTES, 'UTF-8') : ''; ?>">
                        <small class="text-muted">Leave blank to never expire</small>
                    </div>
                </div>

                <?php
                // 🔢 The two boxes below used to test `($editing['isPinned'] ?? '0') === '1'`
                //    and the same for isPublished. The announcement is read through a
                //    prepared statement, which hands these flags back as the whole number 1,
                //    never the text '1', so both boxes always showed unticked when editing,
                //    and saving the form unpinned AND unpublished the announcement. The test
                //    now accepts exactly 1 or '1' (a cast would also accept true, '01' and
                //    1.5). A new announcement ($editing is null) still starts published.
                $annPinnedFlag    = $editing['isPinned'] ?? null;
                $annPublishedFlag = $editing['isPublished'] ?? null;
                ?>
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <div class="form-check form-switch mt-4">
                            <input class="form-check-input" type="checkbox" id="isPinned" name="isPinned" value="1"
                                   <?php echo (($annPinnedFlag === 1 || $annPinnedFlag === '1') ? 'checked' : ''); ?>>
                            <label class="form-check-label" for="isPinned">Pin to top</label>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-check form-switch mt-4">
                            <input class="form-check-input" type="checkbox" id="isPublished" name="isPublished" value="1"
                                   <?php echo (($annPublishedFlag === 1 || $annPublishedFlag === '1' || $editing === null) ? 'checked' : ''); ?>>
                            <label class="form-check-label" for="isPublished"><?php echo $workflowGate === true ? 'Publish (requires approval)' : 'Published'; ?></label>
                        </div>
                    </div>
                </div>

                <div class="mb-3">
                    <?php if ($alreadyEmailed === false): ?>
                        <input type="hidden" name="emailMembersShown" value="1">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="emailMembers" name="emailMembers" value="1"
                                   <?php echo $formEmail === true ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="emailMembers">Also e-mail members when this goes live</label>
                            <div class="form-text">
                                It would reach <?php echo (int) $emailReach; ?> <?php echo $emailReach === 1 ? 'e-mail address' : 'e-mail addresses'; ?> today.
                                It is sent once, and an e-mail cannot be taken back.
                            </div>
                        </div>
                    <?php elseif ($stillWaiting > 0 && $formEmail === true): ?>
                        <input type="hidden" name="emailMembersShown" value="1">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="emailMembers" name="emailMembers" value="1" checked>
                            <label class="form-check-label" for="emailMembers">E-mail to members</label>
                            <div class="form-text">
                                Untick and save to stop the ones still waiting. Ones already sent cannot be recalled, and it will not be sent again.
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($emailState !== ''): ?>
                        <div class="form-text"><i class="fa-solid fa-envelope me-1"></i><?php echo htmlspecialchars($emailState, ENT_QUOTES, 'UTF-8'); ?></div>
                    <?php endif; ?>
                </div>

                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary">
                        <i class="fa-solid fa-floppy-disk me-1"></i><?php echo $editing !== null ? 'Update' : 'Create'; ?>
                    </button>
                    <a href="<?php echo htmlspecialchars(Site::url('announcements/manage'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">Cancel</a>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

<!-- 📋 Announcements List -->
<?php if (count($announcements) === 0): ?>
    <div class="alert alert-info">
        <i class="fa-solid fa-info-circle me-2"></i>No announcements yet. Create one to get started.
    </div>
<?php else: ?>
    <div class="portal-data-list">
        <div class="portal-data-header">
            <div class="col-5">Title</div>
            <div class="col-2">Priority</div>
            <div class="col-2">Status</div>
            <div class="col-2">Date</div>
            <div class="col-1 text-end">Actions</div>
        </div>
        <?php foreach ($announcements as $ann): ?>
            <?php
            $priorityColors = ['urgent' => 'danger', 'important' => 'warning', 'normal' => 'secondary'];
            $pColor = $priorityColors[$ann['priority']] ?? 'secondary';
            ?>
            <div class="portal-data-row">
                <div class="col-5">
                    <?php if ((int) $ann['isPinned'] === 1): ?>
                        <i class="fa-solid fa-thumbtack text-warning me-1" title="Pinned"></i>
                    <?php endif; ?>
                    <?php echo htmlspecialchars($ann['title'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <div class="col-2">
                    <span class="badge bg-<?php echo $pColor; ?><?php echo ($ann['priority'] === 'important' ? ' text-dark' : ''); ?>">
                        <?php echo htmlspecialchars(ucfirst($ann['priority']), ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                </div>
                <div class="col-2">
                    <?php if ((int) $ann['isPublished'] === 1): ?>
                        <span class="badge bg-success">Published</span>
                    <?php else: ?>
                        <span class="badge bg-secondary">Draft</span>
                    <?php endif; ?>
                    <?php if (isset($pendingInstanceIds[(int) $ann['announcementID']]) === true): ?>
                        <a href="<?php echo htmlspecialchars(Site::url('approvals'), ENT_QUOTES, 'UTF-8'); ?>" class="badge bg-warning text-dark text-decoration-none" title="Pending workflow approval">
                            <i class="fa-solid fa-hourglass-half me-1"></i>Awaiting approval
                        </a>
                    <?php endif; ?>
                </div>
                <div class="col-2 small">
                    <?php echo htmlspecialchars(I18n::formatMomentDate($ann['createdAt'], 'short'), ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <div class="col-1 text-end">
                    <a href="<?php echo htmlspecialchars(Site::url('announcements/manage'), ENT_QUOTES, 'UTF-8'); ?>?edit=<?php echo (int) $ann['announcementID']; ?>" class="btn btn-sm btn-outline-primary" title="Edit">
                        <i class="fa-solid fa-pen"></i>
                    </a>
                    <form method="post" action="<?php echo htmlspecialchars(Site::url('announcements/delete'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline" data-confirm="Delete this announcement?" data-confirm-destructive="true">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="announcementID" value="<?php echo (int) $ann['announcementID']; ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                            <i class="fa-solid fa-trash"></i>
                        </button>
                    </form>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
