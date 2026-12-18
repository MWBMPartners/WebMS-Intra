<?php
// Path: _apps/admin/integrations/sso-guide/google.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Set up sign-in with Google Workspace, step by step 📘
 * -----------------------------------------------------------------------------
 * The Google twin of the Microsoft guide: plain words, the portal's own
 * computed return address, which settings are already filled in (set / not set
 * only; never a secret), and what to do when something goes wrong. Nothing is
 * saved here.
 *
 * It says plainly that roles from Google groups need a separate read-only
 * Google service account (Google's sign-in does not carry a group list) and
 * points to the Google directory page that sets it up (D-260).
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
$g        = is_array($settings['auth']['google'] ?? null) === true ? $settings['auth']['google'] : [];
$hasId     = trim((string) ($g['clientID'] ?? '')) !== '';
$hasSecret = (string) ($g['clientSecret'] ?? '') !== '';
$storedReturn = trim((string) ($g['redirectURI'] ?? ''));
$returnAddress = PortalAddress::absolute('login/google/callback');
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$badge = static fn (bool $done): string => $done === true
    ? '<span class="badge bg-success">done</span>'
    : '<span class="badge bg-secondary">not yet</span>';

$pageTitle   = 'Set up sign-in with Google Workspace';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Google Workspace guide' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-brands fa-google me-2" aria-hidden="true"></i>Set up sign-in with Google Workspace</h1>
<p class="text-secondary">
    This lets people press "Sign in with Google" and use their Google Workspace (or Gmail) account. It takes about 15 minutes.
    You need to be able to sign in to <strong>Google Cloud Console</strong> (console.cloud.google.com) with an account from your
    organisation, or ask whoever can to do Part 1 and send you the two values they copy.
</p>

<div class="card mb-4">
    <div class="card-header"><strong>Before you start: the address you will need</strong></div>
    <div class="card-body">
        <p class="mb-1">Google needs to know where to send people back to after they sign in. This is the portal's own address for that. Copy it exactly:</p>
        <?php if ($returnAddress !== ''): ?>
            <p><code class="user-select-all fs-6"><?php echo $e($returnAddress); ?></code></p>
        <?php else: ?>
            <p class="text-danger">The portal does not know its own web address yet. Set it on Admin, Settings, Organisation, then come back to this page.</p>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Part 1: tell Google about the portal</strong></div>
    <div class="card-body">
        <ol class="mb-0">
            <li class="mb-3"><strong>Pick or make a project.</strong> In Google Cloud Console, use the project menu at the top and press <em>New project</em>. Name it after the portal.</li>
            <li class="mb-3"><strong>Set up the consent screen.</strong> In the menu choose <em>APIs &amp; Services</em>, then <em>OAuth consent screen</em> (newer screens call it <em>Google Auth Platform</em>). Choose
                <em>Internal</em> if your Google Workspace allows it (only people in your organisation can then sign in), otherwise <em>External</em>.
                Fill in the app name and your support e-mail, and save.</li>
            <li class="mb-3"><strong>Make the sign-in key.</strong> Choose <em>Credentials</em>, then <em>Create credentials</em>, then <em>OAuth client ID</em>.
                For <em>Application type</em> choose <em>Web application</em> and give it a name.</li>
            <li class="mb-3"><strong>Paste the return address.</strong> Under <em>Authorized redirect URIs</em> press <em>Add URI</em> and paste the address from the top of this page. Press <em>Create</em>.</li>
            <li class="mb-3"><strong>Copy two values.</strong> Google now shows a <em>Client ID</em> and a <em>Client secret</em>. Copy both somewhere safe.</li>
        </ol>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Part 2: tell the portal what Google gave you</strong></div>
    <div class="card-body">
        <p>Open <a href="<?php echo $e(Site::url('admin/settings')); ?>">Admin, Settings</a>, use the search box, and fill in these (listed under "Google sign-in"):</p>
        <ul>
            <li>"Google sign-in: client ID" <?php echo $badge($hasId); ?></li>
            <li>"Google sign-in: client secret" <?php echo $badge($hasSecret); ?></li>
            <li>"Google sign-in: return address": the address from the top of this page
                <?php echo $badge($returnAddress !== '' && $storedReturn === $returnAddress); ?>
                <?php if ($storedReturn !== '' && $returnAddress !== '' && $storedReturn !== $returnAddress): ?>
                    <div class="small text-danger">The address saved in the portal is different from the one above. Google will refuse the sign-in unless the two are exactly the same.</div>
                <?php endif; ?>
            </li>
            <li>"Google sign-in: allowed domain" (optional): your Google Workspace domain, for example <code>yourchurch.org</code>, so that only people with an address there can sign in.</li>
        </ul>
        <p class="small text-muted mb-0">The secret is hidden once saved, so "done" only means something is stored.</p>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Part 3: try it</strong></div>
    <div class="card-body">
        <ol class="mb-0">
            <li class="mb-2">Open a private (incognito) browser window.</li>
            <li class="mb-2">Go to the portal's sign-in page and press <em>Sign in with Google</em>.</li>
            <li>Sign in with a Google account that should have access. You should land on the portal's front page, signed in.
                The "Google OAuth" card on <a href="<?php echo $e(Site::url('admin/integrations')); ?>">Admin, Integrations</a> also shows whether each setting is filled in.</li>
        </ol>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Roles from Google groups (optional)</strong></div>
    <div class="card-body">
        Google's sign-in tells the portal who the person is, but not which groups they are in. To give roles from Google groups, a Google Workspace administrator
        creates a read-only "service account" (a robot login) once. Step-by-step instructions are on
        <a href="<?php echo $e(Site::url('admin/integrations/google-directory')); ?>">Admin, Integrations, Google directory</a>;
        the rules themselves are on <a href="<?php echo $e(Site::url('admin/integrations/sso-groups')); ?>">Sign-in groups</a>.
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>If something goes wrong</strong></div>
    <div class="card-body">
        <dl class="mb-0">
            <dt>Google says "Error 400: redirect_uri_mismatch"</dt>
            <dd>The address in Google (Part 1, step 4) and in the portal (Part 2) are not exactly the same. Look for a missing "https://", an extra "/" at the end, or "http" instead of "https". Google can take a few minutes to notice a change.</dd>
            <dt>"Error 401: invalid_client"</dt>
            <dd>The client ID or secret was copied wrongly. Copy them again from <em>Credentials</em> and paste them in.</dd>
            <dt>"Access blocked: this app's request is invalid" or "app not verified"</dt>
            <dd>The consent screen is not finished. Complete the app name and support e-mail (Part 1, step 2). For <em>External</em> apps that are in "Testing", add the people who may sign in as <em>Test users</em>, or choose <em>Internal</em>.</dd>
            <dt>Somebody gets "not from the right domain"</dt>
            <dd>You filled in "allowed domain" and their Google account is on another one. Clear the setting to allow anyone, or sign in with a matching account.</dd>
            <dt>A person signs in but is told to ask for an invitation</dt>
            <dd>See <em>New accounts by Microsoft or Google sign-in</em> on <a href="<?php echo $e(Site::url('admin/integrations')); ?>">Admin, Integrations</a>. An account is matched by e-mail address.</dd>
        </dl>
    </div>
</div>

<p><a href="<?php echo $e(Site::url('admin/integrations')); ?>" class="btn btn-outline-secondary">Back to Integrations</a></p>

<?php $ssoTestProvider = 'google'; $ssoTestReady = $hasId === true && $hasSecret === true; require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'sso-test-panel.php'; ?>
<?php $dsWhich = 'google'; require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'directory-sources.php'; ?>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
