<?php
// Path: _apps/admin/integrations/sso-gate/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Who may sign in with Microsoft 🚪
 * -----------------------------------------------------------------------------
 * An organisation's optional list of Microsoft groups: when it is on, only
 * people in a listed group may sign in with Microsoft. Everything that decides
 * is in `Portal\Core\SsoGroupGate`; this page only draws it and `save.php`
 * saves it. Any administrator of the open organisation may change it (the
 * settings are that organisation's own rows). It judges Microsoft sign-ins
 * only: Google carries no groups, and passwords and passkeys are not judged.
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
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\SsoGroupGate;
use Portal\Core\SsoGroupRoles;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$pageTitle   = 'Who may sign in with Microsoft';
$pageSection = 'admin';
$breadcrumbs = [
    'Dashboard'    => Site::url(''),
    'Admin'        => Site::url('admin'),
    'Integrations' => Site::url('admin/integrations'),
    'Who may sign in' => '',
];

$esc    = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$siteId = Site::id();

$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? '');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

$gateOn       = SsoGroupGate::isOn($mysqli, $siteId);
$gateGroups   = SsoGroupGate::allowedFor($mysqli, $siteId);
$gateTenantOk = SsoGroupRoles::normaliseGroupId((string) ($SETTINGS['auth']['ms365']['tenantID'] ?? '')) !== '';

$csrf = Auth::csrfToken();
$post = Site::url('admin/integrations/sso-gate/save');

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="mb-4">
    <h1 class="mb-1"><i class="fa-solid fa-door-closed me-2" aria-hidden="true"></i>Who may sign in with Microsoft</h1>
    <p class="text-secondary mb-0">Keep shared mailboxes, service accounts and other people in your directory out, by listing the groups whose members may sign in.</p>
</div>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $esc($flashType !== '' ? $flashType : 'info'); ?>" role="alert"><?php echo $esc($flashMsg); ?></div>
<?php endif; ?>

<div class="card mb-4" id="who-may-sign-in">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-0">Who may sign in with Microsoft</h2>
        <span class="badge bg-<?php echo $gateOn === true ? 'warning text-dark' : 'secondary'; ?>" data-gate-state="<?php echo $gateOn === true ? 'on' : 'off'; ?>"><?php echo $gateOn === true ? 'Only listed groups' : 'Everybody the directory lets through'; ?></span>
    </div>
    <div class="card-body">
        <p class="small text-secondary">
            Your Microsoft directory may hold shared mailboxes, service accounts and people who should not use this portal.
            List the groups whose members may sign in, then switch the list on: a Microsoft sign-in from anybody in none of them is refused, before any account is looked at.
            <strong>If Microsoft does not send a list of a person's groups, they are refused too</strong> (the groups step on
            <a href="<?php echo $esc(Site::url('admin/integrations/sso-guide/microsoft')); ?>">Set up sign-in</a> must be done first, and the Tenant ID must be set).
            Add your own group first, so you are not locked out of Microsoft sign-in yourself.
            It judges a <strong>sign-in</strong>: taking somebody out of a group stops their next Microsoft sign-in, but does not end a session already open or remove a password or passkey they added; switch their account off for that.
            If your portal serves several organisations, a sign-in is judged by every organisation the person belongs to that has its list on.
            This covers Microsoft only: Google sends no groups, so for Google switch off new accounts and invite the people you want. Local passwords and passkeys are not affected.
        </p>
        <?php if ($gateTenantOk === false): ?>
            <div class="alert alert-warning small" role="alert" data-gate-tenant-warning="1">The Microsoft Tenant ID in Settings is not a single directory ID (it is empty, or says "common"). With the list on, <strong>every</strong> Microsoft sign-in would be refused until it is set.</div>
        <?php endif; ?>
        <?php if ($gateGroups === []): ?>
            <p class="text-secondary">No groups listed yet.</p>
        <?php else: ?>
            <div class="portal-data-list mb-3">
                <?php foreach ($gateGroups as $g): ?>
                    <div class="portal-data-row">
                        <div class="col-12 col-md-8"><span class="fw-semibold"><?php echo $esc($g['groupLabel'] !== '' ? $g['groupLabel'] : 'Unnamed group'); ?></span>
                            <div class="small font-monospace text-secondary"><?php echo $esc($g['groupKey']); ?></div></div>
                        <div class="col-12 col-md-4 text-md-end">
                            <form method="POST" action="<?php echo $esc($post); ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo $esc($csrf); ?>">
                                <input type="hidden" name="action" value="remove">
                                <input type="hidden" name="allowID" value="<?php echo (int) $g['allowID']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger" data-confirm="Remove this group from the list? Its members can no longer sign in with Microsoft while the list is on.">Remove</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <form method="POST" action="<?php echo $esc($post); ?>" class="row g-2 mb-3">
            <input type="hidden" name="csrf_token" value="<?php echo $esc($csrf); ?>">
            <input type="hidden" name="action" value="add">
            <div class="col-12 col-md-5">
                <label class="form-label small fw-semibold" for="gg-key">Group ID</label>
                <input type="text" class="form-control font-monospace" id="gg-key" name="groupKey" required maxlength="36" autocomplete="off" placeholder="0a1b2c3d-4e5f-6789-abcd-ef0123456789">
            </div>
            <div class="col-12 col-md-5">
                <label class="form-label small fw-semibold" for="gg-label">Your name for it</label>
                <input type="text" class="form-control" id="gg-label" name="groupLabel" maxlength="100" placeholder="Portal users">
            </div>
            <div class="col-12 col-md-2 d-flex align-items-end"><button type="submit" class="btn btn-primary w-100">Add</button></div>
        </form>
        <form method="POST" action="<?php echo $esc($post); ?>" class="d-flex flex-column flex-sm-row gap-2">
            <input type="hidden" name="csrf_token" value="<?php echo $esc($csrf); ?>">
            <input type="hidden" name="action" value="enabled">
            <select class="form-select" name="choice" aria-label="Only listed groups may sign in with Microsoft">
                <option value="0"<?php echo $gateOn === false ? ' selected' : ''; ?>>Off: anybody the directory lets through</option>
                <option value="1"<?php echo $gateOn === true ? ' selected' : ''; ?>>On: only people in the listed groups</option>
            </select>
            <button type="submit" class="btn btn-primary">Save</button>
        </form>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
