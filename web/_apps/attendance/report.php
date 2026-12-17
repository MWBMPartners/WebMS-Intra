<?php
// Path: public_html/attendance/report.php
/**
 * -----------------------------------------------------------------------------
 * Attendance Tracker — Reports & Trends 📊 (rewritten for D-297, package R-3)
 * -----------------------------------------------------------------------------
 * Shows the attendance totals for ANY two dates (with year and month
 * shortcuts, and the old `?year=&month=` links still working), grouped by
 * month, week or service type, optionally split by service type, class or age
 * group, and optionally set beside a second period.
 *
 * EVERY FIGURE COMES FROM ONE PLACE, `AttendanceReport`. This page works out
 * nothing of its own: it asks the class, then draws. The PDF and the
 * spreadsheet ask the same class, so the three cannot disagree. `notes` is not
 * read here or there, so a Note can never reach this page.
 *
 * THE CHART AND THE TABLE. The table under the chart is drawn by PHP, always.
 * The chart is drawn by the browser (Chart.js, the portal's own copy) from a
 * data block written below, and only when JavaScript runs; with it off, or if
 * Chart.js cannot load, the page says so in one sentence and the table is all
 * there. Chart type, switching a series off and the arrow keys are handled by
 * `assets/js/attendance-report.js`; changing the dates or the grouping is an
 * ordinary page load, so the address can be bookmarked.
 *
 * WHO MAY OPEN IT: unchanged since D-106 (#529): `AttendanceAccess::
 * mayViewTotals()`, and everybody else gets the ordinary 404.
 *
 * ANONYMOUS CHECK-INS are shown for the same dates but are counted on a
 * different basis, say so, and are NEVER in the chart, the PDF or the
 * spreadsheet.
 *
 * @package   Portal\Attendance
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\AnonymousCheckins;
use Portal\Core\App;
use Portal\Core\Asset;
use Portal\Core\Auth;
use Portal\Core\AttendanceAccess;
use Portal\Core\AttendanceReport;
use Portal\Core\AttendanceReportFormats;
use Portal\Core\I18n;
use Portal\Core\Pdf;
use Portal\Core\Router;
use Portal\Core\Site;

// 📌 Page metadata
$pageTitle   = 'Attendance Reports';
$pageSection = 'attendance';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Attendance' => Site::url('attendance'), 'Reports' => ''];

// 🛡️ Ensure session
Auth::ensureSession();
if (Auth::check() === false) {
    Auth::requireLogin();
    return;
}

// -----------------------------------------------------------------------------
// 🔒 #529 — who may open this page at all (D-106, the owner, 10 November 2026)
// -----------------------------------------------------------------------------
// The organisation's administrators, plus whoever it points the permission
// "See the attendance totals" (`attendance.reports`) at on Admin, Roles.
// AttendanceAccess::mayViewTotals() is the ONE place that decides it; this
// page, the spreadsheets and the attendance page's own cards all ask it, so
// they cannot disagree. EVERYBODY ELSE GETS THE ORDINARY "PAGE NOT FOUND"
// (404), the same answer as an address that does not exist (D-106).
$siteId   = Site::id();
$viewerId = (int) ($_SESSION['user_id'] ?? 0);

if (AttendanceAccess::mayViewTotals($mysqli, $viewerId, $siteId, App::isAdmin(), App::isRootAdmin()) === false) {
    Router::renderError(404);
    return;
}

// -----------------------------------------------------------------------------
// 📅 What was asked, checked
// -----------------------------------------------------------------------------
// "Today" is the organisation's own day (its clock, not the server's). A bad
// value is described in `$asked['problems']` and replaced by the default; the
// class never throws and never writes to the error log for one.
$today  = AttendanceReport::todayFor(new DateTimeZone(Site::timezone()));
$asked  = AttendanceReport::choices($_GET, $today);
$c      = $asked['choices'];
$report = AttendanceReport::figures($mysqli, $siteId, $c);
/** @var array<string, mixed> $main */
$main       = $report['main'];
$cmp        = $report['compare'];
$comparison = $report['comparison'];
$comparing  = $cmp !== null && $comparison !== null;

$e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$n = static fn (int|float $v, int $d = 0): string => I18n::formatNumber($v, $d);
/** A day as words, from the plain text day (never through a moment, so no clock change can move it). */
$dayWords = static fn (string $day): string => I18n::formatClockDateTime($day . ' 00:00:00', 'j M Y');
/** An average, or a dash where there is none. */
$avg = static fn (mixed $v): string => $v === null ? '–' : I18n::formatNumber((float) $v, 1);
$rangeWords = static fn (string $from, string $to): string => $from === $to ? $dayWords($from) : $dayWords($from) . ' to ' . $dayWords($to);

// -----------------------------------------------------------------------------
// 🧭 What this organisation can choose from
// -----------------------------------------------------------------------------
// Class, age-group and "who" choices are offered only where the organisation
// has classes, age groups or split lines (plan 2.1). The service types are read
// in the administrator's order so a colour belongs to a type, not to its size.
$hasClasses = false;
$hasAge     = false;
$hasWho     = false;
$typeRank   = [];
$stmt = $mysqli->prepare(
    'SELECT `serviceTypeID`, `parentID`, `ageGroup` FROM `tblAttendanceServiceTypes` '
    . 'WHERE `siteID` = ? ORDER BY `sortOrder`, `typeName`, `serviceTypeID`'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $typeRank[(int) $r['serviceTypeID']] = count($typeRank);
        if ($r['parentID'] !== null) {
            $hasClasses = true;
        }
        if ($r['ageGroup'] !== null) {
            $hasAge = true;
        }
    }
    $stmt->close();
}
$stmt = $mysqli->prepare(
    'SELECT 1 FROM `tblAttendanceCounts` c INNER JOIN `tblAttendanceSessions` s ON s.`sessionID` = c.`sessionID` '
    . 'WHERE s.`siteID` = ? AND c.`who` IS NOT NULL LIMIT 1'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $hasWho = $stmt->get_result()->num_rows > 0;
    $stmt->close();
}

