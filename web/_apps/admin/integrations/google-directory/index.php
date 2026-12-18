<?php
// Path: _apps/admin/integrations/google-directory/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Google directory: let the portal READ Google groups and the people list 🔑🗂️
 * -----------------------------------------------------------------------------
 * Where an administrator reads the plain-English guide to creating a Google
 * "service account" (a robot login), pastes or uploads its key file, and says
 * which Google Workspace administrator the robot acts as. Two other pages use
 * what is saved here: "Sign-in groups" (roles from Google groups) and
 * "Directory sync" (the people list).
 *
 * The key is stored ONLY as a secret setting, sealed by `SecretSettings`, and is
 * never shown again: this page says whether one is saved and which robot it
 * belongs to (that e-mail address is not secret), nothing more. Saving is
 * `save.php`. All the rules are in `Portal\Core\GoogleDirectory`.
 *
 * What is saved is THIS organisation's own row. An installation-wide key (set by
 * a global administrator in Admin, Settings) shows through when the organisation
 * has none of its own, and the page says so.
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
use Portal\Core\DirectorySync;
use Portal\Core\GoogleDirectory;
use Portal\Core\InstallationSettings;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$settings = is_array($SETTINGS ?? null) === true ? $SETTINGS : [];
$layer    = InstallationSettings::layer();
$source   = GoogleDirectory::credentialSource($settings, $layer);
$keyText  = (string) ($settings['auth']['google']['directory']['serviceKey'] ?? '');
$key      = GoogleDirectory::parseKey($keyText);
$adminOf  = (string) ($settings['auth']['google']['directory']['adminEmail'] ?? '');

$csrf = Auth::csrfToken();
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? 'info');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
$saveUrl = Site::url('admin/integrations/google-directory/save');

$pageTitle   = 'Google directory';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Google directory' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-brands fa-google me-2" aria-hidden="true"></i>Google directory</h1>
<p class="text-secondary">
    Google's sign-in does not tell the portal which groups a person belongs to, or who has left the company. To read that, the portal
    needs a "service account": a robot login that you create in Google, give read-only access to your Workspace's groups and
    people list, and then hand to the portal here. With it you can give roles from Google groups
    (<a href="<?php echo $e(Site::url('admin/integrations/sso-groups')); ?>">Sign-in groups</a>) and compare your accounts with your
    Google people list (<a href="<?php echo $e(Site::url('admin/integrations/directory-sync')); ?>">Directory sync</a>).
</p>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $e($flashType); ?>" role="alert"><?php echo $e($flashMsg); ?></div>
<?php endif; ?>

<div class="alert alert-light border">
    <strong>What the robot can and cannot do.</strong> It is given three <em>read-only</em> permissions. It can read who is in which
    group and the list of people (their e-mail address and whether their account is switched on). It cannot add, change, suspend or delete
    anybody in Google, and the portal asks only for e-mail addresses and group addresses: never names, phone numbers or anything else.
    Somebody with the "Super Admin" role in your Google Workspace must do steps 1 to 5. This is a one-off set-up, and the screens in Google's consoles
    move around from time to time: if a button below is not where this guide says, the words on it will still be the ones named here.
</div>

