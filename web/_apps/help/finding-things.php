<?php
// Path: apps/help/finding-things.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Finding Your Way Around
 * -----------------------------------------------------------------------------
 * Navigation basics for everyday users.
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

$pageTitle   = 'Help - Finding Your Way Around';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Finding Your Way Around' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    'top-bar' => true,
    'dashboard' => true,
    'searching' => true,
    'help-here' => true,
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-compass me-2"></i>Finding Your Way Around</h1>
        <p class="text-secondary mb-0">The top bar, the Apps menu, the Dashboard and where to search.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($show['top-bar'] === true): ?><a href="#top-bar" class="badge text-bg-secondary text-decoration-none">The top bar and menus</a><?php endif; ?>
            <?php if ($show['dashboard'] === true): ?><a href="#dashboard" class="badge text-bg-secondary text-decoration-none">The Dashboard</a><?php endif; ?>
            <?php if ($show['searching'] === true): ?><a href="#searching" class="badge text-bg-secondary text-decoration-none">Searching</a><?php endif; ?>
            <?php if ($show['help-here'] === true): ?><a href="#help-here" class="badge text-bg-secondary text-decoration-none">Getting help</a><?php endif; ?>
        </div>
    </div>
</div>

<?php if ($show['top-bar'] === true): ?>
<section id="top-bar" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-compass me-2 text-primary"></i>The top bar and menus</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Everything starts from the bar across the top of every page. On a phone it folds into a button with three lines; press it to open.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Your organisation's name or logo</strong></div><div class="col-12 col-md-8">Takes you home, to the Dashboard.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Calendar and Noticeboard buttons</strong></div><div class="col-12 col-md-8">Shortcuts to the two places most people use. They appear only if those parts are switched on and you may open them.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Apps menu</strong></div><div class="col-12 col-md-8">A grid of every part of the portal you can open, in alphabetical order. If something you expect is missing, it is switched off or you do not have access.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Organisation menu</strong></div><div class="col-12 col-md-8">If you belong to more than one organisation, a menu lets you switch between them. What you see then changes to match.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Admin and Settings</strong></div><div class="col-12 col-md-8">Only appear if you are an administrator or have been given extra access.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Globe</strong></div><div class="col-12 col-md-8">Changes the language of the portal.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Your name or picture</strong></div><div class="col-12 col-md-8">Opens "My account" and "Sign out".</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Staff and volunteers may see more than members: the portal shows each person only what their roles allow.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['dashboard'] === true): ?>
<section id="dashboard" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-house me-2 text-primary"></i>The Dashboard</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Your home page after sign-in. It shows what is coming up, the latest notice, and cards for the parts of the portal you can use.</p>
    <h3 class="h5 mt-4">How to get to anything</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press a card, or use the Apps menu</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Use the Back to ... buttons or the trail of names at the top of a page to go back up one level</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Pinned announcements stay on the Dashboard until they expire.</li>
        <li>If you are an administrator you may also see a "Get your portal ready" list.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['searching'] === true): ?>
<section id="searching" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-magnifying-glass me-2 text-primary"></i>Searching</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>There is no single search box for the whole portal. Instead the places that hold lots of items have their own.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Directory</strong></div><div class="col-12 col-md-8">Type part of a name into the search box.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Recordings</strong></div><div class="col-12 col-md-8">Search titles and tags, and tick the box to search the words spoken inside recordings (where they have been turned into text).</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Calendar</strong></div><div class="col-12 col-md-8">The calendar page has its own ways to look through events. See the <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/calendar'), ENT_QUOTES, 'UTF-8'); ?>">Calendar guide</a>.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Other long lists</strong></div><div class="col-12 col-md-8">Some lists have their own search or filter near the top. If a list has none, scroll or use the page buttons.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>You only find things you are allowed to see.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['help-here'] === true): ?>
<section id="help-here" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-circle-question me-2 text-primary"></i>Getting help</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>The Help Centre (this place) has a guide for each part of the portal. Start at the <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>">Help Centre home</a> or read <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/getting-started'), ENT_QUOTES, 'UTF-8'); ?>">Getting Started</a>.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li id="column-widths">To make a column in a list wider or narrower, drag the line at the right of its heading, or press it and choose Narrower, Wider or Reset all widths. With a keyboard, move to it and use the left and right arrow keys. Your widths are kept until you close the browser tab. On a phone the rows are stacked, so there is nothing to change.</li>
        <li>The FAQ answers the questions people ask most: <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</li>
        <li>To report a problem, see <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a>.</li>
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
