<?php
// Path: _apps/admin/integrations/geocoding/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Geocoding settings save handler 💾 (#456 Chunk A)
 * -----------------------------------------------------------------------------
 * Same per-key upsert pattern as every other integration save handler in
 * this codebase. `geo.google.apiKey` is sensitive (blank preserves the
 * existing value); `geo.autoGeocode` is a plain checkbox flag.
 *
 * WHO MAY SAVE HERE
 * -----------------------------------------------------------------------------
 * Every setting this handler saves is portal-wide: it is written with nothing
 * in the siteID column, so it is the value EVERY organisation on this
 * installation uses. That includes the Google key used to turn addresses into
 * map positions, and the switch that makes the portal look addresses up
 * automatically, which sends them to an outside service.
 *
 * Until 11 September 2026 the only check was App::isAdmin(), which is true for
 * an administrator of a SINGLE organisation as well as for a global
 * administrator (see web/_core/App.php). So an administrator of any one
 * organisation could switch automatic address look-ups on for everybody, or
 * swap the Google key. The owner decided that settings affecting every
 * organisation are for a global administrator only. Anybody else is now
 * refused, is told why on screen, and nothing is saved.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.5.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/456
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\OsKey;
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

$redirect = Site::url('admin/integrations/geocoding');

// 🗝️ THE ORDNANCE SURVEY KEY (D-290) is handled first and on its own, because its
//    gate differs from the rest of this page: an organisation's own key is for
//    that organisation's administrator (already admitted above), the installation's
//    key is for a global administrator. Nothing here ever prints, logs or
//    returns the key; the activity record carries words and numbers only.
if (isset($_POST['osLevel']) === true) {
    $osLevel  = (string) $_POST['osLevel'];
    $osAction = (string) ($_POST['osAction'] ?? '');
    $osTyped  = trim((string) ($_POST['osKey'] ?? ''));
    $osNote   = static function (string $text, string $type) use ($redirect): never {
        $_SESSION['flash_msg']  = $text;
        $_SESSION['flash_type'] = $type;
        header('Location: ' . $redirect . '#os-key', true, 302);
        exit();
    };
    if ($osLevel !== 'own' && $osLevel !== 'installation') {
        $osNote('That request was not understood. Nothing was changed.', 'danger');
    }
    if ($osAction !== 'save' && $osAction !== 'remove') {
        $osNote('That request was not understood. Nothing was changed.', 'danger');
    }
    if ($osLevel === 'installation' && App::isRootAdmin() === false) {
        Logger::activity('OsKeyRefused', 'Refused: the installation key may only be changed by a global administrator');
        $osNote('The installation\'s key applies to every organisation, so only a global administrator can change it.', 'danger');
    }
    $osSite  = $osLevel === 'own' ? Site::id() : null;
    $osWhose = $osLevel === 'own' ? 'organisation ' . Site::id() : 'the installation';
    $osDb    = App::db();
    if ($osAction === 'remove') {
        if (OsKey::remove($osDb, $osSite) === true) {
            Logger::activity('OsKeyRemoved', 'Ordnance Survey key removed for ' . $osWhose);
            $osNote('The key was removed.', 'success');
        }
        $osNote('The key could not be removed. Please try again.', 'danger');
    }
    if ($osTyped === '') {
        $osNote('Nothing was typed, so the stored key was left as it is.', 'info');
    }
    $osRefusal = OsKey::whyRefused($osTyped);
    if ($osRefusal !== null) {
        $osNote($osRefusal, 'danger');
    }
    $osResult = OsKey::store($osDb, $osSite, $osTyped);
    if ($osResult !== 'saved') {
        $osNote('The key could not be stored safely, so nothing was saved. Please check that the portal\'s secret-key file is in place.', 'danger');
    }
    Logger::activity('OsKeySaved', 'Ordnance Survey key stored for ' . $osWhose);
    $osNote('The key was saved. It is never shown again.', 'success');
}

// 🚧 Portal-wide settings are for a global administrator only — see "WHO MAY
//    SAVE HERE" in the file header. The refusal gives the reason rather than a
//    bare "forbidden": an administrator who presses Save and is told nothing
//    assumes the portal is broken and tries again. It comes after the
//    form-token check, so a forged request from another website cannot fill
//    the activity log with refusals.
//
//    What this cannot do: the page that shows the form
//    (web/_apps/admin/integrations/geocoding/index.php) was not changed, so an
//    administrator of one organisation still sees a Save button there. This
//    refusal is what actually enforces the rule.
if (App::isRootAdmin() === false) {
    Logger::activity(
        'SettingsGroupSaveRefused',
        'Refused: portal-wide settings group "geocoding" may only be changed by a global administrator',
        $_SESSION['user_id'] ?? null
    );
    $_SESSION['flash_msg']  = 'These settings are portal-wide: they apply to every '
        . 'organisation on this installation, not only yours. Only a global '
        . 'administrator can change them. Your own organisation\'s settings '
        . 'are on the main Settings page and are unaffected.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . $redirect, true, 302);
    exit();
}

$googleApiKey = trim((string) ($_POST['googleApiKey'] ?? ''));
$autoGeocode  = isset($_POST['autoGeocode']) === true ? 'true' : 'false';
$addressSuggest = isset($_POST['addressSuggest']) === true ? 'true' : 'false';

$db = App::db();

$upsert = static function (mysqli $db, string $key, string $value, bool $isSensitive): void {
    if ($isSensitive === true && $value !== '' && function_exists('encrypt_setting') === true) {
        $value = encrypt_setting($value);
    }
    $sens = $isSensitive === true ? 1 : 0;
    $stmt = $db->prepare('SELECT settingID FROM tblSettings WHERE settingKey = ? AND siteID IS NULL LIMIT 1');
    if ($stmt === false) {
        return;
    }
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $stmt->bind_result($id);
    $exists = $stmt->fetch() === true;
    $stmt->close();
    if ($exists === true) {
        $u = $db->prepare('UPDATE tblSettings SET settingValue = ?, isSensitive = ?, updatedAt = NOW() WHERE settingID = ?');
        if ($u !== false) {
            $u->bind_param('sii', $value, $sens, $id);
            $u->execute();
            $u->close();
        }
    } else {
        $u = $db->prepare('INSERT INTO tblSettings (settingKey, settingValue, isSensitive, siteID, updatedAt) VALUES (?, ?, ?, NULL, NOW())');
        if ($u !== false) {
            $u->bind_param('ssi', $key, $value, $sens);
            $u->execute();
            $u->close();
        }
    }
};

$upsert($db, 'geo.autoGeocode', $autoGeocode, false);
$upsert($db, 'geo.addressSuggest', $addressSuggest, false);
if ($googleApiKey !== '') {
    $upsert($db, 'geo.google.apiKey', $googleApiKey, true);
}

// 🔒 Never log the key value — path/action only.
Logger::activity('GeocodingSettingsSaved', 'Geocoding integration settings updated');

$_SESSION['flash_msg']  = 'Geocoding settings saved.';
$_SESSION['flash_type'] = 'success';
header('Location: ' . $redirect, true, 302);
exit();
