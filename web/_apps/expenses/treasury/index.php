<?php
// Path: public_html/expenses/treasury/index.php
/**
 * -----------------------------------------------------------------------------
 * Treasury — Reimbursement Dashboard 💷
 * -----------------------------------------------------------------------------
 * Lists approved expense claims awaiting reimbursement. Treasury users can
 * mark claims as Reimbursed and record payment references via a modal form.
 *
 * Who may open it (#538): only a treasurer of the organisation whose address
 * is open, or an administrator — the same test save.php applies before it
 * records a payment. Everybody else gets the standard "Access Denied" page
 * before any claim is fetched.
 *
 * A person's OWN claims are never listed (#545): nobody records their own
 * claim as paid, so offering it here would only lead to a refusal. The page
 * says so in one line.
 *
 * @package   Portal\Expenses
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.4.1
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Capabilities;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

// 📌 Page metadata for the template system
$pageTitle   = 'Treasury';
$pageSection = 'expenses';
$breadcrumbs = ['Dashboard' => Router::url(''), 'Expenses' => Router::url('expenses/treasury'), 'Treasury' => ''];

// -----------------------------------------------------------------------------
// 🔒 #538 (21 September 2026) — who may open this page at all
// -----------------------------------------------------------------------------
// WHAT WAS WRONG BEFORE: nothing in this file asked who was looking. The
// address needs a sign-in (its row in tblRoutes is protected) and that was
// the only test, so ANY signed-in account on the whole installation could
// open this page and read every approved claim of whichever organisation's
// address they were on: the claim title, the claimant's full name, their
// department, the amount and the date. That included accounts belonging to
// a DIFFERENT organisation altogether — confirmed on a real database: a
// member of organisation B, opening organisation A's address, was shown A's
// whole queue. Only the Pay button's handler (save.php) ever checked for a
// role, so a member could look at everything but pay nothing.
//
// THE FIX: the same test the Pay handler uses, asked here BEFORE the claims
// are fetched, so a refused visitor never causes the claims query to run.
// The test is `App::can()` and the capability is the ONE place the roles
// that open it are decided (#727). Like `App::hasRole()` before it, it
// answers for the organisation whose address is open and only through an
// active membership there (`Roles::hasAnyOf()` joins the same row) — so a
// treasurer of organisation B is refused on organisation A's address, and so
// is somebody
// whose membership here has ended. App::isAdmin() is true for an
// administrator of THIS organisation (through their active membership row),
// for a global administrator, and for an account carrying the older
// portal-wide isAdmin flag; that last flag opens every organisation's
// treasury, which is what it already does on every other page here, and is
// not changed by this fix.
//
// WHY THE ANSWER IS 403 AND NOT 404: the portal's standard "Access Denied"
// page is what every other role-gated page gives (expenses/view/index.php,
// the calendar, giving and payments management pages). This page is
// described in the help centre, so its existence is not a secret worth
// hiding; what must never leak is the list. Refusing here means every
// refused visitor — a member without the role, a member of another
// organisation, an ended membership — gets the same page for the same cost:
// one role lookup and no claims query.
//
// WHAT THIS CANNOT DO: it does not stop a non-member reaching this
// organisation's address at all, or seeing its name and navigation on the
// refusal page — every page of the portal behaves that way today, and that
// is not this page's to change.
//
// THE ROLE IS NO LONGER NAMED HERE (#727). This page, save.php and the
// claim page all ask `Capabilities::EXPENSES_TREASURY`, which ships
// pointing at the `treasurer` role — so the three read identically, as
// they did when each spelled the key for itself, and an organisation can
// now point the door at a finance officer of its own without anybody
// editing PHP. Capital letters never mattered and still do not: the
// registry lower-cases every key.
if (App::can(Capabilities::EXPENSES_TREASURY) === false && App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

// 📋 Flash message
$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? 'info';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

// 📋 Fetch approved claims awaiting reimbursement — except the viewer's own
//    (#545). save.php refuses a person's own claim, so listing it would be
//    offering a Pay button that cannot work. The same `EC.userID <> ?` is
//    in both approval-list queries (approve/index.php).
$claims = [];
$siteId = Site::id();
$currentUserId = (int) ($_SESSION['user_id'] ?? 0);
$stmt = $mysqli->prepare(
    'SELECT EC.claimID, EC.claimTitle, U.fullName, D.deptName, EC.totalAmount, EC.`currency`, EC.createdAt '
    . 'FROM tblExpenseClaims EC '
    . 'JOIN tblUsers U ON U.userID = EC.userID '
    . 'JOIN tblDepts D ON D.deptID = EC.deptID '
    . 'WHERE EC.status = "Approved" AND EC.siteID = ? AND EC.userID <> ? '
    . 'ORDER BY EC.createdAt DESC'
);
if ($stmt !== false) {
    $stmt->bind_param('ii', $siteId, $currentUserId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $claims[] = $row;
    }
    $stmt->close();
}

// 💷 Each claim in its OWN currency, written here once (#966, D-139): the
//    list and the Review window both read `totalWords`, so neither builds a
//    symbol of its own (the window used to write a pound sign, by its escape code,
//    whatever the claim was in). `quotedWords` lists the lines quoted in
//    another currency, added up per currency, so the person deciding sees
//    both figures; the claim's own figure is the one approved and paid.
$quotedByClaim = \Portal\Core\ExpenseRules::quotedElsewhere($mysqli, array_map(static fn (array $c): int => (int) $c['claimID'], $claims));
foreach ($claims as $ci => $c) {
    $claims[$ci]['totalWords']  = \Portal\Core\Currency::formatMajor((float) $c['totalAmount'], (string) ($c['currency'] ?? ''));
    $claims[$ci]['quotedWords'] = implode('; ', $quotedByClaim[(int) $c['claimID']] ?? []);
}

// 📝 D-130 (the owner, 11 November 2026): every look at expense records is
//    recorded. Opening this list writes one `ExpenseTreasuryListView` record
//    naming the person (#626) and saying HOW MANY claims it showed — no title,
//    name or amount. A list showing none records nothing, and a refused
//    visitor was answered with 403 above and records nothing either.
if (count($claims) > 0) {
    Logger::activity('ExpenseTreasuryListView', 'Opened the expense treasury list: ' . count($claims) . ' claim(s) shown');
}

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?> alert-dismissible fade show">
        <?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- 💷 Treasury Dashboard -->
<h1 class="mb-4"><i class="fa-solid fa-money-bill-wave me-2"></i>Treasury — Approved Claims</h1>

<!-- #545: said whether or not the list is empty, so a treasurer looking for
     a claim they made themselves is told why it is not here. -->
<p class="small text-secondary">Your own claims are not listed here: somebody else must pay them.</p>

<?php if (empty($claims) === true): ?>
    <div class="alert alert-info">No approved claims awaiting reimbursement.</div>
<?php else: ?>

    <!-- 📋 Responsive data list (replaces <table>) -->
    <div class="portal-data-list">
        <!-- 🏷️ Header row (visible on md+ screens) -->
        <div class="portal-data-row portal-data-header d-none d-md-flex">
            <div class="col-md-1">ID</div>
            <div class="col-md-3">Title</div>
            <div class="col-md-2">Claimant</div>
            <div class="col-md-2">Department</div>
            <div class="col-md-1 text-end">Total</div>
            <div class="col-md-2 text-end">Submitted</div>
            <div class="col-md-1 text-end"></div>
        </div>

        <?php foreach ($claims as $c): ?>
            <div class="portal-data-row">
                <div class="col-12 col-md-1">
                    <?php
                    // 📎 #867: the claim number opens the claim's own page, where its
                    //    receipts are listed and can be opened — so a treasurer can
                    //    look at the evidence before paying. Safe to draw for every
                    //    row: this page opens only for `expenses.treasury` or an
                    //    administrator, and `reachToSee()` — which the claim page and
                    //    the receipt address ask — gives exactly those two every claim.
                    ?>
                    <span class="d-md-none fw-semibold">ID: </span><a href="<?php echo htmlspecialchars(Router::url('expenses/view') . '?id=' . (int) $c['claimID'], ENT_QUOTES, 'UTF-8'); ?>" data-claim-link="<?php echo (int) $c['claimID']; ?>" title="Open the claim and its receipts">#<?php echo (int) $c['claimID']; ?></a>
                </div>
                <div class="col-12 col-md-3">
                    <span class="d-md-none fw-semibold">Title: </span><?php echo htmlspecialchars($c['claimTitle'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <div class="col-12 col-md-2">
                    <span class="d-md-none fw-semibold">Claimant: </span><?php echo htmlspecialchars($c['fullName'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <div class="col-12 col-md-2">
                    <span class="d-md-none fw-semibold">Dept: </span><?php echo htmlspecialchars($c['deptName'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <div class="col-12 col-md-1 text-md-end">
                    <span class="d-md-none fw-semibold">Total: </span><span data-claim-total><?php echo htmlspecialchars($c['totalWords'], ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php if ($c['quotedWords'] !== ''): ?>
                        <small class="d-block text-muted" data-claim-quoted><?php echo htmlspecialchars($c['quotedWords'], ENT_QUOTES, 'UTF-8'); ?></small>
                    <?php endif; ?>
                </div>
                <div class="col-12 col-md-2 text-md-end small text-secondary">
                    <span class="d-md-none fw-semibold">Submitted: </span><?php echo \Portal\Core\I18n::formatMomentDate($c['createdAt']); ?>
                </div>
                <div class="col-12 col-md-1 text-md-end mt-2 mt-md-0">
                    <button class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#payModal"
                            data-claim='<?php echo htmlspecialchars(json_encode($c, JSON_HEX_TAG | JSON_HEX_APOS), ENT_QUOTES, 'UTF-8'); ?>'>
                        Pay
                    </button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

<?php endif; ?>

<!-- 💳 Reimbursement Modal -->
<div class="modal fade" id="payModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
        <div class="modal-content">
            <form method="post" action="<?php echo htmlspecialchars(Router::url('expenses/treasury/save'), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="claimID" id="payClaimID">
                <div class="modal-header">
                    <h5 class="modal-title">Record Reimbursement</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div id="payClaimDetails"></div>
                    <div class="mb-3">
                        <label class="form-label">Payment Reference(s)</label>
                        <input type="text" class="form-control" name="payRef[]" placeholder="e.g. BACS-12345" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Comments (optional)</label>
                        <textarea class="form-control" name="comments" rows="3"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success">Mark as Reimbursed</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- 📦 Modal population script -->
<script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
const payModal = document.getElementById('payModal');
payModal.addEventListener('show.bs.modal', ev => {
    const btn  = ev.relatedTarget;
    const data = JSON.parse(btn.getAttribute('data-claim'));
    document.getElementById('payClaimID').value = data.claimID;
    const container = document.getElementById('payClaimDetails');
    container.textContent = '';
    const dl = document.createElement('dl');
    dl.className = 'row';
    const fields = [
        ['Title', data.claimTitle],
        ['Claimant', data.fullName],
        ['Department', data.deptName],
        ['Total', data.totalWords],
        ['Quoted in another currency', data.quotedWords || 'Nothing: every line is in the claim\'s own currency'],
        ['Submitted', data.createdAt]
    ];
    fields.forEach(([label, value]) => {
        const dt = document.createElement('dt');
        dt.className = 'col-sm-4';
        dt.textContent = label;
        const dd = document.createElement('dd');
        dd.className = 'col-sm-8';
        dd.textContent = value;
        dl.appendChild(dt);
        dl.appendChild(dd);
    });
    container.appendChild(dl);
});
</script>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
