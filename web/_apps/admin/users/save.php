<?php
// Path: public_html/admin/users/save.php
/**
 * -----------------------------------------------------------------------------
 * User Management Save Handler 👥
 * -----------------------------------------------------------------------------
 * Handles create and update actions for user management. Processes POST data
 * from the add/edit modals, updates tblUsers and tblLocalAccounts, and
 * redirects back to the user management page with a flash message.
 *
 * -----------------------------------------------------------------------------
 * #518 FIX (17 September 2026): before this, "update" trusted the posted
 * userID completely — an administrator of ORGANISATION A, viewing this
 * page while A was the open organisation, could set a new password, a
 * new email address, or the portal-wide isAdmin flag on ANY account in
 * ANY organisation, including a global administrator's own account. There
 * was no ownership check anywhere in this file. Every change here goes
 * through Portal\Core\AccountGuard, which is the one place that now
 * decides how far a change is allowed to reach; see that class's own
 * docblock for the full story and what it cannot do.
 *
 * -----------------------------------------------------------------------------
 * #586 FIX (3 November 2026): "update" reported a new password as saved
 * when the account had never had one. It looked for the account's sign-in
 * row and wrote the new password only if it found one, so an account made
 * by an invitation nobody accepted, or one that signs in with Microsoft,
 * Google or a passkey, had nothing stored while the page still said
 * "updated successfully". Step 10b now works out BEFORE anything is
 * written whether the password can be stored at all: it creates the
 * sign-in row where the account has no other way in, and refuses the
 * whole save, saying why, where it cannot. Step 11 reads back that a
 * password really is held before step 12 claims anything.
 *
 * -----------------------------------------------------------------------------
 * #586 FIX, PART TWO (3 November 2026): the SAME fault was in the "create"
 * branch, and an independent check of part one found it. The sign-in insert is
 * wrapped in `if ($username !== '')`, and the Add User form labels that box
 * "Leave blank to skip local account" — so a typed password with the box left
 * blank stored nothing and the page said "created successfully". It now
 * refuses, in words, before anything is written. Same shape, same remedy: a
 * success message must never sit over a write that did not happen.
 *
 * -----------------------------------------------------------------------------
 * #977 FIX (11 November 2026): "update" changed an account that had been
 * ERASED on request. A global administrator could tick Active or change its
 * address, and the account then stopped reading as erased, which took the
 * name kept for tax out of the Gift Aid claim file and switched off the
 * refusal that stops a new statement being written over the kept one. Step
 * 2b now refuses, in words, before anything is compared or written; see
 * AccountGuard's docblock, "AN ERASED ACCOUNT CANNOT BE CHANGED BY ANYBODY".
 * The list page no longer offers an Edit button for such an account either.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.5.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\AccountGuard;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\Memberships;
use Portal\Core\Router;
use Portal\Core\Site;

// 🛡️ Admin access check
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

// 🛡️ Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('admin/users'));
    exit();
}

// 🛡️ CSRF verification
if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/users'));
    exit();
}

$action = $_POST['action'] ?? '';

// -----------------------------------------------------------------------------
// ➕ Create new user
// -----------------------------------------------------------------------------
if ($action === 'create') {
    // 🛡️ #518: only a global administrator may create an account that
    //    already carries the portal-wide isAdmin flag — App::isAdmin()
    //    treats anyone holding that flag as an administrator of EVERY
    //    organisation they later open, so handing it out from inside one
    //    organisation's own admin page would be a portal-wide grant.
    //    Checked before any other validation runs, so nothing is created
    //    (and no other error message can leak past this one) when this
    //    refuses.
    if (isset($_POST['isAdmin']) === true && AccountGuard::actorIsGlobal() === false) {
        AccountGuard::logRefusal(
            'create a new account with portal-wide administrator rights',
            AccountGuard::GLOBAL_ONLY,
            'portal_grant',
            null
        );
        $_SESSION['flash_msg']  = AccountGuard::message(AccountGuard::GLOBAL_ONLY, AccountGuard::REACH_PORTAL);
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    $fullName     = trim($_POST['fullName'] ?? '');
    $emailAddress = trim($_POST['emailAddress'] ?? '');
    $phoneNumber  = trim($_POST['phoneNumber'] ?? '');
    $username     = trim($_POST['username'] ?? '');
    $password     = $_POST['password'] ?? '';
    $passConfirm  = $_POST['password_confirm'] ?? '';
    $isActive     = isset($_POST['isActive']) === true ? 1 : 0;
    $isAdmin      = isset($_POST['isAdmin']) === true ? 1 : 0;
    $isRootAdmin  = (App::isRootAdmin() === true && isset($_POST['isRootAdmin']) === true) ? 1 : 0;

    // 🔍 Validation
    if ($fullName === '' || $emailAddress === '') {
        $_SESSION['flash_msg']  = 'Full name and email address are required.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    // 🔍 #521 (20 September 2026): addresses must stay unique across the
    //    WHOLE installation (one local-login row per address), so the old
    //    flat "a user with that email address already exists" message
    //    cannot simply be removed — but it used to tell a non-global
    //    administrator whether an address belongs to an account in ANOTHER
    //    organisation, which is not theirs to know. AccountGuard::
    //    emailAvailability() bounds that: an address in reach reads back
    //    plainly, one outside reach is refused with vaguer wording, rate
    //    limited (5/hour per administrator) and recorded for a global
    //    administrator — see that method's own docblock for the full design
    //    and what it deliberately still allows.
    $emailVerdict = AccountGuard::emailAvailability($emailAddress, null, 'create account');
    if ($emailVerdict !== AccountGuard::EMAIL_FREE) {
        $_SESSION['flash_msg']  = AccountGuard::emailMessage($emailVerdict);
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    // 🔍 If username provided, password is required
    if ($username !== '' && $password === '') {
        $_SESSION['flash_msg']  = 'Password is required when creating a local account.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    // 🔑 AND THE OTHER WAY ROUND — #586's EXACT FAULT, IN THIS BRANCH (fixed
    //    3 November 2026, found by an independent check of #586).
    //
    //    The sign-in insert further down is wrapped in `if ($username !== '')`,
    //    and the Sign-in name box on the Add User form is labelled "Leave
    //    blank to skip local account". So typing a password and leaving that
    //    box blank stored NO PASSWORD AT ALL and the page said
    //    'User "…" created successfully.' — a success message over a write
    //    that did not happen, which is the whole of #586 one branch along.
    //    An administrator who did that had every reason to believe the person
    //    could sign in.
    //
    //    IT REFUSES RATHER THAN INVENTING A SIGN-IN NAME. Step 10b of the
    //    update branch does use the e-mail address when it has nobody to ask,
    //    but that is a CORRECTION to an account that already exists; here the
    //    administrator is filling a form in and can simply be told. Nothing
    //    has been written yet — this is before the transaction — so refusing
    //    costs a retype and the other answer costs a password nobody holds.
    if ($username === '' && $password !== '') {
        $_SESSION['flash_msg']  = 'No account was created. A password was typed but the sign-in name box was '
            . 'left blank, and a password cannot be stored without one — that box is what decides whether this '
            . 'person gets a password sign-in at all. Type a sign-in name to give them one, or clear both '
            . 'password boxes to add the account without a password (they can then be invited, or sign in with '
            . 'Microsoft, Google or a passkey).';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    if ($password !== '' && $password !== $passConfirm) {
        $_SESSION['flash_msg']  = 'Passwords do not match.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    // 🛡️ Enforce password policy when a password was supplied
    if ($password !== '') {
        $check = Auth::validatePassword($password);
        if ($check['valid'] === false) {
            $_SESSION['flash_msg']  = 'Password does not meet policy: ' . implode(' ', $check['errors']);
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('admin/users'));
            exit();
        }
    }

    // 🔄 Wrap multi-table insert in a transaction for atomicity
    App::beginTransaction();

    try {
        // 📝 Insert user
        $stmt = $mysqli->prepare(
            'INSERT INTO tblUsers (fullName, emailAddress, phoneNumber, isActive, isAdmin, isRootAdmin) '
            . 'VALUES (?, ?, ?, ?, ?, ?)'
        );
        if ($stmt === false) {
            throw new \RuntimeException('Failed to prepare user insert: ' . $mysqli->error);
        }
        $stmt->bind_param('sssiii', $fullName, $emailAddress, $phoneNumber, $isActive, $isAdmin, $isRootAdmin);
        $stmt->execute();
        $newUserId = $stmt->insert_id;
        $stmt->close();

        if ($newUserId <= 0) {
            throw new \RuntimeException('User insert returned invalid ID.');
        }

        // 🔑 Create the sign-in details if a name was given. ONE PLACE
        //    STORES A PASSWORD (#728): `Auth::setPassword()` hashes it,
        //    creates the row, refuses a name that is too long or already in
        //    use, and READS THE WRITE BACK — which this branch never did.
        //    `isVerified` is left at the column's default (0) deliberately: an
        //    administrator typing a password is not the person proving their
        //    e-mail address. The whole save is in a transaction, so a refusal
        //    takes the new account back with it.
        if ($username !== '') {
            $stored = Auth::setPassword($mysqli, (int) $newUserId, $password, $username);
            if ($stored['ok'] === false) {
                throw new \RuntimeException('The password could not be stored: ' . $stored['why']);
            }
        }

        // 🛡️ #518: "Add User" used to create an account with NO
        //    membership row at all. Under the new rule that hides the
        //    very account the administrator who created it just made —
        //    an account with no tblUserSites row belongs to no
        //    organisation, so a non-global administrator would never see
        //    it again. This also closes the blocker #511 named: a brand
        //    new account is now, from the moment it exists, a member of
        //    the organisation it was created from.
        $stmt = $mysqli->prepare(
            'INSERT INTO tblUserSites (userID, siteID, isActive) VALUES (?, ?, 1)'
        );
        if ($stmt === false) {
            throw new \RuntimeException('Failed to prepare site membership insert: ' . $mysqli->error);
        }
        $newSiteId = Site::id();
        $stmt->bind_param('ii', $newUserId, $newSiteId);
        $stmt->execute();
        $stmt->close();

        App::commit();

        // #933: the new account's NUMBER, never its name or e-mail address.
        //    This record belongs to the ADMINISTRATOR (userID is who acted), so
        //    erasing the new member could never reach it: the name and address
        //    would have stayed in its words for as long as the log is kept.
        Logger::activity('UserCreated', 'Created user #' . (int) $newUserId, $_SESSION['user_id'] ?? null);

        $_SESSION['flash_msg']  = 'User "' . $fullName . '" created successfully.';
        $_SESSION['flash_type'] = 'success';
        header('Location: ' . Site::url('admin/users'));
        exit();

    } catch (\Throwable $ex) {
        App::rollback();
        Logger::exception($ex);
        $_SESSION['flash_msg']  = t('error.db_create_user');
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }
}

// -----------------------------------------------------------------------------
// ✏️ Update existing user
// -----------------------------------------------------------------------------
if ($action === 'update') {
    // 🛡️ #518: step 1 only reads the posted account number. NOTHING else
    //    may run before step 2's AccountGuard check — not the email-in-use
    //    lookup, not the password rules — because either of those could
    //    otherwise reveal something about an account this administrator
    //    has no business changing, before the guard has had a chance to
    //    say no.
    $userID = (int) ($_POST['userID'] ?? 0);
    if ($userID <= 0) {
        $_SESSION['flash_msg']  = AccountGuard::message(AccountGuard::NOT_FOUND, AccountGuard::REACH_VIEW);
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    // 🛡️ #518 step 2: is this administrator even allowed to SEE this
    //    account? A missing account and one that belongs to another
    //    organisation must look byte-for-byte identical here — see
    //    AccountGuard's own docblock for why.
    if (AccountGuard::check($userID, AccountGuard::REACH_VIEW, 'edit account #' . $userID) !== AccountGuard::ALLOW) {
        $_SESSION['flash_msg']  = AccountGuard::message(AccountGuard::NOT_FOUND, AccountGuard::REACH_VIEW);
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    // 🗑️ Step 2b (#977): an account ERASED on request is never changed,
    //    by anybody — a global administrator included. Saving one used to
    //    work: ticking Active or changing its address made it stop reading
    //    as erased (GdprEraser::emptiedAccountSql()), so the name kept for
    //    tax dropped out of the Gift Aid claim file and nothing any longer
    //    stopped a new "[Deleted User]" statement being written over the
    //    kept one. Asked HERE, before anything else is compared, for two
    //    reasons: the person is told the real reason even when the form
    //    came back unchanged, and a global administrator ticking ONLY
    //    "global administrator" reaches no AccountGuard::check() below at
    //    all (they are allowed that without asking), so steps 7 and 8 alone
    //    would have let that one through. Steps 7 and 8 refuse an erased
    //    account too (row 3a of AccountGuard::decide()); this is the first
    //    of the two locks, not the only one.
    $neverChanged = AccountGuard::checkNotErased($userID, 'edit account #' . $userID);
    if ($neverChanged !== AccountGuard::ALLOW) {
        // #1064 round 5: the verdict's own words (erased, or merged away).
        $_SESSION['flash_msg']  = AccountGuard::message($neverChanged, AccountGuard::REACH_ACCOUNT);
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    // 📖 Step 3: read the account exactly as it stands today, so "what
    //    changed" (step 6) is judged against the REAL stored values, not
    //    against whatever the form happened to submit.
    $stmt = $mysqli->prepare(
        'SELECT fullName, emailAddress, phoneNumber, isActive, isAdmin, isRootAdmin '
        . 'FROM tblUsers WHERE userID = ? LIMIT 1'
    );
    $stored = null;
    if ($stmt !== false) {
        $stmt->bind_param('i', $userID);
        $stmt->execute();
        $stored = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    if ($stored === null) {
        // The AccountGuard check above already confirmed the account
        // exists and belongs here; this can only happen if it was
        // deleted in the instant between that check and this read.
        $_SESSION['flash_msg']  = AccountGuard::message(AccountGuard::NOT_FOUND, AccountGuard::REACH_VIEW);
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    // 📝 Step 4: the posted values.
    $fullName     = trim($_POST['fullName'] ?? '');
    $emailAddress = trim($_POST['emailAddress'] ?? '');
    $phoneNumber  = trim($_POST['phoneNumber'] ?? '');
    $password     = $_POST['password'] ?? '';
    $isActive     = isset($_POST['isActive']) === true ? 1 : 0;

    if ($fullName === '' || $emailAddress === '') {
        $_SESSION['flash_msg']  = 'Full name and email address are required.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    // 🔢 Step 5: the stored values, read with the same two-value flag
    //    test App::flagIsOn() uses (1 or '1' — see #497). A prepared
    //    statement hands a TINYINT column back as a PHP whole number, so
    //    comparing only against the text '1' would silently be wrong.
    $storedIsAdmin  = ($stored['isAdmin'] === 1 || $stored['isAdmin'] === '1') ? 1 : 0;
    $storedIsRoot   = ($stored['isRootAdmin'] === 1 || $stored['isRootAdmin'] === '1') ? 1 : 0;
    $storedIsActive = ($stored['isActive'] === 1 || $stored['isActive'] === '1') ? 1 : 0;

    $actorGlobal = AccountGuard::actorIsGlobal();
    if ($actorGlobal === true) {
        $newIsAdmin = isset($_POST['isAdmin']) === true ? 1 : 0;
        $newIsRoot  = isset($_POST['isRootAdmin']) === true ? 1 : 0;
    } else {
        // 🛡️ #518: a missing checkbox means "not asked" here, so an
        //    ordinary edit (the form never draws this box for a
        //    non-global administrator — see admin/users/index.php) keeps
        //    the account's isAdmin flag exactly as it was, rather than
        //    silently clearing it. A PRESENT value can only arrive from a
        //    hand-made request, since the box is not drawn; that request
        //    is caught in step 7 below.
        $newIsAdmin = isset($_POST['isAdmin']) === true ? 1 : $storedIsAdmin;
        // isRootAdmin is never written by anyone who is not global.
        $newIsRoot  = $storedIsRoot;
    }

    // 🔍 Step 6: work out what actually changed, against the REAL stored
    //    row — not against whatever the form re-submitted unchanged.
    $portalChanged = ($newIsAdmin !== $storedIsAdmin);
    $rootChanged   = ($actorGlobal === true && $newIsRoot !== $storedIsRoot);
    $detailsChanged = (
        $fullName !== trim((string) ($stored['fullName'] ?? ''))
        || $emailAddress !== trim((string) ($stored['emailAddress'] ?? ''))
        || $phoneNumber !== trim((string) ($stored['phoneNumber'] ?? ''))
        || $isActive !== $storedIsActive
        || $password !== ''
    );

    if ($portalChanged === false && $rootChanged === false && $detailsChanged === false) {
        $_SESSION['flash_msg']  = 'Nothing was changed.';
        $_SESSION['flash_type'] = 'info';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    // 🔐 Step 6b (people sweep P1): nobody switches their OWN account off, or
    //    takes their own Admin or Global administrator tick away, on this page.
    //    The only administrator of a fresh installation did exactly that and
    //    locked everybody out. Another administrator can still do it for them,
    //    and the last-administrator rule in step 11 decides whether they may.
    if ($userID === (int) ($_SESSION['user_id'] ?? 0)
        && ($isActive < $storedIsActive || $newIsAdmin < $storedIsAdmin || $newIsRoot < $storedIsRoot)) {
        $_SESSION['flash_msg']  = 'Nothing was changed. You cannot switch off your own account or take away your own '
            . 'administrator rights on this page. Ask another administrator to do it.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    // 🛡️ Step 7: portal-wide administrator rights are checked FIRST and
    //    on their own — giving or removing isAdmin is always a
    //    global-administrator-only action (AccountGuard::REACH_PORTAL),
    //    whatever else was also submitted in the same form post.
    if ($portalChanged === true) {
        $verdict = AccountGuard::check(
            $userID,
            AccountGuard::REACH_PORTAL,
            'change portal-wide administrator rights on account #' . $userID
        );
        if ($verdict !== AccountGuard::ALLOW) {
            $_SESSION['flash_msg']  = AccountGuard::message($verdict, AccountGuard::REACH_PORTAL);
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('admin/users'));
            exit();
        }
    }

    // 🛡️ Step 8: everything else stored on the account — name, email,
    //    phone, password, on/off switch — is a AccountGuard::REACH_ACCOUNT
    //    change: refused for a global administrator's account, a
    //    portal-wide administrator's account, or an account that also
    //    belongs (or used to belong) to another organisation.
    if ($detailsChanged === true) {
        $verdict = AccountGuard::check($userID, AccountGuard::REACH_ACCOUNT, 'change account #' . $userID);
        if ($verdict !== AccountGuard::ALLOW) {
            $_SESSION['flash_msg']  = AccountGuard::message($verdict, AccountGuard::REACH_ACCOUNT);
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('admin/users'));
            exit();
        }
    }

    // 🔍 Step 9: email uniqueness — only worth checking when the email
    //    address genuinely changed. #521 (20 September 2026): this used to
    //    be a flat "another user with that email address already exists",
    //    the same installation-wide oracle the create branch had — see
    //    AccountGuard::emailAvailability()'s own docblock for the bounded
    //    design that replaces it.
    if ($emailAddress !== trim((string) ($stored['emailAddress'] ?? ''))) {
        $emailVerdict = AccountGuard::emailAvailability(
            $emailAddress,
            $userID,
            'change email on account #' . $userID
        );
        if ($emailVerdict !== AccountGuard::EMAIL_FREE) {
            $_SESSION['flash_msg']  = AccountGuard::emailMessage($emailVerdict);
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('admin/users'));
            exit();
        }
    }

    // 🔑 Step 10: password policy is checked BEFORE anything is written —
    //    the old order let every other field save even when the password
    //    was then rejected, which silently changed the account halfway.
    if ($password !== '') {
        $check = Auth::validatePassword($password);
        if ($check['valid'] === false) {
            $_SESSION['flash_msg']  = 'Password does not meet policy: ' . implode(' ', $check['errors']);
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('admin/users'));
            exit();
        }
    }

    // 🔑 Step 10b (#586): CAN this account be given a password at all?
    //    Worked out here, before anything is written, for exactly the
    //    reason step 10 is: the old order changed the account and then
    //    silently did nothing about the password.
    //
    //    WHAT WAS WRONG, and it had been wrong since this page was first
    //    written. Step 11 looked for the account's sign-in row and set a
    //    new password ONLY if it found one. An account created by an
    //    invitation nobody accepted, or one that signs in with Microsoft,
    //    Google or a passkey, has no such row — so nothing at all was
    //    stored, and step 12 still said "updated successfully". An
    //    administrator setting somebody a password during an incident was
    //    told it had worked and that person still could not sign in.
    //    Proved to be the original shape with:
    //        git show a443d6c:web/public_html/admin/users/save.php
    //    (7 March 2026 — the same `if ($localRow !== null)` with nothing
    //    after it). The disaster-recovery runbook had to
    //    carry a warning about it; see docs/disaster-recovery-runbook.md,
    //    section 7.4.
    //
    //    $makeSignIn is the ONE answer this step produces: true means
    //    step 11 must CREATE the sign-in row, false means set the password
    //    on the row that is already there. Anything that stops the
    //    password being stored refuses the WHOLE save, in words, and
    //    writes nothing — a success message over a write that did not
    //    happen is the fault being fixed, so it must not be left anywhere
    //    near here.
    $makeSignIn = false;
    $signInName = '';
    if ($password !== '') {
        // 🛡️ Nothing has been written yet, so a database fault here
        //    refuses with the same wording a failed save uses, rather
        //    than throwing: there is no transaction to roll back and no
        //    try/catch around this step. It is belt and braces — this
        //    connection is strict (#593), so prepare() throws rather than
        //    answering false — but a quiet "false" must never be read as
        //    "there is no sign-in row", which would create a second one.
        $stmt = $mysqli->prepare('SELECT localID FROM tblLocalAccounts WHERE userID = ? LIMIT 1');
        if ($stmt === false) {
            $_SESSION['flash_msg']  = 'The account could not be saved. Nothing was changed.';
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('admin/users'));
            exit();
        }
        $stmt->bind_param('i', $userID);
        $stmt->execute();
        $localRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($localRow === null) {
            // 🔗 Has this person another way in? Auth::countLoginMethods()
            //    counts the sign-in row, their linked Microsoft and Google
            //    accounts and their passkeys. There is no sign-in row
            //    here, so whatever it answers is the number of OTHER ways
            //    this person gets in.
            //
            //    DELIBERATELY NOT DECIDED HERE, and it is the owner's to
            //    decide: whether an administrator may ADD password sign-in
            //    to an account that already has one of those. That is a
            //    second way into the account rather than a correction, and
            //    the recovery runbook treats the three ways in as separate
            //    things to find and close one by one (section 7.3). So
            //    this refuses and says so plainly. It does NOT tell the
            //    administrator to use "Forgot password" instead: that
            //    page joins tblLocalAccounts, so it finds nothing for an
            //    account with no sign-in row either. There is no way round
            //    this today, which is the honest thing to say and is
            //    written up as its own issue rather than guessed at here.
            $otherWays = Auth::countLoginMethods($userID, $mysqli);
            if ($otherWays > 0) {
                // 🗣️ SAY ONLY WHAT IS KNOWN (#1049). The count above is a
                //    count of ROWS: every tblLinkedAccounts row and every
                //    passkey. A link row is a way in only while that
                //    provider's sign-in is SET UP here; with Microsoft or
                //    Google switched off the link opens nothing. This used
                //    to say "it signs in another way, with Microsoft or
                //    Google or with a passkey" whatever the settings were,
                //    which was untrue for an account whose only link is to
                //    a switched-off provider: that account has no way in at
                //    all, and the administrator was told it had one.
                //    The DECISION is unchanged (D-018: still refused); only
                //    the words follow the facts now. "Set up" is asked in
                //    the same terms the rehire page uses
                //    (Auth::isMS365Configured() / isGoogleConfigured()), so
                //    the two pages cannot describe one account two ways.
                //    If the facts cannot be read, the sentence falls back to
                //    the one thing the count proves (a link or a passkey is
                //    recorded) and claims no way in.
                $refusalWhy = null;
                try {
                    $linkRead = $mysqli->prepare('SELECT `provider`, COUNT(*) AS `n` FROM `tblLinkedAccounts` WHERE `userID` = ? GROUP BY `provider`');
                    $linkRead->bind_param('i', $userID);
                    $linkRead->execute();
                    $linkedBy = [];
                    foreach ($linkRead->get_result()->fetch_all(MYSQLI_ASSOC) as $linkRow) {
                        $linkedBy[(string) $linkRow['provider']] = (int) $linkRow['n'];
                    }
                    $linkRead->close();
                    $keyRead = $mysqli->prepare('SELECT COUNT(*) AS `n` FROM `tblWebAuthnCredentials` WHERE `userID` = ?');
                    $keyRead->bind_param('i', $userID);
                    $keyRead->execute();
                    $passkeyCount = (int) ($keyRead->get_result()->fetch_assoc()['n'] ?? 0);
                    $keyRead->close();

                    // Which links open something, and which are left
                    // pointing at a sign-in that is not set up here. A
                    // provider name this page does not know counts as not
                    // set up: it cannot be shown to work.
                    //
                    // ROUND 2 OF THE CHECK, and the trap in it: "no way to
                    // sign in" was said whenever the account's OWN link was
                    // dead — but the Microsoft and Google callbacks also
                    // match an active account by its E-MAIL ADDRESS when no
                    // link is found, and then link it. So a Google-linked
                    // account with Google off and Microsoft ON may well sign
                    // in with Microsoft. "No way to sign in" is said only
                    // when NEITHER sign-in is set up and there is no
                    // passkey; where one is set up, the page says so with
                    // the rehire page's own condition (same e-mail address).
                    //
                    // And every way in needs the account to be SWITCHED ON:
                    // a link (findUserByLink() asks isActive = 1), an e-mail
                    // match (a switched-off match is refused) and a passkey
                    // (login/webauthn.php refuses one) alike. This save is
                    // refused whole, so the STORED value is what stands.
                    $setUp     = ['ms365' => Auth::isMS365Configured(), 'google' => Auth::isGoogleConfigured()];
                    $named     = ['ms365' => 'Microsoft', 'google' => 'Google'];
                    $waysIn    = [];
                    $deadNames = [];
                    foreach ($linkedBy as $provider => $linkCount) {
                        if (($setUp[$provider] ?? false) === true) {
                            $waysIn[] = 'with ' . $named[$provider];
                        } else {
                            $deadNames[] = $named[$provider] ?? 'another sign-in service';
                        }
                    }
                    if ($passkeyCount > 0) {
                        $waysIn[] = 'with a passkey';
                    }
                    $deadWords = $deadNames === []
                        ? ''
                        : 'still linked to ' . (count($deadNames) === 1 ? 'a ' . $deadNames[0] . ' account' : 'accounts with ' . implode(' and ', $deadNames))
                            . ' whose sign-in is not set up here';
                    // The rehire page's sentences for a sign-in that is set
                    // up, word for word, so the two pages agree.
                    $setUpWords = [];
                    if ($setUp['ms365'] === true) {
                        $setUpWords[] = 'Microsoft sign-in is set up on this portal: it works for a Microsoft account with '
                            . 'the same e-mail address in the Microsoft tenant set up here.';
                    }
                    if ($setUp['google'] === true) {
                        $hostedDomain = (string) (App::settings('auth.google.hostedDomain') ?? '');
                        $setUpWords[] = 'Google sign-in is set up on this portal: it works for a Google account with the '
                            . 'same e-mail address' . ($hostedDomain !== '' ? ' in the ' . $hostedDomain . ' domain' : '') . '.';
                    }
                    if ($storedIsActive !== 1) {
                        $refusalWhy = 'This account has no password of its own and is switched off, so it cannot sign in '
                            . 'at the moment; a link to Microsoft or Google or a passkey is recorded for it. This page '
                            . 'does not add a password to such an account.';
                    } elseif ($waysIn !== []) {
                        $refusalWhy = 'This account has no password of its own — it signs in another way, '
                            . implode(' or ', $waysIn) . '.'
                            . ($deadWords !== '' ? ' It is also ' . $deadWords . '.' : '')
                            . ' This page does not add a password to such an account, because that would be a second '
                            . 'way in rather than a correction.';
                    } elseif ($setUpWords !== []) {
                        $refusalWhy = 'This account has no password of its own, and it is ' . $deadWords . '. '
                            . implode(' ', $setUpWords)
                            . ' This page does not add a password to an account that is linked to Microsoft or Google.';
                    } else {
                        $refusalWhy = 'This account has no password of its own, and it is ' . $deadWords
                            . ', so it has no way to sign in at the moment. This page does not add a password to an '
                            . 'account that is linked to Microsoft or Google.';
                    }
                } catch (\Throwable $whyUnread) {
                    $refusalWhy = null;
                }
                if ($refusalWhy === null) {
                    $refusalWhy = 'This account has no password of its own, and a link to Microsoft or Google or a '
                        . 'passkey is recorded for it. This page does not add a password to such an account.';
                }
                $_SESSION['flash_msg']  = 'No password was set, and nothing else was saved either. ' . $refusalWhy
                    . ' Clear the New Password box and press Save again to store your other changes.';
                $_SESSION['flash_type'] = 'warning';
                header('Location: ' . Site::url('admin/users'));
                exit();
            }

            // 🏷️ The sign-in name for the row that is about to be made. A
            //    row cannot exist without one: tblLocalAccounts.username
            //    is NOT NULL, holds 50 characters, and is unique across
            //    the whole installation. The account's e-mail address is
            //    used, which is what the installer and the users API both
            //    do when they create a row with nobody to ask. It matters
            //    less than it looks: Auth::loginLocal() accepts EITHER the
            //    sign-in name or the account's e-mail address, so the
            //    person signs in with the address they already know
            //    whatever this value is. The address as this save will
            //    store it is used, not the one on file, so the two agree.
            $signInName = $emailAddress;
            // 📏 mb_strlen, not strlen: VARCHAR(50) counts CHARACTERS, so
            //    counting bytes would refuse an address that fits. The
            //    installer has the same limit and the same wording for it.
            if (mb_strlen($signInName, 'UTF-8') > 50) {
                $_SESSION['flash_msg']  = 'No password was set, and nothing else was saved either. This account has '
                    . 'never had a password, so a sign-in has to be created for it, and its sign-in name would be '
                    . 'this e-mail address — which is longer than 50 characters, the most a sign-in name can hold. '
                    . 'Give the account a shorter e-mail address first, then set the password.';
                $_SESSION['flash_type'] = 'danger';
                header('Location: ' . Site::url('admin/users'));
                exit();
            }
            // 🔍 Is that sign-in name free? The unique key is what really
            //    guarantees it — two administrators saving at once would
            //    still be caught there, and the failure below rolls the
            //    whole save back — but asking first is what lets this say
            //    WHY rather than "the account could not be saved". The
            //    column's collation ignores capitals, and so does this
            //    comparison, which is what the unique key does too.
            //    Nothing is said about whose name it is: that is not this
            //    administrator's to know (#521).
            $stmt = $mysqli->prepare('SELECT localID FROM tblLocalAccounts WHERE username = ? LIMIT 1');
            if ($stmt === false) {
                $_SESSION['flash_msg']  = 'The account could not be saved. Nothing was changed.';
                $_SESSION['flash_type'] = 'danger';
                header('Location: ' . Site::url('admin/users'));
                exit();
            }
            $stmt->bind_param('s', $signInName);
            $stmt->execute();
            $nameTaken = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($nameTaken !== null) {
                $_SESSION['flash_msg']  = 'No password was set, and nothing else was saved either. This account has '
                    . 'never had a password, so a sign-in has to be created for it under its e-mail address, and '
                    . 'that sign-in name cannot be used. Ask a global administrator to look into it.';
                $_SESSION['flash_type'] = 'danger';
                header('Location: ' . Site::url('admin/users'));
                exit();
            }
            $makeSignIn = true;
        }
    }

    // 💾 Step 11: save everything in one transaction. Nothing above this
    //    point has written anything.
    App::beginTransaction();
    try {
        // 🔐 People sweep P1: would this leave nobody able to administer the
        //    portal? FIRST in the transaction, before the merge lock below,
        //    because it locks the administrators' rows in number order.
        if ($isActive < $storedIsActive || $newIsAdmin < $storedIsAdmin || $newIsRoot < $storedIsRoot) {
            $whyNotLeft = AccountGuard::whyWouldLeaveNoAdministrator($mysqli, (int) $userID, [
                'isActive' => $isActive, 'isAdmin' => $newIsAdmin, 'isRootAdmin' => $newIsRoot,
            ]);
            if ($whyNotLeft !== null) {
                App::rollback();
                $_SESSION['flash_msg']  = $whyNotLeft;
                $_SESSION['flash_type'] = 'danger';
                header('Location: ' . Site::url('admin/users'));
                exit();
            }
        }
        // 🔒 #1064 round 7: asked AGAIN, under the account row's lock, inside
        //    this transaction (#647's rule). The AccountGuard checks above ran
        //    before it: a save begun while a merge was completing waited on the
        //    merge's lock here and then wrote a real address, Active and a
        //    password over the account the merge had just closed (measured by
        //    the independent check). Now it is refused and nothing is written.
        if (\Portal\Core\AccountMerge::mergedAwayUnderLock($mysqli, (int) $userID) === true) {
            App::rollback();
            AccountGuard::logRefusal('edit account #' . (int) $userID, AccountGuard::MERGED, 'merged', (int) $userID);
            $_SESSION['flash_msg']  = AccountGuard::message(AccountGuard::MERGED, AccountGuard::REACH_ACCOUNT);
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('admin/users'));
            exit();
        }
        // 🔑 #1064 (D-190): changing SOMEBODY ELSE's e-mail address chooses where
        //    their reset link goes, so it is recorded as their way in being
        //    changed by somebody else. It is written FIRST in the SET list on
        //    purpose: MySQL applies a SET left to right, so `emailAddress` here
        //    is still the OLD address. Nothing is recorded when the address does
        //    not change, or when an administrator edits their own account.
        //    D-200, round 6: the address being REPLACED is added to the
        //    account's list of earlier addresses, by the ONE fragment
        //    (AccountMerge::rememberReplacedAddressSql()), whoever changes it, so
        //    a merge's start notice reaches every address the account has held.
        //    The old single "address before the first change by somebody else"
        //    missed the person's own later change. Emptied by an erasure.
        $markWayIn = ((int) ($_SESSION['user_id'] ?? 0)) !== (int) $userID ? 1 : 0;
        $wayInSql  = \Portal\Core\AccountMerge::rememberReplacedAddressSql()
            . '`signInChangedByOtherAtUtc` = IF(? = 1 AND NOT (`emailAddress` <=> ?), UTC_TIMESTAMP(), `signInChangedByOtherAtUtc`), ';
        if ($actorGlobal === true) {
            $stmt = $mysqli->prepare(
                'UPDATE tblUsers SET ' . $wayInSql . 'fullName = ?, emailAddress = ?, phoneNumber = ?, '
                . 'isActive = ?, isAdmin = ?, isRootAdmin = ? WHERE userID = ?'
            );
            if ($stmt === false) {
                throw new \RuntimeException('Failed to prepare user update: ' . $mysqli->error);
            }
            $stmt->bind_param('sissssiiii', $emailAddress, $markWayIn, $emailAddress, $fullName, $emailAddress, $phoneNumber, $isActive, $newIsAdmin, $newIsRoot, $userID);
        } else {
            $stmt = $mysqli->prepare(
                'UPDATE tblUsers SET ' . $wayInSql . 'fullName = ?, emailAddress = ?, phoneNumber = ?, isActive = ? WHERE userID = ?'
            );
            if ($stmt === false) {
                throw new \RuntimeException('Failed to prepare user update: ' . $mysqli->error);
            }
            $stmt->bind_param('sissssii', $emailAddress, $markWayIn, $emailAddress, $fullName, $emailAddress, $phoneNumber, $isActive, $userID);
        }
        $stmt->execute();
        $stmt->close();

        // 🚪 D-286: an account switched OFF keeps no sign-in at all. Moving the account's sign-in number,
        //    inside this transaction, ends every open session AND every "stay signed in" browser at once,
        //    so switching it on again later cannot bring any of them back. (Before this, an account
        //    switched off and on again kept its old open sessions.) Answers false only on a database
        //    still waiting for migration 270, which records its own fault; the save carries on.
        if ($isActive === 0 && $storedIsActive === 1) {
            Auth::endOtherSessionsOf($mysqli, (int) $userID);
        }

        // 🚪 #934 (D-211, D-213): an account switched back ON is a person who has RETURNED.
        //    On a ONE-organisation portal the membership row decides nothing about access, so
        //    a person offboarded and later brought back with this tick still has a membership
        //    that is off and DATED, and a later pause (untick) would let the privacy clear-out
        //    read them as having left and delete their consent records. So the membership is
        //    switched on and its date emptied, through Memberships (the ONE place). With
        //    SEVERAL organisations nothing is touched on purpose: there the membership IS what
        //    lets somebody in, switching the account on does not give back an organisation
        //    they left, so that organisation's date stands (and still says they left).
        //    The mode is read inside the statement, and only the organisation open here is
        //    considered. Inside this transaction: a failure rolls the whole save back.
        $adminTickCleared = false;
        if ($isActive === 1 && $storedIsActive === 0) {
            // 🔐 First: this organisation's administrator ticks on the membership do not
            //    come back with the person. The whole-portal ticks are removed below (D-305).
            $back = $mysqli->prepare(Memberships::CLEAR_ADMIN_ONE_IF_SINGLE_SQL);
            if ($back === false) {
                throw new \RuntimeException('Failed to prepare the membership return: ' . $mysqli->error);
            }
            $openSiteId = Site::id();
            $back->bind_param('ii', $userID, $openSiteId);
            $back->execute();
            $adminTickCleared = $back->affected_rows > 0;
            $back->close();
            $back = $mysqli->prepare(Memberships::SWITCH_ON_ONE_IF_SINGLE_SQL);
            if ($back === false) {
                throw new \RuntimeException('Failed to prepare the membership return: ' . $mysqli->error);
            }
            $openSiteId = Site::id();
            $back->bind_param('ii', $userID, $openSiteId);
            $back->execute();
            $back->close();
        }

        // 🔙 Switching an account back on is a RETURN, and ReturnedMember::comeBack()
        //    says what that means, for this tick, Rehire and the users API alike:
        //      - D-305: administrator rights over the whole portal are removed.
        //        Run AFTER the update above, so whatever this same save posted in
        //        the Admin or Root Admin boxes is overruled;
        //      - #1152: any open offboarding is marked undone and a waiting erasure
        //        request is cancelled. It THROWS while an erasure run is under way,
        //        so the whole save is rolled back and nothing is switched on.
        //    Unlike the membership step above this is not limited to a
        //    one-organisation portal.
        $portalCleared    = false;
        $erasureCancelled = 0;
        if ($isActive === 1 && $storedIsActive === 0) {
            $returned = \Portal\Core\ReturnedMember::comeBack($mysqli, (int) $userID, (int) ($_SESSION['user_id'] ?? 0));
            $portalCleared    = $returned['portalCleared'];
            $erasureCancelled = $returned['cancelled'];
        }

        // 🔑 #586: the password is stored whichever of the two cases step
        //    10b found. There is no third case and no silent one: a
        //    password that cannot be stored never reaches here, because
        //    step 10b has already refused the whole save.
        // 📣 Whether a sign-in was really CREATED, as opposed to asked for.
        //    Defined before the branch so it is never undefined: the message
        //    below reads it whatever happened, and an undefined variable under
        //    `strict_types` is a warning on a page that has already begun
        //    printing — the shape that answers HTTP 200 with half a page.
        $signInWasCreated = false;
        // 🚪 D-108: null = no password was set, so nobody was signed out.
        $othersSignedOut  = null;
        // Is the administrator editing their OWN account? Then this browser
        // stays signed in (see the message below), and the words must say so.
        $setOwn = (int) $userID === (int) ($_SESSION['user_id'] ?? 0);

        if ($password !== '') {
            // 🔑 ONE PLACE STORES A PASSWORD (#728). This branch used to
            //    choose between an INSERT and an UPDATE itself, from
            //    `$makeSignIn`, and then read the write back with
            //    `LENGTH(passwordHash)`.
            //
            //    **Three things improve, and the third is a real fault going
            //    away.** The read-back now compares the HASH rather than its
            //    length, so "a hash is present" cannot stand in for "the hash
            //    we just made is present". The refusals for a too-long or
            //    already-used sign-in name are honest sentences instead of a
            //    duplicate-key exception. And the choice between creating and
            //    updating is made INSIDE the transaction, from what is there
            //    at the moment of writing.
            //
            //    **BE EXACT ABOUT WHAT WAS WRONG BEFORE — a draft of this said
            //    "rather than from a hidden form field", and that is FALSE.**
            //    `$makeSignIn` is not posted and there is no hidden input
            //    behind it: step 10b sets it from a `SELECT localID FROM
            //    tblLocalAccounts WHERE userID = ?` that found nothing (it is
            //    assigned at exactly two places, `= false` and `= true`, and
            //    read nowhere else). The real old exposure was the gap between
            //    that read and the write: a row created in between turned the
            //    INSERT into a SECOND row for one account — two sign-in names,
            //    two passwords, either of them working, because `userID`
            //    carries no unique key. Narrow, and now closed by the lock
            //    `Auth::setPassword()` takes inside this transaction.
            //
            //    `isVerified` is left at the column's default (0), as the Add
            //    User branch does. It gates nothing at sign-in —
            //    `Auth::loginLocal()` never reads it — and an administrator
            //    typing a password is not the person proving their e-mail
            //    address, so claiming otherwise would be untrue.
            $stored = Auth::setPassword(
                $mysqli,
                $userID,
                $password,
                $makeSignIn === true ? $signInName : null
            );
            if ($stored['ok'] === false) {
                throw new \RuntimeException($stored['why']);
            }
            // 📣 What the person is TOLD comes from what happened, not from
            //    what was asked for. `$makeSignIn` is a request; `created` is
            //    the outcome. Saying "a sign-in was created" over an update
            //    would tell an administrator this account could not be signed
            //    in to before, which may be false.
            $signInWasCreated = $stored['created'];

            // 🚪 D-108 (the owner, 10 November 2026; extends D-104): an
            //    administrator setting somebody's password signs that person
            //    out of EVERY browser, so anybody using the old password is put
            //    out at once. Inside this transaction, with the password, so
            //    the two stand or fall together. The administrator's own
            //    session is a different person and is not touched; if they are
            //    setting their OWN password here, their browser keeps going and
            //    their other browsers are signed out, exactly as D-104 does.
            //    It answers false only on a database still waiting for
            //    migration 270, and then the message below says so.
            $othersSignedOut = Auth::endOtherSessionsOf($mysqli, (int) $userID);

            // 🧾 #586's read-back now lives in `Auth::setPassword()`, where
            //    every caller gets it. It asks a STRICTLY STRONGER question
            //    than the code that was here: this page read
            //    `LENGTH(passwordHash)` and accepted any non-zero answer, so
            //    an old hash left in place by a write that never landed would
            //    have passed. The method compares the hash it just made.
        }

        App::commit();

        // 🖥️ D-108, after the commit: only if the administrator set their OWN
        //    password here does this browser take the account's new number
        //    and stay signed in. Setting somebody else's leaves the
        //    administrator's number exactly as it was (#598 check round 2).
        Auth::passwordChangeCommitted();
    } catch (\Throwable $ex) {
        App::rollback();
        Logger::exception($ex);
        $_SESSION['flash_msg']  = 'The account could not be saved. Nothing was changed.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/users'));
        exit();
    }

    // 📝 Step 12: success. #586: when a sign-in was CREATED the message
    //    says so, because "updated successfully" on its own would not
    //    tell an administrator that this account can now be signed in to
    //    with a password where before it could not. The sign-in name is
    //    named because the person can type either that or their e-mail
    //    address. Neither the message nor the record ever carries the
    //    password or any part of its hash.
    // 📣 What the record and the message say, written out WHOLE for each case
    //    (#598 check round 3). Setting your OWN password here is a different
    //    sentence from setting somebody else's: this browser stays signed in,
    //    and "the person" would be you. Each sentence is spelt out rather than
    //    assembled from pieces, because a piece written for one case read
    //    untrue in the other.
    $recordNote = '';
    // #1152: bringing an offboarded person back called off a waiting erasure request; say so, as Rehire does.
    if ($erasureCancelled > 0) {
        $recordNote .= ' (a waiting request to erase their personal details was cancelled because they were brought back)';
    }
    $flashNote  = '';
    if ($erasureCancelled > 0) {
        $flashNote .= ' A waiting request to erase their personal details has been cancelled.';
    }
    if ($setOwn === true) {
        if ($signInWasCreated === true) {
            $recordNote .= ' (a password sign-in was created for the administrator\'s own account)';
            $flashNote  .= ' A password sign-in was created for your account, under the sign-in name "' . $signInName . '"; '
                . 'you can sign in with that or with your e-mail address.';
        }
        if ($othersSignedOut === true) {
            $recordNote .= ' (the administrator set their own password; their other browsers were signed out)';
            $flashNote  .= ' Your new password is set. You are still signed in here, and you have been signed out of every other browser.';
        } elseif ($othersSignedOut === false) {
            $recordNote .= ' (the administrator set their own password, but their other browsers could NOT be signed out: database upgrade waiting)';
            $flashNote  .= ' Your new password is set, but your other browsers could NOT be signed out: a database upgrade is waiting (Admin, Upgrade).';
        }
    } else {
        if ($signInWasCreated === true) {
            $recordNote .= ' (a password sign-in was created for this account)';
            $flashNote  .= ' A password sign-in was created for this account, under the sign-in name "' . $signInName . '"; '
                . 'the person can sign in with that or with their e-mail address.';
        }
        if ($othersSignedOut === true) {
            $recordNote .= ' (the password was set, and the person was signed out of every browser)';
            $flashNote  .= ' The new password is set, and the person has been signed out of every browser where they were signed in.';
        } elseif ($othersSignedOut === false) {
            $recordNote .= ' (the password was set, but the person could NOT be signed out: database upgrade waiting)';
            $flashNote  .= ' The new password is set, but the person could NOT be signed out of the browsers where they are signed in: '
                . 'a database upgrade is waiting (Admin, Upgrade).';
        }
    }

    if (($portalCleared ?? false) === true) {
        $recordNote .= ' (' . lcfirst(rtrim(\Portal\Core\ReturnedMember::PORTAL_WORDS, '.')) . ')';
        $flashNote  .= ' ' . \Portal\Core\ReturnedMember::PORTAL_WORDS;
    }
    if (($adminTickCleared ?? false) === true) {
        $recordNote .= ' (they were an administrator of this organisation before; that has not been given back)';
        $flashNote  .= ' They were an administrator of this organisation before; that has not been given back.';
    }

    Logger::activity(
        'UserUpdated',
        // #933: the account's NUMBER only, never its name (see UserCreated).
        'Updated user #' . $userID . $recordNote,
        $_SESSION['user_id'] ?? null
    );

    $_SESSION['flash_msg']  = 'User "' . $fullName . '" updated successfully.' . $flashNote;
    $_SESSION['flash_type'] = 'success';
    header('Location: ' . Site::url('admin/users'));
    exit();
}

// 🚫 Unknown action
$_SESSION['flash_msg']  = 'Unknown action.';
$_SESSION['flash_type'] = 'warning';
header('Location: ' . Site::url('admin/users'));
exit();
