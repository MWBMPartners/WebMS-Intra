<?php
// Path: apps/help/admin-privacy.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Privacy, Keeping Data and Erasure
 * -----------------------------------------------------------------------------
 * Administrator guide: retention, erasure requests and the free-text review, outside services, the privacy contact and consent records.
 * Written for administrators, in ordinary words. A section is drawn only while
 * the app it describes is switched on for this portal. Every sentence describes
 * what the pages do; if a page changes, change the matching sentence here in the
 * same commit. Shown to administrators only (see the gate below).
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * @version    1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$pageTitle   = 'Help - Privacy, Keeping Data and Erasure';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'Privacy, Keeping Data and Erasure' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🪞 These guides describe administrator screens, so a member who opens the address
//    is pointed at the everyday guides instead. (The screens themselves refuse
//    non-administrators too: this is courtesy, not the lock.)
if (App::isAdmin() === false): ?>
    <div class="alert alert-info">
        This guide is for portal administrators. The <a href="<?php echo htmlspecialchars(Site::url('help/getting-started'), ENT_QUOTES, 'UTF-8'); ?>">Getting Started guide</a> is the right page for you.
    </div>
<?php
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
    return;
endif;

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    // every section here is always drawn
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-user-shield me-2"></i>Privacy, Keeping Data and Erasure</h1>
        <p class="text-secondary mb-0">How long things are kept, handling a request to erase someone's details, which outside companies may be sent details, and what your Privacy page says.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#who" class="badge text-bg-secondary text-decoration-none">Who is responsible, and what the Privacy page says</a>
            <a href="#keeping" class="badge text-bg-secondary text-decoration-none">How long things are kept</a>
            <a href="#erasure" class="badge text-bg-secondary text-decoration-none">When someone asks to be erased</a>
            <a href="#review" class="badge text-bg-secondary text-decoration-none">Deciding the free text</a>
            <a href="#outside" class="badge text-bg-secondary text-decoration-none">Outside companies and member details</a>
            <a href="#consent" class="badge text-bg-secondary text-decoration-none">Records of agreeing to notices</a>
        </div>
    </div>
</div>

<section id="who" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-scale-balanced me-2 text-primary"></i>Who is responsible, and what the Privacy page says</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators change these; any administrator can read them.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>The law says people should be told who holds their details and who to ask. What you save here appears on your portal's public Privacy page, which anybody can read without signing in.</p>
    <h3 class="h5 mt-4">How to fill it in</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/privacy-contact'), ENT_QUOTES, 'UTF-8'); ?>">Who is responsible for personal data</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type the responsible organisation</strong><p class="mb-0 small text-secondary">Usually the church or its charity trustees, for example "The trustees of Example Road Church". If a larger body is the responsible one, use its name. An empty box shows your organisation's name for you to check.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Choose a contact person, if you wish</strong><p class="mb-0 small text-secondary">A leadership role names whoever holds it on the day, and nobody while it is vacant. A person's name comes off the page by itself if they leave, are switched off or are erased. A name you type stays until you remove it.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Type a public e-mail address for questions about people's details</strong><p class="mb-0 small text-secondary">A shared address such as office@ your church's domain is better than a personal one. It is also given to OpenStreetMap as the contact address if the portal looks up map positions there.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">5</span>
            <div><strong>Press "Save", then use "View the Privacy page" to read it as a visitor would</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Check anyone you name is happy to be named in public.</li>
    </ul>
</section>

