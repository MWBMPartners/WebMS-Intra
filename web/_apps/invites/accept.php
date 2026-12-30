<?php
// Path: public_html/invites/accept.php  →  /auth/invite?token=...
/**
 * -----------------------------------------------------------------------------
 * Invite Onboarding — public acceptance page 🎟️
 * -----------------------------------------------------------------------------
 * GET  shows the self-registration form pre-filled with the invite's email.
 *      The username box may be left empty (#1238): one is then made from the
 *      e-mail address, and the person signs in with their e-mail address.
 * POST creates a tblUsers + tblLocalAccount row, marks the invitation
 *      accepted, signs the user in, redirects to dashboard.
 *
 * Security notes (#B6): password is checked against the admin-configured
 * policy via Auth::validatePassword() (not a hardcoded length check); the
 * session ID is regenerated before granting identity (fixation defence,
 * matching every other login path on a public pre-auth page); the site
 * context is set via Auth::initSessionSite() so multi-site invitees land
 * in the invite's site rather than session key `site_id` that Site::id()
 * never reads.
 *
 * #518 FIX (17 September 2026): an "admin" invitation used to set the
 * new account's PORTAL-WIDE isAdmin flag — a full takeover of every
 * organisation on the installation, from a single accepted invitation.
 * It now sets isSiteAdmin on the membership row for the invitation's own
 * organisation only.
 *
 * @package   Portal\Invites
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.3.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/239
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\AccountMerge;
use Portal\Core\App;
use Portal\Core\Asset;
use Portal\Core\Auth;
use Portal\Core\BrandColour;
use Portal\Core\Logger;
use Portal\Core\Markdown;
use Portal\Core\Memberships;
use Portal\Core\PublicWebsiteSetup;
use Portal\Core\Roles;
use Portal\Core\Site;

Auth::ensureSession();

$token = (string) ($_GET['token'] ?? ($_POST['token'] ?? ''));
$flash = '';
$flashType = 'info';

$invite = null;
if (preg_match('/^[a-f0-9]{64}$/i', $token) === 1) {
    $hash = hash('sha256', $token);
    $db = App::db();
    $stmt = $db->prepare(
        'SELECT invitationID, siteID, email, intendedRole, welcomeMessage, createdByID, '
        . '       expiresAt, acceptedAt, revokedAt '
        . 'FROM tblInvitation WHERE tokenHash = ? LIMIT 1'
    );
    if ($stmt !== false) {
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $invite = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
}

$valid = $invite !== null
       && $invite['acceptedAt'] === null
       && $invite['revokedAt'] === null
       && (int) \Portal\Core\I18n::momentTimestamp((string) $invite['expiresAt']) > time();

if ($valid === false) {
    http_response_code(410);
    $message = $invite === null
        ? 'This invitation link is invalid.'
        : ($invite['acceptedAt'] !== null
            ? 'This invitation has already been accepted.'
            : ($invite['revokedAt'] !== null
                ? 'This invitation has been revoked.'
                : 'This invitation has expired.'));
    // Drawn in the portal's ordinary page, like its other refusals.
    $pageTitle   = 'Invitation unavailable';
    $pageSection = '';
    $breadcrumbs = [];
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
    echo '<div class="portal-error-page"><h1 class="portal-error-title">Invitation unavailable</h1>'
       . '<p class="portal-error-text">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
       . '<p class="portal-error-text">Ask the person who invited you for a new link.</p>'
       . '<a class="btn btn-primary" href="' . htmlspecialchars(Site::url(''), ENT_QUOTES, 'UTF-8') . '">Return to portal</a></div>';
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
    exit();
}

// 🔁 Two saves at the same moment can make the database give up on one of them
//    (1213, a deadlock; 1205, it waited too long for the other). Nothing of
//    that one is kept, and neither means a name or an address is taken (#1114),
//    which is what the page used to say.
$tryAgain = 'Something else was being saved at the same moment, so nothing was done. Please try again.';
$clashed  = static fn (\Throwable $e): bool => $e instanceof \mysqli_sql_exception
    && ($e->getCode() === 1213 || $e->getCode() === 1205);

// 👤 Does the invited address already belong to an account (people sweep P2)?
//    Only the person SIGNED IN AS that account is told so, and only they are
//    offered "Accept". Everybody else holding the link (signed out, signed in
//    as somebody else, or the account is switched off) gets exactly the page an
//    address with no account gets: a link can be forwarded or read over a
//    shoulder, and "this address has an account", or "it is switched off", is
//    not theirs to learn. The form below offers "sign in" to everybody, so the
//    member still has a way in.
//    `emailAddress` has a unique key today; the ORDER BY keeps the choice fixed,
//    and on a usable account, should that ever not hold.
$existing = null;
$stmt = App::db()->prepare(
    'SELECT `u`.`userID`, `u`.`isActive` FROM `tblUsers` `u` WHERE `u`.`emailAddress` = ? '
    . 'ORDER BY (`u`.`isActive` = 1 AND NOT ' . AccountMerge::mergedAwaySql('`u`') . ') DESC, `u`.`userID` LIMIT 1'
);
$stmt->bind_param('s', $invite['email']);
$stmt->execute();
$existing = $stmt->get_result()->fetch_assoc();
$stmt->close();
$signedInAs = (int) ($_SESSION['user_id'] ?? 0);
$acceptPath = 'auth/invite?token=' . $token;

if ($existing !== null && $signedInAs > 0 && $signedInAs === (int) $existing['userID'] && (int) $existing['isActive'] === 1) {
    $existingId = (int) $existing['userID'];
    $problem    = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
            $problem = 'Form expired — please reload the page.';
        } else {
            $db             = App::db();
            $inviteSiteId   = (int) $invite['siteID'];
            $intendedRole   = (string) ($invite['intendedRole'] ?? 'user');
            $inviterId      = (int) ($invite['createdByID'] ?? 0);
            $refusedHandOut = false;
            $refused        = 'This invitation cannot be accepted as it stands. Please ask the person who invited you.';
            try {
                $db->begin_transaction();
                // 🔒 D-093's question first, before anything is written (#1114). It
                //    takes a lock on the organisation's row. Adding the membership
                //    takes a weaker (shared) lock on that same row, so two
                //    acceptances that each wrote first and asked afterwards each
                //    waited for the other: a deadlock. Asked first, the second
                //    simply waits its turn.
                if (($intendedRole === 'volunteer' || $intendedRole === 'staff')
                    && PublicWebsiteSetup::whyRoleChangeRefusedUnderLock($db, $inviterId, $inviteSiteId, [$intendedRole]) !== '') {
                    $refusedHandOut = true;
                    throw new \RuntimeException('Role hand-out refused (D-093)');
                }
                if (AccountMerge::mergedAwayUnderLock($db, $existingId) === true) {
                    throw new \RuntimeException('The account was merged away');
                }
                // The account, asked again under its lock: still switched on, still at the invited address.
                $stmt = $db->prepare('SELECT 1 FROM `tblUsers` WHERE `userID` = ? AND `isActive` = 1 AND `emailAddress` = ? FOR UPDATE');
                $stmt->bind_param('is', $existingId, $invite['email']);
                $stmt->execute();
                $still = $stmt->get_result()->fetch_row() !== null;
                $stmt->close();
                if ($still === false) {
                    throw new \RuntimeException('The account changed while the invitation was being accepted');
                }
                // The invitation is spent in one statement that only succeeds while it is unused.
                $stmt = $db->prepare('UPDATE `tblInvitation` SET `acceptedAt` = NOW(), `acceptedByID` = ? '
                    . 'WHERE `invitationID` = ? AND `acceptedAt` IS NULL AND `revokedAt` IS NULL AND `expiresAt` > NOW()');
                $stmt->bind_param('ii', $existingId, $invite['invitationID']);
                $stmt->execute();
                $spent = $stmt->affected_rows === 1;
                $stmt->close();
                if ($spent === false) {
                    throw new \RuntimeException('The invitation was used or withdrawn a moment ago');
                }

                $stmt = $db->prepare('SELECT `isActive` FROM `tblUserSites` WHERE `userID` = ? AND `siteID` = ? FOR UPDATE');
                $stmt->bind_param('ii', $existingId, $inviteSiteId);
                $stmt->execute();
                $membership = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($membership === null) {
                    $stmt = $db->prepare('INSERT INTO `tblUserSites` (`userID`, `siteID`, `isSiteAdmin`, `isActive`) VALUES (?, ?, 0, 1)');
                    $stmt->bind_param('ii', $existingId, $inviteSiteId);
                    $stmt->execute();
                    $stmt->close();
                } elseif ((int) $membership['isActive'] !== 1) {
                    // Old administrator ticks stay gone: only the invitation decides (below).
                    $stmt = $db->prepare(Memberships::CLEAR_ADMIN_ONE_SQL);
                    $stmt->bind_param('ii', $existingId, $inviteSiteId);
                    $stmt->execute();
                    $stmt->close();
                    $stmt = $db->prepare(Memberships::SWITCH_ON_ONE_SQL);
                    $stmt->bind_param('ii', $existingId, $inviteSiteId);
                    $stmt->execute();
                    $stmt->close();
                }

                if ($intendedRole === 'admin') {
                    // #518: an administrator of the inviting organisation only, never portal-wide.
                    $stmt = $db->prepare('UPDATE `tblUserSites` SET `isSiteAdmin` = 1 WHERE `userID` = ? AND `siteID` = ?');
                    $stmt->bind_param('ii', $existingId, $inviteSiteId);
                    $stmt->execute();
                    $stmt->close();
                } elseif ($intendedRole === 'volunteer' || $intendedRole === 'staff') {
                    $roleId = 0;
                    foreach (Roles::forSite($db, $inviteSiteId) as $roleRow) {
                        if ($roleRow['roleKey'] === $intendedRole) {
                            $roleId = $roleRow['roleID'];
                        }
                    }
                    $granted = $roleId > 0
                        ? Roles::grant($db, $existingId, $roleId, $inviteSiteId, $inviterId > 0 ? $inviterId : null)
                        : 'not_found';
                    if ($granted !== 'ok' && $granted !== 'unchanged') {
                        throw new \RuntimeException('The invited role could not be granted: ' . $granted);
                    }
                }
                $db->commit();
                $_SESSION['flash_msg']  = 'You have accepted the invitation.';
                $_SESSION['flash_type'] = 'success';
                header('Location: ' . Site::url(''));
                exit();
            } catch (\Throwable $e) {
                $db->rollback();
                if ($refusedHandOut === true) {
                    PublicWebsiteSetup::recordHandOutRefused($inviterId > 0 ? $inviterId : null, $inviteSiteId, 'an invitation being accepted');
                }
                Logger::errorPlatform('Invites', 'Warning', 'INVITE_EXISTING_REFUSED', $e->getMessage(), '');
                $problem = $clashed($e) === true ? $tryAgain : $refused;
            }
        }
    }

    $pageTitle   = 'Accept invitation';
    $pageSection = '';
    $breadcrumbs = [];
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
    echo '<div class="card mx-auto" style="max-width:480px" data-invite-existing><div class="card-body">'
       . '<h1 class="h4">Accept your invitation</h1>';
    if ($problem !== '') {
        echo '<div class="alert alert-danger">' . htmlspecialchars($problem, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $shownEmail = htmlspecialchars((string) $invite['email'], ENT_QUOTES, 'UTF-8');
    echo '<p>You are signed in as ' . $shownEmail . '. Press the button to accept.</p>'
       . '<form method="post"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8') . '">'
       . '<input type="hidden" name="token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">'
       . '<button type="submit" class="btn btn-primary">Accept the invitation</button></form>';
    echo '</div></div>';
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
    exit();
}

// One sentence for a user name that is taken AND for an address that already
// has an account, so the answer does not say which it was.
$notCreated = 'Your account could not be created with these details. Try a different username. '
    . 'If you already have an account here, sign in first and then open this link again.';

/**
 * A sign-in name for somebody who left the username box empty (#1238).
 *
 * Made from the part of the invited address before the "@", held to the same
 * characters a typed username is held to. It never contains "@", so it can
 * never equal a member's e-mail address (sign-in looks a name up as a username
 * OR an address), and it is only handed out when no sign-in name and no address
 * already matches it, compared the way the database compares them (ignoring
 * capitals). This is a choice of name, not the guarantee: Auth::setPassword()
 * asks again, and the unique key on the column is what finally decides.
 */