$years = [];
$stmt  = $mysqli->prepare(
    'SELECT DISTINCT YEAR(`sessionDate`) AS y FROM `tblAttendanceSessions` WHERE `isDeleted` = 0 AND `siteID` = ? ORDER BY y DESC'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $years[] = (int) $r['y'];
    }
    $stmt->close();
}
$thisYear = (int) substr($today, 0, 4);
if (in_array($thisYear, $years, true) === false) {
    $years[] = $thisYear;
}
rsort($years);

$monthNames = [
    1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June',
    7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
];

// -----------------------------------------------------------------------------
// 🔗 Addresses: the same choices carried to every link on the page
// -----------------------------------------------------------------------------
/**
 * The query text for a set of choices (dates, grouping, split, who, comparison).
 *
 * @param array<string, string> $over Values that replace the current ones.
 */
$query = static function (array $over = []) use ($c): string {
    $q = array_merge([
        'from' => $c['from'], 'to' => $c['to'], 'group' => $c['group'], 'split' => $c['split'],
        'who' => $c['who'], 'compare' => $c['compare'],
    ], $over);
    if (($q['compare'] ?? 'none') === 'custom') {
        $q += ['compareFrom' => $c['compareFrom'], 'compareTo' => $c['compareTo']];
    }

    return http_build_query($q);
};
$reportUrl = Site::url('attendance/report');
$here      = $reportUrl . '?' . $query();

// Shortcuts, all worked out on plain days in UTC (which has no clock changes).
$utc     = new DateTimeZone('UTC');
$first   = new DateTimeImmutable(substr($today, 0, 8) . '01', $utc);
$lastDay = static fn (DateTimeImmutable $d): string => $d->modify('last day of this month')->format('Y-m-d');
$shortcuts = [
    'This month'     => [$first->format('Y-m-d'), $lastDay($first)],
    'Last month'     => [$first->modify('-1 month')->format('Y-m-d'), $lastDay($first->modify('-1 month'))],
    'This year'      => [$thisYear . '-01-01', $thisYear . '-12-31'],
    'Last year'      => [($thisYear - 1) . '-01-01', ($thisYear - 1) . '-12-31'],
    'Last 12 months' => [$first->modify('-11 months')->format('Y-m-d'), $today],
];

// 📄 The formats this organisation may use for the PDF (ready-made, its own, and
// "As on screen" only where an administrator switched it on). Others are hidden.
$pdfFormats = [];
foreach (AttendanceReportFormats::listFor($mysqli, Site::id()) as $f) {
    if ($f['readable'] === true && $f['isActive'] === true && ($f['needsClasses'] === false || $hasClasses === true)) {
        $pdfFormats[] = ['key' => (string) $f['key'], 'name' => (string) $f['name']];
    }
}
$csvUrl  = Site::url('attendance/report/csv') . '?' . $query();
$formats = Site::url('attendance/report/formats');

// -----------------------------------------------------------------------------
// 🎨 The chart's data (words and numbers made HERE, so words live in one place)
// -----------------------------------------------------------------------------
// Eight colours, picked to stay apart for people who cannot tell some colours
// apart. Four of the light ones are pale against white, so every figure is
// also in words (the table) and slices have a gap between them. A colour
// belongs to a type by the administrator's order, not by size.
$palette = [
    'light' => ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'],
    'dark'  => ['#338ced', '#e76624', '#00a888', '#d28e05', '#e24d8b', '#0aac23', '#9887ef', '#eb6263'],
];
$colourOfKey = static function (string $key) use ($typeRank): int {
    if (preg_match('/^(?:type|class):(\d+)$/', $key, $m) === 1 && isset($typeRank[(int) $m[1]]) === true) {
        return $typeRank[(int) $m[1]] % 8;
    }
    $age = ['age:children' => 0, 'age:youth' => 1, 'age:adult' => 2];

    return $age[$key] ?? -1;   // -1 is the neutral grey: "Other", "Not by class", "No age group"
};
/**
 * Keeps the first seven parts and folds the rest into one "Other (n types)",
 * for the CHART only (the table always shows every one).
 *
 * @param list<array{key: string, label: string, value: int, c: int}> $parts
 *
 * @return list<array{key: string, label: string, value: int, c: int}>
 */
$collapse = static function (array $parts): array {
    if (count($parts) <= 8) {
        return $parts;
    }
    $keep = array_slice($parts, 0, 7);
    $rest = array_slice($parts, 7);
    $sum  = 0;
    foreach ($rest as $p) {
        $sum += $p['value'];
    }
    $keep[] = ['key' => 'other', 'label' => 'Other (' . count($rest) . ' types)', 'value' => $sum, 'c' => -1];

    return $keep;
};

$byType  = $c['group'] === 'type';
$labels  = [];
$sets    = [];   // [{key,label,data,c}]
$pie     = ['labels' => [], 'data' => [], 'c' => [], 'keys' => []];
$topRows = [];
foreach ($main['tree'] as $r) {
    if ($r['kind'] === 'type' && $r['level'] === 0) {
        $topRows[] = $r;
    }
}
// Every type of EITHER period when comparing, so a type that stopped is still listed.
$treeShown = AttendanceReport::treeWithEarlier($main, $report['compare'] ?? null);
$topShown  = [];
foreach ($treeShown as $r) {
    if ($r['kind'] === 'type' && $r['level'] === 0) {
        $topShown[] = $r;
    }
}
$partsShown = [];
foreach ($main['parts'] as $p) {
    $partsShown[] = ['key' => $p['key'], 'label' => $p['label'], 'value' => (int) $p['headcount'], 'c' => $colourOfKey($p['key'])];
}
$partsChart = $collapse($partsShown);

