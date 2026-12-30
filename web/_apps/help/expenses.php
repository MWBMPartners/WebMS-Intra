<?php
// Path: apps/help/expenses.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Expenses Guide
 * -----------------------------------------------------------------------------
 * Step-by-step guide for submitting expense claims, understanding statuses,
 * uploading receipts, and tracking reimbursements.
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @license   All Rights Reserved
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$pageTitle   = 'Help - Expenses';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Expenses' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- Expenses Guide -->
<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-receipt me-2"></i>Expenses Guide</h1>
        <p class="text-secondary mb-0">Learn how to submit, track, and manage your expense claims.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<!-- Table of contents -->
<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#submitting" class="badge text-bg-secondary text-decoration-none">Submitting a Claim</a>
            <a href="#after-submission" class="badge text-bg-secondary text-decoration-none">After Submission</a>
            <a href="#statuses" class="badge text-bg-secondary text-decoration-none">Status Meanings</a>
            <a href="#receipts" class="badge text-bg-secondary text-decoration-none">Uploading Receipts</a>
            <a href="#viewing" class="badge text-bg-secondary text-decoration-none">Viewing Your Claims</a>
            <a href="#changing" class="badge text-bg-secondary text-decoration-none">Changing a Claim</a>
            <a href="#withdrawing" class="badge text-bg-secondary text-decoration-none">Withdrawing a Claim</a>
        </div>
    </div>
</div>

<!-- Section 1: Submitting an Expense Claim -->
<div class="portal-card p-4 mb-4" id="submitting">
    <h2 class="h4 mb-3"><i class="fa-solid fa-file-invoice me-2 text-success"></i>Submitting an Expense Claim</h2>

    <p>Follow these steps to submit a new expense claim through the portal.</p>

    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-success rounded-pill mt-1">1</span>
            <div>
                <strong>Navigate to the Expenses app</strong>
                <p class="mb-0 small text-secondary">Open the <strong>Apps</strong> menu in the navigation bar and choose <strong>Expense Claims</strong>, or click the Expense Claims card on the dashboard.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-success rounded-pill mt-1">2</span>
            <div>
                <strong>Enter the Claim Title</strong>
                <p class="mb-0 small text-secondary">Give your claim a short, descriptive title (e.g., "Travel to London - January 2026").</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-success rounded-pill mt-1">3</span>
            <div>
                <strong>Select a Department</strong>
                <p class="mb-0 small text-secondary">Choose the department this expense should be charged to from the dropdown list. Departments are set up by an administrator at Admin &rarr; Departments; if the list is empty, ask them.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-success rounded-pill mt-1">4</span>
            <div>
                <strong>Add line items</strong>
                <p class="mb-0 small text-secondary">
                    Each expense claim has one or more line items. For each item, enter:
                </p>
                <ul class="small text-secondary mt-1 mb-0">
                    <li><strong>Description</strong> -- what the expense was for</li>
                    <li><strong>Quantity</strong> -- how many units (default is 1)</li>
                    <li><strong>Unit cost, as quoted</strong> -- the cost of one, as the receipt or invoice shows it</li>
                    <li><strong>Quoted in</strong> -- the currency the receipt is in. It starts as your organisation's own currency</li>
                </ul>
                <p class="mt-1 mb-0 small text-secondary">The line total and grand total are calculated automatically. Click <strong>+ Add item</strong> to add more rows, or click the <span class="text-danger">&times;</span> button to remove a row.</p>
                <?php // #966, D-139: a claim is in the organisation's currency; a line bought abroad keeps both figures. The portal fetches no exchange rate from anywhere: the claimant types the converted figure from their own evidence. ?>
                <p class="mt-2 mb-0 small text-secondary" id="other-currency">
                    <strong>Something bought in another currency.</strong> Choose that currency under <strong>Quoted in</strong>
                    and a second box appears: type what it really cost you in your organisation's currency, as your card or
                    bank statement shows it. That figure is what is approved and paid back. The portal keeps both figures,
                    shows the rate worked out from them (for example "1 USD = 0.7900 GBP"), and does not look up an
                    exchange rate anywhere, so attach the statement as evidence. When the receipt is already in your
                    organisation's currency, there is only the one figure to type.
                </p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-success rounded-pill mt-1">5</span>
            <div>
                <strong>Upload supporting files</strong>
                <p class="mb-0 small text-secondary">Attach receipts, invoices, or other evidence. See the <a href="#receipts">Uploading Receipts</a> section below for details.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-success rounded-pill mt-1">6</span>
            <div>
                <strong>Complete the CAPTCHA (if shown)</strong>
                <p class="mb-0 small text-secondary">Some portals require a CAPTCHA verification step. Complete it if prompted.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-success rounded-pill mt-1">7</span>
            <div>
                <strong>Click "Submit Claim"</strong>
                <p class="mb-0 small text-secondary">Review your entries, then click the blue <strong>Submit Claim</strong> button. Your claim will be sent for approval.</p>
            </div>
        </div>
    </div>

    <div class="alert alert-warning d-flex gap-2" role="alert">
        <i class="fa-solid fa-triangle-exclamation mt-1"></i>
        <div>
            <strong>Important:</strong> Double-check the amounts, the descriptions and your receipts before you submit. You can <a href="#changing">change a claim</a> only until somebody approves or rejects it, a receipt can be added until then, and one cannot be removed.
        </div>
    </div>
