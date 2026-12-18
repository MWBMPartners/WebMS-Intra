<?php
// Path: _apps/account/integrations/teams/connect.php
/**
 * Start connecting MY OWN Microsoft account for Teams meetings: remember a
 * one-time state value in the session and send the browser to Microsoft.
 *
 * There is no organisation-wide mode: whoever presses this connects their own
 * account, and nobody can connect an account for somebody else.
 *
 * @package   Portal\Account
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\PortalAddress;
use Portal\Core\Site;
use Portal\Core\Teams;

Auth::ensureSession();
Auth::requireLogin();

$settings = App::settings();
$redirect = PortalAddress::absolute(Teams::CALLBACK_ROUTE);
$blocker  = Teams::whyNotReady($settings, $redirect);
$app      = Teams::appCredentials($settings);
if ($blocker !== '' || $app === null) {
    $_SESSION['flash_msg']  = $blocker !== '' ? $blocker : 'Microsoft Teams cannot be connected yet.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('account/integrations/teams'));
    exit();
}

// 🔐 A fresh, non-empty state for THIS attempt, checked by callback.php. Kept
//    under its own name so it can never be confused with the sign-in flow's
//    `oauth_state`, which a sign-in in another tab could overwrite.
$state = bin2hex(random_bytes(16));
$_SESSION['teams_oauth_state'] = $state;
$_SESSION['teams_oauth_user']  = (int) ($_SESSION['user_id'] ?? 0);

header('Location: ' . Teams::authorizeUrl($app['tenantId'], $app['clientId'], $redirect, $state));
exit();