if ($comparing === true && $byType === true) {
    $cmpTree = [];
    foreach ($comparison['tree'] as $r) {
        if ($r['level'] === 0) {
            $cmpTree[] = $r;
        }
    }
    foreach ($cmpTree as $r) {
        $labels[] = (string) $r['label'];
    }
    $sets[] = ['key' => 'main', 'label' => $rangeWords($c['from'], $c['to']), 'data' => array_map(static fn (array $r): int => (int) $r['headcount'], $cmpTree), 'c' => 0];
    $sets[] = ['key' => 'compare', 'label' => $rangeWords($c['compareFrom'], $c['compareTo']), 'data' => array_map(static fn (array $r): int => (int) $r['compareHeadcount'], $cmpTree), 'c' => 1];
} elseif ($comparing === true) {
    foreach ($comparison['bars'] as $b) {
        $a = (string) $b['mainLabel'];
        $z = (string) $b['compareLabel'];
        $labels[] = ($a !== '' && $z !== '' && $a !== $z) ? $a . ' / ' . $z : ($a !== '' ? $a : $z);
    }
    $sets[] = ['key' => 'main', 'label' => $rangeWords($c['from'], $c['to']), 'data' => array_map(static fn (array $b): int => (int) $b['headcount'], $comparison['bars']), 'c' => 0];
    $sets[] = ['key' => 'compare', 'label' => $rangeWords($c['compareFrom'], $c['compareTo']), 'data' => array_map(static fn (array $b): int => (int) $b['compareHeadcount'], $comparison['bars']), 'c' => 1];
} elseif ($byType === true) {
    $colours = [];
    foreach ($topRows as $r) {
        $labels[]  = (string) $r['label'];
        $colours[] = $colourOfKey('type:' . $r['nodeID']);
        $pie['labels'][] = (string) $r['label'];
        $pie['data'][]   = (int) $r['total']['headcount'];
        $pie['c'][]      = $colourOfKey('type:' . $r['nodeID']);
    }
    $sets[] = ['key' => 'headcount', 'label' => 'Headcount', 'data' => array_map(static fn (array $r): int => (int) $r['total']['headcount'], $topRows), 'c' => $colours];
} else {
    foreach ($main['series'] as $b) {
        $labels[] = (string) $b['label'] . ($b['partial'] === true ? ' (part)' : '');
    }
    if (count($partsChart) > 0) {
        foreach ($partsChart as $p) {
            $data = [];
            foreach ($main['series'] as $b) {
                if ($p['key'] === 'other') {
                    $sum = 0;
                    foreach (array_slice($partsShown, 7) as $q) {
                        $sum += (int) ($b['parts'][$q['key']] ?? 0);
                    }
                    $data[] = $sum;
                } else {
                    $data[] = (int) ($b['parts'][$p['key']] ?? 0);
                }
            }
            $sets[] = ['key' => $p['key'], 'label' => $p['label'], 'data' => $data, 'c' => $p['c']];
        }
        foreach ($partsChart as $p) {
            $pie['labels'][] = $p['label'];
            $pie['data'][]   = $p['value'];
            $pie['c'][]      = $p['c'];
        }
    } else {
        $sets[] = ['key' => 'headcount', 'label' => 'Headcount', 'data' => array_map(static fn (array $b): int => (int) $b['headcount'], $main['series']), 'c' => 0];
    }
}

// Which chart types are offered, and WHY one is not (the reason is printed, not only greyed).
$hasData   = (int) $main['totals']['records'] > 0;
$splitOn   = $c['split'] !== 'none' && count($partsChart) > 0;
$kinds = [
    'bar'      => ['label' => 'Bar', 'ok' => true, 'why' => ''],
    'line'     => ['label' => 'Line', 'ok' => $byType === false, 'why' => 'A line joins points in time, so it is offered only when grouping by month or week.'],
    'area'     => ['label' => 'Area', 'ok' => $byType === false && $comparing === false, 'why' => $byType === true ? 'An area joins points in time, so it is offered only when grouping by month or week.' : 'An area is not offered when comparing two periods.'],
    'stacked'  => ['label' => 'Stacked', 'ok' => $byType === false && $comparing === false && $splitOn === true, 'why' => $comparing === true ? 'Stacked bars are not offered when comparing two periods.' : ($byType === true ? 'Stacked bars need the figures grouped by month or week.' : 'Stacked bars need a split by service type, class or age group.')],
    'pie'      => ['label' => 'Pie', 'ok' => $comparing === false && ($byType === true || $splitOn === true), 'why' => $comparing === true ? 'A pie shows the shares of one period, so it is not offered when comparing two.' : 'A pie needs the figures grouped by service type, or a split by service type, class or age group.'],
    'doughnut' => ['label' => 'Doughnut', 'ok' => $comparing === false && ($byType === true || $splitOn === true), 'why' => $comparing === true ? 'A doughnut shows the shares of one period, so it is not offered when comparing two.' : 'A doughnut needs the figures grouped by service type, or a split by service type, class or age group.'],
];
if ($hasData === false) {
    foreach ($kinds as $k => $v) {
        $kinds[$k]['ok'] = false;
        $kinds[$k]['why'] = 'There are no attendance records in these dates, so there is nothing to draw.';
    }
}

// One sentence for a screen reader, from the same figures as the table.
$summary = 'There are no attendance records between ' . $rangeWords($c['from'], $c['to']) . '.';
if ($hasData === true) {
    $what  = $byType === true ? 'service type' : ($c['group'] === 'week' ? 'week' : ($c['group'] === 'year' ? 'year' : 'month'));
    $units = $byType === true ? $topRows : $main['series'];
    $hi    = null;
    $lo    = null;
    foreach ($units as $u) {
        $h = $byType === true ? (int) $u['total']['headcount'] : (int) $u['headcount'];
        if ($hi === null || $h > $hi[0]) {
            $hi = [$h, (string) $u['label']];
        }
        if ($lo === null || $h < $lo[0]) {
            $lo = [$h, (string) $u['label']];
        }
    }
    $summary = 'Headcount by ' . $what . ' from ' . $rangeWords($c['from'], $c['to']) . ': '
        . $n((int) $main['totals']['headcount']) . ' people in total across ' . $n((int) $main['totals']['records']) . ' records.';
    if ($hi !== null && $lo !== null) {
        $summary .= ' Highest: ' . $hi[1] . ', ' . $n($hi[0]) . '. Lowest: ' . $lo[1] . ', ' . $n($lo[0]) . '.';
    }
    if ($comparing === true) {
        $summary .= ' Compared with ' . $rangeWords($c['compareFrom'], $c['compareTo']) . ': ' . $n((int) $cmp['totals']['headcount']) . ' people.';
    }
}

$chartData = [
    'labels'      => $labels,
    'datasets'    => $sets,
    'pie'         => $pie,
    'kinds'       => $kinds,
    'defaultType' => 'bar',
    'summary'     => $summary,
    'storageKey'  => 'attendanceReportChart:' . $siteId,
    'palette'     => $palette,
    'words'       => ['noChart' => 'The chart could not be drawn here. The table below holds every figure.'],
];
$chartJson = (string) json_encode(
    $chartData,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE
);