$usernameFromAddress = static function (\mysqli $db, string $email): string {
    $local = strtolower((string) strstr($email, '@', true));
    $base  = trim(substr((string) preg_replace('/[^a-z0-9._\-]+/', '', $local), 0, 40), '._-');
    if ($base === '') {
        $base = 'member';
    }
    $stmt = $db->prepare(
        'SELECT (SELECT COUNT(*) FROM `tblLocalAccounts` WHERE `username` = ?) '
        . '+ (SELECT COUNT(*) FROM `tblUsers` WHERE `emailAddress` = ?)'
    );
    for ($n = 1; $n <= 50; $n++) {
        $candidate = $n === 1 ? $base : $base . $n;
        $stmt->bind_param('ss', $candidate, $candidate);
        $stmt->execute();
        if ((int) $stmt->get_result()->fetch_row()[0] === 0) {
            $stmt->close();

            return $candidate;
        }
    }
    $stmt->close();

    return $base . '-' . bin2hex(random_bytes(4));
};

// What is shown back in the two boxes after a refused submit (never a password).
$typedName     = is_string($_POST['fullName'] ?? null) === true ? trim($_POST['fullName']) : '';
$typedUsername = is_string($_POST['username'] ?? null) === true ? trim($_POST['username']) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $flash = 'Form expired — please reload the page.';
        $flashType = 'danger';
    } else {
        $name     = trim((string) ($_POST['fullName'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $confirm  = (string) ($_POST['passwordConfirm'] ?? '');
        $username = trim((string) ($_POST['username'] ?? ''));

        // 🔐 Password policy (#B6a). This was previously a hardcoded
        // `strlen < 12` check that silently ignored whatever password
        // policy an admin had configured (uppercase/lowercase/number/
        // special-char requirements, a raised minimum, etc.) — the register
        // and reset-password flows both go through Auth::validatePassword(),
        // so this primary onboarding path needs to as well.
        $pwCheck = ($password !== '') ? Auth::validatePassword($password) : ['valid' => false, 'errors' => ['Password is required.']];

        if ($name === '') {
            $flash = 'Please tell us your name.';
            $flashType = 'danger';
        } elseif ($username !== '' && preg_match('/^[A-Za-z0-9._\-]{1,50}$/D', $username) !== 1) {
            // 🔒 The same rule the box's own pattern states, now enforced here:
            //    a request need not come from the box. Without it a username
            //    could be another member's e-mail address, and sign-in looks
            //    an identifier up as a username OR an e-mail address, so that
            //    member could be matched to this row and refused with the right
            //    password. No "@" means a username can never equal an address.
            $flash = 'A username may only use letters, numbers, dots, dashes and underscores (up to 50).';
            $flashType = 'danger';
        } elseif ($password !== $confirm) {
            $flash = 'Passwords do not match.';
            $flashType = 'danger';
        } elseif ($pwCheck['valid'] === false) {
            $flash = 'Password does not meet policy: ' . implode(' ', $pwCheck['errors']);
            $flashType = 'danger';
        } elseif ($existing !== null) {
            // Refused after the same checks a new address gets, in the same words
            // as a taken user name. Nothing is written.
            $flash = $notCreated;
            $flashType = 'danger';
        } else {
            $db = App::db();
            // 🧾 Whether the account has been CREATED (#902). The catch below
            //    used to answer every failure with "That username or email is
            //    already in use." and a rollback — right before the commit, and
            //    untrue after it: a failure in signing the new person in (the
            //    calls after the commit) told them their name was taken for an
            //    account that had just been made, and left the form on screen to
            //    fill in again for an invitation that was now spent.
            //
            //    THAT WAS REACHABLE, and an earlier draft of this comment said it
            //    was not. Auth::initSessionSite() catches its own failures ONLY
            //    in multi-site session mode. In every other mode it calls
            //    Site::userBelongsTo() (through getUserSiteRole()) and
            //    Site::resolveDefaultSiteForUser(), whose prepare() and execute()
            //    are not caught and, under the portal's strict reporting
            //    (bootstrap.php sets MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR),
            //    THROW. So a database failure after the commit — a lost
            //    connection, a lock-wait timeout — landed here, with the person
            //    already written into the session. (Auth::beginSessionFor()
            //    throws only when no session is active, and ensureSession() at
            //    the top of this page starts one.) Part K of
            //    tools/two-step-selftest.php makes initSessionSite() throw to
            //    prove what is said now, and that the half-made sign-in is taken
            //    back.
            $committed = false;
            // 🎟️ #539: why the whole acceptance was refused, in plain words,
            //    and whether it was D-093's rule (recorded AFTER the rollback,
            //    because the activity log writes on this same connection).
            $refusedWhy      = '';
            $refusedHandOut  = false;
            try {
                $db->begin_transaction();

                // 🛡️ #518: role "admin" used to give the new account the
                //    PORTAL-WIDE isAdmin flag — administrator of EVERY
                //    organisation on the installation, not only the one
                //    that sent the invitation (proven on a real database
                //    while investigating #518). It now makes the person an
                //    administrator of THIS organisation only, via the
                //    site-scoped isSiteAdmin flag on their membership row.
                //    This also covers an invitation that was SENT before
                //    this fix shipped and is only now being accepted —
                //    deliberate, since intendedRole is read fresh here, at
                //    acceptance time, not frozen at send time.
                $intendedRole = (string) ($invite['intendedRole'] ?? 'user');
                $inviteSiteId = (int) $invite['siteID'];
                $inviterId    = (int) ($invite['createdByID'] ?? 0);

                // 🔒 D-093, asked of the INVITER (the person handing the role out)
                //    a second time, on facts read under the lock: a global
                //    administrator may have pointed "Set up the public website"
                //    at this role since the invitation was saved. Asked BEFORE
                //    anything is written (#1114): see the same question above for
                //    an existing member. It used to come after the new account and
                //    membership were written, and two acceptances at once then
                //    deadlocked and one was told their username was taken.
                if ($intendedRole === 'volunteer' || $intendedRole === 'staff') {
                    $whyNot = PublicWebsiteSetup::whyRoleChangeRefusedUnderLock($db, $inviterId, $inviteSiteId, [$intendedRole]);
                    if ($whyNot !== '') {
                        $refusedHandOut = true;
                        $refusedWhy     = 'This invitation cannot be accepted as it stands. Please ask the person who invited you.';
                        throw new \RuntimeException('Role hand-out refused (D-093)');
                    }
                }

                $stmt = $db->prepare(
                    'INSERT INTO tblUsers (fullName, emailAddress, isActive, isAdmin) '
                    . 'VALUES (?, ?, 1, 0)'
                );
                if ($stmt === false) {
                    throw new \RuntimeException('User prepare failed');
                }
                $stmt->bind_param('ss', $name, $invite['email']);
                $stmt->execute();
                $newUserId = (int) $stmt->insert_id;
                $stmt->close();

                // Site membership (tblUserSites) — isSiteAdmin=1 only for
                // an "admin" invitation, and only for THIS site.
                $isSiteAdmin = ($intendedRole === 'admin') ? 1 : 0;
                $stmt = $db->prepare(
                    'INSERT INTO tblUserSites (userID, siteID, isSiteAdmin, isActive) VALUES (?, ?, ?, 1)'
                );
                if ($stmt !== false) {
                    $stmt->bind_param('iii', $newUserId, $inviteSiteId, $isSiteAdmin);
                    $stmt->execute();
                    $stmt->close();
                }

                // 🎟️ #539: "volunteer" and "staff" used to be offered, stored and
                //    then ignored here, so the invited person arrived with no role
                //    at all. They are granted now, inside THIS transaction, so a
                //    role that cannot be granted takes the whole acceptance back
                //    (no account, no membership, no half-invited person), and
                //    the invitation stays usable once somebody has put it right.
                //    Read fresh at acceptance, like "admin" above, so an
                //    invitation sent before this fix is honoured too.
                if ($intendedRole === 'volunteer' || $intendedRole === 'staff') {
                    // D-093 was asked above, before the first write.
                    $roleId = 0;
                    foreach (Roles::forSite($db, $inviteSiteId) as $roleRow) {
                        if ($roleRow['roleKey'] === $intendedRole) {
                            $roleId = $roleRow['roleID'];
                        }
                    }
                    // The answer is checked: anything but 'ok' (a role deleted
                    // since the invitation was sent comes back as 'not_found')
                    // refuses the whole acceptance.
                    $granted = $roleId > 0
                        ? Roles::grant($db, $newUserId, $roleId, $inviteSiteId, $inviterId > 0 ? $inviterId : null)
                        : 'not_found';
                    if ($granted !== 'ok') {
                        $refusedWhy = 'This invitation cannot be accepted as it stands. Please ask the person who invited you.';
                        throw new \RuntimeException('The invited role could not be granted: ' . $granted);
                    }
                }

                // 🔑 ONE PLACE STORES A PASSWORD (#728).
                //
                //    The old code here was `if ($stmt !== false) { ... }` with
                //    NOTHING in the else — so a failed `prepare()` skipped the
                //    password write, and the page went on to mark the
                //    invitation accepted and SIGN THE PERSON IN. They would
                //    have an account they could never sign in to again, and
                //    their one-use invitation would be spent. Under strict mode
                //    `prepare()` throws, so that branch was unreachable; but
                //    the shape is the fault #728 is about, and the refusal
                //    below is now real rather than implied.
                //    An empty box means "make one for me" (#1238). If the name
                //    made was taken in the moment between choosing it and
                //    storing it, it is tried ONCE more with a random ending. A
                //    name the person TYPED is never changed for them.
                $signName = $username !== '' ? $username : $usernameFromAddress($db, (string) $invite['email']);
                for ($attempt = 1; ; $attempt++) {
                    $mayRetry = $username === '' && $attempt === 1;
                    try {
                        $stored = Auth::setPassword($db, $newUserId, $password, $signName);
                    } catch (\mysqli_sql_exception $duplicate) {
                        // 1062: the unique key on the sign-in name. Only that statement is undone.
                        if ($mayRetry === false || $duplicate->getCode() !== 1062) {
                            throw $duplicate;
                        }
                        $stored = ['ok' => false, 'why' => 'duplicate'];
                    }
                    if ($stored['ok'] === true || $mayRetry === false) {
                        break;
                    }
                    $signName = substr($signName, 0, 41) . '-' . bin2hex(random_bytes(4));
                }
                if ($stored['ok'] === false) {
                    // Inside the transaction, so the person, their membership
                    // and the acceptance all go back with it. The invitation
                    // stays usable, which is the whole point.
                    throw new \RuntimeException('The password could not be stored: ' . $stored['why']);
                }

                // Mark invitation accepted
                // #1115: the invitation was read before this transaction began, so
                //    it may have been withdrawn or used since. This statement
                //    locks its row and succeeds only while it is still unused;
                //    anything else takes the new account back.
                $stmt = $db->prepare(
                    'UPDATE `tblInvitation` SET `acceptedAt` = NOW(), `acceptedByID` = ? '
                    . 'WHERE `invitationID` = ? AND `acceptedAt` IS NULL AND `revokedAt` IS NULL'
                );
                $stmt->bind_param('ii', $newUserId, $invite['invitationID']);
                $stmt->execute();
                $spent = $stmt->affected_rows === 1;
                $stmt->close();
                if ($spent === false) {
                    $refusedWhy = 'This invitation has just been used or withdrawn, so no account was made. '
                        . 'Please ask the person who invited you for a new link.';
                    throw new \RuntimeException('The invitation was used or withdrawn a moment ago');
                }

                $db->commit();
                $committed = true;

                // 🔑 Replace the session ID before granting identity on this
                // public, pre-auth page (#B6b) — session fixation defence,
                // identical to every other place a session gets promoted to an
                // authenticated one — AND decide what is kept of the session
                // before it (#900). `Auth::beginSessionFor()` does both, in the
                // one place every sign-in path asks. This page does not refuse
                // a browser somebody is already signed in on, and the account
                // made here is always a NEW person, so whatever was waiting in
                // the session for the previous one is removed rather than handed
                // over. It used to be a bare `session_regenerate_id(true)`,
                // which keeps every entry.
                // See: https://owasp.org/www-community/attacks/Session_fixation
                Auth::beginSessionFor($newUserId);

                // Sign in (write session). `active_site_id` — NOT `site_id`
                // — is the key Site::id() actually reads (#B6c); the old
                // key silently landed multi-site invitees in the wrong
                // site on every request after signup. Auth::initSessionSite()
                // is the same site-context initializer the password/SSO/
                // WebAuthn login paths all call.
                $_SESSION['user_id'] = $newUserId;
                // #1138 item 8: every other sign-in sets the name and address the
                //    top bar shows; this one set neither, so a new member read
                //    "User" until they signed in again. They are the values
                //    just stored for the new account ($name was inserted as the
                //    full name and the invitation's address as the e-mail),
                //    never read from the request a second time.
                $_SESSION['user_name']  = $name;
                $_SESSION['user_email'] = (string) $invite['email'];
                Auth::initSessionSite($newUserId, $db);

                header('Location: ' . Site::url(''));
                exit();
            } catch (\Throwable $e) {
                if ($committed === true) {
                    // ✅ The account EXISTS and the invitation is spent; only
                    //    signing in failed. Take back anything of a sign-in
                    //    that got part-way (a session naming the person with no
                    //    organisation chosen is not a state any page expects),
                    //    record why, and say what is true: the account is
                    //    there, sign in with what you just chose. Not the form
                    //    again — it would be refused as "already accepted".
                    unset($_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['user_email']);
                    Logger::errorPlatform('Invites', 'Error', 'INVITE_SIGNIN_FAIL', $e->getMessage(), '');
                    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title>Invitation</title></head>'
                       . '<body style="font-family:system-ui;text-align:center;padding:4rem 1rem;">'
                       . '<h1>Your account has been created</h1>'
                       . '<p>You could not be signed in automatically. Please sign in with your e-mail address and the password you have just chosen.</p>'
                       . '<p><a href="' . htmlspecialchars(Site::url('login'), ENT_QUOTES, 'UTF-8') . '">Sign in</a></p></body></html>';
                    exit();
                }
                $db->rollback();
                if ($refusedHandOut === true) {
                    PublicWebsiteSetup::recordHandOutRefused((int) ($invite['createdByID'] ?? 0) > 0 ? (int) $invite['createdByID'] : null, (int) $invite['siteID'], 'an invitation being accepted');
                }
                if ($refusedWhy !== '') {
                    Logger::errorPlatform('Invites', 'Warning', 'INVITE_ROLE_REFUSED', $e->getMessage(), '');
                    $flash = $refusedWhy;
                    $flashType = 'danger';
                } elseif ($clashed($e) === true) {
                    Logger::errorPlatform('Invites', 'Warning', 'INVITE_ACCEPT_CLASH', $e->getMessage(), '');
                    $flash = $tryAgain;
                    $flashType = 'warning';
                } else {
                    // 🔐 Public pre-auth page — never reflect the raw exception
                    // message (table/column names on a duplicate-key, etc.) back
                    // to the client. Log it server-side and show a generic
                    // message instead, mirroring auth/reset-password/save.php.
                    Logger::errorPlatform('Invites', 'Error', 'INVITE_ACCEPT_FAIL', $e->getMessage(), '');
                    $flash = $notCreated;
                    $flashType = 'danger';
                }
            }
        }
    }
}

$portalName = (string) (App::settings()['site']['name'] ?? 'the portal');
$csrf = Auth::csrfToken();

// 🎨 Whose invitation this is (#1238): the INVITING organisation's name, logo
//    and colour, which need not be the organisation this address resolves to.
//    If its row cannot be read the page is drawn with the portal's own name
//    and the product's emblem; it must not fail somebody accepting.
$orgName   = $portalName;
$orgColour = '';
$orgLogo   = '';
try {
    $orgSiteId = (int) $invite['siteID'];
    $stmt = App::db()->prepare('SELECT `siteName`, `primaryColor` FROM `tblSites` WHERE `siteID` = ? LIMIT 1');
    $stmt->bind_param('i', $orgSiteId);
    $stmt->execute();
    $orgRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($orgRow !== null) {
        if (trim((string) $orgRow['siteName']) !== '') {
            $orgName = (string) $orgRow['siteName'];
        }
        $orgColour = (string) ($orgRow['primaryColor'] ?? '');
        if ($orgSiteId === Site::id()) {
            $orgLogo = Site::logoImages('', '', 'portal-invite-logo');
        } else {
            $orgLogoAddress = Site::headerLogoOfSite($orgSiteId);
            if ($orgLogoAddress !== null) {
                $orgLogo = '<img src="' . htmlspecialchars($orgLogoAddress, ENT_QUOTES, 'UTF-8') . '" alt="" class="portal-logo portal-logo-backing portal-invite-logo">';
            }
        }
    }
} catch (\Throwable) {
    // Drawn unbranded, below.
}
if ($orgLogo === '') {
    $orgLogo = '<img src="' . htmlspecialchars(Site::brandIconPath(), ENT_QUOTES, 'UTF-8') . '" alt="" class="portal-invite-logo">';
}
if (preg_match('/^#[0-9a-fA-F]{6}$/D', $orgColour) !== 1) {
    $orgColour = '#0d6efd';
}
$orgColourRgb = implode(', ', array_map('hexdec', str_split(substr($orgColour, 1), 2)));

// 🔐 Reflect the SAME configured password policy the server enforces above
// (#B6a) so the client-side hints never disagree with what the site
// actually requires — a hardcoded "min 12" here would mislead an admin
// who raised (or, on maxLength, could contradict) the real policy.
$passwordPolicy = Auth::passwordPolicy();
?>
<!doctype html>
<html lang="en" data-bs-theme="light" style="--portal-primary: <?php echo htmlspecialchars($orgColour, ENT_QUOTES, 'UTF-8'); ?>; --portal-primary-rgb: <?php echo htmlspecialchars($orgColourRgb, ENT_QUOTES, 'UTF-8'); ?>;">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Accept invitation — <?php echo htmlspecialchars($orgName, ENT_QUOTES, 'UTF-8'); ?></title>
    <?php
    // 🔗 #569 — the description, canonical address and preview card.
    //    This page prints its own <head>, so it includes the shared
    //    file itself rather than inheriting it from header.php.
    $pageTitle       = 'Accept invitation';
    $pageDescription = 'Accept your invitation and set up your account.';
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'head-meta.php';
    ?>
<?php echo Asset::bootstrapCss(); ?>
<?php echo Asset::portalCss(); ?>
<?php echo BrandColour::styleBlock($orgColour); ?>
<script nonce="<?php echo htmlspecialchars(App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
// The same choices header.php applies before the first paint: dark mode,
// colour-blind colours and easy-read text.
(function () {
    var html = document.documentElement, t = null, cb = null, read = null;
    try { t = localStorage.getItem('portal-theme'); cb = localStorage.getItem('portal-cb'); read = localStorage.getItem('portal-read'); } catch (e) { /* storage refused: the defaults */ }
    if (t !== 'dark' && t !== 'light') {
        t = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
    }
    html.setAttribute('data-bs-theme', t);
    if (cb === 'on') { html.setAttribute('data-portal-cb', 'on'); }
    if (read === 'on') { html.setAttribute('data-portal-read', 'on'); }
})();
</script>
<style>
.portal-invite{width:100%;max-width:480px;margin:0 auto;padding:1.5rem 1rem 2rem;}
.portal-invite .portal-invite-logo{display:block;margin:0 auto .5rem;height:3.5rem;width:auto;max-width:12rem;object-fit:contain;}
[data-bs-theme="dark"] .portal-invite .portal-logo-light.portal-invite-logo{display:none !important;}
[data-bs-theme="light"] .portal-invite .portal-logo-dark.portal-invite-logo{display:none !important;}
.portal-invite .card-body{overflow-wrap:anywhere;}
.portal-invite .form-control,.portal-invite .btn{min-height:44px;}
.flash{padding:.5rem .75rem;border-radius:.375rem;margin-bottom:1rem;}
.flash-warning{background:var(--bs-warning-bg-subtle);color:var(--bs-warning-text-emphasis);border:1px solid var(--bs-warning-border-subtle);}
.flash-danger{background:var(--bs-danger-bg-subtle);color:var(--bs-danger-text-emphasis);border:1px solid var(--bs-danger-border-subtle);}
</style>
</head>
<body>
<main class="portal-invite">
<?php echo $orgLogo; ?>
<p class="text-center fw-semibold mb-3" data-invite-organisation><?php echo htmlspecialchars($orgName, ENT_QUOTES, 'UTF-8'); ?></p>
<div class="card"><div class="card-body">
    <h1 class="h4">Welcome to <?php echo htmlspecialchars($orgName, ENT_QUOTES, 'UTF-8'); ?></h1>
    <?php if (trim((string) ($invite['welcomeMessage'] ?? '')) !== ''): ?>
        <?php // Shown as markdown. Markdown::render() escapes everything first. ?>
        <div><?php echo Markdown::render((string) $invite['welcomeMessage']); ?></div>
    <?php endif; ?>
    <p class="text-body-secondary">Set up your account to accept this invitation. Once it is made, you can sign in with your e-mail address and your password.</p>
    <?php if ($flash !== ''): ?>
        <div role="alert"><div class="flash flash-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flash, ENT_QUOTES, 'UTF-8'); ?></div></div>
    <?php endif; ?>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="token" value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>">
        <div class="mb-3">
            <label class="form-label" for="invite-email">Your e-mail address</label>
            <input class="form-control" id="invite-email" type="email" value="<?php echo htmlspecialchars((string) $invite['email'], ENT_QUOTES, 'UTF-8'); ?>" disabled>
        </div>
        <div class="mb-3">
            <label class="form-label" for="invite-name">Your full name</label>
            <input class="form-control" id="invite-name" type="text" name="fullName" required maxlength="255" autocomplete="name"
                   value="<?php echo htmlspecialchars($typedName, ENT_QUOTES, 'UTF-8'); ?>">
        </div>
        <div class="mb-3">
            <label class="form-label" for="invite-username">Username (optional)</label>
            <input class="form-control" id="invite-username" type="text" name="username" maxlength="50" pattern="[a-zA-Z0-9._\-]+"
                   autocapitalize="none" autocorrect="off" spellcheck="false" autocomplete="username"
                   aria-describedby="invite-username-hint"
                   value="<?php echo htmlspecialchars($typedUsername, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="form-text" id="invite-username-hint">You can leave this empty and sign in with your e-mail address. If you choose one, use letters, numbers, dots, dashes or underscores.</div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="invite-password">Choose a password</label>
            <input class="form-control" id="invite-password" type="password" name="password" required
                   minlength="<?php echo (int) $passwordPolicy['minLength']; ?>"
                   maxlength="<?php echo (int) $passwordPolicy['maxLength']; ?>"
                   autocomplete="new-password" aria-describedby="invite-password-rules">
            <div class="form-text" id="invite-password-rules"><?php echo htmlspecialchars(implode(' · ', $passwordPolicy['rules']), ENT_QUOTES, 'UTF-8'); ?></div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="invite-password-again">Type the password again</label>
            <input class="form-control" id="invite-password-again" type="password" name="passwordConfirm" required
                   minlength="<?php echo (int) $passwordPolicy['minLength']; ?>"
                   maxlength="<?php echo (int) $passwordPolicy['maxLength']; ?>"
                   autocomplete="new-password">
        </div>
        <button class="btn btn-primary w-100" type="submit">Create my account</button>
    </form>
    <?php if ($signedInAs > 0): ?>
        <form method="post" action="<?php echo htmlspecialchars(Site::url('logout'), ENT_QUOTES, 'UTF-8'); ?>" class="small text-body-secondary mt-3 mb-0">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
            Already have an account here? <button type="submit" class="btn btn-link btn-sm p-0 align-baseline">Sign out</button>, sign in with it, and open this link again.
        </form>
    <?php else: ?>
        <p class="small text-body-secondary mt-3 mb-0">Already have an account here? <a href="<?php echo htmlspecialchars(Site::url('login') . '?redirect=' . rawurlencode(Site::url($acceptPath)), ENT_QUOTES, 'UTF-8'); ?>">Sign in to accept</a></p>
    <?php endif; ?>
</div></div>
</main>
</body>
</html>
