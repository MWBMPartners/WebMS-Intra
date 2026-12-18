<?php
// Path: apps/help/admin-apps.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Apps and Organisations
 * -----------------------------------------------------------------------------
 * Administrator guide: Admin, Apps (on/off, Core, Coming soon) and Admin, Organisations (add, edit, how organisations are told apart).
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

$pageTitle   = 'Help - Apps and Organisations';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'Apps and Organisations' => ''];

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
        <h1 class="mb-1"><i class="fa-solid fa-cubes me-2"></i>Apps and Organisations</h1>
        <p class="text-secondary mb-0">Switching parts of the portal on and off, and running more than one organisation on the same portal.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#apps" class="badge text-bg-secondary text-decoration-none">Switching apps on and off</a>
            <a href="#organisations" class="badge text-bg-secondary text-decoration-none">Organisations</a>
        </div>
    </div>
</div>

<section id="apps" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-toggle-on me-2 text-primary"></i>Switching apps on and off</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Looking is open to any administrator. Switching an app on or off is for a global administrator only, because it changes the portal for every organisation on it.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Each part of the portal (Calendar, Expenses, Giving, Prayer Requests and so on) is an app. A part that is off disappears from menus and from the Help Centre for everybody.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/apps'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Apps</a>. The apps are grouped by kind, and each card says what the app is for.</li>
        <li>An organisation's administrator who is not a global administrator sees the list with a note saying why there are no buttons.</li>
    </ul>
    <h3 class="h5 mt-4">How to switch an app on or off</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open Admin, Apps and find the app</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press "Enable" to switch it on, or "Disable" to switch it off</strong><p class="mb-0 small text-secondary">Disabling asks you to confirm: "Users will no longer be able to access this app."</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Check the message that appears at the top, for example "Giving enabled."</strong><p class="mb-0 small text-secondary">It applies at once, to every organisation on this portal.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>If the app has its own settings, open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('settings'), ENT_QUOTES, 'UTF-8'); ?>">Settings</a>, "Apps" to answer them</strong><p class="mb-0 small text-secondary">Some apps also need a connection set up first, such as a Zoom account.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Enabled</strong></div><div class="col-12 col-md-8">The app is on and people can use it.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Disabled</strong></div><div class="col-12 col-md-8">Switched off. Its data is still kept: switching it back on brings everything back.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Core</strong></div><div class="col-12 col-md-8">Always on and cannot be switched off. Core apps are the Admin area, signing in, the Dashboard and Help.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Coming soon</strong></div><div class="col-12 col-md-8">Not built yet. The card has a "Coming soon" label and a greyed "Not available yet" button; it cannot be switched on. At present this is Google Meet.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Organisation profile card</strong></div><div class="col-12 col-md-8">If an industry is set for your organisation, the list shows only apps meant for it. "Current" says what is set; change it in Settings.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Switching an app off does not delete what people entered.</li>
        <li>A guide for an app that is switched off disappears from the Help Centre, and its Settings section disappears too.</li>
        <li>Choosing apps is also a step on the dashboard's first-run checklist: it ticks itself when you switch something on or off.</li>
        <li>Some apps are about connections to other companies (for example Microsoft Teams, Zoom and Chat alerts). They also need their own set-up under <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations</a>. See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-integrations'), ENT_QUOTES, 'UTF-8'); ?>">Connecting other services</a>.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Only a global administrator can change it"</strong> - Ask whoever runs the installation. Apps are switched for every organisation at once, so one organisation's administrator cannot do it alone.</li>
        <li><strong>The app is on but its menu entry is missing</strong> - The person may not hold the role that opens it. See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-people-and-roles'), ENT_QUOTES, 'UTF-8'); ?>">People, Roles and Access</a>.</li>
    </ul>
</section>

<section id="organisations" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-building me-2 text-primary"></i>Organisations</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators only.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>One installation can serve several organisations, each with its own members, settings and records (for example a church and its school). Admin, Organisations is where they are created and described.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Most portals have just one organisation. You only need this section if you are adding another, or changing how an organisation is described.</li>
    </ul>
    <h3 class="h5 mt-4">How to add an organisation</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/sites'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Organisations</a> and press "New organisation"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type the organisation's name and a short key</strong><p class="mb-0 small text-secondary">The name is also the portal's name on the sign-in page and in e-mails, so you type it once. The key is a short fixed word such as <code>cambridge</code>: lower case, never changes.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Choose a colour, a time zone, and whether it is Active</strong><p class="mb-0 small text-secondary">Any colour works in light and dark mode: the portal picks white or dark words to go on it. The copyright name at the foot of every page is the organisation's name unless you type another.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Save"</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to change one</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press "Edit" on the organisation's card</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Change what you need and press "Save"</strong><p class="mb-0 small text-secondary">Under "Advanced" in the form you can give the small browser-tab icon (favicon).</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>To change logos, press "Logos" on the card</strong><p class="mb-0 small text-secondary">See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-branding'), ENT_QUOTES, 'UTF-8'); ?>">Branding and Logos</a>.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to choose how organisations are told apart</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/sites/setup'), ENT_QUOTES, 'UTF-8'); ?>">How organisations are told apart</a> from the Organisations page</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Choose one way and press "Save"</strong><p class="mb-0 small text-secondary">Until you add a second organisation this says there is nothing to tell apart. With "One organisation only" every address opens the default organisation.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Pick a quiet moment: it changes which organisation every address opens, straight away, for everybody, and signed-in people may have to sign in again or choose their organisation again</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Organisation name</strong></div><div class="col-12 col-md-8">Shown in the top bar, on the sign-in page, in e-mails.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Organisation key</strong></div><div class="col-12 col-md-8">A short fixed word used internally.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Own address</strong></div><div class="col-12 col-md-8">Only used when each organisation has its own web address. A plain host name, such as <code>cambridge.portal.example.org</code>, with no <code>https://</code>. No two organisations may share one.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Time zone</strong></div><div class="col-12 col-md-8">The organisation's own clock for events, reminders and reports. If none is chosen, UTC is used and outside calendars with no zone of their own are not imported until one is chosen.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Users</strong></div><div class="col-12 col-md-8">The Users button on a card lists the people who belong to that organisation.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>An organisation is Active or Inactive. Inactive ones are kept but nobody can use them.</li>
        <li>The time zone cannot be chosen until a global administrator has run the portal's pending upgrade at <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/upgrade'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Upgrade</a>; the page says so.</li>
        <li>People in one organisation do not see another organisation's people or records. A person can belong to more than one.</li>
        <li>The country and currency of the whole installation are on <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/organisation'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Settings, Organisation</a>, on the "whole installation" card.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>I cannot change the time zone</strong> - The upgrade is waiting. Run it, then choose the zone.</li>
        <li><strong>Someone cannot reach their organisation</strong> - Check that they belong to it (Users on its card) and that the organisation is Active.</li>
    </ul>
</section>

<div class="card mt-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="mb-1">Related guides</h6>
        <ul class="mb-2 small"><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-branding'), ENT_QUOTES, 'UTF-8'); ?>">Branding and Logos</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-people-and-roles'), ENT_QUOTES, 'UTF-8'); ?>">People, Roles and Access</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-settings'), ENT_QUOTES, 'UTF-8'); ?>">How Settings Works</a></li></ul>
        <p class="mb-0 small text-secondary">Still stuck? See <a href="<?php echo htmlspecialchars(Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a> and the <a href="<?php echo htmlspecialchars(Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</p>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