<section id="keeping" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-hourglass-half me-2 text-primary"></i>How long things are kept</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators run the clear-out and change anything that applies to every organisation. An organisation's administrator can set its own, shorter, figures where the page offers them.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>The portal clears out old records by itself so it does not keep personal details for ever. Each kind of record has a keeping period.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>The automatic clear-out is done by a scheduled job. If the job is not set up (see <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-safety'), ENT_QUOTES, 'UTF-8'); ?>">Keeping the Portal Safe</a>), nothing is cleared.</li>
        <li>A clear-out that deletes cannot be undone, except by restoring a backup. Each organisation's own figure may be shorter than the installation's, never longer.</li>
        <li>The same job also deletes saved translations of announcements and project text that has since been deleted or changed. There is no period to set.</li>
    </ul>
    <h3 class="h5 mt-4">How to set the keeping periods</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/maintenance/retention'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Maintenance, Retention</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>For each kind of record choose a number of days, or "Never delete" where it is allowed</strong><p class="mb-0 small text-secondary">The kinds are: the activity log, network addresses, records of privacy-notice and cookie choices, and remembered map answers. The error log has its own figure (a figure of 0 for the error log means a year).</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press "Save for this organisation" (or "Save for every organisation" if you are a global administrator)</strong><p class="mb-0 small text-secondary">A figure shorter than one an organisation chose for itself is refused and those organisations are named, so nothing of theirs is deleted sooner than they chose.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">Where the other keeping periods are</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/giving-records'), ENT_QUOTES, 'UTF-8'); ?>">Giving records</a></strong><p class="mb-0 small text-secondary">How long a donor's name and home address are kept on giving records, for tax and accounting rules. The amounts, dates and methods always stay. Read the Admin Guide section before changing it; the figure is often a legal minimum.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/registrations'), ENT_QUOTES, 'UTF-8'); ?>">Registration retention</a></strong><p class="mb-0 small text-secondary">Event registrations can hold a child's name, date of birth, allergies and medical notes. They are deleted a set number of days after the event. This page sets the number.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/attendance'), ENT_QUOTES, 'UTF-8'); ?>">Attendance</a></strong><p class="mb-0 small text-secondary">Who in your organisation may see anonymous check-in counts, and how long the detail behind them is kept.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Webhook payloads</strong><p class="mb-0 small text-secondary">Set on the Webhooks page (<a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-integrations'), ENT_QUOTES, 'UTF-8'); ?>">Connecting Other Services</a>).</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Setting a "ceiling" for giving records is optional, and is for an installation that wants to hold every organisation to a maximum.</li>
        <li>The retention page also lists how many records would be deleted now.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Refused: the installation allows at most ..."</strong> - The installation's figure is the most any organisation may choose. Choose a smaller number, or ask the installation's administrator.</li>
    </ul>
</section>

<section id="erasure" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-eraser me-2 text-primary"></i>When someone asks to be erased</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator for the list and for running a request. Deciding the free text (see below) needs the "Decide the free text an erasure cannot" door.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Under data protection law a person may ask for their details to be deleted. Members can ask from My Account; you can also file a request for somebody, for example from their e-mail address when they have no account. Requests are due within one month, and the page shows the due date and flags overdue ones.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>An erasure changes records for good. Read what it keeps (the Admin Guide has a long section on this) before your first one. For example, tax rules may mean some giving records keep a donor's name for a number of years, and a worker's name stays on safeguarding records they made.</li>
    </ul>
    <h3 class="h5 mt-4">How to deal with a request</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/erasure-requests'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Erasure requests</a>. Requests waiting come first</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>A request marked "pending confirmation" has not been confirmed by the person. Confirm on their behalf only if you have checked it really is them</strong><p class="mb-0 small text-secondary">The report records that you did.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press "Review free text" if there is any</strong><p class="mb-0 small text-secondary">See the next section. A request cannot be completed until every line has been decided.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Execute"</strong><p class="mb-0 small text-secondary">The portal works through every kind of record in turn and writes what each step did on the request's report.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">5</span>
            <div><strong>Press "Report" afterwards to read what was done</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to file one for an e-mail address (a visitor)</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>On the same page, use the form "E-mail address: event suggestions and anonymous-form prayer requests"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type the address and a note of how you checked it is them</strong><p class="mb-0 small text-secondary">The note is kept for ever with the request and is never erased, so do not put the person's name, address or telephone number in it. Tick the box to say you checked, outside the portal.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press "File request", then Execute it</strong><p class="mb-0 small text-secondary">Nothing is erased until you do. This reaches only what that address gave in this organisation: a suggested event's name and address, anonymous prayer requests sent with that address, old activity records quoting it, and approval e-mails to it. It does not touch any account.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A request put "back to waiting" or a step that "needs doing by hand" is shown on the page: some steps can refuse for ever (for example one that needs a person to look). "Dealt with by hand" lets you close a request once every failure left is of that kind.</li>
        <li>Cancelling is refused once earlier steps have changed records.</li>
        <li>Administrators are e-mailed when a request is waiting. That e-mail names nobody.</li>
        <li>An erased account can never be changed again, by anybody, a global administrator included.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>A request cannot complete</strong> - Open its report. A line says which step failed and why. Run it again: a request put back to waiting can be run again. If one step can never succeed, use "Dealt with by hand" once you have done that part yourself.</li>
        <li><strong>A request says its run stopped part way</strong> (it stays at "processing"): the run was cut off, for example by your web host's time limit. Every step it finished is saved and nothing is left half done. Press "Put back to waiting" (the portal refuses while a run has shown signs of life in the last quarter of an hour), then "Execute". Running it again carries on safely, because each step only does whatever is left. Giving-statement files deleted just before the stop may be missing from the report.</li>
        <li><strong>A request says it was not run</strong>: it was refused before anything was erased, and it is back at pending review. The reason is on the Errors page.</li>
    </ul>