</div>

<!-- Section 2: What Happens After Submission -->
<div class="portal-card p-4 mb-4" id="after-submission">
    <h2 class="h4 mb-3"><i class="fa-solid fa-route me-2 text-primary"></i>What Happens After Submission</h2>

    <p>After you submit an expense claim, it follows an approval workflow:</p>

    <div class="row g-3 mb-3">
        <div class="col-12 col-md-3">
            <div class="card text-center h-100 border-warning">
                <div class="card-body">
                    <i class="fa-solid fa-clock fa-2x text-warning mb-2"></i>
                    <h6>1. Pending</h6>
                    <p class="small text-secondary mb-0">Your claim is waiting for a designated approver to review it.</p>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-3">
            <div class="card text-center h-100 border-success">
                <div class="card-body">
                    <i class="fa-solid fa-check-circle fa-2x text-success mb-2"></i>
                    <h6>2. Approved</h6>
                    <p class="small text-secondary mb-0">The approver has accepted your claim. It now moves to treasury for payment.</p>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-3">
            <div class="card text-center h-100 border-info">
                <div class="card-body">
                    <i class="fa-solid fa-money-bill-wave fa-2x text-info mb-2"></i>
                    <h6>3. Reimbursed</h6>
                    <p class="small text-secondary mb-0">Treasury has processed the payment. Check the payment reference for your records.</p>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-3">
            <div class="card text-center h-100 border-danger">
                <div class="card-body">
                    <i class="fa-solid fa-times-circle fa-2x text-danger mb-2"></i>
                    <h6>Rejected</h6>
                    <p class="small text-secondary mb-0">The approver has declined your claim. Check any comments for the reason.</p>
                </div>
            </div>
        </div>
    </div>

    <div class="alert alert-info d-flex gap-2" role="alert">
        <i class="fa-solid fa-circle-info mt-1"></i>
        <div>
            <!-- #954: until 13 November 2026 nothing in the portal could open this PDF, so "can be used" could not be followed. -->
            <strong>Tip:</strong> The portal makes a PDF summary of your claim when you submit it, and makes it again when you change the claim and each time it moves on (approved, not approved, paid). Withdrawing a claim does not remake it. Open it from the claim's own page, under Generated PDF, to keep for your records. The link always gives you the newest version.
        </div>
    </div>

    <p class="alert alert-light border">
        <strong>A large claim needs a treasurer too.</strong> Where your organisation has set an amount above which a claim
        needs the treasury's approval (Admin, Settings), such a claim is approved only when its department has approved it
        <em>and</em> a treasurer has: somebody holding the Treasurer role, or whichever role your organisation has given
        the treasury to instead (Admin, Roles). A claim in a different currency from the organisation's counts
        as a large one, because the two amounts cannot be compared.
    </p>

    <?php // #1222: who is e-mailed, from ExpenseMailer and cron/user-reminders. Change the three together. ?>
    <p id="expense-emails">
        <strong>E-mails about a claim.</strong> They are sent only where your organisation has switched expense e-mails
        on, and each person gets their own copy, so nobody sees anybody else's address. You get an e-mail when your claim
        arrives. You can switch it off under Notifications. A new claim goes to the
        department's approvers (to the administrators if it has none) and to the treasurers. The claimant is told when
        it is approved, not approved or paid. If nobody has approved or rejected a claim after a while (48 hours unless
        your organisation has set another time), the people who can decide it are reminded, and reminded again after
        the same time again. That reminder also needs the portal's scheduled reminders job to be running.
    </p>

    <?php // #545: said here, in the claimant's own guide, because the person it surprises is an approver or treasurer making a claim of their own. ?>
    <p class="mb-0">
        <strong>Nobody decides or pays their own claim.</strong> If you are an approver, a treasurer or an administrator,
        a claim you make yourself does not appear in your own approvals or treasury list, and the portal refuses if you
        try to approve, reject or pay it. It must be decided by the other leads and required approvers of its
        department or, when there are none, by another approver or an administrator. Another treasurer or an
        administrator must pay it. If you are the only approver of your department, ask an administrator.
    </p>
