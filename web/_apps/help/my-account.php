<?php
// Path: apps/help/my-account.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- My Account
 * -----------------------------------------------------------------------------
 * Everything an everyday user can change about their own account and experience.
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

$pageTitle   = 'Help - My Account';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'My Account' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    'profile' => true,
    'notifications' => true,
    'outside' => true,
    'translation-pref' => $on('translation'),
    'text-messages' => $on('sms'),
    'your-data' => true,
    'merge' => true,
    'my-records' => true,
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-user-gear me-2"></i>My Account</h1>
        <p class="text-secondary mb-0">Your profile, language, password, notifications, privacy choices and personal data.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($show['profile'] === true): ?><a href="#profile" class="badge text-bg-secondary text-decoration-none">Your profile, language and password</a><?php endif; ?>
            <?php if ($show['notifications'] === true): ?><a href="#notifications" class="badge text-bg-secondary text-decoration-none">Notification preferences</a><?php endif; ?>
            <?php if ($show['outside'] === true): ?><a href="#outside" class="badge text-bg-secondary text-decoration-none">Outside services (pictures and maps)</a><?php endif; ?>
            <?php if ($show['translation-pref'] === true): ?><a href="#translation-pref" class="badge text-bg-secondary text-decoration-none">Translating things you read</a><?php endif; ?>
            <?php if ($show['text-messages'] === true): ?><a href="#text-messages" class="badge text-bg-secondary text-decoration-none">Text messages</a><?php endif; ?>
            <?php if ($show['your-data'] === true): ?><a href="#your-data" class="badge text-bg-secondary text-decoration-none">Your data: seeing it, downloading it, asking for it to be erased</a><?php endif; ?>
            <?php if ($show['merge'] === true): ?><a href="#merge" class="badge text-bg-secondary text-decoration-none">Merging two accounts</a><?php endif; ?>
            <?php if ($show['my-records'] === true): ?><a href="#my-records" class="badge text-bg-secondary text-decoration-none">Other personal pages</a><?php endif; ?>
        </div>
    </div>
</div>

<?php if ($show['profile'] === true): ?>
<section id="profile" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-user-gear me-2 text-primary"></i>Your profile, language and password</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Your Account page is where you keep your own details up to date. Open it from the menu under your name (top right), "My account".</p>
    <h3 class="h5 mt-4">How to change your name, e-mail, phone or language</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open My account</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Change the boxes under "Profile Information"</strong><p class="mb-0 small text-secondary">Full name and e-mail address are needed. Phone number is optional. Your e-mail address must not already be used by another account.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Choose a language</strong><p class="mb-0 small text-secondary">The list shows each language and, where it is only partly translated, how much. "Follow my browser" means the portal uses your browser's language. Your choice follows you to every device. The globe menu at the top of every page changes the same thing.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press Save Changes</strong></div>
        </div>
    </div>
    <p class="small text-secondary">Two-step sign-in (a code from an app on your phone) is also managed on this page. Each code works once. To switch it off you type your password; if your account has no password, sign in again first and type a code from your app.</p>
    <h3 class="h5 mt-4">How to change your password</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Under "Change Password", type your current password</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type the new one twice</strong><p class="mb-0 small text-secondary">The page lists what a good password needs.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press Update Password</strong><p class="mb-0 small text-secondary">You are signed out on every other browser and device, which is a good thing if you suspect someone else knew the old one.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">Your photo</h3>
    <p>Under "Your photo" on My account, choose a JPEG, PNG or WebP picture, choose "Who can see it?" and press Upload photo. A new photo starts as "Only me", so choose "Other members" if you want others to see it.</p>
    <ul class="mb-3">
        <li>Hidden details, such as where the picture was taken, are removed before it is saved. A picture they cannot be removed from is refused.</li>
        <li>The photo is made smaller before it is saved (512 pixels on its longest side). If the server cannot do that, choose a smaller picture.</li>
        <li>"Only me" still lets administrators of your organisation see it. An administrator of your organisation can remove it; if you belong to more than one organisation, only a global administrator can. Nobody but you can add or change it.</li>
        <li>"Other members" means signed-in members of an organisation you belong to. If your name is hidden in the Member Directory, they do not see your photo.</li>
        <li>To hide it, change "Who can see it" and press Save choice. To take it away, press Remove photo.</li>
        <li>It is in "Download a copy" of your data, and is deleted if your account is erased. The portal's database backups do not include photo files.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Profile picture</strong></div><div class="col-12 col-md-8">Your own photo if you have added one (see "Your photo" above). Pictures fetched from an outside company are controlled in "Outside services" below.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Browsers that stay signed in</strong></div><div class="col-12 col-md-8">Lists every browser you ticked "Stay signed in" on, with when it was last used. Press "Sign out everywhere else" to end every other browser you are signed in on, and every kept sign-in as well, this browser's included: this browser stays signed in until you close it, and then asks for your sign-in again. Nobody else, an administrator included, can see anything that would let them use one.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Linked accounts</strong></div><div class="col-12 col-md-8">If you sign in with Microsoft 365 or Google, they are listed. You can link one or unlink it, as long as another way of signing in remains.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Account information</strong></div><div class="col-12 col-md-8">Shows when your account was created, when you last signed in, and your roles. You cannot edit roles: an administrator does that.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"That email address is already in use"</strong> - another account has it. If both accounts are yours, an administrator can offer to join them (see "Merging two accounts").</li>
        <li><strong>"Current password is incorrect"</strong> - try again, or sign out and use "Forgot password".</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['notifications'] === true): ?>
