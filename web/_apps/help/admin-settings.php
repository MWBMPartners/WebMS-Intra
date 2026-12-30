<?php
// Path: apps/help/admin-settings.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- How Settings Works
 * -----------------------------------------------------------------------------
 * Administrator guide: the Settings topic pages, search, the Advanced list, locked items, secrets, and "Who can change these?".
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

$pageTitle   = 'Help - How Settings Works';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'How Settings Works' => ''];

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
        <h1 class="mb-1"><i class="fa-solid fa-sliders me-2"></i>How Settings Works</h1>
        <p class="text-secondary mb-0">Finding a setting, changing it safely, and handing a page of Settings to somebody who is not an administrator.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#topics" class="badge text-bg-secondary text-decoration-none">The topic pages</a>
            <a href="#own-pages" class="badge text-bg-secondary text-decoration-none">Settings that have their own page</a>
            <a href="#locked" class="badge text-bg-secondary text-decoration-none">Locked items</a>
            <a href="#handing-out" class="badge text-bg-secondary text-decoration-none">Handing a page of Settings to somebody else</a>
            <a href="#advanced" class="badge text-bg-secondary text-decoration-none">Advanced: every setting</a>
        </div>
    </div>
</div>

<section id="topics" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-list-check me-2 text-primary"></i>The topic pages</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator. Somebody who has been handed a page can open that page only.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('settings'), ENT_QUOTES, 'UTF-8'); ?>">Settings</a> is where you answer questions about how the portal behaves. The settings are grouped under plain headings, and each one is a question ("May search engines such as Google list the portal?") with a switch, a choice, a number or a box to answer it.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Open Settings from the Admin menu or the top bar. The topics are listed down the left (on a phone, in a drop-down above the page). There is a search box at the top.</li>
    </ul>
    <h3 class="h5 mt-4">How to change a setting</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('settings'), ENT_QUOTES, 'UTF-8'); ?>">Settings</a> and choose a topic</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Find your question. Parts of the portal that are switched off do not appear</strong><p class="mb-0 small text-secondary">See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-apps'), ENT_QUOTES, 'UTF-8'); ?>">Apps</a> to switch a part on.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Answer it</strong><p class="mb-0 small text-secondary">A switch is on or off. A drop-down gives you a list. A number box says what the number counts (days, pence, requests) and refuses a number that is out of range. Read the small grey line under a question: it often says what a change will do.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Save" at the foot of the page</strong><p class="mb-0 small text-secondary">If something you typed is refused, the page says which question and why, and keeps everything else you typed.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to find a setting when you do not know where it is</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Type a word in the search box at the top of Settings, for example "password", and press Search</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press a result to go straight to that question</strong><p class="mb-0 small text-secondary">Search looks at the questions, their help lines and their names.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>If nothing matches, press "Search every setting in Advanced"</strong><p class="mb-0 small text-secondary">Advanced lists every setting the portal has, including ones with no topic page. It is for administrators.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Our church</strong></div><div class="col-12 col-md-8">How the portal presents itself: the year the copyright line starts from, hiding the "Powered by" line, how dates and times are written, the default language, and whether search engines and AI companies may read it. The church's name, address, country and currency are on their own pages (see below).</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>People and signing in</strong></div><div class="col-12 col-md-8">Password rules, how long a "forgot my password" link works, two-step sign-in for administrators, whether somebody new may get an account by signing in with Microsoft or Google, a message on the sign-in page, a welcome tour, and invitations. See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-sign-in'), ENT_QUOTES, 'UTF-8'); ?>">Sign-in</a>.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Calendar and rotas</strong></div><div class="col-12 col-md-8">Which view the calendar opens in, the "suggest an event" form, rota swaps and reminders, room bookings, venues you hire.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>E-mails and messages</strong></div><div class="col-12 col-md-8">Automatic reminders, task and birthday e-mails, prayer-request rules, text-message limits, approval e-mails.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Privacy</strong></div><div class="col-12 col-md-8">Whether people may ask to delete their account, the cookie notice, the e-mail address for data questions, and DBS check rules.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Apps</strong></div><div class="col-12 col-md-8">One section for each switched-on app, such as Expenses, Giving, Visitors, Small groups, Photos, Recordings, Equipment register, Forms, Worship, Reports and Leavers.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Advanced</strong></div><div class="col-12 col-md-8">Every setting in one list. See below.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Each section is a folded card; press its heading to open or close it.</li>
        <li>Changes made to settings on the portal's pages are kept: who, when, from what to what. Secret values are never shown. Upgrades, scheduled jobs and changes made with an API key are not listed, and a very large batch (a restored backup, say) is noted as one line. See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/audit'), ENT_QUOTES, 'UTF-8'); ?>">History, Changes made</a>, or press "History" beside a setting in Advanced. Changes to settings for the whole installation are shown to a global administrator only.</li>
        <li>Some questions are about the whole installation, others about just this organisation. If you can see a note "This organisation has its own answer", this organisation has chosen differently from the installation. A global administrator can tick "Use the same answer as the whole installation" to go back to following it.</li>
        <li>A setting with no topic page is not necessarily unimportant: it may live on its own screen (see the next section).</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"There is nothing to change here at the moment"</strong> - The part of the portal that section is about is switched off.</li>
        <li><strong>My change did not seem to do anything</strong> - Some date and time settings are followed only by some pages, and the help line under the question says so. Some people have their own choice, which comes first (for example their own language).</li>
    </ul>
