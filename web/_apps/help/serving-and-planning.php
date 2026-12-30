<?php
// Path: apps/help/serving-and-planning.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Serving and Planning
 * -----------------------------------------------------------------------------
 * Everyday guide for volunteers and staff who serve, plan and book.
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

$pageTitle   = 'Help - Serving and Planning';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Serving and Planning' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    'tasks' => $on('tasks'),
    'rota' => $on('rota'),
    'service-plans' => $on('service-plans'),
    'resources' => $on('resources'),
    'attendance' => $on('attendance'),
    'worship' => $on('worship'),
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-clipboard-user me-2"></i>Serving and Planning</h1>
        <p class="text-secondary mb-0">Tasks, the duty roster and swaps, service plans, room booking, attendance and worship screens.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($show['tasks'] === true): ?><a href="#tasks" class="badge text-bg-secondary text-decoration-none">Tasks and reminders</a><?php endif; ?>
            <?php if ($show['rota'] === true): ?><a href="#rota" class="badge text-bg-secondary text-decoration-none">Duty roster and swaps</a><?php endif; ?>
            <?php if ($show['service-plans'] === true): ?><a href="#service-plans" class="badge text-bg-secondary text-decoration-none">Service plans (order of service)</a><?php endif; ?>
            <?php if ($show['resources'] === true): ?><a href="#resources" class="badge text-bg-secondary text-decoration-none">Booking rooms and equipment</a><?php endif; ?>
            <?php if ($show['attendance'] === true): ?><a href="#attendance" class="badge text-bg-secondary text-decoration-none">Attendance</a><?php endif; ?>
            <?php if ($show['worship'] === true): ?><a href="#worship" class="badge text-bg-secondary text-decoration-none">Worship screens</a><?php endif; ?>
        </div>
    </div>
</div>

<?php if ($show['tasks'] === true): ?>
<section id="tasks" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-list-check me-2 text-primary"></i>Tasks and reminders</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Your own to-do list. You can give yourself a reminder, repeat a task, and (where allowed) give a task to someone else.</p>
    <h3 class="h5 mt-4">How to add a task</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('tasks'), ENT_QUOTES, 'UTF-8'); ?>">Tasks</a> and use the "New Task" box</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Give it a title (required) and anything else you want</strong><p class="mb-0 small text-secondary">Priority is low, normal, high or urgent. Due date is the day it should be done. "Assign to" defaults to Myself.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Optionally set a Reminder date and time</strong><p class="mb-0 small text-secondary">The portal reminds you then, if you have task reminders switched on.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Optionally tick Recurring</strong><p class="mb-0 small text-secondary">Choose how often, "Repeat every" (for example every 2 weeks) and an end date. A task that repeats on the 31st falls on the last day of shorter months.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">5</span>
            <div><strong>Press Save</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to finish or change one</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Find it in "My Tasks"</strong><p class="mb-0 small text-secondary">"All Tasks" shows every task you may see.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press the tick (Complete) to finish it, or the pencil to edit</strong><p class="mb-0 small text-secondary">Finishing a recurring task creates the next one.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Task reminders</strong></div><div class="col-12 col-md-8">Switch on or off in <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/notifications'), ENT_QUOTES, 'UTF-8'); ?>">Notification preferences</a> under "Tasks &amp; Rota".</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>You can only edit tasks you are allowed to; otherwise you will see "You do not have permission to edit this task."</li>
        <li>Reminder times are on your organisation's clock.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['rota'] === true): ?>
