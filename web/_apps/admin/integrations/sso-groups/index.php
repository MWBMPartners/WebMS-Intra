<?php
// Path: _apps/admin/integrations/sso-groups/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Sign-in groups: roles from Microsoft groups 🔑👥
 * -----------------------------------------------------------------------------
 * Where an administrator says "people in THIS Microsoft group get THIS role",
 * chooses off / preview / on, sees what preview would change, and tries a list
 * of group ids without involving anybody ("what would these give?").
 *
 * Everything that decides is in `Portal\Core\SsoGroupRoles`; this page only
 * draws it. Saving is `save.php`. Settings are read from THIS organisation's
 * own row (`SsoGroupRoles::modeFor()`), never from the merged settings.
 *
 * Google (D-260) has its own card at the bottom: its own mode and its own rules,
 * which name a group by its e-mail address. Google's sign-in token carries no
 * groups, so the card also says whether the Google service account (Admin,
 * Integrations, Google directory) is set up, and offers no switch until it is.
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
use Portal\Core\SsoGroupRoles;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$db      = App::db();
$siteId  = Site::id();
$mode    = SsoGroupRoles::modeFor($db, $siteId);
$absent  = SsoGroupRoles::absentMeansNone($db, $siteId);
$reserved = SsoGroupRoles::reservedKeysFor($db, $siteId);

// 🏷️ The organisation's roles, with the ones a sign-in may not hand out marked.
$roles = [];
$rs = $db->prepare('SELECT `roleKey`, `roleName` FROM `tblRoles` WHERE `siteID` = ? ORDER BY `roleName`');
$rs->bind_param('i', $siteId);
$rs->execute();
$rr = $rs->get_result();
while (($r = $rr->fetch_assoc()) !== null) {
    $roles[(string) $r['roleKey']] = (string) $r['roleName'];
}
$rs->close();

// 📋 The rules written so far.
$maps = [];
$prov = SsoGroupRoles::PROVIDER_MS;
$ms = $db->prepare('SELECT `mapID`, `groupRef`, `groupLabel`, `roleKey`, `createdAt` FROM `tblSsoGroupRoleMap` WHERE `siteID` = ? AND `provider` = ? ORDER BY `groupLabel`, `groupRef`');
$ms->bind_param('is', $siteId, $prov);
$ms->execute();
$mr = $ms->get_result();
while (($r = $mr->fetch_assoc()) !== null) {
    $maps[] = $r;
}
$ms->close();

// 🔑👥 Google: its mode, its readiness, and its own rules.
$gMode     = SsoGroupRoles::modeFor($db, $siteId, SsoGroupRoles::PROVIDER_GOOGLE);
$gSettings = is_array($SETTINGS ?? null) === true ? $SETTINGS : [];
$gReady    = GoogleDirectory::credentials($gSettings) !== null;
$gSource   = GoogleDirectory::credentialSource($gSettings, InstallationSettings::layer());
$gBlocked  = DirectorySync::whyNotAllowed($gSource, App::isRootAdmin(), DirectorySync::PROVIDER_GOOGLE);
$gMaps     = [];
$gProv     = SsoGroupRoles::PROVIDER_GOOGLE;
$gs = $db->prepare('SELECT `mapID`, `groupRef`, `groupLabel`, `roleKey` FROM `tblSsoGroupRoleMap` WHERE `siteID` = ? AND `provider` = ? ORDER BY `groupLabel`, `groupRef`');
$gs->bind_param('is', $siteId, $gProv);
$gs->execute();
$gr = $gs->get_result();
while (($r = $gr->fetch_assoc()) !== null) {
    $gMaps[] = $r;
}
$gs->close();

// 👀 What preview has written down, and how many holdings a group has given.
$wouldChange = [];
$pv = $db->prepare(
    "SELECT g.`state`, u.`fullName`, r.`roleName` FROM `tblSsoGroupRoleGrant` g "
    . 'INNER JOIN `tblUsers` u ON u.`userID` = g.`userID` INNER JOIN `tblRoles` r ON r.`roleID` = g.`roleID` '
    . "WHERE g.`siteID` = ? AND g.`state` IN ('would_add', 'would_remove') ORDER BY u.`fullName`, r.`roleName` LIMIT 200"
);
$pv->bind_param('i', $siteId);
$pv->execute();
$pr = $pv->get_result();
while (($r = $pr->fetch_assoc()) !== null) {
    $wouldChange[] = $r;
}
$pv->close();

