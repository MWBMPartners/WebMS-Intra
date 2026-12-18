<?php
// Path: apps/help/admin-running-the-portal.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Day-to-Day Running
 * -----------------------------------------------------------------------------
 * Administrator guide: a short description of each other Admin screen, with links to the fuller guides.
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

$pageTitle   = 'Help - Day-to-Day Running';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'Day-to-Day Running' => ''];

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
    'calendar' => $on('calendar'),
    'photos' => $on('photos'),
    'workflows' => $on('workflows'),
    'reports' => $on('reports'),
    'care' => $on('care') || $on('kids'),
    'translation' => $on('translation'),
    'transcription' => $on('transcription'),
    'discipleship' => $on('discipleship'),
    'salvation' => $on('salvation'),
    'livestream' => $on('livestream'),
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-list-check me-2"></i>Day-to-Day Running</h1>
        <p class="text-secondary mb-0">A tour of the other administrator screens: what each is for, so you know where to go.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#dashboard" class="badge text-bg-secondary text-decoration-none">The Admin page</a>
            <?php if ($show['calendar'] === true || $show['photos'] === true || $show['salvation'] === true): ?><a href="#moderation" class="badge text-bg-secondary text-decoration-none">Checking what members and visitors send in</a><?php endif; ?>
            <?php if ($show['workflows'] === true): ?><a href="#workflows" class="badge text-bg-secondary text-decoration-none">Approvals and workflows</a><?php endif; ?>
            <?php if ($show['reports'] === true): ?><a href="#reports" class="badge text-bg-secondary text-decoration-none">Reports and the activity record</a><?php endif; ?>
            <?php if ($show['care'] === true): ?><a href="#people-care" class="badge text-bg-secondary text-decoration-none">Care, children and safeguarding</a><?php endif; ?>
            <?php if ($show['livestream'] === true || $show['transcription'] === true || $show['translation'] === true): ?><a href="#media" class="badge text-bg-secondary text-decoration-none">Live streaming and recordings</a><?php endif; ?>
            <a href="#website" class="badge text-bg-secondary text-decoration-none">The public website and the welcome tour</a>
        </div>
    </div>
</div>

<section id="dashboard" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-gauge me-2 text-primary"></i>The Admin page</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator. Some tiles appear only for a global administrator.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin'), ENT_QUOTES, 'UTF-8'); ?>">Admin</a> is the front door. It shows warnings first (an address not yet set, mail trouble, an upgrade waiting, an out-of-date PHP), then tiles for the set-up jobs, then the main tools. A new portal also shows a first-run checklist that ticks itself as you go.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Every tile is a shortcut to a page described in these guides: Users, Roles, Groups, Departments, Apps, Settings, E-mail templates, Retention, Giving records, Outside services, Organisations, History, Reports, Workflows, SMS, Transcription, Exchange rates, DBS, Decision cards, Calendar moderation, Outside calendars, Errors, Migrations, Integrations, Captcha, Release notes, Server information and the API documentation.</li>
        <li>The checklist and the warnings are the quickest way to see what is still undone. See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-first-steps'), ENT_QUOTES, 'UTF-8'); ?>">Admin First Steps</a> for the order to do things in.</li>
    </ul>
</section>

<?php if ($show['calendar'] === true || $show['photos'] === true || $show['salvation'] === true): ?>
<section id="moderation" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-user-check me-2 text-primary"></i>Checking what members and visitors send in</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Administrators, or the role named on the screen.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A few things wait for a person to look at them before they go further.</p>
    <h3 class="h5 mt-4">Where they are</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/calendar/moderation'), ENT_QUOTES, 'UTF-8'); ?>">Calendar moderation</a></strong><p class="mb-0 small text-secondary">Event suggestions sent from the public form wait here. <strong>Approve</strong> or <strong>Reject</strong>. Approving does not make an event public: a suggestion arrives for members only and stays so unless "Public" is ticked on the event in Manage Events. If no robot check is working, only signed-in members can suggest events: set one up at <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/captcha'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Captcha</a>.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/photos/queue'), ENT_QUOTES, 'UTF-8'); ?>">Photos moderation</a></strong><p class="mb-0 small text-secondary">Photos waiting to be approved before others can see them.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/decision-cards'), ENT_QUOTES, 'UTF-8'); ?>">Decision cards</a></strong><p class="mb-0 small text-secondary">The cards people fill in after a service. You can assign each to a person to follow up.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/calendar/feeds'), ENT_QUOTES, 'UTF-8'); ?>">Outside calendars</a></strong><p class="mb-0 small text-secondary">Events copied in from other calendars wait for you to approve them. See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/calendar-imports'), ENT_QUOTES, 'UTF-8'); ?>">Outside Calendars</a>.</p></div>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($show['workflows'] === true): ?>
<section id="workflows" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-diagram-project me-2 text-primary"></i>Approvals and workflows</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Administrators.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A workflow is a list of sign-off steps (who must approve what). Expense claims use one; announcements can too.</p>
    <h3 class="h5 mt-4">Where it is</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/workflows'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Workflows</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Add a workflow, or open one to edit its steps</strong><p class="mb-0 small text-secondary">A workflow you make yourself runs as a sign-off trail: steps, decisions and history are recorded, but the rest of the portal does not react to the outcome, except for the announcement one, which can publish an announcement once its last step is approved.</p></div>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($show['reports'] === true): ?>
