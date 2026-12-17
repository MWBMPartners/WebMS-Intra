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
 * Google is shown as "not available yet" and says why, rather than offering a
 * control that does nothing.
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
    Give people their roles from the groups they already belong to in Microsoft 365, instead of setting each person
    up by hand. You say "members of this group get this role"; each time someone signs in with Microsoft, the portal
    checks their groups and lines their roles up.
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
        <?php if ($mode !== 'preview'): ?>
            <p class="text-muted mb-0">Switch to <em>Preview</em> above. As people sign in with Microsoft, what would change appears here.</p>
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

<div class="card mb-4 border-secondary">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong><i class="fa-brands fa-google me-1" aria-hidden="true"></i>Google Workspace groups</strong>
        <span class="badge bg-secondary">Not available yet</span>
    </div>
    <div class="card-body small text-secondary">
        Google's sign-in does not tell the portal which groups a person is in. Reading them needs a separate Google service that
        an administrator of your Google Workspace has to approve, and the portal does not have that yet, so there is nothing to
        switch on here. Google sign-in itself still works. You can set it up with the
        <a href="<?php echo $e(Site::url('admin/integrations/sso-guide/google')); ?>">Google Workspace guide</a>, and give roles by hand.
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
