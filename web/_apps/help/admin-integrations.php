<?php
// Path: apps/help/admin-integrations.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Connecting Other Services
 * -----------------------------------------------------------------------------
 * Administrator guide: every screen under Admin, Integrations, plus the e-mail templates, SMS and document links.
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

$pageTitle   = 'Help - Connecting Other Services';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'Connecting Other Services' => ''];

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
    'teams' => $on('teams'),
    'zoom' => $on('zoom'),
    'chat' => $on('chat-alerts'),
    'documents' => $on('documents'),
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-plug me-2"></i>Connecting Other Services</h1>
        <p class="text-secondary mb-0">E-mail, Microsoft Teams meetings, Zoom, chat alerts, links to SharePoint and Google Drive files, and UK government services.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#overview" class="badge text-bg-secondary text-decoration-none">Where everything is</a>
            <a href="#email" class="badge text-bg-secondary text-decoration-none">E-mail</a>
            <?php if ($show['teams'] === true): ?><a href="#teams" class="badge text-bg-secondary text-decoration-none">Microsoft Teams meetings</a><?php endif; ?>
            <?php if ($show['zoom'] === true): ?><a href="#zoom" class="badge text-bg-secondary text-decoration-none">Zoom</a><?php endif; ?>
            <?php if ($show['chat'] === true): ?><a href="#chat" class="badge text-bg-secondary text-decoration-none">Chat alerts (Teams, Slack, Google Chat)</a><?php endif; ?>
            <?php if ($show['documents'] === true): ?><a href="#links" class="badge text-bg-secondary text-decoration-none">Links to SharePoint, OneDrive and Google Drive files</a><?php endif; ?>
        </div>
    </div>
</div>

<section id="overview" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-map me-2 text-primary"></i>Where everything is</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations</a> is the page that tests each connection and links to each set-up page. A coloured "Configured" or "Incomplete" label shows whether the settings behind it are filled in. "Configured" does not prove it works: use the Send test or Test buttons.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A key or password you save here is stored scrambled and never shown again.</li>
        <li>Settings that apply to every organisation on the installation (for example the Microsoft and Google connection details, the mail route, Zoom and push keys) can be changed only by a global administrator. An organisation's own administrator can see the state of them.</li>
        <li>The bank holidays list, GOV.UK pages and Ordnance Survey postcode look-ups have their own page, <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/uk-services'), ENT_QUOTES, 'UTF-8'); ?>">UK government services</a>, and their own guide: <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/uk-services'), ENT_QUOTES, 'UTF-8'); ?>">UK Government Services</a>. Every one is off until an administrator of the organisation switches it on.</li>
        <li>An Adventist church can switch on the church's own organisation list (Admin, Integrations, Church list). See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/church-list'), ENT_QUOTES, 'UTF-8'); ?>">Adventist church list</a>.</li>
    </ul>
</section>

<section id="email" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-envelope me-2 text-primary"></i>E-mail</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator can see the state of e-mail. Sending a test, changing the route and letting mail past a failed certificate check are for a global administrator, because one mail route serves every organisation.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Password reset links, invitations, reminders and statements all go out as e-mail. If the portal cannot send, people do not get these, and the sign-in page's "forgot password" still says the link was sent, so that nobody can use it to find out who has an account.</p>
    <h3 class="h5 mt-4">How to check that e-mail works</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/email'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, E-mail</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Read the top of the page</strong><p class="mb-0 small text-secondary">It says which route e-mail is set to go through (Microsoft 365, Google or an SMTP mailbox), whether it is ready and what is still needed.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Use "Send test" and give an address you can open</strong><p class="mb-0 small text-secondary">A global administrator does this. "The mail server accepted the test message" is not the same as delivered: check it arrived, including the junk folder.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>If it failed, the page shows each step of the conversation with the mail server, and what the last line said</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to change what the e-mails say</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/email-templates'), ENT_QUOTES, 'UTF-8'); ?>">Admin, E-mail templates</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Open a template and change its subject and words</strong><p class="mb-0 small text-secondary">Words in double curly brackets are replaced when the e-mail is sent. The list under each template says which ones it understands. Use Preview to see it.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Changing a standard template makes your own copy for this organisation</strong><p class="mb-0 small text-secondary">Clearing it returns the template to the standard one.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A message that cannot be sent at once is kept in the mail queue and sent by the scheduled job. See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-safety'), ENT_QUOTES, 'UTF-8'); ?>">Keeping the Portal Safe</a> for scheduled jobs.</li>
        <li>If the mail server's security certificate is not accepted, no mail goes out and nothing is lost: messages wait and go by themselves once it passes. The page offers three deliberate ways past it, for a global administrator.</li>
        <li>The longer walk-throughs for SMTP and Microsoft 365 shared-mailbox sending are in the Admin Guide (links below).</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"This portal cannot send e-mail yet"</strong> - The page lists what is missing. Until it is fixed, set a new password for anybody who forgets theirs, on Admin, Users.</li>
        <li><strong>Messages are held</strong> - Look at the mail queue on the same page. A held message with a use-by time, such as a password reset, is never sent after that time.</li>
    </ul>
