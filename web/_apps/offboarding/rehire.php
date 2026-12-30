<?php
// Path: public_html/offboarding/rehire.php
/**
 * Offboarding — reactivate a user within the undo window. Restores
 * isActive flags but NOT credentials: offboarding removed the password,
 * passkeys and Microsoft or Google links, and nothing here puts them
 * back. The message afterwards says what the account has now (#982).
 * Administrator powers are not put back either, for an organisation or for
 * the whole portal (D-305).
 *
 * #518 FIX (17 September 2026): App::isAdmin() alone let an administrator
 * of ANY organisation undo ANY offboarding record and reactivate ANY
 * account. This is the one place an ENDED membership still counts as
 * "belongs here" — see Portal\Core\AccountGuard's own docblock for why —
 * and the guard runs BEFORE the "already undone" / "undo window has
 * passed" checks, so a record belonging to another organisation cannot
 * be distinguished from a missing record number by which message comes
 * back.
 *
 * @package   Portal\Offboarding
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/240
 */

declare(strict_types=1);

use Portal\Core\AccountGuard;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\Memberships;
use Portal\Core\ReturnedMember;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$db      = App::db();
$adminId = (int) ($_SESSION['user_id'] ?? 0);
$id      = (int) ($_POST['offboardingID'] ?? 0);

$undoWindowDays = ReturnedMember::undoWindowDays();

// 🛡️ #518: a record number of 0 or less redirects silently, with NO log
//    at all — there is nothing to log; the page has been sent no number.
if ($id <= 0) {
    header('Location: ' . Site::url('offboarding'));
    exit();
}

// 🛡️ Codex catch-up A2 (20 September 2026): asked here, before the lookup
//    below, so that EVERY request that reaches the lookup pays for this
//    one read, whatever it finds — a missing record number and a record
//    belonging to another organisation must cost the same amount of
//    database work, not just look the same on screen (#503). The result
//    is cached for the request, so AccountGuard's own later call (inside
//    check(), below) is answered from that cache, not a second query.
AccountGuard::isSingleOrganisation();

// Locate the offboarding row.
$o = null;
$stmt = $db->prepare(
    'SELECT offboardingID, userID, offboardedAt, rehiredAt, stepsLog FROM tblOffboarding WHERE offboardingID = ? LIMIT 1'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $o = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}
// 🛡️ Codex catch-up A2 (20 September 2026), fixing #518's own leftover: a
//    missing record number and a record belonging to another organisation
//    used to be TWO separate code paths that happened to produce the same
//    redirect — but a missing number skipped the account read entirely,
//    so it did strictly less database work than a foreign record, and
//    that difference is exactly what #503 says a refusal must not have.
//    Both cases now go through the SAME AccountGuard::check() call:
//    - a missing record ($o === null) passes account number 0, which
//      evaluate() refuses as NOT_FOUND with reason "missing" before any
//      query — byte for byte the record logRefusal() used to write here
//      by hand;
//    - a record belonging elsewhere passes the real account number, and
//      the guard runs BEFORE the "already undone" / "undo window has
//      passed" checks below, on purpose — otherwise a foreign record
//      would say one of those two specific things, which is exactly the
//      "does this record exist" signal a refusal must not give. An ENDED
//      membership in the open organisation still counts as "belongs
//      here" for AccountGuard::REACH_REHIRE — see that class's own
//      docblock for why.
//    WHAT THIS CANNOT PROMISE: for a record that exists but belongs
//    elsewhere, the guard still reads that account's facts (one indexed
//    query); for a number that matches nothing there is no account to
//    read, so that one read is skipped. A fake read to make the timing
//    match exactly was rejected — it would add a query nobody needs, and
//    #503 already accepts the same residue ("a number that matches a row
//    still costs reading that row").
$targetUserId = $o === null ? 0 : (int) $o['userID'];
$verdict = AccountGuard::check($targetUserId, AccountGuard::REACH_REHIRE, 'undo offboarding record #' . $id);
if ($verdict === AccountGuard::NOT_FOUND || $o === null) {
    header('Location: ' . Site::url('offboarding'));
    exit();
}
if ($verdict !== AccountGuard::ALLOW) {
    $_SESSION['flash_msg']  = AccountGuard::message($verdict, AccountGuard::REACH_REHIRE);
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('offboarding'));
    exit();
}

