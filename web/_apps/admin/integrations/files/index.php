<?php
// Path: _apps/admin/integrations/files/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — linking files from Microsoft and Google 🔗
 * -----------------------------------------------------------------------------
 * Where a global administrator switches linking on and types in each company's
 * app details. Shows what each company's own console must be told (the one
 * return address), and says plainly what the feature reads and what it never
 * does. The boxes show the INSTALLATION's rows (#943), never the open
 * organisation's, so pressing Save untouched writes back what was shown.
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
use Portal\Core\InstallationSettings;
use Portal\Core\LinkedFiles;
use Portal\Core\PortalAddress;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$get = static function (string $key): string {
    $v = InstallationSettings::value($key);

    return is_string($v) === true ? $v : '';
};
$installWideDiffering = InstallationSettings::differsHere('fileLinks');
$enabled  = $get('fileLinks.enabled') === '1';
$tenant   = $get('fileLinks.microsoft.tenant') !== '' ? $get('fileLinks.microsoft.tenant') : 'common';
$hasMsSec = $get('fileLinks.microsoft.clientSecret') !== '';
$hasGSec  = $get('fileLinks.google.clientSecret') !== '';

// 🔁 The ONE return address both companies must be told about. It comes from the
//    installation's own web address setting, never from the request's host name.
$returnAddress = PortalAddress::absolute('account/integrations/files/callback');

$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
$csrf = Auth::csrfToken();
$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

$pageTitle   = 'Linking files from Microsoft and Google';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Linking files' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $h($flashType !== '' ? $flashType : 'info'); ?>"><?php echo $h($flashMsg); ?></div>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-solid fa-link me-2"></i>Linking files from Microsoft and Google</h1>
<p class="text-secondary">
    Lets an administrator add a file from OneDrive, SharePoint or Google Drive to Documents as a <strong>link</strong>. The
    portal keeps only the file's web address and a title. It never copies the file and never changes who can open it.
</p>

<div class="alert alert-info">
    <strong>What each person agrees to when they connect.</strong>
    Microsoft: read their own files (<code>Files.Read</code>). Google: see only the files they pick in Google's own picker
    (<code>drive.file</code>). Both are read-only. The first time somebody connects, the company shows them this.
    <a href="<?php echo $h(Site::url('help/linked-files')); ?>">Read the help page</a>.
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'install-wide-notice.php'; ?>

