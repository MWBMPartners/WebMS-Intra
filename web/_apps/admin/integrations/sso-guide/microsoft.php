<?php
// Path: _apps/admin/integrations/sso-guide/microsoft.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Set up sign-in with Microsoft 365, step by step 📘
 * -----------------------------------------------------------------------------
 * A guide in plain words for an administrator who has never used Microsoft's
 * admin screens. It shows the return address the portal itself works out
 * (`PortalAddress::absolute()`, never a typed-in domain), which of the portal's
 * own settings are already filled in, and what to do when something goes wrong.
 * It reads settings only to say whether a value is SET; it never prints a
 * secret.
 *
 * Nothing is saved here. The settings are filled in on Admin, Settings, which
 * is where every other setting lives.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\PortalAddress;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$settings = App::settings();
$ms       = is_array($settings['auth']['ms365'] ?? null) === true ? $settings['auth']['ms365'] : [];
$enduser  = is_array($ms['enduser'] ?? null) === true ? $ms['enduser'] : [];
$hasId     = trim((string) ($enduser['clientID'] ?? '')) !== '';
$hasSecret = (string) ($enduser['clientSecret'] ?? '') !== '';
$hasTenant = trim((string) ($ms['tenantID'] ?? '')) !== '';
$storedReturn = trim((string) ($enduser['redirectURI'] ?? ''));
$returnAddress = PortalAddress::absolute('login/ms365/callback');
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$badge = static fn (bool $done): string => $done === true
    ? '<span class="badge bg-success">done</span>'
    : '<span class="badge bg-secondary">not yet</span>';

$pageTitle   = 'Set up sign-in with Microsoft 365';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Microsoft 365 guide' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-brands fa-microsoft me-2" aria-hidden="true"></i>Set up sign-in with Microsoft 365</h1>
<p class="text-secondary">
    This lets people press "Sign in with Microsoft" and use the work or school account they already have. It takes about
    15 minutes. You need to be able to sign in to Microsoft's admin site
    (<strong>Microsoft Entra</strong>, at entra.microsoft.com), or ask whoever can to do steps 1 to 4 and send you the three
    values they copy.
</p>

