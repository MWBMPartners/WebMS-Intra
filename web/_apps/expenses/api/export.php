<?php
/**
 * 📄 web/_apps/expenses/api/export.php
 *
 * Hands back the organisation's expense claims as a CSV file — every claim
 * for an administrator or a treasurer, and for a holder of the `approver`
 * role only the claims of the departments they approve for (#648, D-103).
 * Who may download it at all is `ExpenseRules::mayExportClaims()`; which rows
 * they get is `ExpenseRules::reachToSee()`, applied inside the query.
 *
 * NOT AN API ENDPOINT, despite the folder (#675). This file is reached through
 * the ORDINARY page router: `tblRoutes` holds
 * `expenses/api/export` -> `expenses/api/export.php`, and `Router::dispatch()`
 * resolves a target under `PORTAL_APPS` first. At that address NEITHER the
 * `api.expenses.export.enabled` row NOR the Expenses app's own API-folder
 * switch applies — two fewer gates than the folder name implies. The
 * `api/expenses/export` address that ApiRouter WOULD serve answers 403,
 * because that row is deliberately not seeded: a bearer-token client could
 * not use this handler anyway, since it needs a session and a form POST
 * carrying the anti-forgery token (#1222: never in the address).
 *
 * Its own path comment used to say `web/public_html/...`, left behind by the
 * #159 move of app pages out of the web root, and it called itself an
 * "endpoint" — which is the exact misreading that made #675 report a working
 * download as a dead handler.
 *
 * @package   WebMS Intra
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present All Rights Reserved
 * @license   All Rights Reserved
 * @version   0.8.1
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/77
 */

declare(strict_types=1);

// 🔧 Bootstrap
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use Portal\Core\Auth;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\CsvExporter;
use Portal\Core\ExpenseRules;
use Portal\Core\Logger;

// 🔒 Authentication & authorisation
Auth::ensureSession();
Auth::requireLogin();

// 🔑 Only an administrator, a treasurer (D-040), or somebody holding the
//    `approver` role may download the spreadsheet.
//
//    THE RULE ITSELF IS NOT HERE ANY MORE (#675). It is
//    ExpenseRules::mayExportClaims(), because the Export button on
//    `expenses/approve` has to ask the same question and the two must never
//    be able to disagree. They did: the button was drawn for everybody who
//    could open that page, and this gate then refused most of them with the
//    bare "Forbidden" below. Do not put a second role test in either file.
//
//    Kept from the earlier version because it is worth knowing: these gates
//    live on `App`, not `Auth`. `Auth::isAdmin()` and `Auth::isApprover()` do
//    not exist, and the original code called them, so it fatalled before any
//    export logic could run at all.
if (ExpenseRules::mayExportClaims() === false) {
    http_response_code(403);
    exit('Forbidden');
}

// 📮 A form POST only (#1222). The Export button used to be a link with
//    `?csrf_token=...` on the end, and an address is copied into server logs,
//    browser histories and anything pasted to somebody else. An old bookmark
//    or typed address gets no file and is sent back to the page with the button.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $_SESSION['flash_msg']  = 'To download the spreadsheet, press the Export button on this page.';
    $_SESSION['flash_type'] = 'info';
    header('Location: ' . Router::url('expenses/approve'));
    exit();
}

// 🛡️ Form-token check on a download — deliberately the non-spending one.
//    WHAT WAS WRONG HERE (#634): this used Auth::verifyCsrf(), which REPLACES
//    the token whenever it accepts one. The approvals page that holds this
//    export link also holds the form that approves or rejects a claim, built
//    from the same token. So downloading the list spent the token and the next
//    approval was refused; approving first killed the export link. Nothing
//    reported it as a token problem — the person simply saw a failure on a
//    money page. A download cannot take a replacement token from its own
//    answer, because the answer is the CSV file itself.
//    This export only READS, so single use buys nothing here. See the long
//    note on Auth::verifyCsrfWithoutSpending() for what that gives up.
$postedToken = $_POST['csrf_token'] ?? '';
if (is_string($postedToken) === false || Auth::verifyCsrfWithoutSpending($postedToken) === false) {
    $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
    $_SESSION['flash_type'] = 'danger';
    // ⚠️ WHAT WAS WRONG HERE (#612): this sent the person to 'expenses', which is not
    //    an address anyone answers (the pages are expenses/submit, /approve,
    //    /treasury and /view), so an expired form token ended in "page not found"
    //    instead of the message set just above. The export button lives on the
    //    approvals page (expenses/approve/index.php), which also shows
    //    `flash_msg`, so that is where the person goes back to.
    header('Location: ' . Router::url('expenses/approve'));
    exit();
}

// 🌐 Site context
$siteId = Site::id();