<section id="reports" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-chart-bar me-2 text-primary"></i>Reports and the activity record</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Administrators.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Ready-made figures on the Reports page, and a report builder for your own.</p>
    <h3 class="h5 mt-4">Where they are</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/reports'), ENT_QUOTES, 'UTF-8'); ?>">Reports</a></strong><p class="mb-0 small text-secondary">Active users, events, expense claims, attendance totals and the song-reporting (CCLI) report.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/reports/builder'), ENT_QUOTES, 'UTF-8'); ?>">Report builder</a></strong><p class="mb-0 small text-secondary">Make your own reports and run or export them. See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/reports'), ENT_QUOTES, 'UTF-8'); ?>">Reports</a>.</p></div>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($show['care'] === true): ?>
<section id="people-care" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-hands-holding-child me-2 text-primary"></i>Care, children and safeguarding</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>People holding the matching role (Care Team, Kids Team) or administrators.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Safeguarding checks and the pastoral care register are among the most sensitive things in the portal.</p>
    <h3 class="h5 mt-4">Where it is</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/safeguarding/dbs'), ENT_QUOTES, 'UTF-8'); ?>">DBS checks</a></strong><p class="mb-0 small text-secondary">Record each person's DBS check (reference, issue date, expiry). Settings, "Privacy", "Safeguarding checks" decide whether coordinators must have a current check, and how long before expiry a check is marked as expiring. The page marks them; no e-mail is sent.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/discipleship/pathways'), ENT_QUOTES, 'UTF-8'); ?>">Discipleship pathways</a></strong><p class="mb-0 small text-secondary">Define ordered steps for formation, such as "New believer 101". A step completes by itself when the thing it asks for happens. Pairing a person with a mentor is not built yet.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Who can open the care register is set under "Who can open what" on the Roles page.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['livestream'] === true || $show['transcription'] === true || $show['translation'] === true): ?>
<section id="media" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-tower-broadcast me-2 text-primary"></i>Live streaming and recordings</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Administrators, and the roles named.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Tools for services that are streamed, recorded, transcribed or translated.</p>
    <h3 class="h5 mt-4">Where they are</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/host-console'), ENT_QUOTES, 'UTF-8'); ?>">Host Console</a></strong><p class="mb-0 small text-secondary">A cockpit for an event that is live: viewer count, decision tallies and card intake. Open an event to push a prompt to the people watching (a decision call, a prayer request or an invitation to give).</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/livestream'), ENT_QUOTES, 'UTF-8'); ?>">Livestream analytics</a></strong><p class="mb-0 small text-secondary">Sessions and who is watching, for the last day and week.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/transcription'), ENT_QUOTES, 'UTF-8'); ?>">Transcription</a></strong><p class="mb-0 small text-secondary">Recordings are put in a queue and sent to a transcription company you choose. Nothing is transcribed until a provider is set up, and nothing empties the queue on its own: press "Process next". Whether the provider is a company or a program on your own computer is chosen at <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/transcription'), ENT_QUOTES, 'UTF-8'); ?>">Settings, Transcription</a>.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/translation'), ENT_QUOTES, 'UTF-8'); ?>">Translation</a></strong><p class="mb-0 small text-secondary">Which company translates what members choose to translate (announcements, project descriptions and updates). Each member switches it on for their own account first, because the text is sent to that company. Prayer requests are not translatable, on purpose.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">5</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/exchange-rates'), ENT_QUOTES, 'UTF-8'); ?>">Exchange rates</a></strong><p class="mb-0 small text-secondary">Spending with outside companies (translation, text messages, transcription, AI) is counted in each company's own currency. Type a rate here so it can be turned into your organisation's currency for the monthly limits; without one the portal refuses the spend rather than guess.</p></div>
        </div>
    </div>
</section>
<?php endif; ?>

<section id="website" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-globe me-2 text-primary"></i>The public website and the welcome tour</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Setting up the public website is for roles that hold the "Set up the public website" door (a global administrator always can). Choosing what appears on it needs "Choose what appears on the public website".</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A public door lets your own website show your events and posters without anyone signing in.</p>
    <h3 class="h5 mt-4">Where it is</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/public-website'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Public website</a></strong><p class="mb-0 small text-secondary">Choose which addresses may show it, and run "Check my set-up". The Admin Guide has a section "Setting Up the Public Website".</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/tours'), ENT_QUOTES, 'UTF-8'); ?>">Tours</a></strong><p class="mb-0 small text-secondary">The "What's new" tours shown on first sign-in and after upgrades. Tours are added by the developers; this page lists them. The welcome tour is switched on in Settings, "People and signing in".</p></div>
        </div>
    </div>
</section>

<div class="card mt-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="mb-1">Related guides</h6>
        <ul class="mb-2 small"><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-first-steps'), ENT_QUOTES, 'UTF-8'); ?>">Admin First Steps</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin'), ENT_QUOTES, 'UTF-8'); ?>">Admin Guide</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-settings'), ENT_QUOTES, 'UTF-8'); ?>">How Settings Works</a></li></ul>
        <p class="mb-0 small text-secondary">Still stuck? See <a href="<?php echo htmlspecialchars(Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a> and the <a href="<?php echo htmlspecialchars(Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</p>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
