<?php
// Path: web/_apps/auth/account/sign-out-others.php
/**
 * -----------------------------------------------------------------------------
 * Account — "Sign out everywhere else" 🔌 (D-286, stay signed in)
 * -----------------------------------------------------------------------------
 * Posted from the "Browsers that stay signed in" card on the Account page.
 * It signs the person out of every OTHER browser and device and ends every
 * remembered browser, this one included (so this browser asks again after it
 * is closed), while THIS browser's open session stays signed in.
 *
 * HOW, in one transaction:
 *   - `Auth::endOtherSessionsOf()` moves the account's sign-in number, which
 *     ends every other open session AND every remembered browser (each row
 *     carries the number it was made under);
 *   - `RememberedSignIn::endAllFor()` then deletes the rows, so the list is
 *     empty and nothing waits to be refused;
 *   - after the commit, `Auth::passwordChangeCommitted()` gives THIS browser
 *     the new number, and the trusted devices for two-factor are cancelled.
 *
 * NO FRESH SIGN-IN IS ASKED: this only ever makes the account safer, and the
 * person who has lost a phone must be able to do it from the browser they have.
 * It needs a signed-in person and a good form token, nothing else.
 *
 * WHAT IT CANNOT DO: end a page already open elsewhere until that page next
 * asks the portal something.
 *
 * ADDRESSES are built by Site::url() (#536).
 *
 * @package   Portal\Auth
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\RememberedSignIn;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('account'), true, 302);
    exit();
}

if (Auth::verifyCsrf((is_string($_POST['csrf_token'] ?? null) === true) ? $_POST['csrf_token'] : '') === false) {
    header('Location: ' . Site::url('account') . '?error=csrf', true, 302);
    exit();
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    header('Location: ' . Site::url('account') . '?error=signout_others', true, 302);
    exit();
}

try {
    $mysqli->begin_transaction();
    // The account's own row is locked first, the order a password change and a merge use, so two of these cannot deadlock.
    $lock = $mysqli->prepare('SELECT `userID` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE');
    $lock->bind_param('i', $userId);
    $lock->execute();
    $found = $lock->get_result()->fetch_assoc();
    $lock->close();
    if ($found === null || Auth::endOtherSessionsOf($mysqli, $userId) === false) {
        // false = the number could not be moved (an upgrade is waiting): say so rather than claim it worked.
        $mysqli->rollback();
        header('Location: ' . Site::url('account') . '?error=signout_others', true, 302);
        exit();
    }
    RememberedSignIn::endAllFor($mysqli, $userId);
    $mysqli->commit();
} catch (\Throwable $e) {
    try {
        $mysqli->rollback();
    } catch (\Throwable $ignored) {
        // The connection is gone; the database rolls back by itself.
    }
    Logger::errorPlatform('Auth', 'Error', 'SIGN_OUT_OTHERS_FAIL', 'Signing a member out of their other browsers failed (' . get_class($e) . ')', '');
    header('Location: ' . Site::url('account') . '?error=signout_others', true, 302);
    exit();
}

// This browser takes the new number only now the change has committed.
Auth::passwordChangeCommitted();
Auth::revokeAllTrustedDevices($userId);

Logger::activity('SignedOutEverywhereElse', 'Signed out of every other browser and ended every remembered browser', $userId);

header('Location: ' . Site::url('account') . '?signed_out_others=1', true, 302);
exit();
