<?php
// Path: public_html/admin/integrations/zoom/connect.php
/**
 * Admin — Zoom OAuth initiator. Stores a CSRF state token in the session
 * and redirects to Zoom's authorise endpoint. Same endpoint serves both
 * org-level connect (admin) and per-user connect (any logged-in user)
 * by setting a session marker the callback inspects.
 *
 * @package   Portal\Admin
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/274
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\PortalAddress;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\Zoom;

Auth::ensureSession();
Auth::requireLogin();

$mode = (string) ($_GET['mode'] ?? 'org');
if ($mode !== 'user') {
    $mode = 'org';
}
if ($mode === 'org' && App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

$settings     = App::settings()['zoom'] ?? [];
// A person may connect their OWN Zoom account only when the organisation has chosen
// "each person connects their own" (#1090). Otherwise the link does nothing.
if ($mode === 'user' && (string) ($settings['mode'] ?? 'org') !== 'user') {
    Router::renderError(403);
    return;
}
$clientId     = (string) ($settings['clientID'] ?? '');
$clientSecret = (string) ($settings['clientSecret'] ?? '');
if ($clientId === '' || $clientSecret === '') {
    $_SESSION['flash_msg']  = 'Zoom Client ID / Secret are not configured.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/integrations/zoom'));
    exit();
}

$state = bin2hex(random_bytes(16));
$_SESSION['zoom_oauth_state'] = $state;
$_SESSION['zoom_oauth_mode']  = $mode;

// The return address comes from the saved portal address, never from the host name the
// visitor typed (#500): a visitor-chosen host would be sent to Zoom as the place to return to.
$redirect = PortalAddress::absolute('admin/integrations/zoom/callback');
if ($redirect === '') {
    $_SESSION['flash_msg']  = 'This installation has no web address saved yet, so Zoom cannot send you back. Ask a global administrator to set it.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/integrations/zoom'));
    exit();
}

header('Location: ' . Zoom::authorizeUrl($clientId, $redirect, $state));
exit();