</div>

<!-- Section 3: Status Meanings -->
<div class="portal-card p-4 mb-4" id="statuses">
    <h2 class="h4 mb-3"><i class="fa-solid fa-tags me-2 text-primary"></i>Status Meanings</h2>

    <p>Each expense claim displays a status badge. Here is what each status means:</p>

    <div class="list-group list-group-flush">
        <div class="list-group-item d-flex align-items-center gap-3">
            <span class="portal-badge portal-badge-pending"><i class="fa-solid fa-clock"></i> Pending</span>
            <span>The claim has been submitted and is awaiting review by an approver. No action is required from you at this stage.</span>
        </div>
        <div class="list-group-item d-flex align-items-center gap-3">
            <span class="portal-badge portal-badge-approved"><i class="fa-solid fa-check"></i> Approved</span>
            <span>The approver has accepted the claim. It is now queued for payment by the treasury team.</span>
        </div>
        <div class="list-group-item d-flex align-items-center gap-3">
            <span class="portal-badge portal-badge-rejected"><i class="fa-solid fa-xmark"></i> Rejected</span>
            <span>The approver has declined the claim. Review any comments they left for an explanation. You may need to submit a corrected claim.</span>
        </div>
        <div class="list-group-item d-flex align-items-center gap-3">
            <span class="portal-badge portal-badge-paid"><i class="fa-solid fa-money-bill-wave"></i> Reimbursed</span>
            <span>The treasury team has processed the payment. A payment reference number is attached for your records.</span>
        </div>
        <?php
        // #587: this entry was missing, because withdrawing a claim had never
        // worked. The grey is Bootstrap's own "secondary" pair, the colour of
        // the badge on a withdrawn claim's page: the stylesheet has no
        // portal-badge colour for this status, and one entry did not seem
        // worth a new one.
        ?>
        <div class="list-group-item d-flex align-items-center gap-3">
            <span class="portal-badge bg-secondary-subtle text-secondary-emphasis"><i class="fa-solid fa-rotate-left"></i> Withdrawn</span>
            <span>You took the claim back before a final decision was made. It will not be approved or paid. This cannot be undone: if you still need the money, submit a new claim. The claim, its receipts and any approvals already given are kept on record.</span>
        </div>
    </div>
</div>

