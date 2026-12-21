<?php
// Path: public_html/giving/manage.php
/**
 * Giving — treasurer manage view: filter, browse, and record entries.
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

// 📅 THE RANGE IS CHECKED BEFORE ANY QUERY (#891, #892) -- the same rule,
//    for the same reason, as giving/reports.php: both ends go into
//    `donatedAt BETWEEN ? AND ?`, which answers a day that does not exist
//    differently on MySQL 8.0/8.4 (no gifts) and on 9.7 and MariaDB (some),
//    measured. An emptied box counts as not chosen; anything else must be a
//    real day (Giving::isRealDay()) or the page refuses with 400 and runs no
//    query. (The HMRC link below carries these same two values, so it can
//    only ever be handed a range this page accepted.)
$from = $_GET['from'] ?? '';
$to   = $_GET['to']   ?? '';
$from = $from === '' ? date('Y-01-01') : $from;
$to   = $to === '' ? date('Y-m-d') : $to;
if (Giving::isRealDay($from) === false || Giving::isRealDay($to) === false) {
    Router::renderError(400);
    return;
}
// 💷 Gifts the HMRC claim file leaves out because they are not in pounds
//    (#966, D-139): said beside the link, so it is never silent.
$hmrcLeftOut = Giving::hmrcLeftOutCount($siteId, $from, $to);
$catId = (int)    ($_GET['cat']  ?? 0);
$donorQ = trim((string) ($_GET['donor'] ?? ''));

$sql = 'SELECT e.entryID, e.donatedAt, e.amountPence, e.currency, e.method, e.reference, e.`refundedAt`, '
    . '       e.donorID, e.donorName, c.name AS categoryName, u.fullName AS donorFullName, '
    . '       pc.name AS campaignName '
    . 'FROM tblGivingEntry e '
    . 'INNER JOIN tblGivingCategory c ON c.categoryID = e.categoryID '
    . 'LEFT JOIN tblUsers u ON u.userID = e.donorID '
    . 'LEFT JOIN tblPledgeCampaigns pc ON pc.campaignID = e.campaignID '
    . 'WHERE e.siteID = ? AND e.donatedAt BETWEEN ? AND ?';
$types  = 'iss';
$params = [$siteId, $from, $to];
if ($catId > 0) {
    $sql .= ' AND e.categoryID = ?';
    $types .= 'i';
    $params[] = $catId;
}
if ($donorQ !== '') {
    $sql .= ' AND (u.fullName LIKE ? OR e.donorName LIKE ?)';
    $like = '%' . $donorQ . '%';
    $types .= 'ss';
    $params[] = $like;
    $params[] = $like;
}
$sql .= ' ORDER BY e.donatedAt DESC, e.entryID DESC LIMIT 500';

$entries = [];
$stmt = $db->prepare($sql);
if ($stmt !== false) {
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $entries[] = $r;
    }
    $stmt->close();
}

$categories = [];
$stmt = $db->prepare('SELECT categoryID, name FROM tblGivingCategory WHERE siteID = ? AND isActive = 1 ORDER BY sortOrder, name');
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $categories[] = $r;
    }
    $stmt->close();
}

// 🎯 Active pledge campaigns (#299 sub-feature 2) — for the "Record an
// entry" form's Campaign selector (Auto / None / explicit choice).
$activeCampaigns = [];
$stmt = $db->prepare('SELECT campaignID, name FROM tblPledgeCampaigns WHERE siteID = ? AND isActive = 1 ORDER BY name');
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $rs = $stmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $activeCampaigns[] = $r;
    }
    $stmt->close();
}

// 💷 The listed gifts' total PER CURRENCY (D-139): each gift keeps the currency
//    it was given in, and two currencies are never added together.
$totals = [];
foreach ($entries as $e) {
    \Portal\Core\Currency::addTo($totals, (string) ($e['currency'] ?? ''), (int) $e['amountPence']);
}

// ✍️ What the form starts with: what was typed and refused a moment ago, else
//    the gift being changed (?edit=N), else nothing.
$form = ['entryID' => 0, 'donorName' => '', 'nonMember' => false, 'categoryID' => 0, 'amount' => '', 'donatedAt' => date('Y-m-d'), 'method' => 'cash', 'reference' => '', 'notes' => '', 'campaignID' => 0];
$draft = $_SESSION['giving_entry_draft'] ?? null;
unset($_SESSION['giving_entry_draft']);
if (is_array($draft) === true && (int) ($draft['siteID'] ?? 0) === $siteId && (int) ($draft['userID'] ?? 0) === (int) ($_SESSION['user_id'] ?? 0)) {
    $form = array_merge($form, array_intersect_key($draft, $form));
} elseif (is_scalar($_GET['edit'] ?? null) === true && (int) $_GET['edit'] > 0) {
    $editWanted = (int) $_GET['edit'];
    $stmt = $db->prepare('SELECT `e`.*, `u`.`fullName` AS `donorFullName` FROM `tblGivingEntry` `e` LEFT JOIN `tblUsers` `u` ON `u`.`userID` = `e`.`donorID` WHERE `e`.`entryID` = ? AND `e`.`siteID` = ?');
    $stmt->bind_param('ii', $editWanted, $siteId);
    $stmt->execute();
    $found = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($found !== null) {
        $form = [
            'entryID'    => $editWanted,
            'donorName'  => $found['donorID'] !== null ? (string) $found['donorFullName'] . ' [#' . (int) $found['donorID'] . ']' : (string) ($found['donorName'] ?? ''),
            'nonMember'  => $found['donorID'] === null && (string) ($found['donorName'] ?? '') !== '',
            'categoryID' => (int) $found['categoryID'],
            'amount'     => number_format(((int) $found['amountPence']) / 100, 2, '.', ''),
            'donatedAt'  => (string) $found['donatedAt'],
            'method'     => (string) $found['method'],
            'reference'  => (string) ($found['reference'] ?? ''),
            'notes'      => (string) ($found['notes'] ?? ''),
            'campaignID' => $found['campaignID'] !== null ? (int) $found['campaignID'] : -1,
        ];
    }
}

$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
$csrf = Auth::csrfToken();

$pageTitle   = 'Manage Giving';
$pageSection = 'giving';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Giving' => Site::url('giving'), 'Manage' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType !== '' ? $flashType : 'info', ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-hand-holding-dollar me-2"></i>Manage Giving</h1>
    <div class="d-flex gap-2">
        <a href="<?php echo htmlspecialchars(Site::url('giving/campaigns'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm">Campaigns</a>
        <a href="<?php echo htmlspecialchars(Site::url('giving/count'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm">Count</a>
        <a href="<?php echo htmlspecialchars(Site::url('giving/reconcile'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm">Reconcile</a>
        <a href="<?php echo htmlspecialchars(Site::url('giving/categories'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm">Categories</a>
        <?php /* The largest online gift (#992, D-172) is set on Member limits, which is for administrators: the page itself refuses anybody else. */ ?>
        <?php if (\Portal\Core\App::isAdmin() === true): ?>
            <a href="<?php echo htmlspecialchars(Site::url('admin/settings/member-limits'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm">Online gift limit</a>
        <?php endif; ?>
        <a href="<?php echo htmlspecialchars(Site::url('giving/reports'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm">Reports</a>
        <?php if (Giving::giftAidOffered(Site::id()) === true): ?>
            <a href="<?php echo htmlspecialchars(Site::url('giving/hmrc-export'), ENT_QUOTES, 'UTF-8'); ?>?from=<?php echo urlencode($from); ?>&to=<?php echo urlencode($to); ?>" class="btn btn-outline-warning btn-sm"><i class="fa-solid fa-file-csv me-1"></i>HMRC CSV</a>
        <?php endif; ?>
        <a href="<?php echo htmlspecialchars(Site::url('giving/statements'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary btn-sm"><i class="fa-solid fa-file-invoice me-1"></i>Statements</a>
    </div>