</section>

<?php if ($show['teams'] === true): ?>
<section id="teams" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-video me-2 text-primary"></i>Microsoft Teams meetings</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator for the set-up page. The Microsoft sign-in app must be done by whoever can change it in Microsoft Entra.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Lets the people who look after an event add a Microsoft Teams meeting to it from the event's own page. Members who can see the event then see a "Join on Teams" link.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Finish "Sign in with Microsoft" first (see <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-sign-in'), ENT_QUOTES, 'UTF-8'); ?>">Sign-in and Who Gets In</a>). Teams uses the same Microsoft app, and has no keys of its own.</li>
    </ul>
    <h3 class="h5 mt-4">How to set it up</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/teams'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, Microsoft Teams</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Add the return address shown to the Microsoft app</strong><p class="mb-0 small text-secondary">In Microsoft Entra: App registrations, your app, Authentication, and under Web add the address exactly as shown.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Add the permission</strong><p class="mb-0 small text-secondary">In the same app: API permissions, Add a permission, Microsoft Graph, Delegated permissions, and tick <code>OnlineMeetings.ReadWrite</code>. <code>User.Read</code> and <code>offline_access</code> are usually there already.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Optionally press "Grant admin consent"</strong><p class="mb-0 small text-secondary">This stops each person being asked to agree, and is needed by organisations that only let administrators approve apps.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">5</span>
            <div><strong>Check the app is on for this organisation</strong><p class="mb-0 small text-secondary">On <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/apps'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Apps</a>. The page shows ready or not yet for each step.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">6</span>
            <div><strong>Tell the people who run events to open My Account, Microsoft Teams, and press Connect</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Each person connects their own work or school Microsoft account once, and the meeting is made in their account. The page shows who has connected and how many meetings each has made. Each person disconnects themselves.</li>
        <li>Only an administrator, or someone listed as a coordinator of an event, can add a meeting to it.</li>
        <li>Only work or school accounts whose organisation allows Teams meetings can make one. If Microsoft refuses, the event page says so; the portal cannot see your Microsoft 365 rules to say why.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Not yet" beside a step</strong> - Do that step; the page rechecks each time you open it.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['zoom'] === true): ?>
<section id="zoom" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-video me-2 text-primary"></i>Zoom</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators for the credentials and connecting an organisation account. Any administrator can open the page.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Make Zoom meetings from calendar events, and link recordings back automatically.</p>
    <h3 class="h5 mt-4">How to set it up</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/zoom'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, Zoom</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type the Client ID, Client Secret and Webhook secret token from your Zoom app</strong><p class="mb-0 small text-secondary">The page shows the webhook address to give Zoom.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Choose the account mode</strong><p class="mb-0 small text-secondary">"Org-level" uses one Zoom account for everybody. "Per-user" lets each member connect their own.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Tick "Enable Zoom app" and press "Save credentials"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">5</span>
            <div><strong>For org-level, press "Connect Zoom account" and sign in to Zoom</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>"Disconnect" removes the connection. The list shows connected people and when the connection was last refreshed.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Configure Client ID + Secret above before connecting"</strong> - Save the credentials first, then connect.</li>
    </ul>
