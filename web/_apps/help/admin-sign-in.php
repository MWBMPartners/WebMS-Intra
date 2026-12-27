<?php
// Path: apps/help/admin-sign-in.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Sign-in and Who Gets In
 * -----------------------------------------------------------------------------
 * Administrator guide: how people sign in, the rules for passwords and two-step, Microsoft 365 and Google set-up, sign-in groups and directory sync.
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

$pageTitle   = 'Help - Sign-in and Who Gets In';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'Sign-in and Who Gets In' => ''];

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
        <h1 class="mb-1"><i class="fa-solid fa-right-to-bracket me-2"></i>Sign-in and Who Gets In</h1>
        <p class="text-secondary mb-0">Passwords, two-step sign-in, Microsoft 365 and Google sign-in, giving roles from Microsoft groups, and finding people who have left.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#rules" class="badge text-bg-secondary text-decoration-none">Passwords and two-step sign-in</a>
            <a href="#microsoft" class="badge text-bg-secondary text-decoration-none">Sign in with Microsoft 365</a>
            <a href="#google" class="badge text-bg-secondary text-decoration-none">Sign in with Google Workspace</a>
            <a href="#new-accounts" class="badge text-bg-secondary text-decoration-none">Who may get a new account by signing in</a>
            <a href="#groups" class="badge text-bg-secondary text-decoration-none">Roles from Microsoft groups</a>
            <a href="#directory" class="badge text-bg-secondary text-decoration-none">Finding people who have left (directory sync)</a>
        </div>
    </div>
</div>

<section id="rules" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-key me-2 text-primary"></i>Passwords and two-step sign-in</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator can open the settings. Some of them apply to the whole installation and say so.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Choose how strong people's passwords must be and whether administrators must also use a code from their phone.</p>
    <h3 class="h5 mt-4">How to set the password rules</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('settings'), ENT_QUOTES, 'UTF-8'); ?>">Settings</a> and choose "People and signing in"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>In "Passwords" answer the questions: how short and how long a password may be, and whether it needs a capital letter, a small letter, a number and a symbol</strong><p class="mb-0 small text-secondary">The page suggests 12 characters as a good minimum. Longer is safer.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Choose how long a "forgot my password" link works</strong><p class="mb-0 small text-secondary">Short is safer.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Save"</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to make administrators use a second step</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>In the same topic, find "Two-step sign-in"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Switch on "Must administrators use a second step (a code from their phone)?"</strong><p class="mb-0 small text-secondary">From then on an administrator with no authenticator-app code set up is sent to the set-up page and can open nothing else until they have done it. Their own next click takes them there, so you cannot lock yourself out. A passkey is not required. Members are not affected.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Choose how long a trusted computer may skip the code, and the name the phone app shows for your codes</strong><p class="mb-0 small text-secondary">Both are on the same page.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Password rules</strong></div><div class="col-12 col-md-8">Minimum and maximum length, capital, small letter, number, symbol.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>"Forgot my password" link</strong></div><div class="col-12 col-md-8">How long it stays usable.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Add a password to a Microsoft or Google account</strong></div><div class="col-12 col-md-8">Whether somebody who signs in with Microsoft or Google may also add a password of their own. It ships allowed because it is a way back in. Only an organisation and the installation both saying yes lets it happen.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Stay signed in</strong></div><div class="col-12 col-md-8">How many days a member's browser can stay signed in once they tick the box. 0 switches it off and is how it ships; the most is 30. An organisation may choose fewer days than the installation allows, never more. Set it on <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/member-limits'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Settings, Member limits</a>. Switching it to 0 ends every kept browser the next time it is used. Switching an account off, changing its password or pressing "Sign out everywhere else" ends that person's kept browsers at once. A browser kept signed in cannot make the important changes listed under "Signing in" without a fresh sign-in, and if one browser's cookie is copied and used twice, the portal signs that member out everywhere.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Administrators must use two-step</strong></div><div class="col-12 col-md-8">Off as shipped. The installation's own answer decides; an organisation cannot switch it off.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Robot check (captcha)</strong></div><div class="col-12 col-md-8">Set up separately at <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/captcha'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Captcha</a>. Apply to every organisation, so only a global administrator can change it.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Passkeys are tied to the portal's web address. If you change the address, members may have to add their passkeys again; the Organisation settings page explains.</li>
        <li>Two-step does not cover API keys, which are not a person signing in.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>A member is locked out and cannot receive the reset e-mail</strong> - See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-integrations'), ENT_QUOTES, 'UTF-8'); ?>">Connecting other services</a>, E-mail: until the portal can send mail, set a new password for the person on Admin, Users.</li>
    </ul>
