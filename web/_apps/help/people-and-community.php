<?php
// Path: apps/help/people-and-community.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- People and Community
 * -----------------------------------------------------------------------------
 * How to find people, share only what you choose, and keep important dates.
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

$pageTitle   = 'Help - People and Community';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'People and Community' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    'directory' => $on('directory'),
    'milestones' => $on('milestones'),
    'leadership' => $on('leadership'),
    'volunteering' => $on('small-groups') || $on('prayer-requests') || $on('calendar') || $on('rota'),
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-address-book me-2"></i>People and Community</h1>
        <p class="text-secondary mb-0">The directory, milestones and leadership.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($show['directory'] === true): ?><a href="#directory" class="badge text-bg-secondary text-decoration-none">Member directory</a><?php endif; ?>
            <?php if ($show['milestones'] === true): ?><a href="#milestones" class="badge text-bg-secondary text-decoration-none">Milestones</a><?php endif; ?>
            <?php if ($show['leadership'] === true): ?><a href="#leadership" class="badge text-bg-secondary text-decoration-none">Leadership</a><?php endif; ?>
            <?php if ($show['volunteering'] === true): ?><a href="#volunteering" class="badge text-bg-secondary text-decoration-none">More places to find your people</a><?php endif; ?>
        </div>
    </div>
</div>

<?php if ($show['directory'] === true): ?>
<section id="directory" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-address-book me-2 text-primary"></i>Member directory</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A list of members you can search by name, so people can find and contact each other. You control what others see about you.</p>
    <h3 class="h5 mt-4">How to find someone</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('directory'), ENT_QUOTES, 'UTF-8'); ?>">Directory</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type part of a name into "Search by name"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press a person to see what they have chosen to share</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to choose what others see about you</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>In the Directory press "My profile"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Write a short bio and check your phone and address</strong><p class="mb-0 small text-secondary">Phone and address are what the directory shows; they are separate from your account details.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>For each of Name, E-mail, Phone, Address, map pin, Bio, Roles and leadership choose "Only me and administrators" or "All members"</strong><p class="mb-0 small text-secondary">Out of the box your name, bio and roles are shared with members, and your e-mail, phone, address and map pin are private.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Save</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A map pin is set separately from the address, and is stricter on purpose.</li>
        <li>A member's photo appears in the list and on their profile only if they chose to share it; administrators of their organisation always see it there. You add yours, and choose who sees it, under "Your photo" in My account. An administrator can remove a photo from the profile page; for somebody who belongs to more than one organisation, only a global administrator can.</li>
        <li>A map is drawn by OpenStreetMap, an outside company, and only appears when both you and the person looking allow it. See "Outside services" in <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/my-account'), ENT_QUOTES, 'UTF-8'); ?>">My Account</a>.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>You cannot find someone</strong> - they may have chosen "Only me and administrators" for their name.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['milestones'] === true): ?>
<section id="milestones" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-cake-candles me-2 text-primary"></i>Milestones</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Birthdays, anniversaries and joining dates that others may want to remember. Each date has its own privacy choice.</p>
    <h3 class="h5 mt-4">How to see what is coming</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('milestones'), ENT_QUOTES, 'UTF-8'); ?>">Milestones</a></strong><p class="mb-0 small text-secondary">It shows "This week" and "Next 30 days".</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to add your own dates</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press "My milestones"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Choose the kind (birthday, anniversary, baptism, joined, wedding or other), the date, and an optional label such as "Started volunteering"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Choose who sees it: team or role-mates, all members, or private (administrators only)</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Save</strong><p class="mb-0 small text-secondary">Dates you have added are listed on the same page.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A private milestone is never shown to other members.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['leadership'] === true): ?>
<section id="leadership" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-sitemap me-2 text-primary"></i>Leadership</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Shows who holds each leadership role, since when, and which roles have nobody yet.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Everyone with access can read it. Only administrators assign people to roles.</li>
        <li>The roles you hold also appear on your Account page and, if you allow it, in the Directory.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['volunteering'] === true): ?>
<section id="volunteering" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-people-carry-box me-2 text-primary"></i>More places to find your people</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>These have their own guides:</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/small-groups'), ENT_QUOTES, 'UTF-8'); ?>">Small Groups</a> - groups, classes and Bible studies you belong to.</li>
        <li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/prayer-requests'), ENT_QUOTES, 'UTF-8'); ?>">Prayer Requests</a> - asking for and giving prayer.</li>
        <li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/calendar'), ENT_QUOTES, 'UTF-8'); ?>">Calendar</a> - what is happening and your RSVPs.</li>
        <li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/my-volunteering'), ENT_QUOTES, 'UTF-8'); ?>">My volunteering</a> - the events you are rostered on, with your role, team and shared documents.</li>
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
