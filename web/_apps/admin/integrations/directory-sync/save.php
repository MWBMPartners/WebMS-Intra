<?php
// Path: _apps/admin/integrations/directory-sync/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Directory sync settings save handler 💾
 * -----------------------------------------------------------------------------
 * Stores the open organisation's directory connection and options through
 * `DirectorySync::saveSetting()` (which checks every value against the settings
 * schema and seals the secrets).
 *
 * THE RULES THIS HANDLER ENFORCES, whatever the form said
 *   - A blank secret keeps the stored one. A secret is never shown, echoed or logged.
 *   - Changing the provider or any credential (tenant, client, secret, administrator
 *     e-mail, service-account key) forgets the last preview and turns the sync off.
 *   - "On" is only saved when the connection is complete AND a preview of the
 *     current set-up has been seen.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\DirectorySync;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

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

$redirect = Site::url('admin/integrations/directory-sync');

/** 🚩 Flash a message and go back to the page. */
$finish = static function (string $message, string $type) use ($redirect): never {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $redirect, true, 302);
    exit();
};

$db     = App::db();
$siteId = Site::id();
$old    = DirectorySync::settings($db, $siteId);

// 📝 What was typed.
$provider     = trim((string) ($_POST['provider'] ?? ''));
$tenantId     = trim((string) ($_POST['ms365_tenantID'] ?? ''));
$clientId     = trim((string) ($_POST['ms365_clientID'] ?? ''));
$clientSecret = trim((string) ($_POST['ms365_clientSecret'] ?? ''));
$adminEmail   = trim((string) ($_POST['google_adminEmail'] ?? ''));
$keyJson      = trim((string) ($_POST['google_serviceAccountJson'] ?? ''));
$graceHours   = trim((string) ($_POST['graceHours'] ?? ''));
$maxPercent   = trim((string) ($_POST['maxSwitchOffPercent'] ?? ''));
$wantOn       = isset($_POST['enabled']) === true;

// 🛡️ Checks first; nothing is stored until every one passes.
if ($provider !== '' && isset(DirectorySync::PROVIDERS[$provider]) === false) {
    $finish('Choose Microsoft 365 or Google Workspace.', 'danger');
}
if ($adminEmail !== '' && filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
    $finish('The administrator e-mail address does not look like an e-mail address.', 'danger');
}
if ($keyJson !== '') {
    $decoded = json_decode($keyJson, true);
    if (is_array($decoded) === false
        || is_string($decoded['client_email'] ?? null) === false || $decoded['client_email'] === ''
        || is_string($decoded['private_key'] ?? null) === false || $decoded['private_key'] === '') {
        $finish('The Google key is not the service-account JSON file. Paste the whole file, which includes "client_email" and "private_key".', 'danger');
    }
}
if (preg_match('/^\d{1,3}$/', $graceHours) !== 1 && $graceHours !== '') {
    $finish('The waiting time must be a whole number of hours.', 'danger');
}
if ($graceHours !== '' && (int) $graceHours > 720) {
    $finish('The waiting time can be at most 720 hours (30 days).', 'danger');
}
if ($maxPercent !== '' && (preg_match('/^\d{1,3}$/', $maxPercent) !== 1 || (int) $maxPercent < 1 || (int) $maxPercent > 100)) {
    $finish('The safety limit must be a whole number from 1 to 100.', 'danger');
}

// 🔍 Did anything that identifies the connection change?
$changed = $provider !== $old['provider']
    || $tenantId !== $old['ms365.tenantID']
    || $clientId !== $old['ms365.clientID']
    || ($clientSecret !== '' && $clientSecret !== $old['ms365.clientSecret'])
    || $adminEmail !== $old['google.adminEmail']
    || ($keyJson !== '' && $keyJson !== $old['google.serviceAccountJson']);

$ok = true;
$store = static function (string $key, string $value) use ($db, $siteId, &$ok): void {
    if (DirectorySync::saveSetting($db, $siteId, $key, $value) === false) {
        $ok = false;
    }
};

$store('provider', $provider);
$store('ms365.tenantID', $tenantId);
$store('ms365.clientID', $clientId);
$store('google.adminEmail', $adminEmail);
if ($clientSecret !== '') {
    $store('ms365.clientSecret', $clientSecret);
}
if ($keyJson !== '') {
    $store('google.serviceAccountJson', $keyJson);
}
$store('createAccounts', isset($_POST['createAccounts']) === true ? 'true' : 'false');
$store('switchOffLeavers', isset($_POST['switchOffLeavers']) === true ? 'true' : 'false');
if ($graceHours !== '') {
    $store('graceHours', $graceHours);
}
if ($maxPercent !== '') {
    $store('maxSwitchOffPercent', $maxPercent);
}

// 🔁 A changed connection must be previewed again. This also turns the sync off, and it
//    happens BEFORE the "on" request below is looked at.
if ($changed === true) {
    DirectorySync::forgetPreview($db, $siteId);
}

$now       = DirectorySync::settings($db, $siteId);
$enabledOk = true;
$notice    = '';
if ($wantOn === true) {
    if (DirectorySync::isConfigured($now) === false) {
        $enabledOk = false;
        $notice    = 'It was not turned on: the connection is not fully filled in.';
    } elseif ($now['previewedAtUtc'] === '') {
        $enabledOk = false;
        $notice    = 'It was not turned on: this connection has not been previewed yet. Press Preview, check the result, then turn it on.';
    }
}
$store('enabled', $wantOn === true && $enabledOk === true ? 'true' : 'false');

Logger::activity('DirectorySyncSettingsSaved', 'Directory sync settings were saved', $_SESSION['user_id'] ?? null);

if ($ok === false) {
    $finish('Some settings could not be saved. Check the values and try again.', 'danger');
}
if ($notice !== '') {
    $finish('Settings saved. ' . $notice, 'warning');
}
if ($changed === true) {
    $finish('Settings saved. Because the connection changed, the sync was turned off. Preview it again before turning it on.', 'info');
}
$finish('Directory sync settings saved.', 'success');
