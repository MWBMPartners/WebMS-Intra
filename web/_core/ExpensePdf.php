<?php
// Path: _core/ExpensePdf.php
/**
 * -----------------------------------------------------------------------------
 * Expense PDF Builder 🧾
 * -----------------------------------------------------------------------------
 * Generates HTML for an expense claim and pipes it through Pdf::create().
 * Includes claim header, line items, approver decision history, and payment
 * details (when available). Applies status-based watermarks.
 *
 * Usage:
 *   ExpensePdf::generate($claimID, 'Pending');      // on submission
 *   ExpensePdf::generate($claimID, 'Approved');      // on approval
 *   ExpensePdf::generate($claimID, 'Not Approved');  // on rejection
 *   ExpensePdf::generate($claimID, 'Complete');       // on reimbursement
 * Returns saved file path or false.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.4.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

class ExpensePdf
{
    /**
     * 📄 Generate PDF for a given claim at a particular stage
     */
    public static function generate(int $claimID, string $status): string|false
    {
        global $mysqli, $SETTINGS;

        // 📋 Load claim header
        $stmt = $mysqli->prepare(
            'SELECT EC.*, U.fullName, D.deptName '
            . 'FROM tblExpenseClaims EC '
            . 'JOIN tblUsers U ON U.userID = EC.userID '
            . 'JOIN tblDepts D ON D.deptID = EC.deptID '
            . 'WHERE EC.claimID = ?'
        );
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('i', $claimID);
        $stmt->execute();
        $claim = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($claim === null) {
            return false;
        }

        // 📦 Load line items
        $it = $mysqli->prepare(
            'SELECT itemName, quantity, unitCost, lineTotal, `quotedCurrency`, `quotedLineTotal` '
            . 'FROM tblExpenseClaimItems WHERE claimID = ?'
        );
        if ($it === false) {
            return false;
        }
        $it->bind_param('i', $claimID);
        $it->execute();
        $items = $it->get_result()->fetch_all(MYSQLI_ASSOC);
        $it->close();

        // ✅ Load approval history (if any approvals exist)
        $approvals = [];
        $apStmt = $mysqli->prepare(
            // LEFT JOIN, not JOIN: an approver who has been forgotten has
            // their number emptied on the approval (migration 192), and a
            // plain JOIN then dropped the approval from the printed claim.
            'SELECT A.decision, A.comments, A.approverRole, A.decidedAt, U.fullName AS approverName '
            . 'FROM tblExpenseClaimApprovals A '
            . 'LEFT JOIN tblUsers U ON U.userID = A.userID '
            . 'WHERE A.claimID = ? '
            . 'ORDER BY A.decidedAt ASC'
        );
        if ($apStmt !== false) {
            $apStmt->bind_param('i', $claimID);
            $apStmt->execute();
            $approvals = $apStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $apStmt->close();
        }

        // 💳 Load payment records (if any)
        $payments = [];
        $pyStmt = $mysqli->prepare(
            'SELECT P.payReference, P.addedAt, U.fullName AS paidByName '
            . 'FROM tblExpenseClaimPayments P '
            . 'LEFT JOIN tblUsers U ON U.userID = P.paidByID '
            . 'WHERE P.claimID = ? '
            . 'ORDER BY P.addedAt ASC'
        );
        if ($pyStmt !== false) {
            $pyStmt->bind_param('i', $claimID);
            $pyStmt->execute();
            $payments = $pyStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $pyStmt->close();
        }

        // 📋 Get org name from settings for PDF header
        $orgName = $SETTINGS['site']['name'] ?? 'Organisation';

        // 💷 The claim's OWN currency (#966, D-139): the one it was made in.
        //    An older claim that recorded none prints no currency rather than
        //    borrowing today's.
        $claimCurrency = (string) ($claim['currency'] ?? '');

        // 🖨️ Build HTML
        ob_start(); ?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><style>
body{font-family:Arial,Helvetica,sans-serif;font-size:11px;color:#000;margin:0;padding:20px}
.header{border-bottom:2px solid #333;margin-bottom:1em;padding-bottom:.5em}
.header h2{margin:0 0 4px 0;font-size:18px}
.header .meta{color:#555;font-size:10px}
.table{width:100%;border-collapse:collapse;margin-top:1em}
.table th,.table td{border:1px solid #ccc;padding:4px 6px;text-align:right;font-size:11px}
.table th:first-child,.table td:first-child{text-align:left}
.table th{background:#f5f5f5;font-weight:bold}
.total{font-weight:bold}
.section-title{margin-top:1.5em;margin-bottom:0.3em;font-size:13px;font-weight:bold;border-bottom:1px solid #ddd;padding-bottom:3px}
.approval-row{margin:4px 0;font-size:10px;color:#333}
.badge{display:inline-block;padding:1px 6px;border-radius:3px;font-size:9px;font-weight:bold;color:#fff}
.badge-approved{background:#198754}
.badge-rejected{background:#dc3545}
.badge-pending{background:#6c757d}
.payment-info{font-size:10px;color:#333;margin:4px 0}
.footer{margin-top:2em;border-top:1px solid #ddd;padding-top:0.5em;font-size:9px;color:#888;text-align:center}
</style></head>
<body>

<!-- 📋 Claim Header -->
<div class="header">
    <h2>Expense Claim #<?php echo $claimID; ?></h2>
    <div class="meta">
        <?php echo htmlspecialchars($orgName, ENT_QUOTES, 'UTF-8'); ?> |
        <?php echo htmlspecialchars($claim['fullName'], ENT_QUOTES, 'UTF-8'); ?> &bull;
        <?php echo htmlspecialchars($claim['deptName'], ENT_QUOTES, 'UTF-8'); ?> &bull;
        <?php echo htmlspecialchars($claim['claimDate'], ENT_QUOTES, 'UTF-8'); ?> |
        Status: <?php echo htmlspecialchars($status, ENT_QUOTES, 'UTF-8'); ?>
    </div>
    <?php if (isset($claim['claimTitle']) === true && $claim['claimTitle'] !== ''): ?>
        <div class="meta" style="margin-top:2px"><strong><?php echo htmlspecialchars($claim['claimTitle'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
    <?php endif; ?>
</div>

<!-- 📦 Line Items -->
<table class="table">
    <thead><tr><th>Description</th><th>Qty</th><th>Unit, as quoted</th><th>Line, in the claim's currency</th></tr></thead>
    <tbody>
    <?php foreach ($items as $item): ?>
        <tr>
            <td><?php echo htmlspecialchars($item['itemName'], ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo (int) $item['quantity']; ?></td>
            <?php
            $lineQuoted = (string) ($item['quotedCurrency'] ?? '') !== '' ? (string) $item['quotedCurrency'] : $claimCurrency;
            $lineRate   = $item['quotedLineTotal'] !== null
                ? \Portal\Core\ExpenseRules::rateWords((float) $item['quotedLineTotal'], $lineQuoted, (float) $item['lineTotal'], $claimCurrency)
                : '';
            ?>
            <td><?php echo htmlspecialchars(\Portal\Core\Currency::formatMajor((float) $item['unitCost'], $lineQuoted), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars(\Portal\Core\Currency::formatMajor((float) $item['lineTotal'], $claimCurrency), ENT_QUOTES, 'UTF-8'); ?>
                <?php if ($lineRate !== ''): ?><br><small><?php echo htmlspecialchars(\Portal\Core\Currency::formatMajor((float) $item['quotedLineTotal'], $lineQuoted) . ' quoted; ' . $lineRate, ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot>
        <tr>
            <td colspan="3" class="total">Total</td>
            <td class="total"><?php echo htmlspecialchars(\Portal\Core\Currency::formatMajor((float) $claim['totalAmount'], $claimCurrency), ENT_QUOTES, 'UTF-8'); ?></td>
        </tr>
    </tfoot>
</table>

<?php if (count($approvals) > 0): ?>
<!-- ✅ Approval History -->
<div class="section-title">Approval History</div>
<table class="table">
    <thead><tr><th>Approver</th><th>Role</th><th>Decision</th><th>Comments</th><th>Date</th></tr></thead>
    <tbody>
    <?php foreach ($approvals as $ap): ?>
        <tr>
            <td><?php echo htmlspecialchars((string) ($ap['approverName'] ?? 'Approver\'s details removed'), ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars(self::formatRole($ap['approverRole'] ?? 'approver'), ENT_QUOTES, 'UTF-8'); ?></td>
            <td>
                <span class="badge badge-<?php echo strtolower($ap['decision']) === 'approved' ? 'approved' : 'rejected'; ?>">
                    <?php echo htmlspecialchars($ap['decision'], ENT_QUOTES, 'UTF-8'); ?>
                </span>
            </td>
            <td><?php echo htmlspecialchars($ap['comments'] ?? '', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo \Portal\Core\I18n::formatMoment((string) $ap['decidedAt'], 'd M Y H:i'); ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<?php if (count($payments) > 0): ?>
<!-- 💳 Payment Records -->
<div class="section-title">Payment Records</div>
<table class="table">
    <thead><tr><th>Reference</th><th>Processed By</th><th>Date</th></tr></thead>
    <tbody>
    <?php foreach ($payments as $py): ?>
        <tr>
            <td><?php echo htmlspecialchars($py['payReference'], ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo htmlspecialchars($py['paidByName'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?php echo \Portal\Core\I18n::formatMoment((string) $py['addedAt'], 'd M Y H:i'); ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<!-- 📄 Footer -->
<div class="footer">
    Generated <?php echo date('d M Y H:i'); ?> &bull; <?php echo htmlspecialchars($orgName, ENT_QUOTES, 'UTF-8'); ?> Expense Management System
</div>

</body>
</html>
<?php
        $html = ob_get_clean();

        // 🎨 Choose watermark based on status
        $wm = '';
        switch (strtolower($status)) {
            case 'pending':
                $wm = 'PENDING';
                break;
            case 'not approved':
                $wm = 'NOT APPROVED';
                break;
            case 'complete':
                $wm = 'COMPLETE';
                break;
            case 'approved':
                $wm = 'APPROVED';
                break;
        }

        // 💾 Save PDF to uploads directory — at the ONE path `pathFor()` names,
        //    which the submit handler also asks so it can remove this file
        //    when the claim is not saved (#869).
        $path     = self::pathFor($claimID, $status);
        $filename = basename($path);
        $saved    = Pdf::create($html, $path, $wm);

        if ($saved !== false) {
            // 📋 Update tblExpenseClaims.fileName
            $upd = $mysqli->prepare('UPDATE tblExpenseClaims SET fileName = ? WHERE claimID = ?');
            if ($upd !== false) {
                $upd->bind_param('si', $filename, $claimID);
                $upd->execute();
                $upd->close();
            }

            // 📋 Record file version in tblExpenseClaimFiles with stage
            $fileStmt = $mysqli->prepare(
                'INSERT INTO tblExpenseClaimFiles (claimID, fileLabel, storedFilename, fileSize, fileType, stage) '
                . 'VALUES (?, ?, ?, 0, ?, ?)'
            );
            if ($fileStmt !== false) {
                // Named `$label` and not `$origName` since #714: it never was
                // an original name, and the column is `fileLabel` now.
                $label   = 'Claim_' . $claimID . '_' . ucfirst(strtolower($status)) . '.pdf';
                $pdfType  = 'application/pdf';
                $fileStmt->bind_param('issss', $claimID, $label, $filename, $pdfType, $status);
                $fileStmt->execute();
                $fileStmt->close();
            }

            return $saved;
        }
        return false;
    }

    /**
     * 📍 Where a claim's PDF is kept: the ONE place the path is built.
     *
     * Each stage of a claim writes its OWN file (`claim_<id>_pending.pdf`,
     * `claim_<id>_approved.pdf`, `claim_<id>_not-approved.pdf`,
     * `claim_<id>_complete.pdf`), so the paper an approver decided on is not
     * overwritten by the decision (money sweep P7). Making the same stage
     * again (a changed claim is Pending again) replaces that stage's file.
     * A claim made before this has the one older name, `claim_<id>.pdf`,
     * which an empty `$status` gives. `generate()` writes it here, and
     * `expenses/submit/save.php` asks this too, so that a claim which is NOT
     * saved takes its PDF with it (#869). Before that, a claim rolled back
     * after this file had been written left it on disk — the claimant's name,
     * department and every figure — with no claim row pointing at it, so no
     * erasure could ever find it. Two places building the name would be two
     * places to change, and the one that drifted would be the clean-up, which
     * would then simply stop finding anything.
     *
     * @param int    $claimID The claim's number.
     * @param string $status  One of STAGES, or '' for the name used before stages had their own file.
     *
     * @return string An absolute path under `_uploads/pdfs`.
     */
    public static function pathFor(int $claimID, string $status = ''): string
    {
        $suffix = '';
        foreach (self::STAGES as $stage) {
            if (strcasecmp($status, $stage) === 0) {
                $suffix = '_' . str_replace(' ', '-', strtolower($stage));
            }
        }

        return PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'pdfs'
            . DIRECTORY_SEPARATOR . 'claim_' . $claimID . $suffix . '.pdf';
    }

    /** The stages a claim's PDF is made for. */
    public const STAGES = ['Pending', 'Approved', 'Not Approved', 'Complete'];

    /**
     * 🏷️ Format approver role for display
     */
    private static function formatRole(string $role): string
    {
        // One place words an approver's role, treasurer included.
        return ExpenseRules::approverRoleWords($role);
    }
}
