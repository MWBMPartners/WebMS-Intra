<?php
// Path: public_html/admin/sites/users.php
/**
 * -----------------------------------------------------------------------------
 * Admin — An organisation's users 🌐👥 ("Site User Assignments" until #973, D-179)
 * -----------------------------------------------------------------------------
 * Manage user-to-site assignments for a specific site. Umbrella admins can
 * add/remove users and toggle isSiteAdmin / isSiteRootAdmin flags.
 *
 * @package   Portal\App\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.9.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/45
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\AccountGuard;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\Memberships;
use Portal\Core\Roles;
use Portal\Core\Site;

// 🛡️ Umbrella admin only
if (App::isUmbrellaAdmin() === false) {
    http_response_code(403);
    echo t('error.umbrella_admin_only');
    exit();
}

$db     = App::db();
$siteId = (int) ($_GET['site'] ?? 0);

if ($siteId <= 0) {
    header('Location: ' . Site::url('admin/sites'), true, 302);
    exit();
}

// 📋 Fetch site info
$siteStmt = $db->prepare('SELECT siteID, siteName, siteKey FROM tblSites WHERE siteID = ? LIMIT 1');
if ($siteStmt === false) {
    http_response_code(500);
    echo t('error.database');
    exit();
}
$siteStmt->bind_param('i', $siteId);
$siteStmt->execute();
$siteInfo = $siteStmt->get_result()->fetch_assoc();
$siteStmt->close();

if ($siteInfo === null) {
    $_SESSION['flash_msg'] = 'That organisation was not found.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/sites'), true, 302);
    exit();
}

// 📝 Handle POST actions (add user, remove user, toggle role)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/sites'));
        exit();
    }

    $action = $_POST['action'] ?? '';

    // 🗑️ #977: an account erased on request is not changed here either —
    //    not added to an organisation, not made an administrator of one,
    //    and not removed from one. Every action on this page names ONE
    //    account, so the question is asked once, before the actions. The
    //    "add" list on this page only ever offers switched-on accounts, so
    //    an erased one can arrive only in a hand-made request; adding it
    //    would put an erased person back into an organisation's member
    //    list. Removing is refused as well, deliberately: the erasure
    //    already deleted every membership the account had, so there is
    //    nothing it needs, and one rule with no exceptions is the one that
    //    cannot be got half right (AccountGuard's docblock).
    $postedUserId = (int) ($_POST['userID'] ?? 0);
    if (in_array($action, ['add', 'remove', 'toggle_admin', 'toggle_root_admin'], true) === true
        && ($neverChanged = AccountGuard::checkNotErased($postedUserId, 'change organisation #' . $siteId . ' membership of account #' . $postedUserId)) !== AccountGuard::ALLOW) {
        // #1064 round 5: the verdict's own words (erased, or merged away).
        $_SESSION['flash_msg']  = AccountGuard::message($neverChanged, AccountGuard::REACH_ACCOUNT);
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/sites/users') . '?site=' . $siteId, true, 302);
        exit();
    }

    // 🚪 D-223 (#1142): on a ONE-organisation portal Remove is not offered and is
    //    refused here too (a hidden button is not a boundary). There a
    //    membership gates nothing, so Remove does not end anybody's access and
    //    reads as if it did; Offboarding and the Active tick are how a person
    //    leaves. AccountGuard::isSingleOrganisation() answers false (several
    //    organisations) when it cannot read, so a failed read never hides or
    //    refuses Remove wrongly. With several organisations nothing changes
    //    (D-212: Remove stays a deletion).
    if ($action === 'remove' && AccountGuard::isSingleOrganisation() === true) {
        $_SESSION['flash_msg']  = 'This portal has one organisation, so removing someone from it would not end their access. To make someone leave, use Offboarding or untick Active on Admin, Users. Nothing was changed.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/sites/users') . '?site=' . $siteId, true, 302);
        exit();
    }

    // 🔐 People sweep P1: removing a membership, or switching an organisation
    //    administrator flag off, must not leave the organisation with nobody
    //    who can open Admin. One transaction holds the question and the write
    //    below it, so two presses at once cannot each see the other person
    //    still in place. A refusal writes nothing.
    $guardedUserId = (int) ($_POST['userID'] ?? 0);
    $lessening = match ($action) {
        'remove'            => ['remove' => [$siteId]],
        'toggle_admin'      => ['site' => [$siteId => ['isSiteAdmin' => 'toggle']]],
        'toggle_root_admin' => ['site' => [$siteId => ['isSiteRootAdmin' => 'toggle']]],
        default             => null,
    };
    $inGuardTransaction = false;
    if ($lessening !== null && $guardedUserId > 0) {
        $db->begin_transaction();
        $inGuardTransaction = true;
        try {
            $whyNotLeft = AccountGuard::whyWouldLeaveNoAdministrator($db, $guardedUserId, $lessening);
        } catch (\Throwable $e) {
            $db->rollback();
            Logger::exception($e);
            $_SESSION['flash_msg']  = 'That could not be checked, so nothing was changed. Please try again.';
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('admin/sites/users') . '?site=' . $siteId, true, 302);
            exit();
        }
        if ($whyNotLeft !== null) {
            $db->rollback();
            $_SESSION['flash_msg']  = $whyNotLeft;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('admin/sites/users') . '?site=' . $siteId, true, 302);
            exit();
        }
    }

    if ($action === 'add') {
        // ➕ Add user to site
        $addUserId = (int) ($_POST['userID'] ?? 0);
        if ($addUserId > 0) {
            $addStmt = $db->prepare(
                'INSERT IGNORE INTO tblUserSites (userID, siteID, isSiteAdmin, isSiteRootAdmin) VALUES (?, ?, 0, 0)'
            );
            if ($addStmt !== false) {
                $addStmt->bind_param('ii', $addUserId, $siteId);
                $addStmt->execute();
                $addStmt->close();
                // #1129: a membership that is switched off is still a row, so the
                //    INSERT above did nothing. Switch it on. Administrator rights
                //    of this organisation are cleared first. Whatever else is
                //    still recorded for the person here APPLIES AGAIN the moment
                //    the membership is on: roles, departments, user groups, pages
                //    of Settings given to them by name, noticeboards they manage.
                //    (Offboarding deletes these; other ways of switching a
                //    membership off, such as the directory sync, do not.) Nothing
                //    is deleted here, and the message names what came back. A
                //    membership already on is left as it is.
                $offStmt = $db->prepare(Memberships::CLEAR_ADMIN_ONE_SQL);
                $offStmt->bind_param('ii', $addUserId, $siteId);
                $offStmt->execute();
                $offStmt->close();
                $onStmt = $db->prepare(Memberships::SWITCH_ON_ONE_SQL);
                $onStmt->bind_param('ii', $addUserId, $siteId);
                $onStmt->execute();
                // Only a membership that was switched off changes here: a new one
                // is already on with no leaving date.
                $cameBack = $onStmt->affected_rows === 1;
                $onStmt->close();
                Logger::activity('SiteUserAdd', 'Added user #' . $addUserId . ' to site #' . $siteId);
                $_SESSION['flash_msg'] = 'User added to the organisation.';
                $_SESSION['flash_type'] = 'success';
                if ($cameBack === true) {
                    $roleNames = array_values(Roles::holdingsForSite($db, $siteId)[$addUserId] ?? []);
                    sort($roleNames);
                    // Everything else a switched-off membership can still hold.
                    $alsoBack = [];
                    foreach ([
                        'departments'                             => 'SELECT COUNT(*) FROM tblUserDepts WHERE userID = ? AND siteID = ?',
                        'user groups'                             => 'SELECT COUNT(*) FROM tblUserGroups WHERE userID = ? AND siteID = ?',
                        'pages of Settings given to them by name' => 'SELECT COUNT(*) FROM tblCapabilityUserGrant WHERE userID = ? AND siteID = ?',
                        'noticeboards they manage'                => 'SELECT COUNT(*) FROM tblNoticeboardManagers WHERE userID = ? AND siteID = ?',
                    ] as $what => $heldSql) {
                        $heldStmt = $db->prepare($heldSql);
                        $heldStmt->bind_param('ii', $addUserId, $siteId);
                        $heldStmt->execute();
                        if ((int) ($heldStmt->get_result()->fetch_row()[0] ?? 0) > 0) {
                            $alsoBack[] = $what;
                        }
                        $heldStmt->close();
                    }

                    $words = 'Added again.';
                    if ($roleNames !== []) {
                        $words .= ' Their earlier roles in this organisation apply again: ' . implode(', ', $roleNames) . '.';
                    }
                    if ($alsoBack !== []) {
                        $words .= ' Also back in this organisation: ' . implode('; ', $alsoBack) . '.';
                    }
                    if ($roleNames !== [] || $alsoBack !== []) {
                        $words .= ' Remove any they should no longer have.';
                    }
                    $_SESSION['flash_msg'] = $words;
                }
            }
        }
    } elseif ($action === 'remove') {
        // ➖ Remove user from site
        $removeUserId = (int) ($_POST['userID'] ?? 0);
        if ($removeUserId > 0) {
            // 🏷️ #516: this DELETE now also removes, via the composite
            //    foreign key `fk_user_role_membership` on tblUserRoles,
            //    every role this person held IN THIS ORGANISATION ONLY —
            //    a role they hold in a DIFFERENT organisation is untouched,
            //    because that holding's own membership row is unaffected
            //    by this DELETE. No code change needed here; recorded so
            //    the next reader knows this DELETE now does more than it
            //    used to.
            // 👥 #517: the same DELETE also removes, through the composite
            //    foreign keys `fk_user_group_membership` (tblUserGroups) and
            //    `fk_user_dept_membership` (tblUserDepts), this person's
            //    user-group and department memberships IN THIS ORGANISATION
            //    ONLY, flags included. Their memberships in any other
            //    organisation are untouched, and so are memberships they
            //    ADDED for other people here (those rows only record who
            //    added them in `addedByID`, which is not part of either key).
            //    Proven on a real database while building #517.
            $rmStmt = $db->prepare('DELETE FROM tblUserSites WHERE userID = ? AND siteID = ?');
            if ($rmStmt !== false) {
                $rmStmt->bind_param('ii', $removeUserId, $siteId);
                $rmStmt->execute();
                $rmStmt->close();
                Logger::activity('SiteUserRemove', 'Removed user #' . $removeUserId . ' from site #' . $siteId);
                $_SESSION['flash_msg'] = 'User removed from the organisation.';
                $_SESSION['flash_type'] = 'success';
            }
        }
    } elseif ($action === 'toggle_admin') {
        // 🔄 Toggle isSiteAdmin
        $toggleUserId = (int) ($_POST['userID'] ?? 0);
        if ($toggleUserId > 0) {
            $tStmt = $db->prepare(
                'UPDATE tblUserSites SET isSiteAdmin = IF(isSiteAdmin = 1, 0, 1) WHERE userID = ? AND siteID = ?'
            );
            if ($tStmt !== false) {
                $tStmt->bind_param('ii', $toggleUserId, $siteId);
                $tStmt->execute();
                $tStmt->close();
                Logger::activity('SiteUserRole', 'Toggled site admin for user #' . $toggleUserId . ' on site #' . $siteId);
                $_SESSION['flash_msg'] = 'Organisation administrator setting updated.';
                $_SESSION['flash_type'] = 'success';
            }
        }
    } elseif ($action === 'toggle_root_admin') {
        // 🔄 Toggle isSiteRootAdmin
        $toggleUserId = (int) ($_POST['userID'] ?? 0);
        if ($toggleUserId > 0) {
            $tStmt = $db->prepare(
                'UPDATE tblUserSites SET isSiteRootAdmin = IF(isSiteRootAdmin = 1, 0, 1) WHERE userID = ? AND siteID = ?'
            );
            if ($tStmt !== false) {
                $tStmt->bind_param('ii', $toggleUserId, $siteId);
                $tStmt->execute();
                $tStmt->close();
                Logger::activity('SiteUserRole', 'Toggled site root admin for user #' . $toggleUserId . ' on site #' . $siteId);
                $_SESSION['flash_msg'] = 'Organisation root administrator setting updated.';
                $_SESSION['flash_type'] = 'success';
            }
        }
    }

    if ($inGuardTransaction === true) {
        $db->commit();
    }

    header('Location: ' . Site::url('admin/sites/users') . '?site=' . $siteId, true, 302);
    exit();
}

// 📋 Fetch users assigned to this site
$assignedStmt = $db->prepare(
    'SELECT U.userID, U.fullName, U.emailAddress, U.isActive, U.isRootAdmin, '
    . 'US.isSiteAdmin, US.isSiteRootAdmin, US.isActive AS siteActive '
    . 'FROM tblUserSites US '
    . 'JOIN tblUsers U ON U.userID = US.userID '
    . 'WHERE US.siteID = ? '
    . 'ORDER BY U.fullName ASC'
);
$assignedUsers = [];
if ($assignedStmt !== false) {
    $assignedStmt->bind_param('i', $siteId);
    $assignedStmt->execute();
    $assignedUsers = $assignedStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $assignedStmt->close();
}

// 📋 Fetch users NOT assigned to this site (for add dropdown)
$unassignedStmt = $db->prepare(
    'SELECT U.userID, U.fullName, U.emailAddress '
    . 'FROM tblUsers U '
    . 'WHERE U.isActive = 1 AND U.userID NOT IN ('
    . '  SELECT US.userID FROM tblUserSites US WHERE US.siteID = ? AND US.isActive = 1'
    . ') ORDER BY U.fullName ASC'
);
$unassignedUsers = [];
if ($unassignedStmt !== false) {
    $unassignedStmt->bind_param('i', $siteId);
    $unassignedStmt->execute();
    $unassignedUsers = $unassignedStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $unassignedStmt->close();
}

// 📋 Flash messages

// 🏷️ #1008: an account can have NO name. `tblUsers.fullName` is nullable, and
//    an erased account, or one made by a script, holds NULL there. This page
//    passed it straight to htmlspecialchars(), which under strict types throws
//    a TypeError on null — mid-page, after the header had gone, so the answer
//    was HTTP 200 with the list cut off and a fault in the error log. Every
//    name on this page is now shown through this one function, which says
//    plainly that there is no name rather than printing nothing (an empty
//    entry in a list of people reads as a fault in the page). The address is
//    NOT NULL in the schema, but is cast for the same reason: a page must not
//    depend on a column never being empty to finish drawing.
$personName = static function (mixed $name): string {
    $text = trim((string) ($name ?? ''));

    return $text === '' ? 'No name recorded' : $text;
};

$siteName    = htmlspecialchars($siteInfo['siteName'], ENT_QUOTES, 'UTF-8');
$pageTitle   = 'Users — ' . $siteInfo['siteName'];
$pageSection = 'admin';
$breadcrumbs = ['Admin' => Site::url('admin'), 'Organisations' => Site::url('admin/sites'), $siteInfo['siteName'] . ' Users' => ''];

// 🚪 D-223 (#1142): Remove is drawn only where several organisations are certain.
$removeOffered = AccountGuard::isSingleOrganisation() === false;

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3 mb-0">
        <i class="fa-solid fa-users me-2"></i> <?php echo $siteName; ?> — User Assignments
    </h1>
    <a href="<?php echo htmlspecialchars(Site::url('admin/sites'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">
        <i class="fa-solid fa-arrow-left me-1"></i> Back to Organisations
    </a>
</div>

<?php if ($removeOffered === false): ?>
<div class="alert alert-info" data-single-organisation-note>This portal has one organisation, so being a member of it does not control anybody's access. To make someone leave, use Offboarding or untick Active on Admin, Users.</div>
<?php endif; ?>

<?php if (count($unassignedUsers) > 0): ?>
<!-- ➕ Add user form -->
<div class="card mb-4">
    <div class="card-body">
        <form method="post" class="row g-2 align-items-end">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="add">
            <div class="col-auto flex-grow-1">
                <label for="addUserSelect" class="form-label">Add a user to this organisation</label>
                <select class="form-select" id="addUserSelect" name="userID" required>
                    <option value="">— Select user —</option>
                    <?php foreach ($unassignedUsers as $uu): ?>
                    <option value="<?php echo (int) $uu['userID']; ?>">
                        <?php echo htmlspecialchars($personName($uu['fullName']), ENT_QUOTES, 'UTF-8'); ?>
                        (<?php echo htmlspecialchars((string) ($uu['emailAddress'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-primary">
                    <i class="fa-solid fa-plus me-1"></i> Add
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- 📋 Assigned users list -->
<?php if (count($assignedUsers) === 0): ?>
<div class="alert alert-info">
    <i class="fa-solid fa-info-circle me-1"></i> No users belong to this organisation yet.
</div>
<?php else: ?>
<div class="table-responsive">
    <table class="table table-hover align-middle">
        <thead>
            <tr>
                <th>User</th>
                <th>Email</th>
                <th class="text-center">Organisation administrator</th>
                <th class="text-center">Organisation root administrator</th>
                <th class="text-center">Global administrator</th>
                <th class="text-end">Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($assignedUsers as $au): ?>
            <?php
            $auId       = (int) $au['userID'];
            $auName     = htmlspecialchars($personName($au['fullName']), ENT_QUOTES, 'UTF-8');
            $auEmail    = htmlspecialchars((string) ($au['emailAddress'] ?? ''), ENT_QUOTES, 'UTF-8');
            $isSA       = ((string) $au['isSiteAdmin'] === '1');
            $isSRA      = ((string) $au['isSiteRootAdmin'] === '1');
            $isUmbrella = ((string) $au['isRootAdmin'] === '1');
            ?>
            <tr>
                <td><?php echo $auName; ?></td>
                <td class="text-muted"><?php echo $auEmail; ?></td>
                <td class="text-center">
                    <form method="post" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="toggle_admin">
                        <input type="hidden" name="userID" value="<?php echo $auId; ?>">
                        <button type="submit" class="btn btn-sm <?php echo $isSA ? 'btn-success' : 'btn-outline-secondary'; ?>"
                                title="<?php echo ($isSA ? 'Remove ' : 'Make ') . $auName . ($isSA ? ' as this organisation&#039;s administrator' : ' this organisation&#039;s administrator'); ?>">
                            <i class="fa-solid <?php echo $isSA ? 'fa-check' : 'fa-minus'; ?>"></i>
                        </button>
                    </form>
                </td>
                <td class="text-center">
                    <form method="post" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="toggle_root_admin">
                        <input type="hidden" name="userID" value="<?php echo $auId; ?>">
                        <button type="submit" class="btn btn-sm <?php echo $isSRA ? 'btn-warning' : 'btn-outline-secondary'; ?>"
                                title="<?php echo ($isSRA ? 'Remove ' : 'Make ') . $auName . ($isSRA ? ' as this organisation&#039;s root administrator' : ' this organisation&#039;s root administrator'); ?>">
                            <i class="fa-solid <?php echo $isSRA ? 'fa-check' : 'fa-minus'; ?>"></i>
                        </button>
                    </form>
                </td>
                <td class="text-center">
                    <?php if ($isUmbrella === true): ?>
                    <span class="badge bg-primary"><i class="fa-solid fa-crown"></i></span>
                    <?php else: ?>
                    <span class="text-muted">—</span>
                    <?php endif; ?>
                </td>
                <td class="text-end">
                    <?php if ($removeOffered === true): ?>
                    <form method="post" class="d-inline"
                          data-confirm="Remove this user from the organisation?" data-confirm-destructive="true">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="remove">
                        <input type="hidden" name="userID" value="<?php echo $auId; ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Remove from the organisation">
                            <i class="fa-solid fa-user-minus"></i>
                        </button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
