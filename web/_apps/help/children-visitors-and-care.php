<?php
// Path: apps/help/children-visitors-and-care.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Children, Visitors and Pastoral Care
 * -----------------------------------------------------------------------------
 * Everyday guide to the people-care parts of the portal, written for the volunteers and members who use them.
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

$pageTitle   = 'Help - Children, Visitors and Pastoral Care';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Children, Visitors and Pastoral Care' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    'kids' => $on('kids'),
    'visitors' => $on('visitors'),
    'discipleship' => $on('discipleship'),
    'decision-card' => $on('salvation'),
    'care' => $on('care'),
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-children me-2"></i>Children, Visitors and Pastoral Care</h1>
        <p class="text-secondary mb-0">Children&#x27;s check-in, visitor follow-up, discipleship pathways, the decision card and the care register.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($show['kids'] === true): ?><a href="#kids" class="badge text-bg-secondary text-decoration-none">Children&#x27;s check-in</a><?php endif; ?>
            <?php if ($show['visitors'] === true): ?><a href="#visitors" class="badge text-bg-secondary text-decoration-none">Visitors and follow-up</a><?php endif; ?>
            <?php if ($show['discipleship'] === true): ?><a href="#discipleship" class="badge text-bg-secondary text-decoration-none">Discipleship pathways</a><?php endif; ?>
            <?php if ($show['decision-card'] === true): ?><a href="#decision-card" class="badge text-bg-secondary text-decoration-none">Decision card</a><?php endif; ?>
            <?php if ($show['care'] === true): ?><a href="#care" class="badge text-bg-secondary text-decoration-none">Care register</a><?php endif; ?>
        </div>
    </div>
</div>

<?php if ($show['kids'] === true): ?>
<section id="kids" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-children me-2 text-primary"></i>Children&#x27;s check-in</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A safe way to sign children in and out of a children's class, with a 6-digit badge code so only the right person collects them.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <p>Parents and carers use the badge code. Check-in itself is done by the children's team, who need permission.</p>
    <h3 class="h5 mt-4">How the team checks a child in</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('kids/checkin'), ENT_QUOTES, 'UTF-8'); ?>">Check-in</a> and search for the child's name</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press "Check in" beside the right child</strong><p class="mb-0 small text-secondary">The page warns if the child is already in.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Give the parent the 6-digit badge code</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How a child is collected</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('kids/checkout'), ENT_QUOTES, 'UTF-8'); ?>">Check-out</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type the 6-digit badge code and the name of the person collecting</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press Check out</strong><p class="mb-0 small text-secondary">The page stops if the code is not in use, or if the person's name is not on the child's authorised pick-up list.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Parents: keep the badge code safe and do not share it.</li>
        <li>Details about children are only seen by people trusted with that role.</li>
        <li>The check-in page shows who checked each child in, and lists the children collected today with who checked them in and out.</li>
        <li>For administrators: the DBS checks page shows who recorded each person&#x27;s latest check. Where the portal has several organisations, the recorder is named to an organisation only while it holds a membership record for them, active or ended; otherwise it reads &ldquo;Name not shown here&rdquo;, including after that worker has been removed or erased. A global administrator sees every name.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['visitors'] === true): ?>
<section id="visitors" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-handshake-angle me-2 text-primary"></i>Visitors and follow-up</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A friendly way for newcomers to say hello, and a list for the people who contact them.</p>
    <h3 class="h5 mt-4">A visitor fills in the welcome form</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Anybody can open the welcome page</strong><p class="mb-0 small text-secondary">No sign-in is needed.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type name and at least an e-mail or a phone number</strong><p class="mb-0 small text-secondary">Anything extra is optional.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press Send</strong><p class="mb-0 small text-secondary">Someone will be in touch.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">If you have been given a visitor to follow up</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('visitors/my-follow-ups'), ENT_QUOTES, 'UTF-8'); ?>">My follow-ups</a></strong><p class="mb-0 small text-secondary">It lists the people assigned to you, with due dates; "overdue first contact" is shown for anyone you have not yet reached.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>What a visitor types is seen only by administrators and the people who look after visitors.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['discipleship'] === true): ?>
<section id="discipleship" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-route me-2 text-primary"></i>Discipleship pathways</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A set of steps (for example for new believers or leaders) that you work through at your own pace.</p>
    <h3 class="h5 mt-4">How to see your progress</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('discipleship'), ENT_QUOTES, 'UTF-8'); ?>">My Pathways</a></strong><p class="mb-0 small text-secondary">Each pathway shows how many required steps are complete.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press View to see the steps</strong><p class="mb-0 small text-secondary">Completed steps are marked; optional steps are labelled.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>If you are not on any pathway the page says so. Speak to a pastor or coordinator to be added.</li>
        <li>Some steps complete automatically from attendance or RSVPs.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['decision-card'] === true): ?>
<section id="decision-card" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-envelope-open me-2 text-primary"></i>Decision card</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A confidential way to say "I have made a decision" or "I would like help", for example to follow Jesus, be baptised, join a Bible study or ask for prayer.</p>
    <h3 class="h5 mt-4">How to send one</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open the <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('decision-card'), ENT_QUOTES, 'UTF-8'); ?>">Decision Card</a> page</strong><p class="mb-0 small text-secondary">No sign-in is needed.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type your name (required) and, if you wish, your e-mail and phone</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Choose what you would like, and add a prayer request if you want</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press Submit</strong><p class="mb-0 small text-secondary">Only the follow-up team sees it.</p></div>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($show['care'] === true): ?>
<section id="care" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-hand-holding-heart me-2 text-primary"></i>Care register</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A confidential record kept by the pastoral team of visits and care. Most people never see it.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>You see it only if you have been given the care role.</li>
        <li>Notes are kept private to that team.</li>
        <li>Each case shows who opened it, and each contact shows who made it.</li>
        <li>If you are the person being cared for, you can ask what is held about you from <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/my-data'), ENT_QUOTES, 'UTF-8'); ?>">My data</a>.</li>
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