<!-- Section 4: Uploading Receipts -->
<div class="portal-card p-4 mb-4" id="receipts">
    <h2 class="h4 mb-3"><i class="fa-solid fa-cloud-arrow-up me-2 text-primary"></i>Uploading Receipts</h2>

    <p>Supporting documents (receipts, invoices, etc.) can be attached to your expense claim when you submit it, or added afterwards from the claim's own page while nobody has approved or declined it.</p>

    <h5 class="mt-3 mb-3">How to upload files</h5>

    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div>
                <strong>Click the upload area</strong>
                <p class="mb-0 small text-secondary">In the "Supporting Files" section of the claim form, click the dashed area (or move to it with the keyboard and press Enter) to choose your files. Dropping a file onto the area does not add it.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div>
                <strong>Select your files</strong>
                <p class="mb-0 small text-secondary">You can select multiple files at once. A receipt may be a photo or picture (JPG, PNG, GIF, or HEIC, which is what an iPhone camera saves), a PDF, or a Word, Excel or CSV file, and each file may be up to 10 MB. Your server may set a lower limit for one file, and a limit on how many files one claim can carry (often 20); if either stops a file, the message after you submit says so. It also limits how large everything sent together may be: if all your receipts together are over that, nothing reaches the portal, the claim is not saved, and the message says so and gives the limit.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div>
                <strong>Files upload on submission</strong>
                <p class="mb-0 small text-secondary">Your files will be uploaded together with the claim when you click "Submit Claim".</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div>
                <strong>Read the message after you submit</strong>
                <p class="mb-0 small text-secondary">If a file could not be attached &mdash; because it is too large, is not one of the kinds above, is empty, or the portal could not store it &mdash; your claim is still saved, and the message at the top of the page names each file that was not attached, why, and what to change. Files beyond the server's limit on how many one claim can carry never reach the portal, so the message says so without being able to name them. <strong>Forgot a receipt? Open the claim and add it, as long as nobody has approved or declined it yet.</strong> So to include a file that was not attached, make the change the message describes, then add it on the claim's own page. If the whole claim is refused &mdash; for example a missing title or a total of zero, or a fault on the server that stopped it being saved &mdash; the form comes back with what you typed filled in again, but not your receipts: choose those again before you submit. Three times it comes back empty on purpose: when everything you sent was too large to arrive, when the page's security check failed (usually because the page was open too long), and when the portal could not tell whether your claim was saved &mdash; then look under Your claims before submitting it again, so the same money is not claimed twice.</p>
            </div>
        </div>
    </div>

    <div class="alert alert-warning d-flex gap-2" role="alert">
        <i class="fa-solid fa-triangle-exclamation mt-1"></i>
        <div>
            <strong>Best practice:</strong> Ensure receipts are legible and clearly show the amount, date, and vendor. Blurry or cropped images may cause your claim to be rejected.
        </div>
    </div>
</div>

