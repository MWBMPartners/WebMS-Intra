<?php
// Path: _apps/admin/roles/index.php
/**
 * -----------------------------------------------------------------------------
 * Roles 🏷️ (#516)
 * -----------------------------------------------------------------------------
 * Manage THIS organisation's own list of roles: rename the standard ones
 * (treasurer, expense approver, care team, and the rest of the standard
 * every organisation starts with), or add roles of the organisation's own.
 *
 * Granting a role to a specific person happens on the members page
 * (`/admin/users`, the "Roles" button on each row) — this page only
 * manages the LIST itself: what roles exist, what they are called, and
 * one sentence describing each.
 *
 * WHAT THIS PAGE DELIBERATELY DOES NOT SHOW
 * -------------------------------------------------------------------------
 * Leadership positions (elders, deacons, and so on) — those live under the
 * separate Leadership app, which is about who holds a POSITION in the
 * congregation, not who may open a confidential register or approve an
 * expense claim. The two are easy to confuse because both use the word
 * "role" in everyday speech; this page is only ever about ACCESS.
 *
 * WHAT THIS PAGE CANNOT DO
 * -------------------------------------------------------------------------
 * It cannot delete a STANDARD role (`isStandard = 1`) — every organisation
 * keeps the same keys every `App::hasRole()` call site relies on; rename one
 * instead if the standard wording does not fit. (This line used to say "across
 * 61 files" and the real figure was never checked again; count them with
 * `grep -rlE "App::hasRole\(" web --include='*.php' | wc -l`.) It
 * cannot delete any role, standard or not, while somebody still holds it —
 * remove it from them first, on the members page. Nor can it delete a role
 * that is the LAST one opening a capability (#727): the set would be left
 * empty without anybody confirming that, so it says which door to point
 * elsewhere first.
 *
 * WHO CAN OPEN WHAT (#727)
 * -------------------------------------------------------------------------
 * Below the role list, each gated "capability" named in
 * `Portal\Core\Capabilities` can be pointed at any of this organisation's
 * roles, its own ones included. Holding any ONE of the ticked roles opens the
 * door. Ticking none is allowed and needs its own confirmation, because what
 * it costs differs from door to door. A global administrator also sees which
 * doors the INSTALLATION reserves to itself.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026 MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/516
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Capabilities;
use Portal\Core\InstallationSettings;
use Portal\Core\PublicWebsiteSetup;
use Portal\Core\Roles;
use Portal\Core\Router;
use Portal\Core\Site;

// 🛡️ Any administrator of the organisation currently open may manage its
//    own role list (owner decision, #516 plan Q7) — the same gate every
//    other admin/* page uses; a global administrator passes it everywhere
//    because App::isAdmin() already gives them that.
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$siteId = Site::id();
$site   = Site::current();

// 📌 Page metadata
$pageTitle   = 'Roles';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Roles' => ''];

// 📋 Every role this organisation has, with how many people hold it.
$roles = Roles::forSite($mysqli, $siteId);
$holderCounts = [];
foreach ($roles as $role) {
    $holderCounts[$role['roleID']] = Roles::countHolders($mysqli, $role['roleID'], $siteId);
}

// 🚪 WHO CAN OPEN WHAT (#727).
//
// The installation-wide layer is read through `InstallationSettings`, NEVER
// through `App::settings()`. #674's fault is this exact shape: `$SETTINGS` is
// already merged by the time a page runs, so a box filled from it shows the
// OPEN ORGANISATION's value while a Save writing `siteID IS NULL` writes the
// INSTALLATION's — one press of Save on an untouched form and it is
// everybody's.
//
// `layerOrNull()` and not `layer()`, because `Capabilities::installationLocks()`
// treats "we cannot tell" as everything locked, which is the safe direction
// between two parties. An empty array would read as "nothing is locked".
$capInstallationLayer = InstallationSettings::layerOrNull();

// Asked once and used for the notice: the two tables arrive with migration 243,
// and files reach a server before anybody presses "Run migrations" (#694). Until
// then every capability is "as shipped" and the page says so plainly rather than
// offering a Save that could not store anything.
$capStorageReady = Capabilities::storageExists($mysqli);

// 🛠️ D-093 (#493 P3): only a global administrator of this organisation (or of
//    the installation) may change which roles open "Set up the public
//    website". Asked of `PublicWebsiteSetup`, the ONE place the rule is — the
//    save handler asks it again, because the page is never the boundary. The
//    viewer's own account number, read from the session the router has
//    already checked.
$capViewerId = (int) ($_SESSION['user_id'] ?? 0);
// The roles that open it now, which this viewer may not delete either (deleting
// one takes it out of the set). Empty for a global administrator.
$capSetUpLockedRoles = PublicWebsiteSetup::mayHandOut($mysqli, $capViewerId, $siteId) === true
    ? []
    : PublicWebsiteSetup::rolesThatOpenSetUp($mysqli, $siteId);

$capRows = [];
foreach (Capabilities::keys() as $capKey) {
    $capDefinition = Capabilities::definition($capKey);
    // null = this organisation has chosen nothing, so the roles it ships with
    // are in force. An empty ARRAY is a different answer: nobody, deliberately.
    $capChosen  = Capabilities::chosenRoleKeys($mysqli, $siteId, $capKey);
    $capInForce = $capChosen !== null ? $capChosen : $capDefinition['standard'];
    $capRows[$capKey] = [
        'definition' => $capDefinition,
        'chosen'     => $capChosen,
        'inForce'    => $capInForce,
        // The installation's or the code's own refusal first; then D-093's,
        // which only ever refuses "Set up the public website".
        'whyNot'     => Capabilities::whyNotChangeable($capKey, $capInstallationLayer) !== ''
            ? Capabilities::whyNotChangeable($capKey, $capInstallationLayer)
            : PublicWebsiteSetup::whyMappingChangeRefused($mysqli, $capViewerId, $siteId, $capKey),
        // People, not holdings: somebody holding two of the roles counts once.
        'holders'    => Capabilities::holderCount($mysqli, $siteId, $capInForce),
    ];
}

// 🏢 Only a global administrator sees the installation's own card, because the
//    two levels may be different parties (the standing rule of 29 October 2026).
$capIsGlobalAdmin = App::isRootAdmin();
$capLockedKeys    = Capabilities::installationLocks($capInstallationLayer);

// 📋 Flash message from the save handler
// 📋 A message left by the save handler is printed once by the shared box in header.php.

// 🔎 A18: filter the role list by a word in its name, key or description (GET, so it
//    works without a script). A value that is not text is no filter.
$roleFilter = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
// The filter narrows the LIST only: `$roles` itself stays whole, because the doors
// below draw one tick-box per role and a form missing one would save it as unticked.
$shownRoles = $roles;
if ($roleFilter !== '') {
    $shownRoles = array_values(array_filter($roles, static function (array $r) use ($roleFilter): bool {
        $hay = mb_strtolower($r['roleName'] . ' ' . $r['roleKey'] . ' ' . (string) ($r['description'] ?? ''));

        return str_contains($hay, mb_strtolower($roleFilter));
    }));
}

// 🚪 A18: for each role, the doors it opens: the capabilities whose set IN FORCE (what is
//    chosen, or what the portal ships) names that role. Read only; it changes nothing.
//    A global administrator also passes the doors that fall open to them, which is
//    their own standing and is not listed against any role.
$opensByRole = [];
foreach ($capRows as $opensRow) {
    foreach ($opensRow['inForce'] as $opensRoleKey) {
        $opensByRole[strtolower((string) $opensRoleKey)][] = (string) $opensRow['definition']['label'];
    }
}

$csrf = htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8');

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- 🏷️ Roles -->
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-user-tag me-2"></i>Roles</h1>
    <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#addRoleModal">
        <i class="fa-solid fa-plus me-1"></i>Add Role
    </button>
</div>

<p class="text-muted">
    Access roles held per organisation<?php echo $site !== null ? ' — ' . htmlspecialchars((string) $site['siteName'], ENT_QUOTES, 'UTF-8') : ''; ?>.
    Give somebody a role from the <a href="<?php echo htmlspecialchars(Site::url('admin/users'), ENT_QUOTES, 'UTF-8'); ?>">Users</a> page.
    Leadership positions (elders, deacons) live under
    <a href="<?php echo htmlspecialchars(Site::url('leadership'), ENT_QUOTES, 'UTF-8'); ?>">Leadership</a> instead.
</p>

<form method="get" action="<?php echo htmlspecialchars(Site::url('admin/roles'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2 mb-3" data-roles-filter>
    <div class="col-12 col-md-6">
        <label for="roles-q" class="form-label visually-hidden">Find a role</label>
        <input type="text" class="form-control" id="roles-q" name="q" maxlength="100" value="<?php echo htmlspecialchars($roleFilter, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Find a role by name or description&hellip;">
    </div>
    <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Find</button></div>
    <?php if ($roleFilter !== ''): ?>
        <div class="col-auto"><a class="btn btn-outline-secondary" href="<?php echo htmlspecialchars(Site::url('admin/roles'), ENT_QUOTES, 'UTF-8'); ?>">Show all</a></div>
    <?php endif; ?>
</form>
<?php if ($roleFilter !== '' && count($shownRoles) === 0): ?>
    <div class="alert alert-info">No role matches &ldquo;<?php echo htmlspecialchars($roleFilter, ENT_QUOTES, 'UTF-8'); ?>&rdquo;.</div>
<?php endif; ?>

<div class="portal-data-list">
    <div class="portal-data-row portal-data-header d-none d-md-flex">
        <div class="col-md-3">Label</div>
        <div class="col-md-2">Key</div>
        <div class="col-md-4">Description</div>
        <div class="col-md-1">Holders</div>
        <div class="col-md-2 text-end">Actions</div>
    </div>
    <?php foreach ($shownRoles as $role): ?>
        <?php
        $rid     = (int) $role['roleID'];
        $holders = $holderCounts[$rid] ?? 0;
        ?>
        <div class="portal-data-row">
            <div class="col-12 col-md-3">
                <span class="d-md-none fw-semibold">Label: </span>
                <strong><?php echo htmlspecialchars($role['roleName'], ENT_QUOTES, 'UTF-8'); ?></strong>
                <?php if ($role['isStandard'] === true): ?>
                    <span class="badge bg-secondary ms-1">Standard</span>
                <?php endif; ?>
            </div>
            <div class="col-12 col-md-2">
                <span class="d-md-none fw-semibold">Key: </span>
                <code><?php echo htmlspecialchars($role['roleKey'], ENT_QUOTES, 'UTF-8'); ?></code>
            </div>
            <div class="col-12 col-md-4">
                <span class="d-md-none fw-semibold">Description: </span>
                <small class="text-muted"><?php echo htmlspecialchars((string) ($role['description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></small>
                <?php $opens = $opensByRole[strtolower((string) $role['roleKey'])] ?? []; ?>
                <div class="small mt-1" data-role-opens>
                    <?php if (count($opens) > 0): ?>
                        <span class="fw-semibold">Opens:</span> <?php echo htmlspecialchars(implode('; ', $opens), ENT_QUOTES, 'UTF-8'); ?>
                    <?php else: ?>
                        <span class="text-muted">Opens none of the doors listed below.</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-12 col-md-1">
                <span class="d-md-none fw-semibold">Holders: </span>
                <?php echo (int) $holders; ?>
            </div>
            <div class="col-12 col-md-2 text-md-end mt-2 mt-md-0">
                <button class="btn btn-sm btn-outline-primary portal-edit-role-btn"
                        data-bs-toggle="modal" data-bs-target="#editRoleModal"
                        data-roleid="<?php echo $rid; ?>"
                        data-rolekey="<?php echo htmlspecialchars($role['roleKey'], ENT_QUOTES, 'UTF-8'); ?>"
                        data-rolename="<?php echo htmlspecialchars($role['roleName'], ENT_QUOTES, 'UTF-8'); ?>"
                        data-description="<?php echo htmlspecialchars((string) ($role['description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    <i class="fa-solid fa-pen me-1"></i>Edit
                </button>
                <?php if ($role['isStandard'] === false && $holders === 0
                    && in_array(strtolower((string) $role['roleKey']), $capSetUpLockedRoles, true) === false): ?>
                    <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/roles/save'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="roleID" value="<?php echo $rid; ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger" data-confirm="Delete the role &quot;<?php echo htmlspecialchars($role['roleName'], ENT_QUOTES, 'UTF-8'); ?>&quot;? This cannot be undone." data-confirm-destructive="true">
                            <i class="fa-solid fa-trash me-1"></i>Delete
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- 🚪 Who can open what (#727) ------------------------------------------- -->
<!--
     A "capability" is a door, named in `Portal\Core\Capabilities`, that a role
     opens. Holding ANY ONE of the roles listed against it is enough — any-of,
     never all-of. An organisation that never touches this section sees no
     change at all: with nothing chosen, the roles in force are the ones the
     portal ships with, which are the roles the gate was written in PHP to
     before any of this existed.

     Only capabilities something really asks appear here, and that is enforced
     rather than remembered: a capability whose gate is still hard-coded lives
     in `Capabilities::NOT_YET_ASKED` instead, and the hard gate
     `tools/audit-checks/check_capability_registry.py` fails if either list
     becomes the other. A control that changes nothing anywhere is worse than
     no control (#671). That list is EMPTY today — all six doors below are
     really asked — so nothing is being held back.

     Five of the six were converted on 3 November 2026 (#727): the asset
     register, the pastoral care register, children's check-in, the expenses
     treasury and the livestream chat. Every one of those five ALSO lets an
     administrator of this organisation in without any role at all, which is
     unchanged and is why each one's "what an empty set does" sentence says
     so. #724's erasure review is the one door that does not.
-->
<h2 class="h4 mt-5 mb-2"><i class="fa-solid fa-door-open me-2"></i>Who can open what</h2>
<p class="text-muted">
    Each of these is a door in the portal, and the roles ticked against it are the ones that open it.
    Holding <strong>any one</strong> of them is enough. Leave a door alone and it keeps the role it
    came with.
</p>

<?php if ($capStorageReady === false): ?>
    <div class="alert alert-warning">
        <i class="fa-solid fa-triangle-exclamation me-1"></i>
        This part of the database has not been upgraded yet, so nothing can be changed here.
        Every door below is opened by the role it came with. A global administrator can run the
        upgrade from
        <a href="<?php echo htmlspecialchars(Site::url('admin/upgrade'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Upgrade</a>.
    </div>
<?php endif; ?>

<?php foreach ($capRows as $capKey => $capRow): ?>
    <?php
    $capDef     = $capRow['definition'];
    $capChosen  = $capRow['chosen'];
    $capInForce = $capRow['inForce'];
    $capWhyNot  = (string) $capRow['whyNot'];
    // Changeable only when the portal and the installation both allow it AND
    // there is somewhere to store the answer.
    $capMayEdit = $capWhyNot === '' && $capStorageReady === true;
    ?>
    <div class="card mb-3">
        <div class="card-body">
            <h3 class="h5 mb-1"><?php echo htmlspecialchars($capDef['label'], ENT_QUOTES, 'UTF-8'); ?></h3>
            <p class="text-muted mb-2"><?php echo htmlspecialchars($capDef['opens'], ENT_QUOTES, 'UTF-8'); ?></p>

            <p class="mb-2">
                <?php if ($capChosen === null): ?>
                    <span class="badge bg-secondary">As the portal ships it</span>
                <?php else: ?>
                    <span class="badge bg-info text-dark">Chosen by this organisation</span>
                <?php endif; ?>
                <?php if ($capDef['globalAdminFallsOpen'] === false): ?>
                    <span class="badge bg-dark">A global administrator needs one of these roles too</span>
                <?php endif; ?>
            </p>

            <?php if ($capDef['globalAdminFallsOpen'] === false): ?>
                <!--
                     Said out loud because it is the opposite of every other door
                     in the portal, and because somebody who cannot get in needs
                     to know it is deliberate rather than broken (#724).
                -->
                <p class="small text-muted mb-2">
                    This one does not open for a global administrator who has not been given one of
                    these roles. That is deliberate: whoever runs this installation may be a
                    different person from whoever runs this organisation, and this door leads to
                    members' own words.
                </p>
            <?php endif; ?>

            <?php if (count($capInForce) === 0 && $capDef['standard'] === []): ?>
                <?php // #1240: a page of Settings ships with no role. That is its ordinary state, not a warning. ?>
                <p class="small text-muted mb-2" data-no-role-ticked="<?php echo htmlspecialchars($capKey, ENT_QUOTES, 'UTF-8'); ?>">
                    No role is ticked, so only administrators can change these, and anybody named under
                    &ldquo;Who can change these?&rdquo; on that page of Settings.
                </p>
            <?php elseif (count($capInForce) === 0): ?>
                <div class="alert alert-danger py-2 mb-2">
                    <i class="fa-solid fa-circle-exclamation me-1"></i>
                    <strong>No role opens this at the moment.</strong>
                    <?php echo htmlspecialchars(Capabilities::emptyMeans($capKey), ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php elseif ((int) $capRow['holders'] === 0): ?>
                <!--
                     The issue's own acceptance line: a mapping naming a role
                     nobody holds must not lock anybody out, and the page must
                     say what will happen. It is a WARNING and not a refusal,
                     because "make the mapping, then grant the role" is the
                     ordinary order of work.
                -->
                <?php // 🌐 #493 P1 (rounds 1 and 2). A role IS named here and nobody holds it,
                      //    which is a different state from "no role named" (the alert just
                      //    above), so it gets its OWN sentence. Round 1 put each permission's
                      //    `emptyMeans` here, which was written for the empty set and so said
                      //    untrue things in this state ("until a role is named here again",
                      //    "any administrator can change it back"). What can be said truthfully
                      //    from the registry alone is whether a GLOBAL administrator still gets
                      //    in (`globalAdminFallsOpen`); where they do not (the erasure review,
                      //    #724), nobody can open this door at all until somebody holds a role. ?>
                <?php $capFallsOpen = Capabilities::fallsOpenForGlobalAdmin($capKey); ?>
                <div class="alert alert-warning py-2 mb-2" data-no-role-holder="<?php echo htmlspecialchars($capKey, ENT_QUOTES, 'UTF-8'); ?>"
                     data-falls-open="<?php echo $capFallsOpen === true ? '1' : '0'; ?>">
                    <i class="fa-solid fa-triangle-exclamation me-1"></i>
                    <?php if ($capFallsOpen === true && $capKey === Capabilities::WEBSITE_SETUP): ?>
                        <?php // #493 P3: this door does NOT let an ordinary administrator in (D-085), so the usual sentence would be untrue here. ?>
                        Nobody here holds any of these roles yet, so nobody opens this door through a role. Global administrators of this organisation, and of the whole installation, still can; an ordinary administrator cannot.
                    <?php elseif ($capFallsOpen === true): ?>
                        Nobody here holds any of these roles yet, so nobody opens this door through a role. Administrators of this organisation, and global administrators, still can.
                    <?php else: ?>
                        Nobody here holds any of these roles yet, so nobody can open this door — not even a global administrator.
                    <?php endif; ?>
                    Give somebody one of the roles on the
                    <a href="<?php echo htmlspecialchars(Site::url('admin/users'), ENT_QUOTES, 'UTF-8'); ?>">Users</a>
                    page.
                </div>
            <?php endif; ?>

            <?php if ($capMayEdit === false): ?>
                <p class="mb-1"><strong>Opened by:</strong></p>
                <ul class="mb-2">
                    <?php foreach ($capInForce as $capRoleKey): ?>
                        <li><code><?php echo htmlspecialchars($capRoleKey, ENT_QUOTES, 'UTF-8'); ?></code></li>
                    <?php endforeach; ?>
                    <?php if (count($capInForce) === 0): ?>
                        <li class="text-muted">nobody, by role</li>
                    <?php endif; ?>
                </ul>
                <?php if ($capWhyNot !== ''): ?>
                    <p class="small text-muted mb-0">
                        <i class="fa-solid fa-lock me-1"></i>
                        <?php echo htmlspecialchars($capWhyNot, ENT_QUOTES, 'UTF-8'); ?>
                    </p>
                <?php endif; ?>
            <?php else: ?>
                <!--
                     ⚠️ NO `disabled` CONTROLS HERE. A disabled control is not
                        submitted (#667/#677), so a form drawn for somebody who
                        may not change it would post an EMPTY set and read as a
                        deliberate "nobody". Where it may not be changed, the
                        form above is not drawn at all — and the handler asks
                        `whyNotChangeable()` again anyway, because the page is
                        never the boundary.
                -->
                <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/roles/save'), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                    <input type="hidden" name="action" value="capability">
                    <input type="hidden" name="capability" value="<?php echo htmlspecialchars($capKey, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="row">
                        <?php foreach ($roles as $capRole): ?>
                            <?php
                            $capRoleKey  = strtolower($capRole['roleKey']);
                            $capTicked   = in_array($capRoleKey, $capInForce, true);
                            $capRoleHeld = $holderCounts[(int) $capRole['roleID']] ?? 0;
                            $capBoxId    = 'cap-' . md5($capKey . '|' . $capRoleKey);
                            ?>
                            <div class="col-12 col-md-6 col-lg-4">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox"
                                           name="roleKeys[]"
                                           value="<?php echo htmlspecialchars($capRoleKey, ENT_QUOTES, 'UTF-8'); ?>"
                                           id="<?php echo htmlspecialchars($capBoxId, ENT_QUOTES, 'UTF-8'); ?>"
                                           <?php echo $capTicked === true ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="<?php echo htmlspecialchars($capBoxId, ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo htmlspecialchars($capRole['roleName'], ENT_QUOTES, 'UTF-8'); ?>
                                        <small class="text-muted">
                                            (<?php echo (int) $capRoleHeld; ?>
                                            <?php echo $capRoleHeld === 1 ? 'holder' : 'holders'; ?>)
                                        </small>
                                    </label>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <!--
                         🫙 THE EMPTY SET IS A DECISION, NOT AN ACCIDENT (the
                            owner, 3 November 2026). Saving with nothing ticked
                            needs this box ticked as well, and the handler
                            refuses without it — so it cannot be reached by a
                            mis-click or by a form that simply named no role.
                            The sentence is the capability's own
                            `emptyMeans`, not a general warning: what zero
                            roles costs differs from door to door.
                    -->
                    <div class="alert alert-light border mt-3 mb-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="confirm_empty" value="1"
                                   id="cap-empty-<?php echo htmlspecialchars(md5($capKey), ENT_QUOTES, 'UTF-8'); ?>">
                            <label class="form-check-label"
                                   for="cap-empty-<?php echo htmlspecialchars(md5($capKey), ENT_QUOTES, 'UTF-8'); ?>">
                                <strong>Tick none of the boxes above?</strong> Then tick this one too, to say you
                                mean it. <?php echo htmlspecialchars(Capabilities::emptyMeans($capKey), ENT_QUOTES, 'UTF-8'); ?>
                            </label>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="fa-solid fa-floppy-disk me-1"></i>Save who opens this
                    </button>
                </form>

                <?php if ($capChosen !== null): ?>
                    <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/roles/save'), ENT_QUOTES, 'UTF-8'); ?>" class="mt-2">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="action" value="capability_reset">
                        <input type="hidden" name="capability" value="<?php echo htmlspecialchars($capKey, ENT_QUOTES, 'UTF-8'); ?>">
                        <button type="submit" class="btn btn-outline-secondary btn-sm"
                                data-confirm="Forget this organisation's choice and go back to the role this door came with?">
                            <i class="fa-solid fa-rotate-left me-1"></i>Back to the role it came with
                        </button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>

<?php if ($capIsGlobalAdmin === true): ?>
    <!--
         🏢 THE INSTALLATION'S OWN CARD, for a global administrator only.
            One installation may serve many organisations, and whoever runs it
            may be a different person from whoever runs each organisation (the
            standing rule of 29 October 2026). Reserving a door here stops every
            organisation on this installation pointing it anywhere else; it does
            not change who currently opens it.
    -->
    <div class="card mb-3 border-dark">
        <div class="card-body">
            <h3 class="h5 mb-1"><i class="fa-solid fa-building-lock me-2"></i>Reserved by this installation</h3>
            <p class="text-muted mb-2">
                You are seeing this because you are a global administrator. Anything ticked here cannot
                be changed by an organisation on this installation — including this one. Nothing is
                ticked to begin with.
            </p>
            <?php if ($capInstallationLayer === null): ?>
                <div class="alert alert-warning py-2 mb-0">
                    <i class="fa-solid fa-triangle-exclamation me-1"></i>
                    This installation's own settings were not available on this request, so this cannot
                    be shown or changed now. Nothing has been lost; try again.
                </div>
            <?php else: ?>
                <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/roles/save'), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                    <input type="hidden" name="action" value="capability_locks">
                    <?php foreach ($capRows as $capKey => $capRow): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="lockedKeys[]"
                                   value="<?php echo htmlspecialchars($capKey, ENT_QUOTES, 'UTF-8'); ?>"
                                   id="cap-lock-<?php echo htmlspecialchars(md5($capKey), ENT_QUOTES, 'UTF-8'); ?>"
                                   <?php echo in_array($capKey, $capLockedKeys, true) === true ? 'checked' : ''; ?>>
                            <label class="form-check-label"
                                   for="cap-lock-<?php echo htmlspecialchars(md5($capKey), ENT_QUOTES, 'UTF-8'); ?>">
                                <?php echo htmlspecialchars($capRow['definition']['label'], ENT_QUOTES, 'UTF-8'); ?>
                                <code class="ms-1"><?php echo htmlspecialchars($capKey, ENT_QUOTES, 'UTF-8'); ?></code>
                            </label>
                        </div>
                    <?php endforeach; ?>
                    <button type="submit" class="btn btn-dark btn-sm mt-2">
                        <i class="fa-solid fa-floppy-disk me-1"></i>Save what this installation reserves
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<!-- ➕ Add Role Modal -->
<div class="modal fade" id="addRoleModal" tabindex="-1" aria-labelledby="addRoleLabel" aria-hidden="true">
    <div class="modal-dialog modal-fullscreen-sm-down">
        <div class="modal-content">
            <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/roles/save'), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <input type="hidden" name="action" value="create">
                <div class="modal-header">
                    <h5 class="modal-title" id="addRoleLabel"><i class="fa-solid fa-plus me-1"></i>Add Role</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Key <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="roleKey" pattern="[a-z][a-z0-9_]{1,49}" required>
                        <div class="form-text">2-50 characters: lower-case letters, digits and underscores, starting with a letter. This never changes once created.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Label <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="roleName" maxlength="100" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Description</label>
                        <input type="text" class="form-control" name="description" maxlength="255">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="fa-solid fa-plus me-1"></i>Add Role</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ✏️ Edit Role Modal -->
<div class="modal fade" id="editRoleModal" tabindex="-1" aria-labelledby="editRoleLabel" aria-hidden="true">
    <div class="modal-dialog modal-fullscreen-sm-down">
        <div class="modal-content">
            <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/roles/save'), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="roleID" id="edit-roleID">
                <div class="modal-header">
                    <h5 class="modal-title" id="editRoleLabel"><i class="fa-solid fa-pen me-1"></i>Edit Role</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Key</label>
                        <input type="text" class="form-control" id="edit-roleKey" disabled>
                        <div class="form-text">Keys are fixed for life — the places in the code that check for a role compare against this, never the label below.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Label <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="roleName" id="edit-roleName" maxlength="100" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Description</label>
                        <input type="text" class="form-control" name="description" id="edit-description" maxlength="255">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1"></i>Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
var editRoleModal = document.getElementById('editRoleModal');
editRoleModal.addEventListener('show.bs.modal', function (event) {
    var btn = event.relatedTarget;
    document.getElementById('edit-roleID').value      = btn.getAttribute('data-roleid');
    document.getElementById('edit-roleKey').value      = btn.getAttribute('data-rolekey');
    document.getElementById('edit-roleName').value     = btn.getAttribute('data-rolename');
    document.getElementById('edit-description').value  = btn.getAttribute('data-description');
});
</script>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
