<?php
// Path: _core/ExpenseMailer.php
/**
 * -----------------------------------------------------------------------------
 * Expense Email Notification Helper 📧
 * -----------------------------------------------------------------------------
 * Sends HTML email notifications at each stage of the expense workflow:
 *   - On submission: notify dept approvers + treasury
 *   - On submission: tell the claimant it arrived (#841, `expenseReceived`)
 *   - On approval: notify claimant + treasury
 *   - On rejection: notify claimant + approvers
 *   - On withdrawal: notify dept approvers
 *   - On reimbursement: notify claimant + approvers
 *
 * Uses Mailer::send() (Microsoft Graph) with graceful fallback if
 * email is not configured (logs warning, does not throw).
 *
 * THE BUTTONS ARE WHOLE LINKS (#500). They used to be written as
 * `href="/expenses/view?id=…"`. A mail program has no site to add in front
 * of an address like that, so the button opened nothing. linkHtml() below
 * now asks PortalAddress for the whole address, for the claim's own
 * organisation, and leaves the button out when there is none to give.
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

use mysqli;

class ExpenseMailer
{
    /**
     * 📧 Send notification for a workflow event.
     *
     * @param int    $claimID  The expense claim ID
     * @param string $event    One of: received, submitted, changed, needs_treasurer, approved, rejected, withdrawn, reimbursed
     * @param array  $extra    Optional extra data (e.g. approver name, comments)
     */
    public static function notify(int $claimID, string $event, array $extra = []): void
    {
        global $mysqli, $SETTINGS;

        // 🔍 Check if email notifications are enabled
        if (($SETTINGS['expenses']['emailNotifications'] ?? 'false') !== 'true') {
            return;
        }

        // 🔍 Check if Mailer is configured (avoid throwing if not)
        $fromAddr = $SETTINGS['mail']['defaultFromAddress'] ?? '';
        if ($fromAddr === '') {
            Logger::errorPlatform('ExpenseMailer', 'Warning', 'NO_FROM', 'Mail from address not configured', '');
            return;
        }

        // 📋 Fetch claim details
        $siteId = Site::id();
        $stmt = $mysqli->prepare(
            'SELECT EC.*, U.fullName AS claimantName, U.emailAddress AS claimantEmail, U.notifyPrefs AS claimantPrefs, D.deptName '
            . 'FROM tblExpenseClaims EC '
            . 'JOIN tblUsers U ON U.userID = EC.userID '
            . 'JOIN tblDepts D ON D.deptID = EC.deptID '
            . 'WHERE EC.claimID = ? AND EC.siteID = ? LIMIT 1'
        );
        if ($stmt === false) {
            return;
        }
        $stmt->bind_param('ii', $claimID, $siteId);
        $stmt->execute();
        $claim = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($claim === null) {
            return;
        }

        // 📋 Build recipient lists and content based on event
        $recipients = [];
        $subject    = '';
        $body       = '';
        $pdfPath    = null;

        // 📧 Get the PDF path if it exists
        if ($claim['fileName'] !== null && $claim['fileName'] !== '') {
            $pdfPath = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR
                     . 'pdfs' . DIRECTORY_SEPARATOR . $claim['fileName'];
            if (is_file($pdfPath) === false) {
                $pdfPath = null;
            }
        }

        $siteName   = $SETTINGS['site']['name'] ?? 'Portal';
        $claimTitle = htmlspecialchars($claim['claimTitle'], ENT_QUOTES, 'UTF-8');
        $claimant   = htmlspecialchars($claim['claimantName'], ENT_QUOTES, 'UTF-8');
        $dept       = htmlspecialchars($claim['deptName'], ENT_QUOTES, 'UTF-8');
        // 💷 The claim's OWN currency (#966, D-139), never a pound sign by
        //    default and never today's setting: a claim keeps the currency it
        //    was made in, even after the organisation changes its own.
        $total      = htmlspecialchars(\Portal\Core\Currency::formatMajor((float) $claim['totalAmount'], (string) ($claim['currency'] ?? '')), ENT_QUOTES, 'UTF-8');
        $claimDate  = date('j M Y', strtotime($claim['claimDate']));

        switch ($event) {
            case 'received':
                // 📧 To the claimant only (#841), who can switch it off on the
                //    Notifications page. No answer stored means yes. No PDF:
                //    the claimant has the claim page, which the link opens.
                if (WebPush::notifyPrefAllows($claim['claimantPrefs'] === null ? null : (string) $claim['claimantPrefs'], 'expenseReceived') === false) {
                    return;
                }
                $recipients = [$claim['claimantEmail']];
                $subject    = '[' . $siteName . '] Expense Claim #' . $claimID . ' received';
                $pdfPath    = null;
                $body       = self::buildHtml(
                    'Expense Claim Received',
                    '<p>Your expense claim has arrived and is waiting for a decision.</p>'
                    . self::claimSummaryHtml($claimID, $claimTitle, $claimant, $dept, $total, $claimDate)
                    . self::linkHtml('expenses/view?id=' . $claimID, 'View Claim', $siteId)
                    . '<p>You can stop these messages on your Notifications page.</p>'
                );
                break;

            case 'submitted':
                // 📧 Notify dept approvers + treasury.
                //    #545: this is the one message that ASKS FOR A DECISION
                //    ("requires your review"), so the claimant is left out
                //    of it even when they are an approver of the claim's own
                //    department: they may not decide their own claim. The
                //    'withdrawn' and 'reimbursed' messages below only report
                //    what happened, so they still go to every approver.
                $recipients = self::getApproverEmails((int) $claim['deptID'], $siteId, (int) $claim['userID']);
                // A department with nobody to approve: the organisation's
                // administrators are asked instead, or nobody would hear.
                if ($recipients === []) {
                    foreach (ImportNotifier::recipients($mysqli, $siteId) as $admin) {
                        if ($admin['userID'] !== (int) $claim['userID']) {
                            $recipients[] = $admin['email'];
                        }
                    }
                }
                // The treasurers hear of every new claim, as this file's header
                // has always said. Never the claimant.
                $recipients = array_merge($recipients, array_diff(self::getTreasuryEmails($siteId), [(string) $claim['claimantEmail']]));
                $subject    = '[' . $siteName . '] New Expense Claim #' . $claimID . ' — ' . $claim['claimTitle'];
                $body       = self::buildHtml(
                    'New Expense Claim Submitted',
                    '<p>A new expense claim has been submitted and requires your review.</p>'
                    . self::claimSummaryHtml($claimID, $claimTitle, $claimant, $dept, $total, $claimDate)
                    . self::linkHtml('expenses/approve', 'Review Claims', $siteId)
                );
                break;

            case 'changed':
                // 📧 The claimant changed a claim the approvers were already
                //    sent: they get it again, with the new PDF.
                $recipients = self::getApproverEmails((int) $claim['deptID'], $siteId, (int) $claim['userID']);
                $subject    = '[' . $siteName . '] Expense Claim #' . $claimID . ' was changed';
                $body       = self::buildHtml(
                    'Expense Claim Changed',
                    '<p>This expense claim has been changed by the person who made it, before anybody decided on it. The figures below, and the attached form, replace the ones you were sent before.</p>'
                    . self::claimSummaryHtml($claimID, $claimTitle, $claimant, $dept, $total, $claimDate)
                    . self::linkHtml('expenses/approve', 'Review Claims', $siteId)
                );
                break;

            case 'needs_treasurer':
                // 📧 The department has approved a claim that is above the
                //    organisation's threshold, so it now waits for a
                //    treasurer. Never the claimant: nobody decides their own.
                $recipients = array_diff(self::getTreasuryEmails($siteId), [(string) $claim['claimantEmail']]);
                $subject    = '[' . $siteName . '] Expense Claim #' . $claimID . ' needs a treasurer\'s approval';
                $body       = self::buildHtml(
                    'An expense claim needs a treasurer\'s approval',
                    '<p>This expense claim has been approved for its department and is above the amount your organisation has set, so it is waiting for a treasurer to approve it as well.</p>'
                    . self::claimSummaryHtml($claimID, $claimTitle, $claimant, $dept, $total, $claimDate)
                    . self::linkHtml('expenses/approve', 'Review Claims', $siteId)
                );
                break;

            case 'approved':
                // 📧 Notify claimant + treasury
                $recipients   = [$claim['claimantEmail']];
                // 🏷️ #516: treasury email now goes to THIS claim's own
                //    organisation's treasurers only — $siteId is the claim's
                //    own siteID, already fetched above and used to look the
                //    claim up in the first place.
                $recipients   = array_merge($recipients, self::getTreasuryEmails($siteId));
                $approverName = htmlspecialchars($extra['approverName'] ?? 'An approver', ENT_QUOTES, 'UTF-8');
                $subject      = '[' . $siteName . '] Expense Claim #' . $claimID . ' Approved';
                $body         = self::buildHtml(
                    'Expense Claim Approved',
                    '<p>Your expense claim has been <strong style="color:#198754">approved</strong> by ' . $approverName . '.</p>'
                    . self::claimSummaryHtml($claimID, $claimTitle, $claimant, $dept, $total, $claimDate)
                    . (($extra['comments'] ?? '') !== '' ? '<p><strong>Comments:</strong> ' . htmlspecialchars($extra['comments'], ENT_QUOTES, 'UTF-8') . '</p>' : '')
                    . self::linkHtml('expenses/view?id=' . $claimID, 'View Claim', $siteId)
                );
                break;

            case 'rejected':
                // 📧 Notify claimant + the department's approvers
                $recipients   = array_merge([$claim['claimantEmail']], self::getApproverEmails((int) $claim['deptID'], $siteId));
                $approverName = htmlspecialchars($extra['approverName'] ?? 'An approver', ENT_QUOTES, 'UTF-8');
                $subject      = '[' . $siteName . '] Expense Claim #' . $claimID . ' Not Approved';
                $body         = self::buildHtml(
                    'Expense Claim Not Approved',
                    '<p>Your expense claim has been <strong style="color:#dc3545">declined</strong> by ' . $approverName . '.</p>'
                    . self::claimSummaryHtml($claimID, $claimTitle, $claimant, $dept, $total, $claimDate)
                    . (($extra['comments'] ?? '') !== '' ? '<p><strong>Reason:</strong> ' . htmlspecialchars($extra['comments'], ENT_QUOTES, 'UTF-8') . '</p>' : '')
                    . self::linkHtml('expenses/view?id=' . $claimID, 'View Claim', $siteId)
                );
                break;

            case 'withdrawn':
                // 📧 Notify dept approvers that claim was withdrawn
                $recipients   = self::getApproverEmails((int) $claim['deptID'], $siteId);
                $claimantNote = htmlspecialchars($extra['claimantName'] ?? $claim['claimantName'], ENT_QUOTES, 'UTF-8');
                $subject      = '[' . $siteName . '] Expense Claim #' . $claimID . ' Withdrawn';
                $body         = self::buildHtml(
                    'Expense Claim Withdrawn',
                    '<p>Expense claim #' . $claimID . ' has been <strong style="color:#6c757d">withdrawn</strong> by ' . $claimantNote . '.</p>'
                    . self::claimSummaryHtml($claimID, $claimTitle, $claimant, $dept, $total, $claimDate)
                    . '<p>No further action is required for this claim.</p>'
                );
                break;

            case 'reimbursed':
                // 📧 Notify claimant + approvers
                $recipients = [$claim['claimantEmail']];
                $recipients = array_merge($recipients, self::getApproverEmails((int) $claim['deptID'], $siteId));
                $subject    = '[' . $siteName . '] Expense Claim #' . $claimID . ' Reimbursed';
                $followUp   = (int) ($SETTINGS['expenses']['followUpDays'] ?? 7);
                $body       = self::buildHtml(
                    'Expense Claim Reimbursed',
                    '<p>Expense claim #' . $claimID . ' has been reimbursed.</p>'
                    . self::claimSummaryHtml($claimID, $claimTitle, $claimant, $dept, $total, $claimDate)
                    . '<p>If you have not received payment within <strong>' . $followUp . ' working days</strong>, '
                    . 'please contact the treasury team.</p>'
                    . self::linkHtml('expenses/view?id=' . $claimID, 'View Claim', $siteId)
                );
                break;

            default:
                return;
        }

        // 📧 Send it (with PDF attachment if available), one message per person
        $attachments = [];
        if ($pdfPath !== null) {
            $attachments[] = $pdfPath;
        }

        $given = self::sendToEach($recipients, $subject, $body, $attachments, $siteId, $event, $claimID);
        if ($given > 0) {
            Logger::activity('ExpenseEmail', 'Sent ' . $event . ' email for claim #' . $claimID . ' to ' . $given . ' recipients');
        }
    }

    /**
     * 📮 Give ONE message to EACH address, separately (#1222).
     *
     * These used to go as a single message with every address on the To:
     * line, so the claimant saw their approvers' addresses and each approver
     * and treasurer saw everybody else's. One person's failure is logged and
     * the rest are still tried: one bad mailbox must not stop the others
     * hearing about a claim.
     *
     * @param array<int, mixed> $recipients  Addresses, in any order, maybe repeated.
     * @param list<string>      $attachments Files to attach to every copy.
     *
     * @return int How many messages the mailer took (sent, or kept in the mail queue).
     */
    private static function sendToEach(array $recipients, string $subject, string $body, array $attachments, int $siteId, string $event, int $claimID): int
    {
        // Capitals do not make a second mailbox, so "A@x" and "a@x" get one copy.
        $unique = [];
        foreach ($recipients as $email) {
            $email = trim((string) $email);
            $key   = strtolower($email);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false && isset($unique[$key]) === false) {
                $unique[$key] = $email;
            }
        }

        $given = 0;
        foreach ($unique as $email) {
            try {
                if (Mailer::send($email, $subject, $body, $attachments, ['siteId' => $siteId]) === true) {
                    $given++;
                }
            } catch (\Throwable $e) {
                // 🔇 Don't let email failure break the workflow
                Logger::errorPlatform('ExpenseMailer', 'Error', 'SEND_FAIL', 'Failed to send ' . $event . ' email for claim #' . $claimID, $e->getMessage());
            }
        }

        return $given;
    }

    /**
     * ⏰ Remind the people who can decide a claim that nobody has decided on
     * yet (#1222). Called by `cron/user-reminders`, which has already decided
     * that a reminder is due and has already recorded that it is being given.
     *
     * The same people the "new claim" message asked: the department's
     * approvers except the claimant, or, when there are none, the
     * organisation's administrators except the claimant. No PDF: the
     * approvers were sent it when the claim arrived.
     *
     * @param int $claimID The claim.
     * @param int $siteId  The claim's organisation. A job has no organisation of its own.
     *
     * @return int How many messages the mailer took.
     */
    public static function remindApprovers(mysqli $db, int $claimID, int $siteId): int
    {
        $stmt = $db->prepare(
            'SELECT `EC`.`userID`, `EC`.`deptID`, `EC`.`claimTitle`, `EC`.`claimDate`, `EC`.`totalAmount`, `EC`.`currency`, '
            . '`U`.`fullName` AS `claimantName`, `D`.`deptName` '
            . 'FROM `tblExpenseClaims` `EC` '
            . 'JOIN `tblUsers` `U` ON `U`.`userID` = `EC`.`userID` '
            . 'JOIN `tblDepts` `D` ON `D`.`deptID` = `EC`.`deptID` '
            . "WHERE `EC`.`claimID` = ? AND `EC`.`siteID` = ? AND `EC`.`status` = 'Pending' LIMIT 1"
        );
        $stmt->bind_param('ii', $claimID, $siteId);
        $stmt->execute();
        $claim = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($claim === null) {
            return 0;
        }

        $recipients = self::getApproverEmails((int) $claim['deptID'], $siteId, (int) $claim['userID'], $db);
        if ($recipients === []) {
            foreach (ImportNotifier::recipients($db, $siteId) as $admin) {
                if ($admin['userID'] !== (int) $claim['userID']) {
                    $recipients[] = $admin['email'];
                }
            }
        }

        $title   = (string) ($claim['claimTitle'] ?? '');
        $esc     = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $total   = $esc(Currency::formatMajor((float) $claim['totalAmount'], (string) ($claim['currency'] ?? '')));
        $date    = $claim['claimDate'] !== null ? date('j M Y', strtotime((string) $claim['claimDate'])) : '';
        $body    = self::buildHtml(
            'An expense claim is still waiting',
            '<p>Nobody has approved or rejected this expense claim yet. If it is for you to decide, please look at it.</p>'
            . self::claimSummaryHtml($claimID, $esc($title), $esc((string) $claim['claimantName']), $esc((string) $claim['deptName']), $total, $date)
            . self::linkHtml('expenses/approve', 'Review Claims', $siteId)
        );

        return self::sendToEach($recipients, 'Reminder: Expense Claim #' . $claimID . ' is waiting for a decision', $body, [], $siteId, 'reminder', $claimID);
    }

    /**
     * 🔗 One button of an expense e-mail, as a whole link for ONE
     * organisation, or '' when the portal has no address to give. See the
     * file header for why a bare "/expenses/…" is never written here.
     *
     * @param string $route  The page, as PortalAddress::absolute() takes it.
     * @param string $label  The button's words. Fixed text from this file, never anything typed by a person.
     */
    private static function linkHtml(string $route, string $label, int $siteId): string
    {
        $url = PortalAddress::absolute($route, $siteId);

        return $url === ''
            ? ''
            : '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" style="' . self::btnStyle() . '">' . $label . '</a></p>';
    }

    /**
     * 📋 Get email addresses of dept approvers FOR ONE ORGANISATION (#517).
     *
     * Was a department-only join with no organisation and no membership
     * test — a membership row left behind in an organisation the person had
     * left still e-mailed them about new claims. Now scoped to the claim's
     * organisation, with an active-membership join, mirroring
     * `getTreasuryEmails()` below line for line.
     *
     * Also now includes members flagged ONLY as required approver
     * (`isMandatoryApprover`). The approval list (`expenses/approve/index.php`)
     * and the decision handler (`approve/save.php`) have always counted such
     * a person as an approver — the claim cannot be fully approved without
     * them — but this list did not, so they saw the claim in their queue and
     * were never told about it. Proven while planning #517: the old flags
     * listed two addresses, the new list adds the required-approver-only one.
     *
     * Like the approval queries, deliberately no test that the department is
     * switched on: a retired department's pending claims are still finished
     * (and so announced) by its own approvers (owner's answer Q3).
     *
     * #545: `$exceptUserId` leaves one account out — the claimant, when the
     * message asks for a decision, because nobody decides their own claim.
     * The default 0 matches no account, so the two callers that only report
     * what happened get the same list as before.
     *
     * @param int $deptID       The claim's department.
     * @param int $siteId       The organisation the claim belongs to.
     * @param int $exceptUserId An account to leave out, or 0 for nobody.
     */
    private static function getApproverEmails(int $deptID, int $siteId, int $exceptUserId = 0, ?mysqli $db = null): array
    {
        $mysqli = $db ?? App::db();
        $emails = [];
        $stmt = $mysqli->prepare(
            'SELECT DISTINCT U.emailAddress FROM tblUserDepts UD '
            . 'JOIN tblUsers U ON U.userID = UD.userID '
            . 'JOIN tblUserSites US ON US.userID = U.userID AND US.siteID = UD.siteID AND US.isActive = 1 '
            . 'WHERE UD.deptID = ? AND UD.siteID = ? AND UD.userID <> ? '
            . 'AND (UD.isApprover = 1 OR UD.isDeptLead = 1 OR UD.isMandatoryApprover = 1) AND U.isActive = 1'
        );
        if ($stmt !== false) {
            $stmt->bind_param('iii', $deptID, $siteId, $exceptUserId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($r = $result->fetch_assoc()) {
                if ($r['emailAddress'] !== null && $r['emailAddress'] !== '') {
                    $emails[] = $r['emailAddress'];
                }
            }
            $stmt->close();
        }
        return $emails;
    }

    /**
     * 💳 Get email addresses of treasury users FOR ONE ORGANISATION (#516).
     *
     * Who that is comes from the `expenses.treasury` capability AS THIS
     * ORGANISATION HAS POINTED IT (#1222, D-017): the same roles the treasury
     * page opens for and the same roles whose approval counts as the
     * treasurer's (`ExpenseRules::holdsTreasurerRole()`). This used to match
     * the role key 'treasurer', so an organisation that gave the treasury to
     * another role had that role do the work and the old one get the e-mails,
     * claimants' names and amounts included.
     *
     * `Capabilities::holders()` asks for an active account with an active
     * membership of that organisation, and leaves out a global
     * administrator's automatic access, which is what is wanted here.
     *
     * @param int $siteId The organisation the claim belongs to.
     *
     * @return list<string>
     */
    private static function getTreasuryEmails(int $siteId): array
    {
        $emails = [];
        foreach (Capabilities::holders(App::db(), $siteId, Capabilities::EXPENSES_TREASURY) as $person) {
            if ($person['emailAddress'] !== '') {
                $emails[] = $person['emailAddress'];
            }
        }

        return $emails;
    }

    /**
     * 📊 Build claim summary HTML block
     */
    private static function claimSummaryHtml(
        int $claimID,
        string $title,
        string $claimant,
        string $dept,
        string $total,
        string $date
    ): string {
        return '<table style="border-collapse:collapse;margin:1em 0;width:100%;max-width:500px;">'
            . '<tr><td style="padding:6px 12px;border:1px solid #dee2e6;font-weight:bold;">Claim #</td>'
            . '<td style="padding:6px 12px;border:1px solid #dee2e6;">' . $claimID . '</td></tr>'
            . '<tr><td style="padding:6px 12px;border:1px solid #dee2e6;font-weight:bold;">Title</td>'
            . '<td style="padding:6px 12px;border:1px solid #dee2e6;">' . $title . '</td></tr>'
            . '<tr><td style="padding:6px 12px;border:1px solid #dee2e6;font-weight:bold;">Claimant</td>'
            . '<td style="padding:6px 12px;border:1px solid #dee2e6;">' . $claimant . '</td></tr>'
            . '<tr><td style="padding:6px 12px;border:1px solid #dee2e6;font-weight:bold;">Department</td>'
            . '<td style="padding:6px 12px;border:1px solid #dee2e6;">' . $dept . '</td></tr>'
            . '<tr><td style="padding:6px 12px;border:1px solid #dee2e6;font-weight:bold;">Total</td>'
            . '<td style="padding:6px 12px;border:1px solid #dee2e6;">' . $total . '</td></tr>'
            . '<tr><td style="padding:6px 12px;border:1px solid #dee2e6;font-weight:bold;">Date</td>'
            . '<td style="padding:6px 12px;border:1px solid #dee2e6;">' . $date . '</td></tr>'
            . '</table>';
    }

    /**
     * 🎨 Build full HTML email wrapper
     */
    private static function buildHtml(string $heading, string $content): string
    {
        global $SETTINGS;
        $siteName = htmlspecialchars($SETTINGS['site']['name'] ?? 'Portal', ENT_QUOTES, 'UTF-8');

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '</head><body style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica Neue,Arial,sans-serif;'
            . 'font-size:14px;color:#212529;background:#f8f9fa;margin:0;padding:20px;">'
            . '<div style="max-width:600px;margin:0 auto;background:#fff;border-radius:8px;overflow:hidden;'
            . 'box-shadow:0 1px 3px rgba(0,0,0,.1);">'
            . '<div style="background:#0d6efd;color:#fff;padding:16px 24px;">'
            . '<h2 style="margin:0;font-size:18px;">' . $heading . '</h2>'
            . '</div>'
            . '<div style="padding:24px;">' . $content . '</div>'
            . '<div style="padding:16px 24px;background:#f8f9fa;border-top:1px solid #dee2e6;'
            . 'font-size:12px;color:#6c757d;text-align:center;">'
            . 'Sent by ' . $siteName . ' &mdash; Please do not reply to this email.'
            . '</div>'
            . '</div></body></html>';
    }

    /**
     * 🎨 Inline button style for email CTAs
     */
    private static function btnStyle(): string
    {
        return 'display:inline-block;padding:10px 20px;background:#0d6efd;color:#fff;'
            . 'text-decoration:none;border-radius:6px;font-weight:600;';
    }
}