</section>
<?php endif; ?>

<section id="mailercloud" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-envelope-open-text me-2 text-primary"></i>Mailercloud (newsletter list)</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator, at <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/mailercloud'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, Mailercloud</a>. It ships switched off.</p>
    <p>Mailercloud is an online service for sending newsletters. If your organisation sends its newsletters from there, the portal can keep one Mailercloud list in step with the members who asked for the newsletter.</p>
    <ul>
        <li><strong>Who is added.</strong> Only members who <em>ticked</em> the newsletter choice on their notification preferences. A member who never made the choice is not sent. Only their e-mail address goes to Mailercloud: no name and no telephone number.</li>
        <li><strong>Who is taken off.</strong> A member who unticks the choice, leaves the organisation, changes their e-mail address (the old one is removed and the new one added), or has their details erased. Switching the page off takes everybody the portal added off the list. This happens at the next run of the mail job (the same scheduled address that sends waiting e-mail), a few dozen people at a time.</li>
        <li><strong>What it does not do.</strong> If somebody unsubscribes through the link in a Mailercloud newsletter, the portal is not told: they stay ticked in the portal until they untick it there. Changing the list identifier does not move people already added; remove them in Mailercloud if you change lists.</li>
        <li><strong>The key.</strong> Create it in Mailercloud under Settings, API. The portal keeps it scrambled and never shows it again. "Check the key" asks Mailercloud for the account's lists and changes nothing.</li>
        <li><strong>Sending the portal's own e-mail through Mailercloud</strong> is a separate thing, and uses the ordinary mail server route on the E-mail page: server <code>smtp-prod.mailrcld.com</code>, port 587, STARTTLS, with the user name and password from Mailercloud's Transactional settings.</li>
    </ul>
    <p class="small text-secondary">This was written from Mailercloud's published developer documentation. Nobody has yet tried it against a live Mailercloud account, so check it with a small test list first.</p>
</section>

<?php if ($show['chat'] === true): ?>
<section id="whatsapp" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-brands fa-whatsapp me-2 text-success"></i>WhatsApp (urgent team messages, and public messages)</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Team messages: any administrator, through Chat alerts. Public messages: any administrator can write one; whoever holds "Approve public WhatsApp messages" (shipped to the Announcement Approver role, and administrators) approves it.</p>
    <p><strong>WhatsApp does not let software post into an existing community, channel or broadcast list.</strong> That is why the portal does two different things.</p>
    <ul>
        <li><strong>Urgent messages to a small team.</strong> In Chat alerts choose "WhatsApp group (small team)". It uses WhatsApp's official business service, so you need a WhatsApp business account, a group created through that service (eight people at most), and an access token that may send messages. Paste <code>phone number ID|group ID|access token</code> as the address. Messages cost a small fee each and WhatsApp may ask you to approve message wording first. Only the same short fixed notices as other chat tools are sent, never names or anything a person typed.</li>
        <li><strong>Public messages for a community or channel.</strong> Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/whatsapp-public'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, Public WhatsApp messages</a>, write the message and send it for approval. A different person approves it (the writer cannot, unless the organisation switched that on). Only then is it shown ready to copy, and you paste it into WhatsApp yourself. The portal sends nothing.</li>
    </ul>
</section>