$givenCount = 0;
$gc = $db->prepare("SELECT COUNT(*) AS n FROM `tblSsoGroupRoleGrant` WHERE `siteID` = ? AND `state` = 'applied'");
$gc->bind_param('i', $siteId);
$gc->execute();
$givenCount = (int) ($gc->get_result()->fetch_assoc()['n'] ?? 0);
$gc->close();

// 🧪 "Try it": which roles would these groups give? Reads only; changes nothing.
$tryText   = (isset($_GET['try']) === true && is_string($_GET['try']) === true) ? substr($_GET['try'], 0, 8000) : '';
$tryResult = null;
if (trim($tryText) !== '') {
    $ids = [];
    $bad = 0;
    foreach (preg_split('/[\s,;]+/', $tryText) ?: [] as $piece) {
        if ($piece === '') {
            continue;
        }
        $id = SsoGroupRoles::normaliseGroupId($piece);
        if ($id === '') {
            $bad++;
        } else {
            $ids[] = $id;
        }
    }
    $plan = SsoGroupRoles::plan(SsoGroupRoles::mappingsFor($db, $siteId), $ids, [], [], $reserved);
    $tryResult = ['groups' => count($ids), 'bad' => $bad, 'would' => $plan['grant'], 'refused' => $plan['refused']];
}

$csrf = Auth::csrfToken();
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? 'info');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
$saveUrl = Site::url('admin/integrations/sso-groups/save');

$pageTitle   = 'Sign-in groups';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), 'Sign-in groups' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-users-gear me-2" aria-hidden="true"></i>Sign-in groups</h1>
<p class="text-secondary">
    Give people their roles from the groups they already belong to in Microsoft 365 or Google Workspace, instead of setting each person
    up by hand. You say "members of this group get this role"; each time someone signs in with Microsoft or Google, the portal
    checks their groups and lines their roles up. Microsoft is sections 1 to 4; Google is section 5.
</p>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $e($flashType); ?>" role="alert"><?php echo $e($flashMsg); ?></div>
<?php endif; ?>

<div class="alert alert-light border">
    <strong>New to this?</strong> Follow the
    <a href="<?php echo $e(Site::url('admin/integrations/sso-guide/microsoft')); ?>">step-by-step Microsoft 365 guide</a>
    first. It covers connecting Microsoft sign-in and getting Microsoft to send the group list.
    A company's own on-site Active Directory reaches the portal only after Microsoft's "Entra Connect" tool has copied its
    groups up to Microsoft 365; the portal never talks to Active Directory directly.
</div>

<?php $installAllows = SsoGroupRoles::installationAllows(); ?>
<?php if ($installAllows === false): ?>
<div class="alert alert-warning">
    <i class="fa-solid fa-lock me-1"></i>
    The administrator of the whole installation has switched sign-in groups off for every organisation, so they stay off
    here whatever is chosen below. Roles already given by a group stay as they are.