</section>

<section id="microsoft" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-brands fa-microsoft me-2 text-primary"></i>Sign in with Microsoft 365</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator can read the guide; the Microsoft details are installation-wide settings, so a global administrator saves them.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Lets people press "Sign in with Microsoft" and use the work or school account they already have. You make a small "app" in Microsoft's admin site that tells Microsoft to trust the portal.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>You need to sign in to Microsoft Entra (entra.microsoft.com) as somebody who can register apps, or ask them to do the first part and send you three values: the Application (client) ID, the Directory (tenant) ID and the client secret.</li>
        <li>The portal must know its own web address (Admin, Settings, Organisation).</li>
    </ul>
    <h3 class="h5 mt-4">How to set it up</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open the step-by-step guide <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/sso-guide/microsoft'), ENT_QUOTES, 'UTF-8'); ?>">Set up sign-in with Microsoft 365</a></strong><p class="mb-0 small text-secondary">It shows the exact return address to copy, and takes about 15 minutes.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Part 1: register the app in Microsoft, paste the return address, and copy the IDs and the secret's Value (not the Secret ID)</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Part 2: type those into Settings (search for "Microsoft sign-in"): tenant ID, client ID, client secret and return address</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Part 3: try it in a private (incognito) browser window</strong><p class="mb-0 small text-secondary">Check that you land signed in. The "MS365 OAuth Login" card on <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations</a> also says whether each setting is filled in.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li><strong>Write down the day the secret runs out.</strong> Microsoft secrets expire; sign-in stops that day until you make a new one and paste it in.</li>
        <li>The return address in Microsoft and in the portal must be exactly the same, down to a missing "https://" or an extra "/".</li>
        <li>If a person who signs in is told to ask for an invitation, the portal refused to make them a new account: see "Who may get a new account" below.</li>
        <li>Microsoft Teams meetings reuse this same app (see <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-integrations'), ENT_QUOTES, 'UTF-8'); ?>">Connecting other services</a>).</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>Microsoft shows "Permissions requested"</strong> - An administrator of your Microsoft account may need to approve the app once.</li>
        <li><strong>Sign-in works for some people, not others</strong> - Check the app's "Supported account types" is "this organizational directory only" and the person uses an account from it.</li>
    </ul>
</section>

<section id="google" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-brands fa-google me-2 text-primary"></i>Sign in with Google Workspace</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator can read the guide; a global administrator saves the settings.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Lets people press "Sign in with Google" and use their Google Workspace or Gmail account.</p>
    <h3 class="h5 mt-4">How to set it up</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open the guide <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/sso-guide/google'), ENT_QUOTES, 'UTF-8'); ?>">Set up sign-in with Google Workspace</a></strong><p class="mb-0 small text-secondary">It takes about 15 minutes.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Part 1: in Google Cloud Console make a project, set up the consent screen, make an "OAuth client ID" for a web application and paste the portal's return address</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Part 2: type the Client ID, Client secret and return address into Settings (search "Google sign-in"). Optionally type your Workspace domain as the "allowed domain" so only people with an address there can sign in</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Part 3: try it in a private window</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Google does not tell the portal which groups someone is in, so roles from Google groups are not available yet. Give roles by hand.</li>
        <li>The guide has a short list of common error messages (such as "redirect_uri_mismatch") and what each means.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Error 400: redirect_uri_mismatch"</strong> - The address in Google and in the portal are not exactly the same.</li>
        <li><strong>"Not from the right domain"</strong> - You filled in "allowed domain" and their account is on another one.</li>
    </ul>
</section>

<section id="new-accounts" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-user-shield me-2 text-primary"></i>Who may get a new account by signing in</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>A global administrator for the installation-wide choice. An administrator of one organisation can make their own organisation stricter.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>When somebody signs in with Microsoft or Google and the portal finds no matching account, it can either make a new one or turn them away. Making accounts means anybody with a Microsoft or Google account from an allowed domain can join; refusing means you invite people by hand.</p>
    <h3 class="h5 mt-4">How to choose</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations</a> and find the card "New accounts by Microsoft or Google sign-in"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Choose "Make a new account" or "Refuse" for the whole installation, and press Save</strong><p class="mb-0 small text-secondary">Or answer the same question in Settings, "People and signing in", "Joining and the sign-in page".</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>For this organisation choose "Follow the installation's choice" or "Refuse here"</strong><p class="mb-0 small text-secondary">If either the installation or the organisation refuses, it is refused.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>This applies only to somebody signing in. A member who is already signed in and links Microsoft or Google from My Account is never given a new account.</li>
        <li>A person whose e-mail address changed after a backup was restored looks exactly like a newcomer, so making accounts can give them a second, empty one. Refusing turns real newcomers away too. Choose with that in mind.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>A newcomer is told to ask for an invitation</strong> - The portal is refusing new accounts. Invite them (see <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-people-and-roles'), ENT_QUOTES, 'UTF-8'); ?>">People, Roles and Access</a>) or change the choice.</li>
    </ul>
</section>

<section id="groups" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-people-group me-2 text-primary"></i>Roles from Microsoft groups</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator can open the page and set it up.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Instead of giving each person their roles by hand, you say "members of this Microsoft group get this role". Each time someone signs in with Microsoft, the portal looks at their groups and lines their roles up.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Finish "Sign in with Microsoft 365" first. The guide has an optional last part, "Roles from Microsoft groups", that makes Microsoft send the group list: in the app's "Token configuration" add a groups claim and, if you chose "assigned to the application", add each group under "Enterprise applications", "Users and groups".</li>
        <li>A company's own on-site Active Directory only reaches the portal after Microsoft's "Entra Connect" tool has copied its groups up to Microsoft 365. The portal never talks to Active Directory directly.</li>
    </ul>
    <h3 class="h5 mt-4">How to switch it on safely</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/sso-groups'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, Sign-in groups</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>In step 2 add a rule for each group: its Object ID from Microsoft Entra, a name to remember it by, and the role it gives</strong><p class="mb-0 small text-secondary">Only roles a group may give are listed. Roles only a person should hand out (setting up the public website, deciding what an erasure keeps, merging accounts) are not.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Use "Try a list of groups" to paste group IDs and see which roles they would give</strong><p class="mb-0 small text-secondary">It changes nothing.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>In step 1 choose "Preview" and save</strong><p class="mb-0 small text-secondary">As people sign in, step 3 shows what would change. Nothing changes yet.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">5</span>
            <div><strong>When the preview looks right, choose "On" and save</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Off</strong></div><div class="col-12 col-md-8">Groups are ignored. Roles are given by hand.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Preview</strong></div><div class="col-12 col-md-8">The portal writes down what it would change, and changes nothing.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>On</strong></div><div class="col-12 col-md-8">Roles follow groups each time someone signs in with Microsoft.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>"My Microsoft app sends groups: no list means the person is in no group"</strong></div><div class="col-12 col-md-8">Microsoft leaves the list out entirely for a person in no group, which looks the same as "the app is not set up to send groups". By default the portal changes nothing then. Tick this only once the guide's group step is done and you have seen it work, so leaving the last group takes the role away.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>It never changes a role you gave by hand, and it only takes away a role that a group gave.</li>
        <li>It can never make anybody a global administrator.</li>
        <li>Changes happen when the person next signs in with Microsoft, not at the moment you change a group.</li>
        <li>If a person is in too many groups for Microsoft to list them, nothing is changed for them either way.</li>
        <li>Google Workspace groups work the same way, in step 5 of the same page (see "Roles from Google groups" just below).</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>Nothing happens when somebody signs in</strong> - Check the mode is Preview or On, that Microsoft really sends groups, and that the person signed in with Microsoft rather than a password.</li>
        <li><strong>A rule says "This role can no longer be given by a group"</strong> - The role was changed to one a group may not give. Remove the rule.</li>
    </ul>
</section>

<section id="google-groups" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-brands fa-google me-2 text-primary"></i>Roles from Google groups</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator, for this organisation. Somebody who runs your Google Workspace has to do the Google part once.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>The same idea as Microsoft groups: "members of this Google group get this role". Each time somebody signs in with Google, the portal asks Google which groups they are in and lines their roles up.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Sign in with Google must be set up first.</li>
        <li>Google does not send a person's groups at sign-in, so the portal needs a "service account": a robot login that your Google Workspace administrator creates and allows, read-only, to look at people and groups. The page <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/google-directory'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, Google directory</a> walks through each click. You paste or upload the key file it gives you. The portal stores the key sealed and never shows it again.</li>
    </ul>
    <h3 class="h5 mt-4">How to switch it on safely</h3>
    <ol class="mb-3">
        <li>Finish the Google directory page (key and the administrator the robot acts for).</li>
        <li>On <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/sso-groups'), ENT_QUOTES, 'UTF-8'); ?>">Sign-in groups</a>, step 5, add a rule for each group using the group's e-mail address (for example finance@yourchurch.org) and the role it gives.</li>
        <li>Choose "Preview", sign in with Google yourself and read what it would change. When it looks right choose "On".</li>
    </ol>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>All the Microsoft rules apply: it never changes a role you gave by hand, never makes a global administrator, and never gives the roles only a person should hand out.</li>
        <li>Only groups a person belongs to directly are seen, not groups inside groups.</li>
        <li>If Google cannot be asked (a wrong key, no permission, Google down), nothing is changed for that person.</li>
        <li>If one role is given by both a Microsoft group and a Google group, signing in with the other provider can take it away until the person next signs in with the first.</li>
        <li>A person who does not have a Google Workspace account (an ordinary gmail.com address) is in no group of yours, and nothing is changed for them.</li>
    </ul>
</section>

<section id="directory" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-folder-tree me-2 text-primary"></i>Finding people who have left (directory sync)</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator, for this organisation.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Compares the portal's accounts with your company's people list: Microsoft Entra ID or Google Workspace, whichever you choose in step 0 of the page. It finds people in Microsoft who have no portal account yet, so you can invite them, and portal accounts whose person has been switched off in Microsoft, so that a leaver does not keep their access.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>For Microsoft: sign-in with Microsoft 365 must be set up first, because this uses the same Microsoft app. For Google: the Google directory page (see "Roles from Google groups") must be filled in, and it needs only the read-only people permission as well.</li>
        <li>Somebody who can "grant admin consent" in Microsoft (usually a Global Administrator or Privileged Role Administrator of your company's Microsoft account) must give the app one permission, <strong>User.Read.All</strong> of the "Application" kind. The page walks through each click. The portal asks only for each person's e-mail address and whether their account is switched on, and keeps neither.</li>
    </ul>
    <h3 class="h5 mt-4">How to use it</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/integrations/directory-sync'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Integrations, Directory sync</a> and follow step 1 (once) with your Microsoft administrator</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>In step 2 choose "Preview" and save</strong><p class="mb-0 small text-secondary">A run then reads the list and shows what it would do. Nobody's access changes.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press "Run now" in step 3 and read the result</strong><p class="mb-0 small text-secondary">You can run it by hand whenever you like. It also runs by itself each night once your hosting company's scheduler calls the nightly address (Admin, Scheduled jobs) and the nightly box on the page is ticked.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>When you are happy, choose "On"</strong><p class="mb-0 small text-secondary">A run then also switches off the people Microsoft says are switched off, in this organisation only, and signs them out of their other browsers. Switch somebody back on by hand on Admin, Users if needed.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Most people one run may switch off</strong></div><div class="col-12 col-md-8">A safety brake from 1 to 100. If a run would switch off more people than this, it switches off nobody and shows you the list.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Hours to wait before switching somebody off</strong></div><div class="col-12 col-md-8">24 by default (0 to 720). The first time a run in "On" mode sees somebody gone, it only starts a clock for them. They are switched off only if a later run still sees them gone and the time is up. If they are back in the list before then, the clock is stopped. Preview never starts the clock.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Let me create accounts from a run's report</strong></div><div class="col-12 col-md-8">Off by default. When ticked, a hand run's report offers a "Create accounts" button for people your directory has who have no account anywhere on the portal (up to 50 at a time). Only pressing it makes anything. It follows your rule for new accounts by Microsoft or Google sign-in, and the new people are ordinary members with no role. Look at the list first: somebody who asked to have their details erased may still be in your directory.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Run it every night</strong></div><div class="col-12 col-md-8">On by default. The night run does what a hand run does, with the same safety brakes, and in "On" mode it starts only after somebody has run it by hand once. It refuses, and says why on the page, if the organisation is using the installation's shared Microsoft or Google details (only a global administrator may use those, by hand).</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>It never deletes or erases anybody, never creates an account unless you ticked the box above and press the button, and never switches off a global administrator or an administrator of this organisation (they are listed for a person to decide).</li>
        <li>It acts on nobody if Microsoft sends an empty list, or fewer than half the people it sent last time.</li>
        <li><strong>A big change stops and asks.</strong> If a run would switch off more than 3 people and more than 20 in every 100 of the people the sync looks after, it switches off nobody and shows the list with a "Run anyway" button. Pressing it runs again and allows no more people than the number you were shown; if more are due by then, it stops again. The night run never presses it by itself.</li>
        <li>Somebody Microsoft no longer lists is only switched off if the portal has seen them there before, so people from outside the company are safe. The first run only records who is there.</li>
        <li>If you switch somebody back on by hand, the portal leaves them alone until Microsoft's answer for them changes.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"Microsoft refused to share the people list"</strong> - The permission step was missed or has not finished. Wait a minute and try again.</li>
        <li><strong>"Microsoft would not give the portal a key"</strong> - The app's client secret has run out. Make a new one in Microsoft ("Certificates and secrets") and put it in Settings.</li>
    </ul>
</section>

<div class="card mt-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="mb-1">Related guides</h6>
        <ul class="mb-2 small"><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-people-and-roles'), ENT_QUOTES, 'UTF-8'); ?>">People, Roles and Access</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-integrations'), ENT_QUOTES, 'UTF-8'); ?>">Connecting other services</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-settings'), ENT_QUOTES, 'UTF-8'); ?>">How Settings Works</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/signing-in'), ENT_QUOTES, 'UTF-8'); ?>">Signing In and Staying Secure (the member guide)</a></li></ul>
        <p class="mb-0 small text-secondary">Still stuck? See <a href="<?php echo htmlspecialchars(Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a> and the <a href="<?php echo htmlspecialchars(Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</p>
    </div>
</div>

<section id="where-roles-come-from" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-magnifying-glass me-2 text-primary"></i>Where roles and accounts are read from</h2>
    <p>Exactly what the portal takes from Microsoft 365 (Entra ID and on-site Active Directory) and from Google Workspace, so you can correct a wrong record at the source.</p>
<?php $dsWhich = 'both'; require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'directory-sources.php'; ?>
</section>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
