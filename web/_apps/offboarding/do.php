<?php
// Path: public_html/offboarding/do.php
/**
 * -----------------------------------------------------------------------------
 * Offboarding — Revocation Handler 🚪
 * -----------------------------------------------------------------------------
 * POST handler that performs revocation across multiple tables in a
 * transaction. Records per-step outcomes in tblOffboarding.stepsLog.
 *
 * Also revokes tblLinkedAccounts (SSO links) and tblTrustedDevices
 * (2FA-bypass cookies) (#B7a) so an offboarded user's stale SSO link or
 * trusted-device cookie can't be used to sign back in, and so a later SSO
 * sign-in attempt fails cleanly instead of crashing — see the matching
 * inactive-account guard in Auth::callbackMS365()/callbackGoogle() (#B7b).
 *
 * #518 FIX (17 September 2026): App::isAdmin() plus the own-account check
 * below let an administrator of ANY organisation offboard ANY account —
 * deactivate it, wipe its passkeys, clear its password — with no check
 * that the account belonged to their own organisation at all. Now goes
 * through Portal\Core\AccountGuard first.
 *
 * @package   Portal\Offboarding
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.3.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/240
 */

declare(strict_types=1);

use Portal\Core\AccountGuard;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\GdprEraser;
use Portal\Core\Memberships;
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

$db        = App::db();
$adminId   = (int) ($_SESSION['user_id'] ?? 0);
$userId    = (int) ($_POST['userID'] ?? 0);
$reason    = trim((string) ($_POST['reason'] ?? ''));
$disp      = (string) ($_POST['dataDisposition'] ?? 'retain');
$effective = (string) ($_POST['effectiveDate'] ?? date('Y-m-d'));

if ($userId <= 0 || $reason === '') {
    // 📋 #982: this refusal said nothing either. The form marks the reason
    //    as required, so a browser stops an empty one before it is sent; a
    //    hand-made post, or a browser that ignores `required`, used to land
    //    on the Users page with no word of why nothing happened. That page
    //    prints the message.
    $_SESSION['flash_msg']  = $userId <= 0
        ? 'No account was named, so nobody was offboarded.'
        : 'A reason is needed to offboard somebody. Nobody was offboarded.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/users'));
    exit();
}
// 🗂️ What the form may ask for (#569). It offers two choices now — keep
//    their records, or erase their personal details — because the portal
//    performs ONE kind of erasure; see the note on the form itself.
//
//    'anonymise' and 'delete' are still ACCEPTED and both mean 'erase'.
//    They are the two words the old form sent, they are still valid values
//    of the dataDisposition column so that existing audit rows keep their
//    wording, and a bookmarked form or a replayed post may still send one.
//    Treating them as 'erase' is the honest reading: under the old code they
//    did nothing at all, so there is no behaviour to preserve.
//
//    Anything else, including nothing at all, means 'retain'. A request
//    chooses the TYPE of what it sends as well as the value, so $disp is
//    cast to a string above before it reaches this test.
if (in_array($disp, ['anonymise', 'delete', 'erase'], true) === true) {
    $disp = 'erase';
} elseif ($disp !== 'retain') {
    $disp = 'retain';
}
if ($userId === $adminId) {
    $_SESSION['flash_msg']  = "You can't offboard your own account.";
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/users'));
    exit();
}

// 🛡️ #518: for a non-global administrator, this has already confirmed the
//    account has no membership row — active or ended — in any OTHER
//    organisation, and is not a global or portal-wide administrator's
//    account. Before this fix, a missing account number reached the
//    database directly below and, depending on the row shape, could
//    surface a raw database error instead of a clean message.
$verdict = AccountGuard::check($userId, AccountGuard::REACH_ACCOUNT, 'offboard account #' . $userId);
if ($verdict !== AccountGuard::ALLOW) {
    $_SESSION['flash_msg']  = AccountGuard::message($verdict, AccountGuard::REACH_ACCOUNT);
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('offboarding'));
    exit();
}

$stepsLog = [];

/**
 * Run a DML statement; record success / error.
 *
 * @return int Affected rows (0 on error or no matches).
 */
