<?php
// Path: public_html/giving/reports.php
/**
 * Giving — totals by category / month / donor (treasurer only).
 *
 * @package   Portal\Giving
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/266
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Giving;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (Giving::canManage() === false) {
    Router::renderError(403);
    return;
}

$db       = App::db();
$siteId   = Site::id();
$settings = App::settings()['giving'] ?? [];
$currency = \Portal\Core\Currency::ofSite();

// 📅 THE RANGE IS CHECKED BEFORE ANY QUERY (#891, #892). Both ends go into
//    `donatedAt BETWEEN ? AND ?` below, and until this change they went in
//    exactly as typed. BETWEEN does not treat a day that does not exist the
//    same way everywhere: '2026-02-31' as either end gives NO gifts on MySQL
//    8.0 and 8.4 and SOME on MySQL 9.7 and MariaDB (measured), so one address
//    showed different totals on different servers.
//    - An EMPTY box (the date picker cleared) counts as not chosen, exactly as
//      a missing one does: it used to reach BETWEEN as '' too, which was
//      "nothing" on one engine and "everything" on another.
//    - Anything else must be a real day (Giving::isRealDay(), the one test),
//      or the page refuses with the giving app's own 400 (as reconcile/match
//      does) and runs no query at all.
$from = $_GET['from'] ?? '';
$to   = $_GET['to']   ?? '';
$from = $from === '' ? date('Y-01-01') : $from;
$to   = $to === '' ? date('Y-m-d') : $to;
if (Giving::isRealDay($from) === false || Giving::isRealDay($to) === false) {
    Router::renderError(400);
    return;
}

/**
 * 💷 Fold rows that come back per group AND per currency (D-139) into one
 * row per group, carrying 'n' summed and 'totals' per currency. Two
 * currencies are never added together; the first-seen order is kept.
 *
 * @param list<array<string,mixed>> $rows
 * @return list<array<string,mixed>>
 */
$foldByCurrency = static function (array $rows, string $keyField): array {
    $out = [];
    foreach ($rows as $r) {
        $key = (string) $r[$keyField];
        if (isset($out[$key]) === false) {
            $out[$key] = $r;
            $out[$key]['n'] = 0;
            $out[$key]['totals'] = [];
        }
        $out[$key]['n'] += (int) $r['n'];
        if ($r['currency'] !== null) {
            \Portal\Core\Currency::addTo($out[$key]['totals'], (string) $r['currency'], (int) $r['total']);
        }
    }

    return array_values($out);
};

$byCategory = [];
$stmt = $db->prepare(
    'SELECT c.categoryID, c.name, COUNT(e.entryID) AS n, COALESCE(SUM(e.amountPence), 0) AS total, e.`currency` AS `currency` '
    . 'FROM tblGivingCategory c LEFT JOIN tblGivingEntry e '
    . '    ON e.categoryID = c.categoryID AND e.`refundedAt` IS NULL AND e.donatedAt BETWEEN ? AND ? '
    . 'WHERE c.siteID = ? GROUP BY c.categoryID, e.`currency` ORDER BY total DESC'
);
if ($stmt !== false) {
    $stmt->bind_param('ssi', $from, $to, $siteId);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $byCategory[] = $r;
    }
    $stmt->close();
}
$byCategory = $foldByCurrency($byCategory, 'categoryID');

$byMonth = [];
$stmt = $db->prepare(
    'SELECT DATE_FORMAT(donatedAt, "%Y-%m") AS ym, COUNT(*) AS n, SUM(amountPence) AS total, `currency` '
    . 'FROM tblGivingEntry WHERE siteID = ? AND `refundedAt` IS NULL AND donatedAt BETWEEN ? AND ? '
    . 'GROUP BY ym, `currency` ORDER BY ym DESC'
);
if ($stmt !== false) {
    $stmt->bind_param('iss', $siteId, $from, $to);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $byMonth[] = $r;
    }
    $stmt->close();
}
$byMonth = $foldByCurrency($byMonth, 'ym');