</section>

<section id="own-pages" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-up-right-from-square me-2 text-primary"></i>Settings that have their own page</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Mostly any administrator; the ones that affect every organisation are for a global administrator only and say so on the page.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Some settings need more than a switch or a number, so they have a page of their own. The topic pages link to them, and each one says "Changed at ..." in Advanced.</p>
    <h3 class="h5 mt-4">Where to find them</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/organisation'), ENT_QUOTES, 'UTF-8'); ?>">Organisation address, country and currency</a></strong><p class="mb-0 small text-secondary">Postal address, country, currency, the notice on the sign-in page, the portal's web address and the support e-mail address. There are two support addresses: your organisation's own, and, for a global administrator only, one that every organisation without its own uses instead. Members see whichever applies on the Help page "Getting Support" and at the foot of e-mails.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/outside-services'), ENT_QUOTES, 'UTF-8'); ?>">Outside services</a></strong><p class="mb-0 small text-secondary">Which outside companies (for example a picture service) may be sent details about a member. See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-privacy'), ENT_QUOTES, 'UTF-8'); ?>">Privacy</a>.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/maintenance/retention'), ENT_QUOTES, 'UTF-8'); ?>">Retention</a></strong><p class="mb-0 small text-secondary">How long the activity log, error log and other records are kept. See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-privacy'), ENT_QUOTES, 'UTF-8'); ?>">Privacy</a>.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/giving-records'), ENT_QUOTES, 'UTF-8'); ?>">Giving records</a>, <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/attendance'), ENT_QUOTES, 'UTF-8'); ?>">Attendance</a> and <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/registrations'), ENT_QUOTES, 'UTF-8'); ?>">Registration retention</a></strong><p class="mb-0 small text-secondary">How long details are kept after an event or a gift.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">5</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/privacy-contact'), ENT_QUOTES, 'UTF-8'); ?>">Who is responsible for personal data</a></strong><p class="mb-0 small text-secondary">What your public Privacy page says.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">6</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/member-limits'), ENT_QUOTES, 'UTF-8'); ?>">Member limits</a></strong><p class="mb-0 small text-secondary">Limits such as the largest online gift and how many days a browser can stay signed in. An organisation may set a lower number than the installation allows, never a higher one.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">7</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/repeats'), ENT_QUOTES, 'UTF-8'); ?>">Repeating events</a></strong><p class="mb-0 small text-secondary">The most dates one repeating series may create in one go.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">8</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/sabbath'), ENT_QUOTES, 'UTF-8'); ?>">Sabbath quiet hours</a></strong><p class="mb-0 small text-secondary">Hold non-urgent e-mails and notifications during a weekly quiet window. For the whole installation, so a global administrator changes it.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">9</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/qr'), ENT_QUOTES, 'UTF-8'); ?>">QR codes</a></strong><p class="mb-0 small text-secondary">Whether the portal draws its own QR pictures or uses an outside tracking service. A global administrator only.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">10</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/transcription'), ENT_QUOTES, 'UTF-8'); ?>">Transcription</a></strong><p class="mb-0 small text-secondary">How recordings are turned into text.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">11</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/captcha'), ENT_QUOTES, 'UTF-8'); ?>">Robot check (captcha)</a></strong><p class="mb-0 small text-secondary">The checks that stop automatic form-filling by robots.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">12</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/calendar/holidays'), ENT_QUOTES, 'UTF-8'); ?>">Public holidays</a></strong><p class="mb-0 small text-secondary">Which nation's or country's public holidays appear in the calendar, where the list comes from, and who sees the days. The portal checks the source once a day. Reached from Outside calendars.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">13</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/geocoding'), ENT_QUOTES, 'UTF-8'); ?>">Geocoding, and the Ordnance Survey key</a></strong><p class="mb-0 small text-secondary">Where address look-ups go, and a place to keep an Ordnance Survey key (your own, or the installation's). A key is never shown again once saved. The UK government services page uses it for the Ordnance Survey postcode look-ups (see the UK Government Services guide).</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The pages marked "for the whole installation" change what happens in every organisation, not only yours, so only a global administrator can save them. You can usually still read what they say.</li>
    </ul>
