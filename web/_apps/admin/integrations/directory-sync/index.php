<?php
// Path: _apps/admin/integrations/directory-sync/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Directory sync 🔄
 * -----------------------------------------------------------------------------
 * Connect an organisation's Microsoft 365 or Google Workspace directory so new
 * people get an account and people who leave the directory are switched off.
 * The settings belong to the open organisation. Nothing is automatic until an
 * administrator turns it on, and it cannot be turned on until a preview of the
 * current connection has been seen (save.php enforces that, not only this page).
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\DirectorySync;
use Portal\Core\I18n;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$db       = App::db();
$siteId   = Site::id();
$s        = DirectorySync::settings($db, $siteId);
$runs     = DirectorySync::recentRuns($db, $siteId, 10);
$provider = isset(DirectorySync::PROVIDERS[$s['provider']]) === true ? $s['provider'] : '';

$configured = DirectorySync::isConfigured($s);
$previewed  = $s['previewedAtUtc'] !== '';
$enabled    = $s['enabled'] === 'true';

$e = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

$csrf = $e(Auth::csrfToken());

$pageTitle   = 'Directory sync';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Directory sync' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $e($flashType !== '' ? $flashType : 'info'); ?>">
        <?php echo $e($flashMsg); ?>
    </div>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-solid fa-people-arrows me-2" aria-hidden="true"></i>Directory sync</h1>
<p class="text-secondary">
    Keep this organisation's accounts in step with your Microsoft 365 or Google Workspace directory:
    people who join the directory get an account, and people who leave it are switched off.
    <a href="<?php echo $e(Site::url('help/directory-sync')); ?>">Read the guide</a>.
</p>