// -----------------------------------------------------------------------------
// 🚪 Anonymous check-ins (#525) — for the same dates, never in a chart or file
// -----------------------------------------------------------------------------
// Who may see the ANONYMOUS section is decided by its OWN setting and can only
// narrow from the page's gate (see AnonymousCheckins::mayView). It shows the
// organisation's TOTALS and a line per month, never an event name, and there
// is no single event here so "this event's coordinator" cannot be tested:
// `$isEventScoped` is false, which makes the administrators-and-coordinators
// choice mean administrators only on this page.
$anonChoice  = AnonymousCheckins::readVisibilityChoice($siteId);
$mayViewAnon = AnonymousCheckins::mayView($anonChoice, true, App::isAdmin(), false, false);
$anon        = null;
if ($mayViewAnon === true) {
    $anon = AnonymousCheckins::summaryForRange($mysqli, $siteId, $c['from'], $c['to']);
}

$totals = $main['totals'];
$typesUsed = 0;
foreach ($main['tree'] as $r) {
    if ($r['kind'] === 'type' && $r['nodeID'] > 0 && (int) $r['direct']['records'] > 0) {
        $typesUsed++;
    }
}

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$nonce = App::cspNonce();
?>

<!-- 📊 Reports Header -->
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <h1 class="mb-0"><i class="fa-solid fa-chart-bar me-2"></i>Attendance Reports</h1>
    <div class="d-flex flex-wrap gap-2">
        <a href="<?php echo $e($csvUrl); ?>" class="btn btn-outline-secondary" data-testid="report-csv">
            <i class="fa-solid fa-file-csv me-1"></i> Spreadsheet (CSV)
        </a>
        <form method="get" action="<?php echo $e(Site::url('attendance/report/pdf')); ?>" class="d-flex flex-wrap gap-2 align-items-center" data-testid="report-pdf-form" data-chart-form="1">
            <?php foreach (['from', 'to', 'group', 'split', 'who', 'compare'] as $k): ?>
                <input type="hidden" name="<?php echo $e($k); ?>" value="<?php echo $e((string) $c[$k]); ?>">
            <?php endforeach; ?>
            <?php if ($c['compare'] === 'custom'): ?>
                <input type="hidden" name="compareFrom" value="<?php echo $e((string) $c['compareFrom']); ?>">
                <input type="hidden" name="compareTo" value="<?php echo $e((string) $c['compareTo']); ?>">
            <?php endif; ?>
            <label class="visually-hidden" for="report-pdf-format">PDF report format</label>
            <select name="format" id="report-pdf-format" class="form-select w-auto" data-testid="report-pdf-format">
                <?php foreach ($pdfFormats as $pf): ?>
                    <option value="<?php echo $e($pf['key']); ?>"><?php echo $e($pf['name']); ?></option>
                <?php endforeach; ?>
            </select>
            <div class="form-check mb-0">
                <input class="form-check-input" type="checkbox" name="useDates" value="1" id="report-pdf-dates" checked>
                <label class="form-check-label" for="report-pdf-dates">Use the dates chosen above</label>
            </div>
            <button type="submit" class="btn btn-outline-secondary" data-testid="report-pdf">
                <i class="fa-solid fa-file-pdf me-1"></i> <?php echo Pdf::isInstalled() === true ? 'Download PDF' : 'Print report'; ?>
            </button>
        </form>
        <?php if (App::isAdmin() === true): ?>
            <a href="<?php echo $e($formats); ?>" class="btn btn-outline-secondary" data-testid="report-formats">
                <i class="fa-solid fa-sliders me-1"></i> Report formats
            </a>
        <?php endif; ?>
        <a href="<?php echo $e(Site::url('attendance')); ?>" class="btn btn-outline-secondary">
            <i class="fa-solid fa-arrow-left me-1"></i> Back
        </a>
    </div>
</div>

<?php foreach ($asked['problems'] as $problem): ?>
    <div class="alert alert-warning py-2" role="alert"><?php echo $e($problem); ?></div>
<?php endforeach; ?>