</section>

<section id="locked" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-lock me-2 text-primary"></i>Locked items</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Not everyone can change everything. When you can see a part of Settings but not change it, it is shown with a padlock instead of being hidden, so you know it exists and why you cannot touch it.</p>
    <h3 class="h5 mt-4">What the padlocks mean</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>A question with a padlock and "Locked for you"</strong><p class="mb-0 small text-secondary">It is set for the whole installation by the person who runs it. You can read the answer, not change it. Ask a global administrator.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>A whole section with "Locked for you" in its heading</strong><p class="mb-0 small text-secondary">Every question in it is like that.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>A greyed topic in the left-hand menu, with a padlock</strong><p class="mb-0 small text-secondary">You were handed some pages of Settings but not this one ("Your role does not include this part of Settings. Ask an administrator if you need it."). Typing its address gives "access denied" too.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>"Not shown. A global administrator looks after this one."</strong><p class="mb-0 small text-secondary">A secret belonging to the whole installation, such as a key for another company's service.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The padlock is a courtesy so nobody opens a page expecting to change something. The real lock is on the server: it refuses the change even if somebody sends it by hand.</li>
    </ul>
</section>

<section id="handing-out" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-user-check me-2 text-primary"></i>Handing a page of Settings to somebody else</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Administrators only. Somebody who was handed a page can never hand it on.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>You do not have to make a person an administrator just so they can change, say, how the rota reminders work. You can hand them that one page.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Pages that can be handed out: <strong>Our church</strong>, <strong>Calendar and rotas</strong>, <strong>E-mails and messages</strong>, and the sections of the Apps page for <strong>Visitors</strong>, <strong>Small groups</strong>, <strong>Recordings</strong> and <strong>Worship</strong>. Passwords and signing in, Privacy and Advanced can never be handed out.</li>
        <li>Even on a page you hand out, only a short list of the safer questions can be changed by the person you hand it to. The card says which. Anything about money, how long things are kept, robot checks, who gets mail, or opening forms to people who are not signed in stays with administrators.</li>
    </ul>
    <h3 class="h5 mt-4">How to hand a page out</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open the topic page, for example "Calendar and rotas", and scroll to the foot: "Who can change these?"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Tick the roles whose holders should be able to change them, and/or add people by name</strong><p class="mb-0 small text-secondary">Choose somebody from the suggestions. Somebody who is not an active member here cannot be added.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press "Save access"</strong><p class="mb-0 small text-secondary">Administrators always keep access.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Tell them to open Settings</strong><p class="mb-0 small text-secondary">They see only the pages they were handed. They save their changes as this organisation's own answers.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to take it back</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Return to the same card, untick the role or press "Remove" beside the person, and press "Save access"</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The same list of doors is also on <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/roles'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Roles</a>, under "Who can open what", as "Change settings: Our church" and so on.</li>
        <li>If your installation has marked one of these as reserved, an organisation's administrator cannot change who holds it. A global administrator can.</li>
        <li>The whole-installation answers (a padlocked question) are never changed by somebody you hand a page to.</li>
    </ul>
