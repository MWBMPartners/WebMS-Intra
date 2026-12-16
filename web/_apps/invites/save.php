<?php
// Path: public_html/invites/save.php
/**
 * Invite Onboarding — POST handler. Issues one invitation per email address,
 * stores SHA-256 hash, sends invite email when Mailer is configured.
 *
 * #518 FIX (17 September 2026): the `role` field this page accepted was
 * never checked against the four roles the New Invitation form actually
 * offers — see invites/accept.php's matching fix for why that mattered:
 * any text stored here decided whether the accepted invitation carried
 * administrator rights.
 *
 * #500 (12 October 2026): the link in the e-mail comes from
 * Portal\Core\PortalAddress, the one place that decides the address in a
 * link the portal sends out. It used to read a `site.url` setting that
 * nothing seeded and fall back to the request's own Host header, which the
 * sender's browser chooses. When there is no address to give, NOTHING is
 * issued: only a fingerprint of each link is stored, so an invitation whose
 * e-mail cannot carry a working link could never be used by anybody.
 *
 * @package   Portal\Invites
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/239
 */

declare(strict_types=1);

use Portal\Core\AccountGuard;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\PortalAddress;
use Portal\Core\PublicWebsiteSetup;
use Portal\Core\Roles;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    // The portal's own "Access denied" page, not a blank one with one word on it.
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

$emailsRaw = (string) ($_POST['emails'] ?? '');
$role      = (string) ($_POST['role'] ?? 'user');
// 🛡️ #518: any text used to be stored here, and that value decides
//    whether an accepted invitation carries administrator rights
//    (invites/accept.php). Restricted to exactly the four roles the New
//    Invitation form itself offers — a hand-made request asking for
//    anything else quietly becomes an ordinary "user" invite instead.
if (in_array($role, ['user', 'volunteer', 'staff', 'admin'], true) === false) {
    $role = 'user';
}

// 🎟️ #539: "volunteer" and "staff" now really GRANT that role when the
//    invitation is accepted (invites/accept.php), so they are only offered
//    where they can be granted, and are judged by the same rule that governs
//    giving a role any other way:
//      1. this organisation must still HAVE a role with that key (a standard
//         role can be deleted), or the invitation could never be accepted;
//      2. D-093: if the role opens "Set up the public website", only that
//         organisation's global administrator may hand it out. The INVITER is
//         the one handing it out, so the inviter is asked, here and again
//         under a lock when the invitation is accepted.
//    Nothing is stored when either refuses, and the refusal is plain.
if ($role === 'volunteer' || $role === 'staff') {
    $roleExists = false;
    foreach (Roles::forSite($db, $siteId) as $roleRow) {
        if ($roleRow['roleKey'] === $role) {
            $roleExists = true;
        }
    }
    if ($roleExists === false) {
        $_SESSION['flash_msg']  = 'This organisation has no "' . $role . '" role at the moment, so nobody can be invited with it. Choose another role, or add the role first. Nothing was sent.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('invites/new'));
        exit();
    }
    $whyNot = PublicWebsiteSetup::whyRoleChangeRefused($db, $userId, $siteId, [$role]);
    if ($whyNot !== '') {
        PublicWebsiteSetup::recordHandOutRefused($userId > 0 ? $userId : null, $siteId, 'an invitation');
        $_SESSION['flash_msg']  = $whyNot . ' Nothing was sent.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('invites/new'));
        exit();
    }
}
$days      = max(1, min(90, (int) ($_POST['expiryDays'] ?? 7)));
$message   = trim((string) ($_POST['welcomeMessage'] ?? ''));

$emails = array_filter(
    array_map('trim', preg_split('/[\r\n,]+/', $emailsRaw) ?: []),
    static fn (string $e): bool => $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) !== false
);
if (count($emails) === 0) {
    $_SESSION['flash_msg']  = 'None of those looked like an e-mail address, so no invitation was made.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('invites/new'));
    exit();
}

$expiresAt = date('Y-m-d H:i:s', strtotime('+' . $days . ' days'));
$portalName = (string) (App::settings()['site']['name'] ?? 'the portal');

// 🔗 No address, no invitations (see the file header). Asked once, before
//    anything is stored, so a refusal leaves nothing behind. The form page
//    asks the same question and says why in words, so sending the person
//    back there is the message. (A message carried in the session would be
//    lost: neither invitations page shows one.)
if (PortalAddress::absolute('auth/invite', $siteId) === '') {
    header('Location: ' . Site::url('invites/new'));
    exit();
}