<!-- 📅 Choices: shortcuts, then dates and grouping -->
<div class="card mb-4">
    <div class="card-body">
        <p class="mb-2">
            <span class="fw-semibold me-2">Shortcuts:</span>
            <?php foreach ($shortcuts as $words => [$sf, $st]): ?>
                <a class="btn btn-sm btn-outline-primary me-1 mb-1" href="<?php echo $e($reportUrl . '?' . $query(['from' => $sf, 'to' => $st])); ?>"><?php echo $e($words); ?></a>
            <?php endforeach; ?>
        </p>
        <form method="get" action="<?php echo $e($reportUrl); ?>" class="row g-2 align-items-end mb-3" data-testid="report-month-form">
            <div class="col-6 col-md-2">
                <label class="form-label small mb-0" for="rep-year">Year</label>
                <select name="year" id="rep-year" class="form-select form-select-sm">
                    <?php foreach ($years as $y): ?>
                        <option value="<?php echo $y; ?>" <?php echo ($y === (int) substr($c['from'], 0, 4)) ? 'selected' : ''; ?>><?php echo $y; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small mb-0" for="rep-month">Month</label>
                <select name="month" id="rep-month" class="form-select form-select-sm">
                    <option value="0">Whole year</option>
                    <?php foreach ($monthNames as $m => $name): ?>
                        <option value="<?php echo $m; ?>"><?php echo $e($name); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-2">
                <button type="submit" class="btn btn-sm btn-outline-primary w-100">Show that year or month</button>
            </div>
        </form>

        <form method="get" action="<?php echo $e($reportUrl); ?>" class="row g-2 align-items-end" data-testid="report-form">
            <div class="col-6 col-md-2">
                <label class="form-label small mb-0" for="rep-from">From</label>
                <input type="date" class="form-control form-control-sm" id="rep-from" name="from" value="<?php echo $e($c['from']); ?>" required>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small mb-0" for="rep-to">To</label>
                <input type="date" class="form-control form-control-sm" id="rep-to" name="to" value="<?php echo $e($c['to']); ?>" required>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small mb-0" for="rep-group">Group by</label>
                <select name="group" id="rep-group" class="form-select form-select-sm">
                    <?php foreach (['month' => 'Month', 'week' => 'Week (Monday to Sunday)', 'type' => 'Service type'] as $v => $words): ?>
                        <option value="<?php echo $e($v); ?>" <?php echo $c['group'] === $v ? 'selected' : ''; ?>><?php echo $e($words); ?></option>
                    <?php endforeach; ?>
                    <?php if ($c['group'] === 'year'): ?>
                        <option value="year" selected>Year</option>
                    <?php endif; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small mb-0" for="rep-split">Break down by</label>
                <select name="split" id="rep-split" class="form-select form-select-sm">
                    <option value="none" <?php echo $c['split'] === 'none' ? 'selected' : ''; ?>>Nothing</option>
                    <option value="type" <?php echo $c['split'] === 'type' ? 'selected' : ''; ?>>Service type</option>
                    <?php if ($hasClasses === true || $c['split'] === 'class'): ?>
                        <option value="class" <?php echo $c['split'] === 'class' ? 'selected' : ''; ?>>Class</option>
                    <?php endif; ?>
                    <?php if ($hasAge === true || $c['split'] === 'age'): ?>
                        <option value="age" <?php echo $c['split'] === 'age' ? 'selected' : ''; ?>>Age group</option>
                    <?php endif; ?>
                </select>
            </div>
            <?php if ($hasWho === true || $c['who'] !== 'everyone'): ?>
                <div class="col-6 col-md-2">
                    <label class="form-label small mb-0" for="rep-who">Who</label>
                    <select name="who" id="rep-who" class="form-select form-select-sm">
                        <option value="everyone" <?php echo $c['who'] === 'everyone' ? 'selected' : ''; ?>>Everyone</option>
                        <option value="no-helpers" <?php echo $c['who'] === 'no-helpers' ? 'selected' : ''; ?>>Without teachers and parents</option>
                    </select>
                </div>
            <?php endif; ?>
            <div class="col-6 col-md-2">
                <label class="form-label small mb-0" for="rep-compare">Compare with</label>
                <select name="compare" id="rep-compare" class="form-select form-select-sm">
                    <?php foreach (['none' => 'Nothing', 'previous' => 'The period before', 'last-year' => 'The same dates last year', 'custom' => 'Dates of my own'] as $v => $words): ?>
                        <option value="<?php echo $e($v); ?>" <?php echo $c['compare'] === $v ? 'selected' : ''; ?>><?php echo $e($words); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small mb-0" for="rep-cfrom">Second period from</label>
                <input type="date" class="form-control form-control-sm" id="rep-cfrom" name="compareFrom" value="<?php echo $e($c['compareFrom']); ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small mb-0" for="rep-cto">Second period to</label>
                <input type="date" class="form-control form-control-sm" id="rep-cto" name="compareTo" value="<?php echo $e($c['compareTo']); ?>">
            </div>
            <div class="col-12 col-md-2">
                <button type="submit" class="btn btn-sm btn-primary w-100"><i class="fa-solid fa-magnifying-glass me-1"></i> Show report</button>
            </div>
            <div class="col-12">
                <small class="text-muted">The two dates under &ldquo;Second period&rdquo; are used only when you choose &ldquo;Dates of my own&rdquo;. A week runs Monday to Sunday and is named by its Monday.</small>
            </div>
        </form>
    </div>
</div>

<p class="text-muted mb-3" data-testid="report-range">
    Showing <strong><?php echo $e($rangeWords($c['from'], $c['to'])); ?></strong>
    <?php if ($comparing === true): ?>
        , compared with <strong><?php echo $e($rangeWords($c['compareFrom'], $c['compareTo'])); ?></strong>
    <?php endif; ?>
    (<?php echo $n((int) $totals['dates']); ?> different days with a record).
    <?php if ($comparing === true && $comparison['lengthNote'] !== ''): ?>
        <?php echo $e($comparison['lengthNote']); ?>
    <?php endif; ?>
</p>

<?php foreach ($main['warnings'] as $w): ?>
    <div class="alert alert-info py-2" role="status"><?php echo $e($w); ?></div>
<?php endforeach; ?>
<?php if ($comparing === true): ?>
    <?php foreach ($cmp['warnings'] as $w): ?>
        <div class="alert alert-info py-2" role="status">Second period: <?php echo $e($w); ?></div>
    <?php endforeach; ?>
<?php endif; ?>

<!-- 📊 Summary Cards -->
<div class="row g-3 mb-4" data-testid="report-cards">
    <?php
    $cardRows = [
        ['Total Sessions', $n((int) $totals['records']), 'records'],
        ['Total Headcount', $n((int) $totals['headcount']), 'headcount'],
        ['Avg per Session', $n($totals['records'] > 0 ? (int) round($totals['headcount'] / $totals['records']) : 0), null],
        ['Service Types Used', $n($typesUsed), null],
    ];
    foreach ($cardRows as [$cardLabel, $cardValue, $cmpKey]):
        ?>
        <div class="col-6 col-md-3">
            <div class="card text-center shadow-sm h-100">
                <div class="card-body">
                    <h3 class="mb-1"><?php echo $e($cardValue); ?></h3>
                    <small class="text-muted"><?php echo $e($cardLabel); ?></small>
                    <?php if ($comparing === true && $cmpKey !== null): ?>
                        <?php $ct = $comparison['totals'][$cmpKey]; ?>
                        <div class="small mt-1">Earlier: <?php echo $n((int) $ct['earlier']); ?>
                            (<?php echo $ct['percent'] === null ? $e($ct['note']) : ($ct['change'] >= 0 ? '+' : '') . $n((int) $ct['change']) . ', ' . ($ct['percent'] >= 0 ? '+' : '') . $n((float) $ct['percent'], 1) . '%'; ?>)</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- 📈 The chart, with its own table under it -->