</div>
<?php endif; ?>
<?php if (App::isRootAdmin() === true): ?>
<div class="card mb-4">
    <div class="card-header"><strong>Whole installation (global administrators only)</strong></div>
    <div class="card-body">
        <form method="POST" action="<?php echo $e($saveUrl); ?>" class="d-flex align-items-center gap-3">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="set_installation_allowed">
            <input type="hidden" name="allowed" value="<?php echo $installAllows === true ? '0' : '1'; ?>">
            <span class="small">Organisations on this installation <?php echo $installAllows === true ? 'may' : 'may not'; ?> use sign-in groups.</span>
            <button type="submit" class="btn btn-sm btn-outline-<?php echo $installAllows === true ? 'danger' : 'primary'; ?>"><?php echo $installAllows === true ? 'Forbid for every organisation' : 'Allow again'; ?></button>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong>1. Switch it on</strong>
        <span class="badge bg-<?php echo $mode === 'on' ? 'success' : ($mode === 'preview' ? 'info' : 'secondary'); ?>">
            <?php echo $mode === 'on' ? 'On' : ($mode === 'preview' ? 'Preview only' : 'Off'); ?>
        </span>
    </div>
    <div class="card-body">
        <form method="POST" action="<?php echo $e($saveUrl); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="set_mode">
            <div class="form-check mb-2">
                <input class="form-check-input" type="radio" name="mode" id="ssog-off" value="off"<?php echo $mode === 'off' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="ssog-off"><strong>Off.</strong> Groups are ignored. Roles are given by hand, as before.</label>
            </div>
            <div class="form-check mb-2">
                <input class="form-check-input" type="radio" name="mode" id="ssog-preview" value="preview"<?php echo $mode === 'preview' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="ssog-preview"><strong>Preview.</strong> Safe to try first. As people sign in, the portal
                    writes down what it <em>would</em> change (see section 3) and changes nothing.</label>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="radio" name="mode" id="ssog-on" value="on"<?php echo $mode === 'on' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="ssog-on"><strong>On.</strong> Roles follow groups each time someone signs in with Microsoft.</label>
            </div>
            <button type="submit" class="btn btn-primary">Save</button>
        </form>
        <hr>
        <p class="small text-secondary mb-2">
            <strong>What the portal never does:</strong> it never changes a role you gave by hand, it never gives a role that opens
            something only a person should hand out (the public website set-up, deciding what an erasure keeps, merging accounts),
            and it can never make anybody a global administrator. It only takes away a role that a group gave. Changes
            happen when the person next signs in with Microsoft, not the moment you change a group.
        </p>
        <p class="small text-secondary mb-0">
            Roles given by a group at the moment: <strong><?php echo (int) $givenCount; ?></strong>.
        </p>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>2. Which group gives which role</strong></div>
    <div class="card-body">
        <?php if (count($maps) === 0): ?>
            <p class="text-muted">No rules yet. Add the first one below.</p>
        <?php else: ?>
            <div class="portal-data-list mb-3">
                <?php foreach ($maps as $m): ?>
                    <?php $isRefusedNow = SsoGroupRoles::roleIsRefused((string) $m['roleKey'], $reserved); ?>
                    <div class="row py-2 border-bottom align-items-center">
                        <div class="col-md-5">
                            <strong><?php echo $e((string) ($m['groupLabel'] ?? '(no name given)')); ?></strong>
                            <div class="small text-muted font-monospace"><?php echo $e((string) $m['groupRef']); ?></div>
                        </div>
                        <div class="col-md-4">
                            gives <strong><?php echo $e($roles[(string) $m['roleKey']] ?? (string) $m['roleKey']); ?></strong>
                            <?php if ($isRefusedNow === true): ?>
                                <div class="small text-danger">This role can no longer be given by a group, so this rule does nothing.</div>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-3 text-md-end">
                            <form method="POST" action="<?php echo $e($saveUrl); ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                                <input type="hidden" name="action" value="delete_mapping">
                                <input type="hidden" name="mapID" value="<?php echo (int) $m['mapID']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <h2 class="h6">Add a rule</h2>
        <form method="POST" action="<?php echo $e($saveUrl); ?>" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="add_mapping">
            <div class="col-md-5">
                <label class="form-label" for="ssog-group">Group ID</label>
                <input class="form-control font-monospace" type="text" id="ssog-group" name="groupRef" required maxlength="64"
                       placeholder="0a1b2c3d-1111-2222-3333-444455556666" autocomplete="off">
                <div class="form-text">In Microsoft Entra, open the group and copy its <em>Object ID</em>. Type or paste it here.</div>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="ssog-label">A name to remember it by</label>
                <input class="form-control" type="text" id="ssog-label" name="groupLabel" maxlength="150" placeholder="e.g. Finance team">
                <div class="form-text">For you only. The portal matches on the ID.</div>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="ssog-role">Role it gives</label>
                <select class="form-select" id="ssog-role" name="roleKey" required>
                    <option value="">Choose a role…</option>
                    <?php foreach ($roles as $key => $name): ?>
                        <?php if (SsoGroupRoles::roleIsRefused($key, $reserved) === true) { continue; } ?>
                        <option value="<?php echo $e($key); ?>"><?php echo $e($name); ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">Roles that only a person should hand out are not listed.</div>
            </div>
            <div class="col-12"><button type="submit" class="btn btn-outline-primary">Add rule</button></div>
        </form>

        <hr>
        <h2 class="h6">Try a list of groups (changes nothing)</h2>
        <form method="GET" action="<?php echo $e(Site::url('admin/integrations/sso-groups')); ?>">
            <label class="form-label" for="ssog-try">Paste group IDs, one per line. See which roles they would give.</label>
            <textarea class="form-control font-monospace mb-2" id="ssog-try" name="try" rows="3"><?php echo $e($tryText); ?></textarea>
            <button type="submit" class="btn btn-sm btn-outline-secondary">Show what they would give</button>
        </form>
        <?php if ($tryResult !== null): ?>
            <div class="mt-3 small" role="status">
                <?php echo (int) $tryResult['groups']; ?> group ID(s) read<?php echo $tryResult['bad'] > 0 ? ', ' . (int) $tryResult['bad'] . ' skipped because they are not group IDs' : ''; ?>.
                <?php if (count($tryResult['would']) === 0): ?>
                    No role would be given.
                <?php else: ?>
                    They would give:
                    <?php echo $e(implode(', ', array_map(static fn (string $k): string => $roles[$k] ?? $k, $tryResult['would']))); ?>.
                <?php endif; ?>
                <?php if (count($tryResult['refused']) > 0): ?>
                    <br>These rules are ignored because the role cannot be given by a group:
                    <?php echo $e(implode(', ', array_map(static fn (string $k): string => $roles[$k] ?? $k, $tryResult['refused']))); ?>.
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>3. What preview would change</strong></div>
    <div class="card-body">
        <?php if ($mode !== 'preview' && $gMode !== 'preview'): ?>
            <p class="text-muted mb-0">Switch to <em>Preview</em> (Microsoft above, or Google in section 5). As people sign in, what would change appears here.</p>
        <?php elseif (count($wouldChange) === 0): ?>
            <p class="text-muted mb-0">Nothing to show yet. Either nobody has signed in with Microsoft since you turned preview on, or nobody's roles would change.</p>
        <?php else: ?>
            <div class="portal-data-list">
                <?php foreach ($wouldChange as $w): ?>
                    <div class="row py-2 border-bottom">
                        <div class="col-md-5"><strong><?php echo $e((string) $w['fullName']); ?></strong></div>
                        <div class="col-md-7">
                            would <?php echo $w['state'] === 'would_add' ? '<span class="text-success">be given</span>' : '<span class="text-danger">lose</span>'; ?>
                            <?php echo $e((string) $w['roleName']); ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><strong>4. If Microsoft sends no group list</strong></div>
    <div class="card-body">
        <p class="small text-secondary">
            Microsoft leaves the group list out completely for a person who is in no group. The portal cannot tell that apart
            from "your Microsoft app has not been set up to send groups", so by default it changes nothing in that case. Tick
            this only once the guide's group step is done and you have seen it work, so that leaving the last group takes the role away.
            If a person is in too many groups for Microsoft to list them, nothing is changed for them either way.
            Nor is anything changed when the sign-in lists group <em>names</em> instead of group IDs: the portal needs the ID kind (see the Microsoft guide).
        </p>
        <form method="POST" action="<?php echo $e($saveUrl); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="set_absent">
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" name="absentMeansNone" id="ssog-absent" value="1"<?php echo $absent === true ? ' checked' : ''; ?>>
                <label class="form-check-label" for="ssog-absent">My Microsoft app sends groups: no list means the person is in no group.</label>
            </div>
            <button type="submit" class="btn btn-sm btn-primary">Save</button>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong><i class="fa-brands fa-google me-1" aria-hidden="true"></i>5. Google Workspace groups</strong>
        <span class="badge bg-<?php echo $gMode === 'on' ? 'success' : ($gMode === 'preview' ? 'info' : 'secondary'); ?>">
            <?php echo $gMode === 'on' ? 'On' : ($gMode === 'preview' ? 'Preview only' : 'Off'); ?>
        </span>
    </div>
    <div class="card-body">
        <p class="small text-secondary">
            Google's sign-in does not tell the portal which groups a person is in, so the portal asks Google for them each time somebody signs in
            with Google, using a read-only "service account" that a Google administrator sets up once
            (<a href="<?php echo $e(Site::url('admin/integrations/google-directory')); ?>">step-by-step guide</a>). It uses the groups the person is a
            <em>direct</em> member of, so name the group people are really put in. If Google cannot be asked, or does not know the person
            (Google may answer with an error, or with an empty list for an address outside your Workspace, such as a personal Gmail account: an empty list is read as "in no group", which is harmless because nobody outside your Workspace can hold a role from a Google group), <strong>nothing is changed</strong> for them in the error cases. The same safety rules apply as for Microsoft above.
        </p>
        <?php if ($gBlocked !== null): ?>
            <div class="alert alert-warning" role="alert"><?php echo $e($gBlocked); ?></div>
        <?php endif; ?>
        <?php if ($gReady === false): ?>
            <div class="alert alert-warning">The Google service account is not set up yet, so there is nothing to switch on.
                <a href="<?php echo $e(Site::url('admin/integrations/google-directory')); ?>">Set it up first</a>.</div>
        <?php endif; ?>
        <form method="POST" action="<?php echo $e($saveUrl); ?>" class="mb-3">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="set_mode_google">
            <div class="form-check mb-2">
                <input class="form-check-input" type="radio" name="mode" id="ssog-g-off" value="off"<?php echo $gMode === 'off' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="ssog-g-off"><strong>Off.</strong> Google groups are ignored.</label>
            </div>
            <div class="form-check mb-2">
                <input class="form-check-input" type="radio" name="mode" id="ssog-g-preview" value="preview"<?php echo $gMode === 'preview' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="ssog-g-preview"><strong>Preview.</strong> As people sign in with Google the portal writes down what it <em>would</em> change (shown in section 3) and changes nothing.</label>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="radio" name="mode" id="ssog-g-on" value="on"<?php echo $gMode === 'on' ? ' checked' : ''; ?>>
                <label class="form-check-label" for="ssog-g-on"><strong>On.</strong> Roles follow Google groups each time someone signs in with Google.</label>
            </div>
            <button type="submit" class="btn btn-primary"<?php echo ($gBlocked !== null) ? ' disabled' : ''; ?>>Save</button>
        </form>

        <h2 class="h6">Which Google group gives which role</h2>
        <?php if (count($gMaps) === 0): ?>
            <p class="text-muted">No Google rules yet.</p>
        <?php else: ?>
            <div class="portal-data-list mb-3">
                <?php foreach ($gMaps as $m): ?>
                    <?php $gRefused = SsoGroupRoles::roleIsRefused((string) $m['roleKey'], $reserved); ?>
                    <div class="row py-2 border-bottom align-items-center">
                        <div class="col-md-5">
                            <strong><?php echo $e((string) ($m['groupLabel'] ?? '(no name given)')); ?></strong>
                            <div class="small text-muted font-monospace"><?php echo $e((string) $m['groupRef']); ?></div>
                        </div>
                        <div class="col-md-4">
                            gives <strong><?php echo $e($roles[(string) $m['roleKey']] ?? (string) $m['roleKey']); ?></strong>
                            <?php if ($gRefused === true): ?>
                                <div class="small text-danger">This role can no longer be given by a group, so this rule does nothing.</div>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-3 text-md-end">
                            <form method="POST" action="<?php echo $e($saveUrl); ?>" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
                                <input type="hidden" name="action" value="delete_mapping">
                                <input type="hidden" name="mapID" value="<?php echo (int) $m['mapID']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <h2 class="h6">Add a Google rule</h2>
        <form method="POST" action="<?php echo $e($saveUrl); ?>" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?php echo $e($csrf); ?>">
            <input type="hidden" name="action" value="add_mapping_google">
            <div class="col-md-5">
                <label class="form-label" for="ssog-g-group">Group e-mail address</label>
                <input class="form-control font-monospace" type="email" id="ssog-g-group" name="groupRef" required maxlength="254"
                       placeholder="finance-team@yourdomain.org" autocomplete="off">
                <div class="form-text">In the Google Admin console open <em>Directory</em>, <em>Groups</em>, and copy the group's e-mail address.</div>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="ssog-g-label">A name to remember it by</label>
                <input class="form-control" type="text" id="ssog-g-label" name="groupLabel" maxlength="150" placeholder="e.g. Finance team">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="ssog-g-role">Role it gives</label>
                <select class="form-select" id="ssog-g-role" name="roleKey" required>
                    <option value="">Choose a role…</option>
                    <?php foreach ($roles as $key => $name): ?>
                        <?php if (SsoGroupRoles::roleIsRefused($key, $reserved) === true) { continue; } ?>
                        <option value="<?php echo $e($key); ?>"><?php echo $e($name); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12"><button type="submit" class="btn btn-outline-primary"<?php echo ($gBlocked !== null) ? ' disabled' : ''; ?>>Add Google rule</button></div>
        </form>
        <p class="small text-secondary mt-3 mb-0">
            If one role is given by both a Microsoft group and a Google group, losing one of them can take the role away until the person next signs in with the other.
        </p>
    </div>
</div>

<?php $dsWhich = 'both'; require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'directory-sources.php'; ?>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