</div>
<?php if ($hmrcLeftOut > 0): ?>
    <div class="alert alert-light border small" role="note" data-hmrc-left-out="<?php echo (int) $hmrcLeftOut; ?>">
        The HMRC CSV for these dates leaves out <?php echo (int) $hmrcLeftOut; ?> gift(s) by Gift Aid donors that were
        recorded in another currency than pounds, or with no currency recorded. Gift Aid is a UK scheme claimed in
        pounds, and the portal does not convert a gift into pounds for a claim.
    </div>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-header"><strong><?php echo $form['entryID'] > 0 ? 'Change entry #' . (int) $form['entryID'] : 'Record an entry'; ?></strong></div>
    <div class="card-body">
        <form method="post" action="<?php echo htmlspecialchars(Site::url('giving/entry-save'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2 align-items-end">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <?php if ($form['entryID'] > 0): ?>
                <input type="hidden" name="entryID" value="<?php echo (int) $form['entryID']; ?>">
            <?php endif; ?>
            <div class="col-md-3">
                <label class="form-label small">Donor (search by name)</label>
                <input type="text" class="form-control form-control-sm" name="donorName" list="giving-donors" placeholder="Member name or anonymous" value="<?php echo htmlspecialchars((string) $form['donorName'], ENT_QUOTES, 'UTF-8'); ?>">
                <datalist id="giving-donors">
                    <?php
                    // 🛡️ Site-scoped — mirrors assets/loan.php's counterparty
                    // picker (INNER JOIN tblUserSites) so this treasurer can't
                    // see, and therefore can't attribute a gift to, a member
                    // of another tenant/site.
                    $donorStmt = $db->prepare(
                        'SELECT u.userID, u.fullName, u.emailAddress, u.createdAt FROM tblUsers u '
                        . 'INNER JOIN tblUserSites us ON us.userID = u.userID AND us.siteID = ? AND us.isActive = 1 '
                        . 'WHERE u.isActive = 1 ORDER BY u.fullName LIMIT 500'
                    );
                    if ($donorStmt !== false) {
                        $donorStmt->bind_param('i', $siteId);
                        $donorStmt->execute();
                        $r = $donorStmt->get_result();
                        while ($u = $r->fetch_assoc()) {
                            // The number is what is matched; the label helps tell two namesakes apart.
                            $mail  = (string) ($u['emailAddress'] ?? '');
                            $at    = strpos($mail, '@');
                            $label = ($at !== false && $at > 0 ? mb_substr($mail, 0, 1) . '…' . substr($mail, $at) . ', ' : '') . 'joined ' . substr((string) $u['createdAt'], 0, 4);
                            echo '<option value="' . htmlspecialchars((string) $u['fullName'] . ' [#' . (int) $u['userID'] . ']', ENT_QUOTES, 'UTF-8') . '" label="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '">';
                        }
                        $donorStmt->close();
                    }
                    ?>
                </datalist>
            </div>
            <div class="col-md-2">
                <label class="form-label small">Category</label>
                <select class="form-select form-select-sm" name="categoryID" required>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?php echo (int) $c['categoryID']; ?>" <?php echo (int) $form['categoryID'] === (int) $c['categoryID'] ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) $c['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small">Amount</label>
                <input type="text" class="form-control form-control-sm" name="amount" required inputmode="decimal" placeholder="50.00" value="<?php echo htmlspecialchars((string) $form['amount'], ENT_QUOTES, 'UTF-8'); ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label small">Date</label>
                <input type="date" class="form-control form-control-sm" name="donatedAt" value="<?php echo htmlspecialchars((string) $form['donatedAt'], ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small">Method</label>
                <select class="form-select form-select-sm" name="method">
                    <?php foreach (['cash' => 'Cash', 'cheque' => 'Cheque', 'bank-transfer' => 'Bank transfer', 'card' => 'Card', 'standing-order' => 'Standing order', 'other' => 'Other'] as $mv => $ml): ?>
                        <option value="<?php echo $mv; ?>" <?php echo $form['method'] === $mv ? 'selected' : ''; ?>><?php echo $ml; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small">Campaign</label>
                <select class="form-select form-select-sm" name="campaignID">
                    <option value="0">Auto (donor's open pledge)</option>
                    <option value="-1" <?php echo (int) $form['campaignID'] === -1 ? 'selected' : ''; ?>>None</option>
                    <?php
                    // A gift being changed keeps its campaign even if that campaign has since ended.
                    if ((int) $form['campaignID'] > 0 && in_array((int) $form['campaignID'], array_map('intval', array_column($activeCampaigns, 'campaignID')), true) === false): ?>
                        <option value="<?php echo (int) $form['campaignID']; ?>" selected>Keep its present campaign</option>
                    <?php endif; ?>
                    <?php foreach ($activeCampaigns as $ac): ?>
                        <option value="<?php echo (int) $ac['campaignID']; ?>" <?php echo (int) $form['campaignID'] === (int) $ac['campaignID'] ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) $ac['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-1">
                <button class="btn btn-primary btn-sm w-100" type="submit"><?php echo $form['entryID'] > 0 ? 'Save' : '<i class="fa-solid fa-plus"></i><span class="visually-hidden">Record</span>'; ?></button>
            </div>
            <div class="col-md-6">
                <input type="text" class="form-control form-control-sm" name="reference" placeholder="Reference (cheque no., transfer ref…)" value="<?php echo htmlspecialchars((string) $form['reference'], ENT_QUOTES, 'UTF-8'); ?>">
            </div>
            <div class="col-md-6">
                <input type="text" class="form-control form-control-sm" name="notes" placeholder="Notes (optional)" value="<?php echo htmlspecialchars((string) $form['notes'], ENT_QUOTES, 'UTF-8'); ?>">
            </div>
            <div class="col-12 form-check ms-2">
                <input type="checkbox" class="form-check-input" id="giving-non-member" name="nonMember" value="1" <?php echo $form['nonMember'] === true ? 'checked' : ''; ?>>
                <label class="form-check-label small" for="giving-non-member">This giver is not a member (record the gift under the name as typed)</label>
            </div>
            <?php if ($form['entryID'] > 0): ?>
                <div class="col-12"><a class="small" href="<?php echo htmlspecialchars(Site::url('giving/manage'), ENT_QUOTES, 'UTF-8'); ?>">Cancel the change</a></div>
            <?php endif; ?>
        </form>
        <p class="small text-muted mt-2">Leave the donor blank for anonymous cash. To record a member's gift, pick them from the list: two members can share a name, so each is shown with a number.</p>
    </div>
</div>

<form method="get" class="row g-2 align-items-end mb-3">
    <div class="col-md-2">
        <label class="form-label small">From</label>
        <input type="date" name="from" value="<?php echo htmlspecialchars($from, ENT_QUOTES, 'UTF-8'); ?>" class="form-control form-control-sm">
    </div>
    <div class="col-md-2">
        <label class="form-label small">To</label>
        <input type="date" name="to" value="<?php echo htmlspecialchars($to, ENT_QUOTES, 'UTF-8'); ?>" class="form-control form-control-sm">
    </div>
    <div class="col-md-3">
        <label class="form-label small">Category</label>
        <select class="form-select form-select-sm" name="cat">
            <option value="0">All</option>
            <?php foreach ($categories as $c): ?>
                <option value="<?php echo (int) $c['categoryID']; ?>" <?php echo $catId === (int) $c['categoryID'] ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) $c['name'], ENT_QUOTES, 'UTF-8'); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-3">
        <label class="form-label small">Donor</label>
        <input type="text" name="donor" value="<?php echo htmlspecialchars($donorQ, ENT_QUOTES, 'UTF-8'); ?>" class="form-control form-control-sm">
    </div>
    <div class="col-md-2">
        <button class="btn btn-outline-primary btn-sm w-100">Filter</button>
    </div>