<div class="card mb-4">
    <div class="card-header"><strong>Installation settings</strong></div>
    <div class="card-body">
        <p>
            Tell <strong>both</strong> companies this one return address when you register the app with them:
            <?php if ($returnAddress !== ''): ?>
                <code><?php echo $h($returnAddress); ?></code>
            <?php else: ?>
                <span class="text-danger">this installation has no web address saved yet, so there is none to give. Set it on the
                Settings page first.</span>
            <?php endif; ?>
        </p>
        <form method="post" action="<?php echo $h(Site::url('admin/integrations/files/save')); ?>" class="row g-3">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
            <div class="col-12">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="fileLinksEnabled" name="enabled" value="1" <?php echo $enabled === true ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="fileLinksEnabled">Allow linking files from Microsoft and Google on this installation</label>
                </div>
            </div>

            <div class="col-12"><h2 class="h5 mb-0">Microsoft (OneDrive, SharePoint)</h2></div>
            <div class="col-md-6">
                <label class="form-label" for="msClientID">Application (client) ID</label>
                <input type="text" id="msClientID" name="msClientID" class="form-control" value="<?php echo $h($get('fileLinks.microsoft.clientID')); ?>" autocomplete="off">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="msClientSecret">Client secret
                    <?php echo $hasMsSec === true ? '<span class="badge bg-success">saved</span>' : '<span class="badge bg-secondary">not set</span>'; ?></label>
                <input type="password" id="msClientSecret" name="msClientSecret" class="form-control" autocomplete="off"
                       placeholder="<?php echo $hasMsSec === true ? 'Leave blank to keep the saved one' : ''; ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="msTenant">Directory</label>
                <input type="text" id="msTenant" name="msTenant" class="form-control" value="<?php echo $h($tenant); ?>">
                <small class="text-muted"><code>common</code> allows work, school and personal accounts. Use a directory number or
                domain name to allow one organisation's accounts only.</small>
            </div>
            <div class="col-12"><small class="text-muted">In Microsoft Entra, give the app only the delegated permission
                <code>Files.Read</code> (plus <code>offline_access</code>). Nothing wider is needed unless you choose "Wider reading" below, which also
                needs <code>Files.Read.All</code> and <code>Sites.Read.All</code> listed.</small></div>

            <div class="col-12"><h2 class="h5 mb-0">Google Drive</h2></div>
            <div class="col-md-6">
                <label class="form-label" for="gClientID">OAuth client ID</label>
                <input type="text" id="gClientID" name="gClientID" class="form-control" value="<?php echo $h($get('fileLinks.google.clientID')); ?>" autocomplete="off">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="gClientSecret">OAuth client secret
                    <?php echo $hasGSec === true ? '<span class="badge bg-success">saved</span>' : '<span class="badge bg-secondary">not set</span>'; ?></label>
                <input type="password" id="gClientSecret" name="gClientSecret" class="form-control" autocomplete="off"
                       placeholder="<?php echo $hasGSec === true ? 'Leave blank to keep the saved one' : ''; ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="gApiKey">Picker key (browser key)</label>
                <input type="text" id="gApiKey" name="gApiKey" class="form-control" value="<?php echo $h($get('fileLinks.google.apiKey')); ?>" autocomplete="off">
                <small class="text-muted">Restrict this key to this portal's web address in Google's console. It is shown in the page that opens Google's picker.</small>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="gAppID">Project number</label>
                <input type="text" id="gAppID" name="gAppID" class="form-control" value="<?php echo $h($get('fileLinks.google.appID')); ?>" autocomplete="off">
            </div>
            <div class="col-12"><small class="text-muted">In Google Cloud, turn on the Google Drive API and the Google Picker API, and
                give the consent screen only the scope <code>drive.file</code> (and <code>drive.readonly</code> as well only if you choose "Wider reading").</small></div>

            <div class="col-12"><h2 class="h5 mb-0">How far people may reach</h2></div>
            <div class="col-12">
                <?php $modeNow = LinkedFiles::installationMode(); ?>
                <div class="form-check"><input class="form-check-input" type="radio" name="mode" id="modeNamed" value="named" <?php echo $modeNow === 'named' ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="modeNamed"><strong>Their own files, and libraries an administrator has named</strong> (the default, and the safest connected choice)</label></div>
                <div class="form-check"><input class="form-check-input" type="radio" name="mode" id="modeLinks" value="links" <?php echo $modeNow === 'links' ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="modeLinks"><strong>Pasted web addresses only.</strong> Nobody connects an account. The portal cannot check who can open such a file.</label></div>
                <div class="form-check"><input class="form-check-input" type="radio" name="mode" id="modeWide" value="wide" <?php echo $modeNow === 'wide' ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="modeWide"><strong>Wider reading</strong> (for every person who connects)</label></div>
                <div class="alert alert-warning mt-2 mb-2">
                    <strong>Read this before choosing "Wider reading".</strong> Each person who connects is asked to let the portal
                    <em>read every file they can reach</em> at Microsoft (<code>Files.Read.All</code>, <code>Sites.Read.All</code>) or Google
                    (<code>drive.readonly</code>), not only the ones they pick. The portal still stores only a link and a title, but the
                    permission it holds is wider, and Google treats it as a restricted permission that its own review may be needed for. Microsoft's
                    app registration must list the wider permissions too. People already connected will be asked to connect again. This choice is logged.
                </div>
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="wideAck" name="wideAck" value="1" <?php echo $modeNow === 'wide' ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="wideAck">I have read the warning and understand the wider permission people will be asked for.</label>
                </div>
            </div>

            <div class="col-12"><button class="btn btn-primary" type="submit">Save</button></div>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>This organisation's own choice</strong></div>
    <div class="card-body">
        <?php
        $orgNow = '';
        $q = App::db()->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ? LIMIT 1');
        if ($q !== false) {
            $k = 'fileLinks.orgMode';
            $sid = Site::id();
            $q->bind_param('si', $k, $sid);
            $q->execute();
            $val = null;
            $q->bind_result($val);
            if ($q->fetch() === true && is_string($val) === true) {
                $orgNow = $val;
            }
            $q->close();
        }
        $limit = LinkedFiles::installationMode();
        ?>
        <p>This organisation may follow the installation (currently <strong><?php echo $h($limit); ?></strong>) or choose something narrower. It can never choose something wider.</p>
        <form method="post" action="<?php echo $h(Site::url('admin/integrations/files/save')); ?>" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
            <input type="hidden" name="section" value="org">
            <div class="col-md-6">
                <select name="orgMode" class="form-select" aria-label="This organisation's choice">
                    <option value="">Follow the installation</option>
                    <?php foreach (LinkedFiles::MODES as $m): ?>
                        <?php if (array_search($m, LinkedFiles::MODES, true) <= array_search($limit, LinkedFiles::MODES, true)): ?>
                            <option value="<?php echo $h($m); ?>" <?php echo $orgNow === $m ? 'selected' : ''; ?>><?php echo $h($m); ?></option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6"><button class="btn btn-outline-primary" type="submit">Save this organisation's choice</button></div>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Where things stand</strong></div>
    <div class="card-body">
        <ul class="mb-0">
            <?php foreach (LinkedFiles::PROVIDERS as $p): ?>
                <li><?php echo $h(LinkedFiles::providerName($p)); ?>:
                    <?php echo LinkedFiles::providerReady($p) === true
                        ? '<span class="badge bg-success">ready</span>'
                        : '<span class="badge bg-secondary">not ready: switched off or details missing</span>'; ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
