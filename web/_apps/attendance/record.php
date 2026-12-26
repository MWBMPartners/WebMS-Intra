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
use Portal\Core\AttendanceClasses;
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

$pageVersion = '';
if ($editId > 0) {
    // 🔒 The version is worked out FIRST, before the session row and before the
    //    counts, so a save landing between any two of those reads gives older
    //    numbers with an OLDER version, which the next Save refuses, and never
    //    older numbers that look current.
    $pageVersion = (string) AttendanceClasses::versionOf($mysqli, $siteId, $editId);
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
            'SELECT countID, groupLabel, headcount, sortOrder, classTypeID, who '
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
        // The latest session that has typed groups to copy: one that held only
        // class counts has none, and must not hide an earlier one that does.
        . 'AND EXISTS (SELECT 1 FROM tblAttendanceCounts tc WHERE tc.sessionID = s.sessionID AND tc.classTypeID IS NULL AND tc.who IS NULL) '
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
                // Only typed groups are copied. A class box or a "who" box is
                // drawn from the service type's own classes, so it needs no copying
                // (and a class line copied as typed text would be counted twice).
                'SELECT groupLabel, sortOrder '
                . 'FROM tblAttendanceCounts WHERE sessionID = ? AND classTypeID IS NULL AND who IS NULL ORDER BY sortOrder, countID'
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
            $_SESSION['flash_msg']  = 'No earlier session of this service type has typed groups to copy. Class boxes are drawn from the type\'s own classes.';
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
// After a "somebody else changed this" refusal the page shows what is STORED
// (type, event, date, time, notes and counts), never the older page's values.
if ($old !== null && ($old['stale'] ?? false) !== true) {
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

// 🏫 Classes (D-295). Which types are drawn as a list of class boxes, and which
//    values those boxes start with. AttendanceClasses decides every rule; this
//    page only draws what it says.
$typeMap = AttendanceClasses::typeMap($mysqli, $siteId);
$hiddenForNew = [];   // a class of a "one session" service is not offered for a NEW record
if ($editSession === null) {
    foreach ($allServiceTypes as $t) {
        if (($typeMap[(int) $t['serviceTypeID']]['recordingMode'] ?? 'per-class') === 'one-session') {
            foreach (AttendanceClasses::descendantIds($typeMap, (int) $t['serviceTypeID']) as $d) {
                $hiddenForNew[$d] = true;
            }
        }
    }
}
$offeredTypes = array_values(array_filter($allServiceTypes, static fn (array $t): bool => isset($hiddenForNew[(int) $t['serviceTypeID']]) === false));

$prefill = ['class' => [], 'who' => [], 'own' => []];
$editFree = [];
// What the boxes start with is what is STORED, whether or not Save was just
// refused. Redrawing a refusal from the old post alone drew every box the post
// did not carry EMPTY, and an empty box is a decision (not counted): the next
// press of Save deleted the count (88 people became 7, and a count another
// person had just added was lost the same way).
if ($editSession !== null) {
    foreach ($editCounts as $ec) {
        if ($ec['classTypeID'] !== null && $ec['who'] === null) {
            $prefill['class'][(int) $ec['classTypeID']] = (string) (int) $ec['headcount'];
        } elseif ($ec['classTypeID'] !== null) {
            $prefill['who'][(int) $ec['classTypeID']][(string) $ec['who']] = (string) (int) $ec['headcount'];
        } elseif ($ec['who'] !== null) {
            $prefill['own'][(string) $ec['who']] = (string) (int) $ec['headcount'];
        } else {
            $editFree[] = $ec;
        }
    }
}
// What was typed is laid over the stored numbers, field by field, only for the
// fields the refused post really carried. After a "somebody else changed this"
// refusal nothing typed is laid over: the stored numbers are the newer ones.
$refusedAsStale = $old !== null && ($old['stale'] ?? false) === true;
// The version printed on the form: after any refusal that is not the "somebody else
// changed this" one it is the version the refused page carried, so the redrawn old
// numbers still count as old; otherwise it is the one read with the counts.
$shownVersion = $pageVersion;
if ($old !== null && $refusedAsStale === false && $editSession !== null) {
    // A post that carried NO version was never checked; redrawing it beside today's
    // version would make the next Save look current and overwrite somebody else's
    // changes, so it is redrawn with no version either (still unchecked, as before).
    $shownVersion = (string) ($old['loadedVersion'] ?? '');
}
if ($old !== null && $refusedAsStale === false) {
    foreach ((array) ($old['classCount'] ?? []) as $k => $v) {
        $prefill['class'][(int) $k] = (string) $v;
    }
    foreach ((array) ($old['classWho'] ?? []) as $k => $perClass) {
        foreach ((array) $perClass as $who => $v) {
            $prefill['who'][(int) $k][(string) $who] = (string) $v;
        }
    }
    foreach ((array) ($old['ownWho'] ?? []) as $who => $v) {
        $prefill['own'][(string) $who] = (string) $v;
    }
}
$onRecordClasses = [];
$recordedByWho  = [];     // class id => true when the record holds that class by WHO
$recordedKinds  = [];     // class id => [kind of person => true] the record holds
$ownRecordedWho = false;  // true when the record holds its own class's count by who
$ownRecordedKinds = [];   // kind of person => true, for the record's own count
foreach ($editCounts as $ec) {
    if ($ec['classTypeID'] !== null) {
        $onRecordClasses[(int) $ec['classTypeID']] = true;
        if ($ec['who'] !== null) {
            $recordedByWho[(int) $ec['classTypeID']] = true;
            $recordedKinds[(int) $ec['classTypeID']][(string) $ec['who']] = true;
        }
    } elseif ($ec['who'] !== null) {
        $ownRecordedWho = true;
        $ownRecordedKinds[(string) $ec['who']] = true;
    }
}

// One panel of boxes for each type that needs one. Only the chosen type's panel
// is shown and sent; the script switches panels when the type changes.
$classPanels = [];
foreach ($offeredTypes as $t) {
    $tid   = (int) $t['serviceTypeID'];
    $facts = AttendanceClasses::formFacts($typeMap, $tid);
    $isEdited = $editSession !== null && (int) $editSession['serviceTypeID'] === $tid;
    $show = [];
    if ($facts['mode'] === 'one-session' || ($isEdited === true && count($onRecordClasses) > 0)) {
        foreach ($facts['classes'] as $c) {
            $hasActiveChild = false;
            foreach ($facts['classes'] as $other) {
                if ($other['active'] === true && ($typeMap[$other['id']]['parentID'] ?? null) === $c['id']) {
                    $hasActiveChild = true;
                    break;
                }
            }
            $onThis = $isEdited === true && isset($onRecordClasses[$c['id']]);
            if ($onThis === true || ($c['active'] === true && $hasActiveChild === false)) {
                $show[] = $c;
            }
        }
    }
    // A record keeps the shape it was made in: if its own count was recorded by
    // who, the boxes are drawn even when the class has since stopped counting by
    // who, so an edit sends every number back (switching the split never
    // changes counts already recorded).
    $own = $facts['own'];
    $ownKinds = AttendanceClasses::WHO;
    if ($own === null && $isEdited === true && $ownRecordedWho === true) {
        $own = ['split' => true, 'ageGroup' => $typeMap[$tid]['ageGroup'] ?? null];
        // Split switched off since: draw only the kinds the record holds, the
        // only ones the save accepts (a box drawn and then refused is a dead end).
        $ownKinds = array_values(array_filter(AttendanceClasses::WHO, static fn (string $w): bool => isset($ownRecordedKinds[$w])));
    }
    if (count($show) > 0 || $own !== null) {
        $classPanels[$tid] = ['classes' => $show, 'own' => $own, 'ownName' => (string) $t['typeName'], 'ownKinds' => $ownKinds];
    }
}

// The notice below is shown only when counts the person typed really have no box on
// the page now: a typed count is carried over by class (or by kind of person) into
// the chosen type's panel, so only one with no such box is dropped.
$typedForOtherType = false;
if ($old !== null && $refusedAsStale === false && $editSession !== null) {
    $panelNow    = $classPanels[$selectedType] ?? null;
    $boxClasses  = [];
    $boxKinds    = [];
    if ($panelNow !== null) {
        foreach ($panelNow['classes'] as $c) {
            $boxClasses[(string) $c['id']] = true;
        }
        if ($panelNow['own'] !== null) {
            foreach ($panelNow['ownKinds'] as $k) {
                $boxKinds[(string) $k] = true;
            }
        }
    }
    foreach ((array) ($old['classCount'] ?? []) as $k => $v) {
        if (trim((string) $v) !== '' && isset($boxClasses[(string) $k]) === false) {
            $typedForOtherType = true;
        }
    }
    foreach ((array) ($old['classWho'] ?? []) as $k => $perClass) {
        foreach ((array) $perClass as $who => $v) {
            if (trim((string) $v) !== '' && isset($boxClasses[(string) $k]) === false) {
                $typedForOtherType = true;
            }
        }
    }
    foreach ((array) ($old['ownWho'] ?? []) as $who => $v) {
        if (trim((string) $v) !== '' && isset($boxKinds[(string) $who]) === false) {
            $typedForOtherType = true;
        }
    }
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

// 🔗 The record's OWN stored event is always in the list, selected, whatever its date,
//    status or who may see it. The list above is only "nearby" events, and an event
//    left out of it is not drawn, so the form would send "none" and the next Save
//    would delete the link without anybody choosing that. A person who may not see the
//    event gets a neutral line (its number only, never its title). An event that no
//    longer exists, or is an imported one, is not offered (the save would drop it).
$storedEventId = $editSession !== null ? (int) ($editSession['eventID'] ?? 0) : 0;
if ($storedEventId > 0) {
    $inList = false;
    foreach ($recentEvents as $re) {
        if ((int) $re['eventID'] === $storedEventId) {
            $inList = true;
        }
    }
    if ($inList === false) {
        $stmtOwn = $mysqli->prepare(
            'SELECT e.eventID, e.eventName, e.startDateTime, e.status, '
            . '(1 = 1' . $attVisibility['sql'] . ') AS visibleToMe FROM tblEvents e '
            . 'WHERE e.eventID = ? AND e.siteID = ? AND e.isDeleted = 0 AND e.externalFeedID IS NULL LIMIT 1'
        );
        if ($stmtOwn !== false) {
            $ownTypes  = $attVisibility['types'] . 'ii';
            $ownParams = array_merge($attVisibility['params'], [$storedEventId, $siteId]);
            $stmtOwn->bind_param($ownTypes, ...$ownParams);
            $stmtOwn->execute();
            $ownRow = $stmtOwn->get_result()->fetch_assoc();
            $stmtOwn->close();
            if ($ownRow !== null) {
                $shown = (int) $ownRow['visibleToMe'] === 1;
                $recentEvents[] = [
                    'eventID'       => (int) $ownRow['eventID'],
                    'eventName'     => $shown === true ? (string) $ownRow['eventName'] : 'Linked event #' . $storedEventId,
                    'startDateTime' => $shown === true ? (string) $ownRow['startDateTime'] : '',
                ];
            }
        }
    }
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
            <?php foreach ($offeredTypes as $st): ?>
                <a href="<?php echo htmlspecialchars(Site::url('attendance/record'), ENT_QUOTES, 'UTF-8'); ?>?copyFrom=last&amp;serviceTypeID=<?php echo (int) $st['serviceTypeID']; ?>"
                   class="btn btn-sm btn-outline-primary<?php echo ($copyServiceType === (int) $st['serviceTypeID']) ? ' active' : ''; ?>">
                    <i class="fa-solid fa-copy me-1"></i>
                    Copy from last <?php echo htmlspecialchars($st['typeName'], ENT_QUOTES, 'UTF-8'); ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($typedForOtherType === true): ?>
    <div class="alert alert-info" role="status" data-typed-for-other-type>
        Nothing was saved. The counts you typed for the service type you picked are not carried over to the boxes of this
        record&rsquo;s own service type, so the class and who boxes below show what is saved. Please type them again.
    </div>
<?php endif; ?>
<form method="post" action="<?php echo htmlspecialchars(Site::url('attendance/record/save'), ENT_QUOTES, 'UTF-8'); ?>" id="attendanceForm">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <input type="hidden" name="action" value="<?php echo $editSession !== null ? 'update' : 'create'; ?>">
    <?php if ($editSession !== null): ?>
        <input type="hidden" name="sessionID" value="<?php echo (int) $editSession['sessionID']; ?>">
        <?php // What the record held when this page was drawn; the save refuses if it has changed since (two people editing one record). ?>
        <input type="hidden" name="loadedVersion" value="<?php echo htmlspecialchars($shownVersion, ENT_QUOTES, 'UTF-8'); ?>">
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
                        // 📋 Build hierarchical options: types nest to any depth (D-296),
                        //    each level drawn one step further in.
                        $drawOptions = static function (?int $parentId, int $depth) use (&$drawOptions, $offeredTypes, $selectedType): void {
                            foreach ($offeredTypes as $t) {
                                $tParent = $t['parentID'] === null ? null : (int) $t['parentID'];
                                if ($tParent !== $parentId) {
                                    continue;
                                }
                                $sel   = $selectedType === (int) $t['serviceTypeID'] ? 'selected' : '';
                                $needs = AttendanceRules::typeNeedsNote((string) $t['typeSlug']) ? ' data-needs-note="1"' : '';
                                $pad   = $depth > 0 ? str_repeat('&nbsp;&nbsp;&nbsp;', $depth) . '&mdash; ' : '';
                                echo '<option value="' . (int) $t['serviceTypeID'] . '" ' . $sel . $needs . '>'
                                   . $pad . htmlspecialchars((string) $t['typeName'], ENT_QUOTES, 'UTF-8') . '</option>';
                                $drawOptions((int) $t['serviceTypeID'], $depth + 1);
                            }
                        };
                        $drawOptions(null, 0);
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
                            $evDate = (string) $ev['startDateTime'] !== '' ? \Portal\Core\I18n::formatClockDateTime((string) $ev['startDateTime'], 'j M Y') : '';
                            ?>
                            <option value="<?php echo (int) $ev['eventID']; ?>" <?php echo $evSelected; ?>>
                                <?php echo htmlspecialchars($ev['eventName'] . ($evDate !== '' ? ' (' . $evDate . ')' : ''), ENT_QUOTES, 'UTF-8'); ?>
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

    <?php
    // 🏫 One panel of boxes for each type that has classes or a "who" split (D-295).
    //    An empty box means "not counted" and stores nothing; a typed 0 is stored.
    //    Inputs of every panel except the chosen type's are DISABLED, so a browser
    //    sends only the chosen one (a disabled box is not submitted).
    foreach ($classPanels as $panelType => $panel):
        $active = $selectedType === $panelType;
        $age    = ['children' => 'Children', 'youth' => 'Youth', 'adult' => 'Adults'];
        $byAge  = [];
        foreach ($panel['classes'] as $c) {
            $byAge[$c['ageGroup'] ?? ''][] = $c;
        }
        $dis = $active === true ? '' : ' disabled';
        $panelEdited = $editSession !== null && (int) $editSession['serviceTypeID'] === (int) $panelType;
        ?>
    <div class="card mb-4 class-panel<?php echo $active === true ? '' : ' d-none'; ?>" data-class-panel="<?php echo (int) $panelType; ?>">
        <div class="card-header"><h5 class="mb-0">Counts by class</h5></div>
        <div class="card-body">
            <p class="text-muted small mb-3">
                Leave a box empty if that class was not counted. A typed 0 is saved as 0.
                Use "Add Group" below for anyone else, such as visitors.
            </p>
            <?php if ($panel['own'] !== null): ?>
                <div class="row g-2 mb-2 align-items-center">
                    <?php foreach ($panel['ownKinds'] as $who): ?>
                        <div class="col-12 col-md-4">
                            <label class="form-label small mb-1" for="ownWho_<?php echo (int) $panelType; ?>_<?php echo $who; ?>"><?php echo htmlspecialchars(AttendanceClasses::whoLabel($who, $panel['own']['ageGroup']), ENT_QUOTES, 'UTF-8'); ?></label>
                            <input type="number" min="0" class="form-control form-control-sm count-input" id="ownWho_<?php echo (int) $panelType; ?>_<?php echo $who; ?>"
                                   name="ownWho[<?php echo $who; ?>]" value="<?php echo htmlspecialchars((string) ($prefill['own'][$who] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $dis; ?>>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php foreach (['children', 'youth', 'adult', ''] as $ageKey): ?>
                <?php if (isset($byAge[$ageKey]) === false) { continue; } ?>
                <?php if (count($byAge) > 1 || $ageKey !== ''): ?>
                    <h6 class="mt-3"><?php echo htmlspecialchars($ageKey === '' ? 'Other classes' : $age[$ageKey], ENT_QUOTES, 'UTF-8'); ?></h6>
                <?php endif; ?>
                <?php foreach ($byAge[$ageKey] as $c): ?>
                    <?php
                    $cid    = (int) $c['id'];
                    // The shape a class was RECORDED in wins over today's switch.
                    $drawSplit = ($panelEdited === true && isset($onRecordClasses[$cid]))
                        ? isset($recordedByWho[$cid])
                        : $c['split'] === true;
                    // Split switched off since the record was made: only the kinds of
                    // person it holds are drawn, the only ones the save accepts.
                    $drawKinds = AttendanceClasses::WHO;
                    if ($drawSplit === true && $c['split'] === false) {
                        $drawKinds = array_values(array_filter(AttendanceClasses::WHO, static fn (string $w): bool => isset($recordedKinds[$cid][$w])));
                    }
                    $title  = $c['path'] . ($c['active'] === false ? ' (switched off)' : '');
                    $fieldId = 'cls_' . (int) $panelType . '_' . $cid;
                    ?>
                    <div class="row g-2 mb-2 align-items-end class-row" data-class-id="<?php echo $cid; ?>">
                        <?php if ($drawSplit === true): ?>
                            <div class="col-12"><strong><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></strong></div>
                            <?php foreach ($drawKinds as $who): ?>
                                <div class="col-12 col-md-4">
                                    <label class="form-label small mb-1" for="<?php echo $fieldId . '_' . $who; ?>"><?php echo htmlspecialchars(AttendanceClasses::whoLabel($who, $c['ageGroup']), ENT_QUOTES, 'UTF-8'); ?></label>
                                    <input type="number" min="0" class="form-control form-control-sm count-input" id="<?php echo $fieldId . '_' . $who; ?>"
                                           name="classWho[<?php echo $cid; ?>][<?php echo $who; ?>]"
                                           value="<?php echo htmlspecialchars((string) ($prefill['who'][$cid][$who] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $dis; ?>>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="col-8 col-md-6">
                                <label class="form-label mb-1" for="<?php echo $fieldId; ?>"><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></label>
                            </div>
                            <div class="col-4 col-md-3">
                                <input type="number" min="0" class="form-control form-control-sm count-input" id="<?php echo $fieldId; ?>"
                                       name="classCount[<?php echo $cid; ?>]"
                                       value="<?php echo htmlspecialchars((string) ($prefill['class'][$cid] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $dis; ?>>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>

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
                <?php if ($old !== null && $refusedAsStale === false && count($old['groups']) > 0): ?>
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
                    <!-- ✏️ Populate with existing typed counts (class boxes are drawn above) -->
                    <?php foreach ($editFree as $idx => $cnt): ?>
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
                        <div class="row g-2 mb-2 count-row" data-default-row="1">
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
        // Typed groups AND class boxes; a disabled box (another type's panel, or a
        // hidden default row) is not part of what will be saved, so not counted.
        var inputs = countRows.closest('form').querySelectorAll('.count-input:not(:disabled)');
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

    // 🏫 Show the boxes of the chosen type only (D-295). Another type's boxes are
    // disabled, so the browser does not send them. When a type has class boxes the
    // three starter rows (Adults, Children, Visitors) are not wanted: they are hidden
    // and disabled, and come back if a type without boxes is chosen.
    var panels = document.querySelectorAll('.class-panel');
    function setDisabled(box, off) {
        var fields = box.querySelectorAll('input');
        for (var f = 0; f < fields.length; f++) {
            fields[f].disabled = off;
        }
    }
    function applyPanel() {
        var chosen = typeSelect.value;
        var any = false;
        for (var p = 0; p < panels.length; p++) {
            var on = panels[p].getAttribute('data-class-panel') === chosen;
            panels[p].classList.toggle('d-none', on === false);
            setDisabled(panels[p], on === false);
            if (on === true) {
                any = true;
            }
        }
        var starters = countRows.querySelectorAll('[data-default-row]');
        for (var d = 0; d < starters.length; d++) {
            starters[d].classList.toggle('d-none', any);
            setDisabled(starters[d], any);
        }
        updateTotal();
    }
    typeSelect.addEventListener('change', applyPanel);
    for (var q = 0; q < panels.length; q++) {
        var panelInputs = panels[q].querySelectorAll('.count-input');
        for (var w = 0; w < panelInputs.length; w++) {
            panelInputs[w].addEventListener('input', updateTotal);
        }
    }

    // 🔢 Calculate initial total
    applyPanel();
    syncFirstLabel();
});
</script>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
