<?php
// Path: public_html/auth/account/unlink.php
/**
 * -----------------------------------------------------------------------------
 * Account — Unlink External Provider Handler
 * -----------------------------------------------------------------------------
 * Removes a linked external identity provider (MS365, Google) from the current
 * user's account. Safety-checked: will not unlink if it is the user's only
 * login method.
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
    header('Location: ' . Site::url('account') . '?error=unlink_csrf');
    exit();
}

$userId = (int) ($_SESSION['user_id'] ?? 0);

// 🔐 D-289: unlinking a sign-in account asks EVERYBODY for a sign-in within the
//    last five minutes. The page hides the button without one; this is the gate.
if (SelfServicePassword::recentlyProvedThemselves($userId) === false) {
    header('Location: ' . Site::url('account') . '?error=needs_sign_in');
    exit();
}

$linkID = (int) ($_POST['linkID'] ?? 0);

if ($linkID === 0) {
    header('Location: ' . Site::url('account') . '?error=unlink_fail');
    exit();
}

$result = Auth::unlinkAccount($userId, $linkID, $mysqli);

if ($result['success'] === true) {
    header('Location: ' . Site::url('account') . '?unlinked=1');
    exit();
}

header('Location: ' . Site::url('account') . '?error=unlink_fail');
exit();
