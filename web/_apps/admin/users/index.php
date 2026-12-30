<?php
// Path: public_html/admin/users/index.php
/**
 * -----------------------------------------------------------------------------
 * User Management 👥
 * -----------------------------------------------------------------------------
 * Admin page for viewing, creating, editing, and deactivating portal users.
 * Displays user list with roles, local account status, and admin flags.
 * Uses Bootstrap modals for add/edit forms.
 *
 * -----------------------------------------------------------------------------
 * #518 FIX (17 September 2026): the list used to show EVERY account on the
 * installation to any administrator, and drew Admin/Root-Admin checkboxes
 * that a non-global administrator could submit by hand to grant themselves
 * portal-wide rights. The list is now scoped to this organisation's own
 * members (Portal\Core\AccountGuard::memberScopeSql()), and the Edit
 * button is replaced with a plain badge for any account a non-global
 * administrator is not allowed to change.
 *
 * #533 FIX (20 September 2026): a GLOBAL administrator only now sees one
 * extra warning above the list, when at least one account on the whole
 * installation has no organisation at all (see
 * `admin/users/unplaced.php`). It is shown only to a global administrator
 * because only a global administrator can act on it — an ordinary
 * organisation administrator would just see a number they cannot do
 * anything about.
 *

 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.4.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\AccountGuard;
use Portal\Core\AccountMerge;
use Portal\Core\App;
use Portal\Core\AppRegistry;
use Portal\Core\Auth;
use Portal\Core\Capabilities;
use Portal\Core\GdprEraser;
use Portal\Core\Roles;
use Portal\Core\Router;
use Portal\Core\Site;

// 📌 Page metadata
$pageTitle   = 'User management';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Users' => ''];

// 🛡️ Admin access check
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

// -----------------------------------------------------------------------------
// 📋 Pagination & search parameters
// -----------------------------------------------------------------------------
$perPage     = 25;
// A value that is not text (`?q[]=1`) is "nothing typed": trim() on an array throws.
$currentPage = max(1, (int) (is_string($_GET['page'] ?? null) ? $_GET['page'] : 1));
$search      = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$filterStatus = is_string($_GET['status'] ?? null) ? $_GET['status'] : ''; // 'active', 'inactive', or '' (all)
$filterStatus = ($filterStatus === 'active' || $filterStatus === 'inactive') ? $filterStatus : '';
// A15: two more filters. A role of THIS organisation (its number), and how the
// person signs in. The portal keeps no stored link to a Microsoft or Google account
// (those sign-ins match on the e-mail address), so what it can honestly filter on
// is what it does hold: a usable password, no usable password (so the person comes
// in another way or has not got in yet), a passkey, or two-step sign-in switched on.
$filterRole   = is_string($_GET['role'] ?? null) && preg_match('/\A[1-9][0-9]{0,9}\z/', $_GET['role']) === 1 ? (int) $_GET['role'] : 0;
$filterMethod = is_string($_GET['method'] ?? null) ? $_GET['method'] : '';
$filterMethod = in_array($filterMethod, ['password', 'no_password', 'passkey', 'two_step'], true) ? $filterMethod : '';
$offset      = ($currentPage - 1) * $perPage;

// 🔍 Build WHERE clause dynamically
$whereClauses = [];
$bindTypes    = '';
$bindValues   = [];

if ($search !== '') {
    $whereClauses[] = '(u.fullName LIKE ? OR u.emailAddress LIKE ? OR la.username LIKE ?)';
    $searchLike     = '%' . $search . '%';
    $bindTypes     .= 'sss';
    $bindValues[]   = &$searchLike;
    $bindValues[]   = &$searchLike;
    $bindValues[]   = &$searchLike;
}

if ($filterStatus === 'active') {
    $whereClauses[] = 'u.isActive = 1';
} elseif ($filterStatus === 'inactive') {
    $whereClauses[] = 'u.isActive = 0';
}

// 🏷️ A15: people holding one role of THIS organisation. The role number is checked
//    against the organisation's own roles (tblUserRoles carries the organisation
//    too), so another organisation's role number matches nobody here.
$filterRoleSite = Site::id();
if ($filterRole > 0) {
    $whereClauses[] = 'EXISTS (SELECT 1 FROM tblUserRoles fur WHERE fur.userID = u.userID AND fur.roleID = ? AND fur.siteID = ?)';
    $bindTypes     .= 'ii';
    $bindValues[]   = &$filterRole;
    $bindValues[]   = &$filterRoleSite;
}

// 🔑 A15: how the person signs in.
if ($filterMethod === 'password') {
    $whereClauses[] = "EXISTS (SELECT 1 FROM tblLocalAccounts fla WHERE fla.userID = u.userID AND fla.passwordHash <> '')";
} elseif ($filterMethod === 'no_password') {
    $whereClauses[] = "NOT EXISTS (SELECT 1 FROM tblLocalAccounts fla WHERE fla.userID = u.userID AND fla.passwordHash <> '')";
} elseif ($filterMethod === 'passkey') {
    $whereClauses[] = 'EXISTS (SELECT 1 FROM tblWebAuthnCredentials fwc WHERE fwc.userID = u.userID)';
} elseif ($filterMethod === 'two_step') {
    $whereClauses[] = 'u.totpEnabled = 1';
}

// 🛡️ #518: for a non-global administrator on a multi-organisation
//    installation, limit the list to accounts that are active members of
//    THIS organisation. A global administrator, or any administrator on a
//    single-organisation installation, gets an empty scope (everyone).
[$scopeSql, $scopeTypes, $scopeValues] = AccountGuard::memberScopeSql('u.userID');
if ($scopeSql !== '') {
    $whereClauses[] = $scopeSql;
    $bindTypes     .= $scopeTypes;
    // The scope SQL binds one value (the open organisation's siteID). It
    // is kept in its own named variable, not read straight out of the
    // array, so the by-reference bind_param() pattern this file already
    // uses for every other bound value keeps working unchanged.
    $scopeSiteId  = (int) $scopeValues[0];
    $bindValues[] = &$scopeSiteId;
}

$whereSQL = count($whereClauses) > 0 ? 'WHERE ' . implode(' AND ', $whereClauses) : '';

// 📊 Count total matching users for pagination
$countSQL = 'SELECT COUNT(*) AS total FROM tblUsers u '
    . 'LEFT JOIN tblLocalAccounts la ON la.userID = u.userID '
    . $whereSQL;

$totalUsers = 0;
$countStmt  = $mysqli->prepare($countSQL);
if ($countStmt !== false) {
    if ($bindTypes !== '') {
        $countStmt->bind_param($bindTypes, ...$bindValues);
    }
    $countStmt->execute();
    $totalUsers = (int) $countStmt->get_result()->fetch_assoc()['total'];
    $countStmt->close();
}

$totalPages = max(1, (int) ceil($totalUsers / $perPage));
if ($currentPage > $totalPages) {
    $currentPage = $totalPages;
    $offset      = ($currentPage - 1) * $perPage;
}

// -----------------------------------------------------------------------------
// 📋 Fetch users with their roles and local account status (paginated)
// -----------------------------------------------------------------------------
$users = [];
$dataSQL = 'SELECT u.userID, u.fullName, u.emailAddress, u.phoneNumber, '
    . 'u.isActive, u.isAdmin, u.isRootAdmin, u.createdAt, '
    . 'la.username AS localUsername, la.lastLogin '
    . 'FROM tblUsers u '
    . 'LEFT JOIN tblLocalAccounts la ON la.userID = u.userID '
    . $whereSQL
    . ' ORDER BY u.fullName ASC LIMIT ? OFFSET ?';

$dataTypes  = $bindTypes . 'ii';
$dataValues = $bindValues;
$dataValues[] = &$perPage;
$dataValues[] = &$offset;

$stmt = $mysqli->prepare($dataSQL);
if ($stmt !== false) {
    $stmt->bind_param($dataTypes, ...$dataValues);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($r = $result->fetch_assoc()) {
        $users[] = $r;
    }
    $stmt->close();
}

// 🛡️ #518: work out, for every row actually being shown, whether THIS
//    administrator is allowed to change it — used below to decide
//    between the Edit button and the "changed by a global administrator"
//    badge. One query for the whole page, not one per row.
$actorGlobal = AccountGuard::actorIsGlobal();
$singleOrg   = AccountGuard::isSingleOrganisation();
$rowFacts    = AccountGuard::facts(array_map(static fn (array $u): int => (int) $u['userID'], $users), Site::id());

// 📋 #516: every role THIS organisation has (roles used to be one
//    portal-wide list; each organisation now has its own), and who holds
//    what, here — one query each via Portal\Core\Roles, the single class
//    that knows the role tables.
$allRoles  = Roles::forSite($mysqli, Site::id());
// 🛠️ D-093 (#493 P3): the roles that open "Set up the public website", which
//    only a global administrator may give or take away. For anybody else their
//    boxes are drawn LOCKED, with the person's current answer carried in a
//    hidden field beside each (a disabled box is not submitted, #667), so
//    saving somebody's other roles never reads as taking this one away. The
//    save handler asks the same rule again; this page is never the boundary.
$rolesLockedHere = \Portal\Core\PublicWebsiteSetup::mayHandOut($mysqli, (int) ($_SESSION['user_id'] ?? 0), Site::id()) === true
    ? []
    : \Portal\Core\PublicWebsiteSetup::rolesThatOpenSetUp($mysqli, Site::id());
$roleNamesById = [];
foreach ($allRoles as $r) {
    $roleNamesById[$r['roleID']] = $r['roleName'];
}
$holdingsByUser = Roles::holdingsForSite($mysqli, Site::id());

// 🔑👥 Roles that came from a sign-in group (Microsoft or Google), so they can
//    carry a small badge: what `SsoGroupRoles` wrote down as 'applied'. It
//    stays quiet when the table is not there yet (files can reach a server
//    before "Run migrations"); the badge then simply is not drawn.
$fromGroupRoles = []; // userID => [roleID => true]
try {
    $gq = $mysqli->prepare("SELECT `userID`, `roleID` FROM `tblSsoGroupRoleGrant` WHERE `siteID` = ? AND `state` = 'applied'");
    if ($gq !== false) {
        $gsite = Site::id();
        $gq->bind_param('i', $gsite);
        $gq->execute();
        foreach ($gq->get_result()->fetch_all(MYSQLI_ASSOC) as $g) {
            $fromGroupRoles[(int) $g['userID']][(int) $g['roleID']] = true;
        }
        $gq->close();
    }
} catch (\Throwable $e) {
    $fromGroupRoles = [];
}
$userRoles = [];
foreach ($holdingsByUser as $uid => $held) {
    $userRoles[$uid] = array_values($held);
}

// 🛡️ #516: a GLOBAL administrator only sees how many role holdings across
//    the WHOLE installation are still waiting to be placed at
//    /admin/users/roles-unplaced — the same "only show it to someone who
//    can act on it" reasoning the #533 unplaced-accounts warning above
//    already uses.
$unplacedRoleCount = 0;
if ($actorGlobal === true) {
    $unplacedRoleResult = $mysqli->query('SELECT COUNT(*) AS cnt FROM tblUserRolesUnplaced');
    if ($unplacedRoleResult !== false) {
        $unplacedRoleCount = (int) ($unplacedRoleResult->fetch_assoc()['cnt'] ?? 0);
    }
}

// 👥 #517: the same, for the groups, group memberships and department
//    memberships migration 203 could not place on its own — every row
//    waiting at /admin/users/memberships-unplaced, installation-wide, added
//    up into one number. Global administrators only, like the two counts
//    above. Empty on every installation nobody edited by hand.
$unplacedMembershipCount = 0;
if ($actorGlobal === true) {
    $unplacedMembershipResult = $mysqli->query(
        'SELECT (SELECT COUNT(*) FROM tblGroupsUnplaced) '
        . '+ (SELECT COUNT(*) FROM tblUserGroupsUnplaced) '
        . '+ (SELECT COUNT(*) FROM tblUserDeptsUnplaced) AS cnt'
    );
    if ($unplacedMembershipResult !== false) {
        $unplacedMembershipCount = (int) ($unplacedMembershipResult->fetch_assoc()['cnt'] ?? 0);
    }
}

// 📋 The message the save handler left is printed once by the shared box in header.php.

// 🛡️ #533: a GLOBAL administrator only sees how many accounts on the WHOLE
//    installation have no organisation at all — installation-wide, not
//    scoped to the organisation open right now, because the count itself
//    is only useful to someone who can act on it. Nothing here writes
//    anything; it only decides whether to draw one line of text.
$unplacedCount = 0;
if ($actorGlobal === true) {
    // #977: an account erased on request is not counted. The erasure
    //    deleted its memberships, so it would otherwise be counted here and
    //    offered for placing; admin/users/unplaced.php leaves it out the
    //    same way, with the same one definition.
    $unplacedResult = $mysqli->query(
        'SELECT COUNT(*) AS cnt FROM tblUsers u '
        . 'WHERE NOT EXISTS (SELECT 1 FROM tblUserSites us WHERE us.userID = u.userID) '
        . 'AND NOT ' . GdprEraser::emptiedAccountSql('u')
        // #1145: nor one merged away, by the one definition.
        . ' AND NOT ' . AccountMerge::mergedAwaySql('u')
    );
    if ($unplacedResult !== false) {
        $unplacedCount = (int) ($unplacedResult->fetch_assoc()['cnt'] ?? 0);
    }
}

// 🔑 #729: what each account on this page HAS to sign in with, so the Edit dialog
//    does not offer to "keep" a password that is not there. It states what is
//    recorded and promises no way in (#982): a link works only while that
//    sign-in is set up, and D-018 decides what the save will refuse. If it
//    cannot be read, nothing is claimed (data-password stays empty).
$signInFacts = [];
$pageIds     = array_map(static fn (array $u): int => (int) $u['userID'], $users);
if ($pageIds !== []) {
    $idList = implode(',', $pageIds); // whole numbers only
    try {
        $usable = $rowsFor = $passkeys = $links = [];
        foreach ($mysqli->query('SELECT `userID`, SUM(`passwordHash` <> \'\') AS `usable` FROM `tblLocalAccounts` WHERE `userID` IN (' . $idList . ') GROUP BY `userID`') as $r) {
            $rowsFor[(int) $r['userID']] = true;
            $usable[(int) $r['userID']]  = (int) $r['usable'] > 0;
        }
        foreach ($mysqli->query('SELECT `userID`, COUNT(*) AS `n` FROM `tblWebAuthnCredentials` WHERE `userID` IN (' . $idList . ') GROUP BY `userID`') as $r) {
            $passkeys[(int) $r['userID']] = (int) $r['n'];
        }
        foreach ($mysqli->query('SELECT `userID`, `provider` FROM `tblLinkedAccounts` WHERE `userID` IN (' . $idList . ')') as $r) {
            $links[(int) $r['userID']][(string) $r['provider']] = true;
        }
        $providers = ['ms365' => ['Microsoft', Auth::isMS365Configured()], 'google' => ['Google', Auth::isGoogleConfigured()]];
        foreach ($pageIds as $id) {
            if (($usable[$id] ?? false) === true) {
                $signInFacts[$id] = ['password' => '1', 'note' => ''];
                continue;
            }
            $has = [];
            if (($passkeys[$id] ?? 0) > 0) {
                $has[] = $passkeys[$id] === 1 ? 'a passkey' : $passkeys[$id] . ' passkeys';
            }
            foreach (array_keys($links[$id] ?? []) as $provider) {
                [$name, $setUp] = $providers[$provider] ?? ['another service', false];
                $has[] = 'a link to ' . ($name === 'another service' ? $name : 'a ' . $name . ' account')
                    . ($setUp === true ? '' : ' (that sign-in is not set up here)');
            }
            $note = 'This account has no password.'
                . ($has === [] ? ' No passkey or linked Microsoft or Google account is recorded either.' : ' It has ' . implode(' and ', $has) . '.');
            if (($rowsFor[$id] ?? false) === true) {
                $note .= ' Typing one here sets one.';
            } elseif ($has !== []) {
                $note .= ' A password cannot be added to it here.';
            } else {
                $note .= ' You can type one here; saving says why if it cannot be stored.';
            }
            $signInFacts[$id] = ['password' => '0', 'note' => $note];
        }
    } catch (\Throwable $unread) {
        $signInFacts = [];
    }
}

// 🔐 Password policy for inline hints + strength meter
$policy = Auth::passwordPolicy();

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- 👥 User Management -->
<?php
// 📱 #833: the title and its buttons may WRAP onto two lines, and so may the
//    buttons themselves. On a 320px phone the title beside its three buttons
//    made the page 343px wide, so it scrolled sideways (measured in Edge,
//    7 November 2026). Where the row fits on one
//    line nothing moves. Where it does not, the buttons go onto a line below
//    the title instead of squeezing it onto two, and `gap-2` keeps 8px
//    between them, so a row that only just fitted before may now wrap.
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-users me-2"></i>User management</h1>
    <div class="d-flex flex-wrap gap-2">
        <a href="<?php echo htmlspecialchars(Site::url('admin/users/import'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary" title="Import CSV">
            <i class="fa-solid fa-file-import"></i>
        </a>
        <a href="<?php echo htmlspecialchars(Site::url('admin/users/export'), ENT_QUOTES, 'UTF-8'); ?>?csrf_token=<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>"
           class="btn btn-outline-success" title="Export CSV">
            <i class="fa-solid fa-file-csv"></i>
        </a>
        <?php // 🔀 #1064: drawn by the same question the merge page asks first, so nobody is shown a link to a refusal. ?>
        <?php if (App::can(Capabilities::ACCOUNTS_MERGE) === true): ?>
        <a href="<?php echo htmlspecialchars(Site::url('admin/users/merge'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary" title="Merge two accounts">
            <i class="fa-solid fa-code-merge"></i>
        </a>
        <?php endif; ?>
        <?php // 💌 #1238: inviting is the usual way to add somebody (they choose their own password), so it is the main button. Not drawn while the Invitations app is off: its page would refuse. ?>
        <?php if (\Portal\Core\AppRegistry::isEnabled('invites') === true): ?>
        <a href="<?php echo htmlspecialchars(Site::url('invites/new'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary" data-invite-people>
            <i class="fa-solid fa-envelope me-1" aria-hidden="true"></i> Invite people
        </a>
        <?php endif; ?>
        <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#addUserModal">
            <i class="fa-solid fa-user-plus me-1" aria-hidden="true"></i> Add without e-mail
        </button>
    </div>
</div>
<noscript>
    <div class="alert alert-warning">
        <i class="fa-solid fa-triangle-exclamation me-1"></i>
        <strong>JavaScript is disabled.</strong> The "Add without e-mail" and Edit User buttons require JavaScript to open modal dialogs. Enable JavaScript for full user management functionality.
    </div>
</noscript>

<?php if ($actorGlobal === true && $unplacedCount > 0): ?>
    <div class="alert alert-warning">
        <i class="fa-solid fa-triangle-exclamation me-1"></i>
        <?php echo (int) $unplacedCount; ?> account<?php echo $unplacedCount !== 1 ? 's' : ''; ?>
        belong<?php echo $unplacedCount === 1 ? 's' : ''; ?> to no organisation, so
        <?php echo $unplacedCount === 1 ? 'its' : 'their'; ?> calendar subscription<?php echo $unplacedCount !== 1 ? 's do' : ' does'; ?> not work
        and no organisation's administrator can see <?php echo $unplacedCount === 1 ? 'it' : 'them'; ?>.
        <a href="<?php echo htmlspecialchars(Site::url('admin/users/unplaced'), ENT_QUOTES, 'UTF-8'); ?>" class="alert-link">Place <?php echo $unplacedCount === 1 ? 'it' : 'them'; ?></a>.
    </div>
<?php endif; ?>

<?php if ($actorGlobal === true && $unplacedRoleCount > 0): ?>
    <div class="alert alert-warning">
        <i class="fa-solid fa-triangle-exclamation me-1"></i>
        <?php echo (int) $unplacedRoleCount; ?> role holding<?php echo $unplacedRoleCount !== 1 ? 's' : ''; ?>
        <?php echo $unplacedRoleCount === 1 ? 'is' : 'are'; ?> waiting to be placed into an organisation (#516).
        <a href="<?php echo htmlspecialchars(Site::url('admin/users/roles-unplaced'), ENT_QUOTES, 'UTF-8'); ?>" class="alert-link">Place <?php echo $unplacedRoleCount === 1 ? 'it' : 'them'; ?></a>.
    </div>
<?php endif; ?>

<?php if ($actorGlobal === true && $unplacedMembershipCount > 0): ?>
    <div class="alert alert-warning">
        <i class="fa-solid fa-triangle-exclamation me-1"></i>
        <?php echo (int) $unplacedMembershipCount; ?> item<?php echo $unplacedMembershipCount !== 1 ? 's' : ''; ?> from user groups and departments
        (whole groups, or people's group and department memberships)
        <?php echo $unplacedMembershipCount === 1 ? 'is' : 'are'; ?> waiting to be placed into an organisation (#517).
        <a href="<?php echo htmlspecialchars(Site::url('admin/users/memberships-unplaced'), ENT_QUOTES, 'UTF-8'); ?>" class="alert-link">Place <?php echo $unplacedMembershipCount === 1 ? 'it' : 'them'; ?></a>.
    </div>
<?php endif; ?>

<!-- 🔍 Search and filter bar -->
<form method="get" class="row g-2 mb-3 align-items-end">
    <div class="col-12 col-md-5">
        <label for="searchUsers" class="form-label visually-hidden">Search</label>
        <div class="input-group">
            <span class="input-group-text"><i class="fa-solid fa-magnifying-glass"></i></span>
            <input type="text" class="form-control" id="searchUsers" name="q"
                   value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>"
                   placeholder="Search by name, email, or username&hellip;">
        </div>
    </div>
    <div class="col-6 col-md-3">
        <label for="filterStatus" class="form-label visually-hidden">Status</label>
        <select class="form-select" id="filterStatus" name="status">
            <option value="">All Statuses</option>
            <option value="active"<?php echo $filterStatus === 'active' ? ' selected' : ''; ?>>Active</option>
            <option value="inactive"<?php echo $filterStatus === 'inactive' ? ' selected' : ''; ?>>Inactive</option>
        </select>
    </div>
    <div class="col-6 col-md-3">
        <label for="filterRole" class="form-label visually-hidden">Role</label>
        <select class="form-select" id="filterRole" name="role">
            <option value="">Any role here</option>
            <?php foreach ($allRoles as $filterRoleRow): ?>
                <option value="<?php echo (int) $filterRoleRow['roleID']; ?>"<?php echo $filterRole === (int) $filterRoleRow['roleID'] ? ' selected' : ''; ?>><?php echo htmlspecialchars((string) $filterRoleRow['roleName'], ENT_QUOTES, 'UTF-8'); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-6 col-md-3">
        <label for="filterMethod" class="form-label visually-hidden">How they sign in</label>
        <select class="form-select" id="filterMethod" name="method">
            <option value="">Any way of signing in</option>
            <option value="password"<?php echo $filterMethod === 'password' ? ' selected' : ''; ?>>Has a password</option>
            <option value="no_password"<?php echo $filterMethod === 'no_password' ? ' selected' : ''; ?>>No password</option>
            <option value="passkey"<?php echo $filterMethod === 'passkey' ? ' selected' : ''; ?>>Has a passkey</option>
            <option value="two_step"<?php echo $filterMethod === 'two_step' ? ' selected' : ''; ?>>Two-step sign-in on</option>
        </select>
    </div>
    <div class="col-6 col-md-2">
        <button type="submit" class="btn btn-outline-primary w-100">
            <i class="fa-solid fa-filter me-1"></i> Filter
        </button>
    </div>
    <?php if ($search !== '' || $filterStatus !== '' || $filterRole > 0 || $filterMethod !== ''): ?>
        <div class="col-12 col-md-2">
            <a href="<?php echo htmlspecialchars(Site::url('admin/users'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary w-100">
                <i class="fa-solid fa-times me-1"></i> Clear
            </a>
        </div>
    <?php endif; ?>
</form>

<?php
// 🚪 #1136: does the Offboarding page open at all? It ships switched off, and the
//    router refuses a switched-off app's pages, so a button to it would be a dead
//    end. Asked once, the same way the router asks (AppRegistry::isEnabled()).
$offboardingOpens = AppRegistry::isEnabled('offboarding');
?>
<!-- 📋 User list -->
<div class="portal-data-list">
    <!-- 🏷️ Header row -->
    <div class="portal-data-row portal-data-header d-none d-md-flex">
        <div class="col-md-3">Name</div>
        <div class="col-md-3">Email / Username</div>
        <div class="col-md-2">Roles here</div>
        <div class="col-md-2">Status</div>
        <div class="col-md-2 text-end">Actions</div>
    </div>

    <?php foreach ($users as $user): ?>
        <?php
        $uid      = (int) $user['userID'];
        $isActive = $user['isActive'] === '1' || (int) $user['isActive'] === 1;
        $isAdmin  = $user['isAdmin'] === '1' || (int) $user['isAdmin'] === 1;
        $isRoot   = $user['isRootAdmin'] === '1' || (int) $user['isRootAdmin'] === 1;
        $roles    = $userRoles[$uid] ?? [];
        // 🔊 The person's name for the action buttons' spoken labels: several rows each saying
        //    just "Edit" cannot be told apart by a screen reader. Their name, else their address.
        $whoLabel = htmlspecialchars(trim((string) ($user['fullName'] ?? '')) !== '' ? (string) $user['fullName'] : (string) $user['emailAddress'], ENT_QUOTES, 'UTF-8');
        // 🛡️ #518: the same rule the save handler enforces, worked out
        //    here purely to decide what to DRAW — this class's own
        //    docblock is explicit that it never decides who may open a
        //    page, only how far a change may reach once someone is
        //    already on it. AccountGuard::REACH_ACCOUNT is used here
        //    because it is the widest everyday change (name/email/
        //    phone/password/active) — a row that shows an Edit button
        //    here can always at least change SOMETHING on that account.
        $rowVerdict = AccountGuard::decide(
            $actorGlobal,
            $rowFacts[$uid] ?? null,
            AccountGuard::REACH_ACCOUNT,
            $singleOrg
        )['verdict'];
        // 🏷️ #516: a SEPARATE verdict for granting ROLES, using
        //    REACH_THIS_ORG rather than REACH_ACCOUNT — deliberately
        //    different from $rowVerdict above. A site administrator whose
        //    member also belongs to another organisation sees "Changed by
        //    a global administrator" for the ACCOUNT (their email/phone/
        //    password reach beyond this organisation) yet may still grant
        //    a ROLE here, because a role only ever applies to THIS
        //    organisation and cannot reach the other one.
        $roleVerdict = AccountGuard::decide(
            $actorGlobal,
            $rowFacts[$uid] ?? null,
            AccountGuard::REACH_THIS_ORG,
            $singleOrg
        )['verdict'];
        // #497: the flag arrives as the whole number 1, not the text '1'.
        $memberHere = (($rowFacts[$uid]['thisOrgActive'] ?? null) === 1 || ($rowFacts[$uid]['thisOrgActive'] ?? null) === '1');
        ?>
        <div class="portal-data-row <?php echo $isActive === false ? 'opacity-50' : ''; ?>">
            <div class="col-12 col-md-3">
                <span class="d-md-none fw-semibold">Name: </span>
                <strong><?php echo htmlspecialchars($user['fullName'] ?? '', ENT_QUOTES, 'UTF-8'); ?></strong>
                <?php if ($isRoot === true): ?>
                    <span class="badge bg-danger ms-1" title="Root Admin">Root</span>
                <?php elseif ($isAdmin === true): ?>
                    <span class="badge bg-primary ms-1" title="Admin">Admin</span>
                <?php endif; ?>
            </div>
            <div class="col-12 col-md-3 text-break">
                <span class="d-md-none fw-semibold">Email: </span>
                <small><?php echo htmlspecialchars($user['emailAddress'], ENT_QUOTES, 'UTF-8'); ?></small>
                <?php if ($user['localUsername'] !== null): ?>
                    <br><span class="d-md-none fw-semibold">Username: </span>
                    <small class="text-muted"><i class="fa-solid fa-key me-1"></i><?php echo htmlspecialchars($user['localUsername'], ENT_QUOTES, 'UTF-8'); ?></small>
                <?php endif; ?>
            </div>
            <div class="col-12 col-md-2">
                <span class="d-md-none fw-semibold">Roles: </span>
                <?php if (count($roles) > 0): ?>
                    <?php foreach (($holdingsByUser[$uid] ?? []) as $heldRoleId => $role): ?>
                        <span class="badge bg-secondary me-1"><?php echo htmlspecialchars((string) $role, ENT_QUOTES, 'UTF-8'); ?><?php if (isset($fromGroupRoles[$uid][(int) $heldRoleId]) === true): ?> <i class="fa-solid fa-users-gear ms-1" title="Given by a sign-in group. It is checked again at every sign-in, so removing it by hand only lasts until the next one." aria-label="given by a sign-in group"></i><?php endif; ?></span>
                    <?php endforeach; ?>
                <?php else: ?>
                    <span class="text-muted small">No roles</span>
                <?php endif; ?>
            </div>
            <div class="col-12 col-md-2">
                <span class="d-md-none fw-semibold">Status: </span>
                <?php if ($isActive === true): ?>
                    <span class="badge bg-success"><i class="fa-solid fa-check me-1"></i>Active</span>
                <?php else: ?>
                    <span class="badge bg-secondary"><i class="fa-solid fa-ban me-1"></i>Inactive</span>
                <?php endif; ?>
                <?php if ($user['lastLogin'] !== null): ?>
                    <br><small class="text-muted">Last login: <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment($user['lastLogin'], 'Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8'); ?></small>
                <?php endif; ?>
            </div>
            <div class="col-12 col-md-2 text-md-end mt-2 mt-md-0">
                <?php if ($rowVerdict === AccountGuard::ALLOW): ?>
                    <button class="btn btn-sm btn-outline-primary portal-edit-user-btn"
                            data-bs-toggle="modal" data-bs-target="#editUserModal"
                            data-uid="<?php echo $uid; ?>"
                            data-fullname="<?php echo htmlspecialchars($user['fullName'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            data-email="<?php echo htmlspecialchars($user['emailAddress'], ENT_QUOTES, 'UTF-8'); ?>"
                            data-phone="<?php echo htmlspecialchars($user['phoneNumber'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            data-active="<?php echo $isActive ? '1' : '0'; ?>"
                            data-admin="<?php echo $isAdmin ? '1' : '0'; ?>"
                            data-rootadmin="<?php echo $isRoot ? '1' : '0'; ?>"
                            data-password="<?php echo htmlspecialchars($signInFacts[$uid]['password'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            data-signin="<?php echo htmlspecialchars($signInFacts[$uid]['note'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            aria-label="Edit <?php echo $whoLabel; ?>">
                        <i class="fa-solid fa-pen me-1" aria-hidden="true"></i>Edit
                    </button>
                    <?php // 🚪 #1136: the way to the per-person offboarding page, which nothing linked. Drawn only where that page would open: the Offboarding app is on, and the same verdict the page asks for its button (REACH_ACCOUNT, which is $rowVerdict) allows. An erased or merged account gets the badges below instead, never this link, and nobody is offered it on their OWN line (the offboarding page refuses "You can't offboard your own account"). ?>
                    <?php if ($offboardingOpens === true && $uid !== (int) ($_SESSION['user_id'] ?? 0)): ?>
                        <a class="btn btn-sm btn-outline-danger ms-1" data-offboard-link aria-label="Offboard <?php echo $whoLabel; ?>"
                           href="<?php echo htmlspecialchars(Site::url('offboarding/user') . '?id=' . $uid, ENT_QUOTES, 'UTF-8'); ?>">
                            <i class="fa-solid fa-door-open me-1" aria-hidden="true"></i>Offboard
                        </a>
                    <?php endif; ?>
                <?php elseif ($rowVerdict === AccountGuard::GLOBAL_ONLY): ?>
                    <!-- 🛡️ #518: this row is real (it belongs to this organisation, or this
                         is a global administrator's own view), but only a global
                         administrator may change it — see AccountGuard::message(). -->
                    <span class="badge text-bg-light border" title="Only a global administrator can change this account">Changed by a global administrator</span>
                <?php elseif ($rowVerdict === AccountGuard::ERASED): ?>
                    <?php // 🗑️ #977: erased on request. No Edit button and no form, because
                          // nobody may change it (AccountGuard::decide(), row 3a); the badge
                          // says why, so its absence is not mistaken for a fault. The edit
                          // form is a dialog filled from the Edit button, so leaving the
                          // button out is what leaves the form out. A PHP comment, not an
                          // HTML one, so the note is not sent to the browser. ?>
                    <span class="badge text-bg-light border" title="<?php echo htmlspecialchars(AccountGuard::message(AccountGuard::ERASED, AccountGuard::REACH_ACCOUNT), ENT_QUOTES, 'UTF-8'); ?>">Erased on request, cannot be changed</span>
                <?php elseif ($rowVerdict === AccountGuard::MERGED): ?>
                    <?php // #1064 round 5: merged into another account (row 3b). ?>
                    <span class="badge text-bg-light border" data-merged-away title="<?php echo htmlspecialchars(AccountGuard::message(AccountGuard::MERGED, AccountGuard::REACH_ACCOUNT), ENT_QUOTES, 'UTF-8'); ?>">Merged into another account, cannot be changed</span>
                <?php endif; ?>
                <?php // A15: quick ways on from a row. Activity opens the History page already narrowed to this person; Merge only where its own page would open. ?>
                <a class="btn btn-sm btn-outline-secondary ms-1" data-user-activity-link title="What this person has done" aria-label="Activity of <?php echo $whoLabel; ?>"
                   href="<?php echo htmlspecialchars(Site::url('admin/activity') . '?' . http_build_query(['user' => (string) $uid]), ENT_QUOTES, 'UTF-8'); ?>">
                    <i class="fa-solid fa-clock-rotate-left me-1" aria-hidden="true"></i>Activity
                </a>
                <?php if ($rowVerdict === AccountGuard::ALLOW && App::can(Capabilities::ACCOUNTS_MERGE) === true): ?>
                    <a class="btn btn-sm btn-outline-secondary ms-1" data-user-merge-link title="Merge this account into another (this one is the duplicate)" aria-label="Merge <?php echo $whoLabel; ?> into another account"
                       href="<?php echo htmlspecialchars(Site::url('admin/users/merge') . '?' . http_build_query(['duplicate' => (string) $uid]), ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fa-solid fa-code-merge me-1" aria-hidden="true"></i>Merge
                    </a>
                <?php endif; ?>
                <?php // A NOT_FOUND verdict here means the account changed between the
                      // list query and this render (e.g. it was offboarded a moment
                      // ago); drawing neither control is the safe, honest answer. ?>
                <?php if ($roleVerdict === AccountGuard::ALLOW && $memberHere === true): ?>
                    <?php
                    // 🏷️ #516: a global administrator viewing a NON-member of
                    //    the organisation open right now has nothing to grant
                    //    here ($memberHere === false) — kept as a SEPARATE
                    //    condition from $roleVerdict, because REACH_THIS_ORG
                    //    alone does not know whether the row is even a member
                    //    of this organisation to begin with.
                    $heldIds = [];
                    foreach ($holdingsByUser[$uid] ?? [] as $rid => $rname) {
                        $heldIds[] = $rid;
                    }
                    ?>
                    <button class="btn btn-sm btn-outline-secondary portal-roles-btn"
                            data-bs-toggle="modal" data-bs-target="#rolesModal"
                            data-uid="<?php echo $uid; ?>"
                            data-name="<?php echo htmlspecialchars($user['fullName'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            data-roles="<?php echo htmlspecialchars(implode(',', $heldIds), ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fa-solid fa-user-tag me-1"></i>Roles
                    </button>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php
// 📱 #833 round 2: "Showing N of M" and the page list may WRAP, and so may
//    the page list itself. On a middle page of a long member list (eight or
//    more pages) the two side by side were wider than a 320px phone, and the
//    whole page scrolled sideways.
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
    <p class="text-muted small mb-0">
        Showing <?php echo count($users); ?> of <?php echo $totalUsers; ?> user<?php echo $totalUsers !== 1 ? 's' : ''; ?>
        <?php if ($search !== ''): ?>
            matching &ldquo;<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>&rdquo;
        <?php endif; ?>
    </p>
    <?php if ($totalPages > 1): ?>
        <?php
        // 🔗 Build query string for pagination links
        $paginationParams = [];
        if ($search !== '') {
            $paginationParams['q'] = $search;
        }
        if ($filterStatus !== '') {
            $paginationParams['status'] = $filterStatus;
        }
        if ($filterRole > 0) {
            $paginationParams['role'] = (string) $filterRole;
        }
        if ($filterMethod !== '') {
            $paginationParams['method'] = $filterMethod;
        }
        $baseQuery = count($paginationParams) > 0 ? '&' . http_build_query($paginationParams) : '';
        ?>
        <nav aria-label="User list pagination">
            <ul class="pagination pagination-sm flex-wrap mb-0">
                <li class="page-item <?php echo $currentPage <= 1 ? 'disabled' : ''; ?>">
                    <a class="page-link" href="?page=<?php echo $currentPage - 1; ?><?php echo $baseQuery; ?>">
                        <i class="fa-solid fa-chevron-left"></i>
                    </a>
                </li>
                <?php
                // ONE "…" for each run of hidden pages (#852 item 1). This used to
                // print one at page 3 and another at page N-2, so page 1 of 9
                // showed « 1 2 … … 8 9 ». $inGap says the last thing printed was a "…".
                $inGap = false;
                ?>
                <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                    <?php if ($totalPages > 7 && $p > 2 && $p < $totalPages - 1 && abs($p - $currentPage) > 1): ?>
                        <?php if ($inGap === false): $inGap = true; ?>
                            <li class="page-item disabled"><span class="page-link">&hellip;</span></li>
                        <?php endif; ?>
                    <?php else: $inGap = false; ?>
                        <li class="page-item <?php echo $p === $currentPage ? 'active' : ''; ?>">
                            <a class="page-link" href="?page=<?php echo $p; ?><?php echo $baseQuery; ?>"><?php echo $p; ?></a>
                        </li>
                    <?php endif; ?>
                <?php endfor; ?>
                <li class="page-item <?php echo $currentPage >= $totalPages ? 'disabled' : ''; ?>">
                    <a class="page-link" href="?page=<?php echo $currentPage + 1; ?><?php echo $baseQuery; ?>">
                        <i class="fa-solid fa-chevron-right"></i>
                    </a>
                </li>
            </ul>
        </nav>
    <?php endif; ?>
</div>

<!-- ➕ Add User Modal -->
<div class="modal fade" id="addUserModal" tabindex="-1" aria-labelledby="addUserLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-fullscreen-sm-down">
        <div class="modal-content">
            <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/users/save'), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="create">
                <div class="modal-header">
                    <h5 class="modal-title" id="addUserLabel"><i class="fa-solid fa-user-plus me-1"></i> Add without e-mail</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-12 col-md-6">
                            <label class="form-label">Full Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="fullName" required>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label">Email Address <span class="text-danger">*</span></label>
                            <input type="email" class="form-control" name="emailAddress" required>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label">Phone Number</label>
                            <input type="tel" class="form-control" name="phoneNumber">
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label">Username (for local login)</label>
                            <input type="text" class="form-control" name="username" placeholder="Leave blank to skip local account">
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label">Password</label>
                            <input type="password" class="form-control" name="password"
                                   placeholder="Required if username is set"
                                   minlength="<?php echo (int) $policy['minLength']; ?>"
                                   maxlength="<?php echo (int) $policy['maxLength']; ?>"
                                   data-portal-password-input>
                            <div class="portal-password-strength mt-2" data-portal-password-meter hidden>
                                <div class="progress" style="height:6px;">
                                    <div class="progress-bar" role="progressbar" style="width:0%"></div>
                                </div>
                                <small class="form-text" data-portal-password-meter-label>Password strength</small>
                            </div>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label">Confirm Password</label>
                            <input type="password" class="form-control" name="password_confirm"
                                   minlength="<?php echo (int) $policy['minLength']; ?>"
                                   maxlength="<?php echo (int) $policy['maxLength']; ?>">
                        </div>
                        <div class="col-12">
                            <div class="small text-muted">
                                Password policy:
                                <?php echo htmlspecialchars(implode(' • ', $policy['rules']), ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="isActive" value="1" id="add-active" checked>
                                <label class="form-check-label" for="add-active">Active</label>
                            </div>
                            <?php // 🛡️ #518: the portal-wide Admin box only reaches every
                                  // organisation this account is ever added to, so only a
                                  // global administrator is shown it — save.php refuses the
                                  // change server-side too, even from a hand-made request. ?>
                            <?php if (AccountGuard::actorIsGlobal() === true): ?>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="isAdmin" value="1" id="add-admin">
                                <label class="form-check-label" for="add-admin">Admin</label>
                            </div>
                            <?php endif; ?>
                            <?php if (App::isRootAdmin() === true): ?>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="isRootAdmin" value="1" id="add-root">
                                <label class="form-check-label" for="add-root">Root Admin</label>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="fa-solid fa-user-plus me-1"></i>Create User</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ✏️ Edit User Modal -->
<div class="modal fade" id="editUserModal" tabindex="-1" aria-labelledby="editUserLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-fullscreen-sm-down">
        <div class="modal-content">
            <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/users/save'), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="userID" id="edit-userID">
                <div class="modal-header">
                    <h5 class="modal-title" id="editUserLabel"><i class="fa-solid fa-user-pen me-1"></i> Edit User</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-12 col-md-6">
                            <label class="form-label">Full Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="fullName" id="edit-fullName" required>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label">Email Address <span class="text-danger">*</span></label>
                            <input type="email" class="form-control" name="emailAddress" id="edit-emailAddress" required>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label">Phone Number</label>
                            <input type="tel" class="form-control" name="phoneNumber" id="edit-phoneNumber">
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label">New Password</label>
                            <div class="small text-muted mb-1" id="edit-signin-note" hidden></div>
                            <input type="password" class="form-control" name="password" id="edit-password"
                                   placeholder="Leave blank to change nothing"
                                   minlength="<?php echo (int) $policy['minLength']; ?>"
                                   maxlength="<?php echo (int) $policy['maxLength']; ?>"
                                   data-portal-password-input>
                            <div class="portal-password-strength mt-2" data-portal-password-meter hidden>
                                <div class="progress" style="height:6px;">
                                    <div class="progress-bar" role="progressbar" style="width:0%"></div>
                                </div>
                                <small class="form-text" data-portal-password-meter-label>Password strength</small>
                            </div>
                            <div class="small text-muted mt-1">
                                Policy: <?php echo htmlspecialchars(implode(' • ', $policy['rules']), ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                        </div>
                        <div class="col-12">
                            <?php // 🔐 D-305: said BEFORE, shown by the script below only while an account that is off has Active ticked. The same words for every administrator: it states a rule, no fact about this person. ?>
                            <div class="alert alert-warning small py-2" id="edit-return-note" hidden>
                                Switching this account on again does not give back administrator rights over the whole portal:
                                any Admin or Root Admin tick is removed, including one made now. To give it back, save first,
                                then edit the account again.
                            </div>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="isActive" value="1" id="edit-active">
                                <label class="form-check-label" for="edit-active">Active</label>
                            </div>
                            <?php // 🛡️ #518: see the matching comment above the Add dialog's Admin box. ?>
                            <?php if (AccountGuard::actorIsGlobal() === true): ?>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="isAdmin" value="1" id="edit-admin">
                                <label class="form-check-label" for="edit-admin">Admin</label>
                            </div>
                            <?php endif; ?>
                            <?php if (App::isRootAdmin() === true): ?>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="isRootAdmin" value="1" id="edit-root">
                                <label class="form-check-label" for="edit-root">Root Admin</label>
                            </div>
                            <?php endif; ?>
                        </div>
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

<!-- 📦 Edit modal population script -->
<script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
var editUserModal = document.getElementById('editUserModal');
editUserModal.addEventListener('show.bs.modal', function (event) {
    var btn = event.relatedTarget;
    document.getElementById('edit-userID').value       = btn.getAttribute('data-uid');
    document.getElementById('edit-fullName').value      = btn.getAttribute('data-fullname');
    document.getElementById('edit-emailAddress').value  = btn.getAttribute('data-email');
    document.getElementById('edit-phoneNumber').value   = btn.getAttribute('data-phone');
    document.getElementById('edit-active').checked      = btn.getAttribute('data-active') === '1';
    // #729: only an account that HAS a password is offered "keep current".
    var has  = btn.getAttribute('data-password');
    var note = document.getElementById('edit-signin-note');
    note.textContent = btn.getAttribute('data-signin');
    note.hidden = note.textContent === '';
    document.getElementById('edit-password').placeholder = has === '1' ? 'Leave blank to keep current'
        : (has === '0' ? 'Leave blank to add no password' : 'Leave blank to change nothing');
    // D-305: the warning belongs to an account that is off and is being switched on.
    editUserModal.setAttribute('data-was-off', btn.getAttribute('data-active') === '1' ? '0' : '1');
    document.getElementById('edit-return-note').hidden = true;
    // 🛡️ #518: the Admin box (like the Root Admin box below it) is only
    // drawn for a global administrator now. Without this null check, the
    // WHOLE Edit dialog would throw and stop populating the moment a
    // non-global administrator opened it, because the element simply
    // does not exist on the page for them.
    var adminEl = document.getElementById('edit-admin');
    if (adminEl !== null) {
        adminEl.checked = btn.getAttribute('data-admin') === '1';
    }
    var rootEl = document.getElementById('edit-root');
    if (rootEl !== null) {
        rootEl.checked = btn.getAttribute('data-rootadmin') === '1';
    }
});
document.getElementById('edit-active').addEventListener('change', function () {
    document.getElementById('edit-return-note').hidden =
        !(this.checked && editUserModal.getAttribute('data-was-off') === '1');
});
</script>

<!-- 🏷️ Roles Modal (#516) — one checkbox per role THIS organisation has -->
<div class="modal fade" id="rolesModal" tabindex="-1" aria-labelledby="rolesLabel" aria-hidden="true">
    <div class="modal-dialog modal-fullscreen-sm-down">
        <div class="modal-content">
            <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/users/roles/save'), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="userID" id="roles-userID">
                <div class="modal-header">
                    <?php $rolesModalSite = Site::current(); ?>
                    <h5 class="modal-title" id="rolesLabel">
                        <i class="fa-solid fa-user-tag me-1"></i>Roles for <span id="roles-name"></span>
                        <?php if ($rolesModalSite !== null): ?>
                            in <?php echo htmlspecialchars((string) $rolesModalSite['siteName'], ENT_QUOTES, 'UTF-8'); ?>
                        <?php endif; ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php if (count($allRoles) === 0): ?>
                        <p class="text-muted mb-0">This organisation has no roles yet. Add one at <a href="<?php echo htmlspecialchars(Site::url('admin/roles'), ENT_QUOTES, 'UTF-8'); ?>">Admin &rarr; Roles</a>.</p>
                    <?php else: ?>
                        <?php foreach ($allRoles as $role): ?>
                            <?php $roleLocked = in_array(strtolower((string) $role['roleKey']), $rolesLockedHere, true); ?>
                            <div class="form-check">
                                <input class="form-check-input portal-role-checkbox" type="checkbox"
                                       name="roles[]" value="<?php echo (int) $role['roleID']; ?>"
                                       id="role-<?php echo (int) $role['roleID']; ?>"<?php echo $roleLocked === true ? ' disabled data-role-locked="1"' : ''; ?>>
                                <?php if ($roleLocked === true): ?>
                                    <?php // Carries the current answer; the script below switches it on only when the person holds the role. ?>
                                    <input type="hidden" name="roles[]" value="<?php echo (int) $role['roleID']; ?>" class="portal-role-locked-carry" disabled>
                                <?php endif; ?>
                                <label class="form-check-label" for="role-<?php echo (int) $role['roleID']; ?>">
                                    <?php echo htmlspecialchars($role['roleName'], ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if ($roleLocked === true): ?>
                                        <br><small class="text-muted"><i class="fa-solid fa-lock me-1"></i>Only a global administrator can give or take away this role, because it lets somebody set up the public website.</small>
                                    <?php endif; ?>
                                    <?php if (($role['description'] ?? null) !== null && $role['description'] !== ''): ?>
                                        <br><small class="text-muted"><?php echo htmlspecialchars($role['description'], ENT_QUOTES, 'UTF-8'); ?></small>
                                    <?php endif; ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1"></i>Save Roles</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- 📦 Roles modal population script (#516) -->
<script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
var rolesModal = document.getElementById('rolesModal');
rolesModal.addEventListener('show.bs.modal', function (event) {
    var btn = event.relatedTarget;
    document.getElementById('roles-userID').value = btn.getAttribute('data-uid');
    document.getElementById('roles-name').textContent = btn.getAttribute('data-name');
    var heldCsv = btn.getAttribute('data-roles') || '';
    var held = heldCsv.split(',').filter(function (v) { return v !== ''; });
    document.querySelectorAll('.portal-role-checkbox').forEach(function (box) {
        box.checked = held.indexOf(box.value) !== -1;
    });
    // D-093: a locked role's hidden carrier is sent only when the person holds it.
    document.querySelectorAll('.portal-role-locked-carry').forEach(function (carry) {
        carry.disabled = held.indexOf(carry.value) === -1;
    });
});
</script>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
