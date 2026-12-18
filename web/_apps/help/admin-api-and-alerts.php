<?php
// Path: apps/help/admin-api-and-alerts.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- API, Webhooks and Notifications
 * -----------------------------------------------------------------------------
 * Administrator guide: the API, webhooks, push notifications, text messages and smaller connections.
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

$pageTitle   = 'Help - API, Webhooks and Notifications';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'API, Webhooks and Notifications' => ''];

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
    'apidocs' => $on('api-docs'),
    'sms' => $on('sms'),
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-code me-2"></i>API, Webhooks and Notifications</h1>
        <p class="text-secondary mb-0">API keys and the API documentation, webhooks, phone notifications, text messages and a few smaller connections.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($show['apidocs'] === true): ?><a href="#api" class="badge text-bg-secondary text-decoration-none">The API, its keys and its documentation</a><?php endif; ?>
            <a href="#webhooks" class="badge text-bg-secondary text-decoration-none">Webhooks: telling another program when something happens</a>
            <a href="#push" class="badge text-bg-secondary text-decoration-none">Phone and browser notifications</a>
            <?php if ($show['sms'] === true): ?><a href="#sms" class="badge text-bg-secondary text-decoration-none">Text messages</a><?php endif; ?>
            <a href="#others" class="badge text-bg-secondary text-decoration-none">Other connections</a>
        </div>
    </div>
</div>

<?php if ($show['apidocs'] === true): ?>
<section id="api" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-code me-2 text-primary"></i>The API, its keys and its documentation</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator for keys and the documentation. People you give the "API User" role can read the documentation too.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>The API lets another program, such as a website or a spreadsheet tool, read and change things in the portal without a person signing in. A key is the program's password.</p>
    <h3 class="h5 mt-4">How to make a key</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/api-keys'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, API keys</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type a name for the key and, if you like, an expiry date</strong><p class="mb-0 small text-secondary">Name it for the program that will use it.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Tick exactly what the key may do</strong><p class="mb-0 small text-secondary">Each box is a pair such as "events: read". A key with no boxes ticked fails every check until you edit it.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Mint key", then copy the key now</strong><p class="mb-0 small text-secondary">It is shown once. The portal stores only a scrambled form, so nobody can read it back later.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to retire a key</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Find it in the list: a key shows its state (Active, Expiring after a rotation, Expired, Revoked), when it was last used and from which address</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press "Revoke" to stop it at once, or "Rotate" to make a new one</strong><p class="mb-0 small text-secondary">A rotated key keeps working for a short grace period so the program can switch over. How long is a setting in Advanced (<code>api.keys.rotationGraceHours</code>).</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to let a developer read the documentation</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Give them the "API User" role on <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/users'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Users</a></strong><p class="mb-0 small text-secondary">It lets them open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('api-docs'), ENT_QUOTES, 'UTF-8'); ?>">the API documentation page</a>, a browsable guide with a "try it" screen.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Or give them a key and the address <code>/openapi.json</code></strong><p class="mb-0 small text-secondary">It describes every address and field. They send the key in an <code>Authorization: Bearer</code> header.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A key sees your events from outside calendars exactly as a signed-out visitor does. To stop one calendar being sent through keys, tick "Don't show via API" on that calendar. See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/calendar-imports'), ENT_QUOTES, 'UTF-8'); ?>">Outside Calendars</a>.</li>
        <li>The number of requests a key may make in a window of time is limited (settings <code>api.rateLimit.perKey.*</code> in Advanced).</li>
        <li>The two-step rule for administrators does not apply to keys, which are not a person signing in.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>A program gets "unauthorised"</strong> - The key may be revoked, expired, or lacks a scope for what it is asking. Edit its scopes, or make a new one.</li>
    </ul>
</section>
<?php endif; ?>

<section id="webhooks" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-satellite-dish me-2 text-primary"></i>Webhooks: telling another program when something happens</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator. The ports a webhook may use and a number of settings that apply to every organisation are for a global administrator.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A webhook sends a short, signed message to an address you choose whenever something you subscribed to happens in the portal.</p>
    <h3 class="h5 mt-4">How to add one</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/webhooks'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, Webhooks</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type a name and the address to send to</strong><p class="mb-0 small text-secondary">Addresses on a private or internal network are always refused.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Say which events: a list of <code>app.action</code> names separated by commas, or <code>all</code></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Leave "Active immediately" ticked and press "Create webhook"</strong><p class="mb-0 small text-secondary">The signing secret is shown once. The other program uses it to check that a message really came from the portal.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>How long payloads are kept</strong></div><div class="col-12 col-md-8">A message can hold someone's name or address. After this many days the portal empties the payload but keeps the record of the delivery. Messages still waiting or being retried are never emptied. The installation sets the longest; an organisation may choose less.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>"Recent deliveries" shows each attempt, the answer received and why one is queued.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>Nothing arrives</strong> - Look at recent deliveries for the answer the other program gave. Check the address is public and uses an allowed port.</li>
    </ul>