// 📬 What became of each invitation (people sweep P2). "Issued 2
//    invitation(s)" used to be said over two e-mails that were never sent: a
//    fresh installation has no way to send mail, and only a fingerprint of each
//    link is stored, so those invitations could never be used by anybody. The
//    words now follow Mailer::lastOutcome(), and a link whose e-mail was not
//    sent or kept is shown ONCE on /invites for the administrator to hand over.
$sent        = 0;
$waiting     = 0;
$toHandOver  = [];   // [['email' => ..., 'url' => ...]], for ONE showing
$alreadyHere = [];
$inviterName = trim((string) (App::user()['fullName'] ?? ''));
$singleOrg   = AccountGuard::isSingleOrganisation();
foreach (array_unique($emails) as $email) {
    // 👤 Somebody who already has an account IN THIS ORGANISATION needs a role
    //    on User management, not an invitation. Only this organisation's own
    //    members are told apart here: whether an address has an account in
    //    another organisation is not this administrator's to know (#521).
    $here = $singleOrg === true
        ? $db->prepare('SELECT 1 FROM `tblUsers` WHERE `emailAddress` = ? AND `isActive` = 1 LIMIT 1')
        : $db->prepare('SELECT 1 FROM `tblUsers` u JOIN `tblUserSites` us ON us.`userID` = u.`userID` AND us.`siteID` = ? AND us.`isActive` = 1 '
            . 'WHERE u.`emailAddress` = ? AND u.`isActive` = 1 LIMIT 1');
    if ($singleOrg === true) {
        $here->bind_param('s', $email);
    } else {
        $here->bind_param('is', $siteId, $email);
    }
    $here->execute();
    $isMember = $here->get_result()->fetch_row() !== null;
    $here->close();
    if ($isMember === true) {
        $alreadyHere[] = $email;
        continue;
    }

    // Skip if an unredeemed unrevoked unexpired invite already exists.
    $stmt = $db->prepare(
        'SELECT 1 FROM tblInvitation '
        . 'WHERE siteID = ? AND email = ? AND acceptedAt IS NULL AND revokedAt IS NULL AND expiresAt > NOW() '
        . 'LIMIT 1'
    );
    if ($stmt !== false) {
        $stmt->bind_param('is', $siteId, $email);
        $stmt->execute();
        $exists = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        if ($exists === true) {
            continue;
        }
    }

    $plaintext = bin2hex(random_bytes(32));
    $hash      = hash('sha256', $plaintext);

    try {
        $stmt = $db->prepare(
            'INSERT INTO tblInvitation (siteID, email, tokenHash, intendedRole, welcomeMessage, expiresAt, createdByID) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        if ($stmt !== false) {
            $msg = $message !== '' ? $message : null;
            $stmt->bind_param('isssssi', $siteId, $email, $hash, $role, $msg, $expiresAt, $userId);
            $stmt->execute();
            $stmt->close();
        }
    } catch (\Throwable $e) {
        \Portal\Core\Logger::errorPlatform('Invites', 'Warning', 'SAVE', $e->getMessage(), '');
        continue;
    }

    // Send invite email via Mailer + templates/email/invite.html.php (#243).
    $link    = PortalAddress::absolute('auth/invite?token=' . $plaintext, $siteId);
    $outcome = '';
    if (class_exists('Portal\\Core\\Mailer') === true) {
        try {
            \Portal\Core\Mailer::sendTemplated(
                $email,
                'You\'re invited to ' . $portalName,
                'invite',
                [
                    'inviterName' => $inviterName,
                    'portalName'  => $portalName,
                    'inviteUrl'   => $link,
                    'expiresAt'   => 'in ' . $days . ($days === 1 ? ' day' : ' days'),
                    'message'     => $message,
                ],
                [],
                // ⏳ Use-by (#592): the moment the invitation itself runs
                //    out, as a moment in UTC. An invitation kept in the mail
                //    queue and sent after that would carry a dead link.
                //    ($expiresAt above is the same moment on PHP's own clock.)
                ['expiresAt' => gmdate('Y-m-d H:i:s', (int) strtotime($expiresAt))]
            );
        } catch (\Throwable $ignored) {
            // The invitation row exists; what became of the e-mail is read below.
        }
        $outcome = \Portal\Core\Mailer::lastOutcome();
    }
    if ($outcome === \Portal\Core\Mailer::OUTCOME_SENT) {
        $sent++;
    } elseif ($outcome === \Portal\Core\Mailer::OUTCOME_QUEUED || $outcome === \Portal\Core\Mailer::OUTCOME_HELD) {
        $waiting++;
    } else {
        $toHandOver[] = ['email' => $email, 'url' => $link];
    }
}

$words = [];
if ($sent > 0) {
    $words[] = $sent === 1 ? 'One invitation was sent.' : $sent . ' invitations were sent.';
}
if ($waiting > 0) {
    $words[] = $waiting === 1
        ? 'One invitation is waiting to be sent.'
        : $waiting . ' invitations are waiting to be sent.';
}
if ($toHandOver !== []) {
    $words[] = count($toHandOver) === 1
        ? 'One invitation could not be e-mailed. Copy the link below and give it to the person yourself. It is shown once.'
        : count($toHandOver) . ' invitations could not be e-mailed. Copy the links below and give each one to the person yourself. They are shown once.';
    // For ONE showing on /invites, which removes them as it draws them. The
    // plain link is never written to the database.
    $_SESSION['invite_links_once'] = $toHandOver;
}
foreach ($alreadyHere as $address) {
    $words[] = $address . ' already has an account: give them the role on User management. No invitation was made.';
}
if ($words === []) {
    $words[] = 'No new invitations were made: there is already an unused invitation for each of those addresses.';
}
$_SESSION['flash_msg']  = implode(' ', $words);
$_SESSION['flash_type'] = $toHandOver !== [] ? 'warning' : ($sent + $waiting > 0 ? 'success' : 'info');
header('Location: ' . Site::url('invites'));
exit();