<div class="card mb-4" data-testid="report-chart-card">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="h5 mb-0">Chart</h2>
        <div class="btn-group btn-group-sm" role="group" aria-label="Chart type" id="attendance-report-types" hidden>
            <?php foreach ($kinds as $k => $kv): ?>
                <button type="button" class="btn btn-outline-secondary" data-chart-type="<?php echo $e($k); ?>"
                        aria-pressed="false" <?php echo $kv['ok'] === true ? '' : 'disabled'; ?>
                        <?php echo $kv['ok'] === true ? '' : 'title="' . $e($kv['why']) . '"'; ?>><?php echo $e($kv['label']); ?></button>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="card-body">
        <p class="text-muted small" id="attendance-report-fallback" data-testid="report-fallback">
            The chart needs JavaScript. Without it, the table below holds every figure.
        </p>
        <div id="attendance-report-chartbox" hidden>
            <div class="ratio ratio-16x9">
                <canvas id="attendance-report-canvas" role="img" tabindex="0"
                        aria-label="<?php echo $e($summary); ?>"
                        aria-describedby="attendance-report-keys"></canvas>
            </div>
            <div id="attendance-report-legend" class="d-flex flex-wrap gap-2 mt-2" role="group" aria-label="Show or hide a part of the chart"></div>
            <p class="small text-muted mt-2 mb-0" id="attendance-report-keys">
                Left and right arrow keys move along the chart and read out each figure. Turning a part off here hides it in the chart only;
                the table and the totals do not change.
                <?php foreach ($kinds as $kv): ?>
                    <?php if ($kv['ok'] === false && $hasData === true): ?>
                        <br><?php echo $e($kv['label']); ?> is not offered: <?php echo $e($kv['why']); ?>
                    <?php endif; ?>
                <?php endforeach; ?>
                The chart type is remembered on this device.
            </p>
            <div class="visually-hidden" id="attendance-report-status" role="status" aria-live="polite"></div>
        </div>
        <p class="small mt-3 mb-0"><a href="#attendance-report-table">Go to the table of these figures</a></p>
    </div>
</div>

<div class="card mb-4" id="attendance-report-table" data-testid="report-chart-table">
    <div class="card-header">
        <h2 class="h5 mb-0">
            <?php echo $byType === true ? 'Headcount by service type' : 'Headcount by ' . ($c['group'] === 'week' ? 'week' : ($c['group'] === 'year' ? 'year' : 'month')); ?>
            — <?php echo $e($rangeWords($c['from'], $c['to'])); ?>
        </h2>
    </div>
    <div class="card-body">
        <?php if ($hasData === false): ?>
            <p class="mb-0 text-muted">No attendance records in these dates.</p>
        <?php elseif ($byType === true): ?>
            <p class="small text-muted">By service type, the full list with subtotals is the table further down.</p>
            <div class="portal-data-list">
                <div class="portal-data-row portal-data-header d-none d-md-flex">
                    <div class="col-md-5">Service type</div>
                    <div class="col-md-3 text-center">Records</div>
                    <div class="col-md-4 text-center">Headcount<?php echo $comparing === true ? ' (earlier, change)' : ''; ?></div>
                </div>
                <?php foreach ($topShown as $r): ?>
                    <?php
                    $cmpRow = null;
                    if ($comparing === true) {
                        foreach ($comparison['tree'] as $cr) {
                            if ($cr['nodeID'] === $r['nodeID']) {
                                $cmpRow = $cr;
                            }
                        }
                    }
                    ?>
                    <div class="portal-data-row">
                        <div class="col-12 col-md-5"><strong><?php echo $e($r['label']); ?></strong></div>
                        <div class="col-12 col-md-3 text-md-center"><span class="d-md-none fw-semibold">Records: </span><?php echo $n((int) $r['total']['records']); ?></div>
                        <div class="col-12 col-md-4 text-md-center"><span class="d-md-none fw-semibold">Headcount: </span><strong><?php echo $n((int) $r['total']['headcount']); ?></strong>
                            <?php if ($cmpRow !== null): ?>
                                (<?php echo $n((int) $cmpRow['compareHeadcount']); ?>, <?php echo $cmpRow['percent'] === null ? $e($cmpRow['note']) : (($cmpRow['change'] >= 0 ? '+' : '') . $n((int) $cmpRow['change']) . ', ' . ($cmpRow['percent'] >= 0 ? '+' : '') . $n((float) $cmpRow['percent'], 1) . '%'); ?>)
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="portal-data-list">
                <div class="portal-data-row portal-data-header d-none d-md-flex">
                    <div class="col-md-3"><?php echo $c['group'] === 'week' ? 'Week' : ($c['group'] === 'year' ? 'Year' : 'Month'); ?></div>
                    <div class="col-md-1 text-center">Records</div>
                    <div class="col-md-1 text-center">Dates</div>
                    <div class="col-md-2 text-center">Headcount</div>
                    <div class="col-md-2 text-center">Avg / record</div>
                    <div class="col-md-3 text-center">Avg / date</div>
                </div>
                <?php foreach ($main['series'] as $i => $b): ?>
                    <div class="portal-data-row <?php echo (int) $b['records'] === 0 ? 'opacity-50' : ''; ?>">
                        <div class="col-12 col-md-3"><strong><?php echo $e($b['label']); ?></strong><?php echo $b['partial'] === true ? ' <span class="text-muted">(part ' . $e($c['group'] === 'week' ? 'week' : ($c['group'] === 'year' ? 'year' : 'month')) . ')</span>' : ''; ?></div>
                        <div class="col-6 col-md-1 text-md-center"><span class="d-md-none fw-semibold">Records: </span><?php echo $n((int) $b['records']); ?></div>
                        <div class="col-6 col-md-1 text-md-center"><span class="d-md-none fw-semibold">Dates: </span><?php echo $n((int) $b['dates']); ?></div>
                        <div class="col-6 col-md-2 text-md-center"><span class="d-md-none fw-semibold">Headcount: </span><strong><?php echo $n((int) $b['headcount']); ?></strong></div>
                        <div class="col-6 col-md-2 text-md-center"><span class="d-md-none fw-semibold">Avg / record: </span><?php echo $e($avg($b['averagePerRecord'])); ?></div>
                        <div class="col-12 col-md-3 text-md-center"><span class="d-md-none fw-semibold">Avg / date: </span><?php echo $e($avg($b['averagePerDate'])); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if ($comparing === true): ?>
                <h3 class="h6 mt-4">Compared with <?php echo $e($rangeWords($c['compareFrom'], $c['compareTo'])); ?></h3>
                <div class="portal-data-list">
                    <div class="portal-data-row portal-data-header d-none d-md-flex">
                        <div class="col-md-4">This period / the other</div>
                        <div class="col-md-2 text-center">Headcount</div>
                        <div class="col-md-2 text-center">Earlier</div>
                        <div class="col-md-4 text-center">Change</div>
                    </div>
                    <?php foreach ($comparison['bars'] as $b): ?>
                        <div class="portal-data-row">
                            <div class="col-12 col-md-4"><?php echo $e($b['mainLabel'] !== '' ? $b['mainLabel'] : '–'); ?> / <?php echo $e($b['compareLabel'] !== '' ? $b['compareLabel'] : '–'); ?></div>
                            <div class="col-6 col-md-2 text-md-center"><span class="d-md-none fw-semibold">Headcount: </span><strong><?php echo $n((int) $b['headcount']); ?></strong></div>
                            <div class="col-6 col-md-2 text-md-center"><span class="d-md-none fw-semibold">Earlier: </span><?php echo $n((int) $b['compareHeadcount']); ?></div>
                            <div class="col-12 col-md-4 text-md-center"><span class="d-md-none fw-semibold">Change: </span><?php echo $b['percent'] === null ? $e($b['note']) : (($b['change'] >= 0 ? '+' : '') . $n((int) $b['change']) . ' (' . ($b['percent'] >= 0 ? '+' : '') . $n((float) $b['percent'], 1) . '%)'); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (count($partsShown) > 0): ?>
                <h3 class="h6 mt-4">Headcount in each part, for each <?php echo $c['group'] === 'week' ? 'week' : ($c['group'] === 'year' ? 'year' : 'month'); ?></h3>
                <p class="small text-muted">Every part is listed here, even where the chart folds the smallest ones into &ldquo;Other&rdquo;.</p>
                <div class="portal-data-list">
                    <?php foreach ($main['series'] as $b): ?>
                        <div class="portal-data-row">
                            <div class="col-12 col-md-3"><strong><?php echo $e($b['label']); ?></strong></div>
                            <div class="col-12 col-md-9">
                                <?php
                                $bits = [];
                                foreach ($partsShown as $p) {
                                    $bits[] = $e($p['label']) . ': ' . $n((int) ($b['parts'][$p['key']] ?? 0));
                                }
                                echo implode(' · ', $bits);
                                ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<!-- 🌳 By Service Type, as a tree with subtotals -->
