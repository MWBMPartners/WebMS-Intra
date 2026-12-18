<?php
// Path: apps/help/phone-and-offline.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Phone, App and Offline Use
 * -----------------------------------------------------------------------------
 * Installing the portal as an app, the connection strips, and the offline queue.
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

$pageTitle   = 'Help - Phone, App and Offline Use';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Phone, App and Offline Use' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    'install' => true,
    'offline' => true,
    'cookies' => true,
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-mobile-screen me-2"></i>Phone, App and Offline Use</h1>
        <p class="text-secondary mb-0">Installing the portal on your phone, and what happens when your connection drops.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($show['install'] === true): ?><a href="#install" class="badge text-bg-secondary text-decoration-none">Put the portal on your phone</a><?php endif; ?>
            <?php if ($show['offline'] === true): ?><a href="#offline" class="badge text-bg-secondary text-decoration-none">When you lose your connection</a><?php endif; ?>
            <?php if ($show['cookies'] === true): ?><a href="#cookies" class="badge text-bg-secondary text-decoration-none">The cookie box</a><?php endif; ?>
        </div>
    </div>
</div>

<?php if ($show['install'] === true): ?>
<section id="install" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-mobile-screen me-2 text-primary"></i>Put the portal on your phone</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>You can add the portal to your phone or computer so it opens like an app, full screen, from an icon. Nothing is downloaded from an app store.</p>
    <h3 class="h5 mt-4">On Android or a computer using Chrome or Edge</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open the portal in your browser</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Look for the "Install" box at the bottom of the page</strong><p class="mb-0 small text-secondary">Your browser decides when to offer it. You can also use the browser menu and choose "Install app".</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press Install</strong><p class="mb-0 small text-secondary">Press "Not now" to hide the box. It will not keep nagging you.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">On an iPhone or iPad</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open the portal in Safari</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press the Share button, then "Add to Home Screen"</strong><p class="mb-0 small text-secondary">iPhones do not show the Install box. This is how Apple works.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The installed portal is the same portal. You sign in the same way and see the same things.</li>
        <li>You can delete the icon like any other app. Your account is not affected.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>No Install box appears</strong> - your browser may not offer it on that device. Use the browser menu instead.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['offline'] === true): ?>
<section id="offline" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-wifi me-2 text-primary"></i>When you lose your connection</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Phones lose signal in church halls, lifts and trains. The portal tells you when that happens and, for some forms, keeps your work safe until you are back online.</p>
    <h3 class="h5 mt-4">How to see or clear what is waiting</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/offline-queue'), ENT_QUOTES, 'UTF-8'); ?>">Offline queue</a></strong><p class="mb-0 small text-secondary">It lists what you saved while offline.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press "Sync now" to try straight away, or "Clear queue" to throw away things you no longer want to send</strong><p class="mb-0 small text-secondary">Clearing cannot be undone.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>A red strip at the top: "Offline - changes will be saved and sent when you reconnect"</strong></div><div class="col-12 col-md-8">You have no connection. Forms that can wait (marked by the portal) keep what you send in your browser.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>An amber strip: "N saved change(s) waiting to be sent - syncing"</strong></div><div class="col-12 col-md-8">You are back online and the portal is sending what you saved. It disappears when it is finished.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>No strip</strong></div><div class="col-12 col-md-8">You are online and nothing is waiting.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>A full page saying "You're Offline"</strong></div><div class="col-12 col-md-8">The page you asked for could not be loaded. Press "Try Again". The page also tries again by itself every minute and goes back to what you wanted as soon as the portal can be reached.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Only some forms can wait. If a page needs the portal to answer you (signing in, paying, anything that shows live information), it cannot work offline.</li>
        <li>Saved changes live in this browser on this device. If you clear the browser's data, anything still waiting is lost.</li>
        <li>Pages you looked at recently may still open offline, but they may be out of date.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>The amber strip does not go away</strong> - open the Offline queue and press "Sync now". If something is stuck for a long time, clear it and enter it again once you have a good connection.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['cookies'] === true): ?>
<section id="cookies" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-cookie-bite me-2 text-primary"></i>The cookie box</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>The first time you visit, a box at the bottom asks about cookies.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Accept</strong></div><div class="col-12 col-md-8">The portal remembers your answer.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Necessary only</strong></div><div class="col-12 col-md-8">The portal uses only what it needs to work: keeping you signed in, remembering a trusted device if you ask, and remembering this answer. It adds no tracking cookies of its own either way.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>More info</strong></div><div class="col-12 col-md-8">Opens the Privacy page.</div></div>
    </div>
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