$run = function (string $label, string $sql, array $params, string $types) use ($db, &$stepsLog): int {
    try {
        $stmt = $db->prepare($sql);
        if ($stmt === false) {
            $stepsLog[] = ['step' => $label, 'ok' => false, 'error' => $db->error];
            return 0;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();
        $stepsLog[] = ['step' => $label, 'ok' => true, 'affected' => $affected];
        return $affected;
    } catch (\Throwable $e) {
        // 🔁 A DEADLOCK (1213) ROLLS THE WHOLE TRANSACTION BACK - every
        //    earlier step logged ok here included - and every statement after
        //    it then runs on its own and is kept (#982 round 5, measured:
        //    deactivate_user logged ok, isActive = 1 after the "commit"; and
        //    driven by M13e of tools/erasure-pages-selftest.php, a real 1213
        //    over HTTP with the offboarding chosen as the victim). It cannot be
        //    recorded as one failed step and carried on from, so it ends the
        //    offboarding: thrown to the catch below, which rolls back and says
        //    nothing was done.
        //
        //    A LOCK-WAIT TIMEOUT (1205) IS DIFFERENT, and is re-thrown for a
        //    different reason. With MySQL's default
        //    (innodb_rollback_on_timeout = OFF, measured on 8.0.36) it undoes
        //    ONLY the statement that waited; the transaction is still open and
        //    earlier steps are intact. It is re-thrown anyway because a step
        //    that waited that long means somebody else is changing this person
        //    at the same moment, and an offboarding that rolls back whole and
        //    says so is easier to trust than one committed with a step
        //    silently missing.
        if ($e instanceof \mysqli_sql_exception && in_array($e->getCode(), [1213, 1205], true) === true) {
            throw $e;
        }
        $stepsLog[] = ['step' => $label, 'ok' => false, 'error' => $e->getMessage()];
        return 0;
    }
};

// Set true straight after the commit; only then is the outcome read and worded.
$committed = false;
$erasureNote = '';
try {
    $db->begin_transaction();

    // 🔐 0. People sweep P1: offboarding the only administrator would lock
    //    everybody out. Asked first, under the administrators' row locks.
    $whyNotLeft = AccountGuard::whyWouldLeaveNoAdministrator($db, $userId, ['isActive' => 0, 'allMembershipsOff' => true]);
    if ($whyNotLeft !== null) {
        $db->rollback();
        $_SESSION['flash_msg']  = $whyNotLeft;
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('offboarding'));
        exit();
    }

    // 1. Deactivate the user (no sign-in).
    $run('deactivate_user',
        'UPDATE tblUsers SET isActive = 0 WHERE userID = ?',
        [$userId], 'i'
    );

    // 1a. END EVERY EXISTING SESSION OF THE PERSON (#1155). Step 1 switches the
    //     account off, and a session is ended on its next request when the
    //     account is off - but if the person is brought back (Rehire, or the
    //     Active tick on Admin, Users) before that request, the account is on
    //     again and the old session carried on, signed in with no password
    //     (reproduced on the second local rehearsal). `Auth::endOtherSessionsOf()`
    //     is the ONE mechanism for ending a person's sessions (it raises the
    //     account's `signInVersion`, which every session is compared with); this
    //     reuses it. Inside the transaction, so a rolled-back offboarding ends
    //     nothing. It does not touch THIS browser's session: the administrator
    //     cannot offboard their own account (refused above). A database not yet
    //     upgraded to migration 270 answers false and the step is logged as
    //     failed, as every other step is, and the offboarding carries on.
    try {
        $sessionsEnded = Auth::endOtherSessionsOf($db, $userId);
        $stepsLog[]    = $sessionsEnded === true
            ? ['step' => 'end_sessions', 'ok' => true]
            : ['step' => 'end_sessions', 'ok' => false, 'error' => 'the sign-in version could not be recorded'];
    } catch (\Throwable $e) {
        if ($e instanceof \mysqli_sql_exception && in_array($e->getCode(), [1213, 1205], true) === true) {
            throw $e;
        }
        $stepsLog[] = ['step' => 'end_sessions', 'ok' => false, 'error' => $e->getMessage()];
    }

    // 2. Delete passkeys / WebAuthn credentials.
    $run('delete_webauthn',
        'DELETE FROM tblWebAuthnCredentials WHERE userID = ?',
        [$userId], 'i'
    );

    // 3. Disable the local-account password — clear hash so it's unusable.
    //    A rehire does not put it back. The emptied row means the person can
    //    set a new one with "Forgot your password?" if the portal can send
    //    e-mail; an account that never had a row cannot use that page, which
    //    is why rehire.php states what the account has rather than promising
    //    a route (#982).
    $run('clear_password_hash',
        "UPDATE tblLocalAccounts SET passwordHash = '' WHERE userID = ?",
        [$userId], 'i'
    );

    // 4. End site memberships, and record WHEN (#934, D-211). The statement
    //    lives in Memberships, the one place a membership is switched off: it
    //    stamps the UTC moment only on a membership that is on, so one that
    //    left an organisation earlier keeps its true date. Its 'affected' now
    //    counts the memberships switched off by THIS offboarding.
    $run('end_site_memberships',
        Memberships::SWITCH_OFF_ALL_SQL,
        [$userId], 'i'
    );

    // 5. End leadership assignments (any with NULL endDate).
    $run('end_leadership_assignments',
        'UPDATE tblLeadershipAssignments SET endDate = ? WHERE userID = ? AND endDate IS NULL',
        [$effective, $userId], 'si'
    );

    // 5a. End Small Groups memberships (#150) — a group leadership is
    //     exactly the kind of standing access offboarding exists to
    //     revoke. Ends both active AND pending (an outstanding join
    //     request a leaver never followed up on should not linger either).
    //     History is retained (status='ended'), never deleted.
    $run('end_small_group_memberships',
        "UPDATE tblSmallGroupMembers SET status = 'ended', endedAt = ? WHERE userID = ? AND status IN ('active','pending')",
        [$effective, $userId], 'si'
    );

    // 5b. Their homes stop being small groups' meeting places (#952; the
    //     owner, 12 November 2026 — D-168): step 5a has just ended every
    //     membership, and a host who leaves a group takes their home off it
    //     at once, address and all. `SmallGroups::releaseHomesOf()` is the
    //     one place that does it (the same as a member leaving one group),
    //     here across every group in every organisation, inside THIS
    //     transaction. Recorded like every other step; a deadlock or a lock
    //     wait ends the offboarding exactly as `$run` does, and the leaders
    //     are e-mailed only after the commit, below.
    //
    //     ALL OR NOTHING (round 1 of #952's check). The step is several
    //     statements (every listed home, then every usual place, then the
    //     planned meetings are counted), and the catch below lets the
    //     offboarding carry on and commit, as every other step does — so a
    //     failure part-way used to commit the homes already emptied, record
    //     the step as failed, and tell no leader about them. A SAVEPOINT makes
    //     the step one unit inside the transaction: on a failure it is rolled
    //     back to the point before it, so either every home is released and
    //     the leaders are told, or none is and the step is recorded as failed
    //     on Admin, Errors (the homes then stay, as they were before #952).
    //     A deadlock or a lock wait still ends the whole offboarding, as `$run`
    //     does, because those undo more than this step.
    $releasedHomes = [];
    $db->savepoint('release_small_group_homes');
    try {
        $releasedHomes = \Portal\Core\SmallGroups::releaseHomesOf($db, $userId);
        $db->release_savepoint('release_small_group_homes');
        $stepsLog[]    = ['step' => 'release_small_group_homes', 'ok' => true, 'affected' => count($releasedHomes)];
    } catch (\Throwable $e) {
        if ($e instanceof \mysqli_sql_exception && in_array($e->getCode(), [1213, 1205], true) === true) {
            throw $e;
        }
        $db->query('ROLLBACK TO SAVEPOINT `release_small_group_homes`');
        $releasedHomes = [];
        $stepsLog[]    = ['step' => 'release_small_group_homes', 'ok' => false, 'error' => $e->getMessage()];
    }

    // 6. Remove EVERY role holding, in EVERY organisation (#516: a role now
    //    belongs to one organisation, but offboarding ends every
    //    membership this person has, everywhere — see
    //    admin/sites/users.php for the "leave ONE organisation" case,
    //    where the composite foreign key on tblUserRoles removes only that
    //    organisation's holdings when the membership row is deleted).
    $run('delete_user_roles',
        'DELETE FROM tblUserRoles WHERE userID = ?',
        [$userId], 'i'
    );

    // 6 (also). Pages of Settings handed to them by name (#1240), in every
    //    organisation. Their membership rows are only switched off, so the
    //    foreign key would not remove these, and a rehire must not quietly
    //    give them back. Before migration 335 has run there is no such table
    //    and nothing to take away, so that case is not reported as a failure.
    if (($db->query("SHOW TABLES LIKE 'tblCapabilityUserGrant'")->num_rows ?? 0) > 0) {
        $run('delete_settings_grants',
            'DELETE FROM `tblCapabilityUserGrant` WHERE `userID` = ?',
            [$userId], 'i'
        );
    }

    // 6 (also). Noticeboards they were named to look after (#1257), in every
    //    organisation, for the same reason. Absent before migration 496.
    if (($db->query("SHOW TABLES LIKE 'tblNoticeboardManagers'")->num_rows ?? 0) > 0) {
        $run('delete_noticeboard_managers',
            'DELETE FROM `tblNoticeboardManagers` WHERE `userID` = ?',
            [$userId], 'i'
        );
    }

    // 6 (also, #1257 B4). Their noticeboard alert choices, in every organisation. Absent before migration 501.
    if (($db->query("SHOW TABLES LIKE 'tblNoticeboardAlerts'")->num_rows ?? 0) > 0) {
        $run('delete_noticeboard_alerts',
            'DELETE FROM `tblNoticeboardAlerts` WHERE `userID` = ?',
            [$userId], 'i'
        );
    }

    // 6a/6b. Remove EVERY user-group and department membership, in EVERY
    //    organisation (#517), flags included — the same reasoning as step 6.
    //    Offboarding is a WHOLE-PORTAL exit, and step 4 above only switches
    //    membership rows OFF (it does not delete them), so the composite
    //    foreign keys on tblUserGroups/tblUserDepts do not remove anything
    //    by themselves here. "Leave ONE organisation" is
    //    admin/sites/users.php, where deleting the membership row removes
    //    only that organisation's group and department memberships. The
    //    "awaiting placement" pens (tblUserGroupsUnplaced,
    //    tblUserDeptsUnplaced) are deliberately NOT touched, exactly as
    //    step 6 leaves tblUserRolesUnplaced alone: a parked row waits for a
    //    global administrator's decision, and grants nothing meanwhile.
    //    rehire.php restores none of these.
    $run('delete_user_groups',
        'DELETE FROM tblUserGroups WHERE userID = ?',
        [$userId], 'i'
    );
    $run('delete_user_depts',
        'DELETE FROM tblUserDepts WHERE userID = ?',
        [$userId], 'i'
    );

    // 7. Delete linked SSO accounts (#B7a). Without this, tblLinkedAccounts
    //    rows survive deactivation — findUserByLink()/findUserByEmail() in
    //    Auth::callbackMS365()/callbackGoogle() both filter `isActive = 1`,
    //    so a later SSO sign-in from the offboarded person would fall
    //    through to createUser() and crash on the tblUsers.emailAddress
    //    UNIQUE key. A stale link is also a live re-entry surface on its
    //    own. Mirrors the table this deletes from account/unlink.php.
    $run('delete_linked_accounts',
        'DELETE FROM tblLinkedAccounts WHERE userID = ?',
        [$userId], 'i'
    );

    // 8. Revoke trusted-device 2FA-bypass cookies (#B7a). Same WHERE clause
    //    as Auth::revokeAllTrustedDevices() — kept as an explicit $run()
    //    step (rather than calling that helper) so the outcome is captured
    //    in stepsLog like every other offboarding action.
    $run('revoke_trusted_devices',
        'UPDATE tblTrustedDevices SET revokedAt = NOW() WHERE userID = ? AND revokedAt IS NULL',
        [$userId], 'i'
    );

    // 8a. Delete Web Push subscriptions (#322) — offboarding's whole point
    //     is credential revocation; an endpoint + p256dh/auth key pair is
    //     exactly that (a leaving volunteer's own device should stop
    //     receiving portal notifications the moment they're offboarded).
    $run('delete_push_subscriptions',
        'DELETE FROM tblPushSubscriptions WHERE userID = ?',
        [$userId], 'i'
    );

    // 9. Audit row.
    $logJson = json_encode($stepsLog);
    $stmt = $db->prepare(
        'INSERT INTO tblOffboarding (userID, effectiveDate, reason, dataDisposition, offboardedByID, stepsLog) '
        . 'VALUES (?, ?, ?, ?, ?, ?)'
    );
    if ($stmt !== false) {
        $stmt->bind_param('isssis', $userId, $effective, $reason, $disp, $adminId, $logJson);
        $stmt->execute();
        $stmt->close();
    }

    // 10. 🗑️ The erasure itself, when that is what was asked for (#569).
    //
    //     This used to be the gap: the choice was written to the audit row
    //     above and NOTHING ELSE HAPPENED. An administrator picked
    //     "Anonymise" or "Delete", was told the offboarding had succeeded,
    //     and the person's details stayed exactly where they were. The code
    //     said the erasure engine had not shipped; it had.
    //
    //     WHY A REQUEST IS FILED RATHER THAN THE ERASURE RUN HERE. There is
    //     one audited erasure path in this portal — file, confirm, run —
    //     with a hash chain over what it did, and the Erasure pages drive
    //     it. Writing a second path that erased inline would mean two pieces
    //     of code that must agree about 35 tables for ever. It also keeps
    //     the undo window meaningful: offboarding can be undone by
    //     offboarding/rehire.php, and erasing a person's details at this
    //     moment would destroy the very things rehire puts back.
    //
    //     `true` means ALREADY CONFIRMED: the request carries no token and
    //     sends no e-mail, because the organisation has made this decision
    //     about somebody who is leaving, and there is no link for anybody to
    //     click. It lands as `pending_review`.
    //
    //     Filed INSIDE the transaction on purpose: if any step above fails
    //     and the whole thing rolls back, the erasure request must go with
    //     it, or a failed offboarding would leave a live request to erase
    //     somebody who was never offboarded.
    //
    //     WHEN IT RUNS is `offboarding.erasureMode`:
    //       on_request        — it waits on Admin → Erasure requests (the
    //                           nothing new has to be set up for it).
    //       after_undo_window — the daily housekeeping job runs it once the
    //                           undo window has passed.
    //     Running it immediately is deliberately not offered yet: #663.
    $erasureNote = '';
    if ($disp === 'erase') {
        // An erasure request may already be open for this person — they may
        // have asked for one themselves. Filing a second would mean two runs
        // over the same account, so the existing one is used.
        $existing = GdprEraser::openRequestFor(Site::id(), $userId);
        if ($existing !== null) {
            $stepsLog[] = ['step' => 'erasure_request', 'ok' => true, 'reused' => $existing];
            $erasureNote = ' An erasure request was already open for this person (#' . $existing . '), so that one stands.';
        } else {
            $filed = GdprEraser::fileRequest(Site::id(), $userId, true);
            $stepsLog[] = ['step' => 'erasure_request', 'ok' => true, 'requestID' => $filed['requestID']];
            $mode = (string) (App::settings('offboarding.erasureMode') ?? 'on_request');
            $erasureNote = $mode === 'after_undo_window'
                ? ' An erasure request has been filed and will be carried out automatically once the window for undoing this offboarding has passed.'
                : ' An erasure request has been filed. Nothing is erased until somebody carries it out on Admin, Erasure requests.';
        }
        // The audit row was written before this step, so its log is brought
        // up to date rather than left saying less than happened.
        $logJson = json_encode($stepsLog);
        $stmt = $db->prepare('UPDATE tblOffboarding SET stepsLog = ? WHERE userID = ? ORDER BY offboardingID DESC LIMIT 1');
        if ($stmt !== false) {
            $stmt->bind_param('si', $logJson, $userId);
            $stmt->execute();
            $stmt->close();
        }
    }

    $db->commit();
    $committed = true;
} catch (\Throwable $e) {
    $db->rollback();
    \Portal\Core\Logger::errorPlatform('Offboarding', 'Critical', 'OFFBOARD_FAIL', $e->getMessage(), 'userID=' . $userId);
    // The exception's own words went to the page until #982 round 2; they
    // are in the error record just written, and the page says what happened.
    $_SESSION['flash_msg']  = 'Offboarding failed, and nothing was changed. The reason has been recorded on Admin, Errors.';
    $_SESSION['flash_type'] = 'danger';
}

