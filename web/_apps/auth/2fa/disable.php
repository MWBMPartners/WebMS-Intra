<?php
// Path: public_html/auth/2fa/disable.php
/**
 * -----------------------------------------------------------------------------
 * Auth — Disable TOTP 2FA
 * -----------------------------------------------------------------------------
 * Allows authenticated users to disable their two-factor authentication.
 * An account with a password confirms it (current_password, checked against
 * tblLocalAccounts, #B5b). An account with NO password (Microsoft, Google or
 * passkey only) could never switch it off (#624): it now needs a sign-in
 * within the last five minutes (D-289) AND a current code from the
 * authenticator app. Both count wrong tries in the same limit.
 *
 * @package   Portal\Auth
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.9.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/92
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\SelfServicePassword;
use Portal\Core\Site;

// 🛡️ POST only
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('account'));
    exit();
}

Auth::ensureSession();
Auth::requireLogin();

// 📌 Flash messages on this handler use the SAME `/account?error=CODE`
// query-string convention as unlink.php / webauthn-delete.php (the page
// only ever reads `$_GET['error']` / `$_GET['success']` — it does not
// render `$_SESSION['flash_msg']`), so every early-exit below follows that
// convention rather than the session-flash pattern used elsewhere in Auth.
if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    header('Location: ' . Site::url('account') . '?error=csrf');
    exit();
}

$userId = (int) ($_SESSION['user_id'] ?? 0);

// 🔐 Password re-confirmation (#B5b). CSRF alone only proves the POST came
// from a page this browser was served — it does NOT prove the operator is
// the account owner rather than someone who has taken over an already-
// authenticated session (stolen cookie, unlocked/shared device, XSS).
// Disabling 2FA REMOVES a security control, so — exactly like this
// docblock always promised, but the code never enforced — re-prove
// "something you know" immediately before it takes effect. Uses the same
// password_verify() check against tblLocalAccounts.passwordHash that
// Auth::loginLocal() and account/change-password.php use.
$passwordState = Auth::passwordState($mysqli, $userId);
if ($passwordState === null) {
    header('Location: ' . Site::url('account') . '?error=db');
    exit();
}
$hasPassword = ($passwordState === Auth::PASSWORD_USABLE);

// 🚫 No password to confirm against: a session alone must not be enough, so a
//    sign-in within the last five minutes is asked first (#624, D-289).
if ($hasPassword === false && SelfServicePassword::recentlyProvedThemselves($userId) === false) {
    header('Location: ' . Site::url('account') . '?error=needs_sign_in');
    exit();
}

// 🚦 Five wrong tries per ACCOUNT in 15 minutes, SHARED with the "change
//    password" card (#598 item 5), so guessing cannot be split between the
//    two pages for ten tries. Asked BEFORE anything is checked, so a refused
//    try checks nothing. This page used to allow unlimited guesses from a
//    borrowed session. See Auth::PASSWORD_CHECK_FAMILY.
if (Auth::currentPasswordTriesUsedUp($userId) === true) {
    Logger::activity('TotpDisableBlocked', 'Too many wrong passwords or codes; nothing was checked or changed', $userId);
    header('Location: ' . Site::url('account') . '?error=' . ($hasPassword === true ? 'pw_wait' : 'totp_wait'));
    exit();
}

if ($hasPassword === true) {
    $given = $_POST['current_password'] ?? '';
    $currentPassword = is_string($given) === true ? $given : '';

    $pwStmt = $mysqli->prepare('SELECT passwordHash FROM tblLocalAccounts WHERE userID = ? LIMIT 1');
    if ($pwStmt === false) {
        header('Location: ' . Site::url('account') . '?error=db');
        exit();
    }
    $pwStmt->bind_param('i', $userId);
    $pwStmt->execute();
    $pwRow = $pwStmt->get_result()->fetch_assoc();
    $pwStmt->close();

    if ($currentPassword === '' || password_verify($currentPassword, (string) ($pwRow['passwordHash'] ?? '')) === false) {
        Auth::recordWrongCurrentPassword($userId);
        Logger::activity('TotpDisableFailed', 'Incorrect password on 2FA disable attempt', $userId);
        header('Location: ' . Site::url('account') . '?error=pw_current');
        exit();
    }
} else {
    $keyStmt = $mysqli->prepare('SELECT totpSecret FROM tblUsers WHERE userID = ? AND totpEnabled = 1 LIMIT 1');
    $keyStmt->bind_param('i', $userId);
    $keyStmt->execute();
    $keyRow = $keyStmt->get_result()->fetch_assoc();
    $keyStmt->close();
    if ($keyRow === null) {
        header('Location: ' . Site::url('account'));
        exit();
    }
    $typed = (is_string($_POST['code'] ?? null) === true) ? preg_replace('/\s+/', '', $_POST['code']) : '';
    $claim = Auth::claimAuthenticatorCode($mysqli, $userId, Auth::decrypt((string) $keyRow['totpSecret']), (string) $typed);
    if ($claim === 'used') {
        header('Location: ' . Site::url('account') . '?error=totp_used');
        exit();
    }
    if ($claim !== 'ok') {
        Auth::recordWrongCurrentPassword($userId);
        Logger::activity('TotpDisableFailed', 'Incorrect authenticator code on 2FA disable attempt', $userId);
        header('Location: ' . Site::url('account') . '?error=totp_disable_code');
        exit();
    }
}

// 📵 A remembered device skips the code step. One left behind would skip it
//    again the day two-step verification is switched back on, so they go too.
//    First, so a failure part way leaves the safe half done.
Auth::revokeAllTrustedDevices($userId);

// 📋 Disable TOTP
$stmt = $mysqli->prepare(
    'UPDATE tblUsers SET totpSecret = NULL, totpEnabled = 0 WHERE userID = ?'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $stmt->close();
}

// The step of the last code goes with the key it belonged to (#624).
Auth::rememberAuthenticatorStep($mysqli, $userId, null);

// 📋 Remove backup codes
$delStmt = $mysqli->prepare('DELETE FROM tblTotpBackupCodes WHERE userID = ?');
if ($delStmt !== false) {
    $delStmt->bind_param('i', $userId);
    $delStmt->execute();
    $delStmt->close();
}

Logger::activity('TotpDisabled', 'Disabled two-factor authentication', $userId);

header('Location: ' . Site::url('account') . '?totp_disabled=1');
exit();