<div class="card mb-4">
    <div class="card-header"><strong>Before you start: the address you will need</strong></div>
    <div class="card-body">
        <p class="mb-1">Microsoft needs to know where to send people back to after they sign in. This is the portal's own address for that. Copy it exactly:</p>
        <?php if ($returnAddress !== ''): ?>
            <p><code class="user-select-all fs-6"><?php echo $e($returnAddress); ?></code></p>
        <?php else: ?>
            <p class="text-danger">The portal does not know its own web address yet. Set it on Admin, Settings, Organisation, then come back to this page.</p>
        <?php endif; ?>
        <p class="small text-muted mb-0">If this installation serves several organisations at different web addresses, each one has its own address: open this page while in each organisation to see its address.</p>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Part 1: tell Microsoft about the portal</strong></div>
    <div class="card-body">
        <ol class="mb-0">
            <li class="mb-3">
                <strong>Open the app list.</strong> Go to <em>entra.microsoft.com</em> and sign in. In the left menu choose
                <em>Identity</em>, then <em>Applications</em>, then <em>App registrations</em>.
            </li>
            <li class="mb-3">
                <strong>Make a new app.</strong> Press <em>New registration</em>. Type a name people will recognise, such as
                "Our portal sign-in". Under <em>Supported account types</em> choose
                <em>Accounts in this organizational directory only</em>.
            </li>
            <li class="mb-3">
                <strong>Paste the return address.</strong> In the same form, under <em>Redirect URI</em>, choose <em>Web</em>
                and paste the address from the box at the top of this page. Press <em>Register</em>.
            </li>
            <li class="mb-3">
                <strong>Copy two IDs.</strong> The next screen is the app's <em>Overview</em>. Copy
                <em>Application (client) ID</em> and <em>Directory (tenant) ID</em> somewhere safe (a text file will do for now).
            </li>
            <li class="mb-3">
                <strong>Make a password for the portal.</strong> In the left menu choose <em>Certificates &amp; secrets</em>, then
                <em>New client secret</em>. Give it a name and the longest lifetime you are comfortable with, and press <em>Add</em>.
                <strong>Copy the <em>Value</em> straight away</strong>: Microsoft shows it only once. (Do not copy the "Secret ID".)
                Write the date it runs out in your calendar. Sign-in stops working that day until you make a new one and paste it in.
            </li>
        </ol>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Part 2: tell the portal what Microsoft gave you</strong></div>
    <div class="card-body">
        <p>Open <a href="<?php echo $e(Site::url('admin/settings')); ?>">Admin, Settings</a>, use the search box, and fill in these. They are listed under "Microsoft sign-in" and "Microsoft 365".</p>
        <ul>
            <li>"Microsoft 365: tenant ID": the <em>Directory (tenant) ID</em> <?php echo $badge($hasTenant); ?></li>
            <li>"Microsoft sign-in: client ID": the <em>Application (client) ID</em> <?php echo $badge($hasId); ?></li>
            <li>"Microsoft sign-in: client secret": the secret <em>Value</em> <?php echo $badge($hasSecret); ?></li>
            <li>"Microsoft sign-in: return address": the address from the top of this page
                <?php echo $badge($returnAddress !== '' && $storedReturn === $returnAddress); ?>
                <?php if ($storedReturn !== '' && $returnAddress !== '' && $storedReturn !== $returnAddress): ?>
                    <div class="small text-danger">The address saved in the portal is different from the one above. Microsoft will refuse the sign-in unless the two are exactly the same.</div>
                <?php endif; ?>
            </li>
        </ul>
        <p class="small text-muted mb-0">The secret is hidden once saved, so "done" only means something is stored.</p>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Part 3: try it</strong></div>
    <div class="card-body">
        <ol class="mb-0">
            <li class="mb-2">Open a private (incognito) browser window so you are not already signed in to the portal.</li>
            <li class="mb-2">Go to the portal's sign-in page and press <em>Sign in with Microsoft</em>.</li>
            <li class="mb-2">Sign in with a Microsoft account from your organisation. If it asks "Permissions requested", an administrator may need to approve once (see below).</li>
            <li>You should land on the portal's front page, signed in. The "MS365 OAuth Login" card on
                <a href="<?php echo $e(Site::url('admin/integrations')); ?>">Admin, Integrations</a> also shows whether each setting is filled in.</li>
        </ol>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Optional: let only some people sign in</strong></div>
    <div class="card-body">
        <p class="mb-2">If your Microsoft directory also holds shared mailboxes or people who should not use this portal, you can list the groups whose
           members may sign in at <a href="<?php echo $e(Site::url('admin/integrations/sso-gate')); ?>">Admin, Integrations, Who may sign in with Microsoft</a>.
           It needs the groups step below first. Better still, also set <em>Assignment required</em> to <em>Yes</em> on your app under <em>Enterprise applications, Properties</em>,
           and assign only the people or groups you want: then Microsoft itself turns everybody else away.</p>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Optional: roles from Microsoft groups</strong></div>
    <div class="card-body">
        <p>Instead of giving each person their roles by hand, the portal can read the Microsoft groups they are in and give the matching roles each time they sign in.
           Do these in Microsoft first, then use <a href="<?php echo $e(Site::url('admin/integrations/sso-groups')); ?>">Admin, Integrations, Sign-in groups</a>.</p>
        <ol>
            <li class="mb-2"><strong>Ask Microsoft to send groups.</strong> In your app, choose <em>Token configuration</em>, then <em>Add groups claim</em>.
                Tick <em>Groups assigned to the application</em> (best: it keeps the list short) or <em>Security groups</em>, and make sure <em>ID</em> is ticked under Customize token properties (the type should be <em>Group ID</em>). Press <em>Save</em>.</li>
            <li class="mb-2"><strong>If you chose "assigned to the application":</strong> go to <em>Enterprise applications</em>, open your app, choose <em>Users and groups</em>, and add each group you want the portal to see.</li>
            <li class="mb-2"><strong>Find a group's ID.</strong> In Entra choose <em>Groups</em>, open the group and copy its <em>Object ID</em>. You paste this in the portal.</li>
            <li><strong>On-site Active Directory?</strong> The portal cannot read it directly. Your IT team's "Entra Connect" tool copies on-site groups up to Microsoft 365, and the copies are what the portal sees. A change on-site reaches the portal only after the next copy runs (usually within half an hour) and the person's next sign-in.</li>
        </ol>
        <p class="small text-muted mb-0">A person in more than about 200 groups cannot have them all listed in the sign-in. The portal then changes nothing for that person. Choosing "Groups assigned to the application" avoids this.</p>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Optional: spot leavers and people not yet invited</strong></div>
    <div class="card-body">
        <p class="mb-2"><a href="<?php echo $e(Site::url('admin/integrations/directory-sync')); ?>">Admin, Integrations, Directory sync</a> compares the portal's accounts with your Microsoft people list.
           It uses this same app, plus one extra permission that your Microsoft administrator grants once. The page has the step-by-step instructions.</p>
        <p class="small text-muted mb-0">It is run by hand, starts in "Preview" so nothing changes, and never deletes anybody.</p>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>If something goes wrong</strong></div>
    <div class="card-body">
        <dl class="mb-0">
            <dt>Microsoft says "The redirect URI … does not match"</dt>
            <dd>The address in Microsoft (Part 1, step 3) and in the portal (Part 2) are not exactly the same. Look for a missing "https://", an extra "/" at the end, or "http" instead of "https". Fix whichever is different.</dd>
            <dt>Microsoft says "Invalid client secret" or "AADSTS7000215"</dt>
            <dd>The secret was copied wrongly or has run out. Make a new one (Part 1, step 5) and paste its <em>Value</em>, not the Secret ID.</dd>
            <dt>"Need admin approval"</dt>
            <dd>Your Microsoft 365 setup asks an administrator to approve new apps. In Entra open <em>Enterprise applications</em>, find your app, choose <em>Permissions</em> and press <em>Grant admin consent</em>.</dd>
            <dt>Somebody from outside the organisation cannot sign in</dt>
            <dd>That is what "this organizational directory only" does. Only people with an account in your Microsoft 365 can use it.</dd>
            <dt>A person signs in but has no account / is told to ask for an invitation</dt>
            <dd>See <em>New accounts by Microsoft or Google sign-in</em> on <a href="<?php echo $e(Site::url('admin/integrations')); ?>">Admin, Integrations</a>. An account is matched by e-mail address.</dd>
            <dt>Roles from groups do not change</dt>
            <dd>Check, in order: Sign-in groups is switched on (not off); the group ID is the group's <em>Object ID</em>; the person's groups appear in Microsoft (Token configuration step); and the person has signed in with Microsoft since. In <em>Preview</em> nothing is changed on purpose.
                If the activity log says "the token holds names, not group ids", the app is sending group names (usually from an on-site Active Directory option): go back to <em>Token configuration</em> and choose the <em>Group ID</em> type, then sign in again. Until then the portal changes nobody's roles.</dd>
        </dl>
    </div>
</div>

<p><a href="<?php echo $e(Site::url('admin/integrations')); ?>" class="btn btn-outline-secondary">Back to Integrations</a></p>

<?php $ssoTestProvider = 'ms365'; $ssoTestReady = $hasId === true && $hasSecret === true && $hasTenant === true; require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'sso-test-panel.php'; ?>
<?php $dsWhich = 'microsoft'; require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'directory-sources.php'; ?>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