</form>

<div class="alert alert-light border d-flex justify-content-between align-items-center">
    <strong><?php echo count($entries); ?></strong> entries
    <strong>Total: <?php echo htmlspecialchars(\Portal\Core\Currency::totalsWords($totals, $currency), ENT_QUOTES, 'UTF-8'); ?></strong>
</div>
<?php if (count($entries) >= 500): ?>
    <p class="small text-muted">Showing the newest 500 matching entries, and the total above counts only these. Use the filters to narrow the list.</p>
<?php endif; ?>

<?php if (count($entries) === 0): ?>
    <div class="alert alert-info">No entries match the filter.</div>
<?php else: ?>
    <div class="card"><div class="card-body">
        <div class="portal-data-list">
            <?php foreach ($entries as $e):
                $donor = (string) ($e['donorFullName'] ?? '') !== ''
                    ? (string) $e['donorFullName']
                    : ((string) ($e['donorName'] ?? '') !== '' ? (string) $e['donorName'] : 'Anonymous');
            ?>
                <div class="row py-1 border-bottom small">
                    <div class="col-md-1"><?php echo htmlspecialchars(date('d/m', (int) strtotime((string) $e['donatedAt'])), ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-md-3"><?php echo htmlspecialchars($donor, ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-md-2">
                        <?php echo htmlspecialchars((string) $e['categoryName'], ENT_QUOTES, 'UTF-8'); ?>
                        <?php if ($e['refundedAt'] !== null): ?>
                            <span class="badge text-bg-warning" data-entry-refunded="<?php echo (int) $e['entryID']; ?>" title="The payment was refunded. Not counted in totals, statements or the Gift Aid claim.">Refunded</span>
                        <?php endif; ?>
                        <?php if ((string) ($e['campaignName'] ?? '') !== ''): ?>
                            <span class="badge text-bg-info"><?php echo htmlspecialchars((string) $e['campaignName'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-2 text-muted"><?php echo htmlspecialchars(\Portal\Core\PlainLabels::value((string) $e['method']), ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-md-2 text-muted"><?php echo htmlspecialchars((string) ($e['reference'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-md-1 text-end"><strong><?php echo htmlspecialchars(Giving::formatAmount((int) $e['amountPence'], (string) ($e['currency'] ?? $currency)), ENT_QUOTES, 'UTF-8'); ?></strong></div>
                    <div class="col-md-1 text-end">
                        <a class="btn btn-link btn-sm p-0 me-2" data-entry-edit="<?php echo (int) $e['entryID']; ?>" href="<?php echo htmlspecialchars(Site::url('giving/manage') . '?edit=' . (int) $e['entryID'], ENT_QUOTES, 'UTF-8'); ?>" title="Change this entry"><i class="fa-solid fa-pen"></i><span class="visually-hidden">Change</span></a>
                        <form method="post" action="<?php echo htmlspecialchars(Site::url('giving/entry-delete'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="entryID" value="<?php echo (int) $e['entryID']; ?>">
                            <button type="submit" class="btn btn-link btn-sm text-danger p-0" data-confirm="Delete this entry?">
                                <i class="fa-solid fa-trash"></i>
                            </button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div></div>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