$byDonor = [];
$stmt = $db->prepare(
    'SELECT COALESCE(u.fullName, e.donorName, "Anonymous") AS donor, '
    . '       COUNT(e.entryID) AS n, SUM(e.amountPence) AS total, e.`currency` AS `currency` '
    . 'FROM tblGivingEntry e LEFT JOIN tblUsers u ON u.userID = e.donorID '
    . 'WHERE e.siteID = ? AND e.`refundedAt` IS NULL AND e.donatedAt BETWEEN ? AND ? '
    // 💷 NO LIMIT here (#966 round 3): a LIMIT on donor-and-currency rows could
    //    cut one of a donor's currencies off while keeping another. The top 50
    //    donors are chosen below, AFTER their currencies are folded together.
    . 'GROUP BY donor, e.`currency` ORDER BY total DESC'
);
if ($stmt !== false) {
    $stmt->bind_param('iss', $siteId, $from, $to);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $byDonor[] = $r;
    }
    $stmt->close();
}
$byDonor = $foldByCurrency($byDonor, 'donor');
// 🏆 The top 50, ranked by each donor's LARGEST total in any one currency
//    (amounts in two currencies cannot be added to rank them), then by name.
usort($byDonor, static fn (array $a, array $b): int
    => [max($b['totals'] !== [] ? $b['totals'] : [0]), (string) $a['donor']]
    <=> [max($a['totals'] !== [] ? $a['totals'] : [0]), (string) $b['donor']]);
$byDonor = array_slice($byDonor, 0, 50);

$pageTitle   = 'Giving Reports';
$pageSection = 'giving';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Giving' => Site::url('giving'), 'Reports' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-chart-bar me-2"></i>Giving reports</h1>

<form method="get" class="row g-2 mb-3">
    <div class="col-md-3"><input type="date" name="from" value="<?php echo htmlspecialchars($from, ENT_QUOTES, 'UTF-8'); ?>" class="form-control form-control-sm"></div>
    <div class="col-md-3"><input type="date" name="to" value="<?php echo htmlspecialchars($to, ENT_QUOTES, 'UTF-8'); ?>" class="form-control form-control-sm"></div>
    <div class="col-md-2"><button class="btn btn-outline-primary btn-sm w-100">Update</button></div>
</form>

<div class="row g-3">
    <div class="col-md-6">
        <div class="card"><div class="card-body">
            <h5>By category</h5>
            <div class="portal-data-list">
                <?php foreach ($byCategory as $c): ?>
                    <div class="row py-1 border-bottom small">
                        <div class="col-7"><?php echo htmlspecialchars((string) $c['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-2 text-muted text-end"><?php echo (int) $c['n']; ?></div>
                        <div class="col-3 text-end"><strong><?php echo \Portal\Core\Currency::totalsHtml($c['totals'], $currency); ?></strong></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div></div>
    </div>
    <div class="col-md-6">
        <div class="card"><div class="card-body">
            <h5>By month</h5>
            <div class="portal-data-list">
                <?php foreach ($byMonth as $m): ?>
                    <div class="row py-1 border-bottom small">
                        <div class="col-7"><?php echo htmlspecialchars((string) $m['ym'], ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-2 text-muted text-end"><?php echo (int) $m['n']; ?></div>
                        <div class="col-3 text-end"><strong><?php echo \Portal\Core\Currency::totalsHtml($m['totals'], $currency); ?></strong></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div></div>
    </div>
    <div class="col-12">
        <div class="card"><div class="card-body">
            <h5>Top donors</h5>
            <div class="portal-data-list">
                <?php foreach ($byDonor as $d): ?>
                    <div class="row py-1 border-bottom small">
                        <div class="col-md-7"><?php echo htmlspecialchars((string) $d['donor'], ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-md-2 text-muted text-end"><?php echo (int) $d['n']; ?> gifts</div>
                        <div class="col-md-3 text-end"><strong><?php echo \Portal\Core\Currency::totalsHtml($d['totals'], $currency); ?></strong></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div></div>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
