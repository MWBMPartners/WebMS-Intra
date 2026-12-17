<?php
// Path: _apps/admin/integrations/directory-sync/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Directory sync: save 💾
 * -----------------------------------------------------------------------------
 * Two things, named by the posted `action`: `set_mode` (off, preview or on) and
 * `set_cap` (the most people one run may switch off, 1 to the maximum). Any
 * administrator of the open organisation may do both: the choices are this
 * organisation's OWN row. A refusal is told in words and nothing is saved.
 * Activity records carry fixed words and numbers only.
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
use Portal\Core\DirectorySync;
use Portal\Core\InstallationSettings;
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
$actorId  = isset($_SESSION['user_id']) === true ? (int) $_SESSION['user_id'] : 0;
$siteId   = Site::id();
$db       = App::db();

/** Back to the page with a message. */
$finish = static function (string $message, string $type) use ($redirect): never {
    $_SESSION['flash_msg']  = $message;
    $_SESSION['flash_type'] = $type;
    header('Location: ' . $redirect, true, 302);
    exit();
};

/** Only a string that ARRIVED counts (a list sent as a field is refused, never read as empty). */
$field = static function (string $name): ?string {
    return (array_key_exists($name, $_POST) === true && is_string($_POST[$name]) === true) ? $_POST[$name] : null;
};

$action = $field('action') ?? '';

// 🔐 With shared installation-wide Microsoft details only a global administrator may change this.
$source = DirectorySync::credentialSource(is_array($SETTINGS ?? null) === true ? $SETTINGS : [], InstallationSettings::layer());
$refusal = DirectorySync::whyNotAllowed($source, App::isRootAdmin());
if ($refusal !== null) {
    $finish('Nothing was saved. ' . $refusal, 'warning');
}

if ($action === 'set_mode') {
    $mode = $field('mode');
    if ($mode === null || DirectorySync::saveMode($db, $siteId, $mode) === false) {
        $finish('Nothing was saved: that is not one of the choices offered.', 'warning');
    }
    Logger::activity(
        'DirectorySyncModeChanged',
        'Directory sync for organisation #' . $siteId . ' set to ' . $mode,
        $actorId > 0 ? $actorId : null
    );
    if ($mode === DirectorySync::MODE_ON) {
        $finish('Saved. Directory sync is on. Nothing happens until you press Run now, and then people Microsoft says are switched off are switched off here, up to your limit.', 'success');
    }
    if ($mode === DirectorySync::MODE_PREVIEW) {
        $finish('Saved. Preview is on: Run now reads your people list and shows what it WOULD do, and changes nobody\'s access.', 'success');
    }
    $finish('Saved. Directory sync is off. People already switched off by it stay switched off until you switch them back on in Admin, Users.', 'success');
}

if ($action === 'set_cap') {
    $cap = DirectorySync::capFrom($field('cap') ?? '');
    if ($cap === null) {
        $finish('Nothing was saved: the limit must be a whole number from 1 to ' . DirectorySync::MAX_CAP . '.', 'warning');
    }
    DirectorySync::saveCap($db, $siteId, $cap);
    Logger::activity(
        'DirectorySyncCapChanged',
        'Directory sync limit for organisation #' . $siteId . ' set to ' . $cap,
        $actorId > 0 ? $actorId : null
    );
    $finish('Saved. One run will switch off at most ' . $cap . ' people.', 'success');
}

$finish('Nothing was saved: the form did not say what to do.', 'warning');