<div class="alert alert-info small">
    <ul class="mb-0">
        <li><strong>Nothing is automatic</strong> until an administrator turns it on, and it cannot be turned on until you have seen a preview.</li>
        <li>People who leave the directory are <strong>switched off, never deleted</strong>. Nothing they did is lost.</li>
        <li>People an administrator switched off are <strong>not brought back</strong> by the sync.</li>
        <li>The sync never touches administrators, erased or merged accounts, or people who belong to other organisations.</li>
    </ul>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Status</strong></div>
    <div class="card-body">
        <div class="portal-data-list">
            <div class="portal-data-row"><div class="portal-data-row-main">Directory:
                <strong><?php echo $e($provider !== '' ? DirectorySync::PROVIDERS[$provider] : 'Not chosen yet'); ?></strong></div></div>
            <div class="portal-data-row"><div class="portal-data-row-main">Connection:
                <?php echo $configured === true ? '<span class="badge bg-success">Complete</span>' : '<span class="badge bg-secondary">Not complete</span>'; ?></div></div>
            <div class="portal-data-row"><div class="portal-data-row-main">Last preview:
                <?php echo $previewed === true ? $e(I18n::formatMoment($s['previewedAtUtc'])) : 'Not yet'; ?></div></div>
            <div class="portal-data-row"><div class="portal-data-row-main">Sync:
                <?php echo $enabled === true ? '<span class="badge bg-success">On</span>' : '<span class="badge bg-secondary">Off</span>'; ?></div></div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Connection and options</strong></div>
    <div class="card-body">
        <form method="post" action="<?php echo $e(Site::url('admin/integrations/directory-sync/save')); ?>" class="row g-3">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">

            <div class="col-12">
                <span class="form-label d-block">Which directory?</span>
                <?php foreach (DirectorySync::PROVIDERS as $key => $label): ?>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="provider" id="dsProvider_<?php echo $e($key); ?>"
                               value="<?php echo $e($key); ?>" <?php echo $provider === $key ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="dsProvider_<?php echo $e($key); ?>"><?php echo $e($label); ?></label>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="col-12">
                <details <?php echo $provider !== 'google' ? 'open' : ''; ?> class="mb-2">
                    <summary><strong>Microsoft 365: what you need to set up first</strong></summary>
                    <ol class="small mt-2">
                        <li>In the Microsoft Entra admin centre, register a new app for this portal.</li>
                        <li>Under API permissions, add the <strong>application</strong> permission <code>User.Read.All</code> (not a "delegated" one).</li>
                        <li>Choose <strong>Grant admin consent</strong>. Nothing works until an administrator has done this.</li>
                        <li>Create a client secret for the app and copy it straight away; Microsoft only shows it once.</li>
                        <li>Copy the tenant ID, the client (application) ID and the secret into the boxes below.</li>
                    </ol>
                </details>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="dsTenant">Microsoft tenant ID</label>
                        <input type="text" id="dsTenant" name="ms365_tenantID" class="form-control font-monospace" maxlength="100" autocomplete="off"
                               value="<?php echo $e($s['ms365.tenantID']); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="dsClient">Microsoft client ID</label>
                        <input type="text" id="dsClient" name="ms365_clientID" class="form-control font-monospace" maxlength="100" autocomplete="off"
                               value="<?php echo $e($s['ms365.clientID']); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="dsSecret">Microsoft client secret
                            <?php echo $s['ms365.clientSecret'] !== '' ? '<span class="badge bg-success">saved</span>' : '<span class="badge bg-secondary">not set</span>'; ?></label>
                        <input type="password" id="dsSecret" name="ms365_clientSecret" class="form-control" autocomplete="new-password"
                               placeholder="<?php echo $s['ms365.clientSecret'] !== '' ? 'Leave blank to keep the saved secret' : ''; ?>">
                        <small class="text-muted">Never shown again once saved.</small>
                    </div>
                </div>
            </div>

            <div class="col-12">
                <details <?php echo $provider === 'google' ? 'open' : ''; ?> class="mb-2">
                    <summary><strong>Google Workspace: what you need to set up first</strong></summary>
                    <ol class="small mt-2">
                        <li>In the Google Cloud console, create a <strong>service account</strong> and download its JSON key.</li>
                        <li>Turn on <strong>domain-wide delegation</strong> for it.</li>
                        <li>In the Google Admin console (Security, API controls, Domain-wide delegation), add the service account's client ID with the scope
                            <code>https://www.googleapis.com/auth/admin.directory.user.readonly</code>.</li>
                        <li>Choose a Google Workspace <strong>administrator</strong> for the service account to act as, and type their e-mail address below.</li>
                        <li>Paste the whole JSON key file into the box below.</li>
                    </ol>
                </details>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="dsAdminEmail">Google administrator e-mail</label>
                        <input type="email" id="dsAdminEmail" name="google_adminEmail" class="form-control" maxlength="255" autocomplete="off"
                               value="<?php echo $e($s['google.adminEmail']); ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="dsKey">Google service-account key (JSON)
                            <?php echo $s['google.serviceAccountJson'] !== '' ? '<span class="badge bg-success">saved</span>' : '<span class="badge bg-secondary">not set</span>'; ?></label>
                        <textarea id="dsKey" name="google_serviceAccountJson" class="form-control font-monospace" rows="4" autocomplete="off"
                                  placeholder="<?php echo $s['google.serviceAccountJson'] !== '' ? 'Leave blank to keep the saved key' : 'Paste the whole JSON file'; ?>"></textarea>
                        <small class="text-muted">Never shown again once saved.</small>
                    </div>
                </div>
            </div>

            <div class="col-12"><hr class="my-1"></div>

            <div class="col-md-6">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="dsCreate" name="createAccounts" value="1" <?php echo $s['createAccounts'] === 'true' ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="dsCreate">Create accounts for new people in the directory</label>
                </div>
                <div class="form-check mt-2">
                    <input type="checkbox" class="form-check-input" id="dsLeavers" name="switchOffLeavers" value="1" <?php echo $s['switchOffLeavers'] === 'true' ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="dsLeavers">Switch off people who leave the directory</label>
                </div>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="dsGrace">Wait this many hours first</label>
                <input type="number" id="dsGrace" name="graceHours" class="form-control" min="0" max="720" value="<?php echo $e($s['graceHours']); ?>">
                <small class="text-muted">How long somebody must be missing before they are switched off.</small>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="dsMax">Safety limit (per cent)</label>
                <input type="number" id="dsMax" name="maxSwitchOffPercent" class="form-control" min="1" max="100" value="<?php echo $e($s['maxSwitchOffPercent']); ?>">
                <small class="text-muted">If more people than this would be switched off at once, nobody is.</small>
            </div>

            <div class="col-12">
                <div class="form-check form-switch">
                    <input type="checkbox" class="form-check-input" role="switch" id="dsEnabled" name="enabled" value="1"
                           <?php echo $enabled === true ? 'checked' : ''; ?>
                           <?php echo ($configured === false || $previewed === false) && $enabled === false ? 'disabled' : ''; ?>>
                    <label class="form-check-label" for="dsEnabled">Turn on directory sync (it then runs by itself every night)</label>
                </div>
                <?php if ($configured === false || $previewed === false): ?>
                    <small class="text-muted">This can be turned on once the connection is complete and you have pressed Preview. Changing the connection turns it off again.</small>
                <?php endif; ?>
            </div>

            <div class="col-12">
                <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i>Save settings</button>
            </div>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Preview and run</strong></div>
    <div class="card-body">
        <p class="small text-secondary">
            A preview reads the directory and shows who would be created or switched off. It changes nothing.
            Save any changes above first.
        </p>
        <div class="d-flex flex-wrap gap-3 align-items-start">
            <form method="post" action="<?php echo $e(Site::url('admin/integrations/directory-sync/preview')); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <button class="btn btn-outline-primary" type="submit" <?php echo $configured === false ? 'disabled' : ''; ?>>
                    <i class="fa-solid fa-eye me-1" aria-hidden="true"></i>Preview
                </button>
            </form>
            <?php if ($enabled === true): ?>
                <form method="post" action="<?php echo $e(Site::url('admin/integrations/directory-sync/run')); ?>"
                      data-confirm="Run the directory sync now? Accounts will be created and people who left will be switched off, as in the last preview.">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                    <button class="btn btn-warning" type="submit"><i class="fa-solid fa-play me-1" aria-hidden="true"></i>Run now</button>
                    <div class="form-check mt-2 small">
                        <input type="checkbox" class="form-check-input" id="dsLarge" name="confirmLarge" value="1">
                        <label class="form-check-label" for="dsLarge">I have checked the preview and accept switching off a large number of people</label>
                    </div>
                </form>
            <?php else: ?>
                <span class="small text-muted align-self-center">Run now appears once the sync is turned on.</span>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>Last 10 runs</strong></div>
    <div class="card-body">
        <?php if (count($runs) === 0): ?>
            <p class="text-muted small mb-0">Nothing has run yet.</p>
        <?php else: ?>
            <div class="portal-data-list">
                <?php foreach ($runs as $run):
                    $kindWord = ['preview' => 'Preview', 'scheduled' => 'Nightly run', 'manual' => 'Run now'][(string) $run['kind']] ?? 'Run';
                    $outcome  = (string) $run['outcome'];
                    $badge    = $outcome === 'ok' ? 'bg-success' : ($outcome === 'failed' ? 'bg-danger' : 'bg-warning text-dark');
                    $reasonTx = DirectorySync::REASONS[(string) $run['reason']] ?? '';
                    ?>
                    <div class="portal-data-row">
                        <div class="portal-data-row-main">
                            <strong><?php echo $e($kindWord); ?></strong>
                            <span class="badge <?php echo $e($badge); ?> ms-1"><?php echo $e($outcome === 'ok' ? 'Done' : ($outcome === 'failed' ? 'Failed' : 'Not run')); ?></span>
                            <span class="text-muted small ms-2"><?php echo $e(I18n::formatMoment((string) $run['startedAtUtc'])); ?></span>
                            <div class="small text-muted">
                                <?php echo $e((int) $run['directoryCount']); ?> in the directory &middot;
                                <?php echo $e((int) $run['createdCount']); ?> created &middot;
                                <?php echo $e((int) $run['switchedOffCount']); ?> switched off &middot;
                                <?php echo $e((int) $run['switchedOnCount']); ?> switched back on &middot;
                                <?php echo $e((int) $run['heldBackCount']); ?> left alone
                            </div>
                            <?php if ($reasonTx !== ''): ?>
                                <div class="small text-danger"><?php echo $e($reasonTx); ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
