<?php
// Path: public_html/payments/index.php
/**
 * Admin — Payments configuration + reconciliation report.
 *
 * @package   Portal\Payments
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.1.0
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/268
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$db       = App::db();
$siteId   = Site::id();
$settings = App::settings()['payments'] ?? [];
$enabled  = (string) ($settings['enabled'] ?? '0') === '1';
$provider = (string) ($settings['provider'] ?? 'stripe');
$testMode = (string) ($settings['test_mode'] ?? '1') === '1';
// 💷 The organisation's currency (#966): one per organisation, chosen on
//    Organisation settings. `payments.currency` (GBP, EUR or USD for the whole
//    installation) is gone, because it let a payment be taken in a different
//    money from the gifts and projects it paid for.
$currency = \Portal\Core\Currency::ofSite();
$currencyTakesPayments = in_array($currency, \Portal\Core\Currency::PAYMENT_CURRENCIES, true);

$stripePub  = (string) ($settings['stripe']['publishable'] ?? '');
$hasStSec   = ((string) ($settings['stripe']['secret'] ?? '')) !== '';
$hasStWh    = ((string) ($settings['stripe']['webhookSecret'] ?? '')) !== '';
$hasPpClient = ((string) ($settings['paypal']['clientId'] ?? '')) !== '';
$hasPpSec    = ((string) ($settings['paypal']['secret'] ?? '')) !== '';
$ppMode      = (string) ($settings['paypal']['mode'] ?? 'sandbox');
if (in_array($ppMode, ['sandbox','live'], true) === false) {
    $ppMode = 'sandbox';
}
$ppWebhookId = (string) ($settings['paypal']['webhookId'] ?? '');
$hasGcTok   = ((string) ($settings['gocardless']['token'] ?? '')) !== '';

// Reconciliation snapshot for the current month.
// 💷 Added up PER CURRENCY (D-139): each payment keeps the currency it was
//    taken in, and two currencies are never added together.
$monthAgg = ['count' => 0, 'gross' => [], 'fees' => [], 'refunded' => []];
$stmt = $db->prepare(
    'SELECT COUNT(*) AS n, COALESCE(SUM(amountPence),0) AS gross, '
    . '       COALESCE(SUM(feePence),0) AS fees, '
    . '       COALESCE(SUM(CASE WHEN status = "refunded" THEN amountPence ELSE 0 END),0) AS refunded, `currency` '
    . 'FROM tblPayment WHERE siteID = ? AND createdAt >= DATE_FORMAT(NOW(), "%Y-%m-01") GROUP BY `currency`'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $aggRows = $stmt->get_result();
    while (($aggRow = $aggRows->fetch_assoc()) !== null) {
        $monthAgg['count'] += (int) $aggRow['n'];
        \Portal\Core\Currency::addTo($monthAgg['gross'], (string) $aggRow['currency'], (int) $aggRow['gross']);
        \Portal\Core\Currency::addTo($monthAgg['fees'], (string) $aggRow['currency'], (int) $aggRow['fees']);
        \Portal\Core\Currency::addTo($monthAgg['refunded'], (string) $aggRow['currency'], (int) $aggRow['refunded']);
    }
    $stmt->close();
}

$pageRaw = $_GET['page'] ?? null;
$page    = (is_string($pageRaw) === true && ctype_digit($pageRaw) === true) ? min(1000000, max(1, (int) $pageRaw)) : 1;
$perPage = 25;
$totalRows = 0;
$cStmt = $db->prepare('SELECT COUNT(*) AS cnt FROM tblPayment p WHERE p.siteID = ?');
if ($cStmt !== false) {
    $cStmt->bind_param('i', $siteId);
    $cStmt->execute();
    $totalRows = (int) ($cStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $cStmt->close();
}
$totalPages = max(1, (int) ceil($totalRows / $perPage));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $perPage;

$recent = [];
$stmt = $db->prepare(
    'SELECT p.paymentID, p.provider, p.providerRef, p.amountPence, p.currency, p.status, '
    . '       p.purpose, p.createdAt, u.fullName '
    . 'FROM tblPayment p LEFT JOIN tblUsers u ON u.userID = p.userID '
    . 'WHERE p.siteID = ? ORDER BY p.createdAt DESC, p.paymentID DESC LIMIT ? OFFSET ?'
);
if ($stmt !== false) {
    $stmt->bind_param('iii', $siteId, $perPage, $offset);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $recent[] = $r;
    }
    $stmt->close();
}

$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
$csrf = Auth::csrfToken();

$sym = \Portal\Core\Currency::prefix($currency);

$pageTitle   = 'Payments';
$pageSection = 'payments';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Payments' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType !== '' ? $flashType : 'info', ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-solid fa-credit-card me-2"></i>Payments
    <?php if ($testMode === true): ?><span class="badge bg-warning ms-2">TEST MODE</span><?php endif; ?>
</h1>

<div class="row g-3 mb-3">
    <div class="col-md-3"><div class="card"><div class="card-body"><div class="small text-muted">This month gross</div><div class="display-6"><?php echo \Portal\Core\Currency::totalsHtml($monthAgg['gross'], $currency); ?></div></div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body"><div class="small text-muted">Processor fees</div><div class="display-6"><?php echo \Portal\Core\Currency::totalsHtml($monthAgg['fees'], $currency); ?></div></div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body"><div class="small text-muted">Refunded</div><div class="display-6"><?php echo \Portal\Core\Currency::totalsHtml($monthAgg['refunded'], $currency); ?></div></div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body"><div class="small text-muted">Payments</div><div class="display-6"><?php echo (int) $monthAgg['count']; ?></div></div></div></div>
</div>

<div class="card mb-3">
    <div class="card-header"><strong>Provider configuration</strong></div>
    <div class="card-body">
        <form method="post" action="<?php echo htmlspecialchars(Site::url('payments/save'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-3">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="col-md-3">
                <label class="form-label">Provider</label>
                <?php
                // 💳 GoCardless is NOT offered (#569, and #664 to finish it).
                //
                //    It used to sit here labelled "(follow-up)", and choosing
                //    it FAILED EVERY PAYMENT: Portal\Core\Payments marks the
                //    attempt failed with 'gocardless-not-implemented', and
                //    webhook verification for it was never written. A payment
                //    provider that cannot take money must not be a choice.
                //
                //    IT IS STILL SHOWN WHEN IT IS ALREADY THE STORED VALUE,
                //    and that is the important part. Simply deleting the
                //    option would leave the select showing Stripe for an
                //    installation set to GoCardless, so pressing Save — to
                //    change something else entirely, such as the currency —
                //    would silently switch that installation's payment
                //    provider. Shown, and named for what it is, so nothing
                //    changes by accident and nobody newly chooses it.
                ?>
                <select class="form-select" name="provider">
                    <option value="stripe"     <?php echo $provider === 'stripe'     ? 'selected' : ''; ?>>Stripe</option>
                    <option value="paypal"     <?php echo $provider === 'paypal'     ? 'selected' : ''; ?>>PayPal</option>
                    <?php if ($provider === 'gocardless'): ?>
                    <?php
                    // NOT `disabled`, and that was measured rather than
                    // assumed. A disabled control is not submitted, and
                    // payments/save.php reads `$_POST['provider'] ?? 'stripe'`
                    // — so a disabled select would make Save switch this
                    // installation to Stripe silently, which is the very
                    // accident this option exists to prevent. It is shown,
                    // enabled, and named for what it is.
                    ?>
                    <option value="gocardless" selected>GoCardless — not available, payments will fail</option>
                    <?php endif; ?>
                </select>
                <?php if ($provider === 'gocardless'): ?>
                <div class="form-text text-danger">
                    <i class="fa-solid fa-triangle-exclamation me-1"></i>
                    This installation is set to GoCardless, which this release cannot
                    use: every payment through it fails. Choose Stripe or PayPal.
                </div>
                <?php endif; ?>
            </div>
            <div class="col-md-2">
                <span class="form-label d-block">Currency</span>
                <?php // Not a box any more (#966): payments are taken in the organisation's
                      // currency, which is chosen on Organisation settings. ?>
                <div class="fw-semibold" data-payments-currency="<?php echo htmlspecialchars($currency, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($currency !== '' ? $currency : 'None chosen', ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="form-text">
                    <?php if ($currency === ''): ?>
                        <span class="text-danger">No currency is chosen for this organisation, so no payment can be taken. Choose one in <a href="<?php echo htmlspecialchars(Site::url('admin/settings/organisation'), ENT_QUOTES, 'UTF-8'); ?>">Organisation settings</a>.</span>
                    <?php elseif ($currencyTakesPayments === false): ?>
                        <span class="text-danger">Online payments cannot be taken in <?php echo htmlspecialchars($currency, ENT_QUOTES, 'UTF-8'); ?>: it is not one the portal sends to Stripe and PayPal.</span>
                    <?php else: ?>
                        The organisation&rsquo;s currency, set in <a href="<?php echo htmlspecialchars(Site::url('admin/settings/organisation'), ENT_QUOTES, 'UTF-8'); ?>">Organisation settings</a>.
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-md-3 d-flex align-items-end">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="testMode" name="test_mode" value="1" <?php echo $testMode === true ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="testMode">Test mode</label>
                </div>
                <div class="form-check ms-3">
                    <input type="checkbox" class="form-check-input" id="enabled" name="enabled" value="1" <?php echo $enabled === true ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="enabled">Enable</label>
                </div>
            </div>
            <hr>
            <div class="col-md-6">
                <h6 class="text-muted">Stripe</h6>
                <label class="form-label small">Publishable key</label>
                <input type="text" class="form-control form-control-sm" name="stripe_pub" value="<?php echo htmlspecialchars($stripePub, ENT_QUOTES, 'UTF-8'); ?>">
                <label class="form-label small mt-2">Secret key <?php echo $hasStSec === true ? '<span class="badge bg-success">set</span>' : ''; ?></label>
                <input type="password" class="form-control form-control-sm" name="stripe_secret" placeholder="<?php echo $hasStSec === true ? 'Leave blank to keep' : ''; ?>" autocomplete="off">
                <label class="form-label small mt-2">Webhook secret <?php echo $hasStWh === true ? '<span class="badge bg-success">set</span>' : ''; ?></label>
                <input type="password" class="form-control form-control-sm" name="stripe_wh" placeholder="<?php echo $hasStWh === true ? 'Leave blank to keep' : ''; ?>" autocomplete="off">
                <small class="text-muted">Webhook URL: <code><?php echo htmlspecialchars((($_SERVER['HTTPS'] ?? '') !== '' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . '/payments/webhook?provider=stripe', ENT_QUOTES, 'UTF-8'); ?></code></small>
            </div>
            <div class="col-md-3">
                <h6 class="text-muted">PayPal</h6>
                <label class="form-label small">Mode</label>
                <select class="form-select form-select-sm" name="pp_mode">
                    <option value="sandbox" <?php echo $ppMode === 'sandbox' ? 'selected' : ''; ?>>Sandbox</option>
                    <option value="live"    <?php echo $ppMode === 'live'    ? 'selected' : ''; ?>>Live</option>
                </select>
                <?php if ($ppMode === 'live' && $testMode === true): ?>
                    <small class="text-warning d-block mt-1"><i class="fa-solid fa-triangle-exclamation me-1"></i>Mode is Live while Test mode is on.</small>
                <?php endif; ?>
                <label class="form-label small mt-2">Client ID <?php echo $hasPpClient === true ? '<span class="badge bg-success">set</span>' : ''; ?></label>
                <input type="password" class="form-control form-control-sm" name="pp_client" placeholder="<?php echo $hasPpClient === true ? 'Leave blank to keep' : ''; ?>" autocomplete="off">
                <label class="form-label small mt-2">Secret <?php echo $hasPpSec === true ? '<span class="badge bg-success">set</span>' : ''; ?></label>
                <input type="password" class="form-control form-control-sm" name="pp_secret" placeholder="<?php echo $hasPpSec === true ? 'Leave blank to keep' : ''; ?>" autocomplete="off">
                <label class="form-label small mt-2">Webhook ID <?php echo $ppWebhookId !== '' ? '<span class="badge bg-success">set</span>' : ''; ?></label>
                <input type="text" class="form-control form-control-sm" name="pp_webhook_id" value="<?php echo htmlspecialchars($ppWebhookId, ENT_QUOTES, 'UTF-8'); ?>">
                <small class="text-muted d-block mt-1">Webhook URL: <code><?php echo htmlspecialchars((($_SERVER['HTTPS'] ?? '') !== '' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . '/payments/webhook?provider=paypal', ENT_QUOTES, 'UTF-8'); ?></code></small>
                <small class="text-muted d-block">Subscribe to: <code>CHECKOUT.ORDER.APPROVED</code>, <code>PAYMENT.CAPTURE.COMPLETED</code>, <code>PAYMENT.CAPTURE.REFUNDED</code></small>
            </div>
            <?php
            // 🚫 The GoCardless access-token box is gone with the option above
            //    (#569). Asking somebody for an access token for a provider
            //    that cannot take a payment wastes their time and puts a real
            //    credential into the database for nothing.
            //
            //    The box is still shown to an installation that ALREADY has a
            //    token stored, so that it can be seen and cleared rather than
            //    left behind invisibly. $hasGcTok never reveals the token
            //    itself, only whether one is there.
            ?>
            <?php if ($hasGcTok === true || $provider === 'gocardless'): ?>
            <div class="col-md-3">
                <h6 class="text-muted">GoCardless <span class="badge bg-danger">not available</span></h6>
                <label class="form-label small">Access token <?php echo $hasGcTok === true ? '<span class="badge bg-success">set</span>' : ''; ?></label>
                <input type="password" class="form-control form-control-sm" name="gc_token" placeholder="<?php echo $hasGcTok === true ? 'Leave blank to keep' : ''; ?>" autocomplete="off">
                <small class="text-muted d-block mt-1">
                    This release cannot take payments through GoCardless. The box is
                    here only so a token already stored can be seen and replaced.
                </small>
            </div>
            <?php endif; ?>
            <div class="col-12">
                <button class="btn btn-primary" type="submit">Save</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><strong>Recent payments</strong></div>
    <div class="card-body">
        <?php if (count($recent) === 0): ?>
            <p class="text-muted">No payments recorded yet.</p>
        <?php else: ?>
            <div class="portal-data-list">
                <?php foreach ($recent as $p):
                    $cls = match ((string) $p['status']) {
                        'succeeded' => 'success',
                        'refunded'  => 'secondary',
                        'failed'    => 'danger',
                        default     => 'warning',
                    };
                ?>
                    <div class="row py-1 border-bottom small">
                        <div class="col-md-2 text-muted"><?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) $p['createdAt'], 'd/m H:i'), ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-md-3"><?php echo htmlspecialchars((string) ($p['fullName'] ?? 'anon'), ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-md-2"><span class="badge bg-light text-dark"><?php echo htmlspecialchars((string) $p['purpose'], ENT_QUOTES, 'UTF-8'); ?></span></div>
                        <div class="col-md-2"><?php echo htmlspecialchars(\Portal\Core\Currency::format((int) $p['amountPence'], (string) ($p['currency'] ?? $currency)), ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-md-2"><span class="badge bg-<?php echo $cls; ?>"><?php echo htmlspecialchars(\Portal\Core\PlainLabels::value((string) $p['status']), ENT_QUOTES, 'UTF-8'); ?></span></div>
                        <div class="col-md-1 text-end">
                            <?php if ((string) $p['status'] === 'succeeded'): ?>
                                <form method="post" action="<?php echo htmlspecialchars(Site::url('payments/refund'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="paymentID" value="<?php echo (int) $p['paymentID']; ?>">
                                    <button type="submit" class="btn btn-link btn-sm text-danger p-0" data-confirm="Refund this payment?">refund</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
<?php
$paginationPage       = $page;
$paginationTotalPages = $totalPages;
$paginationLabel      = 'Payments';
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'pagination.php';
?>
        <?php endif; ?>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
