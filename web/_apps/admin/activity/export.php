<?php
/**
 * 📄 web/public_html/admin/activity/export.php
 *
 * CSV export endpoint for activity logs. Requires Admin role.
 *
 * @package   WebMS Intra
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present All Rights Reserved
 * @license   All Rights Reserved
 * @version   0.8.2
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/77
 */

declare(strict_types=1);

// 🔧 Bootstrap
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use Portal\Core\Auth;
use Portal\Core\App;
use Portal\Core\Site;
use Portal\Core\CsvExporter;

// 🔒 Authentication & authorisation
Auth::ensureSession();
Auth::requireLogin();

// 🔑 Admin required — admin gate lives on App, not Auth (the latter has
//    no isAdmin() method, so the original call fatalled before any export
//    logic could run).
if (App::isAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_list-rules.php';

// 📥 A12: the export is a POST form (the page draws it), never an address: a token
//    in an address lands in browser history and server logs. A request that is not
//    a POST goes back to the page.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . Site::url('admin/activity'));
    exit();
}

// 🛡️ The token is CHECKED but not SPENT: this answer is a file, so the page it was
//    pressed on never reloads and could not be handed a replacement. Spending it
//    made the page's own sign-out button fail after an export (Auth::verifyCsrf-
//    WithoutSpending()'s docblock names exactly this case).
$postedToken = $_POST['csrf_token'] ?? '';
if (is_string($postedToken) === false || Auth::verifyCsrfWithoutSpending($postedToken) === false) {
    $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/activity'));
    exit();
}

// 🌐 Site context
$siteId     = Site::id();
$isUmbrella = App::isUmbrellaAdmin();

// 📊 Which records: EXACTLY what the History page would list for the same filters
//    (one function, ListRules::activityWhere). The old export used
//    `siteID = ? OR siteID IS NULL` for every administrator, so an ordinary
//    administrator's file held records the screen never showed.
$filters = \Portal\Admin\ListRules::activityFilters($_POST);
[$where, $types, $params] = \Portal\Admin\ListRules::activityWhere($isUmbrella, $siteId, $filters, Site::timezone());

// One row more than the cap, to know whether the file was cut.
$cap = \Portal\Admin\ListRules::EXPORT_CAP;
// 🛡️ tblActivityLogs has no `action`/`detail`/`createdAt` columns — the real names are
//    `activityType`, `activityDescription`, `timestamp` (see full_schema.sql).
$sql = 'SELECT a.logID, a.activityType, a.activityDescription, a.timestamp AS Timestamp, u.fullName AS User '
     . 'FROM tblActivityLogs a LEFT JOIN tblUsers u ON u.userID = a.userID '
     . $where . ' ORDER BY a.timestamp DESC LIMIT ' . ($cap + 1);

// 🔌 $mysqli, never $db (see .claude/rules/app-pages.md): it works under both routers.
$stmt = $mysqli->prepare($sql);
if ($stmt === false) {
    $_SESSION['flash_msg']  = t('error.db_export_activity');
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/activity'));
    exit();
}
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

$rows = [];
$wasCut = false;
while ($row = $result->fetch_assoc()) {
    if (count($rows) >= $cap) {
        $wasCut = true;
        break;
    }
    // Stored in UTC; the file says what the Activity page says (#1232).
    $row['Timestamp'] = \Portal\Core\I18n::formatMoment($row['Timestamp'] ?? null, 'Y-m-d H:i:s');
    $rows[] = $row;
}
$stmt->close();

// ✂️ Say so inside the file when it was cut, as its last row: a reader of the file
//    alone must not take 5,000 rows for the whole story.
if ($wasCut === true) {
    $rows[] = [
        'logID'               => '',
        'activityType'        => 'NOTE',
        'activityDescription' => 'This file was cut at ' . number_format($cap) . ' rows (newest first). Narrow the filters on the History page to export the rest.',
        'Timestamp'           => '',
        'User'                => '',
    ];
}

// 📥 Send CSV download
$filename = 'activity-log-export-' . date('Y-m-d') . '.csv';
CsvExporter::download($filename, $rows);
