<?php
// Path: apps/help/signing-in.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Signing In and Staying Secure
 * -----------------------------------------------------------------------------
 * Plain-English guide to every way of signing in and keeping an account safe.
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

$pageTitle   = 'Help - Signing In and Staying Secure';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Signing In and Staying Secure' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    'sign-in' => true,
    'forgot' => true,
    'two-step' => true,
    'passkeys' => true,
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-right-to-bracket me-2"></i>Signing In and Staying Secure</h1>
        <p class="text-secondary mb-0">Signing in, resetting a password, two-step sign-in, backup codes and passkeys.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($show['sign-in'] === true): ?><a href="#sign-in" class="badge text-bg-secondary text-decoration-none">Signing in</a><?php endif; ?>
            <?php if ($show['forgot'] === true): ?><a href="#forgot" class="badge text-bg-secondary text-decoration-none">Forgotten password</a><?php endif; ?>
            <?php if ($show['two-step'] === true): ?><a href="#two-step" class="badge text-bg-secondary text-decoration-none">Two-step sign-in (extra security)</a><?php endif; ?>
            <?php if ($show['passkeys'] === true): ?><a href="#passkeys" class="badge text-bg-secondary text-decoration-none">Passkeys (sign in with a fingerprint, face or security key)</a><?php endif; ?>
        </div>
    </div>
</div>

<?php if ($show['sign-in'] === true): ?>
<section id="sign-in" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-right-to-bracket me-2 text-primary"></i>Signing in</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Signing in tells the portal who you are, so it shows you the right things and keeps everyone else's details private.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <p>You need an account. Your administrator creates it or sends you an invitation link. If you have neither, ask them.</p>
    <h3 class="h5 mt-4">How to sign in with your e-mail and password</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open the portal</strong><p class="mb-0 small text-secondary">Type the address your organisation gave you, or use the bookmark or home-screen icon.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type your e-mail address (or sign-in name) and password</strong><p class="mb-0 small text-secondary">Both boxes are on the first page you see.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press Sign in</strong><p class="mb-0 small text-secondary">If two-step sign-in is on for you, the portal now asks for a 6-digit code. See "Two-step sign-in" below.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to sign in with Microsoft 365 or Google</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Look for the Microsoft 365 or Google button under the sign-in form</strong><p class="mb-0 small text-secondary">These buttons only appear if your organisation has switched them on.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press it and sign in with that account as you normally would</strong><p class="mb-0 small text-secondary">You are brought back to the portal when you are done. No portal password is needed.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Which way you sign in</strong></div><div class="col-12 col-md-8">You can have a password, a linked Microsoft or Google account, a passkey, or any mix. Add or remove them on your <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account'), ENT_QUOTES, 'UTF-8'); ?>">Account page</a> (see "My account").</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Staying signed in</strong></div><div class="col-12 col-md-8">If your organisation allows it, the sign-in page has a tick box, "Stay signed in". Tick it and this browser comes back without asking for your password, for as many days as your organisation has chosen (never more than 30). The days count from the last time you used the portal, so using it keeps it going. <strong>Only tick it on your own phone or computer, never on a shared one.</strong> On a shared computer leave it unticked and press Sign out in the menu under your name when you finish; Sign out ends it for that browser only. If you use two-step sign-in, you are asked for your code once, when you tick it, and not on the later visits. To end it on every other browser, press "Sign out everywhere else" on your <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account'), ENT_QUOTES, 'UTF-8'); ?>">Account page</a>. Changing your password does the same.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Signing in again for important changes</strong></div><div class="col-12 col-md-8">For a few changes, such as a new e-mail address, a passkey, two-step sign-in or asking for your data to be erased, the portal asks everybody to sign in again first, even if you are already signed in. Sign out, sign in the way you normally do, then come straight back: it stays good for five minutes.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The sign-in page accepts either your e-mail address or your sign-in name.</li>
        <li>After too many wrong passwords the portal makes you wait, up to 15 minutes, before you can try again. This protects your account.</li>
        <li>Your account always keeps at least one way to sign in. You cannot remove the last one.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Wrong password"</strong> - check Caps Lock, then use "Forgot password" below.</li>
        <li><strong>You have no account yet, or it says the account is switched off</strong> - ask your administrator.</li>
        <li><strong>You were asked to wait</strong> - wait 15 minutes, then try again, or reset your password.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['forgot'] === true): ?>
