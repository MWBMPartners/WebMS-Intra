<?php
// Path: public_html/auth/account/webauthn-delete.php
/**
 * -----------------------------------------------------------------------------
 * Account — WebAuthn Credential Delete Handler
 * -----------------------------------------------------------------------------
 * Removes a WebAuthn/PassKey credential. Safety-checked: will not remove if
 * it is the user's only login method.
 *
 * @package   Portal\Auth
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.5.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\SelfServicePassword;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    header('Location: ' . Site::url('account') . '?error=wa_csrf');
    exit();
}

$userId = (int) ($_SESSION['user_id'] ?? 0);

// 🔐 D-289: removing a passkey asks EVERYBODY for a sign-in within the last five
//    minutes. The page hides the button without one; this is the gate.
if (SelfServicePassword::recentlyProvedThemselves($userId) === false) {
    header('Location: ' . Site::url('account') . '?error=needs_sign_in');
    exit();
}

$credID = (int) ($_POST['credID'] ?? 0);

if ($credID === 0) {
    header('Location: ' . Site::url('account') . '?error=wa_delete');
    exit();
}

// 🛡️ Safety: ensure user has at least 2 login methods before deleting
$methodCount = Auth::countLoginMethods($userId, $mysqli);
if ($methodCount <= 1) {
    header('Location: ' . Site::url('account') . '?error=unlink_fail');
    exit();
}

// 🛡️ Verify the credential belongs to this user
$stmt = $mysqli->prepare('SELECT friendlyName FROM tblWebAuthnCredentials WHERE credID = ? AND userID = ?');
if ($stmt === false) {
    header('Location: ' . Site::url('account') . '?error=wa_delete');
    exit();
}
$stmt->bind_param('ii', $credID, $userId);
$stmt->execute();
$cred = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($cred === null) {
    header('Location: ' . Site::url('account') . '?error=wa_delete');
    exit();
}

// 🗑️ Delete the credential
$del = $mysqli->prepare('DELETE FROM tblWebAuthnCredentials WHERE credID = ? AND userID = ?');
if ($del !== false) {
    $del->bind_param('ii', $credID, $userId);
    $del->execute();
    $del->close();

    // #933: the passkey's NUMBER, never its name. A person names a passkey in
    //    their own words ("Lance's iPhone"), and the log's words are the one part
    //    of a record an erasure cannot empty. The name was on the passkey's own
    //    row, which the statement above has just deleted, so after this nothing
    //    records it: the record says only which passkey number was removed, and
    //    that it was this account's (Logger puts the account in `userID`).
    Logger::activity('WebAuthnDelete', 'Removed passkey #' . $credID);
}

header('Location: ' . Site::url('account') . '?wa_deleted=1');
exit();
