<?php
// Path: _apps/admin/integrations/files/save.php
/**
 * -----------------------------------------------------------------------------
 * Admin — save the settings for linking files from Microsoft and Google 🔗
 * -----------------------------------------------------------------------------
 * Writes the installation-wide rows (`siteID IS NULL`) behind linking a file
 * from OneDrive, SharePoint or Google Drive into Documents. Like Zoom's, these
 * apply to EVERY organisation on the installation, so only a global
 * administrator may save them; anybody else is refused and told why.
 *
 * A secret box left blank keeps what is stored (the form never shows a secret
 * back). A value that is not safe to put into an address (the Microsoft
 * directory name) is refused with the reason, never quietly changed.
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

$back = Site::url('admin/integrations/files');

// 🚧 Installation-wide, so a global administrator only (see the header).
if (App::isRootAdmin() === false) {
    Logger::activity(
        'SettingsGroupSaveRefused',
        'Refused: installation-wide settings group "fileLinks" may only be changed by a global administrator',
        $_SESSION['user_id'] ?? null
    );
    $_SESSION['flash_msg']  = 'These settings are for the whole installation: they apply to every organisation on it, not only '
        . 'yours. Only a global administrator can change them.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . $back);
    exit();
}

$db = App::db();

$tenant = trim((string) ($_POST['msTenant'] ?? ''));
if ($tenant === '') {
    $tenant = 'common';
}
if (preg_match('/^[A-Za-z0-9][A-Za-z0-9.\-]{0,252}$/', $tenant) !== 1) {
    $_SESSION['flash_msg']  = 'The Microsoft directory must be "common", "organizations", "consumers", a directory number or a '
        . 'domain name such as example.org. Nothing was saved.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . $back);
    exit();
}

// 📝 One row, written installation-wide. A secret is stored encrypted; a blank secret keeps the stored one.
$upsert = static function (mysqli $db, string $key, string $value, bool $secret): void {
    if ($secret === true) {
        if ($value === '') {
            return;
        }
        $value = encrypt_setting($value);
    }
    $sens = $secret === true ? 1 : 0;
    $stmt = $db->prepare('SELECT `settingID` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL LIMIT 1');
    if ($stmt === false) {
        return;
    }
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $id = 0;
    $stmt->bind_result($id);
    $exists = $stmt->fetch() === true;
    $stmt->close();
    if ($exists === true) {
        $u = $db->prepare('UPDATE `tblSettings` SET `settingValue` = ?, `isSensitive` = ?, `updatedAt` = NOW() WHERE `settingID` = ?');
        if ($u !== false) {
            $u->bind_param('sii', $value, $sens, $id);
            $u->execute();
            $u->close();
        }
    } else {
        $u = $db->prepare('INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`, `updatedAt`) VALUES (?, ?, ?, NULL, NOW())');
        if ($u !== false) {
            $u->bind_param('ssi', $key, $value, $sens);
            $u->execute();
            $u->close();
        }
    }
};

$upsert($db, 'fileLinks.enabled', isset($_POST['enabled']) === true ? '1' : '0', false);
$upsert($db, 'fileLinks.microsoft.clientID', trim((string) ($_POST['msClientID'] ?? '')), false);
$upsert($db, 'fileLinks.microsoft.clientSecret', trim((string) ($_POST['msClientSecret'] ?? '')), true);
$upsert($db, 'fileLinks.microsoft.tenant', $tenant, false);
$upsert($db, 'fileLinks.google.clientID', trim((string) ($_POST['gClientID'] ?? '')), false);
$upsert($db, 'fileLinks.google.clientSecret', trim((string) ($_POST['gClientSecret'] ?? '')), true);
$upsert($db, 'fileLinks.google.apiKey', trim((string) ($_POST['gApiKey'] ?? '')), false);
$upsert($db, 'fileLinks.google.appID', trim((string) ($_POST['gAppID'] ?? '')), false);

Logger::activity('FileLinksSettingsSaved', 'Changed the settings for linking files from Microsoft and Google', $_SESSION['user_id'] ?? null);
$_SESSION['flash_msg']  = 'Saved.';
$_SESSION['flash_type'] = 'success';
header('Location: ' . $back);
exit();
