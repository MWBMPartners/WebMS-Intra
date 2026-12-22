<?php
// Path: public_html/attendance/record.php
/**
 * -----------------------------------------------------------------------------
 * Attendance Tracker — Record / Edit Attendance 📝
 * -----------------------------------------------------------------------------
 * Form for recording headcounts for a service or event. Supports:
 *   - Selecting a service type (or linking to an existing calendar event)
 *   - Adding multiple count rows for different age groups/categories
 *   - Editing existing sessions via ?edit=<sessionID>
 *   - Copying group labels from last session via ?copyFrom=last&serviceTypeID=X
 *
 * @package   Portal\Attendance
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.4.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\AttendanceAccess;
use Portal\Core\AttendanceRules;
use Portal\Core\Auth;
use Portal\Core\EventVisibility;
use Portal\Core\Router;
use Portal\Core\Site;

// 📌 Page metadata
$pageTitle   = 'Record Attendance';
$pageSection = 'attendance';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Attendance' => Site::url('attendance'), 'Record' => ''];

// 🛡️ Auth check
Auth::ensureSession();
if (Auth::check() === false) {
    Auth::requireLogin();
    return;
}

// 🛡️ Only this organisation's own people may record or delete a head count
//    (12 October 2026). The sign-in test above used to be the only test, and
//    the rows written here are tied to the organisation in the ADDRESS. So a
//    member of another organisation, signed in and on this organisation's
//    address, could add, change and delete its head counts.
//
//    Now: an administrator, or an active member of this organisation.
//    AttendanceAccess::viewerIsMember() is the ONE membership test; the
//    attendance report page asks it too, inside mayViewTotals(). Do not write
//    a second copy of it here. WHICH members may record a NEW session is not
//    narrowed: any active member still may (the owner's decision). The same
//    test is in record.php, record/save.php and record/delete.php; change all
//    three together.
if (App::isAdmin() === false
    && AttendanceAccess::viewerIsMember($mysqli, (int) ($_SESSION['user_id'] ?? 0), Site::id()) === false) {
    Router::renderError(403);
    return;
}

// -----------------------------------------------------------------------------
// ✏️ Check if editing an existing session
// -----------------------------------------------------------------------------
// 🌐 Multi-site scope
$siteId = Site::id();

$editId      = (int) ($_GET['edit'] ?? 0);
$editSession = null;
$editCounts  = [];

// 🔒 D-109 (#917): editing an EXISTING session shows its stored counts, so it
//    is for administrators and holders of "See the attendance totals" only —
//    AttendanceAccess::mayViewTotals(), the same rule as the totals. Anybody
//    else gets the ordinary "page not found", the same as a session number
//    that does not exist would give if this page refused one. Recording a NEW
//    session (no `edit`) is unchanged. See that class for why "the person who
//    recorded it" is not a way in.
if ($editId > 0
    && AttendanceAccess::mayViewTotals($mysqli, (int) ($_SESSION['user_id'] ?? 0), Site::id(), App::isAdmin(), App::isRootAdmin()) === false) {
    Router::renderError(404);
    return;
}

if ($editId > 0) {
    $stmt = $mysqli->prepare(
        'SELECT s.*, st.typeName FROM tblAttendanceSessions s '
        . 'INNER JOIN tblAttendanceServiceTypes st ON st.serviceTypeID = s.serviceTypeID '
        . 'WHERE s.sessionID = ? AND s.isDeleted = 0 AND s.siteID = ? LIMIT 1'
    );
    if ($stmt !== false) {
        $stmt->bind_param('ii', $editId, $siteId);
        $stmt->execute();
        $editSession = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }

    if ($editSession !== null) {
        // 📋 Fetch existing count rows
        $stmt = $mysqli->prepare(
            'SELECT countID, groupLabel, headcount, sortOrder '
            . 'FROM tblAttendanceCounts WHERE sessionID = ? ORDER BY sortOrder, countID'
        );
        if ($stmt !== false) {
            $stmt->bind_param('i', $editId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($r = $result->fetch_assoc()) {
                $editCounts[] = $r;
            }
            $stmt->close();
        }

        $pageTitle   = 'Edit Attendance — ' . $editSession['typeName'];
        $breadcrumbs = ['Dashboard' => Site::url(''), 'Attendance' => Site::url('attendance'), 'Edit' => ''];
    }
}

// -----------------------------------------------------------------------------
// 📑 "Copy from last session" — pre-fill group labels from previous session
// -----------------------------------------------------------------------------
$copyFrom        = trim($_GET['copyFrom'] ?? '');
$copyServiceType = (int) ($_GET['serviceTypeID'] ?? 0);
$copiedGroups    = [];

if ($editSession === null && $copyFrom === 'last' && $copyServiceType > 0) {
    // 🔍 Find the most recent session of the same service type for this site
    $stmtLast = $mysqli->prepare(
        'SELECT s.sessionID FROM tblAttendanceSessions s '
        . 'WHERE s.serviceTypeID = ? AND s.isDeleted = 0 AND s.siteID = ? '
        . 'ORDER BY s.sessionDate DESC, s.sessionID DESC LIMIT 1'
    );
    if ($stmtLast !== false) {
        $stmtLast->bind_param('ii', $copyServiceType, $siteId);
        $stmtLast->execute();
        $lastRow = $stmtLast->get_result()->fetch_assoc();
        $stmtLast->close();

        if ($lastRow !== null) {
            // 📋 Fetch the group labels from the last session (headcounts set to 0)
            $lastSessionId = (int) $lastRow['sessionID'];
            $stmtCopy = $mysqli->prepare(
                'SELECT groupLabel, sortOrder '
                . 'FROM tblAttendanceCounts WHERE sessionID = ? ORDER BY sortOrder, countID'
            );
            if ($stmtCopy !== false) {
                $stmtCopy->bind_param('i', $lastSessionId);
                $stmtCopy->execute();
                $resultCopy = $stmtCopy->get_result();
                while ($rc = $resultCopy->fetch_assoc()) {
                    $copiedGroups[] = $rc['groupLabel'];
                }
                $stmtCopy->close();
            }
        }

        // ⚠️ No previous session found — set flash message
        if (count($copiedGroups) === 0) {
            $_SESSION['flash_msg']  = 'No previous session found to copy from.';
            $_SESSION['flash_type'] = 'warning';
        }
    }
}

// 📝 What the person typed the last time Save was refused (record/save.php),
//    shown once and only on the form it came from: the create form, or the
//    edit form of that same session.
$old = $_SESSION['attendance_old'] ?? null;
unset($_SESSION['attendance_old']);
if (is_array($old) === false || (int) $old['sessionID'] !== ($editSession !== null ? (int) $editSession['sessionID'] : 0)) {
    $old = null;
}
$formValues = $editSession ?? [];
if ($old !== null) {
    $formValues = [
        'serviceTypeID' => $old['serviceTypeID'],
        'sessionDate'   => $old['sessionDate'],
        'sessionTime'   => $old['sessionTime'],
        'eventID'       => $old['eventID'],
        'notes'         => $old['notes'],
    ];
    $copyServiceType = (int) $old['serviceTypeID'];
}
$selectedType  = (int) ($formValues['serviceTypeID'] ?? $copyServiceType);
$selectedEvent = (int) ($formValues['eventID'] ?? 0);
$duplicateKey  = $old !== null ? (string) $old['duplicateKey'] : '';

// 📋 Flash message

// -----------------------------------------------------------------------------
// 📊 Fetch reference data for form
// -----------------------------------------------------------------------------

// 🏷️ Service types — build hierarchical list
$allServiceTypes = [];
$stmtTypes = $mysqli->prepare(
    'SELECT serviceTypeID, parentID, typeName, typeSlug FROM tblAttendanceServiceTypes '
    . 'WHERE isActive = 1 AND siteID = ? ORDER BY sortOrder, typeName'
);
if ($stmtTypes !== false) {
    $stmtTypes->bind_param('i', $siteId);
    $stmtTypes->execute();
    $resultTypes = $stmtTypes->get_result();
    while ($r = $resultTypes->fetch_assoc()) {
        $allServiceTypes[] = $r;
    }
    $stmtTypes->close();
}

// 📅 Recent events for linking (optional — last 30 days + next 30 days)
//
// Imported events are read-only (#514 D5); this picker excludes them outright, because
// attendance can only ever be linked to an event this organisation actually manages —
// `externalFeedID IS NULL` on its own line, not folded into the visibility rule below.
//
// This also closes #511 for this picker. Before #514, every event of the site was offered
// regardless of who was signing the attendance in, including a Members-only event to a viewer
// with no membership row for this organisation. `EventVisibility::where()` in "session" mode is
// the same rule every viewer-facing page in the portal now uses.
//
// 🩹 FIX ROUND 1 (checker finding 7, G7): corrected wording. This used to also say the rule
// "applies the same test to a Selected-groups event too" — but the line above this comment
// already excludes every imported event (`externalFeedID IS NULL`), and a Selected-groups level
// only ever exists on an IMPORTED event (1.1 in the plan: the portal's own events have exactly
// two levels, public or members, read straight from isPublic). So for THIS picker the rule can
// only ever decide between public and members-only — Selected-groups and Hidden never reach it,
// because those rows are excluded a line earlier, not because the rule treats them specially here.
$recentEvents = [];
$attViewerId   = EventVisibility::sessionViewerId();
$attToday      = date('Y-m-d');
$attVisibility = EventVisibility::where('e', EventVisibility::MODE_SESSION, $attViewerId, $attToday);
if (str_starts_with($attVisibility['sql'], ' AND ') === false) {
    throw new \LogicException('EventVisibility::where() no longer starts with " AND "; attendance/record.php must be updated.');
}
// Found and fixed while proving this part on a real database (#514 P3): the fragment
// starts with " AND " so it can be appended straight after another condition (its own
// docblock says so, and calendar/index.php relies on exactly that shape). An earlier
// version of this edit used substr($attVisibility['sql'], 5) to strip that leading
// " AND " — copying the shape calendar/index.php uses when it re-joins every condition
// with implode(' AND ', ...) — but THIS query concatenates its pieces directly, with no
// implode() to put an "AND" back in. Stripping it here left the date-range condition
// and the rule's own parentheses sitting side by side with nothing between them, which
// MySQL refused outright (error 1064). Using the fragment AS THE DOCS SAY, unstripped,
// is correct here.
// 🕰️ #804, LEFT ON PURPOSE: the ±30-day window below is on the DATABASE
//    SERVER's clock, not each event's, so its two edges can be some hours out.
//    It only chooses which nearby events the picker offers; nothing decides
//    "upcoming", "past" or "today" from it, and an event thirty days away
//    give or take half a day is equally fine to offer or leave out.
$stmtEvents = $mysqli->prepare(
    'SELECT eventID, eventName, startDateTime FROM tblEvents e '
    . "WHERE e.isDeleted = 0 AND e.status = 'published' AND e.siteID = ? AND e.externalFeedID IS NULL "
    . 'AND e.startDateTime BETWEEN DATE_SUB(NOW(), INTERVAL 30 DAY) AND DATE_ADD(NOW(), INTERVAL 30 DAY) '
    . $attVisibility['sql'] . ' '
    . 'ORDER BY e.startDateTime DESC LIMIT 50'
);
if ($stmtEvents !== false) {
    $attTypes  = 'i' . $attVisibility['types'];
    $attParams = array_merge([$siteId], $attVisibility['params']);
    $stmtEvents->bind_param($attTypes, ...$attParams);
    $stmtEvents->execute();
    $resultEvents = $stmtEvents->get_result();
    while ($r = $resultEvents->fetch_assoc()) {
        $recentEvents[] = $r;
    }
    $stmtEvents->close();
}

// 🏷️ Default count groups — common categories to pre-populate
$defaultGroups = ['Adults', 'Children', 'Visitors'];

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- 📝 Attendance Form -->
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0">
        <i class="fa-solid fa-<?php echo $editSession !== null ? 'pen' : 'plus'; ?> me-2"></i>
        <?php echo $editSession !== null ? 'Edit Attendance' : 'Record Attendance'; ?>
    </h1>
    <a href="<?php echo htmlspecialchars(Site::url('attendance'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">
        <i class="fa-solid fa-arrow-left me-1"></i> Back
    </a>
</div>

<?php if (count($allServiceTypes) === 0): ?>
    <div class="alert alert-info">
        No service types yet. An administrator adds them under
        <?php if (App::isAdmin() === true): ?><a href="<?php echo htmlspecialchars(Site::url('attendance/manage'), ENT_QUOTES, 'UTF-8'); ?>">Manage Types</a>.<?php else: ?>Manage Types.<?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($editSession === null && count($allServiceTypes) > 0): ?>
    <!-- 📑 Copy from last session — visible only when creating a new session -->
    <div class="mb-3">
        <p class="text-muted small mb-2">
            <i class="fa-solid fa-copy me-1"></i>
            Pre-fill group labels from a previous session of the same service type:
        </p>
        <div class="d-flex flex-wrap gap-2">
            <?php foreach ($allServiceTypes as $st): ?>
                <a href="<?php echo htmlspecialchars(Site::url('attendance/record'), ENT_QUOTES, 'UTF-8'); ?>?copyFrom=last&amp;serviceTypeID=<?php echo (int) $st['serviceTypeID']; ?>"
                   class="btn btn-sm btn-outline-primary<?php echo ($copyServiceType === (int) $st['serviceTypeID']) ? ' active' : ''; ?>">
                    <i class="fa-solid fa-copy me-1"></i>
                    Copy from last <?php echo htmlspecialchars($st['typeName'], ENT_QUOTES, 'UTF-8'); ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<form method="post" action="<?php echo htmlspecialchars(Site::url('attendance/record/save'), ENT_QUOTES, 'UTF-8'); ?>" id="attendanceForm">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <input type="hidden" name="action" value="<?php echo $editSession !== null ? 'update' : 'create'; ?>">
    <?php if ($editSession !== null): ?>
        <input type="hidden" name="sessionID" value="<?php echo (int) $editSession['sessionID']; ?>">
    <?php endif; ?>

    <div class="card mb-4">
        <div class="card-header"><h5 class="mb-0">Session Details</h5></div>
        <div class="card-body">
            <div class="row g-3">
                <!-- 🏷️ Service Type -->
                <div class="col-12 col-md-6">
                    <label for="serviceTypeID" class="form-label">Service Type <span class="text-danger">*</span></label>
                    <select name="serviceTypeID" id="serviceTypeID" class="form-select" required>
                        <option value="">— Select service type —</option>
                        <?php
                        // 📋 Build hierarchical options
                        $topLevel = array_filter($allServiceTypes, function ($t) {
                            return $t['parentID'] === null;
                        });
                        foreach ($topLevel as $parent) {
                            $selected = $selectedType === (int) $parent['serviceTypeID'] ? 'selected' : '';
                            $needsAttr = AttendanceRules::typeNeedsNote((string) $parent['typeSlug']) ? ' data-needs-note="1"' : '';
                            echo '<option value="' . (int) $parent['serviceTypeID'] . '" ' . $selected . $needsAttr . '>'
                               . htmlspecialchars($parent['typeName'], ENT_QUOTES, 'UTF-8') . '</option>';

                            // 📋 Child types
                            $children = array_filter($allServiceTypes, function ($c) use ($parent) {
                                return $c['parentID'] !== null && (int) $c['parentID'] === (int) $parent['serviceTypeID'];
                            });
                            foreach ($children as $child) {
                                $childSelected = $selectedType === (int) $child['serviceTypeID'] ? 'selected' : '';
                                $childNeeds = AttendanceRules::typeNeedsNote((string) $child['typeSlug']) ? ' data-needs-note="1"' : '';
                                echo '<option value="' . (int) $child['serviceTypeID'] . '" ' . $childSelected . $childNeeds . '>'
                                   . '&nbsp;&nbsp;&nbsp;&mdash; ' . htmlspecialchars($child['typeName'], ENT_QUOTES, 'UTF-8') . '</option>';
                            }
                        }
                        ?>
                    </select>
                </div>

                <!-- 📅 Date -->
                <div class="col-12 col-md-3">
                    <label for="sessionDate" class="form-label">Date <span class="text-danger">*</span></label>
                    <input type="date" name="sessionDate" id="sessionDate" class="form-control" required
                           value="<?php echo htmlspecialchars($formValues['sessionDate'] ?? date('Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>">
                </div>

                <!-- 🕐 Time -->
                <div class="col-12 col-md-3">
                    <label for="sessionTime" class="form-label">Time <small class="text-muted">(optional)</small></label>
                    <input type="time" name="sessionTime" id="sessionTime" class="form-control"
                           value="<?php echo htmlspecialchars($formValues['sessionTime'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                </div>

                <!-- 📅 Link to Event (optional) -->
                <div class="col-12 col-md-6">
                    <label for="eventID" class="form-label">Link to Event <small class="text-muted">(optional)</small></label>
                    <select name="eventID" id="eventID" class="form-select">
                        <option value="">— No linked event —</option>
                        <?php foreach ($recentEvents as $ev): ?>
                            <?php
                            $evSelected = $selectedEvent === (int) $ev['eventID'] ? 'selected' : '';
                            // #777: a wall-clock reading on the event's own clock. `new
                            // DateTime()` of it moved a reading inside the hour the clocks
                            // skip -- onto the NEXT DAY in a zone that skips 23:00.
                            $evDate = \Portal\Core\I18n::formatClockDateTime((string) $ev['startDateTime'], 'j M Y');
                            ?>
                            <option value="<?php echo (int) $ev['eventID']; ?>" <?php echo $evSelected; ?>>
                                <?php echo htmlspecialchars($ev['eventName'] . ' (' . $evDate . ')', ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- 📝 Notes -->
                <div class="col-12 col-md-6">
                    <label for="notes" class="form-label">Notes <small class="text-muted" id="notesHint">(optional)</small></label>
                    <input type="text" name="notes" id="notes" class="form-control"
                           placeholder="e.g. Combined service, guest speaker"
                           value="<?php echo htmlspecialchars($formValues['notes'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                </div>
            </div>
        </div>
    </div>

    <!-- 🔢 Headcount Breakdown -->
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="mb-0">Headcount Breakdown</h5>
            <button type="button" class="btn btn-sm btn-outline-success" id="addCountRow">
                <i class="fa-solid fa-plus me-1"></i> Add Group
            </button>
        </div>
        <div class="card-body">
            <p class="text-muted small mb-3">
                Enter headcounts by group/category. At minimum, enter a total count.
            </p>

            <div id="countRows">
                <?php if ($old !== null && count($old['groups']) > 0): ?>
                    <!-- 📝 What was typed before Save was refused -->
                    <?php foreach ($old['groups'] as $idx => $oldLabel): ?>
                        <div class="row g-2 mb-2 count-row">
                            <div class="col-6 col-md-5">
                                <input type="text" name="groups[]" class="form-control form-control-sm"
                                       placeholder="Group label (e.g. Adults)"
                                       value="<?php echo htmlspecialchars((string) $oldLabel, ENT_QUOTES, 'UTF-8'); ?>" required>
                            </div>
                            <div class="col-4 col-md-3">
                                <input type="number" name="counts[]" class="form-control form-control-sm count-input"
                                       min="0" placeholder="0"
                                       value="<?php echo htmlspecialchars((string) ($old['counts'][$idx] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required>
                            </div>
                            <div class="col-2 col-md-2">
                                <?php if ($idx > 0): ?>
                                    <button type="button" class="btn btn-sm btn-outline-danger remove-row" title="Remove">
                                        <i class="fa-solid fa-xmark"></i>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php elseif ($editSession !== null && count($editCounts) > 0): ?>
                    <!-- ✏️ Populate with existing counts -->
                    <?php foreach ($editCounts as $idx => $cnt): ?>
                        <div class="row g-2 mb-2 count-row">
                            <div class="col-6 col-md-5">
                                <input type="text" name="groups[]" class="form-control form-control-sm"
                                       placeholder="Group label (e.g. Adults)"
                                       value="<?php echo htmlspecialchars($cnt['groupLabel'], ENT_QUOTES, 'UTF-8'); ?>" required>
                            </div>
                            <div class="col-4 col-md-3">
                                <input type="number" name="counts[]" class="form-control form-control-sm count-input"
                                       min="0" placeholder="0"
                                       value="<?php echo (int) $cnt['headcount']; ?>" required>
                            </div>
                            <div class="col-2 col-md-2">
                                <?php if ($idx > 0): ?>
                                    <button type="button" class="btn btn-sm btn-outline-danger remove-row" title="Remove">
                                        <i class="fa-solid fa-xmark"></i>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php elseif (count($copiedGroups) > 0): ?>
                    <!-- 📑 Copied groups from last session (headcounts zeroed) -->
                    <?php foreach ($copiedGroups as $idx => $groupLabel): ?>
                        <div class="row g-2 mb-2 count-row">
                            <div class="col-6 col-md-5">
                                <input type="text" name="groups[]" class="form-control form-control-sm"
                                       placeholder="Group label (e.g. Adults)"
                                       value="<?php echo htmlspecialchars($groupLabel, ENT_QUOTES, 'UTF-8'); ?>" required>
                            </div>
                            <div class="col-4 col-md-3">
                                <input type="number" name="counts[]" class="form-control form-control-sm count-input"
                                       min="0" placeholder="0" value="" required>
                            </div>
                            <div class="col-2 col-md-2">
                                <?php if ($idx > 0): ?>
                                    <button type="button" class="btn btn-sm btn-outline-danger remove-row" title="Remove">
                                        <i class="fa-solid fa-xmark"></i>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <!-- ➕ Default groups for new session -->
                    <?php foreach ($defaultGroups as $idx => $group): ?>
                        <div class="row g-2 mb-2 count-row">
                            <div class="col-6 col-md-5">
                                <input type="text" name="groups[]" class="form-control form-control-sm"
                                       placeholder="Group label (e.g. Adults)"
                                       <?php if ($idx === 0): ?>data-auto-label="<?php echo htmlspecialchars($group, ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?>
                                       value="<?php echo htmlspecialchars($group, ENT_QUOTES, 'UTF-8'); ?>" required>
                            </div>
                            <div class="col-4 col-md-3">
                                <input type="number" name="counts[]" class="form-control form-control-sm count-input"
                                       min="0" placeholder="0" value="" required>
                            </div>
                            <div class="col-2 col-md-2">
                                <?php if ($idx > 0): ?>
                                    <button type="button" class="btn btn-sm btn-outline-danger remove-row" title="Remove">
                                        <i class="fa-solid fa-xmark"></i>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <noscript>
                <p class="text-muted small mt-2"><i class="fa-solid fa-circle-info me-1"></i>JavaScript is disabled — use the pre-filled group rows above. Adding/removing rows requires JavaScript. Total will be calculated on the server.</p>
            </noscript>

            <!-- 📊 Running total -->
            <div class="mt-3 p-2 bg-body-secondary text-body rounded d-flex justify-content-between align-items-center">
                <strong>Total Headcount:</strong>
                <span class="badge bg-primary fs-5" id="totalHeadcount">0</span>
            </div>
        </div>
    </div>

    <!-- 💾 Submit -->
    <div class="d-flex flex-wrap gap-2">
        <?php if ($duplicateKey !== ''): ?>
            <input type="hidden" name="duplicateOf" value="<?php echo htmlspecialchars($duplicateKey, ENT_QUOTES, 'UTF-8'); ?>">
            <button type="submit" class="btn btn-warning" name="confirmDuplicate" value="1">Record anyway</button>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary">
            <i class="fa-solid fa-floppy-disk me-1"></i>
            <?php echo $editSession !== null ? 'Save Changes' : 'Save Attendance'; ?>
        </button>
        <a href="<?php echo htmlspecialchars(Site::url('attendance'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-secondary">Cancel</a>
    </div>
</form>

<!-- 📜 JavaScript for dynamic count rows -->
<script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    // 📝 "Other" must say what it was: the Notes box becomes required, with a
    // visible "(required)", only while a type marked data-needs-note is chosen.
    // The server refuses it anyway (AttendanceRules); this just saves a round trip.
    var typeSelect = document.getElementById('serviceTypeID');
    var notesBox   = document.getElementById('notes');
    var notesHint  = document.getElementById('notesHint');
    function syncNotesRequired() {
        var opt = typeSelect.options[typeSelect.selectedIndex];
        var need = opt !== undefined && opt.getAttribute('data-needs-note') === '1';
        notesBox.required = need;
        notesHint.textContent = need ? '(required)' : '(optional)';
    }
    typeSelect.addEventListener('change', syncNotesRequired);
    syncNotesRequired();

    var countRows       = document.getElementById('countRows');
    var addBtn          = document.getElementById('addCountRow');
    var totalDisplay    = document.getElementById('totalHeadcount');

    // 🔢 Update running total
    function updateTotal() {
        var inputs = countRows.querySelectorAll('.count-input');
        var total  = 0;
        for (var i = 0; i < inputs.length; i++) {
            var val = parseInt(inputs[i].value, 10);
            if (isNaN(val) === false) {
                total += val;
            }
        }
        totalDisplay.textContent = total.toLocaleString();
    }

    // 🏷️ The first row's label follows how many rows there are, but only while the
    // person has not written their own text in it. One row means the number covers
    // everybody, so it reads "Total"; two or more and it goes back to its own default
    // ("Adults"). Only a NEW session's first row carries data-auto-label: a label that
    // was saved, copied from the last session or sent back after a refusal is the
    // person's own and is never changed. The saved value is whatever the box shows.
    var ONLY_ROW_LABEL = 'Total';
    function syncFirstLabel() {
        var first = countRows.querySelector('input[name="groups[]"][data-auto-label]');
        if (first === null || first.getAttribute('data-label-touched') === '1') {
            return;
        }
        var rows = countRows.querySelectorAll('.count-row').length;
        first.value = (rows === 1) ? ONLY_ROW_LABEL : first.getAttribute('data-auto-label');
    }
    var autoFirst = countRows.querySelector('input[name="groups[]"][data-auto-label]');
    if (autoFirst !== null) {
        // A browser may restore typed text on Back; anything that is not one of our two words is theirs.
        if (autoFirst.value !== autoFirst.getAttribute('data-auto-label') && autoFirst.value !== ONLY_ROW_LABEL) {
            autoFirst.setAttribute('data-label-touched', '1');
        }
        autoFirst.addEventListener('input', function () {
            autoFirst.setAttribute('data-label-touched', '1');
        });
    }

    // ➕ Add new count row
    addBtn.addEventListener('click', function () {
        var row = document.createElement('div');
        row.className = 'row g-2 mb-2 count-row';
        row.innerHTML = '<div class="col-6 col-md-5">'
            + '<input type="text" name="groups[]" class="form-control form-control-sm" placeholder="Group label" required>'
            + '</div>'
            + '<div class="col-4 col-md-3">'
            + '<input type="number" name="counts[]" class="form-control form-control-sm count-input" min="0" placeholder="0" required>'
            + '</div>'
            + '<div class="col-2 col-md-2">'
            + '<button type="button" class="btn btn-sm btn-outline-danger remove-row" title="Remove">'
            + '<i class="fa-solid fa-xmark"></i></button>'
            + '</div>';
        countRows.appendChild(row);

        // 🎯 Focus the new label input
        row.querySelector('input[name="groups[]"]').focus();

        // 🔗 Bind events on new row
        row.querySelector('.count-input').addEventListener('input', updateTotal);
        row.querySelector('.remove-row').addEventListener('click', function () {
            row.remove();
            updateTotal();
            syncFirstLabel();
        });
        syncFirstLabel();
    });

    // 🗑️ Remove row handlers (initial rows)
    var removeBtns = countRows.querySelectorAll('.remove-row');
    for (var i = 0; i < removeBtns.length; i++) {
        removeBtns[i].addEventListener('click', function () {
            this.closest('.count-row').remove();
            updateTotal();
            syncFirstLabel();
        });
    }

    // 🔢 Bind input events on existing count inputs
    var countInputs = countRows.querySelectorAll('.count-input');
    for (var j = 0; j < countInputs.length; j++) {
        countInputs[j].addEventListener('input', updateTotal);
    }

    // 🔢 Calculate initial total
    updateTotal();
    syncFirstLabel();
});
</script>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