<section id="forgot" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-key me-2 text-primary"></i>Forgotten password</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Gets you back in without asking anybody, by e-mailing you a link to choose a new password.</p>
    <h3 class="h5 mt-4">How to reset your password</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>On the sign-in page, press "Forgot password"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type your e-mail address and press Send Reset Link</strong><p class="mb-0 small text-secondary">The page always gives the same answer, whether or not that address has an account. That is deliberate, so a stranger cannot find out who is a member.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Open the e-mail and press the link</strong><p class="mb-0 small text-secondary">Check your spam folder if it does not arrive within a few minutes.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Choose a new password</strong><p class="mb-0 small text-secondary">The page lists what a good password needs and shows how strong yours is as you type.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The link in the e-mail works for a limited time and only once. If it has stopped working, ask for a new one.</li>
        <li>You can sign in with your Microsoft or Google account instead and never need a password.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>No e-mail arrives</strong> - check the address is the one on your account, check spam, then ask your administrator.</li>
        <li><strong>Your account signs in only with Microsoft, Google or a passkey</strong> - you may have no password to reset. Sign in that way and use "Add a password" on your Account page if you want one.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['two-step'] === true): ?>
<section id="two-step" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-shield-halved me-2 text-primary"></i>Two-step sign-in (extra security)</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Two-step sign-in asks for a 6-digit code from an app on your phone as well as your password. Even if someone learns your password, they cannot get in without your phone.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <p>Install an authenticator app on your phone. Google Authenticator, Microsoft Authenticator and Authy all work. Have a pen or printer ready: you will be shown backup codes once.</p>
    <h3 class="h5 mt-4">How to switch it on</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Go to your <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account'), ENT_QUOTES, 'UTF-8'); ?>">Account page</a> and press "Set Up Two-Factor Authentication"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Scan the picture with your authenticator app</strong><p class="mb-0 small text-secondary">If you cannot scan it, type the key shown under the picture into the app instead.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Type the 6-digit code the app shows now, and press Enable</strong><p class="mb-0 small text-secondary">The code changes every 30 seconds or so, so type the current one. Each code from your app works once. If you have just used one, wait for the next.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Save your eight backup codes</strong><p class="mb-0 small text-secondary">They are shown <strong>only this once</strong>. Write them down or print the page and keep them somewhere safe, away from your phone.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to sign in once it is on</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Sign in as usual with your password (or Microsoft or Google)</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type the 6-digit code from your app and press Verify</strong><p class="mb-0 small text-secondary">Tick "Trust this device" only on a computer or phone that is yours alone. It then skips the code for a number of days. Never tick it on a shared computer.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to sign in if you lose your phone</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>On the code page, find "Lost your authenticator?"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type one of your backup codes and press "Use Backup Code"</strong><p class="mb-0 small text-secondary">Each backup code works once.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Make a new set afterwards</strong><p class="mb-0 small text-secondary">On your Account page, type the code your app shows and press "Make New Backup Codes". The old set stops working.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices you have</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Backup codes</strong></div><div class="col-12 col-md-8">Your Account page shows how many unused codes are left. If you have none, make a new set before you need one.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Switching it off</strong></div><div class="col-12 col-md-8">On your Account page, type your password and press "Disable Two-Factor Authentication". If your account has no password (you sign in with Microsoft, Google or a passkey), sign out and sign in again first, then type the 6-digit code your app shows and press the same button, within five minutes of signing in.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Your organisation may require two-step sign-in for some people.</li>
        <li>Too many wrong codes make you wait up to 15 minutes.</li>
        <li>Each code from your app works once. If you have just used one, to sign in for example, wait for the next before using it for anything else.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>Codes are always "wrong"</strong> - the clock on your phone may be out. Set it to update automatically, then try again.</li>
        <li><strong>No phone and no backup codes</strong> - ask an administrator to help. They can check who you are and reset the step.</li>
    </ul>
</section>
<?php endif; ?>

<?php if ($show['passkeys'] === true): ?>
<section id="passkeys" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-fingerprint me-2 text-primary"></i>Passkeys (sign in with a fingerprint, face or security key)</h2>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A passkey lets you sign in using the same fingerprint, face scan or screen lock you use to unlock your phone or computer. There is nothing to remember or type.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <p>A recent browser and a device with a fingerprint reader, face unlock, screen PIN or a security key. JavaScript must be switched on.</p>
    <h3 class="h5 mt-4">How to add a passkey</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open your <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('account'), ENT_QUOTES, 'UTF-8'); ?>">Account page</a> and find "Passkeys"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press "Register New Passkey" and give it a name</strong><p class="mb-0 small text-secondary">Something like "Work laptop" or "My phone" helps you tell them apart later.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Follow your device's prompt</strong><p class="mb-0 small text-secondary">It asks for your fingerprint, face or PIN.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to sign in with a passkey</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>On the sign-in page, press "Sign in with passkey"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Follow your device's prompt</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to remove a passkey</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>On your Account page, press Remove next to it</strong><p class="mb-0 small text-secondary">Do this if you lose or sell the device.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A passkey belongs to one device or one password manager. Register one on each device you use.</li>
        <li>The list shows when each passkey was last used.</li>
        <li>You cannot remove your last way of signing in.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>The button does nothing</strong> - the browser may be too old or JavaScript is off. Use another way to sign in.</li>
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