<section id="notifications" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-bell me-2 text-primary"></i>Notification preferences</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Choose what the portal tells you about, and how. Open My account, then "Notification preferences" under "Your data &amp; privacy".</p>
    <h3 class="h5 mt-4">How to change them</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/notifications'), ENT_QUOTES, 'UTF-8'); ?>">Notification preferences</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Switch things on or off and press "Save preferences"</strong><p class="mb-0 small text-secondary">Nothing changes until you press Save.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Events and calendar</strong></div><div class="col-12 col-md-8">Reminders before events you said you are going to. Only things you replied "going" to are included.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Expenses</strong></div><div class="col-12 col-md-8">An e-mail confirming that an expense claim you sent has arrived, where your organisation has expense e-mails switched on.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Giving</strong></div><div class="col-12 col-md-8">Whether your yearly giving statement is e-mailed to you as a PDF.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Tasks and rota</strong></div><div class="col-12 col-md-8">A reminder when a task of yours is due; a reminder before duties you are rostered on; and e-mails about duty swaps (when someone asks you to take a duty, posts an open request, or answers a request you made).</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Push notifications</strong></div><div class="col-12 col-md-8">Short messages on your phone or computer when a livestream starts or before a service you are going to. Choosing them here says what you want; each device must also be allowed once ("enable notifications on this device") in your browser.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Approvals</strong></div><div class="col-12 col-md-8">Be told when something is waiting for your decision, or when a request you made is approved or turned down.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Newsletter</strong></div><div class="col-12 col-md-8">Receive newsletters from the portal. Every newsletter also has an unsubscribe link at the bottom that works without signing in.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Quiet hours (Sabbath)</strong></div><div class="col-12 col-md-8">Three choices: use the portal default (recommended), always keep quiet hours for me, or do not apply quiet hours to me. Quiet hours apply to text messages: ones that are not urgent are held and sent afterwards. E-mail is never held. Urgent things (critical alerts, emergencies, the code that confirms your phone number) are always sent at once.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>You only see switches for things your organisation uses.</li>
        <li>Text messages need a verified mobile number. See "Text messages" below, if shown.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>A notification never arrives</strong> - check the switch is on, then check your spam folder for e-mail, and your browser's permission for push messages.</li>
        <li><strong>"This page was out of date"</strong> - the page changed while it was open. Check your choices and press Save again.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['outside'] === true): ?>
<section id="outside" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-globe me-2 text-primary"></i>Outside services (pictures and maps)</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Some pictures, such as a profile photo from Gravatar or a map of a home from OpenStreetMap, come from another company. Fetching one tells that company something about you. Nothing like this is fetched unless it is switched on, and you can always switch it off for yourself.</p>
    <h3 class="h5 mt-4">How to choose</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open My account and press "Outside services"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>For each service pick On, Off or "Follow my organisations"</strong><p class="mb-0 small text-secondary">You can switch one on only where your organisations allow it. If you belong to several, the strictest decides.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press Save</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Maps of a member's home need both people to agree: it is drawn only if the owner has switched maps on and you have not switched them off.</li>
        <li>If the portal cannot read the settings, every outside service stays off until it can.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['translation-pref'] === true): ?>
<section id="translation-pref" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-language me-2 text-primary"></i>Translating things you read</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>If your organisation allows it, a Translate button appears on announcements and project pages. You decide whether to use it.</p>
    <h3 class="h5 mt-4">How to switch it on</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open your translation preferences</strong><p class="mb-0 small text-secondary">Your Account page has a link, or go to <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/translation'), ENT_QUOTES, 'UTF-8'); ?>">Translation preferences</a>.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Tick the box and press Save</strong><p class="mb-0 small text-secondary">Text is sent to an outside translation company only when you press the button, never before.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The original always stays above the translation.</li>
        <li>Prayer requests are never translated, because they are someone's own words.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['text-messages'] === true): ?>