</section>

<section id="push" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-mobile-screen-button me-2 text-primary"></i>Phone and browser notifications</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators set it up. Any administrator can see how many devices have signed up.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Lets the portal send "we are live" and service-reminder notifications to people's phones and browsers, with no outside account needed.</p>
    <h3 class="h5 mt-4">How to switch it on</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/push'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, Push</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press "Generate new key pair"</strong><p class="mb-0 small text-secondary">One click. You can also import one you already have.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Type a contact (a <code>mailto:</code> or <code>https:</code> address) and tick "Enable Web Push", then save</strong><p class="mb-0 small text-secondary">The contact is how a push service can reach you if something misbehaves.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Send test notification to my devices"</strong><p class="mb-0 small text-secondary">First switch notifications on for yourself on the device at My Account, Notifications.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The page shows counts only: devices signed up for each kind of notice, and ones removed because they stopped working. It never lists addresses or keys.</li>
        <li>A stale "we are live" notice is not worth delivering late, so it has a short life (15 minutes by default).</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Inert"</strong> - It is not set up or not switched on yet.</li>
    </ul>
</section>

<?php if ($show['sms'] === true): ?>
<section id="sms" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-comment-sms me-2 text-primary"></i>Text messages</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator for the page; a global administrator for the provider keys.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Send text messages, such as a broadcast to members, through a provider you have an account with.</p>
    <h3 class="h5 mt-4">How to set it up and send</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/sms'), ENT_QUOTES, 'UTF-8'); ?>">Admin, SMS</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Choose the provider (Twilio, MessageBird or AWS SNS), fill in its keys and the number to send from, and set a daily cap</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Tick "Enable SMS" and press Save</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Use "Compose broadcast" to write and send a message</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The page shows how many were sent today against the cap, and this month's spend.</li>
        <li>Quiet hours can hold non-urgent texts (see Sabbath quiet hours on <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-settings'), ENT_QUOTES, 'UTF-8'); ?>">How Settings Works</a>). Critical alerts are not held.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>Texts are not going</strong> - Check the provider keys and that SMS is switched on. The recent messages list shows each result.</li>
    </ul>
</section>
<?php endif; ?>

<section id="others" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-puzzle-piece me-2 text-primary"></i>Other connections</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Smaller connections, each on its own page under Admin, Integrations. They are all optional.</p>
    <h3 class="h5 mt-4">What each one is</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/geocoding'), ENT_QUOTES, 'UTF-8'); ?>">Geocoding</a></strong><p class="mb-0 small text-secondary">Finds the map position for an address. If you give a Google key it is asked first; otherwise (or if Google has no answer) OpenStreetMap is asked. Answers are kept so the same address is looked up once.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/what3words'), ENT_QUOTES, 'UTF-8'); ?>">what3words</a></strong><p class="mb-0 small text-secondary">Typing a what3words address always works. The key only adds checking, conversion to map positions and suggestions as people type.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/cloudflare-stream'), ENT_QUOTES, 'UTF-8'); ?>">Cloudflare Stream</a></strong><p class="mb-0 small text-secondary">Video playback on an event's Team Hub. Pasted YouTube and Vimeo links need nothing here; Cloudflare videos that require a signed address need the signing key.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/monitoring'), ENT_QUOTES, 'UTF-8'); ?>">Error monitoring</a></strong><p class="mb-0 small text-secondary">Forwards errors to Sentry or GlitchTip, so they are caught even when the portal's own database is unreachable. Nothing is sent while the address (DSN) box is empty.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">5</span>
            <div><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/ai-assist'), ENT_QUOTES, 'UTF-8'); ?>">AI Assist</a></strong><p class="mb-0 small text-secondary">You can put in a provider key, but nothing in the portal asks for a suggestion yet, so nothing will use it. The page says so.</p></div>
        </div>
    </div>
</section>

<div class="card mt-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="mb-1">Related guides</h6>
        <ul class="mb-2 small"><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-integrations'), ENT_QUOTES, 'UTF-8'); ?>">Connecting Other Services</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-sign-in'), ENT_QUOTES, 'UTF-8'); ?>">Sign-in and Who Gets In</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-safety'), ENT_QUOTES, 'UTF-8'); ?>">Keeping the Portal Safe</a></li></ul>
        <p class="mb-0 small text-secondary">Still stuck? See <a href="<?php echo htmlspecialchars(Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a> and the <a href="<?php echo htmlspecialchars(Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</p>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
