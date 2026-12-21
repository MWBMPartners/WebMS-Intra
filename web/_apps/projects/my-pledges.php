<?php
// Path: public_html/projects/my-pledges.php
/**
 * Projects — member's own pledge history.
 *
 * @package   Portal\Projects
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.1.0
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/267
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$db     = App::db();
$userId = (int) ($_SESSION['user_id'] ?? 0);

// 💳 "Pay now" entry point (#268) — only offered when Payments has a
// provider enabled AND the pledge's own currency is the organisation's.
// `/payments/checkout` charges a pledge in the PLEDGE's own currency (the
// one recorded on it, else its project's — #966, D-139), never the
// organisation's, and refuses a currency no provider takes. The button is
// still held to the organisation's currency because that is the one the
// payment provider was set up to take; a pledge in another currency is
// paid by arrangement, as before. (This comment used to say checkout
// always charges the organisation's currency, which was untrue for a
// pledge.)
$paymentsSettings = App::settings()['payments'] ?? [];
$paymentsEnabled  = (string) ($paymentsSettings['enabled'] ?? '0') === '1';
$paymentsCurrency = \Portal\Core\Currency::ofSite();
$csrf = Auth::csrfToken();

$rows = [];
$stmt = $db->prepare(
    'SELECT p.pledgeID, p.amountPence, p.pledgedAt, p.fulfilledAt, p.`cancelledAt`, p.message, '
    . '       pr.title, pr.slug, COALESCE(NULLIF(p.`currency`, \'\'), pr.`currency`) AS `currency` '
    . 'FROM tblProjectPledge p INNER JOIN tblProject pr ON pr.projectID = p.projectID '
    // 🏢 Only the organisation that is open (M20): a person who belongs to more
    //    than one organisation must not see, here, what they pledged to another,
    //    and the "Pay now" button below would charge on the wrong organisation's
    //    page. The project carries the organisation. One more row than shown is
    //    read only to know whether the list was cut short.
    . 'WHERE p.donorID = ? AND pr.siteID = ? ORDER BY p.pledgedAt DESC LIMIT 201'
);
if ($stmt !== false) {
    $openSiteId = \Portal\Core\Site::id();
    $stmt->bind_param('ii', $userId, $openSiteId);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $rows[] = $r;
    }
    $stmt->close();
}
$pledgesCutShort = count($rows) > 200;
if ($pledgesCutShort === true) {
    $rows = array_slice($rows, 0, 200);
}

$pageTitle   = 'My Pledges';
$pageSection = 'projects';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Projects' => Site::url('projects'), 'My pledges' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-heart me-2"></i>My pledges</h1>

<?php if (count($rows) === 0): ?>
    <div class="alert alert-info">You haven't pledged to any projects yet. <a href="<?php echo htmlspecialchars(Site::url('projects'), ENT_QUOTES, 'UTF-8'); ?>">Browse projects →</a></div>
<?php else: ?>
    <div class="card"><div class="card-body">
        <div class="portal-data-list">
            <?php foreach ($rows as $r):
                $cur = (string) ($r['currency'] ?? '');
                $sym = \Portal\Core\Currency::prefix($cur);
            ?>
                <div class="row py-2 border-bottom">
                    <div class="col-md-5"><a href="<?php echo htmlspecialchars(Site::url('projects/view'), ENT_QUOTES, 'UTF-8'); ?>?slug=<?php echo urlencode((string) $r['slug']); ?>"><strong><?php echo htmlspecialchars((string) $r['title'], ENT_QUOTES, 'UTF-8'); ?></strong></a></div>
                    <div class="col-md-2"><?php echo $sym . number_format(((int) $r['amountPence']) / 100, 2); ?></div>
                    <div class="col-md-3 small text-muted"><?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) $r['pledgedAt'], 'j M Y'), ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-md-2 small">
                        <?php if ($r['fulfilledAt'] !== null): ?>
                            <span class="badge bg-success">Fulfilled</span>
                        <?php elseif ($r['cancelledAt'] !== null): ?>
                            <span class="badge bg-secondary">Cancelled</span>
                        <?php else: ?>
                            <span class="badge bg-warning">Pending</span>
                            <?php if ($paymentsEnabled === true && $cur === $paymentsCurrency): ?>
                                <form method="post" action="<?php echo htmlspecialchars(Site::url('payments/checkout'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline ms-1">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="purpose" value="pledge">
                                    <input type="hidden" name="purposeRef" value="<?php echo (int) $r['pledgeID']; ?>">
                                    <?php /* checkout.php's amount floor-check runs BEFORE the pledge branch overrides
                                             the amount from the pledge row itself — this placeholder value is
                                             discarded the moment the pledge branch runs; it only needs to clear
                                             the 100-pence floor. */ ?>
                                    <input type="hidden" name="amount" value="1.00">
                                    <input type="hidden" name="return_to" value="<?php echo htmlspecialchars(Site::url('projects/my-pledges'), ENT_QUOTES, 'UTF-8'); ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-success">Pay now</button>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if ($pledgesCutShort === true): ?>
            <p class="small text-muted mt-2 mb-0">Showing your 200 newest pledges.</p>
        <?php endif; ?>
    </div></div>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
