<?php
// Path: public_html/giving/gift-aid.php
/**
 * Giving — Gift Aid declaration management.
 *
 * Members see their own declaration state + a digital acceptance form;
 * treasurers see every declaration on the site.
 *
 * @package   Portal\Giving
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/266
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Giving;
use Portal\Core\Site;

// 📍 #456 Chunk B — structured-input reuse, TEXT-ONLY (no coords/W3W — see
// the partial call below): the shared location-input partial replaces the
// bare address/postcode inputs for UI consistency, mapped onto this app's
// EXISTING single `address` + `postcode` POST fields. No schema change —
// tblGiftAidDeclaration gains no new columns, so no new erasure surface.
require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-input.php';
require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-lookup-assets.php';

Auth::ensureSession();
Auth::requireLogin();

$db       = App::db();
$siteId   = Site::id();
$userId   = (int) ($_SESSION['user_id'] ?? 0);
$isMgr    = Giving::canManage();
$settings = App::settings()['giving'] ?? [];

// Member view: their own declarations only.
$mine = [];
$stmt = $db->prepare('SELECT declarationID, status, validFrom, validTo, acceptedAt FROM tblGiftAidDeclaration WHERE siteID = ? AND donorID = ? ORDER BY validFrom DESC');
if ($stmt !== false) {
    $stmt->bind_param('ii', $siteId, $userId);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $mine[] = $r;
    }
    $stmt->close();
}

// Does this member already have one in force? Then the form is for a new
// address, and replaces it.
$offered    = Giving::giftAidOffered($siteId);
$activeMine = 0;
foreach ($mine as $m) {
    if ((string) $m['status'] === 'active') {
        $activeMine = (int) $m['declarationID'];
    }
}
$coversFrom = (new \DateTimeImmutable(date('Y-m-d')))->modify('-4 years')->format('d/m/Y');

// Treasurer view: every declaration with totals.
$all = [];
if ($isMgr === true) {
    $stmt = $db->prepare(
        'SELECT d.declarationID, d.status, d.validFrom, d.validTo, u.fullName, u.userID '
        . 'FROM tblGiftAidDeclaration d INNER JOIN tblUsers u ON u.userID = d.donorID '
        . 'WHERE d.siteID = ? ORDER BY u.fullName, d.validFrom DESC'
    );
    if ($stmt !== false) {
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $rs = $stmt->get_result();
        while ($r = $rs->fetch_assoc()) {
            $all[] = $r;
        }
        $stmt->close();
    }
}

$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
$csrf = Auth::csrfToken();

$pageTitle   = 'Gift Aid';
$pageSection = 'giving';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Giving' => Site::url('giving'), 'Gift Aid' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType !== '' ? $flashType : 'info', ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-solid fa-file-signature me-2"></i>Gift Aid</h1>
<p class="text-secondary">Gift Aid lets the charity reclaim 25p in every £1 you donate, at no cost to you. To qualify you must be a UK taxpayer.</p>

<div class="card mb-4">
    <div class="card-header"><strong>My declarations</strong></div>
    <div class="card-body">
        <?php if (count($mine) === 0): ?>
            <p class="text-muted">You have no Gift Aid declarations on file.</p>
        <?php else: ?>
            <div class="portal-data-list mb-3">
                <?php foreach ($mine as $m): ?>
                    <div class="row py-1 border-bottom small">
                        <div class="col-md-3">
                            <?php $cls = match ((string) $m['status']) { 'active' => 'success', 'lapsed' => 'warning', default => 'secondary' }; ?>
                            <span class="badge bg-<?php echo $cls; ?>"><?php echo htmlspecialchars(\Portal\Core\PlainLabels::value((string) $m['status']), ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>
                        <div class="col-md-3"><?php echo htmlspecialchars(date('d/m/Y', (int) strtotime((string) $m['validFrom'])), ENT_QUOTES, 'UTF-8'); ?>
                            → <?php echo $m['validTo'] !== null ? htmlspecialchars(date('d/m/Y', (int) strtotime((string) $m['validTo'])), ENT_QUOTES, 'UTF-8') : 'ongoing'; ?>
                        </div>
                        <div class="col-md-6 text-muted">Accepted <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) ($m['acceptedAt'] ?? ''), 'Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8'); ?>
                            <?php if ((string) $m['status'] === 'active'): ?>
                                <form method="post" action="<?php echo htmlspecialchars(Site::url('giving/gad-save'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline ms-2">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="action" value="cancel">
                                    <input type="hidden" name="declarationID" value="<?php echo (int) $m['declarationID']; ?>">
                                    <button type="submit" class="btn btn-outline-danger btn-sm" data-confirm="Stop this Gift Aid declaration from today? Gifts you made while it was in force can still be claimed.">Stop this declaration</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($offered === false): ?>
            <p class="text-muted border-top pt-3 mb-0" data-gift-aid-not-offered>Gift Aid is a UK scheme, and this organisation is not recorded as being in the United Kingdom, so a new declaration cannot be made here.</p>
        <?php else: ?>
        <form method="post" action="<?php echo htmlspecialchars(Site::url('giving/gad-save'), ENT_QUOTES, 'UTF-8'); ?>" class="border-top pt-3">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="accept">
            <?php if ($activeMine > 0): ?>
                <input type="hidden" name="replace" value="1">
                <h2 class="h6">My address has changed</h2>
                <p class="small">You already have a declaration in force. Submitting this makes a new one with your new address and ends the old one today.</p>
            <?php endif; ?>
            <p>
                I want <?php echo htmlspecialchars((string) ($settings['charityName'] ?? 'this charity'), ENT_QUOTES, 'UTF-8'); ?>
                to treat all qualifying gifts of money made today, in the past four years,
                and in the future as Gift Aid donations. I confirm I have paid or will pay
                an amount of UK Income Tax and/or Capital Gains Tax for the current tax year
                at least equal to the tax all charities will reclaim on my donations.
            </p>
            <p class="small">If you accept today, this declaration covers gifts you made on or after <?php echo htmlspecialchars($coversFrom, ENT_QUOTES, 'UTF-8'); ?>.</p>
            <p class="small text-muted mb-2">Required for HMRC.</p>
            <?php
            // 📍 #456 Chunk B — text-only (showCoords/showW3W both false):
            // "reduced names map" mode renders ONLY the two address fields
            // this app's own `names` override maps (line1 -> address,
            // postcode -> postcode), onto the EXISTING gad-save.php POST
            // contract — no field-name change, gad-save.php is unchanged.
            portal_location_input([
                'showCoords' => false,
                'showW3W'    => false,
                'compact'    => true,
                'names'      => ['line1' => 'address', 'postcode' => 'postcode'],
            ]);
            ?>
            <button class="btn btn-primary btn-sm mt-3" type="submit"><i class="fa-solid fa-check me-1"></i><?php echo $activeMine > 0 ? 'I accept this declaration with my new address' : 'I accept this declaration'; ?></button>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($isMgr === true && count($all) > 0): ?>
    <div class="card">
        <div class="card-header"><strong>All declarations (treasurer)</strong></div>
        <div class="card-body">
            <div class="portal-data-list">
                <?php foreach ($all as $a): ?>
                    <div class="row py-1 border-bottom small">
                        <div class="col-md-4"><strong><?php echo htmlspecialchars((string) $a['fullName'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                        <div class="col-md-2"><span class="badge bg-secondary"><?php echo htmlspecialchars(\Portal\Core\PlainLabels::value((string) $a['status']), ENT_QUOTES, 'UTF-8'); ?></span></div>
                        <div class="col-md-4 text-muted"><?php echo htmlspecialchars(date('d/m/Y', (int) strtotime((string) $a['validFrom'])), ENT_QUOTES, 'UTF-8'); ?>
                            → <?php echo $a['validTo'] !== null ? htmlspecialchars(date('d/m/Y', (int) strtotime((string) $a['validTo'])), ENT_QUOTES, 'UTF-8') : 'ongoing'; ?>
                        </div>
                        <div class="col-md-2 text-end">
                            <?php if (in_array((string) $a['status'], ['active', 'lapsed'], true) === true): ?>
                                <?php
                                $choices = ['withdraw' => ['It was never valid', 'Withdraw this declaration as never valid? NO gift will be claimed under it, including past ones.']];
                                if ((string) $a['status'] === 'active') {
                                    $choices = ['end' => ['Donor has stopped it', 'End this declaration today? Gifts made while it was in force can still be claimed.']] + $choices;
                                }
                                ?>
                                <?php foreach ($choices as $act => [$label, $ask]): ?>
                                    <form method="post" action="<?php echo htmlspecialchars(Site::url('giving/gad-save'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="<?php echo $act; ?>">
                                        <input type="hidden" name="declarationID" value="<?php echo (int) $a['declarationID']; ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm mb-1" data-confirm="<?php echo htmlspecialchars($ask, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></button>
                                    </form>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php portal_location_lookup_assets(App::cspNonce()); ?>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
