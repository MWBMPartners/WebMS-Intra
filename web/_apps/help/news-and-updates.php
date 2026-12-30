<?php
// Path: apps/help/news-and-updates.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- News, Praise and Live Streams
 * -----------------------------------------------------------------------------
 * Everyday guide to announcements, newsletters, praise reports and the livestream page.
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

$pageTitle   = 'Help - News, Praise and Live Streams';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'News, Praise and Live Streams' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    'announcements' => $on('announcements'),
    'newsletter' => $on('newsletter'),
    'praise' => $on('praise'),
    'livestream' => $on('livestream'),
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-bullhorn me-2"></i>News, Praise and Live Streams</h1>
        <p class="text-secondary mb-0">Reading announcements, newsletters, sharing praise and watching a livestream.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($show['announcements'] === true): ?><a href="#announcements" class="badge text-bg-secondary text-decoration-none">Announcements</a><?php endif; ?>
            <?php if ($show['newsletter'] === true): ?><a href="#newsletter" class="badge text-bg-secondary text-decoration-none">Newsletter</a><?php endif; ?>
            <?php if ($show['praise'] === true): ?><a href="#praise" class="badge text-bg-secondary text-decoration-none">Praise reports</a><?php endif; ?>
            <?php if ($show['livestream'] === true): ?><a href="#livestream" class="badge text-bg-secondary text-decoration-none">Livestream</a><?php endif; ?>
        </div>
    </div>
</div>

<?php if ($show['announcements'] === true): ?>
<section id="announcements" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-bullhorn me-2 text-primary"></i>Announcements</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>The organisation's notices, newest first, with important ones pinned at the top.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <p>Anyone signed in can read announcements. Only people given permission see the "New Announcement" button.</p>
    <h3 class="h5 mt-4">How to read announcements</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('announcements'), ENT_QUOTES, 'UTF-8'); ?>">Announcements</a> from the Apps menu, or press the notice on your Dashboard</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press a title to read the whole notice</strong><p class="mb-0 small text-secondary">A pin icon means the notice is pinned.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Use the page buttons at the bottom for older ones</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to post one (if you have the button)</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press New Announcement</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Fill in the title and body</strong><p class="mb-0 small text-secondary">You can choose a priority, a publish date (to start showing later) and an expiry date (to stop showing).</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Tick "Pin to top" if it must stay at the top, then tick Published and Save</strong><p class="mb-0 small text-secondary">In some organisations a published notice first waits for someone to approve it; the tick then says "Publish (requires approval)".</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A notice disappears from the list when it expires. It is not deleted.</li>
        <li>Tick "Also e-mail members" to send it out once, when it goes live. It goes to members of your organisation who have not switched announcement e-mails off (under Notification preferences). Editing later does not send it again, and an e-mail already sent cannot be taken back. Deleting or unpublishing it, moving it to a later time, letting it expire or unticking the box stops the ones still waiting; publishing it again does not send them. It needs the portal's scheduled mail job.</li>
        <li>If your organisation switched on translation, a Translate button may appear on a notice. See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/translations'), ENT_QUOTES, 'UTF-8'); ?>">Translations</a>.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>A notice you posted is not showing</strong> - check the publish date has arrived, it has not expired, and it is not still waiting for approval.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['newsletter'] === true): ?>
<section id="newsletter" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-envelope-open-text me-2 text-primary"></i>Newsletter</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Newsletters are e-mails from the organisation. You read them in your e-mail, not in the portal.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Receive newsletters</strong></div><div class="col-12 col-md-8">Switch this on or off in <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/notifications'), ENT_QUOTES, 'UTF-8'); ?>">Notification preferences</a>, under "Newsletter".</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Unsubscribe link</strong></div><div class="col-12 col-md-8">Every newsletter ends with a link that unsubscribes you without signing in.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>If you unsubscribe, you still receive the portal's other messages (such as reminders and approvals) that you have switched on.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['praise'] === true): ?>
<section id="praise" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-hands-praying me-2 text-primary"></i>Praise reports</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A place to share thanks, answered prayers and good news with the community. It is the happy partner of Prayer Requests.</p>
    <h3 class="h5 mt-4">How to share praise</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('praise'), ENT_QUOTES, 'UTF-8'); ?>">Praise Reports</a> and press "Share praise"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type a title and your message</strong><p class="mb-0 small text-secondary">You can use **bold**, *italic*, [link](address) and "- " for list items.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Tick "Post anonymously" if you do not want your name shown</strong><p class="mb-0 small text-secondary">Then press "Share praise"</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Everyone who can open Praise Reports can read yours.</li>
        <li>Anonymous means your name is not shown beside it on the page.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['livestream'] === true): ?>
<section id="livestream" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-video me-2 text-primary"></i>Livestream</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Watch a service or event live, inside the portal.</p>
    <h3 class="h5 mt-4">How to watch</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('live'), ENT_QUOTES, 'UTF-8'); ?>">Live</a></strong><p class="mb-0 small text-secondary">During a scheduled stream you see "LIVE NOW" and the video.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Outside scheduled times</strong><p class="mb-0 small text-secondary">You see "No stream right now" and a countdown to the next one.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Be told when it starts</strong></div><div class="col-12 col-md-8">In <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/notifications'), ENT_QUOTES, 'UTF-8'); ?>">Notification preferences</a> switch on the livestream push message, and allow notifications on your device.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Stream unavailable"</strong> - the video company may be having trouble. Try again in a minute.</li>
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
