<?php
// Path: public_html/admin/errors/index.php
/**
 * -----------------------------------------------------------------------------
 * Error Log Viewer 🔴
 * -----------------------------------------------------------------------------
 * Admin page displaying error records from tblErrors with filtering by
 * platform, severity and date range (days on the organisation's own calendar).
 * Supports marking errors as resolved, one at a time or a ticked batch.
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
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '_list-rules.php';

// 📌 Page metadata
$pageTitle   = 'Error log';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Error log' => ''];

// 🛡️ Admin access check
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

// -----------------------------------------------------------------------------
// 🔧 Handle resolve / un-resolve / resolve-the-ticked-ones (POST)
// -----------------------------------------------------------------------------
// EVERY write goes through ListRules::setResolved(), which applies the
// organisation rule (ListRules::errorOrgRule()) in the ONE statement. The single
// "resolve" used to carry no organisation test at all, so a posted error number
// belonging to another organisation was resolved by this organisation's
// administrator (#1263, A13).
$siteId      = Site::id();
$isUmbrella  = App::isUmbrellaAdmin();
$filters     = ListRules::errorFilters($_GET);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) === true) {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (is_string($postedToken) === false || Auth::verifyCsrf($postedToken) === false) {
        $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/errors'));
        exit();
    }

    $action = is_string($_POST['action']) ? $_POST['action'] : '';
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    $ids    = [];
    if ($action === 'resolve' || $action === 'unresolve') {
        $one = ListRules::number($_POST['error_id'] ?? null);
        $ids = $one !== '' ? [(int) $one] : [];
    } elseif ($action === 'resolve_many') {
        $ids = ListRules::errorNumbers($_POST['error_ids'] ?? null);
    }

    if ($ids === []) {
        $_SESSION['flash_msg']  = 'No errors were chosen, so nothing was changed.';
        $_SESSION['flash_type'] = 'warning';
    } else {
        $resolving = $action !== 'unresolve';
        $changed   = ListRules::setResolved($mysqli, $ids, $resolving, $userId, $isUmbrella, $siteId);
        if ($changed < 0) {
            $_SESSION['flash_msg']  = 'The change could not be saved. Please try again.';
            $_SESSION['flash_type'] = 'danger';
        } elseif ($changed === 0) {
            // Nothing matched: already in that state, or not one of this organisation's errors.
            // The words never say which, so a number cannot be used to find out.
            $_SESSION['flash_msg']  = 'Nothing was changed: those errors were already ' . ($resolving ? 'resolved' : 'open') . ', or are not in this list.';
            $_SESSION['flash_type'] = 'info';
        } else {
            if ($resolving === true) {
                Logger::activity('ErrorResolved', 'Resolved ' . $changed . ' error' . ($changed === 1 ? '' : 's'), $userId);
            }
            $_SESSION['flash_msg']  = $changed . ' error' . ($changed === 1 ? '' : 's') . ' marked ' . ($resolving ? 'resolved' : 'open again') . '.';
            $_SESSION['flash_type'] = 'success';
        }
    }

    // 🔄 Redirect to prevent form resubmission (PRG pattern), keeping the filters the page was showing
    $redirectUrl = Site::url('admin/errors');
    $qs = http_build_query(array_filter(ListRules::errorFilters($_POST), static fn (string $v): bool => $v !== ''));
    if ($qs !== '') {
        $redirectUrl .= '?' . $qs;
    }
    header('Location: ' . $redirectUrl);
    exit();
}

// -----------------------------------------------------------------------------
// 🔍 Filter parameters
// -----------------------------------------------------------------------------
$filterPlatform = $filters['platform'];
$filterSeverity = $filters['severity'];
$filterResolved = $filters['resolved'];
$page           = max(1, (int) (is_string($_GET['page'] ?? null) ? $_GET['page'] : 1));
$perPage        = 50;
$offset         = ($page - 1) * $perPage;

[$where, $types, $params] = ListRules::errorWhere($isUmbrella, $siteId, $filters, Site::timezone());

// 📋 Count total matching rows
$countSql = 'SELECT COUNT(*) AS cnt FROM tblErrors e ' . $where;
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

// 📋 Fetch error rows
$sql = 'SELECT e.errorID, e.errorPlatform, e.errorSeverity, e.errorCode, e.errorTitle, '
     . 'e.errorDetail, e.userID, e.visitorIP, e.requestURL, e.isResolved, e.resolvedAt, '
     . 'e.resolvedByID, e.createdAt, u.fullName AS userName '
     . 'FROM tblErrors e '
     . 'LEFT JOIN tblUsers u ON u.userID = e.userID '
     . $where . ' '
     . 'ORDER BY e.createdAt DESC '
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

// 📊 Get distinct platforms and severities for filter dropdowns
$platforms  = [];
$severities = [];
if ($isUmbrella === true) {
    $result = $mysqli->query('SELECT DISTINCT errorPlatform FROM tblErrors ORDER BY errorPlatform');
    if ($result !== false) {
        while ($r = $result->fetch_assoc()) {
            $platforms[] = $r['errorPlatform'];
        }
    }
    $result = $mysqli->query('SELECT DISTINCT errorSeverity FROM tblErrors ORDER BY errorSeverity');
    if ($result !== false) {
        while ($r = $result->fetch_assoc()) {
            $severities[] = $r['errorSeverity'];
        }
    }
} else {
    $stmt = $mysqli->prepare('SELECT DISTINCT errorPlatform FROM tblErrors WHERE siteID = ? ORDER BY errorPlatform');
    if ($stmt !== false) {
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($r = $result->fetch_assoc()) {
            $platforms[] = $r['errorPlatform'];
        }
        $stmt->close();
    }
    $stmt = $mysqli->prepare('SELECT DISTINCT errorSeverity FROM tblErrors WHERE siteID = ? ORDER BY errorSeverity');
    if ($stmt !== false) {
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($r = $result->fetch_assoc()) {
            $severities[] = $r['errorSeverity'];
        }
        $stmt->close();
    }
}

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- 🔴 Error Log Viewer -->
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-triangle-exclamation me-2"></i>Error log</h1>
    <span class="badge bg-secondary"><?php echo number_format($totalRows); ?> record<?php echo $totalRows !== 1 ? 's' : ''; ?></span>
</div>

<!-- 🔍 Filters -->
<form method="get" action="<?php echo htmlspecialchars(Site::url('admin/errors'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2 mb-4">
    <div class="col-12 col-md-3">
        <label for="errPlatform" class="form-label visually-hidden">Platform</label>
        <select name="platform" id="errPlatform" class="form-select form-select-sm">
            <option value="">All Platforms</option>
            <?php foreach ($platforms as $p): ?>
                <option value="<?php echo htmlspecialchars($p, ENT_QUOTES, 'UTF-8'); ?>"
                    <?php echo ($filterPlatform === $p) ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($p, ENT_QUOTES, 'UTF-8'); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-12 col-md-3">
        <label for="errSeverity" class="form-label visually-hidden">Severity</label>
        <select name="severity" id="errSeverity" class="form-select form-select-sm">
            <option value="">All Severities</option>
            <?php foreach ($severities as $s): ?>
                <option value="<?php echo htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); ?>"
                    <?php echo ($filterSeverity === $s) ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-12 col-md-3">
        <label for="errResolved" class="form-label visually-hidden">Status</label>
        <select name="resolved" id="errResolved" class="form-select form-select-sm">
            <option value="">All Status</option>
            <option value="0" <?php echo ($filterResolved === '0') ? 'selected' : ''; ?>>Unresolved</option>
            <option value="1" <?php echo ($filterResolved === '1') ? 'selected' : ''; ?>>Resolved</option>
        </select>
    </div>
    <div class="col-6 col-md-3">
        <label for="err-from" class="form-label small mb-1">From (day)</label>
        <input type="date" name="from" id="err-from" class="form-control form-control-sm" value="<?php echo htmlspecialchars($filters['from'], ENT_QUOTES, 'UTF-8'); ?>">
    </div>
    <div class="col-6 col-md-3">
        <label for="err-to" class="form-label small mb-1">To (day, included)</label>
        <input type="date" name="to" id="err-to" class="form-control form-control-sm" value="<?php echo htmlspecialchars($filters['to'], ENT_QUOTES, 'UTF-8'); ?>">
    </div>
    <div class="col-12 col-md-3">
        <button type="submit" class="btn btn-sm btn-outline-primary w-100">
            <i class="fa-solid fa-filter me-1"></i> Filter
        </button>
    </div>
</form>

<!-- 📋 Error list -->
<?php if (count($rows) === 0): ?>
    <div class="alert alert-info">
        <i class="fa-solid fa-circle-info me-1"></i> No errors found matching your filters.
    </div>
<?php else: ?>
    <?php // A13: tick several open errors, then one button. The boxes sit inside the rows but belong to this form through their form="" attribute, because a form cannot be nested inside the per-row forms. ?>
    <form method="post" id="errors-bulk" action="<?php echo htmlspecialchars(Site::url('admin/errors'), ENT_QUOTES, 'UTF-8'); ?>" class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
        <?php foreach ($filters as $fKey => $fVal): ?>
            <input type="hidden" name="<?php echo htmlspecialchars($fKey, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($fVal, ENT_QUOTES, 'UTF-8'); ?>">
        <?php endforeach; ?>
        <button type="submit" name="action" value="resolve_many" class="btn btn-sm btn-outline-success">
            <i class="fa-solid fa-check-double me-1" aria-hidden="true"></i> Mark ticked as resolved
        </button>
        <label class="form-check-label small ms-2"><input type="checkbox" class="form-check-input me-1" data-errors-tick-all> Tick every open error on this page</label>
    </form>
    <div class="portal-data-list">
        <?php foreach ($rows as $row): ?>
            <?php
            $severityClass = match ($row['errorSeverity']) {
                'Fatal'        => 'danger',
                'Error'        => 'danger',
                'Warning'      => 'warning',
                'Notification' => 'info',
                default        => 'secondary',
            };
            $isResolved = $row['isResolved'] === '1' || (int) $row['isResolved'] === 1;
            ?>
            <div class="portal-data-row <?php echo $isResolved ? 'opacity-50' : ''; ?>">
                <div class="col-12">
                    <div class="d-flex flex-wrap gap-1 justify-content-between align-items-start mb-2">
                        <div>
                            <?php if ($isResolved === false): ?>
                                <input type="checkbox" class="form-check-input me-2" name="error_ids[]" form="errors-bulk" value="<?php echo (int) $row['errorID']; ?>" data-errors-tick aria-label="Tick error number <?php echo (int) $row['errorID']; ?>">
                            <?php endif; ?>
                            <span class="badge bg-<?php echo $severityClass; ?> me-1">
                                <?php echo htmlspecialchars($row['errorSeverity'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                            <span class="badge bg-secondary me-1">
                                <?php echo htmlspecialchars($row['errorPlatform'], ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                            <?php if ($row['errorCode'] !== null && $row['errorCode'] !== ''): ?>
                                <span class="badge bg-outline-secondary border me-1">
                                    Code: <?php echo htmlspecialchars($row['errorCode'], ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($isResolved === true): ?>
                                <span class="badge bg-success">
                                    <i class="fa-solid fa-check me-1"></i>Resolved
                                </span>
                            <?php endif; ?>
                        </div>
                        <small class="text-muted text-nowrap ms-2">
                            #<?php echo (int) $row['errorID']; ?>
                            &middot;
                            <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment($row['createdAt'], 'Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8'); ?>
                        </small>
                    </div>

                    <!-- 📝 Error title -->
                    <div class="fw-semibold mb-1 text-break">
                        <?php echo htmlspecialchars($row['errorTitle'] ?? '(no title)', ENT_QUOTES, 'UTF-8'); ?>
                    </div>

                    <!-- 📝 Error detail (collapsible) -->
                    <?php if ($row['errorDetail'] !== null && $row['errorDetail'] !== ''): ?>
                        <div class="mb-2">
                            <button class="btn btn-sm btn-outline-secondary" type="button"
                                    data-bs-toggle="collapse" data-bs-target="#detail-<?php echo (int) $row['errorID']; ?>">
                                <i class="fa-solid fa-code me-1"></i> Detail
                            </button>
                            <div class="collapse mt-2" id="detail-<?php echo (int) $row['errorID']; ?>">
                                <pre class="bg-body-secondary p-3 rounded small" style="max-height:300px;overflow:auto;"><?php echo htmlspecialchars($row['errorDetail'], ENT_QUOTES, 'UTF-8'); ?></pre>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- 📌 Metadata row -->
                    <div class="d-flex flex-wrap gap-3 small text-muted">
                        <?php if ($row['userName'] !== null): ?>
                            <span><i class="fa-solid fa-user me-1"></i><?php echo htmlspecialchars($row['userName'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php endif; ?>
                        <?php if ($row['visitorIP'] !== null && $row['visitorIP'] !== ''): ?>
                            <span><i class="fa-solid fa-globe me-1"></i><?php echo htmlspecialchars($row['visitorIP'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php endif; ?>
                        <?php if ($row['requestURL'] !== null && $row['requestURL'] !== ''): ?>
                            <span class="text-break"><i class="fa-solid fa-link me-1"></i><?php echo htmlspecialchars($row['requestURL'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php endif; ?>
                    </div>

                    <!-- 🔧 Actions -->
                    <div class="mt-2">
                        <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/errors'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="error_id" value="<?php echo (int) $row['errorID']; ?>">
                            <?php foreach ($filters as $fKey => $fVal): ?>
                                <input type="hidden" name="<?php echo htmlspecialchars($fKey, ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($fVal, ENT_QUOTES, 'UTF-8'); ?>">
                            <?php endforeach; ?>
                            <?php if ($isResolved === false): ?>
                                <button type="submit" name="action" value="resolve" class="btn btn-sm btn-outline-success">
                                    <i class="fa-solid fa-check me-1"></i> Mark Resolved
                                </button>
                            <?php else: ?>
                                <button type="submit" name="action" value="unresolve" class="btn btn-sm btn-outline-warning">
                                    <i class="fa-solid fa-rotate-left me-1"></i> Unresolve
                                </button>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- 📖 Pagination -->
    <?php if ($totalPages > 1): ?>
        <nav aria-label="Error log pagination" class="mt-4">
            <ul class="pagination justify-content-center">
                <?php
                $errorsLink = static function (int $n) use ($filters): string {
                    return Site::url('admin/errors') . '?' . http_build_query(array_merge(array_filter($filters, static fn (string $v): bool => $v !== ''), ['page' => $n]));
                };
                ?>
                <li class="page-item <?php echo ($page <= 1) ? 'disabled' : ''; ?>">
                    <a class="page-link" href="<?php echo htmlspecialchars($errorsLink($page - 1), ENT_QUOTES, 'UTF-8'); ?>">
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
                            <a class="page-link" href="<?php echo htmlspecialchars($errorsLink($i), ENT_QUOTES, 'UTF-8'); ?>">
                                <?php echo $i; ?>
                            </a>
                        </li>
                    <?php elseif ($inGap === false): $inGap = true; ?>
                        <li class="page-item disabled"><span class="page-link">&hellip;</span></li>
                    <?php endif; ?>
                <?php endfor; ?>
                <li class="page-item <?php echo ($page >= $totalPages) ? 'disabled' : ''; ?>">
                    <a class="page-link" href="<?php echo htmlspecialchars($errorsLink($page + 1), ENT_QUOTES, 'UTF-8'); ?>">
                        Next &raquo;
                    </a>
                </li>
            </ul>
        </nav>
    <?php endif; ?>
<?php endif; ?>

<script nonce="<?php echo htmlspecialchars(App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
// "Tick every open error on this page": a convenience only. The form works without it.
(function () {
    var all = document.querySelector('[data-errors-tick-all]');
    if (all === null) { return; }
    all.addEventListener('change', function () {
        document.querySelectorAll('[data-errors-tick]').forEach(function (box) { box.checked = all.checked; });
    });
})();
</script>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
