<?php
// Path: public_html/giving/index.php
/**
 * Giving — my contributions. Logged-in member sees their own entries.
 *
 * @package   Portal\Giving
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.1.0
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/266
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Giving;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$db       = App::db();
$siteId   = Site::id();
$userId   = (int) ($_SESSION['user_id'] ?? 0);
$settings = App::settings()['giving'] ?? [];
$currency = \Portal\Core\Currency::ofSite();

$entries = [];
$stmt = $db->prepare(
    'SELECT e.entryID, e.donatedAt, e.amountPence, e.currency, e.method, e.reference, e.notes, '
    . '       c.name AS categoryName '
    . 'FROM tblGivingEntry e INNER JOIN tblGivingCategory c ON c.categoryID = e.categoryID '
    . 'WHERE e.siteID = ? AND ' . \Portal\Core\Giving::countsSql('e') . ' AND e.donorID = ? ORDER BY e.donatedAt DESC, e.entryID DESC LIMIT 200'
);
if ($stmt !== false) {
    $stmt->bind_param('ii', $siteId, $userId);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $entries[] = $r;
    }
    $stmt->close();
}

// 💷 This year's total PER CURRENCY (D-139): a gift keeps the currency it was
//    given in, so a year spanning a currency change shows two totals.
$ytdTotals = [];
$year = (int) date('Y');
foreach ($entries as $e) {
    if ((int) date('Y', (int) strtotime((string) $e['donatedAt'])) === $year) {
        \Portal\Core\Currency::addTo($ytdTotals, (string) ($e['currency'] ?? ''), (int) $e['amountPence']);
    }
}

$hasDeclaration = Giving::hasActiveDeclaration($siteId, $userId, date('Y-m-d'));

// 💳 "Give online" entry point (#268) — only shown once the Payments app
// has a provider actually enabled; hidden (not a dead link) otherwise.
$paymentsEnabled = (string) (App::settings()['payments']['enabled'] ?? '0') === '1';

$pageTitle   = 'My Giving';
$pageSection = 'giving';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Giving' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-hand-holding-dollar me-2"></i>My Giving</h1>
        <p class="text-secondary mb-0">Your contribution history. <?php echo (int) $year; ?> total: <strong><?php echo htmlspecialchars(\Portal\Core\Currency::totalsWords($ytdTotals, $currency), ENT_QUOTES, 'UTF-8'); ?></strong></p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($paymentsEnabled === true): ?>
            <a href="<?php echo htmlspecialchars(Site::url('giving/give'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-success btn-sm"><i class="fa-solid fa-heart me-1"></i>Give online</a>
        <?php endif; ?>
        <a href="<?php echo htmlspecialchars(Site::url('giving/campaigns'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-bullseye me-1"></i>Campaigns</a>
        <?php // 📄 This year's and last year's statement (M6): the page behind these links accepts ?year= and refuses anything outside a sensible range. ?>
        <?php $statementYear = (int) date('Y'); ?>
        <a href="<?php echo htmlspecialchars(Site::url('giving/my-statement') . '?year=' . $statementYear, ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-file-pdf me-1" aria-hidden="true"></i>Year-end statement <?php echo $statementYear; ?></a>
        <a href="<?php echo htmlspecialchars(Site::url('giving/my-statement') . '?year=' . ($statementYear - 1), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-file-pdf me-1" aria-hidden="true"></i>Year-end statement <?php echo $statementYear - 1; ?></a>
        <?php if (Giving::giftAidOffered(Site::id()) === true || $hasDeclaration === true): ?>
        <a href="<?php echo htmlspecialchars(Site::url('giving/gift-aid'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-<?php echo $hasDeclaration === true ? 'success' : 'warning'; ?> btn-sm">
            <i class="fa-solid fa-file-signature me-1"></i>Gift Aid
            <?php if ($hasDeclaration === false): ?>(needed)<?php endif; ?>
        </a>
        <?php endif; ?>
        <?php if (Giving::canManage() === true): ?>
            <a href="<?php echo htmlspecialchars(Site::url('giving/manage'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-gear me-1"></i>Manage</a>
        <?php endif; ?>
    </div>
</div>

<?php if (count($entries) === 0): ?>
    <div class="alert alert-info">No contributions recorded yet.</div>
<?php else: ?>
    <div class="card">
        <div class="card-body">
            <div class="portal-data-list">
                <div class="portal-data-row portal-data-header d-none d-md-flex">
                    <div class="col-md-2">Date</div>
                    <div class="col-md-4">Category</div>
                    <div class="col-md-2">Method</div>
                    <div class="col-md-2">Reference</div>
                    <div class="col-md-2 text-end">Amount</div>
                </div>
                <?php foreach ($entries as $e): ?>
                    <div class="portal-data-row">
                        <div class="portal-data-cell col-12 col-md-2 small text-muted" data-label="Date"><?php echo htmlspecialchars(date('d/m/Y', (int) strtotime((string) $e['donatedAt'])), ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="portal-data-cell col-12 col-md-4" data-label="Category"><strong><?php echo htmlspecialchars((string) $e['categoryName'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                        <div class="portal-data-cell col-12 col-md-2 small text-muted" data-label="Method"><?php echo htmlspecialchars(\Portal\Core\PlainLabels::value((string) $e['method']), ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="portal-data-cell col-12 col-md-2 small text-muted" data-label="Reference"><?php echo htmlspecialchars((string) ($e['reference'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="portal-data-cell col-12 col-md-2 text-md-end" data-label="Amount"><strong><?php echo htmlspecialchars(Giving::formatAmount((int) $e['amountPence'], (string) ($e['currency'] ?? $currency)), ENT_QUOTES, 'UTF-8'); ?></strong></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if (count($entries) >= 200): ?>
                <p class="small text-muted mt-2 mb-0">Showing your 200 newest gifts. The year-end statement covers every gift in the year.</p>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