<div class="card mb-4">
    <div class="card-header"><strong>1. Create the robot in Google (once, by your Google administrator)</strong></div>
    <div class="card-body">
        <ol>
            <li>Open the <strong>Google Cloud console</strong> (console.cloud.google.com) signed in as an administrator of your Google Workspace.
                Choose a <strong>project</strong> from the list at the top (or make a new one called, say, "Portal"). Any project will do.</li>
            <li>Turn on the service the robot reads: open <strong>APIs &amp; Services</strong>, then <strong>Library</strong>, search for
                <strong>Admin SDK API</strong>, open it and press <strong>Enable</strong>.</li>
            <li>Open <strong>IAM &amp; Admin</strong>, then <strong>Service accounts</strong>, and press <strong>Create service account</strong>.
                Give it a name such as "Portal directory reader". You do <em>not</em> need to give it any roles: press <strong>Done</strong>.</li>
            <li>Open the service account you just made. Write down its <strong>Unique ID</strong> (a long number; Google may also call it the
                "Client ID"). You need it in step 2.</li>
            <li>Open its <strong>Keys</strong> tab, press <strong>Add key</strong>, then <strong>Create new key</strong>, choose <strong>JSON</strong>
                and press <strong>Create</strong>. A file downloads. <strong>Treat it like a password</strong>: anybody holding it can read your people list.
                You will give it to the portal in step 3 and can then delete your copy.
                <br><span class="small text-secondary">If Google says creating keys is "disabled by an organisation policy", your Google Cloud administrator has to allow
                it for this project first (the policy is called <em>Disable service account key creation</em>).</span></li>
        </ol>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>2. Give the robot read-only access to your Workspace (domain-wide delegation)</strong></div>
    <div class="card-body">
        <ol>
            <li>Open the <strong>Google Admin console</strong> (admin.google.com) as a Super Admin.</li>
            <li>Go to <strong>Security</strong>, then <strong>Access and data control</strong>, then <strong>API controls</strong>, and under
                "Domain wide delegation" choose <strong>Manage domain-wide delegation</strong>.</li>
            <li>Press <strong>Add new</strong>. In <strong>Client ID</strong> type the Unique ID from step 1.4.</li>
            <li>In <strong>OAuth scopes</strong> paste exactly this, as one line (these are the three read-only permissions):
                <pre class="bg-light border rounded p-2 small user-select-all mt-2 mb-2"><?php echo $e(GoogleDirectory::SCOPE_GROUPS . ',' . GoogleDirectory::SCOPE_MEMBERS . ',' . GoogleDirectory::SCOPE_USERS); ?></pre>
                then press <strong>Authorise</strong>. Google can take a few minutes to pass this on.</li>
            <li>Choose the Workspace administrator the robot will act as. Reading a Workspace's groups and people needs an administrator's standing, so the robot
                borrows one's: a <strong>dedicated administrator account</strong> used for nothing else (for example <em>portal-reader@yourdomain</em>) is best,
                because then nobody's own account is involved. It must be able to see users and groups in the Admin console. Its e-mail address goes in step 3.</li>
        </ol>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong>3. Give the key to the portal</strong>
        <?php if ($source === DirectorySync::CREDS_NONE): ?>
            <span class="badge bg-secondary">Not set up</span>
        <?php elseif ($source === DirectorySync::CREDS_SHARED): ?>
            <span class="badge bg-info">Using the whole installation's</span>
        <?php else: ?>
            <span class="badge bg-success">Set up for this organisation</span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <?php if ($key !== null): ?>
            <p class="small">
                A key is saved for the robot <strong class="font-monospace"><?php echo $e($key['clientEmail']); ?></strong>
                acting as <strong class="font-monospace"><?php echo $e($adminOf !== '' ? $adminOf : '(no administrator chosen yet)'); ?></strong>.
                The key itself is stored scrambled and is never shown again.
                <?php if ($source === DirectorySync::CREDS_SHARED): ?>
                    This is the key the whole installation shares, set by a global administrator. Only a global administrator can run a Google directory sync with it.
                    To use your own, paste it below.
                <?php endif; ?>
            </p>
        <?php else: ?>
            <p class="small text-secondary">No key is saved yet.</p>
        <?php endif; ?>

        <form method="POST" action="<?php echo $e($saveUrl); ?>" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="save_key">
            <div class="mb-3">
                <label class="form-label" for="gd-file">The key file you downloaded (a .json file)</label>
                <input class="form-control" type="file" id="gd-file" name="keyFile" accept=".json,application/json">
                <div class="form-text">Or paste what is inside it below. Either is fine; if you do both, the file is used.</div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="gd-paste">…or paste the key file's contents</label>
                <textarea class="form-control font-monospace" id="gd-paste" name="keyText" rows="4" autocomplete="off" spellcheck="false"
                          placeholder='{ "type": "service_account", … }'></textarea>
            </div>
            <div class="mb-3">
                <label class="form-label" for="gd-admin">E-mail address of the Workspace administrator the robot acts as</label>
                <input class="form-control" type="email" id="gd-admin" name="adminEmail" maxlength="254" value="<?php echo $e($adminOf); ?>" placeholder="portal-reader@yourdomain.org" autocomplete="off">
            </div>
            <button type="submit" class="btn btn-primary">Save</button>
            <span class="small text-secondary ms-2">Leave the key boxes empty to change only the administrator's address.</span>
        </form>
        <?php if ($key !== null && $source === DirectorySync::CREDS_OWN): ?>
            <hr>
            <form method="POST" action="<?php echo $e($saveUrl); ?>" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                <input type="hidden" name="action" value="remove_key">
                <button type="submit" class="btn btn-sm btn-outline-danger">Remove this organisation's key</button>
            </form>
            <span class="small text-secondary ms-2">Group roles and the Google directory sync stop working here (unless the whole installation has a key). Delete the key in Google too, under the service account's Keys tab.</span>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>4. Use it</strong></div>
    <div class="card-body">
        <ul class="mb-0">
            <li><a href="<?php echo $e(Site::url('admin/integrations/sso-groups')); ?>">Sign-in groups</a>: choose which Google group gives which role. Roles are lined up when a person next signs in with Google.</li>
            <li><a href="<?php echo $e(Site::url('admin/integrations/directory-sync')); ?>">Directory sync</a>: choose Google as the directory and the portal finds people who have left, and people with no account yet.</li>
        </ul>
        <p class="small text-secondary mt-3 mb-0">
            If something does not work, the pages above say what Google answered in plain words (for example "has not been given access yet": that is step 2, and Google can need a few minutes).
            Google sign-in itself is set up separately: see the <a href="<?php echo $e(Site::url('admin/integrations/sso-guide/google')); ?>">Google Workspace sign-in guide</a>.
        </p>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
