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

// 🛡️ CSRF verification via GET token
if (Auth::verifyCsrf($_GET['csrf_token'] ?? '') === false) {
    $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/activity'));
    exit();
}

// 🌐 Site context
$siteId = Site::id();

// 📊 Query activity logs (capped at 5000 rows)
// 🛡️ tblActivityLogs has no `action`/`detail`/`createdAt` columns — the
//    real names are `activityType`, `activityDescription`, `timestamp`
//    (see full_schema.sql). The old column names made prepare() return
//    false, so the unguarded bind_param() below fatalled every export.
$sql = "SELECT
            l.logID,
            l.activityType,
            l.activityDescription,
            l.timestamp  AS Timestamp,
            u.fullName   AS User
        FROM tblActivityLogs l
        LEFT JOIN tblUsers u ON u.userID = l.userID
        WHERE (l.siteID = ? OR l.siteID IS NULL)
        ORDER BY l.timestamp DESC
        LIMIT 5000";

// 🔌 Use $mysqli rather than $db, because $mysqli works under BOTH routers.
//
//    This line used to say $db. That was NOT broken — a review corrected an
//    earlier claim here that it was, and the correction was right. Router's
//    method signature is `dispatch(mysqli $db)`, and the page is loaded from
//    inside that method, so a page loaded that way inherits $db along with
//    everything else local to it. Checked by experiment, not by reading.
//
//    The reason to prefer $mysqli is narrower and real. There are two routers.
//    Router::dispatch takes $db as a parameter AND imports $mysqli. But
//    ApiRouter::dispatch takes only a path, and imports $mysqli alone — so a
//    page loaded by that one has no $db at all.
//
//    So $db works today for pages reached through an ordinary address, and
//    stops working the moment a page is reached through the data interface
//    instead. $mysqli works in both places. Using it costs nothing and removes
//    a way for this page to break later for a reason nobody would connect to
//    this line.
$stmt = $mysqli->prepare($sql);
if ($stmt === false) {
    $_SESSION['flash_msg']  = t('error.db_export_activity');
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/activity'));
    exit();
}
$stmt->bind_param('i', $siteId);
$stmt->execute();
$result = $stmt->get_result();

$rows = [];
while ($row = $result->fetch_assoc()) {
    // Stored in UTC; the file says what the Activity page says (#1232).
    $row['Timestamp'] = \Portal\Core\I18n::formatMoment($row['Timestamp'] ?? null, 'Y-m-d H:i:s');
    $rows[] = $row;
}
$stmt->close();

// 📥 Send CSV download
$filename = 'activity-log-export-' . date('Y-m-d') . '.csv';
CsvExporter::download($filename, $rows);
