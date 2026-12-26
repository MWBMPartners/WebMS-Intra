<?php
// Path: public_html/attendance/index.php
/**
 * -----------------------------------------------------------------------------
 * Attendance Tracker — Dashboard & Session Listing 📋
 * -----------------------------------------------------------------------------
 * Main attendance page showing recent attendance sessions with headcount totals.
 * Supports filtering by service type and date range, with pagination.
 * Links to record new attendance and view reports.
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
use Portal\Core\AttendanceAccess;
use Portal\Core\AttendanceClasses;
use Portal\Core\AttendanceRules;
// ⚠️ A class used by its SHORT name needs its `use` line in THIS file, and
//    the line only fails when it RUNS — `php -l` is happy without it (#536).
use Portal\Core\I18n;
use Portal\Core\Site;

// 📌 Page metadata
$pageTitle   = 'Attendance';
$pageSection = 'attendance';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Attendance' => ''];

// 🛡️ Ensure session
Auth::ensureSession();

// -----------------------------------------------------------------------------
// 🔍 Filter parameters
// -----------------------------------------------------------------------------
// A request can send `type[]=1`; trim() of an array is a fatal error, so anything
// that is not plain text counts as "not given".
$filterType  = is_string($_GET['type'] ?? null) ? trim($_GET['type']) : '';
$filterFrom  = is_string($_GET['from'] ?? null) ? trim($_GET['from']) : '';
$filterTo    = is_string($_GET['to'] ?? null) ? trim($_GET['to']) : '';
$page        = max(1, (int) ($_GET['page'] ?? 1));
$perPage     = 25;
$offset      = ($page - 1) * $perPage;

// 🌐 Multi-site scope
$siteId = Site::id();

// 🔒 #529 / D-106 — the attendance TOTALS on this page follow the same rule as
//    the reports page, asked of the ONE place that decides it: the "View
//    Reports" card, the "Total Headcount This Month" card (the same figure the
//    reports page shows for a month) and the spreadsheet download button are
//    drawn only for administrators and holders of "See the attendance totals".
//    So no card is a promise the target then breaks, and no total is shown
//    here that the reports page would refuse.
//
//    D-109 (#917) takes the same rule down to each SESSION: the list below
//    shows its Headcount column, and each row's Edit button (the edit form
//    shows the stored counts), only to the same people. Everybody else still
//    sees the list — date, service, event, who recorded it — and can record a
//    new session or delete one, as before. (The figures are still READ by the
//    queries below, which also count sessions; they are only never drawn.)
$viewerId       = (int) ($_SESSION['user_id'] ?? 0);
$mayViewReports = AttendanceAccess::mayViewTotals($mysqli, $viewerId, $siteId, App::isAdmin(), App::isRootAdmin());

// 📊 Build WHERE clause
$conditions = ['s.isDeleted = 0', 's.siteID = ?'];
$params     = [$siteId];
$types      = 'i';

// 🌳 The Service Type filter walks the NESTED tree (B-4, D-296/D-297). Choosing a
//    type shows its own sessions AND those of everything below it, at any depth;
//    choosing a class shows only that class. A session is "in" a type when it was
//    recorded for it (the old shape) OR carries a count line for it
//    (`tblAttendanceCounts.classTypeID`, migration 509: a parent's session that
//    split its figures by class). It used to match the top-level type exactly, so
//    choosing "Sabbath School" hid every class record and a class could not be
//    chosen at all.
//    The tree is read for THIS organisation only, so another organisation's type
//    number matches nothing (and says nothing about whether it exists). The walk
//    is AttendanceClasses::descendantIds(): cycle-safe and depth-limited.
$classMap = AttendanceClasses::typeMap($mysqli, $siteId);
if ($filterType !== '') {
    $chosenId = (preg_match('/^[0-9]{1,10}$/', $filterType) === 1) ? (int) $filterType : 0;
    if ($chosenId > 0 && isset($classMap[$chosenId]) === true) {
        $inTree       = array_merge([$chosenId], AttendanceClasses::descendantIds($classMap, $chosenId));
        $marks        = implode(',', array_fill(0, count($inTree), '?'));
        $conditions[] = '(s.serviceTypeID IN (' . $marks . ') OR EXISTS ('
            . 'SELECT 1 FROM tblAttendanceCounts cc WHERE cc.sessionID = s.sessionID AND cc.classTypeID IN (' . $marks . ')))';
        foreach ([1, 2] as $_unused) {
            foreach ($inTree as $oneId) {
                $params[] = $oneId;
                $types   .= 'i';
            }
        }
    } else {
        // Not one of this organisation's types: nothing, quietly. Written as a
        // test on a real column (no session is numbered 0) and NOT as `1 = 0`:
        // with a condition that is always false MySQL refuses the grouped query
        // further down (error 1055), so the page answered 500.
        $conditions[] = 's.sessionID = 0';
    }
}
if ($filterFrom !== '') {
    $conditions[] = 's.sessionDate >= ?';
    $params[]     = $filterFrom;
    $types       .= 's';
}
if ($filterTo !== '') {
    $conditions[] = 's.sessionDate <= ?';
    $params[]     = $filterTo;
    $types       .= 's';
}

$where = 'WHERE ' . implode(' AND ', $conditions);

// 📋 Count total rows
$countSql  = 'SELECT COUNT(*) AS cnt FROM tblAttendanceSessions s ' . $where;
$totalRows = 0;
if (count($params) > 0) {
    $stmt = $mysqli->prepare($countSql);
    if ($stmt !== false) {
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $totalRows = (int) ($row['cnt'] ?? 0);
        $stmt->close();
    }
} else {
    $result = $mysqli->query($countSql);
    if ($result !== false) {
        $row = $result->fetch_assoc();
        $totalRows = (int) ($row['cnt'] ?? 0);
    }
}
$totalPages = max(1, (int) ceil($totalRows / $perPage));

// 🏷️ This organisation's service types, for the badge labels (D-296)
$typeMap = AttendanceRules::typeMap($mysqli, Site::id());

// 📋 Fetch sessions with total headcount
$sql = 'SELECT s.sessionID, s.sessionDate, s.sessionTime, s.notes, s.createdByID, '
     . 'st.typeName AS serviceTypeName, st.typeSlug, st.serviceTypeID AS typeId, '
     . 'e.eventName, '
     . 'COALESCE(SUM(c.headcount), 0) AS totalCount, '
     . 'u.fullName AS recorderName '
     . 'FROM tblAttendanceSessions s '
     . 'INNER JOIN tblAttendanceServiceTypes st ON st.serviceTypeID = s.serviceTypeID '
     // Imported events are read-only (#514 D5); a session cannot store one any more
     // (attendance/record/save.php validates it), but this JOIN carries its own marker so an
     // older session that predates that validation still shows a blank event name rather than an
     // imported event's own name. e.siteID = s.siteID also closes the same cross-organisation gap
     // every other JOIN in this query already avoids by binding s.siteID separately.
     . 'LEFT JOIN tblEvents e ON e.eventID = s.eventID AND e.siteID = s.siteID AND e.externalFeedID IS NULL '
     . 'LEFT JOIN tblAttendanceCounts c ON c.sessionID = s.sessionID '
     . 'LEFT JOIN tblUsers u ON u.userID = s.createdByID '
     . $where . ' '
     . 'GROUP BY s.sessionID '
     . 'ORDER BY s.sessionDate DESC, s.sessionTime DESC '
     . 'LIMIT ? OFFSET ?';

$fetchTypes  = $types . 'ii';
$fetchParams = array_merge($params, [$perPage, $offset]);

$sessions = [];
$stmt = $mysqli->prepare($sql);
if ($stmt !== false) {
    $stmt->bind_param($fetchTypes, ...$fetchParams);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($r = $result->fetch_assoc()) {
        $sessions[] = $r;
    }
    $stmt->close();
}

// 📊 The filter's choices: this organisation's whole tree, parents first, each
//    level indented, labelled the D-296 way ("SS: Youth / Young Adult"). Order is
//    each type's chain of (sort order, name) from the top down, compared in turn,
//    so a class always sits under its parent. Inactive types are listed too (marked)
//    because their old sessions still exist and must be reachable.
$sortOf = [];
$stmtTypes = $mysqli->prepare('SELECT serviceTypeID, sortOrder FROM tblAttendanceServiceTypes WHERE siteID = ?');
if ($stmtTypes !== false) {
    $stmtTypes->bind_param('i', $siteId);
    $stmtTypes->execute();
    $resultTypes = $stmtTypes->get_result();
    while ($r = $resultTypes->fetch_assoc()) {
        $sortOf[(int) $r['serviceTypeID']] = (int) $r['sortOrder'];
    }
    $stmtTypes->close();
}
$serviceTypes = [];
foreach ($classMap as $tid => $facts) {
    $chain = array_reverse(AttendanceClasses::ancestorIds($classMap, (int) $tid));
    $chain[] = (int) $tid;
    $key = [];
    foreach ($chain as $linkId) {
        $key[] = [$sortOf[$linkId] ?? 0, mb_strtolower($classMap[$linkId]['typeName']), $linkId];
    }
    $serviceTypes[] = [
        'serviceTypeID' => (int) $tid,
        'depth'         => count($chain) - 1,
        'key'           => $key,
        'inactive'      => $facts['isActive'] === false,
    ];
}
usort($serviceTypes, static function (array $a, array $b): int {
    // Element by element: PHP's `<=>` on two arrays puts the SHORTER one first
    // whatever it holds, which would list every class after every top-level type.
    $shared = min(count($a['key']), count($b['key']));
    for ($i = 0; $i < $shared; $i++) {
        $cmp = $a['key'][$i] <=> $b['key'][$i];
        if ($cmp !== 0) {
            return $cmp;
        }
    }
    return count($a['key']) <=> count($b['key']);
});

// 📊 Quick stats — total sessions this month and overall headcount this month
$statsMonth = date('Y-m');
$monthStats = ['sessions' => 0, 'headcount' => 0];
$stmt = $mysqli->prepare(
    'SELECT COUNT(DISTINCT s.sessionID) AS sessions, COALESCE(SUM(c.headcount), 0) AS headcount '
    . 'FROM tblAttendanceSessions s '
    . 'LEFT JOIN tblAttendanceCounts c ON c.sessionID = s.sessionID '
    . 'WHERE s.isDeleted = 0 AND s.siteID = ? AND s.sessionDate >= ? AND s.sessionDate < DATE_ADD(?, INTERVAL 1 MONTH)'
);
if ($stmt !== false) {
    $monthStart = $statsMonth . '-01';
    $stmt->bind_param('iss', $siteId, $monthStart, $monthStart);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ($row !== null) {
        $monthStats['sessions']  = (int) $row['sessions'];
        $monthStats['headcount'] = (int) $row['headcount'];
    }
    $stmt->close();
}

// 📄 Include shared header template
// 📋 The waiting message (#921). The record, save and delete handlers all send
//    the person here with a message, and until #529 round 2 this page never
//    printed one, so it appeared later on the record page instead.

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- 📋 Attendance Header -->
<?php
// 📱 #833: the title and its buttons may WRAP onto two lines, and so may the
//    buttons themselves. On a 320px phone the five buttons alone made a 407px
//    row and the page 570px wide, so it scrolled sideways (measured in Edge,
//    7 November 2026). Where the row fits on one
//    line nothing moves. Where it does not, the buttons go onto a line below
//    the title instead of squeezing it onto two, and `gap-2` keeps 8px
//    between them, so a row that only just fitted before may now wrap.
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-clipboard-list me-2"></i>Attendance</h1>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($mayViewReports === true): ?>
            <!-- 📄 The attendance spreadsheet (#529, D-106): offered to exactly
                 the people the download itself admits. -->
            <a href="<?php echo htmlspecialchars(Site::url('attendance/export'), ENT_QUOTES, 'UTF-8'); ?>?csrf_token=<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>"
               class="btn btn-outline-success" title="Export CSV">
                <i class="fa-solid fa-file-csv"></i>
            </a>
        <?php endif; ?>
        <?php if (App::isAdmin() === true): ?>
            <!-- 📊 The anonymous check-in spreadsheet (#525). A SEPARATE file
                 from the one beside it, because the two have different columns
                 and because "anonymous check-ins are never merged into the
                 named attendance record" should be literally true in the files
                 as well as on the screens. Administrators only, whatever the
                 organisation's visibility setting says — a file leaves the
                 building, and unlike the screens it names the events. -->
            <a href="<?php echo htmlspecialchars(Site::url('attendance/export/anonymous'), ENT_QUOTES, 'UTF-8'); ?>?csrf_token=<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>"
               class="btn btn-outline-info" title="Download the anonymous check-in counts (administrators only)">
                <i class="fa-solid fa-door-open"></i>
            </a>
        <?php endif; ?>
        <a href="<?php echo htmlspecialchars(Site::url('attendance/record'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-success">
            <i class="fa-solid fa-plus me-1"></i> Record Attendance
        </a>
        <?php if (App::isAdmin() === true): ?>
            <a href="<?php echo htmlspecialchars(Site::url('attendance/manage'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary">
                <i class="fa-solid fa-gear me-1"></i> Manage Types
            </a>
            <!-- ⚙️ The way in to the anonymous check-in settings (#525). This
                 link is NOT optional. /admin/settings/organisation was shipped
                 with nothing anywhere linking to it, so it can only be reached
                 by typing its address and almost nobody knows it exists. A new
                 page with the same problem would be a second one. -->
            <a href="<?php echo htmlspecialchars(Site::url('admin/settings/attendance'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary"
               title="Who may see the anonymous check-in counts">
                <i class="fa-solid fa-door-open me-1"></i> Check-in counts
            </a>
        <?php endif; ?>
    </div>
</div>

<!-- 📊 Monthly Stats Cards -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h3 class="mb-1"><?php echo (int) $monthStats['sessions']; ?></h3>
                <small class="text-muted">Sessions This Month</small>
            </div>
        </div>
    </div>
    <?php if ($mayViewReports === true): ?>
    <div class="col-6 col-md-3">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h3 class="mb-1"><?php echo number_format($monthStats['headcount']); ?></h3>
                <small class="text-muted">Total Headcount This Month</small>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <div class="col-6 col-md-3">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <h3 class="mb-1"><?php echo (int) $totalRows; ?></h3>
                <small class="text-muted">Total Sessions (All Time)</small>
            </div>
        </div>
    </div>
    <?php if ($mayViewReports === true): ?>
    <div class="col-6 col-md-3">
        <div class="card text-center shadow-sm">
            <div class="card-body">
                <a href="<?php echo htmlspecialchars(Site::url('attendance/report'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm w-100">
                    <i class="fa-solid fa-chart-bar me-1"></i> View Reports
                </a>
                <small class="text-muted d-block mt-1">Trends &amp; Insights</small>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- 🔍 Filters -->
<form method="get" action="<?php echo htmlspecialchars(Site::url('attendance'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2 mb-4">
    <div class="col-12 col-md-3">
        <select name="type" class="form-select form-select-sm">
            <option value="">All Service Types</option>
            <?php foreach ($serviceTypes as $st): ?>
                <?php
                $optLabel = AttendanceRules::typeLabel($typeMap, (int) $st['serviceTypeID']);
                if ($optLabel === '') {
                    $optLabel = $classMap[(int) $st['serviceTypeID']]['typeName'];
                }
                $optPath = AttendanceRules::typeFullPath($typeMap, (int) $st['serviceTypeID']);
                ?>
                <option value="<?php echo (int) $st['serviceTypeID']; ?>"
                    title="<?php echo htmlspecialchars($optPath, ENT_QUOTES, 'UTF-8'); ?>"
                    <?php echo ($filterType === (string) $st['serviceTypeID']) ? 'selected' : ''; ?>>
                    <?php echo str_repeat('&nbsp;&nbsp;&nbsp;', (int) $st['depth']); ?><?php echo htmlspecialchars($optLabel, ENT_QUOTES, 'UTF-8'); ?><?php echo $st['inactive'] === true ? ' (inactive)' : ''; ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-6 col-md-2">
        <input type="date" name="from" class="form-control form-control-sm"
               value="<?php echo htmlspecialchars($filterFrom, ENT_QUOTES, 'UTF-8'); ?>" placeholder="From">
    </div>
    <div class="col-6 col-md-2">
        <input type="date" name="to" class="form-control form-control-sm"
               value="<?php echo htmlspecialchars($filterTo, ENT_QUOTES, 'UTF-8'); ?>" placeholder="To">
    </div>
    <div class="col-12 col-md-2">
        <button type="submit" class="btn btn-sm btn-outline-primary w-100">
            <i class="fa-solid fa-filter me-1"></i> Filter
        </button>
    </div>
    <?php if ($filterType !== '' || $filterFrom !== '' || $filterTo !== ''): ?>
        <div class="col-12 col-md-2">
            <a href="<?php echo htmlspecialchars(Site::url('attendance'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm btn-outline-secondary w-100">
                <i class="fa-solid fa-xmark me-1"></i> Clear
            </a>
        </div>
    <?php endif; ?>
</form>

<!-- 📋 Session list. The Headcount column and the Edit button are drawn only
     for $mayViewReports (D-109); without the column the Event column takes its
     width, so the row still fills the line. -->
<?php if (count($sessions) === 0): ?>
    <div class="alert alert-info">
        <i class="fa-solid fa-circle-info me-1"></i>
        No attendance sessions found. <a href="<?php echo htmlspecialchars(Site::url('attendance/record'), ENT_QUOTES, 'UTF-8'); ?>" class="alert-link">Record your first attendance</a>.
    </div>
<?php else: ?>
    <div class="portal-data-list">
        <div class="portal-data-row portal-data-header d-none d-md-flex">
            <div class="col-md-2">Date</div>
            <div class="col-md-3">Service Type</div>
            <div class="col-md-<?php echo $mayViewReports === true ? 2 : 4; ?>">Event</div>
            <?php if ($mayViewReports === true): ?>
            <div class="col-md-2 text-center">Headcount</div>
            <?php endif; ?>
            <div class="col-md-1">Recorder</div>
            <div class="col-md-2 text-end">Actions</div>
        </div>

        <?php foreach ($sessions as $sess): ?>
            <?php
            $sessDate = new DateTime($sess['sessionDate']);
            $isToday  = $sessDate->format('Y-m-d') === date('Y-m-d');
            ?>
            <div class="portal-data-row">
                <div class="col-12 col-md-2">
                    <span class="d-md-none fw-semibold">Date: </span>
                    <strong><?php echo htmlspecialchars($sessDate->format('D, j M Y'), ENT_QUOTES, 'UTF-8'); ?></strong>
                    <?php if ($sess['sessionTime'] !== null && $sess['sessionTime'] !== ''): ?>
                        <?php
                        // 🕐 A time on a CLOCK, never turned into a moment. This
                        //    read `date('g:i A', strtotime(...))`, which is an
                        //    hour out on the morning the clocks go forward:
                        //    `strtotime('01:30')` resolves against TODAY, and
                        //    01:30 does not exist that day, so PHP moved it to
                        //    02:30 (#777, #549's mistake 1). Measured.
                        ?>
                        <br><small class="text-muted"><?php echo htmlspecialchars(I18n::formatClockTime((string) $sess['sessionTime']), ENT_QUOTES, 'UTF-8'); ?></small>
                    <?php endif; ?>
                    <?php if ($isToday === true): ?>
                        <span class="badge bg-success ms-1">Today</span>
                    <?php endif; ?>
                </div>
                <div class="col-12 col-md-3">
                    <span class="d-md-none fw-semibold">Service: </span>
                    <?php
                    // 🏷️ A class shows its parent's short code ("SS: Youth / Young Adult"); the whole path
                    //    is in the hover text and the accessible name (D-296).
                    $typeLabel = AttendanceRules::typeLabel($typeMap, (int) $sess['typeId']);
                    $typePath  = AttendanceRules::typeFullPath($typeMap, (int) $sess['typeId']);
                    if ($typeLabel === '') {
                        $typeLabel = (string) $sess['serviceTypeName'];
                        $typePath  = $typeLabel;
                    }
                    ?>
                    <span class="badge bg-secondary" title="<?php echo htmlspecialchars($typePath, ENT_QUOTES, 'UTF-8'); ?>"
                          aria-label="<?php echo htmlspecialchars($typePath, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($typeLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="col-12 col-md-<?php echo $mayViewReports === true ? 2 : 4; ?>">
                    <span class="d-md-none fw-semibold">Event: </span>
                    <?php
                    // 📝 The linked event's name; else, for a type that must say what it
                    //    was ("Other"), its Notes; else a dash. AttendanceRules decides.
                    $evShown = AttendanceRules::listingEvent(
                        $sess['eventName'] !== null ? (string) $sess['eventName'] : null,
                        AttendanceRules::typeNeedsNote((string) $sess['typeSlug']),
                        $sess['notes'] !== null ? (string) $sess['notes'] : null
                    );
                    ?>
                    <small<?php echo $evShown['title'] !== '' ? ' title="' . htmlspecialchars($evShown['title'], ENT_QUOTES, 'UTF-8') . '"' : ''; ?>><?php echo htmlspecialchars($evShown['text'], ENT_QUOTES, 'UTF-8'); ?></small>
                </div>
                <?php if ($mayViewReports === true): ?>
                <div class="col-12 col-md-2 text-md-center">
                    <span class="d-md-none fw-semibold">Headcount: </span>
                    <span class="badge bg-primary fs-6"><?php echo number_format((int) $sess['totalCount']); ?></span>
                </div>
                <?php endif; ?>
                <div class="col-12 col-md-1">
                    <span class="d-md-none fw-semibold">Recorder: </span>
                    <small><?php echo htmlspecialchars($sess['recorderName'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></small>
                </div>
                <div class="col-12 col-md-2 text-md-end mt-2 mt-md-0">
                    <?php if ($mayViewReports === true): ?>
                    <a href="<?php echo htmlspecialchars(Site::url('attendance/record'), ENT_QUOTES, 'UTF-8'); ?>?edit=<?php echo (int) $sess['sessionID']; ?>"
                       class="btn btn-sm btn-outline-primary me-1" title="Edit">
                        <i class="fa-solid fa-pen"></i>
                    </a>
                    <?php endif; ?>
                    <?php // 🔒 D-114: the delete control only for those the handler lets delete THIS session. ?>
                    <?php if (AttendanceAccess::decideDelete($mayViewReports, (int) ($sess['createdByID'] ?? 0), $viewerId) === true): ?>
                    <form method="post" action="<?php echo htmlspecialchars(Site::url('attendance/record/delete'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="sessionID" value="<?php echo (int) $sess['sessionID']; ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete"
                                data-confirm="Delete this attendance record?" data-confirm-destructive="true">
                            <i class="fa-solid fa-trash"></i>
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- 📖 Pagination -->
    <?php if ($totalPages > 1): ?>
        <?php
        // 📱 #833 round 2: the page list WRAPS. With seven or more pages of
        //    sessions it was wider than a 320px phone (about 308px of links in
        //    296px of space), and the whole page scrolled sideways. The same
        //    `flex-wrap` as announcements/index.php's.
        ?>
        <nav aria-label="Attendance pagination" class="mt-4">
            <ul class="pagination justify-content-center flex-wrap">
                <?php
                $baseUrl = Site::url('attendance') . '?' . http_build_query(array_filter([
                    'type' => $filterType,
                    'from' => $filterFrom,
                    'to'   => $filterTo,
                ]));
                $sep = '&';
                ?>
                <li class="page-item <?php echo ($page <= 1) ? 'disabled' : ''; ?>">
                    <a class="page-link" href="<?php echo htmlspecialchars($baseUrl . $sep . 'page=' . ($page - 1), ENT_QUOTES, 'UTF-8'); ?>">&laquo;</a>
                </li>
                <?php
                // ONE "…" for each run of hidden pages (#852 item 1). This used to
                // print one at page 4 and another at page N-3, so with 8 pages page
                // 1 showed « 1 2 3 … … 6 7 8 »: both were hidden and next to each
                // other. $inGap says the last thing printed was already a "…".
                $inGap = false;
                ?>
                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                    <?php if ($i <= 3 || $i >= $totalPages - 2 || abs($i - $page) <= 1): $inGap = false; ?>
                        <li class="page-item <?php echo ($i === $page) ? 'active' : ''; ?>">
                            <a class="page-link" href="<?php echo htmlspecialchars($baseUrl . $sep . 'page=' . $i, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $i; ?></a>
                        </li>
                    <?php elseif ($inGap === false): $inGap = true; ?>
                        <li class="page-item disabled"><span class="page-link">&hellip;</span></li>
                    <?php endif; ?>
                <?php endfor; ?>
                <li class="page-item <?php echo ($page >= $totalPages) ? 'disabled' : ''; ?>">
                    <a class="page-link" href="<?php echo htmlspecialchars($baseUrl . $sep . 'page=' . ($page + 1), ENT_QUOTES, 'UTF-8'); ?>">&raquo;</a>
                </li>
            </ul>
        </nav>
    <?php endif; ?>
<?php endif; ?>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