<section id="text-messages" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-comment-sms me-2 text-primary"></i>Text messages</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Receive important alerts as texts.</p>
    <h3 class="h5 mt-4">How to set it up</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/sms'), ENT_QUOTES, 'UTF-8'); ?>">SMS notifications</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type your mobile number and press "Send verification code"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Type the 6-digit code you receive and press Verify</strong><p class="mb-0 small text-secondary">Until you verify, no texts are sent.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Choose the kinds of text you want and press Save</strong><p class="mb-0 small text-secondary">Critical alerts and emergencies are always sent at once; the rest wait if you are in quiet hours.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Could not send verification code"</strong> - texting may not be switched on yet. Ask your administrator.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['your-data'] === true): ?>
<section id="your-data" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-user-shield me-2 text-primary"></i>Your data: seeing it, downloading it, asking for it to be erased</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>You have the right to see what the portal holds about you, to take a copy, and to ask for it to be erased.</p>
    <h3 class="h5 mt-4">How to see what is held about you</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/my-data'), ENT_QUOTES, 'UTF-8'); ?>">My data</a></strong><p class="mb-0 small text-secondary">It lists each kind of record with a count, including records that carry your name as the person who made them.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to download a copy</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>On My data press "Download as JSON", or on your Account page "Download my data (JSON)"</strong><p class="mb-0 small text-secondary">It is a file you can keep or hand to another service. It is plain text with labels.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to ask for your account to be deleted</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open your Account page and press "Delete my account" (or press "Request erasure" on My data)</strong><p class="mb-0 small text-secondary">Download your data first if you want a copy.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Read what will be erased and what is kept</strong><p class="mb-0 small text-secondary">Some records other people rely on stay, with your name or account number taken off. Some, such as tax records for gifts or safeguarding records you made as a worker, may keep your name because the law or the organisation's duties require it. The page lists them.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Type DELETE MY ACCOUNT and press the button</strong><p class="mb-0 small text-secondary">Some portals ask you to confirm by a link sent to your e-mail instead.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>This sends a <strong>request</strong>. An administrator reviews and carries it out within one month. Until then your account works as normal.</li>
        <li>Once carried out it cannot be undone and you cannot sign in again.</li>
        <li>My data shows the request and whether it is still waiting.</li>
        <li>Erasure can be switched off on a portal; if so the page says so.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Your request could not be recorded"</strong> - nothing was changed. Try again; if it keeps happening, tell an administrator.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['merge'] === true): ?>
<section id="merge" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-code-merge me-2 text-primary"></i>Merging two accounts</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>If an administrator thinks two accounts are both yours, the portal can join them into one. Nothing happens unless you agree.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>You see a "Merge my accounts" notice on your Account page when one is proposed.</li>
        <li>To prove both accounts are yours you agree twice: once from each, in the same browser, signing in to each shortly before (within five minutes of each agreement). The second agreement must come within 30 minutes of the first.</li>
        <li>You can only agree 7 days after the notice, so you have time to cancel it if it was not you.</li>
        <li>It cannot be undone. Only agree if both accounts are yours. If you did not expect it, cancel and tell an administrator.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['my-records'] === true): ?>
<section id="my-records" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-folder-open me-2 text-primary"></i>Other personal pages</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A few pages about you appear in your menus only if your organisation uses that part of the portal.</p>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/my-volunteering'), ENT_QUOTES, 'UTF-8'); ?>">My volunteering</a></strong></div><div class="col-12 col-md-8">Events you are rostered on: your role, your team and shared documents.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/my-prayer-list'), ENT_QUOTES, 'UTF-8'); ?>">My prayer list</a></strong></div><div class="col-12 col-md-8">Prayer requests assigned to you to pray for, with a private note only you can see.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>My safeguarding record</strong></div><div class="col-12 col-md-8">Your own record of checks (for example DBS) with dates and renewal warnings, if the organisation records them for you. It is for you to read: only an administrator can change it.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/payment-methods'), ENT_QUOTES, 'UTF-8'); ?>">Payment methods</a> and <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/recurring'), ENT_QUOTES, 'UTF-8'); ?>">Recurring payments</a></strong></div><div class="col-12 col-md-8">Cards saved for later giving are kept only by the payment company, never by the portal. To stop a recurring payment, contact your treasurer.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account/offline-queue'), ENT_QUOTES, 'UTF-8'); ?>">Offline queue</a></strong></div><div class="col-12 col-md-8">Forms you sent while offline, waiting to be sent. See "Phone and Offline".</div></div>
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