</section>

<section id="review" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-glasses me-2 text-primary"></i>Deciding the free text</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>People holding the "Decide the free text an erasure cannot" door (see Roles). It does not fall open to a global administrator, on purpose: whoever runs the installation may not be the person who should read members' own words.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Some words cannot be dealt with by a rule. "Jane's laptop" on a licence seat is somebody's name; "spare projector" on the next row is not. For each such line, a person decides.</p>
    <h3 class="h5 mt-4">How to decide</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/erasure-requests/review'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Erasure review</a>. It lists open requests and how many lines each is waiting on</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Open a request. You see the table, the column, <strong>the text itself</strong>, why no rule decides it and how it is linked to the person</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press "Empty it" or "Keep it" for each line</strong><p class="mb-0 small text-secondary">Read the text first. If the person only acted on the row, the text may be somebody else's, and emptying it would take away a third party's words.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Reload to see more if the page says it is showing only some</strong><p class="mb-0 small text-secondary">The request cannot be completed while any undecided line is left, whether or not it is on screen.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A decision is recorded once, with who made it. "Kept" lines can still be emptied later.</li>
        <li>If the portal's database needs its upgrade, nothing here can be saved; the page says so.</li>
    </ul>
</section>

<section id="outside" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-globe me-2 text-primary"></i>Outside companies and member details</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>A global administrator decides what is allowed at all. An organisation's administrator may allow less, never more.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Some pictures are fetched from another company's servers (for example a Gravatar picture, a Microsoft or Google profile photo, or an OpenStreetMap map of a member's home), and doing so tells that company something about the member.</p>
    <h3 class="h5 mt-4">How to choose</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/outside-services'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Settings, Outside services</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>For the whole installation choose what is allowed at all, and how it starts for a member who has not chosen</strong><p class="mb-0 small text-secondary">Then press "Save for the whole installation".</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>For this organisation choose the same or less</strong><p class="mb-0 small text-secondary">Press "Save for this organisation". The page says what is in force for your members now.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li><strong>The strictest choice always wins:</strong> the installation, then each organisation the member belongs to, then the member's own switch (My Account, Outside services).</li>
        <li>A map of a member's home needs two people to agree: the member shown must have switched it on themselves, and the person looking must not have switched it off. So a map is never on by default.</li>
        <li>The Privacy page lists the other outside companies the portal can contact and who contacts them.</li>
    </ul>
</section>

<section id="consent" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-clipboard-check me-2 text-primary"></i>Records of agreeing to notices</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>The portal records that a person saw the privacy notice and what they chose about cookies. Those records are cleared after the organisation's keeping period, and sooner for a person who has left.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The keeping period for these records is on Admin, Maintenance, Retention ("How long records of privacy-notice and cookie choices are kept").</li>
        <li>Records about a person who has been offboarded are deleted once that organisation's period has passed after they left.</li>
        <li>The cookie notice itself is switched on or off on Settings, "Privacy".</li>
    </ul>
</section>

<div class="card mt-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="mb-1">Related guides</h6>
        <ul class="mb-2 small"><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin#giving-records'), ENT_QUOTES, 'UTF-8'); ?>">Admin Guide: giving records and erasure in detail</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-settings'), ENT_QUOTES, 'UTF-8'); ?>">How Settings Works</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/my-account'), ENT_QUOTES, 'UTF-8'); ?>">My Account (what members see)</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-people-and-roles'), ENT_QUOTES, 'UTF-8'); ?>">People, Roles and Access</a> (offboarding)</li></ul>
        <p class="mb-0 small text-secondary">Still stuck? See <a href="<?php echo htmlspecialchars(Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a> and the <a href="<?php echo htmlspecialchars(Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</p>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
