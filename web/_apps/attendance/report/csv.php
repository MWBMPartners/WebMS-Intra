<?php
// Path: web/_apps/attendance/report/csv.php
/**
 * -----------------------------------------------------------------------------
 * Attendance report as a spreadsheet (CSV): the service type tree 📄 (D-297)
 * -----------------------------------------------------------------------------
 * The tree for the chosen dates, as the report page shows it, through
 * `CsvExporter` (which makes a cell that starts like a formula harmless, the same
 * as `attendance/export` does). Address: `attendance/report/csv`, by GET. It only
 * reads, so it needs no form token.
 *
 * THE COLUMNS. Level, full path, short label (the type's code), row kind, records,
 * dates, headcount and, when a second period was asked for, the earlier
 * headcount and the change. The ROW KIND is there because adding up a column of
 * "total with everything under it" rows and "directly" rows together counts
 * people twice: a parent's total already includes everything inside it.
 *
 * NO NOTES, NO EVENT NAMES. The figures come from `AttendanceReport`, whose SQL
 * never reads the notes of a record. The older `attendance/export` is a
 * different thing (one line per record, WITH its notes) and does not change.
 *
 * WHO MAY: exactly as the report page (D-106, #529): `mayViewTotals()`, and
 * everybody else gets the ordinary 404, asked BEFORE anything else is looked at,
 * so a refused member is never told this address exists.
 *
 * @package   Portal\Attendance
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\AttendanceAccess;
use Portal\Core\AttendanceReport;
use Portal\Core\CsvExporter;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
if (Auth::check() === false) {
    Auth::requireLogin();
    return;
}

$siteId = Site::id();
if (AttendanceAccess::mayViewTotals($mysqli, (int) ($_SESSION['user_id'] ?? 0), $siteId, App::isAdmin(), App::isRootAdmin()) === false) {
    Router::renderError(404);
    return;
}

$today  = AttendanceReport::todayFor(new DateTimeZone(Site::timezone()));
$asked  = AttendanceReport::choices($_GET, $today);
$c      = $asked['choices'];
$report = AttendanceReport::figures($mysqli, $siteId, $c);
$main   = $report['main'];
$comparison = $report['comparison'];

$earlierByNode = [];
if ($comparison !== null) {
    foreach ($comparison['tree'] as $r) {
        $earlierByNode[$r['nodeID']] = $r;
    }
}

$headers = ['Level', 'Full path', 'Short label', 'Row kind', 'Records', 'Dates', 'Headcount'];
if ($comparison !== null) {
    array_push($headers, 'Earlier headcount', 'Change', 'Change percent');
}

$rows = [];
foreach (AttendanceReport::treeWithEarlier($main, $report['compare'] ?? null) as $r) {
    $row = [
        'Level'       => (int) $r['level'] + 1,
        'Full path'   => (string) $r['path'] . ($r['kind'] === 'direct' ? ' (not by class)' : ''),
        'Short label' => (string) $r['code'],
        'Row kind'    => $r['kind'] === 'direct' ? 'directly' : 'total with everything under it',
        'Records'     => (int) $r['total']['records'],
        'Dates'       => (int) $r['total']['dates'],
        'Headcount'   => (int) $r['total']['headcount'],
    ];
    if ($comparison !== null) {
        $e = $r['kind'] === 'type' ? ($earlierByNode[$r['nodeID']] ?? null) : null;
        $row['Earlier headcount'] = $r['kind'] === 'type' ? (string) ($e['compareHeadcount'] ?? 0) : '';
        $row['Change']            = $e !== null ? (string) $e['change'] : '';
        $row['Change percent']    = $e !== null ? ($e['percent'] === null ? 'no earlier figure' : (string) $e['percent']) : '';
    }
    $rows[] = $row;
}

CsvExporter::download('attendance-report-' . $c['from'] . '-to-' . $c['to'] . '.csv', $rows, $headers);