if ($o['rehiredAt'] !== null) {
    header('Location: ' . Site::url('offboarding'));
    exit();
}
// ⏳ #1054: the SAME rule the list, the person's page and the nightly sweep ask.
if (ReturnedMember::undoWindowOpen((string) $o['offboardedAt'], $undoWindowDays) === false) {
    $_SESSION['flash_msg']  = 'Undo window has passed.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('offboarding'));
    exit();
}

$userId = (int) $o['userID'];

$mergedAway = false;
try {
    $db->begin_transaction();
    // 🔒 #1064 round 8: AccountGuard above refuses a merged-away account, but
    //    a rehire that passed it just before a merge committed would wait on
    //    the merge's lock and then switch the closed account back on. Asked
    //    again here, under the account row's lock, before anything changes.
    if (\Portal\Core\AccountMerge::mergedAwayUnderLock($db, $userId) === true) {
        $mergedAway = true;
        throw new \RuntimeException('merged away');
    }
    // Reactivate user + site membership. NOT credentials: the password,
    // passkeys and Microsoft or Google links offboarding removed stay
    // removed, and the message after the commit says what the account has.
    // Nor roles, user-group or department memberships (#516, #517):
    // offboarding DELETED those rows (do.php steps 6, 6a, 6b), so there is
    // nothing here to switch back on; an administrator adds them again at
    // Admin → Users (roles), Admin → Groups and Admin → Departments.
    $stmt = $db->prepare('UPDATE tblUsers SET isActive = 1 WHERE userID = ?');
    if ($stmt !== false) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    }
    // 🛡️ #518: a global administrator still reactivates EVERY membership
    //    row the account has, in every organisation — older behaviour,
    //    unchanged (see AccountGuard's docblock, "WHAT THIS CLASS CANNOT
    //    DO"). Anyone else can only reach here for an account that
    //    belongs (or belonged) to THEIR organisation, so the update is
    //    scoped to it — bringing someone back should not silently revive
    //    a membership in an organisation this administrator has never
    //    been given any say over.
    // 🔐 Old administrator ticks on a membership do not come back either, for the
    //    same reason as the roles above: an administrator gives them again.
    // What the message and the activity record say when a tick really was there.
    $adminNotGivenBack = '';
    if (AccountGuard::actorIsGlobal() === true) {
        $stmt = $db->prepare(Memberships::CLEAR_ADMIN_ALL_SQL);
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        if ($stmt->affected_rows > 0) {
            $adminNotGivenBack = 'They were an administrator of at least one organisation before; that has not been given back.';
        }
        $stmt->close();
        $stmt = $db->prepare(Memberships::SWITCH_ON_ALL_SQL);
        if ($stmt !== false) {
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $stmt->close();
        }
    } else {
        $openSiteId = Site::id();
        $stmt = $db->prepare(Memberships::CLEAR_ADMIN_ONE_SQL);
        $stmt->bind_param('ii', $userId, $openSiteId);
        $stmt->execute();
        if ($stmt->affected_rows > 0) {
            $adminNotGivenBack = 'They were an administrator of this organisation before; that has not been given back.';
        }
        $stmt->close();
        $stmt = $db->prepare(Memberships::SWITCH_ON_ONE_SQL);
        if ($stmt !== false) {
            $stmt->bind_param('ii', $userId, $openSiteId);
            $stmt->execute();
            $stmt->close();
        }
    }
    // 🛑 Mark the offboarding undone AND cancel any waiting erasure request
    //    (#569), through Portal\Core\ReturnedMember, the ONE place that does
    //    both (#1152: the Active tick on Admin, Users calls the same, so the
    //    two routes back cannot disagree). The reasoning that used to sit here
    //    - only a WAITING request is cancelled, a `processing` one is left
    //    alone, a request the person filed themselves is cancelled too because
    //    bringing somebody back is a decision that their data stays - now
    //    lives in that class. It is inside the same transaction as the rest of
    //    the undo, so a rehire that fails leaves the request exactly as it was.
    //    D-305: it also removes administrator rights over the whole portal.
    $returned          = ReturnedMember::comeBack($db, $userId, $adminId, $id);
    $cancelledRequests = $returned['cancelled'];
    $portalNotGivenBack = $returned['portalCleared'] === true ? ReturnedMember::PORTAL_WORDS : '';

    $db->commit();
    // #933: the account's NUMBER only, never its name.
    Logger::activity(
        'UserRehired',
        'Rehired user #' . $userId . ($adminNotGivenBack !== '' ? ' (' . lcfirst(rtrim($adminNotGivenBack, '.')) . ')' : '')
            . ($portalNotGivenBack !== '' ? ' (' . lcfirst(rtrim($portalNotGivenBack, '.')) . ')' : ''),
        $adminId
    );
    // 🔑 WHAT THE ACCOUNT HAS NOW, as FACTS that promise nothing (#982
    //    rounds 5-8). Rounds 5-7 each promised a route that might not work:
    //    "reset your password" to an account with none, "with Microsoft or
    //    Google" where neither was set up, then "They can sign in with Google"
    //    where Google was set up - but set up is not the same as working: the
    //    callbacks match a switched-on account by its e-mail address, Microsoft
    //    only within the tenant set up here, Google only within its hosted
    //    domain when one is set. So each part is read after the commit, in its
    //    own try, and said as what IS there, with its conditions:
    //      - the password row: usable (said as a fact only - the removal
    //        step may have failed, or somebody may have set one since),
    //        emptied (a new one via "Forgot your password?", which needs
    //        this portal to be able to send e-mail), or none;
    //      - passkeys still registered;
    //      - Microsoft / Google sign-in, only where set up, with its condition.
    //    With nothing at all, it says the account has no way in yet, and
    //    then ONE of two things:
    //      - still LINKED to Microsoft or Google: it cannot be given a
    //        password on the Users page. That is certain: admin/users/save.php
    //        step 10b refuses whenever Auth::countLoginMethods() finds another
    //        way in, and it counts a link whether or not that sign-in is set
    //        up (D-018 forbids a SECOND way in);
    //      - otherwise: "You can try giving it a password on the Users page,
    //        which will say if it cannot." (round 11: the sentence before it
    //        already says there is no way in, so it is not said twice.) A
    //        promise is deliberately NOT
    //        made. Round 8 said an administrator cannot (false: D-018 does
    //        not forbid a FIRST way in); round 9 said "You can" (false when
    //        the save refuses a sign-in name over 50 characters - an e-mail
    //        address may hold 255 - or one already in use). The page does not
    //        repeat the save's rules; it says to try, and the save says why
    //        when it refuses (#982 round 10).
    //    Pinned by tools/erasure-pages-selftest.php: M13g (emptied password),
    //    M13h and M13k (no way in, as a global and as an organisation
    //    administrator, and the save really stores a password), M13o (an
    //    e-mail address over 50 characters: no promise, and the save really
    //    refuses), M13i and M13m (Google with and without a hosted domain,
    //    two passkeys), M13j (a password, one passkey, Microsoft), M13l
    //    (still linked: the save really refuses) and M13n (the read fails).
    $facts         = null;
    $passwordState = Auth::passwordState($db, $userId);
    try {
        $kind = $db->prepare('SELECT COUNT(*) AS `passkeys` FROM `tblWebAuthnCredentials` WHERE `userID` = ?');
        if ($passwordState !== null && $kind !== false) {
            $kind->bind_param('i', $userId);
            $kind->execute();
            $passkeys = (int) ($kind->get_result()->fetch_assoc()['passkeys'] ?? 0);
            $kind->close();
            $linkedRead = $db->prepare('SELECT COUNT(*) AS `linked` FROM `tblLinkedAccounts` WHERE `userID` = ?');
            $linkedRead->bind_param('i', $userId);
            $linkedRead->execute();
            $linked = (int) ($linkedRead->get_result()->fetch_assoc()['linked'] ?? 0);
            $linkedRead->close();
            $facts = [];
            if ($passwordState === Auth::PASSWORD_USABLE) {
                $facts[] = 'They have a password on this portal.';
            } elseif ($passwordState === Auth::PASSWORD_EMPTIED) {
                // #1054: an empty password row is not proof offboarding emptied
                //    it (users/api/create.php writes one for an account that
                //    never had a password). Only this offboarding's own log is:
                //    the step ran, and changed a row.
                $removedByThis = false;
                foreach ((array) json_decode((string) ($o['stepsLog'] ?? '[]'), true) as $step) {
                    if (($step['step'] ?? '') === 'clear_password_hash' && ($step['ok'] ?? false) === true
                        && (int) ($step['affected'] ?? 0) > 0) {
                        $removedByThis = true;
                    }
                }
                $facts[] = ($removedByThis === true ? 'Offboarding removed their password; they' : 'They have no password; they')
                    . ' can set a new one with "Forgot your password?" on the sign-in page, if this portal can send e-mail.';
            }
            if ($passkeys > 0) {
                $facts[] = $passkeys === 1
                    ? '1 passkey is still registered to the account.'
                    : $passkeys . ' passkeys are still registered to the account.';
            }
            if (Auth::isMS365Configured() === true) {
                $facts[] = 'Microsoft sign-in is set up on this portal: it works for a Microsoft account with the same '
                    . 'e-mail address in the Microsoft tenant set up here.';
            }
            if (Auth::isGoogleConfigured() === true) {
                $hostedDomain = (string) (App::settings('auth.google.hostedDomain') ?? '');
                $facts[] = 'Google sign-in is set up on this portal: it works for a Google account with the same e-mail '
                    . 'address' . ($hostedDomain !== '' ? ' in the ' . $hostedDomain . ' domain' : '') . '.';
            }
        }
    } catch (\Throwable $kindUnread) {
        $facts = null;
    }
    if ($facts === null) {
        $howTheySignIn = ' How they can sign in could not be read: check their account on the Users page.';
    } elseif ($facts === []) {
        $howTheySignIn = ' This account has no way to sign in yet: no password, no passkey, and neither Microsoft nor '
            . 'Google sign-in is set up here; a global administrator sets those up on Admin, Settings.';
        if ($linked > 0) {
            $howTheySignIn .= ' It is still linked to a Microsoft or Google account, so it cannot be given a password '
                . 'on the Users page.';
        } else {
            $howTheySignIn .= ' You can try giving it a password on the Users page, which will say if it cannot.';
        }
    } else {
        $howTheySignIn = ' ' . implode(' ', $facts);
    }
    $_SESSION['flash_msg']  = 'User rehired: their account is switched on again.' . $howTheySignIn
        . ($adminNotGivenBack !== '' ? ' ' . $adminNotGivenBack : '')
        . ($portalNotGivenBack !== '' ? ' ' . $portalNotGivenBack : '')
        . ($cancelledRequests > 0
            ? ' A waiting request to erase their personal details has been cancelled.'
            : '');
    $_SESSION['flash_type'] = 'success';
} catch (\Throwable $e) {
    $db->rollback();
    if ($mergedAway === true) {
        $_SESSION['flash_msg']  = AccountGuard::message(AccountGuard::MERGED, AccountGuard::REACH_REHIRE);
        $_SESSION['flash_type'] = 'danger';
    } else {
        // #982 round 2: the exception's own words went to the page. They are
        // recorded for whoever investigates, and the page says what happened.
        Logger::errorPlatform('Offboarding', 'Error', 'REHIRE_FAIL', 'A rehire could not be completed', $e->getMessage());
        $_SESSION['flash_msg']  = 'The rehire could not be completed, and nothing was changed. The reason has been recorded on Admin, Errors.';
        $_SESSION['flash_type'] = 'danger';
    }
}

header('Location: ' . Site::url('offboarding'));
exit();