<section id="rota" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-clipboard-user me-2 text-primary"></i>Duty roster and swaps</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Shows when you are on duty (welcome team, sound desk, children's church and so on) and lets you ask someone else to cover.</p>
    <h3 class="h5 mt-4">How to see your duties</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('rota'), ENT_QUOTES, 'UTF-8'); ?>">Duty Roster</a></strong><p class="mb-0 small text-secondary">"My upcoming duties" lists yours. "Full roster" shows everyone's for the coming weeks.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to ask for a swap</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Next to the duty press "Request swap"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Choose who to ask, or choose "Open swap - anyone can cover"</strong><p class="mb-0 small text-secondary">A named person sees your request on their own Duty Roster. An open request is shown to other members, and any of them can take it.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Add a message if you like and press "Send swap request"</strong><p class="mb-0 small text-secondary">Your duty does <strong>not</strong> move until somebody accepts.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>To cancel, find it under "Swap requests you made" and press Withdraw</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to answer a swap someone asked you</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Under "Swap requests for you" read the message</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press Accept or Decline, with an optional reply</strong><p class="mb-0 small text-secondary">If you accept, the duty becomes yours.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>For an open request, press "Take this duty"</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>E-mails about swaps and duty reminders</strong></div><div class="col-12 col-md-8">In <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/notifications'), ENT_QUOTES, 'UTF-8'); ?>">Notification preferences</a> under "Tasks &amp; Rota".</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>There is a limit on how many swap requests you can make in a day, and each request counts even if nobody is e-mailed.</li>
        <li>Only administrators add or edit the roster itself.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Your form had expired"</strong> - the page was open too long. Go back and try again.</li>
        <li><strong>You asked for a swap but nothing shows</strong> - open the Duty Roster before asking again; if the request is listed it was sent.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['service-plans'] === true): ?>
<section id="service-plans" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-list-ol me-2 text-primary"></i>Service plans (order of service)</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>The run-sheet for a service: who preaches, the readings, hymns, sound and video, welcome team and timings.</p>
    <h3 class="h5 mt-4">How to read or print one</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('service-plans'), ENT_QUOTES, 'UTF-8'); ?>">Service Plans</a> and press a plan</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press Print for a paper copy</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>People with permission create and edit plans; everybody else reads them.</li>
        <li>When the organisation publishes an order of service for the public, it has its own web page that anyone with the link can read.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['resources'] === true): ?>
<section id="resources" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-door-open me-2 text-primary"></i>Booking rooms and equipment</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Reserve a room, a piece of equipment or a vehicle, with a check so two bookings cannot overlap.</p>
    <h3 class="h5 mt-4">How to book</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('resources'), ENT_QUOTES, 'UTF-8'); ?>">Resource Booking</a> and press Book beside what you need</strong><p class="mb-0 small text-secondary">It shows how many people a room holds and whether approval is needed.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Pick the date, start time and end time, and say what it is for</strong><p class="mb-0 small text-secondary">Add a note if you like.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press "Request booking"</strong><p class="mb-0 small text-secondary">If it clashes with another booking (including any gap needed between bookings) you are told. If it needs approval it waits as pending until an administrator decides.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to see or cancel your bookings</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press "My bookings"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press Cancel beside one</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The end time must be after the start time.</li>
        <li>Times are on your organisation's clock.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['attendance'] === true): ?>
<section id="attendance" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-user-check me-2 text-primary"></i>Attendance</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Counting how many people came to each service. It is for the people who count; other people do not normally see it.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <p>You need to be given permission. If you do not see Attendance in your Apps menu, you do not need it.</p>
    <h3 class="h5 mt-4">How to record a count</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('attendance'), ENT_QUOTES, 'UTF-8'); ?>">Attendance</a> and press "Record Attendance"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Choose the service type, the date and (optionally) the time and event</strong><p class="mb-0 small text-secondary">Press "Copy from last" to start with the same group names as last time.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Enter headcounts by group, such as adults and children</strong><p class="mb-0 small text-secondary">At least a total is needed.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press Save</strong><p class="mb-0 small text-secondary">If the portal thinks you may be recording the same service twice it warns you, and you can still press "Record anyway".</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Reports and totals are for people given that permission.</li>
        <li>Only an administrator adds or changes service types.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['worship'] === true): ?>
<section id="worship" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-music me-2 text-primary"></i>Worship screens</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>For the team running the songs: a console to move through the order of service, and a separate screen for the projector.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Ask the person who runs worship to show you the console. You need the right access to use it.</li>
        <li>The projector screen has no controls: it follows the console.</li>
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
