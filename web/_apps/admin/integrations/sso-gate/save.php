<?php
// Path: _apps/admin/integrations/sso-gate/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Who may sign in with Microsoft: save 💾 (POST only)
 * -----------------------------------------------------------------------------
 * `add` / `remove` a group on the organisation's list, and `enabled` to switch
 * the list on or off. Any administrator of the open organisation; the rules
 * (no empty list switched on, the last group kept while on) live in
 * `SsoGroupGate`. Only a field that ARRIVED, and only as text, is read.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\SsoGroupGate;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$redirect = Site::url('admin/integrations/sso-gate');
$actorId  = isset($_SESSION['user_id']) === true ? (int) $_SESSION['user_id'] : 0;
$siteId   = Site::id();
$db       = $mysqli;

$finish = static function (string $message, string $type) use ($redirect): never {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $redirect, true, 302);
    exit();
};
$text = static fn (string $name): ?string => (array_key_exists($name, $_POST) === true && is_string($_POST[$name]) === true) ? $_POST[$name] : null;

$action = (string) ($text('action') ?? '');

if ($action === 'add') {
    $result = SsoGroupGate::addGroup($db, $siteId, (string) ($text('groupKey') ?? ''), (string) ($text('groupLabel') ?? ''), $actorId);
    $finish($result['ok'] === true ? 'Saved. The group is on the list.' : $result['why'], $result['ok'] === true ? 'success' : 'danger');
}

if ($action === 'remove') {
    $result = SsoGroupGate::removeGroup($db, $siteId, (int) ($text('allowID') ?? 0), $actorId);
    $finish($result['ok'] === true ? 'Removed from the list.' : $result['why'], $result['ok'] === true ? 'success' : 'danger');
}

if ($action === 'enabled') {
    $on = $text('choice');
    if ($on !== '1' && $on !== '0') {
        $finish('Nothing was saved: that is not one of the choices offered.', 'warning');
    }
    $result = SsoGroupGate::setEnabled($db, $siteId, $on === '1', $actorId);
    $finish($result['ok'] === true
        ? ($on === '1' ? 'Saved. Only people in the listed groups can now sign in with Microsoft. Their next sign-in is judged by the list.' : 'Saved. The list is off: anybody the directory lets through can sign in with Microsoft, as before.')
        : $result['why'], $result['ok'] === true ? 'success' : 'danger');
}

$finish('Nothing was saved: the form did not say what to do.', 'warning');