<section id="chat" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-bell me-2 text-primary"></i>Chat alerts (Teams, Slack, Google Chat)</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator, while the Chat alerts app is switched on (it ships off). Switch it on at Admin, Apps.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Post short notices in a channel of your team chat when something happens in the portal. A notice is a few fixed words, sometimes a number, and a link back to the portal. Names, titles, amounts and anything a person typed are never sent, and a prayer request is announced only as "a new prayer request was shared".</p>
    <h3 class="h5 mt-4">How to add a channel</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/chat-alerts'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, Chat alerts</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Step 1: in your chat tool make an "incoming webhook address"</strong><p class="mb-0 small text-secondary">The page has steps for Microsoft Teams (a "Workflows" flow that posts when a webhook request arrives), Slack (an app with Incoming Webhooks switched on) and Google Chat (a space webhook; Google Workspace accounts only). The address is a long secret: anyone who has it can post in that channel, so treat it like a password.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Step 2: give the channel a name, choose the chat tool, paste the address and tick the notices it should get</strong><p class="mb-0 small text-secondary">Only an address that really belongs to the chat tool you chose is accepted. Everything is off until you tick it.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Add channel", then "Send a test message"</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to change or remove a channel</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Under "Your channels" open "Change name, notices or address"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Change what you need and press "Save changes", or press "Delete this channel"</strong><p class="mb-0 small text-secondary">Leave the address empty to keep the saved one. Deleting here does not remove the address in your chat tool: remove it there too.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The saved address is never shown again; each channel shows only which chat service it points at and when it last sent.</li>
        <li>Notices are sent as the page finishes, so a slow chat tool never makes anybody wait. If the chat service could not be reached or was too slow, the notice is tried again a few times over the next hours (by the scheduled webhook retry job) and then dropped; a notice the chat service refuses is not retried.</li>
        <li>If the page says addresses cannot be saved safely, the server has no working key file: ask whoever looks after the server.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Switched off for this organisation"</strong> - Switch the app on at Admin, Apps.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['documents'] === true): ?>
<section id="links" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-link me-2 text-primary"></i>Links to SharePoint, OneDrive and Google Drive files</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Whoever can add documents.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A document in the library can be a link to a file or folder that lives in SharePoint, OneDrive or Google Drive, instead of an uploaded copy. People then open the real file.</p>
    <h3 class="h5 mt-4">How to add one</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open the documents area and choose to add a document</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Choose "Link to a file in SharePoint or Google Drive" and paste the share address</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Fill in the rest as for any document and save</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The portal never opens the address, never copies the file and never changes who can open it over there. A member's browser contacts Microsoft or Google only when they click the link.</li>
        <li>Who can see a linked document <strong>in the portal</strong> is exactly who could see an uploaded one. Seeing it in the portal does <strong>not</strong> give anyone access in SharePoint or Drive: the service decides that. If you want everyone to open it, share it there first.</li>
        <li>Only genuine share addresses are accepted: <code>https</code> addresses on <code>1drv.ms</code>, <code>onedrive.live.com</code>, <code>drive.google.com</code>, <code>docs.google.com</code> or a <code>&lt;name&gt;.sharepoint.com</code> address. Anything that only looks similar is refused.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>The address is refused</strong> - Copy the address again using the service's own "Share" or "Copy link" button.</li>
        <li><strong>People click it and are asked to sign in or told they have no access</strong> - Change the sharing over in SharePoint or Drive.</li>
    </ul>
</section>
<?php endif; ?>

<div class="card mt-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="mb-1">Related guides</h6>
        <ul class="mb-2 small"><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-sign-in'), ENT_QUOTES, 'UTF-8'); ?>">Sign-in and Who Gets In</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-safety'), ENT_QUOTES, 'UTF-8'); ?>">Keeping the Portal Safe</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin#smtp-mailbox'), ENT_QUOTES, 'UTF-8'); ?>">Admin Guide: sending e-mail through an SMTP mailbox</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin#ms365-shared-mailbox'), ENT_QUOTES, 'UTF-8'); ?>">Admin Guide: sending e-mail from a Microsoft 365 shared mailbox</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin#mail-queue'), ENT_QUOTES, 'UTF-8'); ?>">Admin Guide: the mail queue</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-api-and-alerts'), ENT_QUOTES, 'UTF-8'); ?>">API, Webhooks and Notifications</a></li></ul>
        <p class="mb-0 small text-secondary">Still stuck? See <a href="<?php echo htmlspecialchars(Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a> and the <a href="<?php echo htmlspecialchars(Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</p>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