// 👁️ WHICH claims go in the file (#648, D-103).
//
//    WHAT WAS WRONG. The query below asked `WHERE EC.siteID = ?` and nothing
//    else, so a holder of the organisation-wide Approver role — who on the
//    approvals page this button sits on is shown only their own departments'
//    claims — downloaded every claimant's name, department, claim title,
//    date, amount and status for the whole organisation in one file.
//
//    The owner's answer: the role downloads only the claims of the
//    departments its holder approves for; an administrator and a treasurer
//    get every claim, as they see every claim on the claim page. The rule is
//    `ExpenseRules::reachToSee()` — the SAME reach the claim page asks, so a
//    claim is in this file exactly when its holder could open it there (their
//    own claims in other departments aside: those are on their own Expenses
//    page). It is applied INSIDE the query, never by dropping rows after
//    reading them, so no other department's claim is ever read into memory
//    for this person.
//
//    Somebody with the role and no department at all gets the heading row
//    alone (`1 = 0`), which is what their approvals page shows them: nothing.
$userId   = (int) ($_SESSION['user_id'] ?? 0);
$reachSee = ExpenseRules::reachToSee($mysqli, $userId, $siteId);
$reach    = ExpenseRules::reachSql($reachSee, 'EC.deptID');

// 📊 Query expense claims
$sql = "SELECT
            EC.claimID,
            U.fullName       AS Claimant,
            D.deptName       AS Department,
            EC.claimTitle    AS Title,
            EC.claimDate     AS Date,
            EC.totalAmount   AS Amount,
            EC.`currency`    AS Currency,
            EC.status        AS Status
        FROM tblExpenseClaims EC
        JOIN tblUsers U ON U.userID = EC.userID
        LEFT JOIN tblDepts D ON D.deptID = EC.deptID
        WHERE EC.siteID = ? AND " . $reach['sql'] . "
        ORDER BY EC.claimDate DESC";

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
$stmt->bind_param('i' . $reach['types'], $siteId, ...$reach['params']);
$stmt->execute();
$result = $stmt->get_result();

$rows = [];
while ($row = $result->fetch_assoc()) {
    $rows[] = $row;
}
$stmt->close();

// 📝 D-130 (the owner, 11 November 2026): every look at expense records is
//    recorded — the claim page, a receipt, and this spreadsheet. One
//    `ExpenseClaimsExport` record, naming its person (#626), saying WHAT was
//    exported — which claims the file covered (every department, or the
//    department numbers of this person's reach) and how many rows — and never
//    the rows themselves: no claimant, title or amount. Written after the
//    rows are read and before the file is sent, so it records a download
//    that is about to happen; `Logger::activity()` never throws. A refused
//    request (no right to the file, or a form token that is no good) is
//    answered above and records nothing. The same rule as every other
//    expense look: a file holding NO claim (the heading row alone, which is
//    what somebody with the role and no department gets) showed nothing and
//    records nothing.
if (count($rows) > 0) {
    Logger::activity(
        'ExpenseClaimsExport',
        'Downloaded the expenses spreadsheet: '
            . (($reachSee['all'] ?? false) === true ? 'every department' : 'department(s) ' . implode(', ', $reachSee['depts'] ?? []))
            . ', ' . count($rows) . ' claim(s)'
    );
}

// 📥 Send CSV download.
//
//    THE DATE IS THE ORGANISATION'S OWN (#604). `date()` would use whatever
//    zone PHP is configured with, which is not necessarily the zone the
//    organisation keeps its diary in — so late on a Sunday evening in Sydney
//    the file would be named for Saturday. `Site::timezone()` is the ONE place
//    an organisation's zone is answered; never read tblSites.timezone here.
$today    = new DateTimeImmutable('now', new DateTimeZone(Site::timezone()));
$filename = 'expenses-export-' . $today->format('Y-m-d') . '.csv';

//    THE HEADINGS ARE PASSED IN, and that is deliberate (#675). Left to
//    itself, CsvExporter::download() takes them from `array_keys($rows[0])`
//    and writes NO HEADING ROW AT ALL when there are no rows. So an
//    administrator of an organisation with no claims yet downloaded a file of
//    three bytes — the byte-order mark and nothing else — while the API
//    description promised a heading row and a column order. Found by the
//    independent check on 30 October 2026.
//
//    Naming them here also makes the documented order load-bearing rather
//    than a side effect of the order the SELECT's aliases happen to come back
//    in, so a reordered query can no longer silently reorder somebody's
//    spreadsheet columns.
CsvExporter::download(
    $filename,
    $rows,
    // 💷 `Currency` beside `Amount` (#966, D-139): a claim keeps the currency it
    //    was made in, so two claims in one file may be in two currencies, and a
    //    spreadsheet that added the Amount column up without it would add
    //    across them. Empty for an older claim that recorded none.
    ['claimID', 'Claimant', 'Department', 'Title', 'Date', 'Amount', 'Currency', 'Status']
);