<!-- Section 5: Viewing Your Claims -->
<div class="portal-card p-4 mb-4" id="viewing">
    <h2 class="h4 mb-3"><i class="fa-solid fa-list-check me-2 text-primary"></i>Viewing Your Claims</h2>

    <p>You can view all of your submitted expense claims and their current statuses at any time.</p>
    <!-- D-130 (11 November 2026): every look at an expense record is recorded, the claimant's own included.
         Each sentence below says exactly what one kind of look records; keep them in step with the pages
         (tools/access-pages-selftest.php, part L4, pins the records themselves). -->
    <p>Looking at expense claims is recorded in the portal's activity log, with who looked &mdash; you included &mdash; so your organisation can later see who has seen them. What each look records:</p>
    <ul>
        <li><strong>Opening a claim</strong>, or the form to change one (whether or not the claim can still be changed): the claim's number.</li>
        <li><strong>Opening a receipt</strong>: the receipt's number and the claim's number.</li>
        <li><strong>Opening a claim's generated PDF</strong>: the claim's number.</li>
        <li><strong>Your list of claims</strong> on the Expenses page: which page of the list it was and how many claims it showed.</li>
        <li>The <strong>approvals list</strong> and the <strong>treasury list</strong>: how many claims the list showed.</li>
        <li><strong>The expenses spreadsheet</strong>: which departments it covered and how many claims were in it &mdash; not which claims.</li>
        <li><strong>Listing claims through the portal's API</strong>: whether it was the person's own claims or the whole organisation's, the status asked for, the page, and how many claims came back; when an API key was used rather than a signed-in person, the key's number (never the key itself).</li>
        <li><strong>A report of expense claims</strong> in Admin, Reports: a preview records how many rows it showed; running or exporting a saved report records which report it was.</li>
    </ul>
    <p>None of these records a claim's title, anybody's name, an amount or a file name. A look that is refused records nothing, and so does a list, spreadsheet, API answer or preview that showed no claim at all.</p>
    <p>Two related things are recorded differently, or not at all. Downloading <strong>your own data</strong> from your account (Data Export), which includes your claims, is recorded under its own general record, not as a look at a claim. The organisation-wide <strong>totals and counts</strong> in Admin, Reports (how many claims there are in each state or month, and what they add up to), and the dashboard's count of claims waiting, are not a look at any one claim and are not recorded.</p>

    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div>
                <strong>Navigate to the Expenses section</strong>
                <p class="mb-0 small text-secondary">Open the <strong>Apps</strong> menu in the navigation bar and choose <strong>Expense Claims</strong>. Your claims are listed under <strong>Your claims</strong>, above the form for a new one. If you have a claim waiting for a decision, the <strong>My Pending Claims</strong> card on your dashboard also leads to this page (administrators see a <strong>Pending Claims</strong> card instead, which leads to the approvals page).</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div>
                <strong>Review the claims list</strong>
                <p class="mb-0 small text-secondary">Each claim shows its number and title, department, date submitted, total amount, and current status badge, newest first. Only your own claims in the organisation you are in are listed. Ten are shown at a time: use <strong>Older claims</strong> to see earlier ones.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div>
                <strong>Open a claim for the details</strong>
                <p class="mb-0 small text-secondary">Click a claim's title to open it. Its page shows the line items, receipts, approvals and payment. If your claim was rejected, look there for the approver's comments to understand what needs to be corrected.</p>
            </div>
        </div>
    </div>

    <div class="alert alert-info d-flex gap-2" role="alert">
        <i class="fa-solid fa-circle-info mt-1"></i>
        <div>
            <strong>Tip:</strong> On mobile devices the claims list adapts to a stacked card layout for easy reading. If you belong to more than one organisation, each one's claims are listed on that organisation's own Expenses page.
        </div>
    </div>
</div>

