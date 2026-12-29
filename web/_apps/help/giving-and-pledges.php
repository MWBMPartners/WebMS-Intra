<?php
// Path: apps/help/giving-and-pledges.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Giving and Pledges
 * -----------------------------------------------------------------------------
 * Everyday guide to giving, year-end statements, Gift Aid and project pledges.
 * Written for everyday users, in ordinary words. A section is drawn only while
 * the app it describes is switched on for this portal, so nobody reads about a
 * button they do not have. Every sentence describes what the pages do; if a page
 * changes, change the matching sentence here in the same commit.
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * @version    1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$pageTitle   = 'Help - Giving and Pledges';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Giving and Pledges' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    'giving' => $on('giving'),
    'projects' => $on('projects'),
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-hand-holding-dollar me-2"></i>Giving and Pledges</h1>
        <p class="text-secondary mb-0">Your giving record, statements, Gift Aid, and fundraising projects.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($show['giving'] === true): ?><a href="#giving" class="badge text-bg-secondary text-decoration-none">Your giving</a><?php endif; ?>
            <?php if ($show['projects'] === true): ?><a href="#projects" class="badge text-bg-secondary text-decoration-none">Fundraising projects and pledges</a><?php endif; ?>
        </div>
    </div>
</div>

<?php if ($show['giving'] === true): ?>
<section id="giving" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-hand-holding-dollar me-2 text-primary"></i>Your giving</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A private record of what you have given, a year-end statement, and (where offered) a way to give online.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <p>Only you (and the people trusted with the giving records) see your giving.</p>
    <h3 class="h5 mt-4">How to see what you have given</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('giving'), ENT_QUOTES, 'UTF-8'); ?>">My Giving</a></strong><p class="mb-0 small text-secondary">The top shows this year's total; the table lists each gift with date, category, method and reference.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to give online (if the button is there)</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press "Give online"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Choose where it goes, type the amount and press "Continue to secure payment"</strong><p class="mb-0 small text-secondary">You are taken to the payment company's own page to enter card details. The portal never sees or keeps them.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to get your year-end statement</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press "Year-end statement" for this year or last year</strong><p class="mb-0 small text-secondary">You get a PDF of that calendar year. Ask your treasurer for a different period.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to make a Gift Aid declaration (UK taxpayers)</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press "Gift Aid"</strong><p class="mb-0 small text-secondary">It says "(needed)" if you have none.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Read the wording, tick to accept and send</strong><p class="mb-0 small text-secondary">This lets the charity reclaim tax on your gifts. To stop, open the page again and stop the declaration. If your address changes, use "My address has changed".</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Statement by e-mail</strong></div><div class="col-12 col-md-8">In <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/notifications'), ENT_QUOTES, 'UTF-8'); ?>">Notification preferences</a> under "Giving".</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Saved cards and recurring payments</strong></div><div class="col-12 col-md-8">See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/payment-methods'), ENT_QUOTES, 'UTF-8'); ?>">Payment methods</a> and <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/recurring'), ENT_QUOTES, 'UTF-8'); ?>">Recurring payments</a>. To stop a recurring payment, ask your treasurer.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>"Online giving isn't set up yet" means the organisation has not switched it on.</li>
        <li>There is a smallest and a largest amount you can give online. Contact the office for a larger gift.</li>
        <li>A TEST MODE label means the organisation is still trying out payments.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>A gift is missing</strong> - gifts are recorded by the treasurer, so a cheque or cash gift may take time to appear.</li>
        <li><strong>Statements cannot be made at the moment</strong> - nothing is wrong with your gifts. Please tell an administrator, and try again later.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['projects'] === true): ?>
<section id="projects" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-bullseye me-2 text-primary"></i>Fundraising projects and pledges</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Appeals for a particular cause, with a progress bar, updates and a way to promise a gift (a pledge).</p>
    <h3 class="h5 mt-4">How to follow a project</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('projects'), ENT_QUOTES, 'UTF-8'); ?>">Projects</a> and press one</strong><p class="mb-0 small text-secondary">You see how much is raised, the goal, the number of pledges and a feed of updates.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to make a pledge</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>On the project press "Make a pledge"</strong><p class="mb-0 small text-secondary">Sign in first if you are asked to.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type the amount, and optionally your name, e-mail (for receipts) and a message</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Decide whether to be shown as Anonymous</strong><p class="mb-0 small text-secondary">The contributors list can be seen by anyone, with amount and message. Untick the box to show your name.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press Pledge</strong><p class="mb-0 small text-secondary">You see a thank-you.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to check or pay your pledges</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('projects/my-pledges'), ENT_QUOTES, 'UTF-8'); ?>">My pledges</a></strong><p class="mb-0 small text-secondary">Each is Pending, Fulfilled or Cancelled. Press "Pay now" where it is offered.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>An appeal that has ended no longer takes pledges.</li>
        <li>A pledge is a promise, not a payment, until it is marked fulfilled.</li>
    </ul>
</section>
<?php endif; ?>

<?php if (in_array(true, $show, true) === false): ?>
<div class="alert alert-info">Nothing on this page is switched on for your portal yet. If you expected to see something here, ask your administrator.</div>
<?php endif; ?>

<div class="card mt-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="mb-1">Still stuck?</h6>
        <p class="mb-0 small text-secondary">Ask the person who looks after your portal, or see <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a> and the <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</p>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