<?php if (count($treeShown) > 0): ?>
<div class="card mb-4" data-testid="report-tree">
    <div class="card-header">
        <h2 class="h5 mb-0">By Service Type — <?php echo $e($rangeWords($c['from'], $c['to'])); ?></h2>
    </div>
    <div class="card-body">
        <div class="portal-data-list">
            <div class="portal-data-row portal-data-header d-none d-md-flex">
                <div class="col-md-4">Service Type</div>
                <div class="col-md-1 text-center">Records</div>
                <div class="col-md-1 text-center">Dates</div>
                <div class="col-md-2 text-center">Total Headcount</div>
                <div class="col-md-2 text-center">Avg / record</div>
                <div class="col-md-2 text-center">Avg / date</div>
            </div>
            <?php foreach ($treeShown as $r): ?>
                <?php
                $cmpRow = null;
                if ($comparing === true && $r['kind'] === 'type') {
                    foreach ($comparison['tree'] as $cr) {
                        if ($cr['nodeID'] === $r['nodeID']) {
                            $cmpRow = $cr;
                        }
                    }
                }
                $indent = min(5, (int) $r['level']);
                $inside = $r['level'] > 0 && strpos((string) $r['path'], ': ') !== false ? substr((string) $r['path'], 0, (int) strrpos((string) $r['path'], ': ')) : '';
                ?>
                <div class="portal-data-row" data-node="<?php echo (int) $r['nodeID']; ?>" data-kind="<?php echo $e($r['kind']); ?>" data-level="<?php echo (int) $r['level']; ?>" data-label="<?php echo $e($r['label']); ?>">
                    <div class="col-12 col-md-4 ps-<?php echo $indent; ?>">
                        <?php if ($inside !== '' && $r['kind'] === 'type'): ?><span class="visually-hidden">inside <?php echo $e($inside); ?>: </span><?php endif; ?>
                        <?php if ($r['kind'] === 'direct'): ?><span class="visually-hidden">inside <?php echo $e($r['path']); ?>: </span><?php endif; ?>
                        <?php echo $r['kind'] === 'type' && $r['level'] === 0 ? '<strong>' : ''; ?><?php echo $e($r['label']); ?><?php echo $r['kind'] === 'type' && $r['level'] === 0 ? '</strong>' : ''; ?>
                        <?php if ($r['code'] !== '' && $r['kind'] === 'type'): ?><span class="badge bg-secondary-subtle text-body-secondary ms-1"><?php echo $e($r['code']); ?></span><?php endif; ?>
                        <?php if ($r['isActive'] === false): ?><span class="small text-muted"> (switched off)</span><?php endif; ?>
                    </div>
                    <div class="col-4 col-md-1 text-md-center"><span class="d-md-none fw-semibold">Records: </span><?php echo $n((int) $r['total']['records']); ?></div>
                    <div class="col-4 col-md-1 text-md-center"><span class="d-md-none fw-semibold">Dates: </span><?php echo $n((int) $r['total']['dates']); ?></div>
                    <div class="col-4 col-md-2 text-md-center"><span class="d-md-none fw-semibold">Headcount: </span><strong><?php echo $n((int) $r['total']['headcount']); ?></strong>
                        <?php if ($cmpRow !== null): ?>
                            <br><small class="text-muted">Earlier <?php echo $n((int) $cmpRow['compareHeadcount']); ?>,
                                <?php echo $cmpRow['percent'] === null ? $e($cmpRow['note']) : (($cmpRow['change'] >= 0 ? '+' : '') . $n((int) $cmpRow['change']) . ' (' . ($cmpRow['percent'] >= 0 ? '+' : '') . $n((float) $cmpRow['percent'], 1) . '%)'); ?></small>
                        <?php endif; ?>
                    </div>
                    <div class="col-6 col-md-2 text-md-center"><span class="d-md-none fw-semibold">Avg / record: </span><?php echo $e($avg($r['total']['averagePerRecord'])); ?></div>
                    <div class="col-6 col-md-2 text-md-center"><span class="d-md-none fw-semibold">Avg / date: </span><?php echo $e($avg($r['total']['averagePerDate'])); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="small text-muted mt-3 mb-0">
            Each row's figures include everything inside it. <strong>Records</strong> counts each attendance record once, even where it has a
            count for several classes, and <strong>Dates</strong> counts different days, so a parent's rows can add up to more than the parent shows.
            <strong>Avg / record</strong> divides by records and can look small for a parent (ten class records on one day); <strong>Avg / date</strong>
            divides by different days.
        </p>
        <?php if (App::isAdmin() === true): ?>
            <p class="small text-muted mb-0">The Attendance page's own spreadsheet lists each record, including its notes; the spreadsheet above holds these figures and no notes.</p>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- 📊 By Group Label -->