<!-- Section 6: Changing a Claim (#651) -->
<div class="portal-card p-4 mb-4" id="changing">
    <h2 class="h4 mb-3"><i class="fa-solid fa-pen me-2 text-primary"></i>Changing a Claim</h2>

    <p>
        If you spot a mistake on a claim you have made &mdash; the wrong amount, a missing line, the wrong
        department &mdash; you can correct it, as long as nobody has decided on it yet. This is usually
        better than withdrawing the claim, because a withdrawn claim cannot be reopened.
    </p>

    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div>
                <strong>Open your claim</strong>
                <p class="mb-0 small text-secondary">Find it under <strong>Viewing Your Claims</strong> and open it.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div>
                <strong>Click &ldquo;Change Claim&rdquo;</strong>
                <p class="mb-0 small text-secondary">
                    If the button is not there, the claim can no longer be changed &mdash; see the note below.
                </p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div>
                <strong>Correct it and save</strong>
                <p class="mb-0 small text-secondary">
                    Change what the claim is for, the department, and any of its lines. To remove a line,
                    clear its description. The total is worked out again from the lines when you save, so you
                    never have to add it up yourself.
                </p>
            </div>
        </div>
    </div>

    <div class="alert alert-info d-flex gap-2" role="alert">
        <i class="fa-solid fa-circle-info mt-1"></i>
        <div>
            <strong>You can change a claim only while nobody has decided on it.</strong>
            As soon as an approver approves or rejects it, the <strong>Change Claim</strong> button
            disappears. That can happen while the claim still shows as <span class="portal-badge portal-badge-pending"><i class="fa-solid fa-clock"></i> Pending</span>,
            because some departments need more than one approval &mdash; so a claim can be waiting for a
            second approver and already have the first. This is deliberate: if a claim could be changed
            after somebody had approved it, their approval would be recorded against figures they never
            saw. To correct it then, withdraw the claim and submit a new one.
        </div>
    </div>

    <p class="small text-secondary mb-0">
        Only the person who made a claim can change it. An administrator cannot change it for you &mdash;
        the portal deliberately keeps the person claiming and the people approving and paying separate.
        Receipts are not affected: anything already attached stays attached, and changing a claim does not
        add or remove attachments. Forgot a receipt? Open the claim and add it with the <strong>Add a receipt</strong> box, as long
        as nobody has approved or declined it yet. A receipt cannot be removed.
    </p>
</div>

<!-- Section 7: Withdrawing a Claim -->
<div class="portal-card p-4 mb-4" id="withdrawing">
    <h2 class="h4 mb-3"><i class="fa-solid fa-rotate-left me-2 text-warning"></i>Withdrawing a Claim</h2>

    <p>
        If you have submitted a claim in error, you can withdraw it while it is still pending approval.
        If you only need to <em>correct</em> it, see <a href="#changing">Changing a Claim</a> first &mdash;
        a withdrawn claim cannot be reopened, so changing it is usually the better route.
    </p>

    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-warning rounded-pill mt-1">1</span>
            <div>
                <strong>Navigate to your claims list</strong>
                <p class="mb-0 small text-secondary">Open the <strong>Apps</strong> menu in the navigation bar and choose <strong>Expense Claims</strong>. Your submitted claims are listed under <strong>Your claims</strong>.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-warning rounded-pill mt-1">2</span>
            <div>
                <strong>Find the pending claim, and open it</strong>
                <p class="mb-0 small text-secondary">Look for the claim you wish to withdraw and click its title. It must still have a <span class="portal-badge portal-badge-pending"><i class="fa-solid fa-clock"></i> Pending</span> status.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-warning rounded-pill mt-1">3</span>
            <div>
                <strong>Click "Withdraw Claim"</strong>
                <p class="mb-0 small text-secondary">On the claim's own page, click the <strong>Withdraw Claim</strong> button. You will be asked to confirm your decision.</p>
            </div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-warning rounded-pill mt-1">4</span>
            <div>
                <strong>Confirm the withdrawal</strong>
                <p class="mb-0 small text-secondary">Once confirmed, the claim status changes to <strong>Withdrawn</strong> and it is removed from the approver's queue.</p>
            </div>
        </div>
    </div>

    <div class="alert alert-warning d-flex gap-2" role="alert">
        <i class="fa-solid fa-triangle-exclamation mt-1"></i>
        <div>
            <strong>Important:</strong> You can only withdraw your own claims, and only while they are still <strong>Pending</strong>. Once a claim has been approved, rejected, or reimbursed, it cannot be withdrawn. If you need to correct a claim that nobody has decided on yet, <a href="#changing">change it</a> instead. As soon as any approver has approved it, it can no longer be changed &mdash; but while it still shows as <strong>Pending</strong> (which happens when its department needs more than one approval and not all have been given) you can still withdraw it. Once it is approved, rejected or reimbursed it can be neither changed nor withdrawn: submit a new claim, and ask your administrator what to do about the old one. A withdrawn claim cannot be reopened: submit a new claim instead. The withdrawn claim, its receipts and any approvals already given stay on record.
        </div>
    </div>
</div>

<!-- Navigation -->
<div class="d-flex justify-content-between">
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/getting-started'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">
        <i class="fa-solid fa-arrow-left me-1"></i>Getting Started
    </a>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/approvals'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary">
        Approvals Guide<i class="fa-solid fa-arrow-right ms-1"></i>
    </a>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