</section>

<section id="advanced" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-screwdriver-wrench me-2 text-primary"></i>Advanced: every setting</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Administrators. Deleting a setting, and reading or changing a secret that belongs to the whole installation, is for a global administrator only.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Advanced is the full list of everything the portal remembers as a setting. Use it when you were told a setting by name, or the question is on no topic page. Most people never need it.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Changing a setting here changes what the portal does, immediately, without the safety checks a topic page adds. If you are not sure, leave it.</li>
    </ul>
    <h3 class="h5 mt-4">How to change a setting in Advanced</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open Settings and press "Advanced" (or press "Search every setting in Advanced" after a search)</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Find it in the list, press its edit button, change the value and press "Save Changes"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>To add a setting the portal has not got yet, press "Add Setting"</strong><p class="mb-0 small text-secondary">Use a name with dots (for example <code>site.name</code>). Tick "Sensitive (encrypt in database)" for a key or password.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to replace or remove a secret</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Find the setting marked with a padlock ("Stored encrypted. Never shown.")</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press its edit button and type the new value; the box always starts empty</strong><p class="mb-0 small text-secondary">Leave it empty to keep what is there. Tick "Remove the stored value" to remove it; whatever uses it stops working until you enter a new one.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>"Has no effect at present"</strong></div><div class="col-12 col-md-8">A setting nothing in the portal reads. Changing it does nothing.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>"Set, but needs entering again"</strong></div><div class="col-12 col-md-8">The stored secret is not protected with this installation's key. It still works, but type it in again so it is stored encrypted. If it came from another company's website, you can also make a new one there.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>"Changed at ..."</strong></div><div class="col-12 col-md-8">The setting is looked after on its own page. Advanced shows where, and does not let you change it here.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A secret is never shown on the page, and cannot be searched for. Search for its name.</li>
        <li>A banner at the top lists any secret needing re-entering. A secret that sign-in depends on is flagged as such.</li>
        <li>Several settings can never be deleted from here, such as how organisations are told apart or the portal's recorded version.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>I changed a setting and the portal stopped working</strong> - Change it back. If you cannot remember the old value, see <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/disaster-recovery'), ENT_QUOTES, 'UTF-8'); ?>">Disaster Recovery</a>.</li>
    </ul>
</section>

<div class="card mt-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="mb-1">Related guides</h6>
        <ul class="mb-2 small"><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-people-and-roles'), ENT_QUOTES, 'UTF-8'); ?>">People, Roles and Access</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-apps'), ENT_QUOTES, 'UTF-8'); ?>">Apps and Organisations</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-privacy'), ENT_QUOTES, 'UTF-8'); ?>">Privacy, Keeping Data and Erasure</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin#settings'), ENT_QUOTES, 'UTF-8'); ?>">Admin Guide: secret settings</a></li></ul>
        <p class="mb-0 small text-secondary">Still stuck? See <a href="<?php echo htmlspecialchars(Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a> and the <a href="<?php echo htmlspecialchars(Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</p>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
