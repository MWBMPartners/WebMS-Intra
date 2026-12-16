<?php
// Path: _apps/expenses/api/delete.php
/**
 * -----------------------------------------------------------------------------
 * Expenses API — "Delete" a claim, which WITHDRAWS it 💰↩️
 * -----------------------------------------------------------------------------
 * The address is kept for integrations, but it has never been safe to do what
 * its name says, so it does not. It used to HARD-DELETE a Pending claim: the
 * claim's approvals went with it (ON DELETE CASCADE), so a claim one approver
 * had already approved could be made to vanish, and its receipts and PDF were
 * left on disk with nothing pointing at them, out of reach of any erasure.
 *
 * It now does exactly what the Withdraw button does (`expenses/withdraw/save`):
 * the claim's status becomes Withdrawn and NOTHING is deleted. The same rules:
 *
 *   - only the person who made the claim may do it, in a signed-in session.
 *     An administrator, or an API key, is refused with 409: the owner decided
 *     on 12 October 2026 that only the claimant withdraws, and that anybody
 *     else who wants a claim gone rejects it;
 *   - a caller who is neither the claimant nor an administrator gets the same
 *     404 as for a claim number that does not exist (#648);
 *   - only while it is Pending, asked again under a row lock (#647);
 *   - the approvers are told, as they are when the button is pressed.
 *
 *   DELETE /api/v1/expenses/{id}
 *   (or POST /api/expenses/delete?id=N — legacy alias, {"claimID": N} in body)
 *
 * @package   Portal\API\Expenses
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.2.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/323
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\ApiAuth;
use Portal\Core\ApiResponse;
use Portal\Core\App;
use Portal\Core\ExpenseMailer;
use Portal\Core\ExpenseRules;
use Portal\Core\Logger;
use Portal\Core\Site;

ApiAuth::requireMethod('POST');
$body = ApiAuth::requireWrite('expenses:write', sessionNeedsAdmin: false);

$claimId = (int) ($_GET['id'] ?? $body['claimID'] ?? 0);
if ($claimId <= 0) {
    ApiResponse::error('claimID is required', 400);
}

$db     = App::db();
$siteId = Site::id();

// 🔍 Fetch the claim first — 404 if missing/wrong site; needed for both the
//    owner-or-admin check (session mode) and the audit trail's oldData.
$fetch = $db->prepare(
    'SELECT claimID, siteID, userID, deptID, claimTitle, claimDate, totalAmount, status '
    . 'FROM tblExpenseClaims WHERE claimID = ? AND siteID = ? LIMIT 1'
);
if ($fetch === false) {
    Logger::errorPlatform('MySQL', 'Error', 'API_EXP_DELETE_FETCH_PREP', $db->error, '');
    ApiResponse::error('Database error', 500);
}
$fetch->bind_param('ii', $claimId, $siteId);
$fetch->execute();
$old = $fetch->get_result()->fetch_assoc();
$fetch->close();
if ($old === null) {
    ApiResponse::error('Expense claim not found', 404);
}

// 🛡️ Session mode: owner-or-admin. Bearer mode: scope + site-pin suffices.
//
//    Somebody who may not delete this claim is answered EXACTLY as for a
//    claim that does not exist — the same 404 and the same words (#648). It
//    used to be a 403 "Access denied — only the claimant or an admin may
//    delete this claim", which told any signed-in member that the number was
//    a real claim of this organisation.
if (ApiAuth::source() === 'session') {
    $actorId  = ApiAuth::actorUserId() ?? 0;
    $isOwner  = ExpenseRules::isOwnClaim((int) $old['userID'], $actorId);
    $isAdmin  = App::isAdmin() === true;
    if ($isOwner === false && $isAdmin === false) {
        ApiResponse::error('Expense claim not found', 404);
    }
}

// 🛡️ ONLY THE CLAIMANT WITHDRAWS (owner, 12 October 2026). An administrator
//    reading a claim they may see is told where the right button is; an API
//    key is nobody's claimant, so it is told the same.
if (ApiAuth::source() !== 'session' || ExpenseRules::isOwnClaim((int) $old['userID'], ApiAuth::actorUserId() ?? 0) === false) {
    ApiResponse::error('A claim is never deleted. Only the person who made it can withdraw it; an approver or administrator who wants it gone rejects it.', 409);
}

// 🛡️ Only Pending claims can be withdrawn.
if ($old['status'] !== 'Pending') {
    ApiResponse::error('Only a claim that is still waiting for a decision can be withdrawn', 409);
}

// -----------------------------------------------------------------------------
// 💾 The same statements as the Withdraw button: lock the claim, ask again,
//    change the status and nothing else (#647).
// -----------------------------------------------------------------------------
App::beginTransaction();
try {
    $lockStmt = $db->prepare('SELECT status FROM tblExpenseClaims WHERE claimID = ? AND siteID = ? FOR UPDATE');
    $lockStmt->bind_param('ii', $claimId, $siteId);
    $lockStmt->execute();
    $locked = $lockStmt->get_result()->fetch_assoc();
    $lockStmt->close();

    if ($locked === null || $locked['status'] !== 'Pending') {
        App::rollback();
        ApiResponse::error('Only a claim that is still waiting for a decision can be withdrawn', 409);
    }

    $stmt = $db->prepare("UPDATE tblExpenseClaims SET status = 'Withdrawn', updatedAt = NOW() WHERE claimID = ? AND siteID = ?");
    $stmt->bind_param('ii', $claimId, $siteId);
    $stmt->execute();
    $stmt->close();

    App::commit();
} catch (\Throwable $ex) {
    App::rollback();
    Logger::errorPlatform('MySQL', 'Error', 'API_EXP_DELETE_FAIL', $ex->getMessage(), '');
    ApiResponse::error('Failed to withdraw the expense claim', 500);
}

// After the commit the claim IS withdrawn, so a failure below is recorded and
// never turned into an error answer.
try {
    Logger::audit('tblExpenseClaims', $claimId, 'update', ['status' => 'Pending'], ['status' => 'Withdrawn']);
    Logger::activity('ApiExpenseDelete', 'API: withdrew expense claim #' . $claimId);
} catch (\Throwable $ex) {
    Logger::exception($ex);
}
try {
    ExpenseMailer::notify($claimId, 'withdrawn', ['claimantName' => $_SESSION['user_name'] ?? 'Unknown']);
} catch (\Throwable $ex) {
    Logger::exception($ex);
}

ApiResponse::success(['claimID' => $claimId, 'deleted' => false, 'withdrawn' => true, 'status' => 'Withdrawn'], 200);
