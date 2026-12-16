<?php
// Path: _apps/invites/resend.php
/**
 * Invite Onboarding — "Send again" for an invitation that is still waiting.
 *
 * Makes a NEW link for the same invitation and delivers it exactly as a new
 * invitation is delivered. Only a fingerprint of a link is stored, so the old
 * link cannot be sent a second time; replacing the fingerprint is also what
 * makes the old link stop working.
 *
 * It asks what invites/save.php asks (administrator, form token, this
 * organisation, not already a member here, and for a volunteer or staff
 * invitation the role still exists and D-093 lets THIS person hand it out).
 * That last one matters: when the e-mail cannot be sent the link is shown to
 * whoever pressed the button, so sending again IS handing the role out.
 *
 * @package   Portal\Invites
 */

declare(strict_types=1);

use Portal\Core\AccountGuard;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\PortalAddress;
use Portal\Core\PublicWebsiteSetup;
use Portal\Core\Roles;
use Portal\Core\Router;
use Portal\Core\Site;

require_once __DIR__ . DIRECTORY_SEPARATOR . '_deliver.php';

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    exit();
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$db     = App::db();
$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);
$id     = (int) ($_POST['invitationID'] ?? 0);

$finish = static function (string $message, string $type): never {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . Site::url('invites'));
    exit();
};

$stmt = $db->prepare(
    'SELECT `email`, `intendedRole`, `welcomeMessage`, `tokenHash` FROM `tblInvitation` '
    . 'WHERE `invitationID` = ? AND `siteID` = ? AND `acceptedAt` IS NULL AND `revokedAt` IS NULL AND `expiresAt` > NOW()'
);
$stmt->bind_param('ii', $id, $siteId);
$stmt->execute();
$invite = $stmt->get_result()->fetch_assoc();
$stmt->close();
if ($invite === null) {
    $finish('That invitation is not waiting any more: it was accepted, revoked or has expired. Nothing was sent.', 'danger');
}

if (PortalAddress::absolute('auth/invite', $siteId) === '') {
    $finish('This portal does not know its own web address yet, so it cannot make a link. Set it on Admin, Settings, Organisation. Nothing was sent, and the earlier link still works.', 'danger');
}

$email = (string) $invite['email'];
$role  = (string) ($invite['intendedRole'] ?? 'user');

if ($role === 'volunteer' || $role === 'staff') {
    $roleExists = false;
    foreach (Roles::forSite($db, $siteId) as $roleRow) {
        if ($roleRow['roleKey'] === $role) {
            $roleExists = true;
        }
    }
    if ($roleExists === false) {
        $finish('This organisation has no "' . $role . '" role at the moment, so this invitation cannot be sent again. Revoke it and invite the person with another role. Nothing was sent.', 'danger');
    }
    $whyNot = PublicWebsiteSetup::whyRoleChangeRefused($db, $userId, $siteId, [$role]);
    if ($whyNot !== '') {
        PublicWebsiteSetup::recordHandOutRefused($userId > 0 ? $userId : null, $siteId, 'an invitation being sent again');
        $finish($whyNot . ' Nothing was sent, and the earlier link still works.', 'danger');
    }
}

// Only this organisation's own members are told apart, as in save.php (#521).
if (AccountGuard::isSingleOrganisation() === true) {
    $here = $db->prepare('SELECT 1 FROM `tblUsers` WHERE `emailAddress` = ? AND `isActive` = 1 LIMIT 1');
    $here->bind_param('s', $email);
} else {
    $here = $db->prepare('SELECT 1 FROM `tblUsers` u JOIN `tblUserSites` us ON us.`userID` = u.`userID` AND us.`siteID` = ? AND us.`isActive` = 1 '
        . 'WHERE u.`emailAddress` = ? AND u.`isActive` = 1 LIMIT 1');
    $here->bind_param('is', $siteId, $email);
}
$here->execute();
$isMember = $here->get_result()->fetch_row() !== null;
$here->close();
if ($isMember === true) {
    $finish($email . ' already has an account: give them the role on User management. Nothing was sent.', 'info');
}

$days      = max(1, min(90, (int) (App::settings('invites.default_expiry_days') ?? 7)));
$expiresAt = date('Y-m-d H:i:s', strtotime('+' . $days . ' days'));
$plaintext = bin2hex(random_bytes(32));
$hash      = hash('sha256', $plaintext);
$oldHash   = (string) $invite['tokenHash'];

// One statement, and only while the invitation is still waiting with the link
// read above: an acceptance, a revoke or a second press that got there first
// wins. `createdByID` becomes the person sending it again, because it is who
// acceptance asks D-093 of, and they are the one handing the link out now.
$stmt = $db->prepare(
    'UPDATE `tblInvitation` SET `tokenHash` = ?, `expiresAt` = ?, `createdByID` = ? '
    . 'WHERE `invitationID` = ? AND `siteID` = ? AND `tokenHash` = ? '
    . 'AND `acceptedAt` IS NULL AND `revokedAt` IS NULL AND `expiresAt` > NOW()'
);
$stmt->bind_param('ssiiis', $hash, $expiresAt, $userId, $id, $siteId, $oldHash);
$stmt->execute();
$renewed = $stmt->affected_rows === 1;
$stmt->close();
if ($renewed === false) {
    $finish('That invitation changed a moment ago, so nothing was sent. Have a look at the list and try again if it is still waiting.', 'warning');
}

Logger::activity('InvitationSentAgain', 'Invitation #' . $id . ' was given a new link and sent again', $userId);

$link    = PortalAddress::absolute('auth/invite?token=' . $plaintext, $siteId);
$outcome = invite_deliver($email, $link, $days, $expiresAt, (string) ($invite['welcomeMessage'] ?? ''));
if ($outcome === 'sent') {
    $finish('The invitation was sent again. The link sent before no longer works.', 'success');
}
if ($outcome === 'waiting') {
    $finish('The invitation is waiting to be sent again. The link sent before no longer works.', 'success');
}
// For ONE showing on /invites, which removes it as it draws it.
$_SESSION['invite_links_once'] = [['email' => $email, 'url' => $link]];
$finish('The invitation could not be e-mailed. Copy the link below and give it to the person yourself. It is shown once, and the link sent before no longer works.', 'warning');
