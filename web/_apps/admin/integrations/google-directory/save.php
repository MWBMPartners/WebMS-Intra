<?php
// Path: _apps/admin/integrations/google-directory/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Google directory: save 💾🔑
 * -----------------------------------------------------------------------------
 * Two things, named by the posted `action`: `save_key` (the pasted or uploaded
 * key file and/or the administrator's address) and `remove_key`. Any
 * administrator of the open organisation may do both: what is written is THIS
 * organisation's OWN row, never the installation's.
 *
 * THE KEY IS HANDLED AS A SECRET FROM THE FIRST LINE:
 *   - it is judged by `GoogleDirectory::parseKey()` (a Google service-account
 *     key, of a sane size, with a private key that really loads) and refused in
 *     words if it is anything else, so a wrong file is told about now and not
 *     by a failed sign-in later;
 *   - it is stored only through `SecretSettings::seal()`. If this installation
 *     has no encryption key, the key is NOT stored (never as readable text) and
 *     the page says why;
 *   - it is never put in a flash message, an activity record or an error: the
 *     activity record says only that a key was saved or removed.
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
use Portal\Core\GoogleDirectory;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\SecretSettings;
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

$redirect = Site::url('admin/integrations/google-directory');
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

/** Write one of THIS organisation's two settings (the key's value is already sealed). */
$write = static function (string $settingKey, string $value, int $sensitive) use ($db, $siteId): void {
    $stmt = $db->prepare(
        'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, \'\', ?) '
        . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`), `isSensitive` = VALUES(`isSensitive`)'
    );
    $stmt->bind_param('issi', $siteId, $settingKey, $value, $sensitive);
    $stmt->execute();
    $stmt->close();
};

$action = $field('action') ?? '';

if ($action === 'remove_key') {
    $del = $db->prepare('DELETE FROM `tblSettings` WHERE `siteID` = ? AND `settingKey` = ?');
    $k   = GoogleDirectory::KEY_SERVICE_KEY;
    $del->bind_param('is', $siteId, $k);
    $del->execute();
    $gone = $del->affected_rows;
    $del->close();
    if ($gone < 1) {
        $finish('Nothing was removed: this organisation has no key of its own saved.', 'info');
    }
    Logger::activity('GoogleDirectoryKeyRemoved', 'Google directory key removed for organisation #' . $siteId, $actorId > 0 ? $actorId : null);
    $finish('Removed. Roles from Google groups and the Google directory sync stop working here until a key is saved again. Remember to delete the key in Google too.', 'success');
}

if ($action !== 'save_key') {
    $finish('Nothing was saved: the form did not say what to do.', 'warning');
}

// ✉️ The administrator's address, when one arrived.
$adminTyped = $field('adminEmail');
$adminEmail = null;
if ($adminTyped !== null && trim($adminTyped) !== '') {
    $adminEmail = DirectorySync::normaliseEmail($adminTyped);
    if ($adminEmail === '') {
        $finish('Nothing was saved: that does not look like an e-mail address.', 'warning');
    }
}

// 🔑 The key: an uploaded file wins over pasted text.
$keyRaw = '';
$upload = $_FILES['keyFile'] ?? null;
if (is_array($upload) === true && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
    && is_string($upload['tmp_name'] ?? null) === true && is_uploaded_file($upload['tmp_name']) === true
) {
    if ((int) ($upload['size'] ?? 0) > GoogleDirectory::MAX_KEY_BYTES) {
        $finish('Nothing was saved: that file is too big to be a Google key file.', 'warning');
    }
    $keyRaw = (string) file_get_contents($upload['tmp_name'], false, null, 0, GoogleDirectory::MAX_KEY_BYTES + 1);
} elseif (is_array($upload) === true && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE && ($upload['error'] ?? 0) !== UPLOAD_ERR_OK) {
    $finish('Nothing was saved: the file did not upload. Try again, or paste its contents instead.', 'warning');
}
if ($keyRaw === '') {
    $keyRaw = trim($field('keyText') ?? '');
}

if ($keyRaw === '' && $adminEmail === null) {
    $finish('Nothing was saved: choose the key file, paste its contents, or type the administrator\'s address.', 'warning');
}

if ($keyRaw !== '') {
    $parsed = GoogleDirectory::parseKey($keyRaw);
    if ($parsed === null) {
        $finish('Nothing was saved: that is not a Google service account key. It should be the .json file Google made when you pressed "Create new key" '
            . '(it starts with { "type": "service_account"). A key for an OAuth client or an API key will not do.', 'danger');
    }
    if (GoogleDirectory::keyLoads($parsed['privateKey']) === false) {
        $finish('Nothing was saved: the private key inside that file could not be read. Make a fresh key in Google (step 1.5) and try that one.', 'danger');
    }
    $sealed = SecretSettings::seal($keyRaw);
    if ($sealed === null || $sealed === '') {
        $finish('Nothing was saved. This portal has no working encryption key file, and a Google key is never stored as readable text. '
            . 'Ask whoever installed the portal to check its key file (see the Health page), then try again.', 'danger');
    }
    $write(GoogleDirectory::KEY_SERVICE_KEY, $sealed, 1);
    Logger::activity('GoogleDirectoryKeySaved', 'Google directory key saved for organisation #' . $siteId, $actorId > 0 ? $actorId : null);
}
// The box is filled from the settings as they stand for this organisation, which may be the
// installation's own value showing through. An untouched Save must not copy that value into the
// organisation's row (#677's shape), so the address is written only when it was changed.
$effectiveAdmin = DirectorySync::normaliseEmail((string) ($SETTINGS['auth']['google']['directory']['adminEmail'] ?? ''));
if ($adminEmail !== null && $adminEmail !== $effectiveAdmin) {
    $write(GoogleDirectory::KEY_ADMIN_EMAIL, $adminEmail, 0);
    Logger::activity('GoogleDirectoryKeySaved', 'Google directory administrator address saved for organisation #' . $siteId, $actorId > 0 ? $actorId : null);
}

$finish('Saved. Now follow step 4: choose Google on the Sign-in groups or Directory sync page and press its button. '
    . 'If Google says it has not been given access, step 2 may still be passing on; wait a few minutes.', 'success');