if ($committed === true) {
    // ✉️ D-168: the leaders of every group whose meeting place was this
    //    person's home are told to choose a new one. After the commit, and
    //    `tellLeadersHomesReleased()` never throws, so a broken mail route
    //    can never reach the catch above ("nothing was changed").
    //    The page then SAYS what happened (round 2 of #952's check: it said
    //    nothing, while leaving and removing say when nobody could be told).
    //    Appended to every message below, the failure ones included.
    $homesNote = '';
    if ($releasedHomes !== []) {
        $leadersOutcome = null;
        \Portal\Core\SmallGroups::tellLeadersHomesReleased($db, $releasedHomes, $userId, $leadersOutcome);
        // Worded in ONE place, naming each group under what became of its
        // leaders (round 3 of the check).
        $homesNote = \Portal\Core\SmallGroups::offboardingHomesWords(count($releasedHomes), $leadersOutcome);
    }

    // 🧾 WHETHER THE ACCOUNT IS SWITCHED OFF IS READ FROM THE ACCOUNT, after
    //    the commit, and from nothing else (#982 round 5). Rounds 2-4 decided
    //    it from the step log, and the step log can be wrong about what the
    //    database kept: a failed step is caught and the transaction still
    //    commits, and a deadlock rolls back steps that were already logged
    //    ok. So the page says "switched off" only when tblUsers says so now.
    //    The failed steps are still named, in plain words; the database's own
    //    words go to Admin, Errors (OFFBOARD_STEP_FAILED), never the page.
    $stepWords = [
        'deactivate_user'             => 'switching the account off',
        'delete_webauthn'             => 'removing passkeys',
        'clear_password_hash'         => 'removing the password',
        'end_site_memberships'        => 'ending organisation memberships',
        'end_leadership_assignments'  => 'ending leadership roles',
        'end_small_group_memberships' => 'ending small-group memberships',
        'release_small_group_homes'   => 'removing their home from small groups\' meeting places',
        'delete_user_roles'           => 'removing roles',
        'delete_settings_grants'      => 'taking away the pages of Settings they looked after',
        'delete_user_groups'          => 'removing group memberships',
        'delete_user_depts'           => 'removing department memberships',
        'delete_linked_accounts'      => 'removing Microsoft or Google sign-in links',
        'revoke_trusted_devices'      => 'forgetting trusted devices',
        'delete_push_subscriptions'   => 'removing notification subscriptions',
    ];
    $failedSteps = [];
    foreach ($stepsLog as $step) {
        if (($step['ok'] ?? false) !== true) {
            $failedSteps[] = $stepWords[(string) ($step['step'] ?? '')] ?? (string) ($step['step'] ?? 'a step');
        }
    }
    // The read has its own try (#982 round 6): it runs AFTER the commit, so a
    // failure here must never reach the catch above, whose words are "nothing
    // was changed" - under strict reporting a failed read THROWS, and the page
    // then said nothing changed when everything had (planted: a renamed
    // column in the server's copy, M13f). A read that fails leaves
    // $isActiveNow null: "recorded, but whether … could not be read".
    $isActiveNow = null;
    try {
        $check = $db->prepare('SELECT `isActive` FROM `tblUsers` WHERE `userID` = ? LIMIT 1');
        if ($check !== false) {
            $check->bind_param('i', $userId);
            $check->execute();
            $checkRow    = $check->get_result()->fetch_assoc();
            $isActiveNow = $checkRow === null ? null : (int) $checkRow['isActive'];
            $check->close();
        }
    } catch (\Throwable $readFailed) {
        \Portal\Core\Logger::errorPlatform('Offboarding', 'Error', 'OFFBOARD_READ_FAILED',
            'Offboarding account #' . $userId . ' was recorded, but the account could not be read afterwards', $readFailed->getMessage());
        $isActiveNow = null;
    }
    if ($failedSteps !== []) {
        \Portal\Core\Logger::errorPlatform(
            'Offboarding',
            'Error',
            'OFFBOARD_STEP_FAILED',
            'Offboarding account #' . $userId . ' left ' . count($failedSteps) . ' step(s) undone',
            (string) json_encode(array_values(array_filter($stepsLog, static fn (array $step): bool => ($step['ok'] ?? false) !== true)))
        );
    }
    $failedWords = $failedSteps === []
        ? ''
        : ' These steps failed: ' . implode(', ', $failedSteps) . '. The reasons have been recorded on Admin, Errors.';
    if ($isActiveNow === 0 && $failedSteps === []) {
        $_SESSION['flash_msg']  = 'Offboarded. Their account is switched off, and what each step did has been recorded.' . $erasureNote . $homesNote;
        $_SESSION['flash_type'] = 'success';
    } elseif ($isActiveNow === 0) {
        $_SESSION['flash_msg']  = 'The offboarding was recorded and their account is switched off, but not everything was done.'
            . $failedWords . $erasureNote . $homesNote;
        $_SESSION['flash_type'] = 'danger';
    } else {
        $_SESSION['flash_msg']  = ($isActiveNow === null
                ? 'The offboarding was recorded, but whether their account is switched off could not be read, so they may '
                  . 'still be able to sign in: check it, and switch it off, on the Users page.'
                : 'The offboarding was recorded, but their account is NOT switched off, so they may still be able to sign '
                  . 'in: switch it off on the Users page.')
            . $failedWords . $erasureNote . $homesNote;
        $_SESSION['flash_type'] = 'danger';
    }
}

header('Location: ' . Site::url('offboarding'));
exit();