<?php if (count($main['groups']) > 0): ?>
<div class="card mb-4" data-testid="report-groups">
    <div class="card-header">
        <h2 class="h5 mb-0">By Headcount Group — <?php echo $e($rangeWords($c['from'], $c['to'])); ?></h2>
    </div>
    <div class="card-body">
        <div class="row g-3">
            <?php foreach ($main['groups'] as $gb): ?>
                <div class="col-6 col-md-3">
                    <div class="card text-center">
                        <div class="card-body py-2">
                            <h4 class="mb-0"><?php echo $n((int) $gb['headcount']); ?></h4>
                            <small class="text-muted"><?php echo $e($gb['label']); ?></small>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="small text-muted mt-3 mb-0"><?php echo $e($main['groupNote']); ?></p>
    </div>
</div>
<?php endif; ?>

<!-- 🚪 Anonymous check-ins (#525) — the organisation's totals only, never an
     event name. See the long note beside $mayViewAnon above for why. -->
<?php if ($mayViewAnon === true && $anon !== null): ?>
<div class="card mb-4 border-info" data-testid="report-anonymous">
    <div class="card-header bg-body-tertiary">
        <h2 class="h5 mb-0">
            <i class="fa-solid fa-door-open me-2 text-info"></i>Anonymous check-ins at the door
            — <?php echo $e($rangeWords($c['from'], $c['to'])); ?>
        </h2>
    </div>
    <div class="card-body">
        <div class="alert alert-secondary small">
            <p class="mb-1">
                <strong>These are counted on a different basis from everything above, and must never
                be added to it or subtracted from it.</strong> The figures above are counted by the
                date of an attendance session. These are counted by the day a check-in arrived. They
                are not two views of one thing, and they are never in the chart, the PDF or the spreadsheet of totals.
            </p>
            <p class="mb-0">
                An anonymous check-in is somebody pressing a button at the door or scanning a QR code
                without signing in. Nothing links one to a person, and nothing here can identify
                anybody.
            </p>
        </div>

        <?php if ($anon['checkins'] === 0): ?>
            <p class="mb-0 text-muted">No anonymous check-ins in this period.</p>
        <?php else: ?>
            <div class="row g-3 mb-3">
                <?php foreach ([['Check-ins', 'checkins'], ['People claimed', 'people'], ['Were a group, not one person', 'groups'], ['Probably different senders', 'senders']] as [$aw, $ak]): ?>
                    <div class="col-6 col-md-3">
                        <div class="card text-center h-100">
                            <div class="card-body py-2">
                                <h4 class="mb-0"><?php echo $n((int) $anon[$ak]); ?></h4>
                                <small class="text-muted"><?php echo $e($aw); ?></small>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <p class="small text-muted">
                How they arrived:
                <span class="badge bg-secondary">Their own phone: <?php echo (int) $anon['bySource']['self']; ?></span>
                <span class="badge bg-secondary">Kiosk at the door: <?php echo (int) $anon['bySource']['kiosk']; ?></span>
                <span class="badge bg-secondary">QR code: <?php echo (int) $anon['bySource']['qr']; ?></span>
            </p>

            <?php if (count($anon['byMonth']) > 1): ?>
                <div class="portal-data-list">
                    <div class="portal-data-row portal-data-header d-none d-md-flex">
                        <div class="col-md-4">Month</div>
                        <div class="col-md-2 text-center">Check-ins</div>
                        <div class="col-md-3 text-center">People claimed</div>
                        <div class="col-md-3 text-center">Probably different senders</div>
                    </div>
                    <?php foreach ($anon['byMonth'] as $am): ?>
                        <div class="portal-data-row">
                            <div class="col-12 col-md-4">
                                <span class="d-md-none fw-semibold">Month: </span>
                                <strong><?php echo $e(($monthNames[(int) $am['month']] ?? (string) $am['month']) . ' ' . (int) ($am['year'] ?? 0)); ?></strong>
                            </div>
                            <div class="col-12 col-md-2 text-md-center"><span class="d-md-none fw-semibold">Check-ins: </span><?php echo $n((int) $am['checkins']); ?></div>
                            <div class="col-12 col-md-3 text-md-center"><span class="d-md-none fw-semibold">People claimed: </span><?php echo $n((int) $am['people']); ?></div>
                            <div class="col-12 col-md-3 text-md-center"><span class="d-md-none fw-semibold">Probably different senders: </span><?php echo $n((int) $am['senders']); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <p class="small text-muted mt-3 mb-0">
                &ldquo;Probably different senders&rdquo; counts different internet connections, not
                different people. Everybody on the building's own wifi looks like one sender, so the
                real number of people is usually higher. Somebody who comes back on another day is
                counted again on that day.
                <?php if ($anon['sendersIncludeLateArrivals'] === true): ?>
                    At least one day in this period gained check-ins after its figure had already been
                    worked out and stored, so that figure includes late arrivals and may count one
                    visitor twice.
                <?php endif; ?>
                <?php if (App::isAdmin() === true): ?>
                    A spreadsheet of these figures, broken down by event and day, is on the
                    <a href="<?php echo $e(Site::url('attendance')); ?>">attendance page</a> — that download is for administrators
                    only, whoever else may see these figures, because unlike this page it names the events.
                <?php endif; ?>
            </p>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- 📈 Chart data (text only) and the script. Chart.js is the portal's own copy
     (Asset::chartJs, no outside host). Words and numbers are made above; the
     script only ever uses textContent. -->
<script type="application/json" id="attendance-report-data" nonce="<?php echo $e($nonce); ?>"><?php echo $chartJson; ?></script>
<?php echo Asset::chartJs(); ?>
<script src="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/js/attendance-report.js'), ENT_QUOTES, 'UTF-8'); ?>" defer></script>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
