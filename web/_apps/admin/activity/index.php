<?php
// Path: public_html/admin/activity/index.php
/**
 * -----------------------------------------------------------------------------
 * Activity Log Viewer 📋
 * -----------------------------------------------------------------------------
 * Admin page displaying activity/audit records from tblActivityLogs with
 * filtering by activity type and user. Shows user actions across the portal.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.3.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Admin\ListRules;
use Portal\Core\App;
// 🛑 Auth was missing from this list while the page calls Auth::csrfToken()
//    lower down, on the "Export as CSV" link. Without the line below, PHP looks
//    for a class called Auth at the top level, finds nothing, and stops with a
//    fatal error - so the whole Activity Log page failed to draw.
//
//    Nothing caught it because every class it names really does exist; the only
//    thing missing was the line saying WHICH Auth was meant.
use Portal\Core\Auth;
use Portal\Core\Router;
use Portal\Core\Site;

require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '_list-rules.php';

// 📌 Page metadata
$pageTitle   = 'History';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'History' => ''];

// 🛡️ Admin access check
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

// -----------------------------------------------------------------------------
// 🔍 Filter parameters
// -----------------------------------------------------------------------------
// ONE rule for "which records does this filter pick", shared with the CSV export
// (see _list-rules.php). A value that is not text (`?user[]=1`) is no filter.
$filters    = ListRules::activityFilters($_GET);
$filterType = $filters['type'];
$filterUser = $filters['user'];
$page       = max(1, (int) (is_string($_GET['page'] ?? null) ? $_GET['page'] : 1));
$perPage    = 50;
$offset     = ($page - 1) * $perPage;

// 🌐 Multi-site: an ordinary administrator sees their own organisation only
$siteId      = Site::id();
$isUmbrella  = App::isUmbrellaAdmin();

[$where, $types, $params] = ListRules::activityWhere($isUmbrella, $siteId, $filters, Site::timezone());

// 📋 Count total matching rows
$countSql  = 'SELECT COUNT(*) AS cnt FROM tblActivityLogs a ' . $where;
$totalRows = 0;
$stmt = $mysqli->prepare($countSql);
if ($stmt !== false) {
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $totalRows = (int) ($row['cnt'] ?? 0);
    $stmt->close();
}

$totalPages = max(1, (int) ceil($totalRows / $perPage));

// 📋 Fetch activity rows
$sql = 'SELECT a.logID, a.userID, a.activityType, a.activityDescription, '
     . 'a.sessionID, a.visitorIP, a.userAgent, a.timestamp, '
     . 'u.fullName AS userName '
     . 'FROM tblActivityLogs a '
     . 'LEFT JOIN tblUsers u ON u.userID = a.userID '
     . $where . ' '
     . 'ORDER BY a.timestamp DESC '
     . 'LIMIT ? OFFSET ?';

$fetchTypes  = $types . 'ii';
$fetchParams = array_merge($params, [$perPage, $offset]);

$rows = [];
$stmt = $mysqli->prepare($sql);
if ($stmt !== false) {
    $stmt->bind_param($fetchTypes, ...$fetchParams);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($r = $result->fetch_assoc()) {
        $rows[] = $r;
    }
    $stmt->close();
}

// 📊 Get distinct activity types for filter dropdown
$activityTypes = [];
if ($isUmbrella === true) {
    $result = $mysqli->query('SELECT DISTINCT activityType FROM tblActivityLogs ORDER BY activityType');
    if ($result !== false) {
        while ($r = $result->fetch_assoc()) {
            $activityTypes[] = $r['activityType'];
        }
    }
} else {
    $stmt = $mysqli->prepare('SELECT DISTINCT activityType FROM tblActivityLogs WHERE siteID = ? ORDER BY activityType');
    if ($stmt !== false) {
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($r = $result->fetch_assoc()) {
            $activityTypes[] = $r['activityType'];
        }
        $stmt->close();
    }
}

// 👥 The person box offers THIS organisation's members only (A14)
$userList = ListRules::members($mysqli, $siteId);

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- 📋 Activity Log Viewer -->
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-clock-rotate-left me-2"></i>History</h1>
    <div class="d-flex align-items-center gap-2">
        <span class="badge bg-secondary"><?php echo number_format($totalRows); ?> record<?php echo $totalRows !== 1 ? 's' : ''; ?></span>
        <?php // A12: a POST form, so the token travels in the body (not the address) and the file carries the filters below. It does not spend the token, so the page's other buttons still work after an export. ?>
        <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/activity/export'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline" data-activity-export>
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
            <?php foreach ($filters as $fKey => $fVal): ?>
                <input type="hidden" name="<?php echo htmlspecialchars($fKey, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($fVal, ENT_QUOTES, 'UTF-8'); ?>">
            <?php endforeach; ?>
            <button type="submit" class="btn btn-sm btn-outline-success" title="Export CSV: the records matching the filters below, at most <?php echo number_format(ListRules::EXPORT_CAP); ?> rows">
                <i class="fa-solid fa-file-csv me-1" aria-hidden="true"></i>Export CSV
            </button>
        </form>
    </div>
</div>

<?php
$historyTab = 'activity';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . '_history-tabs.php';
?>

<!-- 🔍 Filters -->
<form method="get" action="<?php echo htmlspecialchars(Site::url('admin/activity'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2 mb-4 align-items-end">
    <div class="col-12 col-md-3">
        <label for="hist-type" class="form-label small mb-1">Kind of activity</label>
        <select name="type" id="hist-type" class="form-select form-select-sm">
            <option value="">All Activity Types</option>
            <?php foreach ($activityTypes as $t): ?>
                <option value="<?php echo htmlspecialchars($t, ENT_QUOTES, 'UTF-8'); ?>"
                    <?php echo ($filterType === $t) ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars(\Portal\Core\PlainLabels::eventType((string) $t), ENT_QUOTES, 'UTF-8'); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-12 col-md-3">
        <label for="hist-user" class="form-label small mb-1">Person (members of this organisation)</label>
        <select name="user" id="hist-user" class="form-select form-select-sm">
            <option value="">Everyone</option>
            <?php foreach ($userList as $u): ?>
                <option value="<?php echo (int) $u['userID']; ?>"
                    <?php echo ($filterUser === (string) $u['userID']) ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($u['fullName'] !== '' ? $u['fullName'] : ('User #' . $u['userID']), ENT_QUOTES, 'UTF-8'); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-6 col-md-3">
        <label for="hist-from" class="form-label small mb-1">From (day)</label>
        <input type="date" name="from" id="hist-from" class="form-control form-control-sm" value="<?php echo htmlspecialchars($filters['from'], ENT_QUOTES, 'UTF-8'); ?>">
    </div>
    <div class="col-6 col-md-3">
        <label for="hist-to" class="form-label small mb-1">To (day, included)</label>
        <input type="date" name="to" id="hist-to" class="form-control form-control-sm" value="<?php echo htmlspecialchars($filters['to'], ENT_QUOTES, 'UTF-8'); ?>">
    </div>
    <div class="col-12 col-md-9">
        <label for="hist-q" class="form-label small mb-1">Words in the description</label>
        <input type="text" name="q" id="hist-q" maxlength="<?php echo (int) ListRules::SEARCH_MAX; ?>" class="form-control form-control-sm"
               value="<?php echo htmlspecialchars($filters['q'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="e.g. password">
    </div>
    <div class="col-12 col-md-3">
        <button type="submit" class="btn btn-sm btn-outline-primary w-100">
            <i class="fa-solid fa-filter me-1"></i> Filter
        </button>
    </div>
</form>
<?php if ($totalRows > ListRules::EXPORT_CAP): ?>
    <p class="text-muted small" data-export-cap-note>The CSV file holds at most <?php echo number_format(ListRules::EXPORT_CAP); ?> rows, newest first; narrow the filters to export the rest.</p>
<?php endif; ?>

<!-- 📋 Activity list -->
<?php if (count($rows) === 0): ?>
    <div class="alert alert-info">
        <i class="fa-solid fa-circle-info me-1"></i> No activity records found matching your filters.
    </div>
<?php else: ?>
    <div class="portal-data-list">
        <!-- 🏷️ Header row (visible on md+ screens) -->
        <div class="portal-data-row portal-data-header d-none d-md-flex">
            <div class="col-md-2">Timestamp</div>
            <div class="col-md-2">Type</div>
            <div class="col-md-2">User</div>
            <div class="col-md-4">Description</div>
            <div class="col-md-2">IP Address</div>
        </div>

        <?php foreach ($rows as $row): ?>
            <?php
            $typeClass = match (true) {
                str_contains($row['activityType'] ?? '', 'Login')  => 'success',
                str_contains($row['activityType'] ?? '', 'Logout') => 'info',
                str_contains($row['activityType'] ?? '', 'Denied') => 'danger',
                str_contains($row['activityType'] ?? '', 'Error')  => 'warning',
                default                                            => 'primary',
            };
            ?>
            <div class="portal-data-row">
                <div class="col-12 col-md-2">
                    <span class="d-md-none fw-semibold">Time: </span>
                    <small><?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment($row['timestamp'] ?? '', 'Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8'); ?></small>
                </div>
                <div class="col-12 col-md-2">
                    <span class="d-md-none fw-semibold">Type: </span>
                    <span class="badge bg-<?php echo $typeClass; ?>">
                        <span title="<?php echo htmlspecialchars($row['activityType'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(\Portal\Core\PlainLabels::eventType((string) ($row['activityType'] ?? '')), ENT_QUOTES, 'UTF-8'); ?></span>
                    </span>
                </div>
                <div class="col-12 col-md-2">
                    <span class="d-md-none fw-semibold">User: </span>
                    <?php if ($row['userName'] !== null): ?>
                        <?php echo htmlspecialchars($row['userName'], ENT_QUOTES, 'UTF-8'); ?>
                    <?php elseif ($row['userID'] !== null): ?>
                        <span class="text-muted">User #<?php echo (int) $row['userID']; ?></span>
                    <?php else: ?>
                        <span class="text-muted">System</span>
                    <?php endif; ?>
                </div>
                <div class="col-12 col-md-4">
                    <span class="d-md-none fw-semibold">Description: </span>
                    <?php echo htmlspecialchars($row['activityDescription'] ?? '', ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <div class="col-12 col-md-2">
                    <span class="d-md-none fw-semibold">IP: </span>
                    <small class="text-muted"><?php echo htmlspecialchars($row['visitorIP'] ?? '', ENT_QUOTES, 'UTF-8'); ?></small>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- 📖 Pagination -->
    <?php if ($totalPages > 1): ?>
        <nav aria-label="Activity log pagination" class="mt-4">
            <ul class="pagination justify-content-center">
                <?php
                // One query string for every page link: the filters that are set, then the page.
                $historyLink = static function (int $n) use ($filters): string {
                    return Site::url('admin/activity') . '?' . http_build_query(array_merge(array_filter($filters, static fn (string $v): bool => $v !== ''), ['page' => $n]));
                };
                ?>
                <li class="page-item <?php echo ($page <= 1) ? 'disabled' : ''; ?>">
                    <a class="page-link" href="<?php echo htmlspecialchars($historyLink($page - 1), ENT_QUOTES, 'UTF-8'); ?>">
                        &laquo; Previous
                    </a>
                </li>
                <?php
                // ONE "…" per run of hidden pages (#852): this printed one at a fixed
                // position (4 and N-3), and the two sat side by side when every page
                // between them was hidden too (near either end of a long list),
                // giving « 1 2 3 … … 6 7 8 ». tools/audit-checks/check_pagination_one_ellipsis.py
                // fails if that shape comes back.
                $inGap = false;
                ?>
                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                    <?php if ($i <= 3 || $i >= $totalPages - 2 || abs($i - $page) <= 1): $inGap = false; ?>
                        <li class="page-item <?php echo ($i === $page) ? 'active' : ''; ?>">
                            <a class="page-link" href="<?php echo htmlspecialchars($historyLink($i), ENT_QUOTES, 'UTF-8'); ?>">
                                <?php echo $i; ?>
                            </a>
                        </li>
                    <?php elseif ($inGap === false): $inGap = true; ?>
                        <li class="page-item disabled"><span class="page-link">&hellip;</span></li>
                    <?php endif; ?>
                <?php endfor; ?>
                <li class="page-item <?php echo ($page >= $totalPages) ? 'disabled' : ''; ?>">
                    <a class="page-link" href="<?php echo htmlspecialchars($historyLink($page + 1), ENT_QUOTES, 'UTF-8'); ?>">
                        Next &raquo;
                    </a>
                </li>
            </ul>
        </nav>
    <?php endif; ?>
<?php endif; ?>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
